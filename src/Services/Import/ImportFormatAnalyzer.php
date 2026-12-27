<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use PDO;

/**
 * Orkestrerar AI-assisterad formatanalys via MindStudio (`analyze_import_format`)
 * med lokal svensk clearingnummer-detektering, strikt PII-tvätt (typade platshållare),
 * kanoniskt nyckelkontrakt, anti-hallucinationsspärr och max 1 automatiskt reparationsförsök.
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

    /**
     * Exakta kanoniska kolumnnycklar som Min Ekonomi använder per måldomän.
     *
     * @var array<string, list<string>>
     */
    public const CANONICAL_COLUMN_SCHEMA = [
        'BANK_TRANSACTIONS' => [
            'booking_date',
            'value_date',
            'description',
            'amount',
            'amount_debit',
            'amount_credit',
            'running_balance_sek',
        ],
        'INVESTMENT_TRANSACTIONS' => [
            'transaction_date',
            'settlement_date',
            'account',
            'broker_type_raw',
            'instrument_name',
            'isin',
            'quantity',
            'price_native',
            'amount_sek',
            'fee_sek',
            'transaction_currency',
            'instrument_currency',
            'currency',
            'fx_rate',
            'realized_result_sek',
        ],
        'INVESTMENT_POSITIONS' => [
            'account',
            'instrument_name',
            'ticker',
            'isin',
            'quantity',
            'avg_cost_sek',
            'market_price_native',
            'market_value_sek',
            'currency',
            'country',
            'market_mic',
            'asset_type',
            'snapshot_date',
        ],
        'ACCOUNT_BALANCES' => [
            'balance_date',
            'balance_sek',
            'account_name',
        ],
    ];

    private const DOMAIN_RULES_FOR_AI = [
        'Systemets basvaluta är SEK. När både SEK-kolumn och ursprungsvaluta finns (t.ex. "GAV (SEK)" och "GAV", eller "Marknadsvärde" i SEK), välj ALLTID SEK-kolumnen som primär (t.ex. avg_cost_sek -> "GAV (SEK)") utan att flagga det som osäkerhet.',
        'INVESTMENT_POSITIONS är ögonblicksbilder och behöver INGEN datumkolumn i filen. Använd detected_snapshot_date från filnamnet eller dagens datum utan att sänka konfidensen.',
        'För INVESTMENT_POSITIONS är market_price_native ("Senaste kurs") valfri när market_value_sek och quantity finns.',
        'Använd ALDRIG ett värdepappersnamn (t.ex. aktienamn/fondnamn) eller ett butiksnamn från dataraderna som institution_name / source_name. Om detected_bank_hint anges i file_metadata_json, använd den som source_name.',
        'Använd EXAKT de kanoniska kolumnnycklarna i schema_context_json.canonical_column_keys för vald target_domain.',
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
     * Normaliserar vanliga AI-/aliasnycklar deterministiskt till Min Ekonomis kanoniska kolumnnycklar.
     *
     * @param array<string, mixed> $colMap
     * @return array<string, mixed>
     */
    public static function normalizeColumnMap(array $colMap, string $targetDomain): array
    {
        $domain = strtoupper(trim($targetDomain));
        $normalized = [];

        $aliases = [
            // Kontoalias
            'account_ref'          => ($domain === 'ACCOUNT_BALANCES') ? 'account_name' : 'account',
            'account_name'         => ($domain === 'ACCOUNT_BALANCES') ? 'account_name' : 'account',
            'external_account_ref' => 'account',
            'account_number'       => 'account',
            'account_no'           => 'account',
            'kontonummer'          => 'account',
            'konto'                => 'account',

            // Instrumentnamn
            'asset_name'           => ($domain === 'BANK_TRANSACTIONS') ? 'description' : 'instrument_name',
            'security_name'        => ($domain === 'BANK_TRANSACTIONS') ? 'description' : 'instrument_name',
            'holding_name'         => ($domain === 'BANK_TRANSACTIONS') ? 'description' : 'instrument_name',
            'instrument'           => ($domain === 'BANK_TRANSACTIONS') ? 'description' : 'instrument_name',
            'security'             => ($domain === 'BANK_TRANSACTIONS') ? 'description' : 'instrument_name',
            'name'                 => ($domain === 'BANK_TRANSACTIONS') ? 'description' : (($domain === 'ACCOUNT_BALANCES') ? 'account_name' : 'instrument_name'),
            'namn'                 => ($domain === 'BANK_TRANSACTIONS') ? 'description' : (($domain === 'ACCOUNT_BALANCES') ? 'account_name' : 'instrument_name'),

            // Ticker / kortnamn
            'short_name'           => 'ticker',
            'symbol'               => 'ticker',
            'kortnamn'             => 'ticker',

            // Antal / volym
            'volume'               => 'quantity',
            'shares'               => 'quantity',
            'units'                => 'quantity',
            'qty'                  => 'quantity',
            'antal'                => 'quantity',

            // Marknadsvärde (positioner)
            'market_value'         => 'market_value_sek',
            'value_sek'            => 'market_value_sek',
            'value'                => 'market_value_sek',
            'marknadsvarde'        => 'market_value_sek',

            // GAV (positioner)
            'gav'                  => 'avg_cost_sek',
            'gav_sek'              => 'avg_cost_sek',
            'avg_cost'             => 'avg_cost_sek',
            'average_price'        => 'avg_cost_sek',
            'avg_price'            => 'avg_cost_sek',
            'cost_basis_per_unit'  => 'avg_cost_sek',
            'purchase_price'       => 'avg_cost_sek',

            // Kurs / senaste pris
            'last_price'           => ($domain === 'INVESTMENT_POSITIONS') ? 'market_price_native' : 'price_native',
            'latest_price'         => ($domain === 'INVESTMENT_POSITIONS') ? 'market_price_native' : 'price_native',
            'close_price'          => ($domain === 'INVESTMENT_POSITIONS') ? 'market_price_native' : 'price_native',
            'price'                => ($domain === 'INVESTMENT_POSITIONS') ? 'market_price_native' : 'price_native',

            // Typ
            'instrument_type'      => ($domain === 'INVESTMENT_POSITIONS') ? 'asset_type' : 'broker_type_raw',
            'security_type'        => ($domain === 'INVESTMENT_POSITIONS') ? 'asset_type' : 'broker_type_raw',
            'type'                 => ($domain === 'INVESTMENT_POSITIONS') ? 'asset_type' : 'broker_type_raw',
            'transaction_type'     => ($domain === 'INVESTMENT_POSITIONS') ? 'asset_type' : 'broker_type_raw',

            // Marknad & land
            'market'               => 'market_mic',
            'exchange'             => 'market_mic',
            'mic'                  => 'market_mic',
            'land'                 => 'country',

            // Belopp / avgift / FX (investeringstransaktioner & bank)
            'amount'               => ($domain === 'INVESTMENT_TRANSACTIONS') ? 'amount_sek' : 'amount',
            'total_amount'         => ($domain === 'INVESTMENT_TRANSACTIONS') ? 'amount_sek' : 'amount',
            'fee'                  => 'fee_sek',
            'courtage'             => 'fee_sek',
            'exchange_rate'        => 'fx_rate',
            'result'               => 'realized_result_sek',

            // Datum
            'date'                 => match ($domain) {
                'INVESTMENT_TRANSACTIONS' => 'transaction_date',
                'INVESTMENT_POSITIONS'    => 'snapshot_date',
                'ACCOUNT_BALANCES'        => 'balance_date',
                default                   => 'booking_date',
            },
        ];

        foreach ($colMap as $rawKey => $value) {
            $key = trim((string) $rawKey);
            if ($key === '' || $value === null) {
                continue;
            }
            if (is_string($value) && trim($value) === '') {
                continue;
            }
            $lowerKey = mb_strtolower($key, 'UTF-8');
            $targetKey = $aliases[$lowerKey] ?? $key;

            // Skriv aldrig över en redan satt exakt kanonisk nyckel med ett alias
            $isExactCanonical = ($targetKey === $key);
            if ($isExactCanonical || !isset($normalized[$targetKey])) {
                $normalized[$targetKey] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Kompletterar deterministiskt saknade standardrubriker och prioriterar alltid SEK-kolumner
     * (t.ex. "GAV (SEK)" framför "GAV").
     *
     * @param array<string, mixed> $colMap
     * @param list<string> $actualHeaders
     * @return array<string, mixed>
     */
    public static function completeStandardHeaders(array $colMap, array $actualHeaders, string $targetDomain): array
    {
        $domain = strtoupper(trim($targetDomain));
        $result = self::normalizeColumnMap($colMap, $domain);

        if ($domain === 'BANK_TRANSACTIONS') {
            $hasDebitCredit = isset($result['amount_debit']) || isset($result['amount_credit']);
            foreach ($actualHeaders as $h) {
                $alias = BankRowNormalizer::canonicalizeHeaderAlias($h);
                if ($alias === null) {
                    continue;
                }
                if ($alias === 'amount' && ($hasDebitCredit || isset($result['amount_sek']))) {
                    continue;
                }
                if (!isset($result[$alias])) {
                    $result[$alias] = $h;
                }
            }
            return $result;
        }

        if ($domain === 'INVESTMENT_TRANSACTIONS') {
            $invAliases = [
                'datum'                   => 'transaction_date',
                'transaktionsdatum'       => 'transaction_date',
                'konto'                   => 'account',
                'kontonummer'             => 'account',
                'typ av transaktion'      => 'broker_type_raw',
                'transaktionstyp'         => 'broker_type_raw',
                'värdepapper/beskrivning' => 'instrument_name',
                'värdepapper'             => 'instrument_name',
                'antal'                   => 'quantity',
                'kurs'                    => 'price_native',
                'belopp'                  => 'amount_sek',
                'transaktionsvaluta'      => 'transaction_currency',
                'courtage'                => 'fee_sek',
                'valutakurs'              => 'fx_rate',
                'instrumentvaluta'        => 'instrument_currency',
                'valuta'                  => 'currency',
                'isin'                    => 'isin',
                'resultat'                => 'realized_result_sek',
            ];
            foreach ($actualHeaders as $h) {
                $normH = BankRowNormalizer::normalizeHeader($h);
                if (isset($invAliases[$normH])) {
                    $canonical = $invAliases[$normH];
                    if (!isset($result[$canonical])) {
                        $result[$canonical] = $h;
                    }
                }
            }
            return $result;
        }

        if ($domain === 'INVESTMENT_POSITIONS') {
            $posAliases = [
                'kontonummer'       => 'account',
                'konto'             => 'account',
                'account'           => 'account',
                'namn'              => 'instrument_name',
                'värdepapper'       => 'instrument_name',
                'instrument'        => 'instrument_name',
                'name'              => 'instrument_name',
                'kortnamn'          => 'ticker',
                'ticker'            => 'ticker',
                'symbol'            => 'ticker',
                'volym'             => 'quantity',
                'antal'             => 'quantity',
                'volume'            => 'quantity',
                'quantity'          => 'quantity',
                'marknadsvärde'     => 'market_value_sek',
                'marknadsvärde sek' => 'market_value_sek',
                'market value'      => 'market_value_sek',
                'gav (sek)'         => 'avg_cost_sek',
                'gav sek'           => 'avg_cost_sek',
                'gav'               => 'avg_cost_sek',
                'senaste kurs'      => 'market_price_native',
                'kurs'              => 'market_price_native',
                'valuta'            => 'currency',
                'currency'          => 'currency',
                'land'              => 'country',
                'country'           => 'country',
                'isin'              => 'isin',
                'marknad'           => 'market_mic',
                'market'            => 'market_mic',
                'typ'               => 'asset_type',
                'type'              => 'asset_type',
            ];

            $gavSekHeader = null;
            foreach ($actualHeaders as $h) {
                $normH = BankRowNormalizer::normalizeHeader($h);
                if ($normH === 'gav (sek)' || $normH === 'gav sek') {
                    $gavSekHeader = $h;
                }
                if (isset($posAliases[$normH])) {
                    $canonical = $posAliases[$normH];
                    if (!isset($result[$canonical])) {
                        $result[$canonical] = $h;
                    }
                }
            }

            // SEK-prioritering: uppgradera alltid "GAV" till "GAV (SEK)" när båda kolumnerna finns
            if ($gavSekHeader !== null) {
                $currGav = is_string($result['avg_cost_sek'] ?? null)
                    ? BankRowNormalizer::normalizeHeader($result['avg_cost_sek'])
                    : '';
                if ($currGav === '' || $currGav === 'gav') {
                    $result['avg_cost_sek'] = $gavSekHeader;
                }
            }

            return $result;
        }

        return $result;
    }

    /**
     * Analyserar en okänd eller ändrad fil via MindStudio och sanitiserar svaret defensivt i PHP.
     *
     * @param array<string, mixed> $extracted Resultat från TabularFileExtractor::extract()
     * @param array<string, mixed>|null $existingProfileHint
     * @param callable|null $validityEvaluator Callback fn(array $proposal): array{validity_pct: int, total_data_rows: int, sample_errors?: list<string>}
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
        ?array $existingProfileHint = null,
        ?callable $validityEvaluator = null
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
        $rawFilename = (string) ($extracted['filename_clean'] ?? 'import.csv');

        // 1. Lokal svensk bank-/clearingnummer-/datumdetektering FÖRE PII-skrubbning (0 PII skickas till AI)
        $bankHints = SwedishBankHintDetector::detect($rows, $rawFilename);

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
            'filename_clean'         => $bankHints['sanitized_filename'],
            'sanitized_filename'     => $bankHints['sanitized_filename'],
            'detected_bank_hint'     => $bankHints['detected_bank_hint'],
            'detected_snapshot_date' => $bankHints['detected_snapshot_date'],
            'filename_domain_hint'   => $bankHints['filename_domain_hint'],
            'file_kind'              => $fileKind,
            'delimiter'              => $extracted['delimiter'] ?? null,
            'sheet_names'            => $extracted['sheet_names'] ?? [],
            'active_sheet'           => $extracted['active_sheet'] ?? null,
            'total_rows_in_file'     => (int) ($extracted['total_rows_in_file'] ?? count($rows)),
            'page_count'             => (int) ($extracted['page_count'] ?? 1),
            'footer_hint'            => $footerHint,
        ];

        $schemaContext = [
            'domains'                  => ImportProfileMatcher::VALID_DOMAINS,
            'account_categories'       => self::VALID_ACCOUNT_CATEGORIES,
            'canonical_behavior_codes' => self::CANONICAL_BEHAVIOR_CODES,
            'canonical_column_keys'    => self::CANONICAL_COLUMN_SCHEMA,
            'domain_rules'             => self::DOMAIN_RULES_FOR_AI,
            'existing_profile_hint'    => $existingProfileHint,
        ];

        try {
            $res = $this->client->analyzeImportFormat($ctx, $fileMetadata, $schemaContext, $scrubbedSampleRows);
            $rawResult = $res['import_format_result'];
            $sanitized = $this->sanitizeAiResult($rawResult, $rows, $scrubbedSampleRows, $bankHints);
            $usage = $res['usage'] ?? null;
            $modelName = (string) ($res['model_name'] ?? 'mindstudio');

            // Utvärdera och kör max 1 riktat reparationsförsök vid < 95 % giltighet
            if ($validityEvaluator !== null) {
                $eval = $validityEvaluator($sanitized);
                $totalRows = (int) ($eval['total_data_rows'] ?? 0);
                $validityPct = (int) ($eval['validity_pct'] ?? 0);

                if ($totalRows > 0 && $validityPct < 95) {
                    $repairedCtx = $schemaContext;
                    $sampleErrors = [];
                    foreach (array_slice((array) ($eval['sample_errors'] ?? []), 0, 5) as $errLine) {
                        $sampleErrors[] = mb_substr(PiiScrubber::scrubString((string) $errLine), 0, 160);
                    }
                    $repairedCtx['repair_context'] = [
                        'instruction'         => 'Föregående kolumnmappning gav för låg giltighetsgrad (< 95 %). Korrigera column_map så att samtliga obligatoriska nycklar i canonical_column_keys mappas mot exakta strängar i available_headers.',
                        'previous_domain'     => $sanitized['target_domain'],
                        'previous_column_map' => $sanitized['profile_json']['column_map'] ?? [],
                        'available_headers'   => $sanitized['profile_json']['expected_headers'] ?? [],
                        'validity_pct'        => $validityPct,
                        'sample_errors'       => $sampleErrors,
                    ];

                    $repairRes = $this->client->analyzeImportFormat($ctx, $fileMetadata, $repairedCtx, $scrubbedSampleRows);
                    $repairSanitized = $this->sanitizeAiResult(
                        $repairRes['import_format_result'],
                        $rows,
                        $scrubbedSampleRows,
                        $bankHints
                    );
                    $repairEval = $validityEvaluator($repairSanitized);
                    $repairPct = (int) ($repairEval['validity_pct'] ?? 0);

                    if ($repairPct > $validityPct) {
                        $sanitized = $repairSanitized;
                        $modelName = (string) ($repairRes['model_name'] ?? $modelName);
                    }

                    // Summera token-/kostnadsförbrukning över båda anropen för spårbarhet
                    if (is_array($usage) && is_array($repairRes['usage'] ?? null)) {
                        $ru = $repairRes['usage'];
                        $usage['tokens_in'] = (int) ($usage['tokens_in'] ?? 0) + (int) ($ru['tokens_in'] ?? 0);
                        $usage['tokens_out'] = (int) ($usage['tokens_out'] ?? 0) + (int) ($ru['tokens_out'] ?? 0);
                        $usage['repair_attempt_used'] = true;
                    }
                }
            }

            return [
                'success'    => true,
                'error'      => null,
                'proposal'   => $sanitized,
                'usage'      => $usage,
                'model_name' => $modelName,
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
     * 2. Filtrera & normalisera column_map mot faktiska rubriker + SEK-prioritering + standardkomplettering.
     * 3. Anti-hallucinationsspärr för source_name / institution_name mot datarader.
     * 4. Nollställ account_source.detected_placeholder om strängen inte finns i skickat PII-tvättat utdrag.
     * 5. Om uncertainties är icke-tom: kapsla confidence_pct till max 85 och sätt requires_confirmation = true.
     *
     * @param array<string, mixed> $raw
     * @param list<array{row_index: int, cells: list<string>}> $allRows
     * @param list<array<string, mixed>> $scrubbedSampleRows
     * @param array<string, mixed> $bankHints
     * @return array<string, mixed>
     */
    public function sanitizeAiResult(
        array $raw,
        array $allRows,
        array $scrubbedSampleRows,
        array $bankHints = []
    ): array {
        if ($bankHints === []) {
            $bankHints = SwedishBankHintDetector::detect($allRows);
        }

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

        $rawSourceName = trim((string) ($raw['source_name'] ?? ''));
        if ($rawSourceName === '' && isset($raw['institution_name'])) {
            $rawSourceName = trim((string) $raw['institution_name']);
        }
        $sourceName = mb_substr($rawSourceName, 0, 80);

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

        // Normalisera AI-alias och komplettera uppenbara standardrubriker + SEK-prioritering
        $sanitizedColMap = self::normalizeColumnMap($sanitizedColMap, $targetDomain);
        $sanitizedColMap = self::completeStandardHeaders($sanitizedColMap, $actualHeaders, $targetDomain);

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

        // 3. Anti-hallucinationsspärr för source_name / institution_name
        $detectedBank = is_string($bankHints['detected_bank_hint'] ?? null) && trim($bankHints['detected_bank_hint']) !== ''
            ? trim($bankHints['detected_bank_hint'])
            : null;
        $sourceName = self::sanitizeSourceName($sourceName, $allRows, $headerRowIdx, $actualHeaderLowerLookup, $detectedBank);

        // 4. Sanitera account_source.detected_placeholder mot skickat PII-tvättat utdrag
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
        if ($accountSource['mode'] === 'NONE' && in_array($targetDomain, ['INVESTMENT_TRANSACTIONS', 'INVESTMENT_POSITIONS'], true)) {
            if (isset($sanitizedColMap['account'])) {
                $accountSource = [
                    'mode'        => 'COLUMN',
                    'column_name' => $sanitizedColMap['account'],
                ];
            } elseif (isset($actualHeaderLowerLookup['kontonummer'])) {
                $accountSource = [
                    'mode'        => 'COLUMN',
                    'column_name' => $actualHeaderLowerLookup['kontonummer'],
                ];
            } elseif (isset($actualHeaderLowerLookup['konto'])) {
                $accountSource = [
                    'mode'        => 'COLUMN',
                    'column_name' => $actualHeaderLowerLookup['konto'],
                ];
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

        // 5. Uncertainties -> kapsla konfidens till max 85 och kräv bekräftelse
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
            'detected_bank_hint'         => $detectedBank,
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

    /**
     * Anti-hallucinationsspärr: hindrar att AI returnerar tomma, generiska eller
     * värdepappers-/butiksnamn från datarader som bank-/källnamn.
     *
     * @param list<array{row_index: int, cells: list<string>}> $allRows
     * @param array<string, string> $actualHeaderLowerLookup
     */
    private static function sanitizeSourceName(
        string $rawName,
        array $allRows,
        int $headerRowIdx,
        array $actualHeaderLowerLookup,
        ?string $detectedBank
    ): string {
        $trimmed = trim($rawName);
        $lower = mb_strtolower($trimmed, 'UTF-8');

        $isGeneric = $trimmed === ''
            || mb_strlen($trimmed, 'UTF-8') > 28
            || preg_match('/^(?:okänd\s*källa|manuell\s*källa|okänd|unknown|csv|xlsx|excel|import|export|bankfil|positioner|transaktioner)$/iu', $lower) === 1
            || preg_match('/(bankfil|värdepappersaffärer|kontoutdrag|fil\s+med)/iu', $lower) === 1;

        $looksLikeAvanzaHeaders = SwedishBankHintDetector::headersLookLikeAvanza(
            array_fill_keys(array_keys($actualHeaderLowerLookup), true)
        );

        // Samla unika textvärden från de första 15 dataraderna (t.ex. "Generic Sweden", "JD.com ADR")
        $matchesDataRowValue = false;
        if (!$isGeneric && $lower !== '') {
            $dataEnd = min(count($allRows), $headerRowIdx + 16);
            for ($r = $headerRowIdx + 1; $r < $dataEnd; $r++) {
                $cells = $allRows[$r]['cells'] ?? [];
                foreach ($cells as $c) {
                    $cellTrim = trim((string) $c);
                    if ($cellTrim === '' || preg_match('/\p{L}/u', $cellTrim) !== 1) {
                        continue;
                    }
                    if (mb_strtolower($cellTrim, 'UTF-8') === $lower) {
                        $matchesDataRowValue = true;
                        break 2;
                    }
                }
            }
        }

        if ($isGeneric || $matchesDataRowValue) {
            if ($detectedBank !== null && $detectedBank !== '') {
                return $detectedBank;
            }
            if ($looksLikeAvanzaHeaders) {
                return 'Avanza';
            }
            return '';
        }

        return $trimmed;
    }
}
