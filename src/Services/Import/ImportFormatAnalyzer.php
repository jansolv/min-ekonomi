<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use PDO;

/**
 * Orkestrerar AI-assisterad formatanalys via MindStudio (`analyze_import_format`)
 * med strikt PII-tvätt (typade platshållare) och defensiv sanitisering av AI-svaret i PHP.
 */
final class ImportFormatAnalyzer
{
    public const CANONICAL_BEHAVIOR_CODES = [
        'BUY',
        'SELL',
        'DIVIDEND',
        'WITHHOLDING_TAX',
        'FOREIGN_TAX_REFUND',
        'TAX_REFUND',
        'WITHHOLDING_TAX_REFUND',
        'PRELIMINARY_TAX',
        'ACCOUNT_TAX',
        'INTEREST_INCOME',
        'LENDING_INTEREST',
        'MARGIN_INTEREST',
        'CASH_DEPOSIT',
        'CASH_WITHDRAWAL',
        'INTERNAL_TRANSFER',
        'SPLIT',
        'REVERSE_SPLIT',
        'REDEMPTION',
        'REDEMPTION_CASH',
        'RIGHTS_ISSUE',
        'SUBSCRIPTION',
        'SPINOFF',
        'MERGER',
        'NAME_OR_ISIN_CHANGE',
        'SECURITY_TRANSFER',
        'FUND_SWITCH',
        'OTHER_FEE_OR_ADJUSTMENT',
    ];

    public const VALID_ACCOUNT_CATEGORIES = [
        'LIQUID_BANK',
        'CREDIT_CARD',
        'INVESTMENT',
        'PENSION',
        'RECEIVABLE',
        'LIABILITY',
        'MANUAL_ASSET',
    ];

    private MindStudioClient $client;

