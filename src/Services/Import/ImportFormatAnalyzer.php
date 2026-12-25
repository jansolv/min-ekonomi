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
        $sampleSlice = array_slice($rows, 0, 15);
        $scrubbedSampleRows = PiiScrubber::scrubForFormatAnalysis($sampleSlice);

        $fileMetadata = [
            'filename_clean'     => (string) ($extracted['filename_clean'] ?? 'import.csv'),
            'file_kind'          => (string) ($extracted['file_kind'] ?? 'CSV'),
            'delimiter'          => $extracted['delimiter'] ?? null,
            'sheet_names'        => $extracted['sheet_names'] ?? [],
            'active_sheet'       => $extracted['active_sheet'] ?? null,
            'total_rows_in_file' => (int) ($extracted['total_rows_in_file'] ?? count($rows)),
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

        // 2. Validera header_row_index & rensa column_map mot faktiska rubriker
        $maxRowIdx = max(0, count($allRows) - 1);
        $headerRowIdx = isset($raw['header_row_index']) && is_numeric($raw['header_row_index'])
            ? (int) $raw['header_row_index']
            : ImportProfileMatcher::detectCandidateHeaderRowIndex($allRows);
        $headerRowIdx = max(0, min($maxRowIdx, $headerRowIdx));

        $actualHeaders = ImportProfileMatcher::extractHeadersAtRow($allRows, $headerRowIdx);
        $actualHeaderLookup = [];
        foreach ($actualHeaders as $h) {
            if ($h !== '') {
                $actualHeaderLookup[$h] = $h;
            }
        }

        $rawColMap = is_array($raw['column_map'] ?? null) ? $raw['column_map'] : [];
        $sanitizedColMap = [];
        foreach ($rawColMap as $canonicalKey => $colName) {
            $key = trim((string) $canonicalKey);
            if ($key === '' || $colName === null || !is_string($colName)) {
                continue;
            }
            $trimmedCol = trim($colName);
            if ($trimmedCol === '') {
                continue;
            }
            // Strikt ordagrann kontroll mot rubrikraden (tar bort t.ex. metaradstexten "Exportdatum:")
            if (isset($actualHeaderLookup[$trimmedCol])) {
                $sanitizedColMap[$key] = $actualHeaderLookup[$trimmedCol];
            }
        }

        // Bevara parsing_rules (inkl. snapshot_date_row_index / snapshot_date_col_index)
        $rawRules = is_array($raw['parsing_rules'] ?? null) ? $raw['parsing_rules'] : [];
        $parsingRules = [
            'date_format'        => trim((string) ($rawRules['date_format'] ?? 'YYYY-MM-DD')) ?: 'YYYY-MM-DD',
            'decimal_separator'  => (($rawRules['decimal_separator'] ?? ',') === '.') ? '.' : ',',
            'invert_amount_sign' => !empty($rawRules['invert_amount_sign']),
        ];
        if (isset($rawRules['thousands_separator']) && is_string($rawRules['thousands_separator'])) {
            $parsingRules['thousands_separator'] = $rawRules['thousands_separator'];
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
                ? trim($rawAcctSrc['column_name'])
                : '';
            if ($colName !== '' && isset($actualHeaderLookup[$colName])) {
                $accountSource['column_name'] = $actualHeaderLookup[$colName];
            } else {
                $accountSource['mode'] = 'NONE';
            }
        } elseif ($mode === 'METADATA_CELL') {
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
