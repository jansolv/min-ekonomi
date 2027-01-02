<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use RuntimeException;

/**
 * Generell dokumentextraktor för PDF-dokument (inkl. `Microsoft: Print To PDF` & `Skia/PDF`)
 * och skärmdumpar (PNG, JPG, WebP) över samtliga 5 kanoniska måldomäner:
 *   - BANK_TRANSACTIONS
 *   - INVESTMENT_TRANSACTIONS
 *   - INVESTMENT_POSITIONS
 *   - ACCOUNT_BALANCES
 *   - PENSION_SNAPSHOT
 *
 * Stöder två AI-exekveringsvägar:
 *   1. Känd/matchad mall: `extract_document_rows` (snabb/prisvärd) med `blueprint_json`.
 *   2. Nytt dokument eller förfining: `analyze_document_template` (stark multimodal modell).
 *
 * Zero AI Math: All kontrollräkning (rullande saldo, fondsumma mot kapital, andelar*kurs,
 * totalsumma mot försäkringar) körs deterministiskt i PHP med `DecimalMath`/`bcmath`.
 */
final class AiDocumentExtractor
{
    public const DEFAULT_MAX_FILE_BYTES = 10485760; // 10 MB

    /** @var array<string, string> Validerad MIME-typ => import_staging_sessions.file_kind */
    public const ALLOWED_MIME_TYPES = [
        'application/pdf' => 'PDF_AI',
        'image/png'       => 'OCR_VISION',
        'image/jpeg'      => 'OCR_VISION',
        'image/webp'      => 'OCR_VISION',
    ];

    /** @var list<string> Samtliga 5 kanoniska måldomäner */
    public const ALLOWED_DOMAINS = [
        'BANK_TRANSACTIONS',
        'INVESTMENT_TRANSACTIONS',
        'INVESTMENT_POSITIONS',
        'ACCOUNT_BALANCES',
        'PENSION_SNAPSHOT',
    ];

    /** @var list<string> */
    public const ALLOWED_ACCOUNT_CATEGORIES = [
        'LIQUID_BANK',
        'CREDIT_CARD',
        'INVESTMENT',
        'PENSION',
        'RECEIVABLE',
        'LIABILITY',
        'MANUAL_ASSET',
    ];

    /** @var list<string> */
    public const ALLOWED_PENSION_CATEGORIES = [
        'PUBLIC',
        'OCCUPATIONAL',
        'PRIVATE',
    ];

    /** @var list<string> */
    public const ALLOWED_PENSION_SUBTYPES = [
        'INCOME_PENSION',
        'PREMIUM_PENSION',
        'DEFINED_BENEFIT',
        'TRADITIONAL',
        'FUND',
        'DEPOT',
    ];

    /** @var list<string> */
    public const ALLOWED_PAYOUT_DURATION_TYPES = [
        'LIFETIME',
        'FIXED_YEARS',
    ];

    /** @var list<string> */
    public const ALLOWED_BEHAVIOR_CODES = [
        'BUY',
        'SELL',
        'DIVIDEND',
        'WITHHOLDING_TAX',
        'DEPOSIT',
        'WITHDRAWAL',
        'INTEREST',
        'FEE',
        'TRANSFER_IN',
        'TRANSFER_OUT',
        'SPLIT',
        'RIGHTS_ISSUE',
        'REDEMPTION',
        'OTHER',
    ];

    /** @var array<string, list<string>> */
    public const SCHEMA_CONTEXT = [
        'domains'                  => self::ALLOWED_DOMAINS,
        'account_categories'       => self::ALLOWED_ACCOUNT_CATEGORIES,
        'canonical_behavior_codes' => self::ALLOWED_BEHAVIOR_CODES,
        'pension_categories'       => self::ALLOWED_PENSION_CATEGORIES,
        'pension_subtypes'         => self::ALLOWED_PENSION_SUBTYPES,
        'payout_duration_types'    => self::ALLOWED_PAYOUT_DURATION_TYPES,
    ];

    /** @var array<string, string> */
    private const SWEDISH_MONTHS = [
        'jan' => '01', 'januari' => '01',
        'feb' => '02', 'februari' => '02',
        'mar' => '03', 'mars' => '03',
        'apr' => '04', 'april' => '04',
        'maj' => '05',
        'jun' => '06', 'juni' => '06',
        'jul' => '07', 'juli' => '07',
        'aug' => '08', 'augusti' => '08',
        'sep' => '09', 'sept' => '09', 'september' => '09',
        'okt' => '10', 'oktober' => '10',
        'nov' => '11', 'november' => '11',
        'dec' => '12', 'december' => '12',
    ];

    private MindStudioClient $mindStudio;

    public function __construct(MindStudioClient $mindStudio)
    {
        $this->mindStudio = $mindStudio;
    }

    /**
     * Läser & validerar uppladdad fil (storlek, faktisk MIME-typ via finfo/magic-bytes,
     * SHA-256, PDF /Title-metadata), base64-kodar i minnet och raderar originalfilen OMEDELBART
     * i `try ... finally`.
     *
     * @return array{
     *   file_base64: string,
     *   mime_type: string,
     *   file_kind: string,
     *   filename_clean: string,
     *   file_hash_sha256: string,
     *   pdf_title: ?string
     * }
     */
    public static function readAndDeleteUploadedFile(string $tmpPath, string $originalFilename): array
    {
        $maxBytes = Config::isLoaded()
            ? max(1024, (int) Config::get('mindstudio.extract_max_file_bytes', self::DEFAULT_MAX_FILE_BYTES))
            : self::DEFAULT_MAX_FILE_BYTES;

        $mimeType = '';
        $fileKind = '';
        $fileHashSha256 = '';
        $fileBase64 = '';
        $pdfTitle = null;

        try {
            if (!is_file($tmpPath)) {
                throw new RuntimeException('Den uppladdade filen kunde inte läsas.');
            }

            $size = @filesize($tmpPath);
            if ($size === false || $size <= 0) {
                throw new RuntimeException('Den uppladdade filen är tom.');
            }
            if ($size > $maxBytes) {
                $maxMb = (int) round($maxBytes / (1024 * 1024));
                throw new RuntimeException(sprintf('Filen överskrider maxgränsen på %d MB för AI-dokumentimport.', $maxMb));
            }

            $mimeType = self::detectMimeType($tmpPath);
            if (!isset(self::ALLOWED_MIME_TYPES[$mimeType])) {
                throw new RuntimeException(sprintf(
                    'Filtypen (%s) stöds inte för AI-dokumentimport. Tillåtna format: PDF, PNG, JPG och WebP.',
                    $mimeType !== '' ? $mimeType : 'okänd'
                ));
            }
            $fileKind = self::ALLOWED_MIME_TYPES[$mimeType];

            $hash = @hash_file('sha256', $tmpPath);
            $fileHashSha256 = is_string($hash) ? $hash : '';

            $rawBytes = @file_get_contents($tmpPath);
            if ($rawBytes === false || $rawBytes === '') {
                throw new RuntimeException('Kunde inte läsa innehållet i den uppladdade filen.');
            }

            if ($mimeType === 'application/pdf') {
                $pdfTitle = PdfMetadataReader::readTitleFromBytes($rawBytes);
            }

            $fileBase64 = base64_encode($rawBytes);
            unset($rawBytes);
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }

        return [
            'file_base64'      => $fileBase64,
            'mime_type'        => $mimeType,
            'file_kind'        => $fileKind,
            'filename_clean'   => self::cleanFilename($originalFilename),
            'file_hash_sha256' => $fileHashSha256,
            'pdf_title'        => $pdfTitle,
        ];
    }

