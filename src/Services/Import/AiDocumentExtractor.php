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
 * Spår 2 i den universella importmotorn:
 * Extraherar strukturerade rader från PDF-dokument och skärmdumpar (PNG, JPG, WebP)
 * via MindStudio-workflowet `extract_document_rows`, sanitiserar svaret defensivt,
 * raderar källfilen omedelbart (`unlink()`) och kör deterministisk bcmath-saldokontroll
 * (`Zero AI Math`).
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

    /** @var list<string> */
    public const ALLOWED_DOMAINS = [
        'BANK_TRANSACTIONS',
        'INVESTMENT_TRANSACTIONS',
        'INVESTMENT_POSITIONS',
        'ACCOUNT_BALANCES',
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
    ];

    private MindStudioClient $mindStudio;

    public function __construct(MindStudioClient $mindStudio)
    {
        $this->mindStudio = $mindStudio;
    }

    /**
     * Läser och validerar filstorlek + faktisk MIME-typ via finfo, base64-kodar i minnet,
     * raderar originalfilen OMEDELBART i try...finally innan AI-anropet, anropar
     * `extract_document_rows` och kör deterministisk bcmath-saldokontroll.
     *
     * @return array<string, mixed>
     */
    public function extractFromFile(TenantContext $ctx, string $tmpPath, string $originalFilename): array
    {
        $maxBytes = Config::isLoaded()
            ? max(1024, (int) Config::get('mindstudio.extract_max_file_bytes', self::DEFAULT_MAX_FILE_BYTES))
            : self::DEFAULT_MAX_FILE_BYTES;

        $mimeType = '';
        $fileKind = '';
        $fileHashSha256 = '';
        $fileBase64 = '';

        // Omedelbar filradering på disk oavsett utfall (även före externt AI-anrop).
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
            $fileBase64 = base64_encode($rawBytes);
            unset($rawBytes);
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }

        $filenameClean = self::cleanFilename($originalFilename);
        $aiResponse = $this->mindStudio->extractDocumentRows(
            $ctx,
            $fileBase64,
            $mimeType,
            $filenameClean,
            self::SCHEMA_CONTEXT
        );
        unset($fileBase64);

        $rawDoc = $aiResponse['extracted_document_result'] ?? [];
        if (!is_array($rawDoc)) {
            throw new RuntimeException('MindStudio returnerade ett ogiltigt dokumentobjekt.');
        }

        $sanitized = self::sanitizeExtractedDocument(
            $rawDoc,
            $fileKind,
            $mimeType,
            $filenameClean,
            $fileHashSha256
        );

        $sanitized['model_name'] = (string) ($aiResponse['model_name'] ?? 'mindstudio:extract_document_rows');
        $sanitized['usage'] = is_array($aiResponse['usage'] ?? null) ? $aiResponse['usage'] : [];
        $sanitized['billing_cost_usd'] = (string) ($sanitized['usage']['cost_usd'] ?? '0.000000');

        return $sanitized;
    }

    /**
     * Defensiv sanitisering och deterministisk bcmath-saldokontroll av ett
     * `extracted_document_result`-objekt från MindStudio.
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
        $uncertainties = [];
        if (isset($raw['uncertainties']) && is_array($raw['uncertainties'])) {
            foreach ($raw['uncertainties'] as $u) {
                $uStr = trim(PiiScrubber::scrubString((string) $u));
                if ($uStr !== '') {
                    $uncertainties[] = mb_substr($uStr, 0, 240);
                }
            }
        }

        // Vitlistvalidering av target_domain
        $rawDomain = strtoupper(trim((string) ($raw['target_domain'] ?? '')));
        if (in_array($rawDomain, self::ALLOWED_DOMAINS, true)) {
            $targetDomain = $rawDomain;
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
            $suggestedCategory = in_array($targetDomain, ['INVESTMENT_TRANSACTIONS', 'INVESTMENT_POSITIONS'], true)
                ? 'INVESTMENT'
                : 'LIQUID_BANK';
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

        $snapshotDateRaw = isset($raw['snapshot_date']) && is_scalar($raw['snapshot_date'])
            ? trim((string) $raw['snapshot_date'])
            : '';
        $snapshotDate = $snapshotDateRaw !== '' ? BankRowNormalizer::normalizeDate($snapshotDateRaw) : null;

        $confidencePct = max(0, min(100, (int) round((float) ($raw['confidence_pct'] ?? 0))));
        if ($uncertainties !== [] && $confidencePct > 85) {
            $confidencePct = 85;
        }

        $summary = isset($raw['summary']) && is_scalar($raw['summary'])
            ? mb_substr(PiiScrubber::scrubString(trim((string) $raw['summary'])), 0, 300)
            : '';

        $rawRows = isset($raw['rows']) && is_array($raw['rows']) ? $raw['rows'] : [];
        $rows = self::sanitizeRows($rawRows, $targetDomain, $snapshotDate, false);
        $balanceCheck = self::verifyRunningBalances($rows, $targetDomain);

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
            'confidence_pct'              => $confidencePct,
            'uncertainties'               => $uncertainties,
            'summary'                     => $summary,
            'rows'                        => $rows,
            'balance_check'               => $balanceCheck,
        ];
    }

    /**
     * Saniterar, normaliserar och validerar rader för vald måldomän.
     * Återanvänds både vid initial AI-extraktion och vid användarens live-redigering (`preview`/`commit`).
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

            // Datum (accepterar flexibla nyckelalias inkl. svenska textdatum)
            $rawDate = self::firstScalar($item, ['date', 'booking_date', 'transaction_date', 'snapshot_date', 'balance_date']);
            $date = $rawDate !== '' ? BankRowNormalizer::normalizeDate($rawDate) : null;
            if ($date === null && $defaultSnapshotDate !== null && in_array($domain, ['INVESTMENT_POSITIONS', 'ACCOUNT_BALANCES'], true)) {
                $date = $defaultSnapshotDate;
            }

            $rawValueDate = self::firstScalar($item, ['value_date']);
            $valueDate = $rawValueDate !== '' ? BankRowNormalizer::normalizeDate($rawValueDate) : null;

            // Beskrivning / värdepapper / notering
            $rawDesc = self::firstScalar($item, ['description', 'text', 'note', 'memo', 'instrument_name']);
            $description = $rawDesc !== '' ? BankRowNormalizer::cleanDescription($rawDesc) : '';

            $rawInstrument = self::firstScalar($item, ['instrument_name', 'description', 'name']);
            $instrumentName = $rawInstrument !== '' ? BankRowNormalizer::cleanDescription($rawInstrument) : '';

            // Kontoidentifierare (sparas rå internt i krypterad staging, maskas alltid i UI-svar)
            $rawAcct = self::firstScalar($item, ['account_identifier', 'account', 'account_no']);
            $accountIdentifier = $rawAcct !== '' ? mb_substr(trim($rawAcct), 0, 80) : null;

            // Valuta & FX
            $rawCurrency = strtoupper(self::firstScalar($item, ['currency']));
            $currency = preg_match('/^[A-Z]{3}$/', $rawCurrency) === 1 ? $rawCurrency : 'SEK';

            $rawFx = self::firstScalar($item, ['fx_rate']);
            $fxRate = self::normalizeDecimalSafe($rawFx, 6);

            // Belopp & saldo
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

            // Deterministisk teckenvändning (utan dubbel-invertering när anropet sker från oförändrade råvärden)
            if ($invertAmountSign && $amount !== null && $domain !== 'INVESTMENT_POSITIONS') {
                $amount = DecimalMath::negate($amount, 2);
            }

            // Värdepappersspecifika fält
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

            // Domänspecifik validering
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
     * Testar både ordningen:
     *   1. Nyast först:  balance[i] == balance[i+1] + amount[i]
     *   2. Äldst först:  balance[i] == balance[i-1] + amount[i]
     * Väljer ordningen med 0 avvikelser (nyast först prioriteras vid lika) eller färst avvikelser.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{
     *   status: string,
     *   order: string|null,
     *   checked_transitions: int,
     *   mismatches: list<array{
     *     row_no: int,
     *     date: string|null,
     *     expected_balance: string,
     *     actual_balance: string,
     *     diff: string
     *   }>,
     *   message: string
     * }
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

        // 1. Nyast först: balance[i] == balance[i+1] + amount[i]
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

        // 2. Äldst först: balance[i] == balance[i-1] + amount[i]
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

        // Välj den riktning som ger färst avvikelser (nyast först vid lika)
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
     * Validerar faktisk MIME-typ via finfo (primärt) eller strikta magic-bytes i ren PHP
     * om fileinfo-tillägget saknas (litar aldrig enbart på filändelsen).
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

        // Fallback: strikt magic-bytes-signaturkontroll (första 16 bytes)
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

    public static function cleanFilename(string $originalFilename): string
    {
        $base = basename(str_replace('\\', '/', $originalFilename));
        $scrubbed = PiiScrubber::scrubString($base);
        $clean = preg_replace('/[^\p{L}\p{N}._\-\s()]+/u', '_', $scrubbed) ?? 'dokument';
        $clean = trim($clean);
        return $clean !== '' ? mb_substr($clean, 0, 180) : 'dokument';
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