    public function __construct(?PDO $pdo = null, ?MindStudioClient $client = null)
    {
        $this->client = $client ?? new MindStudioClient($pdo);
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /**
     * Analyserar en okänd eller ändrad fil via MindStudio och sanitiserar svaret defensivt i PHP.
     *
     * @param array<string, mixed> $extracted Resultat från TabularFileExtractor::extract()
     * @param array<string, mixed>|null $existingProfileHint
     * @return array{
     *   success: bool,
     *   error: ?string,
     *   proposal: ?array<string, mixed>,
     *   usage: ?array<string, mixed>,
     *   model_name: ?string
     * }
     */
    public function analyze(
        TenantContext $ctx,
        array $extracted,
        ?array $existingProfileHint = null
    ): array {
        if (!$this->client->isConfigured()) {
            return [
                'success'    => false,
                'error'      => 'MindStudio API är inte konfigurerat i config/.env.php.',
                'proposal'   => null,
                'usage'      => null,
                'model_name' => null,
            ];
        }

        $rows = is_array($extracted['rows'] ?? null) ? $extracted['rows'] : [];
        $fileKind = (string) ($extracted['file_kind'] ?? 'CSV');
        $sampleLimit = $fileKind === 'PDF_TEXT' ? 20 : 15;
        $sampleSlice = array_slice($rows, 0, $sampleLimit);
        $scrubbedSampleRows = PiiScrubber::scrubForFormatAnalysis($sampleSlice);

        // Extrahera PII-tvättad footer_hint så AI kan identifiera banken även när loggan är en bild
        $footerHint = [];
        $rawFooterLines = is_array($extracted['footer_lines'] ?? null) ? $extracted['footer_lines'] : [];
        foreach ($rawFooterLines as $fl) {
            $flStr = trim((string) $fl);
            if ($flStr === '') {
                continue;
            }
            if (preg_match('/\b(?:bank|aktiebolag|ab|org\.?\s*nr|säte|sparbank|\(publ\)|finans)\b/iu', $flStr) === 1) {
                $footerHint[] = mb_substr(PiiScrubber::scrubString($flStr), 0, 160);
                if (count($footerHint) >= 5) {
                    break;
                }
            }
        }

        $fileMetadata = [
            'filename_clean'     => (string) ($extracted['filename_clean'] ?? 'import.csv'),
            'file_kind'          => $fileKind,
            'delimiter'          => $extracted['delimiter'] ?? null,
            'sheet_names'        => $extracted['sheet_names'] ?? [],
            'active_sheet'       => $extracted['active_sheet'] ?? null,
            'total_rows_in_file' => (int) ($extracted['total_rows_in_file'] ?? count($rows)),
            'page_count'         => (int) ($extracted['page_count'] ?? 1),
            'footer_hint'        => $footerHint,
        ];

        $schemaContext = [
            'domains'                  => ImportProfileMatcher::VALID_DOMAINS,
            'account_categories'       => self::VALID_ACCOUNT_CATEGORIES,
            'canonical_behavior_codes' => self::CANONICAL_BEHAVIOR_CODES,
            'existing_profile_hint'    => $existingProfileHint,
        ];

        try {
            $res = $this->client->analyzeImportFormat($ctx, $fileMetadata, $schemaContext, $scrubbedSampleRows);
            $rawResult = $res['import_format_result'];
            $sanitized = $this->sanitizeAiResult($rawResult, $rows, $scrubbedSampleRows);

            return [
                'success'    => true,
                'error'      => null,
                'proposal'   => $sanitized,
                'usage'      => $res['usage'] ?? null,
                'model_name' => (string) ($res['model_name'] ?? 'mindstudio'),
            ];
        } catch (\Throwable $e) {
            error_log('[MinEkonomi ImportFormatAnalyzer] ' . $e->getMessage());
            return [
                'success'    => false,
                'error'      => $e->getMessage(),
                'proposal'   => null,
                'usage'      => null,
                'model_name' => null,
            ];
        }
    }

    /**
     * Obligatorisk defensiv sanitisering av MindStudio-svaret i PHP:
     * 1. Validera target_domain & suggested_account_category mot strikta vitlistor.
     * 2. Filtrera column_map: ta bort null/tomma värden och alla kolumnnamn som inte ordagrant
     *    existerar på filens faktiska header_row_index (bevara parsing_rules.snapshot_date_*).
     * 3. Nollställ account_source.detected_placeholder om strängen inte ordagrant finns i det
     *    skickade PII-tvättade utdraget.
     * 4. Om uncertainties är icke-tom: kapsla confidence_pct till max 85 och sätt requires_confirmation = true.
     *
     * @param array<string, mixed> $raw
     * @param list<array{row_index: int, cells: list<string>}> $allRows
     * @param list<array<string, mixed>> $scrubbedSampleRows
     * @return array<string, mixed>
     */
    public function sanitizeAiResult(array $raw, array $allRows, array $scrubbedSampleRows): array
    {
        // 1. Vitlistor för domän och kontoklass
        $targetDomain = strtoupper(trim((string) ($raw['target_domain'] ?? 'BANK_TRANSACTIONS')));
        if (!in_array($targetDomain, ImportProfileMatcher::VALID_DOMAINS, true)) {
            $targetDomain = 'BANK_TRANSACTIONS';
        }

        $suggestedCat = strtoupper(trim((string) ($raw['suggested_account_category'] ?? '')));
        if (!in_array($suggestedCat, self::VALID_ACCOUNT_CATEGORIES, true)) {
            $suggestedCat = match ($targetDomain) {
                'INVESTMENT_TRANSACTIONS', 'INVESTMENT_POSITIONS' => 'INVESTMENT',
                'ACCOUNT_BALANCES'                                => 'LIQUID_BANK',
                default                                           => 'LIQUID_BANK',
            };
        }

        $sourceName = mb_substr(trim((string) ($raw['source_name'] ?? 'Okänd källa')), 0, 80);
        if ($sourceName === '') {
            $sourceName = 'Okänd källa';
        }

        // 2. Validera & auto-justera header_row_index innan column_map rensas mot faktiska rubriker
        $maxRowIdx = max(0, count($allRows) - 1);
        $headerRowIdx = isset($raw['header_row_index']) && is_numeric($raw['header_row_index'])
            ? (int) $raw['header_row_index']
            : ImportProfileMatcher::detectCandidateHeaderRowIndex($allRows);
        $headerRowIdx = max(0, min($maxRowIdx, $headerRowIdx));

        $rawColMap = is_array($raw['column_map'] ?? null) ? $raw['column_map'] : [];
        $colMapTargets = [];
        foreach ($rawColMap as $colName) {
            if (is_string($colName) && trim($colName) !== '') {
                $colMapTargets[] = mb_strtolower(trim($colName), 'UTF-8');
            }
        }
        $colMapTargets = array_values(array_unique($colMapTargets));

        $countMatchesAtRow = static function (array $rowHeaders, array $targetsLower): int {
            if ($rowHeaders === [] || $targetsLower === []) {
                return 0;
            }
            $hLower = [];
            foreach ($rowHeaders as $h) {
                $hl = mb_strtolower(trim($h), 'UTF-8');
                if ($hl !== '') {
                    $hLower[$hl] = true;
                }
            }
            $hits = 0;
            foreach ($targetsLower as $t) {
                if (isset($hLower[$t])) {
                    $hits++;
                }
            }
            return $hits;
        };

        $actualHeaders = ImportProfileMatcher::extractHeadersAtRow($allRows, $headerRowIdx);
        $autoAdjustedHeader = false;

        if (count($colMapTargets) >= 2 && $countMatchesAtRow($actualHeaders, $colMapTargets) < 2) {
            $bestIdx = $headerRowIdx;
            $bestHits = $countMatchesAtRow($actualHeaders, $colMapTargets);
            $scanLimit = min(25, $maxRowIdx);
            for ($candIdx = 0; $candIdx <= $scanLimit; $candIdx++) {
                $candHeaders = ImportProfileMatcher::extractHeadersAtRow($allRows, $candIdx);
                $hits = $countMatchesAtRow($candHeaders, $colMapTargets);
                if ($hits > $bestHits) {
                    $bestHits = $hits;
                    $bestIdx = $candIdx;
                }
            }
            if ($bestHits >= 2 && $bestIdx !== $headerRowIdx) {
                $headerRowIdx = $bestIdx;
                $actualHeaders = ImportProfileMatcher::extractHeadersAtRow($allRows, $headerRowIdx);
                $autoAdjustedHeader = true;
            }
        }

        $actualHeaderLookup = [];
        $actualHeaderLowerLookup = [];
        foreach ($actualHeaders as $h) {
            if ($h !== '') {
                $actualHeaderLookup[$h] = $h;
                $actualHeaderLowerLookup[mb_strtolower(trim($h), 'UTF-8')] = $h;
            }
        }

        $sanitizedColMap = [];
        foreach ($rawColMap as $canonicalKey => $colName) {
            $key = trim((string) $canonicalKey);
            if ($key === '' || $colName === null) {
                continue;
            }
            if (is_int($colName)) {
                if (isset($actualHeaders[$colName]) && $actualHeaders[$colName] !== '') {
                    $sanitizedColMap[$key] = $actualHeaders[$colName];
                }
                continue;
            }
            if (!is_string($colName)) {
                continue;
            }
            $trimmedCol = trim(BankRowNormalizer::stripBom($colName));
            if ($trimmedCol === '') {
                continue;
            }
            // Matcha exakt först, därefter skiftlägesokänsligt trimmat mot vald rubrikrad, sist numeriskt index
            if (isset($actualHeaderLookup[$trimmedCol])) {
                $sanitizedColMap[$key] = $actualHeaderLookup[$trimmedCol];
            } elseif (isset($actualHeaderLowerLookup[mb_strtolower($trimmedCol, 'UTF-8')])) {
                $sanitizedColMap[$key] = $actualHeaderLowerLookup[mb_strtolower($trimmedCol, 'UTF-8')];
            } elseif (ctype_digit($trimmedCol) && isset($actualHeaders[(int) $trimmedCol]) && $actualHeaders[(int) $trimmedCol] !== '') {
                $sanitizedColMap[$key] = $actualHeaders[(int) $trimmedCol];
            }
        }

        // Generell PHP-fallback för tydliga standardrubriker på BANK_TRANSACTIONS om något saknas efter sanitisering
        if ($targetDomain === 'BANK_TRANSACTIONS') {
            $hasDebitCredit = isset($sanitizedColMap['amount_debit']) || isset($sanitizedColMap['amount_credit']);
            foreach ($actualHeaders as $h) {
                $alias = BankRowNormalizer::canonicalizeHeaderAlias($h);
                if ($alias === null) {
                    continue;
                }
                if ($alias === 'amount' && ($hasDebitCredit || isset($sanitizedColMap['amount_sek']))) {
                    continue;
                }
                if (!isset($sanitizedColMap[$alias])) {
                    $sanitizedColMap[$alias] = $h;
                }
            }
        }

        // Normalisera kontokolumn-alias till kanoniska 'account' för investeringsdomäner
        foreach (['account_ref', 'account_name', 'external_account_ref', 'account_number'] as $acctAliasKey) {
            if (isset($sanitizedColMap[$acctAliasKey]) && !isset($sanitizedColMap['account'])) {
                $sanitizedColMap['account'] = $sanitizedColMap[$acctAliasKey];
            }
        }

        // Svensk standardrubrik-fallback för INVESTMENT_TRANSACTIONS (t.ex. Avanza 10/11/13-kolumners CSV)
        if ($targetDomain === 'INVESTMENT_TRANSACTIONS') {
            $invAliases = [
                'datum'                    => 'transaction_date',
                'transaktionsdatum'        => 'transaction_date',
                'konto'                    => 'account',
                'typ av transaktion'       => 'broker_type_raw',
                'transaktionstyp'          => 'broker_type_raw',
                'värdepapper/beskrivning'  => 'instrument_name',
                'värdepapper'              => 'instrument_name',
                'antal'                    => 'quantity',
                'kurs'                     => 'price_native',
                'belopp'                   => 'amount_sek',
                'transaktionsvaluta'       => 'transaction_currency',
                'courtage'                 => 'fee_sek',
                'valutakurs'               => 'fx_rate',
                'instrumentvaluta'         => 'instrument_currency',
                'valuta'                   => 'currency',
                'isin'                     => 'isin',
                'resultat'                 => 'realized_result_sek',
            ];
            foreach ($actualHeaders as $h) {
                $normH = BankRowNormalizer::normalizeHeader($h);
                if (isset($invAliases[$normH])) {
                    $canonical = $invAliases[$normH];
                    if (!isset($sanitizedColMap[$canonical])) {
                        $sanitizedColMap[$canonical] = $h;
                    }
                }
            }
        }

        // Bevara parsing_rules (inkl. snapshot_date_* och data_start_row_index)
        $rawRules = is_array($raw['parsing_rules'] ?? null) ? $raw['parsing_rules'] : [];
        $parsingRules = [
            'date_format'        => trim((string) ($rawRules['date_format'] ?? 'YYYY-MM-DD')) ?: 'YYYY-MM-DD',
            'decimal_separator'  => (($rawRules['decimal_separator'] ?? ',') === '.') ? '.' : ',',
            'invert_amount_sign' => !empty($rawRules['invert_amount_sign']),
        ];
        if (isset($rawRules['thousands_separator']) && is_string($rawRules['thousands_separator'])) {
            $parsingRules['thousands_separator'] = $rawRules['thousands_separator'];
        }
        if ($autoAdjustedHeader) {
            $parsingRules['data_start_row_index'] = $headerRowIdx + 1;
        } elseif (isset($rawRules['data_start_row_index']) && is_numeric($rawRules['data_start_row_index'])) {
            $parsingRules['data_start_row_index'] = max($headerRowIdx + 1, (int) $rawRules['data_start_row_index']);
        }
        if (isset($rawRules['skip_footer_patterns']) && is_array($rawRules['skip_footer_patterns'])) {
            $cleanPatterns = [];
            foreach ($rawRules['skip_footer_patterns'] as $pat) {
                if (is_string($pat) && trim($pat) !== '') {
                    $cleanPatterns[] = mb_substr(trim($pat), 0, 120);
                }
            }
            if ($cleanPatterns !== []) {
                $parsingRules['skip_footer_patterns'] = array_values(array_unique($cleanPatterns));
            }
        }
        if (isset($rawRules['snapshot_date_row_index']) && is_numeric($rawRules['snapshot_date_row_index'])) {
            $snapRowIdx = (int) $rawRules['snapshot_date_row_index'];
            if ($snapRowIdx >= 0 && $snapRowIdx <= $maxRowIdx) {
                $parsingRules['snapshot_date_row_index'] = $snapRowIdx;
            }
        }
        if (isset($rawRules['snapshot_date_col_index']) && is_numeric($rawRules['snapshot_date_col_index'])) {
            $snapColIdx = (int) $rawRules['snapshot_date_col_index'];
            if ($snapColIdx >= 0) {
                $parsingRules['snapshot_date_col_index'] = $snapColIdx;
            }
        }
        if (isset($rawRules['snapshot_date_pattern']) && is_string($rawRules['snapshot_date_pattern']) && trim($rawRules['snapshot_date_pattern']) !== '') {
            $parsingRules['snapshot_date_pattern'] = mb_substr(trim($rawRules['snapshot_date_pattern']), 0, 120);
        }

        // 3. Sanitera account_source.detected_placeholder mot skickat PII-tvättat utdrag
        $scrubbedTextBlob = json_encode($scrubbedSampleRows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        $rawAcctSrc = is_array($raw['account_source'] ?? null) ? $raw['account_source'] : [];
        $mode = strtoupper(trim((string) ($rawAcctSrc['mode'] ?? 'NONE')));
        if (!in_array($mode, ['COLUMN', 'METADATA_CELL', 'NONE'], true)) {
            $mode = 'NONE';
        }

        $accountSource = ['mode' => $mode];

        if ($mode === 'COLUMN') {
            $colName = isset($rawAcctSrc['column_name']) && is_string($rawAcctSrc['column_name'])
                ? trim(BankRowNormalizer::stripBom($rawAcctSrc['column_name']))
                : '';
            if ($colName !== '' && isset($actualHeaderLookup[$colName])) {
                $accountSource['column_name'] = $actualHeaderLookup[$colName];
            } elseif ($colName !== '' && isset($actualHeaderLowerLookup[mb_strtolower($colName, 'UTF-8')])) {
                $accountSource['column_name'] = $actualHeaderLowerLookup[mb_strtolower($colName, 'UTF-8')];
            } else {
                $accountSource['mode'] = 'NONE';
            }
        }
        if ($accountSource['mode'] === 'NONE' && $targetDomain === 'INVESTMENT_TRANSACTIONS') {
            if (isset($sanitizedColMap['account'])) {
                $accountSource = [
                    'mode'        => 'COLUMN',
                    'column_name' => $sanitizedColMap['account'],
                ];
            } elseif (isset($actualHeaderLowerLookup['konto'])) {
                $accountSource = [
                    'mode'        => 'COLUMN',
                    'column_name' => $actualHeaderLowerLookup['konto'],
                ];
            }
        }
        // Normalisera lång generisk AI-beskrivning till 'Avanza' när rubrikraden tydligt är Avanza-format
        if (isset($actualHeaderLowerLookup['värdepapper/beskrivning'], $actualHeaderLowerLookup['typ av transaktion'], $actualHeaderLowerLookup['courtage'])) {
            $srcLower = mb_strtolower($sourceName, 'UTF-8');
            if (mb_strlen($sourceName, 'UTF-8') > 28
                || str_contains($srcLower, 'bankfil')
                || str_contains($srcLower, 'värdepappersaffärer')
                || str_contains($srcLower, 'okänd källa')
            ) {
                $sourceName = 'Avanza';
            }
        }
        if ($mode === 'METADATA_CELL') {
            if (isset($rawAcctSrc['metadata_row_index']) && is_numeric($rawAcctSrc['metadata_row_index'])) {
                $accountSource['metadata_row_index'] = max(0, min($maxRowIdx, (int) $rawAcctSrc['metadata_row_index']));
            }
            if (isset($rawAcctSrc['metadata_col_index']) && is_numeric($rawAcctSrc['metadata_col_index'])) {
                $accountSource['metadata_col_index'] = max(0, (int) $rawAcctSrc['metadata_col_index']);
            }
        }

        if (isset($rawAcctSrc['detected_placeholder']) && is_string($rawAcctSrc['detected_placeholder'])) {
            $ph = trim($rawAcctSrc['detected_placeholder']);
            if ($ph !== '' && str_contains($scrubbedTextBlob, $ph)) {
                $accountSource['detected_placeholder'] = $ph;
            } else {
                $accountSource['detected_placeholder'] = null;
            }
        }

        // Sanitera value_mappings.transaction_type mot vitlista
        $rawMappings = is_array($raw['value_mappings'] ?? null) ? $raw['value_mappings'] : [];
        $valueMappings = [];
        if (isset($rawMappings['transaction_type']) && is_array($rawMappings['transaction_type'])) {
            $cleanTxMap = [];
            foreach ($rawMappings['transaction_type'] as $rawType => $canonCode) {
                $rt = trim((string) $rawType);
                $cc = strtoupper(trim((string) $canonCode));
                if ($rt !== '' && in_array($cc, self::CANONICAL_BEHAVIOR_CODES, true)) {
                    $cleanTxMap[$rt] = $cc;
                }
            }
            if ($cleanTxMap !== []) {
                $valueMappings['transaction_type'] = $cleanTxMap;
            }
        }

        // 4. Uncertainties -> kapsla konfidens till max 85 och kräv bekräftelse
        $rawUnc = is_array($raw['uncertainties'] ?? null) ? $raw['uncertainties'] : [];
        $uncertainties = [];
        foreach ($rawUnc as $u) {
            if (is_string($u) && trim($u) !== '') {
                $uncertainties[] = mb_substr(trim($u), 0, 200);
            }
        }

        $confidencePct = isset($raw['confidence_pct']) && is_numeric($raw['confidence_pct'])
            ? max(0, min(100, (int) round((float) $raw['confidence_pct'])))
            : 50;

        $requiresConfirmation = !empty($raw['requires_confirmation']);
        if ($uncertainties !== []) {
            $confidencePct = min(85, $confidencePct);
            $requiresConfirmation = true;
        }

        $summary = is_string($raw['summary'] ?? null)
            ? mb_substr(trim($raw['summary']), 0, 255)
            : '';

        return [
            'source_name'                => $sourceName,
            'target_domain'              => $targetDomain,
            'suggested_account_category' => $suggestedCat,
            'confidence_pct'             => $confidencePct,
            'requires_confirmation'      => $requiresConfirmation,
            'uncertainties'              => $uncertainties,
            'summary'                    => $summary,
            'profile_json'               => [
                'header_row_index' => $headerRowIdx,
                'expected_headers' => $actualHeaders,
                'column_map'       => $sanitizedColMap,
                'parsing_rules'    => $parsingRules,
                'account_source'   => $accountSource,
                'value_mappings'   => $valueMappings,
            ],
        ];
    }
}