    /**
     * Exekveringsväg 1: Känd/matchad mall via `extract_document_rows` (snabb/prisvärd modell).
     *
     * @param array<string, mixed> $blueprint
     * @return array<string, mixed>
     */
    public function extractWithBlueprint(
        TenantContext $ctx,
        string $fileBase64,
        string $mimeType,
        string $fileKind,
        string $filenameClean,
        string $fileHashSha256,
        array $blueprint
    ): array {
        $sanitizedBp = DocumentTemplateService::sanitizeBlueprint($blueprint);

        $aiResponse = $this->mindStudio->extractDocumentRows(
            $ctx,
            $fileBase64,
            $mimeType,
            $filenameClean,
            self::SCHEMA_CONTEXT,
            $sanitizedBp
        );

        $rawDoc = $aiResponse['extracted_document_result'] ?? [];
        if (!is_array($rawDoc)) {
            throw new RuntimeException('MindStudio returnerade ett ogiltigt dokumentobjekt.');
        }

        // Defensiv uppackning om svaret ligger nästlat under 'extracted_document'
        $dataPayload = self::mergeDocumentWithExtractedPayload($rawDoc);

        // Fyll i källnamn, måldomän och kontokategori från verifierad mall om svaret utelämnar dem
        if (empty($dataPayload['source_name'])) {
            $dataPayload['source_name'] = $sanitizedBp['source_name'];
        }
        if (empty($dataPayload['target_domain'])) {
            $dataPayload['target_domain'] = $sanitizedBp['target_domain'];
        }
        if (empty($dataPayload['suggested_account_category']) && !empty($sanitizedBp['suggested_account_category'])) {
            $dataPayload['suggested_account_category'] = $sanitizedBp['suggested_account_category'];
        }

        $sanitized = self::sanitizeExtractedDocument(
            $dataPayload,
            $fileKind,
            $mimeType,
            $filenameClean,
            $fileHashSha256
        );
        $sanitized['blueprint'] = $sanitizedBp;
        $sanitized['matched_profile_id'] = null;
        $sanitized['ai_workflow_used'] = 'extract_document_rows';
        $sanitized['model_name'] = (string) ($aiResponse['model_name'] ?? 'mindstudio:extract_document_rows');
        $sanitized['usage'] = is_array($aiResponse['usage'] ?? null) ? $aiResponse['usage'] : [];
        $sanitized['billing_cost_usd'] = (string) ($sanitized['usage']['cost_usd'] ?? '0.000000');

        return $sanitized;
    }

    /**
     * Exekveringsväg 2: Nytt/okänt dokument eller iterativ mallförfining via
     * `analyze_document_template` (stark multimodal modell).
     *
     * @param list<array<string, mixed>> $existingBlueprints
     * @param array<string, mixed>|null $previousBlueprint
     * @return array<string, mixed>
     */
    public function analyzeAndExtractDocument(
        TenantContext $ctx,
        string $fileBase64,
        string $mimeType,
        string $fileKind,
        string $filenameClean,
        string $fileHashSha256,
        array $existingBlueprints = [],
        ?array $previousBlueprint = null,
        string $userFeedback = ''
    ): array {
        $sanitizedPrev = $previousBlueprint !== null
            ? DocumentTemplateService::sanitizeBlueprint($previousBlueprint)
            : null;

        $aiResponse = $this->mindStudio->analyzeDocumentTemplate(
            $ctx,
            $fileBase64,
            $mimeType,
            $filenameClean,
            self::SCHEMA_CONTEXT,
            $existingBlueprints,
            $sanitizedPrev,
            $userFeedback
        );

        $rawDoc = $aiResponse['document_template_result'] ?? [];
        if (!is_array($rawDoc)) {
            throw new RuntimeException('MindStudio returnerade ett ogiltigt mallanalyssvar.');
        }

        // Defensiv uppackning om svaret fortfarande är lindat i en känd resultatnyckel
        foreach (['template_analysis_result', 'document_template_result', 'extracted_document_result'] as $wrapKey) {
            if (isset($rawDoc[$wrapKey]) && is_array($rawDoc[$wrapKey])) {
                $rawDoc = $rawDoc[$wrapKey];
                break;
            }
        }

        // Hämta rå mall innan sanitisering så att target_domain/source_name kan ärvas till extraherat data
        $rawBlueprint = is_array($rawDoc['blueprint'] ?? null)
            ? $rawDoc['blueprint']
            : ($sanitizedPrev ?? []);

        // Vissa svar lägger extraherad data under nyckeln 'extracted_document' eller på toppnivå
        $dataPayload = self::mergeDocumentWithExtractedPayload($rawDoc);

        if (empty($dataPayload['source_name']) && !empty($rawBlueprint['source_name'])) {
            $dataPayload['source_name'] = $rawBlueprint['source_name'];
        }
        if (empty($dataPayload['target_domain']) && !empty($rawBlueprint['target_domain'])) {
            $dataPayload['target_domain'] = $rawBlueprint['target_domain'];
        }
        if (empty($dataPayload['suggested_account_category']) && !empty($rawBlueprint['suggested_account_category'])) {
            $dataPayload['suggested_account_category'] = $rawBlueprint['suggested_account_category'];
        }
        if (empty($dataPayload['target_domain']) && !empty($dataPayload['pension_accounts']) && is_array($dataPayload['pension_accounts'])) {
            $dataPayload['target_domain'] = 'PENSION_SNAPSHOT';
        }

        $sanitized = self::sanitizeExtractedDocument(
            $dataPayload,
            $fileKind,
            $mimeType,
            $filenameClean,
            $fileHashSha256
        );

        // Sanitisera föreslagen/förfinad dokumentmall (strikt 0 PII)
        if (!isset($rawBlueprint['source_name']) || trim((string) $rawBlueprint['source_name']) === '') {
            $rawBlueprint['source_name'] = $sanitized['source_name'];
        }
        if (!isset($rawBlueprint['target_domain']) || trim((string) $rawBlueprint['target_domain']) === '') {
            $rawBlueprint['target_domain'] = $sanitized['target_domain'];
        }
        if (!isset($rawBlueprint['suggested_account_category']) || trim((string) $rawBlueprint['suggested_account_category']) === '') {
            $rawBlueprint['suggested_account_category'] = $sanitized['suggested_account_category'];
        }
        $sanitizedBlueprint = DocumentTemplateService::sanitizeBlueprint(
            $rawBlueprint,
            $sanitized['source_name'],
            $sanitized['target_domain']
        );

        // Säkerställ att target_domain är konsekvent mellan mall och data
        if (in_array($sanitizedBlueprint['target_domain'], self::ALLOWED_DOMAINS, true)
            && empty($dataPayload['target_domain'])
        ) {
            $sanitized['target_domain'] = $sanitizedBlueprint['target_domain'];
        }

        $matchedProfileId = null;
        if (isset($rawDoc['matched_profile_id']) && is_numeric($rawDoc['matched_profile_id']) && (int) $rawDoc['matched_profile_id'] > 0) {
            $matchedProfileId = (int) $rawDoc['matched_profile_id'];
        }

        $sanitized['blueprint'] = $sanitizedBlueprint;
        $sanitized['matched_profile_id'] = $matchedProfileId;
        $sanitized['ai_workflow_used'] = 'analyze_document_template';
        $sanitized['model_name'] = (string) ($aiResponse['model_name'] ?? 'mindstudio:analyze_document_template');
        $sanitized['usage'] = is_array($aiResponse['usage'] ?? null) ? $aiResponse['usage'] : [];
        $sanitized['billing_cost_usd'] = (string) ($sanitized['usage']['cost_usd'] ?? '0.000000');

        return $sanitized;
    }

    /**
     * Bakåtkompatibel wrapper som läser, raderar filen och kör `analyze_document_template`.
     *
     * @return array<string, mixed>
     */
    public function extractFromFile(TenantContext $ctx, string $tmpPath, string $originalFilename): array
    {
        $fileData = self::readAndDeleteUploadedFile($tmpPath, $originalFilename);
        $base64 = $fileData['file_base64'];
        unset($fileData['file_base64']);

        return $this->analyzeAndExtractDocument(
            $ctx,
            $base64,
            $fileData['mime_type'],
            $fileData['file_kind'],
            $fileData['filename_clean'],
            $fileData['file_hash_sha256']
        );
    }

    /**
     * Defensiv sanitisering och deterministisk bcmath-kontroll av ett extraherat dokumentsvar.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function sanitizeExtractedDocument(
        array $raw,
        string $fileKind,
        string $mimeType,
        string $filenameClean,
        string $fileHashSha256
    ): array {
        $uncertainties = self::collectNormalizedWarnings($raw);

        // Vitlistvalidering av target_domain (alla 5 kanoniska domäner)
        $rawDomain = strtoupper(trim((string) ($raw['target_domain'] ?? '')));
        if (in_array($rawDomain, self::ALLOWED_DOMAINS, true)) {
            $targetDomain = $rawDomain;
        } elseif ($rawDomain === '' && !empty($raw['pension_accounts']) && is_array($raw['pension_accounts'])) {
            $targetDomain = 'PENSION_SNAPSHOT';
        } else {
            $targetDomain = 'BANK_TRANSACTIONS';
            if ($rawDomain !== '') {
                $uncertainties[] = 'Okänd föreslagen måldomän normaliserades till Banktransaktioner — kontrollera valet.';
            }
        }

        // Vitlistvalidering av suggested_account_category
        $rawCategory = strtoupper(trim((string) ($raw['suggested_account_category'] ?? '')));
        if (in_array($rawCategory, self::ALLOWED_ACCOUNT_CATEGORIES, true)) {
            $suggestedCategory = $rawCategory;
        } else {
            $suggestedCategory = match ($targetDomain) {
                'PENSION_SNAPSHOT'                                => 'PENSION',
                'INVESTMENT_TRANSACTIONS', 'INVESTMENT_POSITIONS' => 'INVESTMENT',
                default                                           => 'LIQUID_BANK',
            };
        }

        $sourceNameRaw = trim((string) ($raw['source_name'] ?? ''));
        $sourceName = $sourceNameRaw !== ''
            ? mb_substr(PiiScrubber::scrubString($sourceNameRaw), 0, 80)
            : 'Okänd källa';

        $docAccountIdentifier = isset($raw['document_account_identifier']) && is_scalar($raw['document_account_identifier'])
            ? trim((string) $raw['document_account_identifier'])
            : '';
        $docAccountIdentifier = $docAccountIdentifier !== '' ? mb_substr($docAccountIdentifier, 0, 80) : null;

        $docAccountNameRaw = isset($raw['document_account_name']) && is_scalar($raw['document_account_name'])
            ? trim((string) $raw['document_account_name'])
            : '';
        $docAccountName = $docAccountNameRaw !== ''
            ? mb_substr(PiiScrubber::scrubString($docAccountNameRaw), 0, 80)
            : null;

        $snapshotDateRaw = self::firstScalar($raw, ['snapshot_date', 'document_date']);
        $snapshotDate = $snapshotDateRaw !== '' ? BankRowNormalizer::normalizeDate($snapshotDateRaw) : null;

        $confidencePct = max(0, min(100, (int) round((float) ($raw['confidence_pct'] ?? 0))));
        if ($uncertainties !== [] && $confidencePct > 85) {
            $confidencePct = 85;
        }

        $summary = isset($raw['summary']) && is_scalar($raw['summary'])
            ? mb_substr(PiiScrubber::scrubString(trim((string) $raw['summary'])), 0, 300)
            : '';

        $rawDocTotal = self::firstScalar($raw, ['document_total_sek', 'total_capital_sek', 'total_sek']);
        $documentTotalSek = $rawDocTotal !== '' ? BankRowNormalizer::normalizeAmount($rawDocTotal) : null;

        $rawClosingBal = self::firstScalar($raw, [
            'closing_balance',
            'ending_balance',
            'closing_balance_sek',
            'ending_balance_sek',
            'utgaende_saldo',
            'slutsaldo',
        ]);
        $closingBalanceSek = $rawClosingBal !== '' ? BankRowNormalizer::normalizeAmount($rawClosingBal) : null;

        $rawClosingDate = self::firstScalar($raw, [
            'closing_balance_date',
            'ending_balance_date',
            'statement_date',
            'period_end_date',
            'snapshot_date',
            'document_date',
        ]);
        $closingBalanceDate = $rawClosingDate !== '' ? BankRowNormalizer::normalizeDate($rawClosingDate) : $snapshotDate;

        $pensionCategoryRaw = strtoupper(trim((string) ($raw['pension_category'] ?? '')));
        $pensionCategory = in_array($pensionCategoryRaw, self::ALLOWED_PENSION_CATEGORIES, true)
            ? $pensionCategoryRaw
            : null;

        $pensionAccounts = [];
        $rows = [];
        if ($targetDomain === 'PENSION_SNAPSHOT') {
            $rawPension = is_array($raw['pension_accounts'] ?? null)
                ? $raw['pension_accounts']
                : (is_array($raw['accounts'] ?? null) ? $raw['accounts'] : (is_array($raw['rows'] ?? null) ? $raw['rows'] : []));
            $pensionAccounts = self::sanitizePensionAccounts($rawPension, $snapshotDate, $pensionCategory);
            $balanceCheck = self::verifyPensionSnapshot($pensionAccounts, $documentTotalSek);
        } else {
            $rawRows = isset($raw['rows']) && is_array($raw['rows']) ? $raw['rows'] : [];
            $rows = self::sanitizeRows($rawRows, $targetDomain, $snapshotDate, false);
            $balanceCheck = self::verifyRunningBalances($rows, $targetDomain);
        }

        return [
            'file_kind'                   => $fileKind,
            'mime_type'                   => $mimeType,
            'filename_clean'              => $filenameClean,
            'file_hash_sha256'            => $fileHashSha256,
            'source_name'                 => $sourceName,
            'target_domain'               => $targetDomain,
            'suggested_account_category'  => $suggestedCategory,
            'document_account_identifier' => $docAccountIdentifier,
            'document_account_name'       => $docAccountName,
            'snapshot_date'               => $snapshotDate,
            'document_date'               => $snapshotDate,
            'pension_category'            => $pensionCategory,
            'document_total_sek'          => $documentTotalSek,
            'closing_balance_sek'         => $closingBalanceSek,
            'closing_balance_date'        => $closingBalanceDate,
            'confidence_pct'              => $confidencePct,
            'uncertainties'               => $uncertainties,
            'summary'                     => $summary,
            'rows'                        => $rows,
            'pension_accounts'            => $pensionAccounts,
            'balance_check'               => $balanceCheck,
        ];
    }

    /**
     * Saniterar, normaliserar och validerar pensionskonton för `PENSION_SNAPSHOT`.
     *
     * @param array<mixed> $rawAccounts
     * @return list<array<string, mixed>>
     */
    public static function sanitizePensionAccounts(
        array $rawAccounts,
        ?string $defaultValueDate = null,
        ?string $defaultPensionCategory = null
    ): array {
        $sanitized = [];
        $rowNo = 0;

        foreach ($rawAccounts as $item) {
            if (!is_array($item)) {
                continue;
            }
            $rowNo++;
            $errors = [];

            $instRaw = self::firstScalar($item, ['institution', 'company', 'provider', 'insurer', 'bolag']);
            $institution = $instRaw !== '' ? mb_substr(PiiScrubber::scrubString($instRaw), 0, 80) : '';

            $prodRaw = self::firstScalar($item, ['product_name', 'product', 'plan_name', 'description', 'name']);
            $productName = $prodRaw !== '' ? mb_substr(PiiScrubber::scrubString($prodRaw), 0, 120) : 'Pension';

            $rawCat = strtoupper(self::firstScalar($item, ['pension_category', 'category']));
            $pensionCategory = in_array($rawCat, self::ALLOWED_PENSION_CATEGORIES, true)
                ? $rawCat
                : ($defaultPensionCategory !== null && in_array($defaultPensionCategory, self::ALLOWED_PENSION_CATEGORIES, true)
                    ? $defaultPensionCategory
                    : 'OCCUPATIONAL');

            $rawFunds = is_array($item['funds'] ?? null) ? $item['funds'] : [];
            $rawValDate = self::firstScalar($item, ['value_date', 'snapshot_date', 'date']);
            $valueDate = $rawValDate !== '' ? BankRowNormalizer::normalizeDate($rawValDate) : $defaultValueDate;

            $funds = self::sanitizePensionFunds($rawFunds, $valueDate);

            $rawSub = strtoupper(self::firstScalar($item, ['pension_subtype', 'subtype', 'type']));
            $pensionSubtype = in_array($rawSub, self::ALLOWED_PENSION_SUBTYPES, true)
                ? $rawSub
                : ($funds !== [] ? 'FUND' : 'TRADITIONAL');

            $rawCap = self::firstScalar($item, ['capital_sek', 'capital', 'earned_capital_sek', 'balance_sek', 'amount_sek', 'value_sek']);
            $capitalSek = $rawCap !== '' ? BankRowNormalizer::normalizeAmount($rawCap) : null;

            $rawAcctId = self::firstScalar($item, ['account_identifier', 'policy_number', 'insurance_number', 'account_no']);
            $accountIdentifier = $rawAcctId !== '' ? mb_substr(trim($rawAcctId), 0, 80) : '';
            if ($accountIdentifier === '') {
                $slugInst = strtoupper((string) preg_replace('/[^A-Z0-9]+/i', '_', $institution !== '' ? $institution : 'UNKNOWN'));
                $slugProd = strtoupper((string) preg_replace('/[^A-Z0-9]+/i', '_', $productName));
                $accountIdentifier = mb_substr(trim(sprintf('PENSION:%s:%s:%s', $pensionCategory, trim($slugInst, '_'), trim($slugProd, '_')), ':'), 0, 80);
            }

            $rawStart = self::firstScalar($item, ['agreed_payout_start_month', 'payout_start_month', 'payout_start']);
            $payoutStartMonth = self::normalizeYearMonth($rawStart);

            $rawDurType = strtoupper(self::firstScalar($item, ['agreed_payout_duration_type', 'payout_duration_type']));
            $rawDurYears = self::firstScalar($item, ['agreed_payout_duration_years', 'payout_duration_years']);
            $durYears = ($rawDurYears !== '' && is_numeric($rawDurYears) && (int) $rawDurYears > 0) ? (int) $rawDurYears : null;
            if ($rawDurType === 'FIXED_YEARS' && $durYears !== null) {
                $durType = 'FIXED_YEARS';
            } elseif ($durYears !== null && $rawDurType === '') {
                $durType = 'FIXED_YEARS';
            } else {
                $durType = 'LIFETIME';
                $durYears = null;
            }

            $rawEarnedMonthly = self::firstScalar($item, ['earned_monthly_pension_sek', 'fixed_monthly_payout_sek', 'monthly_pension_sek']);
            $earnedMonthlySek = $rawEarnedMonthly !== '' ? BankRowNormalizer::normalizeAmount($rawEarnedMonthly) : null;

            if ($institution === '') {
                $errors[] = 'Saknar pensionsbolag/institut.';
            }
            if ($valueDate === null) {
                $errors[] = 'Ogiltigt eller saknat värdedatum (förväntat YYYY-MM-DD).';
            }
            if ($capitalSek === null || DecimalMath::compare($capitalSek, '0.00', 2) <= 0) {
                $errors[] = 'Kapital måste vara större än 0 kr.';
            }

            $sanitized[] = [
                'row_no'                       => $rowNo,
                'institution'                  => $institution,
                'product_name'                 => $productName,
                'account_identifier'           => $accountIdentifier,
                'pension_category'             => $pensionCategory,
                'pension_subtype'              => $pensionSubtype,
                'capital_sek'                  => $capitalSek,
                'value_date'                   => $valueDate,
                'agreed_payout_start_month'    => $payoutStartMonth,
                'agreed_payout_duration_type'  => $durType,
                'agreed_payout_duration_years' => $durYears,
                'earned_monthly_pension_sek'   => $earnedMonthlySek,
                'funds'                        => $funds,
                'validation_errors'            => $errors,
                'is_valid'                     => $errors === [],
            ];
        }

        return $sanitized;
    }

    /**
     * @param array<mixed> $rawFunds
     * @return list<array<string, mixed>>
     */
    private static function sanitizePensionFunds(array $rawFunds, ?string $defaultDate): array
    {
        $out = [];
        foreach ($rawFunds as $f) {
            if (!is_array($f)) {
                continue;
            }
            $nameRaw = self::firstScalar($f, ['fund_name', 'name', 'instrument_name']);
            $fundName = $nameRaw !== '' ? mb_substr(BankRowNormalizer::cleanDescription($nameRaw), 0, 160) : '';
            if ($fundName === '') {
                continue;
            }

            $isinRaw = strtoupper(preg_replace('/\s+/', '', self::firstScalar($f, ['isin'])) ?? '');
            $isin = preg_match('/^[A-Z]{2}[A-Z0-9]{10}$/', $isinRaw) === 1 ? $isinRaw : null;

            $valSek = BankRowNormalizer::normalizeAmount(self::firstScalar($f, ['value_sek', 'market_value_sek', 'value', 'amount'])) ?? '0.00';
            $units = self::normalizeDecimalSafe(self::firstScalar($f, ['units', 'quantity', 'shares']), 6) ?? '0.000000';
            $navPrice = self::normalizeDecimalSafe(self::firstScalar($f, ['nav_price', 'price', 'price_native', 'course']), 6);

            $rawDate = self::firstScalar($f, ['value_date', 'date']);
            $fundDate = ($rawDate !== '' ? BankRowNormalizer::normalizeDate($rawDate) : null) ?? $defaultDate;

            if ($navPrice === null && DecimalMath::compare($units, '0', 6) > 0 && DecimalMath::compare($valSek, '0', 2) > 0) {
                $navPrice = DecimalMath::div($valSek, $units, 6);
            }

            // Ignorera 0-andelsrader som inte har något värde
            if (DecimalMath::compare($units, '0', 6) <= 0 && DecimalMath::compare($valSek, '0', 2) <= 0) {
                continue;
            }

            $out[] = [
                'fund_name'  => $fundName,
                'isin'       => $isin,
                'value_sek'  => $valSek,
                'units'      => $units,
                'nav_price'  => $navPrice ?? '0.000000',
                'value_date' => $fundDate,
            ];
        }
        return $out;
    }

    /**
     * Deterministisk `bcmath`-kontroll (`Zero AI Math`) för `PENSION_SNAPSHOT`:
     *   1. Kontrollerar giltigt kapital > 0, värdedatum och bolagsnamn per försäkring.
     *   2. För fondkonton med `funds[]`: summerar `fund.value_sek` och jämför mot `capital_sek`
     *      (tolerans ≤ 5 kr per fondrad p.g.a. helkronorsavrundning).
     *   3. Verifierar att `units * nav_price` rimligtvis matchar `value_sek` (tolerans max(5 kr, 1 %)).
     *   4. Om `document_total_sek` finns: summerar alla `capital_sek` och jämför mot dokumentsumman.
     *
     * @param list<array<string, mixed>> $pensionAccounts
     * @return array<string, mixed>
     */
    public static function verifyPensionSnapshot(array $pensionAccounts, ?string $documentTotalSek = null): array
    {
        if ($pensionAccounts === []) {
            return [
                'status'                => 'MISMATCH',
                'check_type'            => 'PENSION_SNAPSHOT',
                'order'                 => null,
                'checked_transitions'   => 0,
                'checked_fund_accounts' => 0,
                'checked_total'         => false,
                'accounts_sum_sek'      => '0.00',
                'document_total_sek'    => $documentTotalSek,
                'mismatches'            => [
                    [
                        'type'    => 'NO_ACCOUNTS',
                        'row_no'  => 0,
                        'message' => 'Inga pensionskonton extraherades ur dokumentet.',
                    ],
                ],
                'message'               => 'Inga pensionskonton kunde läsas ut ur dokumentet — justera mallen och testa igen.',
            ];
        }

        $mismatches = [];
        $accountsSum = '0.00';
        $checkedFundAccounts = 0;

        foreach ($pensionAccounts as $idx => $acc) {
            if (!is_array($acc)) {
                continue;
            }
            $rowNo = (int) ($acc['row_no'] ?? ($idx + 1));
            $label = trim(((string) ($acc['institution'] ?? '')) . ' ' . ((string) ($acc['product_name'] ?? '')));
            if ($label === '') {
                $label = 'Konto #' . $rowNo;
            }

            $capRaw = isset($acc['capital_sek']) && is_scalar($acc['capital_sek']) ? (string) $acc['capital_sek'] : '';
            $cap = $capRaw !== '' ? BankRowNormalizer::normalizeAmount($capRaw) : null;
            $valDate = isset($acc['value_date']) && is_string($acc['value_date']) ? trim($acc['value_date']) : '';
            $inst = isset($acc['institution']) && is_string($acc['institution']) ? trim($acc['institution']) : '';

            if ($inst === '') {
                $mismatches[] = [
                    'type'    => 'ACCOUNT_INVALID',
                    'row_no'  => $rowNo,
                    'message' => sprintf('%s saknar pensionsbolag/institut.', $label),
                ];
            }
            if ($valDate === '' || BankRowNormalizer::normalizeDate($valDate) === null) {
                $mismatches[] = [
                    'type'    => 'ACCOUNT_INVALID',
                    'row_no'  => $rowNo,
                    'message' => sprintf('%s saknar giltigt värdedatum.', $label),
                ];
            }
            if ($cap === null || DecimalMath::compare($cap, '0.00', 2) <= 0) {
                $mismatches[] = [
                    'type'    => 'ACCOUNT_INVALID',
                    'row_no'  => $rowNo,
                    'message' => sprintf('%s saknar giltigt kapital (> 0 kr).', $label),
                ];
                continue;
            }

            $accountsSum = DecimalMath::add($accountsSum, $cap, 2);

            $funds = is_array($acc['funds'] ?? null) ? $acc['funds'] : [];
            if ($funds !== []) {
                $checkedFundAccounts++;
                $fundSum = '0.00';
                foreach ($funds as $f) {
                    if (!is_array($f)) {
                        continue;
                    }
                    $fName = (string) ($f['fund_name'] ?? 'Fond');
                    $fVal = BankRowNormalizer::normalizeAmount((string) ($f['value_sek'] ?? '0')) ?? '0.00';
                    $fUnits = self::normalizeDecimalSafe((string) ($f['units'] ?? '0'), 6) ?? '0.000000';
                    $fNav = self::normalizeDecimalSafe((string) ($f['nav_price'] ?? '0'), 6) ?? '0.000000';

                    $fundSum = DecimalMath::add($fundSum, $fVal, 2);

                    if (DecimalMath::compare($fUnits, '0', 6) > 0
                        && DecimalMath::compare($fNav, '0', 6) > 0
                        && DecimalMath::compare($fVal, '0', 2) > 0
                    ) {
                        $impliedVal = DecimalMath::mul($fUnits, $fNav, 2);
                        $unitDiff = DecimalMath::abs(DecimalMath::sub($impliedVal, $fVal, 2), 2);
                        $onePct = DecimalMath::mul($fVal, '0.01', 2);
                        $unitTol = DecimalMath::compare($onePct, '5.00', 2) > 0 ? $onePct : '5.00';

                        if (DecimalMath::compare($unitDiff, $unitTol, 2) > 0) {
                            $mismatches[] = [
                                'type'           => 'FUND_UNIT_NAV_MISMATCH',
                                'row_no'         => $rowNo,
                                'fund_name'      => $fName,
                                'expected_value' => $impliedVal,
                                'actual_value'   => $fVal,
                                'diff'           => DecimalMath::sub($fVal, $impliedVal, 2),
                                'message'        => sprintf(
                                    '%s — %s: andelar × kurs (%s kr) avviker från fondvärde (%s kr).',
                                    $label,
                                    $fName,
                                    $impliedVal,
                                    $fVal
                                ),
                            ];
                        }
                    }
                }

                $fundTol = DecimalMath::mul('5.00', (string) max(1, count($funds)), 2);
                $capDiff = DecimalMath::abs(DecimalMath::sub($fundSum, $cap, 2), 2);
                if (DecimalMath::compare($capDiff, $fundTol, 2) > 0) {
                    $mismatches[] = [
                        'type'           => 'FUND_SUM_MISMATCH',
                        'row_no'         => $rowNo,
                        'expected_total' => $cap,
                        'actual_total'   => $fundSum,
                        'diff'           => DecimalMath::sub($fundSum, $cap, 2),
                        'message'        => sprintf(
                            '%s: fondsumma (%s kr) avviker från kontokapital (%s kr) med %s kr.',
                            $label,
                            $fundSum,
                            $cap,
                            DecimalMath::sub($fundSum, $cap, 2)
                        ),
                    ];
                }
            }
        }

        $checkedTotal = false;
        $normDocTotal = $documentTotalSek !== null ? BankRowNormalizer::normalizeAmount($documentTotalSek) : null;
        if ($normDocTotal !== null && DecimalMath::compare($normDocTotal, '0.00', 2) > 0) {
            $checkedTotal = true;
            $totalTol = DecimalMath::mul('5.00', (string) max(1, count($pensionAccounts)), 2);
            $totalDiff = DecimalMath::abs(DecimalMath::sub($accountsSum, $normDocTotal, 2), 2);
            if (DecimalMath::compare($totalDiff, $totalTol, 2) > 0) {
                $diffSigned = DecimalMath::sub($accountsSum, $normDocTotal, 2);
                $mismatches[] = [
                    'type'           => 'DOCUMENT_TOTAL_MISMATCH',
                    'row_no'         => 0,
                    'expected_total' => $normDocTotal,
                    'actual_total'   => $accountsSum,
                    'diff'           => $diffSigned,
                    'message'        => sprintf(
                        'Summan av försäkringarna (%s kr) avviker från dokumentets totalsumma (%s kr) med %s kr. Kontrollera om en försäkring missats eller om fel beloppskolumn (t.ex. Summa inbetald pension) lästs in.',
                        $accountsSum,
                        $normDocTotal,
                        $diffSigned
                    ),
                ];
            }
        }

        $checkedCount = $checkedFundAccounts + ($checkedTotal ? 1 : 0);

        if ($mismatches !== []) {
            return [
                'status'                => 'MISMATCH',
                'check_type'            => 'PENSION_SNAPSHOT',
                'order'                 => null,
                'checked_transitions'   => $checkedCount,
                'checked_fund_accounts' => $checkedFundAccounts,
                'checked_total'         => $checkedTotal,
                'accounts_sum_sek'      => $accountsSum,
                'document_total_sek'    => $normDocTotal,
                'mismatches'            => $mismatches,
                'message'               => (string) $mismatches[0]['message'],
            ];
        }

        return [
            'status'                => 'VERIFIED',
            'check_type'            => 'PENSION_SNAPSHOT',
            'order'                 => null,
            'checked_transitions'   => $checkedCount,
            'checked_fund_accounts' => $checkedFundAccounts,
            'checked_total'         => $checkedTotal,
            'accounts_sum_sek'      => $accountsSum,
            'document_total_sek'    => $normDocTotal,
            'mismatches'            => [],
            'message'               => $checkedTotal
                ? sprintf('Pensionskontroll verifierad (bcmath): %d försäkringar summerar till %s kr och stämmer mot dokumentsumman.', count($pensionAccounts), $accountsSum)
                : sprintf('Pensionskontroll verifierad (bcmath): %d försäkringar kontrollerade (%s kr).', count($pensionAccounts), $accountsSum),
        ];
    }

    /**
     * Saniterar, normaliserar och validerar rader för icke-pensionsdomänerna.
     *
     * @param array<mixed> $rawRows
     * @return list<array<string, mixed>>
     */
    public static function sanitizeRows(
        array $rawRows,
        string $targetDomain,
        ?string $defaultSnapshotDate = null,
        bool $invertAmountSign = false
    ): array {
        $domain = in_array($targetDomain, self::ALLOWED_DOMAINS, true)
            ? $targetDomain
            : 'BANK_TRANSACTIONS';
        $sanitized = [];
        $rowNo = 0;

        foreach ($rawRows as $item) {
            if (!is_array($item)) {
                continue;
            }
            $rowNo++;
            $errors = [];

            $rawDate = self::firstScalar($item, ['date', 'booking_date', 'transaction_date', 'snapshot_date', 'balance_date']);
            $date = $rawDate !== '' ? BankRowNormalizer::normalizeDate($rawDate) : null;
            if ($date === null && $defaultSnapshotDate !== null && in_array($domain, ['INVESTMENT_POSITIONS', 'ACCOUNT_BALANCES'], true)) {
                $date = $defaultSnapshotDate;
            }

            $rawValueDate = self::firstScalar($item, ['value_date']);
            $valueDate = $rawValueDate !== '' ? BankRowNormalizer::normalizeDate($rawValueDate) : null;

            $rawDesc = self::firstScalar($item, ['description', 'text', 'note', 'memo', 'instrument_name']);
            $description = $rawDesc !== '' ? BankRowNormalizer::cleanDescription($rawDesc) : '';

            $rawInstrument = self::firstScalar($item, ['instrument_name', 'description', 'name']);
            $instrumentName = $rawInstrument !== '' ? BankRowNormalizer::cleanDescription($rawInstrument) : '';

            $rawAcct = self::firstScalar($item, ['account_identifier', 'account', 'account_no']);
            $accountIdentifier = $rawAcct !== '' ? mb_substr(trim($rawAcct), 0, 80) : null;

            $rawCurrency = strtoupper(self::firstScalar($item, ['currency']));
            $currency = preg_match('/^[A-Z]{3}$/', $rawCurrency) === 1 ? $rawCurrency : 'SEK';

            $rawFx = self::firstScalar($item, ['fx_rate']);
            $fxRate = self::normalizeDecimalSafe($rawFx, 6);

            $rawAmount = self::firstScalar($item, ['amount', 'amount_sek', 'market_value_sek', 'balance_sek']);
            if ($domain === 'ACCOUNT_BALANCES') {
                $rawBalCandidate = self::firstScalar($item, ['balance_sek', 'balance', 'amount', 'amount_sek']);
                $amount = $rawBalCandidate !== '' ? BankRowNormalizer::normalizeAmount($rawBalCandidate) : null;
                $balance = $amount;
            } elseif ($domain === 'INVESTMENT_POSITIONS') {
                $rawMv = self::firstScalar($item, ['market_value_sek', 'amount_sek', 'amount', 'balance_sek']);
                $amount = $rawMv !== '' ? BankRowNormalizer::normalizeAmount($rawMv) : null;
                $balance = null;
            } else {
                $amount = $rawAmount !== '' ? BankRowNormalizer::normalizeAmount($rawAmount) : null;
                $rawBalance = self::firstScalar($item, ['balance', 'running_balance_sek', 'balance_sek']);
                $balance = $rawBalance !== '' ? BankRowNormalizer::normalizeAmount($rawBalance) : null;
            }

            if ($invertAmountSign && $amount !== null && $domain !== 'INVESTMENT_POSITIONS') {
                $amount = DecimalMath::negate($amount, 2);
            }

            $isinRaw = strtoupper(preg_replace('/\s+/', '', self::firstScalar($item, ['isin'])) ?? '');
            $isin = preg_match('/^[A-Z]{2}[A-Z0-9]{10}$/', $isinRaw) === 1 ? $isinRaw : null;

            $brokerTypeRaw = mb_substr(trim(self::firstScalar($item, ['broker_type_raw', 'transaction_type'])), 0, 80);
            $behaviorCodeRaw = strtoupper(trim(self::firstScalar($item, ['canonical_behavior_code'])));
            $behaviorCode = in_array($behaviorCodeRaw, self::ALLOWED_BEHAVIOR_CODES, true) ? $behaviorCodeRaw : null;

            $quantity = self::normalizeDecimalSafe(self::firstScalar($item, ['quantity', 'volume']), 6);
            $priceNative = self::normalizeDecimalSafe(self::firstScalar($item, ['price_native', 'market_price_native', 'price']), 6);
            $avgCostSek = self::normalizeDecimalSafe(self::firstScalar($item, ['avg_cost_sek', 'gav_sek']), 6);
            $feeSek = self::normalizeDecimalSafe(self::firstScalar($item, ['fee_sek', 'courtage', 'fee']), 2);
            $assetType = strtoupper(trim(self::firstScalar($item, ['asset_type'])));
            if ($assetType === '') {
                $assetType = 'OTHER';
            }

            if ($date === null) {
                $errors[] = 'Ogiltigt eller saknat datum (förväntat YYYY-MM-DD).';
            }

            if ($domain === 'BANK_TRANSACTIONS') {
                if ($amount === null) {
                    $errors[] = 'Ogiltigt eller saknat belopp.';
                }
                if ($description === '') {
                    $description = 'Utan beskrivning';
                }
            } elseif ($domain === 'ACCOUNT_BALANCES') {
                if ($balance === null) {
                    $errors[] = 'Ogiltigt eller saknat saldo.';
                }
            } elseif ($domain === 'INVESTMENT_TRANSACTIONS') {
                if ($amount === null && $quantity === null) {
                    $errors[] = 'Saknar både belopp och antal.';
                }
                if ($instrumentName === '') {
                    $instrumentName = $description !== '' ? $description : 'Okänt värdepapper';
                }
            } elseif ($domain === 'INVESTMENT_POSITIONS') {
                if ($amount === null) {
                    $errors[] = 'Ogiltigt eller saknat marknadsvärde.';
                }
                if ($instrumentName === '') {
                    $instrumentName = $description !== '' ? $description : 'Okänt innehav';
                }
            }

            $sanitized[] = [
                'row_no'                  => $rowNo,
                'date'                    => $date,
                'value_date'              => $valueDate,
                'description'             => $description,
                'instrument_name'         => $instrumentName,
                'amount'                  => $amount,
                'balance'                 => $balance,
                'account_identifier'      => $accountIdentifier,
                'broker_type_raw'         => $brokerTypeRaw !== '' ? $brokerTypeRaw : null,
                'canonical_behavior_code' => $behaviorCode,
                'isin'                    => $isin,
                'quantity'                => $quantity,
                'price_native'            => $priceNative,
                'avg_cost_sek'            => $avgCostSek,
                'fee_sek'                 => $feeSek ?? '0.00',
                'currency'                => $currency,
                'fx_rate'                 => $fxRate,
                'asset_type'              => $assetType,
                'validation_errors'       => $errors,
                'is_valid'                => $errors === [],
            ];
        }

        return $sanitized;
    }

    /**
     * Deterministisk bcmath-saldokontroll (`Zero AI Math`) för BANK_TRANSACTIONS.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public static function verifyRunningBalances(array $rows, string $targetDomain = 'BANK_TRANSACTIONS'): array
    {
        if (strtoupper($targetDomain) !== 'BANK_TRANSACTIONS') {
            return [
                'status'              => 'NOT_APPLICABLE',
                'order'               => null,
                'checked_transitions' => 0,
                'mismatches'          => [],
                'message'             => 'Saldokontroll ej tillämplig för denna måldomän.',
            ];
        }

        /** @var list<array{row_no: int, date: string|null, amount: string, balance: string}> $items */
        $items = [];
        foreach ($rows as $idx => $r) {
            if (!is_array($r)) {
                continue;
            }
            $amtRaw = isset($r['amount']) && is_scalar($r['amount']) ? trim((string) $r['amount']) : '';
            $balRaw = isset($r['balance']) && is_scalar($r['balance']) ? trim((string) $r['balance']) : '';
            if ($amtRaw === '' || $balRaw === '') {
                continue;
            }
            $amt = BankRowNormalizer::normalizeAmount($amtRaw);
            $bal = BankRowNormalizer::normalizeAmount($balRaw);
            if ($amt === null || $bal === null) {
                continue;
            }
            $items[] = [
                'row_no'  => (int) ($r['row_no'] ?? ($idx + 1)),
                'date'    => isset($r['date']) && is_string($r['date']) ? $r['date'] : null,
                'amount'  => $amt,
                'balance' => $bal,
            ];
        }

        $count = count($items);
        if ($count < 2) {
            return [
                'status'              => 'NOT_APPLICABLE',
                'order'               => null,
                'checked_transitions' => 0,
                'mismatches'          => [],
                'message'             => 'Saldokontroll ej tillämplig (färre än 2 rader med både belopp och saldo).',
            ];
        }

        $transitions = $count - 1;

        $newestMismatches = [];
        for ($i = 0; $i < $transitions; $i++) {
            $expected = DecimalMath::add($items[$i + 1]['balance'], $items[$i]['amount'], 2);
            $actual = $items[$i]['balance'];
            if (DecimalMath::compare($expected, $actual, 2) !== 0) {
                $newestMismatches[] = [
                    'row_no'           => $items[$i]['row_no'],
                    'date'             => $items[$i]['date'],
                    'expected_balance' => $expected,
                    'actual_balance'   => $actual,
                    'diff'             => DecimalMath::sub($actual, $expected, 2),
                ];
            }
        }

        if ($newestMismatches === []) {
            return [
                'status'              => 'VERIFIED',
                'order'               => 'NEWEST_FIRST',
                'checked_transitions' => $transitions,
                'mismatches'          => [],
                'message'             => sprintf('Saldokontroll verifierad (bcmath): alla %d saldoövergångar stämmer exakt på öret (nyast först).', $transitions),
            ];
        }

        $oldestMismatches = [];
        for ($i = 1; $i < $count; $i++) {
            $expected = DecimalMath::add($items[$i - 1]['balance'], $items[$i]['amount'], 2);
            $actual = $items[$i]['balance'];
            if (DecimalMath::compare($expected, $actual, 2) !== 0) {
                $oldestMismatches[] = [
                    'row_no'           => $items[$i]['row_no'],
                    'date'             => $items[$i]['date'],
                    'expected_balance' => $expected,
                    'actual_balance'   => $actual,
                    'diff'             => DecimalMath::sub($actual, $expected, 2),
                ];
            }
        }

        if ($oldestMismatches === []) {
            return [
                'status'              => 'VERIFIED',
                'order'               => 'OLDEST_FIRST',
                'checked_transitions' => $transitions,
                'mismatches'          => [],
                'message'             => sprintf('Saldokontroll verifierad (bcmath): alla %d saldoövergångar stämmer exakt på öret (äldst först).', $transitions),
            ];
        }

        if (count($oldestMismatches) < count($newestMismatches)) {
            $chosenOrder = 'OLDEST_FIRST';
            $chosenMismatches = $oldestMismatches;
        } else {
            $chosenOrder = 'NEWEST_FIRST';
            $chosenMismatches = $newestMismatches;
        }

        $rowList = implode(', ', array_map(static fn (array $m): string => (string) $m['row_no'], $chosenMismatches));
        return [
            'status'              => 'MISMATCH',
            'order'               => $chosenOrder,
            'checked_transitions' => $transitions,
            'mismatches'          => $chosenMismatches,
            'message'             => sprintf(
                'Saldoavvikelse på rad %s — kontrollera och rätta belopp eller saldo innan import.',
                $rowList
            ),
        ];
    }

    /**
     * Validerar faktisk MIME-typ via finfo (primärt) eller strikta magic-bytes i ren PHP.
     */
    public static function detectMimeType(string $filePath): string
    {
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                try {
                    $mime = finfo_file($finfo, $filePath);
                } finally {
                    finfo_close($finfo);
                }
                if (is_string($mime)) {
                    $normalized = strtolower(trim($mime));
                    return $normalized === 'image/jpg' ? 'image/jpeg' : $normalized;
                }
            }
        }

        $fh = @fopen($filePath, 'rb');
        if ($fh === false) {
            return '';
        }
        try {
            $head = fread($fh, 16);
        } finally {
            fclose($fh);
        }
        if (!is_string($head) || $head === '') {
            return '';
        }

        if (str_starts_with($head, '%PDF-')) {
            return 'application/pdf';
        }
        if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (strlen($head) >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return '';
    }

    /**
     * Slår samman ev. nästlat `extracted_document`-objekt med yttre fält och bevarar
     * kombinerade `uncertainties` + `warnings` från båda nivåerna.
     *
     * @param array<string, mixed> $rawDoc
     * @return array<string, mixed>
     */
    private static function mergeDocumentWithExtractedPayload(array $rawDoc): array
    {
        if (!is_array($rawDoc['extracted_document'] ?? null)) {
            return $rawDoc;
        }

        $outerWarnings = self::collectNormalizedWarnings($rawDoc);
        $inner = $rawDoc['extracted_document'];
        $innerWarnings = self::collectNormalizedWarnings($inner);
        $merged = array_merge($rawDoc, $inner);

        $combined = [];
        foreach (array_merge($outerWarnings, $innerWarnings) as $msg) {
            if (!in_array($msg, $combined, true)) {
                $combined[] = $msg;
            }
        }
        $merged['uncertainties'] = $combined;
        unset($merged['warnings']);

        return $merged;
    }

    /**
     * Samlar och PII-tvättar varnings-/osäkerhetslistor från både `uncertainties` och `warnings`
     * (accepterar array eller enskild sträng).
     *
     * @param array<string, mixed> $raw
     * @return list<string>
     */
    private static function collectNormalizedWarnings(array $raw): array
    {
        $items = [];
        foreach (['uncertainties', 'warnings'] as $key) {
            if (!array_key_exists($key, $raw) || $raw[$key] === null) {
                continue;
            }
            $val = $raw[$key];
            if (is_array($val)) {
                foreach ($val as $entry) {
                    if (!is_scalar($entry)) {
                        continue;
                    }
                    $str = trim(PiiScrubber::scrubString((string) $entry));
                    if ($str !== '') {
                        $str = mb_substr($str, 0, 240);
                        if (!in_array($str, $items, true)) {
                            $items[] = $str;
                        }
                    }
                }
            } elseif (is_scalar($val)) {
                $str = trim(PiiScrubber::scrubString((string) $val));
                if ($str !== '') {
                    $str = mb_substr($str, 0, 240);
                    if (!in_array($str, $items, true)) {
                        $items[] = $str;
                    }
                }
            }
        }
        return $items;
    }

    public static function cleanFilename(string $originalFilename): string
    {
        $base = basename(str_replace('\\', '/', $originalFilename));
        $scrubbed = PiiScrubber::scrubString($base);
        $clean = preg_replace('/[^\p{L}\p{N}._\-\s()]+/u', '_', $scrubbed) ?? 'dokument';
        $clean = trim($clean);
        return $clean !== '' ? mb_substr($clean, 0, 180) : 'dokument';
    }

    private static function normalizeYearMonth(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})(?:-\d{2})?$/', $trimmed, $m) === 1) {
            $month = (int) $m[2];
            return ($month >= 1 && $month <= 12) ? ($m[1] . '-' . $m[2]) : null;
        }
        if (preg_match('/(\d{4})\s*[,\/\s]\s*([a-zåäö]+)/iu', $trimmed, $m) === 1) {
            $mKey = mb_strtolower($m[2], 'UTF-8');
            if (isset(self::SWEDISH_MONTHS[$mKey])) {
                return $m[1] . '-' . self::SWEDISH_MONTHS[$mKey];
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $keys
     */
    private static function firstScalar(array $row, array $keys): string
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $row) && $row[$k] !== null && is_scalar($row[$k])) {
                $val = trim((string) $row[$k]);
                if ($val !== '') {
                    return $val;
                }
            }
        }
        return '';
    }

    private static function normalizeDecimalSafe(string $raw, int $scale): ?string
    {
        $val = str_replace(["\u{00A0}", "\u{202F}", "\u{2212}", "\u{2013}", "\u{2014}"], [' ', ' ', '-', '-', '-'], trim($raw));
        $val = preg_replace('/\s*(?:SEK|EUR|USD|kr\.?|:-)\s*$/iu', '', $val) ?? $val;
        $val = trim($val);
        if ($val === '') {
            return null;
        }
        try {
            return DecimalMath::normalize($val, $scale);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
