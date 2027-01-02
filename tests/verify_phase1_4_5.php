#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifieringsskript för Fas 1.4.5:
 *   Generell & Självlärande Importmotor:
 *   1. PiiScrubber::scrubForFormatAnalysis() (typade platshållare, ISIN bevarat, 0 klartext)
 *   2. CryptoService::buildSourceAccountBlindIndex() (bakåtkompatibel + källoberoende) & payload-kryptering
 *   3. Testfall 1: Nordnet (INVESTMENT_TRANSACTIONS) — mockat MindStudio analyze_import_format,
 *      gate-paus + omedelbar filradering, live-preview, spara profil + alias, 2:a uppladdning = 0 AI-anrop,
 *      samt schema-drift (1 ändrad kolumnrubrik -> paus)
 *   4. Testfall 2: Amex (BANK_TRANSACTIONS) — invert_amount_sign + mode NONE + default_account_id
 *   5. Testfall 3: SBAB (ACCOUNT_BALANCES) — snapshot_date_row_index, defensiv rensning av ogiltig
 *      "balance_date": "Exportdatum:", hallucinerad detected_placeholder, uncertainties -> max 85 %,
 *      samt one-click rollback via BankImportService::rollbackBatch()
 *   6. RBAC: FAMILY_MEMBER kan inte bekräfta ny profil/nytt konto, FAMILY_ADMIN kan.
 *
 * Körs via CLI: php -d extension=pdo_sqlite tests/verify_phase1_4_5.php
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

define('MIN_EKONOMI_SKIP_ENV_LOAD', true);
require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Import\BankImportService;
use MinEkonomi\Services\Import\CanonicalImportDispatcher;
use MinEkonomi\Services\Import\ImportFormatAnalyzer;
use MinEkonomi\Services\Import\ImportProfileMatcher;
use MinEkonomi\Services\Import\TabularFileExtractor;
use MinEkonomi\Services\Import\UniversalImportGate;

$passed = 0;
$failed = 0;

$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        $line = "[FAIL] {$label}\n";
        if (defined('STDERR')) {
            fwrite(STDERR, $line);
        } else {
            echo $line;
        }
    }
};

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "[FAIL] PDO SQLite-drivrutin krävs för verify_phase1_4_5.php\n");
    exit(1);
}

Config::loadArray([
    'app' => ['timezone' => 'Europe/Stockholm'],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY'          => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_base_url'            => 'https://api.mindstudio.ai/developer/v2',
        'api_key'                 => 'test-key',
        'app_id'                  => 'test-app',
        'analyze_import_workflow' => 'analyze_import_format',
        'import_auto_confidence'  => 90,
        'workflows'               => ['analyze_import_format' => 'analyze_import_format'],
        'timeout_seconds'         => 10,
        'fallback_usd_sek_rate'   => 10.50,
    ],
]);

$pdo = createPhase145TestDb();
Database::setConnection($pdo);
$crypto = new CryptoService();

$adminCtx = new TenantContext(
    userId: 1,
    email: 'admin@familj1.se',
    displayName: 'Familjeadmin',
    isSystemAdmin: false,
    activeFamilyId: 1,
    activeFamilyName: 'Testfamiljen',
    familyRole: 'FAMILY_ADMIN',
    idleTimeoutMinutes: 120,
    csrfToken: 'csrf-admin'
);

$memberCtx = new TenantContext(
    userId: 2,
    email: 'member@familj1.se',
    displayName: 'Familjemedlem',
    isSystemAdmin: false,
    activeFamilyId: 1,
    activeFamilyName: 'Testfamiljen',
    familyRole: 'FAMILY_MEMBER',
    idleTimeoutMinutes: 120,
    csrfToken: 'csrf-member'
);

$tmpDir = MIN_EKONOMI_ROOT . '/storage/tmp_uploads';
if (!is_dir($tmpDir)) {
    @mkdir($tmpDir, 0750, true);
}

// =============================================================================
// 1. PiiScrubber::scrubForFormatAnalysis() — typade platshållare & bevarat ISIN
// =============================================================================
$rawSample = [
    ['row_index' => 0, 'cells' => ['Kontonummer', '9159-123.456-4', 'IBAN SE45 5000 0000 0583 9825 7466']],
    ['row_index' => 1, 'cells' => ['Datum', 'Konto', 'ISIN', 'Text', 'Belopp']],
    ['row_index' => 2, 'cells' => ['2026-12-01', '9159-123.456-4', 'SE0000108656', 'Kort 4539 1234 5678 9012 personnr 19800101-1234', '-450,50']],
];
$scrubbedSample = PiiScrubber::scrubForFormatAnalysis($rawSample);
$scrubbedJson = json_encode($scrubbedSample, JSON_UNESCAPED_UNICODE);

$assert(
    is_string($scrubbedJson)
    && !str_contains($scrubbedJson, '9159-123.456-4')
    && !str_contains($scrubbedJson, '4539 1234 5678 9012')
    && !str_contains($scrubbedJson, 'SE45 5000 0000 0583 9825 7466')
    && !str_contains($scrubbedJson, '19800101-1234')
    && str_contains($scrubbedJson, '<ACCOUNT_NO_1>')
    && str_contains($scrubbedJson, '<CARD_NO_1>')
    && str_contains($scrubbedJson, '<IBAN_1>')
    && str_contains($scrubbedJson, '<SSN_1>')
    && str_contains($scrubbedJson, 'SE0000108656')
    && str_contains($scrubbedJson, '2026-12-01'),
    'PiiScrubber::scrubForFormatAnalysis ersatte konto/kort/IBAN/personnr med typade platshållare och bevarade ISIN & ISO-datum'
);
$assert(
    $scrubbedSample[0]['cells'][1] === '<ACCOUNT_NO_1>'
    && $scrubbedSample[2]['cells'][1] === '<ACCOUNT_NO_1>',
    'Identiska kontonummer fick konsekvent samma numrerade platshållare (<ACCOUNT_NO_1>)'
);

// =============================================================================
// 2. CryptoService::buildSourceAccountBlindIndex() & payload-kryptering
// =============================================================================
$avLegacy = $crypto->buildAvanzaAccountBlindIndex(1, '6328575');
$avNew = $crypto->buildSourceAccountBlindIndex(1, 'Avanza', '6328575');
$avAliasLegacy = $crypto->buildAvanzaAccountBlindIndex(1, 'Bilspar');
$avAliasNew = $crypto->buildSourceAccountBlindIndex(1, 'Avanza', '  bilspar  ');
$nordnetAlias = $crypto->buildSourceAccountBlindIndex(1, 'Nordnet', 'Barnspar ISK');
$otherTenant = $crypto->buildSourceAccountBlindIndex(2, 'Nordnet', 'Barnspar ISK');

$assert(
    $avLegacy === $avNew
    && $avAliasLegacy === $avAliasNew
    && $nordnetAlias !== $otherTenant,
    'CryptoService::buildSourceAccountBlindIndex är bakåtkompatibel med Avanza och tenant-isolerad för textalias'
);

$encPayload = $crypto->encryptJsonPayload(1, ['hello' => 'värld', 'n' => 42], 'import_staging');
$decPayload = $crypto->decryptJsonPayload(1, $encPayload, 'import_staging');
$crossTenantBlocked = false;
try {
    $crypto->decryptJsonPayload(2, $encPayload, 'import_staging');
} catch (RuntimeException) {
    $crossTenantBlocked = true;
}
$assert($decPayload['hello'] === 'värld' && $decPayload['n'] === 42 && $crossTenantBlocked, 'encryptJsonPayload/decryptJsonPayload isolerar staging-data strikt per family_id');

// =============================================================================
// 3. Testfall 1: Nordnet (INVESTMENT_TRANSACTIONS) — mock AI, gate, 2:a upload = 0 AI, schema-drift
// =============================================================================
$aiCalls = 0;
$lastAiPayload = null;
$mockMode = 'nordnet';

$mockClient = new MindStudioClient($pdo, static function (string $path, array $payload) use (&$aiCalls, &$lastAiPayload, &$mockMode): array {
    $aiCalls++;
    $lastAiPayload = $payload;

    if ($mockMode === 'nordnet') {
        return [
            'success'     => true,
            'model'       => 'claude-haiku-4',
            'billingCost' => '$0.002150',
            'usage'       => ['tokensIn' => 600, 'tokensOut' => 180],
            'result'      => [
                'import_format_result' => [
                    'source_name'                => 'Nordnet',
                    'target_domain'              => 'INVESTMENT_TRANSACTIONS',
                    'suggested_account_category' => 'INVESTMENT',
                    'header_row_index'           => 0,
                    'confidence_pct'             => 94,
                    'requires_confirmation'      => false,
                    'uncertainties'              => [],
                    'column_map'                 => [
                        'transaction_date' => 'Bokföringsdag',
                        'account'          => 'Depå',
                        'broker_type_raw'  => 'Transaktionstyp',
                        'instrument_name'  => 'Värdepapper',
                        'isin'             => 'ISIN',
                        'quantity'         => 'Antal',
                        'price_native'     => 'Kurs',
                        'amount_sek'       => 'Belopp',
                        'fee_sek'          => 'Courtage',
                        'currency'         => 'Valuta',
                    ],
                    'parsing_rules'              => [
                        'date_format'        => 'YYYY-MM-DD',
                        'decimal_separator'  => ',',
                        'invert_amount_sign' => false,
                    ],
                    'account_source'             => [
                        'mode'                 => 'COLUMN',
                        'column_name'          => 'Depå',
                        'detected_placeholder' => '<ACCOUNT_NO_1>',
                    ],
                    'value_mappings'             => [
                        'transaction_type' => [
                            'KÖPT' => 'BUY',
                        ],
                    ],
                ],
            ],
        ];
    }

    if ($mockMode === 'amex') {
        return [
            'success'     => true,
            'billingCost' => '$0.001800',
            'result'      => [
                'import_format_result' => "```json\n" . json_encode([
                    'source_name'                => 'American Express',
                    'target_domain'              => 'BANK_TRANSACTIONS',
                    'suggested_account_category' => 'CREDIT_CARD',
                    'header_row_index'           => 0,
                    'confidence_pct'             => 92,
                    'column_map'                 => [
                        'booking_date' => 'Datum',
                        'description'  => 'Beskrivning',
                        'amount'       => 'Belopp',
                    ],
                    'parsing_rules'              => [
                        'date_format'        => 'YYYY-MM-DD',
                        'decimal_separator'  => ',',
                        'invert_amount_sign' => true,
                    ],
                    'account_source'             => [
                        'mode' => 'NONE',
                    ],
                ]) . "\n```",
            ],
        ];
    }

    // Testfall 3: SBAB ACCOUNT_BALANCES med ogiltig column_map-nyckel, hallucinerad placeholder & uncertainties
    return [
        'success'     => true,
        'billingCost' => '$0.001950',
        'result'      => [
            'import_format_result' => [
                'source_name'                => 'SBAB',
                'target_domain'              => 'ACCOUNT_BALANCES',
                'suggested_account_category' => 'LIQUID_BANK',
                'header_row_index'           => 2,
                'confidence_pct'             => 96, // Ska kapslas till <= 85 p.g.a. uncertainties!
                'requires_confirmation'      => false, // Ska tvingas till true!
                'uncertainties'              => ['Datumet hämtas från metarad istället för kolumn.'],
                'column_map'                 => [
                    'balance_date' => 'Exportdatum:', // Ogiltig! Finns ej på rubrikrad 2 -> ska rensas!
                    'account_name' => 'Kontonamn',
                    'balance_sek'  => 'Saldo',
                    'ghost_field'  => 'FinnsEj',      // Ogiltig -> ska rensas!
                ],
                'parsing_rules'              => [
                    'date_format'             => 'YYYY-MM-DD',
                    'decimal_separator'       => ',',
                    'invert_amount_sign'      => false,
                    'snapshot_date_row_index' => 1,
                    'snapshot_date_col_index' => 1,
                ],
                'account_source'             => [
                    'mode'                 => 'COLUMN',
                    'column_name'          => 'Kontonamn',
                    'detected_placeholder' => '<ACCOUNT_NO_99>', // Hallucinerad -> ska nollställas!
                ],
            ],
        ],
    ];
});

$gate = new UniversalImportGate($pdo, $crypto, $mockClient);

// Nordnet fil 1 (med UTF-8 BOM & semikolon)
$nordnetCsv1 = "\xEF\xBB\xBF" . "Bokföringsdag;Depå;Transaktionstyp;Värdepapper;ISIN;Antal;Kurs;Belopp;Courtage;Valuta\n"
    . "2026-12-01;77889900;KÖPT;Investor B;SE0015811963;10;295,50;-2955,00;0,00;SEK\n"
    . "2026-12-02;77889900;KÖPT;Volvo B;SE0000115446;5;280,00;-1400,00;0,00;SEK\n"
    . "2026-12-03;77889900;Utdelning;Investor B;SE0015811963;0;0,00;150,00;0,00;SEK\n";

$tmpN1 = $tmpDir . '/test_nordnet1_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($tmpN1, $nordnetCsv1);

$resN1 = $gate->processUpload($memberCtx, $tmpN1, 'nordnet_export.csv');
$assert(!is_file($tmpN1), 'Nordnet originalfil raderades omedelbart (@unlink) trots paus i UniversalImportGate');
$assert($resN1['status'] === 'NEEDS_CONFIRMATION' && $aiCalls === 1, 'Första Nordnet-uppladdningen pausade i UniversalImportGate efter 1 AI-anrop');
$assert($resN1['can_confirm'] === false && is_string($resN1['rb_message']), 'RBAC: FAMILY_MEMBER fick can_confirm = false och tydligt väntemeddelande');

// Verifiera att AI-payloaden tvättade kontonumret men behöll ISIN
$aiSampleJson = (string) ($lastAiPayload['variables']['sample_rows_json'] ?? '');
$assert(
    !str_contains($aiSampleJson, '77889900')
    && str_contains($aiSampleJson, '<ACCOUNT_NO_1>')
    && str_contains($aiSampleJson, 'SE0015811963'),
    'MindStudio analyze_import_format fick PII-tvättade rader (<ACCOUNT_NO_1>) med bevarat ISIN'
);

// Kontrollera ai_usage_logs
$aiLogN = $pdo->query("SELECT workflow_type, cost_usd, cost_sek, status FROM ai_usage_logs ORDER BY id DESC LIMIT 1")->fetch();
$assert(
    is_array($aiLogN) && $aiLogN['workflow_type'] === 'ANALYZE_IMPORT_FORMAT' && $aiLogN['cost_usd'] === '0.002150' && $aiLogN['status'] === 'SUCCESS',
    'ai_usage_logs loggade ANALYZE_IMPORT_FORMAT med USD- och SEK-kostnad'
);

// RBAC: FAMILY_MEMBER blockeras från confirmStagingSession
$memberBlocked = false;
try {
    $gate->confirmStagingSession($memberCtx, (string) $resN1['staging_token'], ['save_profile' => true]);
} catch (RuntimeException) {
    $memberBlocked = true;
}
$assert($memberBlocked, 'RBAC: FAMILY_MEMBER blockerades från confirmStagingSession()');

// Live-preview (0 skrivning till DB)
$prevN = $gate->previewStagingSession($adminCtx, (string) $resN1['staging_token'], []);
$assert(count($prevN['preview_rows']) === 3 && $prevN['parse_stats']['valid_count'] === 3, 'Live-förhandsvisning returnerade 3 tolkade Nordnet-rader');

// Bekräfta som FAMILY_ADMIN: spara profil + skapa konto (77889900 -> alias) + importera
$unknownBidx = (string) $resN1['unknown_accounts'][0]['bidx'];
$confirmN = $gate->confirmStagingSession($adminCtx, (string) $resN1['staging_token'], [
    'save_profile'      => true,
    'account_decisions' => [
        $unknownBidx => [
            'action'           => 'CREATE_NEW',
            'display_name'     => 'Nordnet ISK',
            'institution'      => 'Nordnet',
            'account_category' => 'INVESTMENT',
        ],
    ],
    'transaction_type_mappings' => [
        'KÖPT' => 'BUY',
    ],
]);
$assert(
    $confirmN['status'] === 'COMMITTED'
    && $confirmN['inserted_new'] === 3
    && $confirmN['profile_saved'] === true,
    'Bekräftelse sparade verifierad formatprofil, skapade Nordnet ISK + alias och importerade 3 investeringstransaktioner'
);

// Andra uppladdningen av samma format -> exakt fingeravtrycksträff, 0 AI-anrop, auto-commit!
$nordnetCsv2 = "\xEF\xBB\xBF" . "Bokföringsdag;Depå;Transaktionstyp;Värdepapper;ISIN;Antal;Kurs;Belopp;Courtage;Valuta\n"
    . "2026-12-05;77889900;KÖPT;Atlas Copco A;SE0017486889;2;180,00;-360,00;0,00;SEK\n";
$tmpN2 = $tmpDir . '/test_nordnet2_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($tmpN2, $nordnetCsv2);

$aiCallsBefore = $aiCalls;
$resN2 = $gate->processUpload($adminCtx, $tmpN2, 'nordnet_export_2.csv');
$assert(
    !is_file($tmpN2)
    && $aiCalls === $aiCallsBefore
    && $resN2['status'] === 'COMMITTED'
    && !empty($resN2['auto_matched_profile'])
    && $resN2['inserted_new'] === 1,
    'Andra Nordnet-uppladdningen matchades via SHA-256 format_fingerprint med 0 AI-anrop och auto-committades'
);

// Schema-drift: 1 ändrad kolumnrubrik ("Kurs" -> "Avslutskurs") -> pausar med SCHEMA_DRIFT
$nordnetDrift = "\xEF\xBB\xBF" . "Bokföringsdag;Depå;Transaktionstyp;Värdepapper;ISIN;Antal;Avslutskurs;Belopp;Courtage;Valuta\n"
    . "2026-12-06;77889900;KÖPT;Atlas Copco A;SE0017486889;1;185,00;-185,00;0,00;SEK\n";
$tmpDrift = $tmpDir . '/test_nordnet_drift_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($tmpDrift, $nordnetDrift);

$resDrift = $gate->processUpload($adminCtx, $tmpDrift, 'nordnet_drift.csv');
$assert(
    !is_file($tmpDrift)
    && $resDrift['status'] === 'NEEDS_CONFIRMATION'
    && $resDrift['match_type'] === 'SCHEMA_DRIFT',
    'Schema-drift (1 ändrad kolumnrubrik) pausade automatiskt i UniversalImportGate med SCHEMA_DRIFT'
);

// =============================================================================
// 4. Testfall 2: Amex (BANK_TRANSACTIONS) — invert_amount_sign + mode NONE
// =============================================================================
$mockMode = 'amex';
$pdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, is_active)
            VALUES (50, 1, 'CREDIT_CARD', 'American Express', 'Amex Platinum', '****-1001', 1)");

$amexCsv = "Datum;Beskrivning;Belopp\n2026-12-10;Restaurang Gondolen;1 250,00\n2026-12-11;SAS AB;3 400,00\n";
$tmpAmex1 = $tmpDir . '/test_amex1_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($tmpAmex1, $amexCsv);

$resAmex1 = $gate->processUpload($adminCtx, $tmpAmex1, 'amex_dec.csv');
$assert(
    !is_file($tmpAmex1)
    && $resAmex1['status'] === 'NEEDS_CONFIRMATION'
    && $resAmex1['needs_default_account'] === true
    && $resAmex1['preview_rows'][0]['amount_sek'] === '-1250.00',
    'Amex (mode=NONE, invert_amount_sign=true) pausade för val av standardkonto och teckenvände 1 250,00 -> -1250.00'
);

$confirmAmex = $gate->confirmStagingSession($adminCtx, (string) $resAmex1['staging_token'], [
    'save_profile'         => true,
    'save_default_account' => true,
    'default_account_id'   => 50,
]);
$assert($confirmAmex['status'] === 'COMMITTED' && $confirmAmex['inserted_new'] === 2, 'Amex importerade 2 teckenvända transaktioner till konto 50');

// Andra Amex-uppladdningen auto-committas via sparat default_account_id med 0 AI-anrop
$amexCsv2 = "Datum;Beskrivning;Belopp\n2026-12-12;Hotell Diplomat;2 100,00\n";
$tmpAmex2 = $tmpDir . '/test_amex2_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($tmpAmex2, $amexCsv2);
$aiBeforeAmex = $aiCalls;
$resAmex2 = $gate->processUpload($adminCtx, $tmpAmex2, 'amex_dec2.csv');
$amexSavedAmt = (string) $pdo->query("SELECT amount_sek FROM bank_transactions WHERE description_clean = 'Hotell Diplomat'")->fetchColumn();
$assert(
    $aiCalls === $aiBeforeAmex
    && $resAmex2['status'] === 'COMMITTED'
    && $amexSavedAmt === '-2100.00',
    'Andra Amex-uppladdningen auto-committades med 0 AI-anrop och rätt teckenvänt belopp (-2100.00)'
);

// =============================================================================
// 5. Testfall 3: SBAB (ACCOUNT_BALANCES) — defensiv sanitisering + rollback
// =============================================================================
$mockMode = 'sbab';
$sbabCsv = "SBAB Kontoöversikt;\n"
    . "Exportdatum:;2026-12-20\n"
    . "Kontonamn;Saldo\n"
    . "Sparkonto Buffert;125 000,50\n"
    . "Bolån Huset;-2 450 000,00\n";

$tmpSbab = $tmpDir . '/test_sbab_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($tmpSbab, $sbabCsv);

$resSbab = $gate->processUpload($adminCtx, $tmpSbab, 'sbab_saldon.csv');
$sbabColMap = $resSbab['profile']['profile_json']['column_map'] ?? [];
$sbabRules = $resSbab['profile']['profile_json']['parsing_rules'] ?? [];
$sbabAcctSrc = $resSbab['profile']['profile_json']['account_source'] ?? [];

$assert(
    !is_file($tmpSbab)
    && $resSbab['status'] === 'NEEDS_CONFIRMATION'
    && !array_key_exists('balance_date', $sbabColMap)
    && !array_key_exists('ghost_field', $sbabColMap)
    && ($sbabRules['snapshot_date_row_index'] ?? null) === 1
    && ($sbabRules['snapshot_date_col_index'] ?? null) === 1
    && ($sbabAcctSrc['detected_placeholder'] ?? null) === null
    && $resSbab['confidence_pct'] === 85
    && $resSbab['snapshot_date_resolved'] === '2026-12-20',
    'Defensiv AI-sanitisering rensade ogiltig "balance_date": "Exportdatum:", nollställde hallucinerad placeholder, bevarade snapshot_date_row_index=1 och kapslade konfidens till 85 %'
);

$sbabDecs = [];
foreach ($resSbab['unknown_accounts'] as $ua) {
    $sbabDecs[$ua['bidx']] = [
        'action'           => 'CREATE_NEW',
        'display_name'     => 'SBAB ' . $ua['label_masked'],
        'institution'      => 'SBAB',
        'account_category' => str_contains(strtolower($ua['label_masked']), 'lån') ? 'LIABILITY' : 'LIQUID_BANK',
    ];
}
$confirmSbab = $gate->confirmStagingSession($adminCtx, (string) $resSbab['staging_token'], [
    'save_profile'      => true,
    'account_decisions' => $sbabDecs,
]);
$sbabSnapCount = (int) $pdo->query("SELECT COUNT(*) FROM account_balance_snapshots WHERE family_id = 1 AND import_batch_id = {$confirmSbab['batch_id']}")->fetchColumn();
$assert(
    $confirmSbab['status'] === 'COMMITTED'
    && $confirmSbab['target_domain'] === 'ACCOUNT_BALANCES'
    && $sbabSnapCount === 2,
    'BalanceImportService importerade 2 SBAB-saldosnapshots (2026-12-20) med import_batch_id'
);

// Rollback av ACCOUNT_BALANCES-batch
$rbRes = (new BankImportService($pdo, $crypto))->rollbackBatch($adminCtx, (int) $confirmSbab['batch_id']);
$sbabAfterRb = (int) $pdo->query("SELECT COUNT(*) FROM account_balance_snapshots WHERE family_id = 1 AND import_batch_id = {$confirmSbab['batch_id']}")->fetchColumn();
$assert(
    $rbRes['status'] === 'ROLLED_BACK'
    && $rbRes['deleted_balance_snapshots'] === 2
    && $sbabAfterRb === 0,
    'BankImportService::rollbackBatch() rullade tillbaka SBAB ACCOUNT_BALANCES-batchen rent (0 kvar)'
);

// =============================================================================
// 7. End-to-end Skandiabanken .xlsx (x:-namespace) + strikt error_handler + Response::logError()
// =============================================================================
foreach (ImportProfileMatcher::globalSystemProfileDefinitions() as $def) {
    $pdo->prepare(
        'INSERT INTO import_profiles (family_id, source_name, file_kind, target_domain, format_fingerprint, profile_json, is_verified)
         VALUES (NULL, :src, :fk, :dom, :fp, :pjson, 1)'
    )->execute([
        ':src'   => $def['source_name'],
        ':fk'    => $def['file_kind'],
        ':dom'   => $def['target_domain'],
        ':fp'    => $def['format_fingerprint'],
        ':pjson' => json_encode($def['profile_json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
}

$skandiaAccNum = '9150-443.374-4';
$skandiaBidx = $crypto->computeBlindIndex(1, 'Skandiabanken', $skandiaAccNum);
$pdo->prepare(
    "INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_enc, account_number_bidx, account_number_masked, is_active)
     VALUES (90, 1, 'LIQUID_BANK', 'Skandiabanken', 'Skandia Allkonto', :enc, :bidx, '****-4', 1)"
)->execute([
    ':enc'  => $crypto->encryptAccountNumber(1, $skandiaAccNum),
    ':bidx' => $skandiaBidx,
]);

$skandiaXlsxPath = $tmpDir . '/test_skandia_e2e.xlsx';
createSkandiaRealFormatXlsxForTest($skandiaXlsxPath);

$skandiaAiCalls = 0;
$skandiaMockAi = new MindStudioClient($pdo, static function () use (&$skandiaAiCalls): array {
    $skandiaAiCalls++;
    return ['success' => false];
});
$skandiaGate = new UniversalImportGate($pdo, $crypto, $skandiaMockAi);

$prevHandler = set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$skandiaRes = null;
$skandiaErr = null;
try {
    $skandiaRes = $skandiaGate->processUpload($adminCtx, $skandiaXlsxPath, 'Skandiabanken_kontoutdrag.xlsx');
} catch (Throwable $e) {
    $skandiaErr = $e;
} finally {
    if ($prevHandler !== null) {
        set_error_handler($prevHandler);
    } else {
        restore_error_handler();
    }
    if (is_file($skandiaXlsxPath)) {
        @unlink($skandiaXlsxPath);
    }
}

$skandiaJsonOk = is_array($skandiaRes) && json_encode($skandiaRes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) !== false;
$skandiaProfileRow = $pdo->query("SELECT id, last_used_at FROM import_profiles WHERE family_id IS NULL AND file_kind = 'XLSX' AND source_name = 'Skandiabanken' LIMIT 1")->fetch();
$skandiaBatchRow = is_array($skandiaRes) && !empty($skandiaRes['batch_id'])
    ? $pdo->query('SELECT account_id, import_profile_id, inserted_new, status FROM import_batches WHERE id = ' . (int) $skandiaRes['batch_id'])->fetch()
    : false;

$assert(
    $skandiaErr === null
    && is_array($skandiaRes)
    && ($skandiaRes['status'] ?? '') === 'COMMITTED'
    && !empty($skandiaRes['auto_matched_profile'])
    && ($skandiaRes['ai_used'] ?? true) === false
    && $skandiaAiCalls === 0
    && (int) ($skandiaRes['inserted_new'] ?? 0) === 2
    && !empty($skandiaRes['source_deleted'])
    && $skandiaJsonOk
    && is_array($skandiaBatchRow)
    && (int) $skandiaBatchRow['account_id'] === 90
    && (int) $skandiaBatchRow['import_profile_id'] === (int) ($skandiaProfileRow['id'] ?? -1)
    && is_array($skandiaProfileRow)
    && $skandiaProfileRow['last_used_at'] !== null,
    'End-to-end Skandiabanken .xlsx (x:-namespace) auto-matchade global profil med 0 AI-anrop, satte account_id/import_profile_id/last_used_at och returnerade giltig JSON utan ErrorException'
);

// Kontrollera Response::logError() mot temporär loggkatalog (ingen PII läcker, ERR-ID returneras)
$tmpLogDir = sys_get_temp_dir() . '/minekonomi_log_test_' . bin2hex(random_bytes(4));
@mkdir($tmpLogDir, 0750, true);
$origLogsPath = (string) Config::get('storage.logs_path', '');
Config::loadArray([
    'app'        => ['timezone' => 'Europe/Stockholm'],
    'storage'    => ['logs_path' => $tmpLogDir],
    'security'   => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY'          => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_base_url'            => 'https://api.mindstudio.ai/developer/v2',
        'api_key'                 => 'test-key',
        'app_id'                  => 'test-app',
        'analyze_import_workflow' => 'analyze_import_format',
        'import_auto_confidence'  => 90,
        'workflows'               => ['analyze_import_format' => 'analyze_import_format'],
        'timeout_seconds'         => 10,
        'fallback_usd_sek_rate'   => 10.50,
    ],
]);
try {
    $errId = Response::logError(new RuntimeException('Testfel för konto 9150-443.374-4'));
    $logFile = $tmpLogDir . '/app_errors.log';
    $logContent = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    $assert(
        str_starts_with($errId, 'ERR-')
        && is_file($tmpLogDir . '/.htaccess')
        && str_contains($logContent, $errId)
        && !str_contains($logContent, '9150-443.374-4')
        && str_contains($logContent, '[KONTONR-MASKERAT]'),
        'Response::logError() skrev ERR-ID och PII-tvättat meddelande till app_errors.log (skyddad med .htaccess)'
    );
} finally {
    @unlink($tmpLogDir . '/app_errors.log');
    @unlink($tmpLogDir . '/.htaccess');
    @rmdir($tmpLogDir);
    if ($origLogsPath !== '') {
        Config::loadArray(['storage' => ['logs_path' => $origLogsPath]]);
    }
}

// =============================================================================
// 8. Syntetisk PDF med /Filter [/FlateDecode], /ToUnicode CMap & hex-kodade TJ-strängar
// =============================================================================
$pdfPath = $tmpDir . '/test_swedish_cmap.pdf';
createSyntheticCmapPdf($pdfPath);
try {
    $pdfExtracted = (new TabularFileExtractor())->extract($pdfPath, 'Skandiabanken_utdrag.pdf');
    $pdfRows = $pdfExtracted['rows'] ?? [];
    $pdfJoined = json_encode($pdfRows, JSON_UNESCAPED_UNICODE);
    $assert(
        $pdfExtracted['file_kind'] === 'PDF_TEXT'
        && count($pdfRows) >= 2
        && is_string($pdfJoined)
        && str_contains($pdfJoined, 'Bokf. datum')
        && str_contains($pdfJoined, 'ICA Maxi Täby')
        && str_contains($pdfJoined, '-18,92'),
        'TabularFileExtractor + PdfTextExtractor avkodade /Filter [/FlateDecode], /ToUnicode CMap (bfchar+bfrange) och hex TJ med svenska tecken ("Bokf. datum", "ICA Maxi Täby", "-18,92")'
    );
} finally {
    @unlink($pdfPath);
}

// Skannad bild-PDF utan textoperatorer ska fortfarande avvisas med tydligt fel
$imgPdfPath = $tmpDir . '/test_scanned_only.pdf';
file_put_contents(
    $imgPdfPath,
    "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n3 0 obj << /Type /Page /Parent 2 0 R /Resources << /XObject << /Im1 4 0 R >> >> /Contents 5 0 R >> endobj\n4 0 obj << /Type /XObject /Subtype /Image /Width 10 /Height 10 /Filter /DCTDecode /Length 4 >>\nstream\nabcd\nendstream\nendobj\n5 0 obj << /Length 12 >>\nstream\nq /Im1 Do Q\nendstream\nendobj\n%%EOF"
);
$imgPdfRejected = false;
try {
    (new TabularFileExtractor())->extract($imgPdfPath, 'skannad.pdf');
} catch (RuntimeException $e) {
    $imgPdfRejected = str_contains($e->getMessage(), 'skannad bild-PDF');
} finally {
    @unlink($imgPdfPath);
}
$assert($imgPdfRejected, 'Bild-PDF utan textoperatorer avvisas korrekt som skannad bild-PDF');

// =============================================================================
// 9. Flersidig 2-sidig bank-PDF (helt fiktiv): 0 förseedade PDF_TEXT-profiler,
//    adress-/namn-PII, footer_hint, auto-korrigerat header_row_index, radbruten
//    beskrivning, sidfots-/lagtextfiltrering (100 % giltiga), samt uppladdning 2
//    med +1 extra adressrad -> 0 AI-anrop & idempotent dubblettskydd.
// =============================================================================
$globalPdfProfiles = (int) $pdo->query("SELECT COUNT(*) FROM import_profiles WHERE family_id IS NULL AND file_kind = 'PDF_TEXT'")->fetchColumn();
$assert($globalPdfProfiles === 0, 'Inga förseedade globala PDF_TEXT-profiler finns i import_profiles');

$twoPagePdf1 = $tmpDir . '/test_nordbanken_2p_v1.pdf';
$twoPagePdf2 = $tmpDir . '/test_nordbanken_2p_v2.pdf';
createSyntheticTwoPageBankPdf($twoPagePdf1, false);
createSyntheticTwoPageBankPdf($twoPagePdf2, true);

$pdfAiCalls = 0;
$pdfAiCapturedPayload = null;
$pdfMockClient = new MindStudioClient($pdo, static function (string $path, array $payload) use (&$pdfAiCalls, &$pdfAiCapturedPayload): array {
    $pdfAiCalls++;
    $pdfAiCapturedPayload = $payload;
    return [
        'success'     => true,
        'model'       => 'claude-haiku-4',
        'billingCost' => '$0.001800',
        'usage'       => ['tokensIn' => 700, 'tokensOut' => 210],
        'result'      => [
            'import_format_result' => [
                'source_name'                => 'NordBanken',
                'target_domain'              => 'BANK_TRANSACTIONS',
                'suggested_account_category' => 'LIQUID_BANK',
                // Medvetet fel index (pekar på övre kontotabellens rubrikrad istället för transaktionstabellen!)
                'header_row_index'           => 4,
                'confidence_pct'             => 92,
                'requires_confirmation'      => false,
                'uncertainties'              => [],
                'column_map'                 => [
                    'booking_date'        => 'Bokf.datum',
                    'description'         => 'Beskrivning',
                    'amount'              => 'Belopp',
                    'running_balance_sek' => 'Saldo',
                ],
                'parsing_rules'              => [
                    'date_format'        => 'YYYY-MM-DD',
                    'decimal_separator'  => ',',
                    'invert_amount_sign' => false,
                ],
                'account_source'             => [
                    'mode'                 => 'METADATA_CELL',
                    'metadata_row_index'   => 5,
                    'metadata_col_index'   => 0,
                    'detected_placeholder' => '<ACCOUNT_NO_1>',
                ],
                'value_mappings'             => [],
            ],
        ],
    ];
});

$pdfGate = new UniversalImportGate($pdo, $crypto, $pdfMockClient);

try {
    // --- Uppladdning 1 (nytt format, explicit Spår 1 PDF_TEXT-läge för regressionstest) ---
    $resPdf1 = $pdfGate->processUpload($adminCtx, $twoPagePdf1, 'Kontoutdrag_2sidor.pdf', true);
    $sentVars = is_array($pdfAiCapturedPayload['variables'] ?? null) ? $pdfAiCapturedPayload['variables'] : [];
    $sentSample = (string) ($sentVars['sample_rows_json'] ?? '');
    $sentMeta = (string) ($sentVars['file_metadata_json'] ?? '');

    $assert(
        $pdfAiCalls === 1
        && ($resPdf1['status'] ?? '') === 'NEEDS_CONFIRMATION'
        && !is_file($twoPagePdf1),
        '2-sidig PDF uppladdning 1 pausade i UniversalImportGate efter 1 AI-anrop och raderade källfilen direkt'
    );
    $assert(
        !str_contains($sentSample, 'Anna Andersson')
        && !str_contains($sentSample, 'Storgatan 12B')
        && !str_contains($sentSample, '123 45 Storstad')
        && !str_contains($sentSample, '9169-123.456-7')
        && str_contains($sentSample, '<HOLDER_NAME>')
        && str_contains($sentSample, '<ADDRESS>')
        && str_contains($sentSample, '<POSTAL_CITY>')
        && str_contains($sentSample, '<ACCOUNT_NO_1>')
        && str_contains($sentMeta, 'NordBanken Aktiebolag (publ)'),
        'PiiScrubber maskade namn, adress, postnr/ort och kontonummer före MindStudio, och footer_hint innehöll bankens bolagsnamn'
    );

    $colMap1 = $resPdf1['profile']['profile_json']['column_map'] ?? [];
    $stats1 = $resPdf1['parse_stats'] ?? [];
    $previewJoined = json_encode($resPdf1['preview_rows'] ?? [], JSON_UNESCAPED_UNICODE);
    $assert(
        ($resPdf1['profile']['profile_json']['header_row_index'] ?? -1) > 4
        && ($colMap1['booking_date'] ?? '') === 'Bokf.datum'
        && ($colMap1['description'] ?? '') === 'Beskrivning'
        && ($colMap1['amount'] ?? '') === 'Belopp'
        && ($colMap1['running_balance_sek'] ?? '') === 'Saldo'
        && ($stats1['valid_count'] ?? 0) === 3
        && ($stats1['invalid_count'] ?? -1) === 0
        && ($stats1['validity_pct'] ?? 0) === 100
        && is_string($previewJoined)
        && str_contains($previewJoined, 'Kortköp Pressbyrån Täby Centrum Kvitto 42'),
        'ImportFormatAnalyzer auto-korrigerade header_row_index, bevarade column_map, slog ihop radbruten beskrivning och gav 100 % giltiga rader (3/3, sid 2-rubrik/sidfot/lagtext bortfiltrerade)'
    );

    // Bekräfta & spara familjeprofil (PDF_TEXT) + skapa konto
    $pdfDecisions = [];
    foreach ($resPdf1['unknown_accounts'] as $ua) {
        $pdfDecisions[$ua['bidx']] = [
            'action'           => 'CREATE_NEW',
            'display_name'     => 'NordBanken Allkonto',
            'institution'      => 'NordBanken',
            'account_category' => 'LIQUID_BANK',
        ];
    }
    $confirmPdf1 = $pdfGate->confirmStagingSession($adminCtx, (string) $resPdf1['staging_token'], [
        'save_profile'      => true,
        'account_decisions' => $pdfDecisions,
    ]);
    $savedPdfProfCount = (int) $pdo->query("SELECT COUNT(*) FROM import_profiles WHERE family_id = 1 AND file_kind = 'PDF_TEXT' AND is_verified = 1")->fetchColumn();
    $assert(
        ($confirmPdf1['status'] ?? '') === 'COMMITTED'
        && (int) ($confirmPdf1['inserted_new'] ?? 0) === 3
        && $savedPdfProfCount === 1,
        'Bekräftelse sparade verifierad PDF_TEXT-familjeprofil och importerade 3 transaktioner'
    );

    // --- Uppladdning 2 (samma PDF-format men +1 extra adressrad "c/o Familjen Test" överst) ---
    $aiCallsBefore2 = $pdfAiCalls;
    $resPdf2 = $pdfGate->processUpload($adminCtx, $twoPagePdf2, 'Kontoutdrag_2sidor_v2.pdf', true);
    $assert(
        $pdfAiCalls === $aiCallsBefore2
        && ($resPdf2['status'] ?? '') === 'COMMITTED'
        && !empty($resPdf2['auto_matched_profile'])
        && ($resPdf2['ai_used'] ?? true) === false
        && (int) ($resPdf2['inserted_new'] ?? -1) === 0
        && (int) ($resPdf2['skipped_duplicates'] ?? 0) === 3,
        '2-sidig PDF uppladdning 2 (med +1 extra adressrad) kände igen familjeprofilen med 0 AI-anrop, hittade kontonummer dynamiskt och auto-committade idempotent (0 nya, 3 dubbletter)'
    );
} finally {
    if (is_file($twoPagePdf1)) {
        @unlink($twoPagePdf1);
    }
    if (is_file($twoPagePdf2)) {
        @unlink($twoPagePdf2);
    }
}

// =============================================================================
// 9. Automatisk saldosynk i CanonicalImportDispatcher (Spår 1 & Spår 2 closing balance)
// =============================================================================
$pdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, is_active)
            VALUES (190, 1, 'LIQUID_BANK', 'Testbank', 'Lönekonto Sync', '****90', 1),
                   (191, 1, 'CREDIT_CARD', 'Testkort', 'Kreditkort Sync', '****91', 1)");
$dispatcher = new CanonicalImportDispatcher($pdo, $crypto);

// 9a. Spår 1 BANK_TRANSACTIONS med flera rader samma dag (nyast först)
$bankReceipt = $dispatcher->dispatch($adminCtx, [
    'rows' => [
        ['row_index' => 1, 'valid' => true, 'ignored' => false, 'account_id' => 190, 'booking_date' => '2026-12-30', 'value_date' => null, 'description_clean' => 'Matbutik', 'amount_sek' => '-450.00', 'running_balance_sek' => '51200.50', 'raw_row' => []],
        ['row_index' => 2, 'valid' => true, 'ignored' => false, 'account_id' => 190, 'booking_date' => '2026-12-30', 'value_date' => null, 'description_clean' => 'Fika', 'amount_sek' => '-80.00', 'running_balance_sek' => '51650.50', 'raw_row' => []],
        ['row_index' => 3, 'valid' => true, 'ignored' => false, 'account_id' => 190, 'booking_date' => '2026-12-29', 'value_date' => null, 'description_clean' => 'Swish', 'amount_sek' => '500.00', 'running_balance_sek' => '51730.50', 'raw_row' => []],
    ],
    'ignored_count' => 0,
], ['id' => null, 'source_name' => 'Testbank', 'target_domain' => 'BANK_TRANSACTIONS'], [
    'filename' => 'testbank_dec.csv',
    'account_id' => 190,
]);
$b90Snap30 = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 190 AND snapshot_date = '2026-12-30'")->fetchColumn();
$assert(
    (int) ($bankReceipt['balance_snapshots_upserted'] ?? 0) === 2
    && $b90Snap30 === '51200.50'
    && ($bankReceipt['updated_account_balances'][0]['latest_balance_sek'] ?? '') === '51200.50',
    'CanonicalImportDispatcher synkade exakt slutsaldo per dag för BANK_TRANSACTIONS (51 200,50 kr)'
);

// 9b. Kreditkortsdokument utan radsaldo men med dokumentslutsaldo (closing_balance)
$ccDocReceipt = $dispatcher->dispatch($adminCtx, [
    'rows' => [
        ['row_index' => 1, 'valid' => true, 'ignored' => false, 'account_id' => 191, 'booking_date' => '2026-12-28', 'value_date' => null, 'description_clean' => 'Flygresa', 'amount_sek' => '-3500.00', 'running_balance_sek' => null, 'raw_row' => []],
    ],
    'ignored_count' => 0,
], ['id' => null, 'source_name' => 'Testkort PDF', 'target_domain' => 'BANK_TRANSACTIONS'], [
    'filename' => 'faktura_dec.pdf',
    'source_type' => 'AI_DOCUMENT',
    'account_id' => 191,
    'closing_balance_sek' => '8750.00',
    'closing_balance_date' => '2026-12-31',
]);
$cc91Snap = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 191 AND snapshot_date = '2026-12-31'")->fetchColumn();
$assert(
    (int) ($ccDocReceipt['balance_snapshots_upserted'] ?? 0) === 1
    && $cc91Snap === '-8750.00',
    'Spår 2 kreditkortsdokument med closing_balance (utan radsaldo) sparade negativt slutsaldo (-8 750,00 kr)'
);

// 9c. Fil utan både radsaldo och closing_balance skapar 0 snapshots
$noBalReceipt = $dispatcher->dispatch($adminCtx, [
    'rows' => [
        ['row_index' => 1, 'valid' => true, 'ignored' => false, 'account_id' => 190, 'booking_date' => '2026-12-01', 'value_date' => null, 'description_clean' => 'Ingen balans', 'amount_sek' => '-100.00', 'running_balance_sek' => null, 'raw_row' => []],
    ],
    'ignored_count' => 0,
], ['id' => null, 'source_name' => 'Testbank', 'target_domain' => 'BANK_TRANSACTIONS'], [
    'filename' => 'utan_saldo.csv',
    'account_id' => 190,
]);
$assert(
    (int) ($noBalReceipt['balance_snapshots_upserted'] ?? -1) === 0,
    'Bankfil utan radsaldo och utan closing_balance skapade 0 gissade snapshots'
);

// 9d. Rollback av Spår 1 BANK_TRANSACTIONS-batch tar bort både bank_transactions och account_balance_snapshots
$rb90 = (new BankImportService($pdo, $crypto))->rollbackBatch($adminCtx, (int) $bankReceipt['batch_id']);
$b90TxLeft = (int) $pdo->query("SELECT COUNT(*) FROM bank_transactions WHERE family_id = 1 AND import_batch_id = {$bankReceipt['batch_id']}")->fetchColumn();
$b90SnapsLeft = (int) $pdo->query("SELECT COUNT(*) FROM account_balance_snapshots WHERE family_id = 1 AND import_batch_id = {$bankReceipt['batch_id']}")->fetchColumn();
$assert(
    $rb90['status'] === 'ROLLED_BACK'
    && $b90TxLeft === 0
    && $b90SnapsLeft === 0
    && (int) ($rb90['deleted_balance_snapshots'] ?? 0) === 2,
    'Rollback av UNIVERSAL_IMPORT BANK_TRANSACTIONS raderade både bank_transactions och tillhörande account_balance_snapshots'
);

// 9e. Kontrollera att Dashboard/likviditetsberäkning matchar (liquid + negativ kreditkortsskuld)
$liqSum = DecimalMath::add('51200.50', $cc91Snap, 2);
$assert(
    $liqSum === '42450.50',
    'Likviditetsberäkning (LIQUID_BANK + negativ CREDIT_CARD-skuld) stämmer exakt (42 450,50 kr)'
);

Database::setConnection(null);

echo "\nResultat Fas 1.4.5: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);

// -----------------------------------------------------------------------------
// In-memory SQLite testschema (alla tabeller som berörs av Fas 1.4.5)
// -----------------------------------------------------------------------------
function createPhase145TestDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec('CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
    $pdo->exec("CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_category TEXT NOT NULL,
        institution TEXT NOT NULL,
        display_name TEXT NOT NULL,
        account_number_enc TEXT NULL,
        account_number_bidx TEXT NULL,
        account_number_masked TEXT NULL,
        currency TEXT NOT NULL DEFAULT 'SEK',
        opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
        opening_balance_date TEXT NULL,
        include_in_net_worth INTEGER NOT NULL DEFAULT 1,
        is_active INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE account_import_aliases (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        source_name TEXT NOT NULL,
        alias_bidx TEXT NOT NULL,
        alias_label_masked TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (family_id, source_name, alias_bidx)
    )");
    $pdo->exec("CREATE TABLE ignored_external_accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        institution TEXT NOT NULL,
        account_number_bidx TEXT NOT NULL,
        label_masked TEXT NOT NULL,
        reason TEXT NULL,
        created_by_user_id INTEGER NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (family_id, account_number_bidx)
    )");
    $pdo->exec("CREATE TABLE import_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NULL,
        source_name TEXT NOT NULL,
        file_kind TEXT NOT NULL DEFAULT 'CSV',
        target_domain TEXT NOT NULL,
        format_fingerprint TEXT NOT NULL,
        profile_json TEXT NOT NULL,
        default_account_id INTEGER NULL,
        is_verified INTEGER NOT NULL DEFAULT 0,
        created_by_user_id INTEGER NULL,
        last_used_at TEXT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE import_batches (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NULL,
        import_profile_id INTEGER NULL,
        source_type TEXT NOT NULL,
        original_filename TEXT NOT NULL,
        file_hash_sha256 TEXT NULL,
        status TEXT NOT NULL DEFAULT 'STAGING',
        total_rows INTEGER NOT NULL DEFAULT 0,
        inserted_new INTEGER NOT NULL DEFAULT 0,
        skipped_duplicates INTEGER NOT NULL DEFAULT 0,
        skipped_ignored_accounts INTEGER NOT NULL DEFAULT 0,
        quarantined_rows INTEGER NOT NULL DEFAULT 0,
        summary_json TEXT NULL,
        uploaded_by_user_id INTEGER NOT NULL,
        committed_at TEXT NULL,
        rolled_back_at TEXT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE import_staging_rows (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        import_batch_id INTEGER NOT NULL,
        row_index INTEGER NOT NULL,
        row_type TEXT NOT NULL DEFAULT 'BANK_TX',
        status TEXT NOT NULL DEFAULT 'READY',
        parsed_json TEXT NULL,
        raw_row_json TEXT NULL,
        confidence_pct INTEGER NULL,
        error_message TEXT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE import_staging_sessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token_hash TEXT NOT NULL UNIQUE,
        family_id INTEGER NOT NULL,
        created_by_user_id INTEGER NOT NULL,
        original_filename_clean TEXT NOT NULL,
        file_kind TEXT NOT NULL,
        proposed_profile_json TEXT NOT NULL,
        payload_enc TEXT NOT NULL,
        gate_reasons_json TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'AWAITING_CONFIRMATION',
        expires_at TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE column_header_aliases (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NULL,
        scope_key TEXT NOT NULL UNIQUE,
        source_profile TEXT NOT NULL,
        source_header TEXT NOT NULL,
        canonical_field TEXT NOT NULL,
        is_active INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL,
        balance_sek TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT 'MANUAL',
        import_batch_id INTEGER NULL,
        note TEXT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE bank_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        import_batch_id INTEGER NULL,
        booking_date TEXT NOT NULL,
        value_date TEXT NULL,
        description_clean TEXT NOT NULL,
        amount_sek TEXT NOT NULL,
        running_balance_sek TEXT NULL,
        intra_day_seq INTEGER NOT NULL DEFAULT 1,
        row_hash TEXT NOT NULL,
        category_id INTEGER NULL,
        categorization_source TEXT NOT NULL DEFAULT 'UNASSIGNED',
        is_internal_transfer INTEGER NOT NULL DEFAULT 0,
        is_split INTEGER NOT NULL DEFAULT 0,
        review_status TEXT NOT NULL DEFAULT 'NEEDS_REVIEW',
        raw_row_json TEXT NULL,
        UNIQUE (family_id, row_hash)
    )");
    $pdo->exec("CREATE TABLE global_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, isin TEXT UNIQUE, ticker TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'STOCK', currency TEXT NOT NULL DEFAULT 'SEK', is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE family_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, global_asset_id INTEGER NULL, parent_asset_id INTEGER NULL, isin TEXT NULL, ticker TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'STOCK', currency TEXT NOT NULL DEFAULT 'SEK', is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE transaction_type_mappings (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, scope_key TEXT NOT NULL UNIQUE, institution TEXT NOT NULL DEFAULT 'AVANZA', broker_type_raw TEXT NOT NULL, canonical_behavior_code TEXT NOT NULL, affects_quantity INTEGER NOT NULL DEFAULT 0, affects_cost_basis INTEGER NOT NULL DEFAULT 0, affects_cash INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE investment_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        import_batch_id INTEGER NULL,
        family_asset_id INTEGER NULL,
        transaction_date TEXT NOT NULL,
        settlement_date TEXT NULL,
        broker_type_raw TEXT NOT NULL,
        canonical_behavior_code TEXT NOT NULL,
        quantity TEXT NOT NULL DEFAULT '0.000000',
        price_native TEXT NULL,
        amount_native TEXT NULL,
        amount_sek TEXT NOT NULL DEFAULT '0.00',
        fee_sek TEXT NOT NULL DEFAULT '0.00',
        tax_sek TEXT NOT NULL DEFAULT '0.00',
        fx_rate TEXT NOT NULL DEFAULT '1.000000',
        currency TEXT NOT NULL DEFAULT 'SEK',
        intra_day_seq INTEGER NOT NULL DEFAULT 1,
        row_hash TEXT NOT NULL,
        is_quarantined INTEGER NOT NULL DEFAULT 0,
        quarantine_reason TEXT NULL,
        raw_row_json TEXT NULL,
        UNIQUE (family_id, row_hash)
    )");
    $pdo->exec("CREATE TABLE position_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, family_asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, quantity TEXT NOT NULL, avg_cost_sek TEXT NOT NULL, market_price_native TEXT NOT NULL, fx_rate TEXT NOT NULL DEFAULT '1.000000', market_value_sek TEXT NOT NULL, unrealized_pnl_sek TEXT NOT NULL, import_batch_id INTEGER NULL)");
    $pdo->exec("CREATE TABLE investment_performance_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NULL, snapshot_date TEXT NOT NULL, total_market_value_sek TEXT NOT NULL DEFAULT '0.00', total_cost_basis_sek TEXT NOT NULL DEFAULT '0.00', net_deposits_sek TEXT NOT NULL DEFAULT '0.00', realized_pnl_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00', dividends_sek TEXT NOT NULL DEFAULT '0.00', fees_sek TEXT NOT NULL DEFAULT '0.00', taxes_sek TEXT NOT NULL DEFAULT '0.00', twr_index TEXT NOT NULL DEFAULT '100.000000')");
    $pdo->exec("CREATE TABLE daily_prices (id INTEGER PRIMARY KEY AUTOINCREMENT, global_asset_id INTEGER NOT NULL, price_date TEXT NOT NULL, close_price TEXT NOT NULL, currency TEXT NOT NULL DEFAULT 'SEK', source TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE fx_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, base_currency TEXT NOT NULL, quote_currency TEXT NOT NULL, rate_date TEXT NOT NULL, rate TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE ai_usage_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NULL, workflow_type TEXT NOT NULL, model_name TEXT NULL, tokens_in INTEGER NOT NULL DEFAULT 0, tokens_out INTEGER NOT NULL DEFAULT 0, cost_usd TEXT NOT NULL DEFAULT '0.000000', cost_sek TEXT NOT NULL DEFAULT '0.00', fx_usd_sek TEXT NOT NULL DEFAULT '10.500000', latency_ms INTEGER NULL, status TEXT NOT NULL DEFAULT 'SUCCESS', error_code TEXT NULL)");
    $pdo->exec("CREATE TABLE category_groups (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, name TEXT NOT NULL, flow_type TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, category_group_id INTEGER NOT NULL, name TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE categorization_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, priority INTEGER NOT NULL DEFAULT 100, match_type TEXT NOT NULL DEFAULT 'CONTAINS', pattern TEXT NOT NULL, account_id INTEGER NULL, min_amount TEXT NULL, max_amount TEXT NULL, month_mask INTEGER NULL, target_category_id INTEGER NOT NULL, always_review INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1, hit_count INTEGER NOT NULL DEFAULT 0)");
    $pdo->exec("CREATE TABLE transfer_links (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, from_transaction_id INTEGER NOT NULL, to_transaction_id INTEGER NOT NULL, match_method TEXT NOT NULL DEFAULT 'AUTO', confidence_pct INTEGER NOT NULL DEFAULT 100, created_by_user_id INTEGER NULL)");
    $pdo->exec("CREATE TABLE transaction_splits (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, category_id INTEGER NOT NULL, amount_sek TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE ai_categorization_suggestions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, suggested_category_id INTEGER NOT NULL, confidence_pct INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'PENDING')");
    $pdo->exec("CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NOT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL)");

    $pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Testfamiljen'), (2, 'Annan Familj')");
    $pdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@familj1.se'), (2, 'member@familj1.se')");
    $pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2026-12-20', '10.800000')");

    return $pdo;
}

function createSkandiaRealFormatXlsxForTest(string $path): void
{
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><x:workbook xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><x:sheets><x:sheet name="Transaktioner" sheetId="1" r:id="rId1" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/></x:sheets></x:workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="/xl/worksheets/sheet1.xml"/></Relationships>');
    $sheetXml = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<x:worksheet xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<x:sheetData>'
        . '<x:row r="1"><x:c r="A1" t="str"><x:v>Kontonummer</x:v></x:c><x:c r="B1" t="str"><x:v>9150-443.374-4</x:v></x:c></x:row>'
        . '<x:row r="2"><x:c r="A2" t="str"><x:v>Period</x:v></x:c><x:c r="B2" t="str"><x:v>2026-12-01 - 2026-12-15</x:v></x:c></x:row>'
        . '<x:row r="3"/>'
        . '<x:row r="4"><x:c r="A4" t="str"><x:v>Bokf. datum</x:v></x:c><x:c r="B4" t="str"><x:v>Beskrivning</x:v></x:c><x:c r="C4" t="str"><x:v>Belopp</x:v></x:c><x:c r="D4" t="str"><x:v>Saldo</x:v></x:c></x:row>'
        . '<x:row r="5"><x:c r="A5" t="str"><x:v>2026-12-12</x:v></x:c><x:c r="B5" t="str"><x:v>Pressbyrån Täby</x:v></x:c><x:c r="C5"><x:v>-18.92</x:v></x:c><x:c r="D5"><x:v>71479.63</x:v></x:c></x:row>'
        . '<x:row r="6"><x:c r="A6" t="str"><x:v>2026-12-13</x:v></x:c><x:c r="B6" t="str"><x:v>ICA Kvantum</x:v></x:c><x:c r="C6" t="str"><x:v>-1 234,50</x:v></x:c><x:c r="D6"><x:v>70245.13</x:v></x:c></x:row>'
        . '</x:sheetData>'
        . '</x:worksheet>';
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();
}

function createSyntheticCmapPdf(string $path): void
{
    // Enkel 2-byte Identity-H-mappning:
    //   beginbfrange (sekventiell): 0001..005A -> U+0020..U+0079 (ASCII 0x20..0x79)
    //   beginbfrange (array-form):  0080..0081 -> ['å', 'ä']
    //   beginbfchar:                0082 -> 'ö'
    $encodeHex = static function (string $utf8): string {
        $hex = '';
        $chars = preg_split('//u', $utf8, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $ch) {
            if ($ch === 'å') {
                $hex .= '0080';
            } elseif ($ch === 'ä') {
                $hex .= '0081';
            } elseif ($ch === 'ö') {
                $hex .= '0082';
            } else {
                $ord = ord($ch);
                $gid = $ord - 0x20 + 1;
                $hex .= strtoupper(str_pad(dechex($gid), 4, '0', STR_PAD_LEFT));
            }
        }
        return $hex;
    };

    $cmap = "/CIDInit /ProcSet findresource begin\n"
        . "12 dict begin\n"
        . "begincmap\n"
        . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
        . "2 beginbfrange\n"
        . "<0001> <005A> <0020>\n"
        . "<0080> <0081> [<00E5> <00E4>]\n"
        . "endbfrange\n"
        . "1 beginbfchar\n"
        . "<0082> <00F6>\n"
        . "endbfchar\n"
        . "endcmap\n";
    $cmapCompressed = gzcompress($cmap);

    $content = "BT\n"
        . "/F1 9 Tf\n"
        . "1 0 0 1 40 750 Tm [<" . $encodeHex('Bokf. datum') . ">] TJ\n"
        . "1 0 0 1 140 750 Tm [<" . $encodeHex('Beskrivning') . ">] TJ\n"
        . "1 0 0 1 320 750 Tm [<" . $encodeHex('Belopp') . ">] TJ\n"
        . "1 0 0 1 420 750 Tm [<" . $encodeHex('Saldo') . ">] TJ\n"
        . "1 0 0 1 40 735 Tm [<" . $encodeHex('2026-12-12') . ">] TJ\n"
        . "1 0 0 1 140 735 Tm [<" . $encodeHex('ICA Maxi') . "> -250 <" . $encodeHex('Täby') . ">] TJ\n"
        . "1 0 0 1 320 735 Tm [<" . $encodeHex('-18,92') . ">] TJ\n"
        . "1 0 0 1 420 735 Tm [<" . $encodeHex('71 479,63') . ">] TJ\n"
        . "ET\n";
    $contentCompressed = gzcompress($content);

    $pdf = "%PDF-1.5\n"
        . "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
        . "2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n"
        . "3 0 obj << /Type /Page /Parent 2 0 R /Resources << /Font << /F1 4 0 R >> >> /Contents 6 0 R >> endobj\n"
        . "4 0 obj << /Type /Font /Subtype /Type0 /BaseFont /TestFont /Encoding /Identity-H /ToUnicode 5 0 R >> endobj\n"
        . "5 0 obj << /Filter [/FlateDecode] /Length " . strlen($cmapCompressed) . " >>\nstream\n" . $cmapCompressed . "\nendstream\nendobj\n"
        . "6 0 obj << /Filter [/FlateDecode] /Length " . strlen($contentCompressed) . " >>\nstream\n" . $contentCompressed . "\nendstream\nendobj\n"
        . "%%EOF\n";

    file_put_contents($path, $pdf);
}

/**
 * Skapar en syntetisk 2-sidig bank-PDF med enbart fiktiv data:
 * - Sidhuvud med namn, (valfri extra c/o-rad), gatuadress, postnr/ort
 * - Övre sammanfattningstabell (Konto / Period / Tillgängligt)
 * - Transaktionstabell med Bokf.datum / Beskrivning / Belopp / Saldo
 * - Radbruten beskrivning på rad 2
 * - Upprepad rubrikrad på sida 2, sidnummer "Sid 1(2)" / "Sid 2(2)",
 *   upprepad sidfot med banknamn/Org nr och avslutande lagtext om insättningsgaranti.
 */
function createSyntheticTwoPageBankPdf(string $path, bool $withExtraAddressLine): void
{
    $esc = static function (string $utf8): string {
        $win = @mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8');
        $bytes = is_string($win) ? $win : $utf8;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $bytes);
    };

    $line = static function (float $x, float $y, string $text, float $size = 9.0) use ($esc): string {
        return sprintf("BT /F1 %.1f Tf 1 0 0 1 %.1f %.1f Tm (%s) Tj ET\n", $size, $x, $y, $esc($text));
    };

    $y = 770.0;
    $p1 = '';
    $p1 .= $line(40, $y, 'Anna Andersson', 10.0); $y -= 13;
    if ($withExtraAddressLine) {
        $p1 .= $line(40, $y, 'c/o Familjen Test', 10.0); $y -= 13;
    }
    $p1 .= $line(40, $y, 'Storgatan 12B', 10.0); $y -= 13;
    $p1 .= $line(40, $y, '123 45 Storstad', 10.0); $y -= 24;

    $p1 .= $line(40, $y, 'Kontoutdrag', 14.0); $y -= 20;

    // Övre kontosammanfattningstabell (2-tabells PDF)
    $p1 .= $line(40, $y, 'Kontonummer', 9.0) . $line(200, $y, 'Period', 9.0) . $line(380, $y, 'Innehavare', 9.0); $y -= 13;
    $p1 .= $line(40, $y, '9169-123.456-7', 9.0) . $line(200, $y, '2026-12-01 - 2026-12-31', 9.0) . $line(380, $y, 'Anna Andersson', 9.0); $y -= 26;

    // Huvudsaklig transaktionstabell
    $p1 .= $line(40, $y, 'Bokf.datum') . $line(120, $y, 'Beskrivning') . $line(340, $y, 'Belopp') . $line(440, $y, 'Saldo'); $y -= 14;
    $p1 .= $line(40, $y, '2026-12-05') . $line(120, $y, 'Lön Arbetsgivare AB') . $line(340, $y, '32 500,00') . $line(440, $y, '50 000,00'); $y -= 14;
    $p1 .= $line(40, $y, '2026-12-06') . $line(120, $y, 'Kortköp Pressbyrån Täby') . $line(340, $y, '-49,50') . $line(440, $y, '49 950,50'); $y -= 12;
    // Radbruten fortsättningsrad för beskrivning (Δy = 12 pt, x = 120 = samma som beskrivningskolumnen)
    $p1 .= $line(120, $y, 'Centrum Kvitto 42'); $y -= 20;

    // Sidnummer & sidfot sida 1
    $p1 .= $line(500, 60, 'Sid 1(2)', 8.0);
    $p1 .= $line(40, 42, 'NordBanken Aktiebolag (publ) | Säte: Storstad | Org nr: 556000-0001', 8.0);

    // Sida 2: upprepad rubrik, 1 transaktion, lagtext, sidnummer & sidfot
    $p2 = '';
    $p2 .= $line(40, 760, 'Bokf.datum') . $line(120, 760, 'Beskrivning') . $line(340, 760, 'Belopp') . $line(440, 760, 'Saldo');
    $p2 .= $line(40, 746, '2026-12-10') . $line(120, 746, 'ICA Maxi Stormarknad') . $line(340, 746, '-842,00') . $line(440, 746, '49 108,50');
    $p2 .= $line(40, 700, 'Kontot omfattas av den statliga insättningsgarantin enligt beslut av Riksgälden. Ersättning betalas ut inom 7 arbetsdagar.', 8.0);
    $p2 .= $line(40, 688, 'Mer information om villkor och ersättningsnivåer finns på bankens webbplats.', 8.0);
    $p2 .= $line(500, 60, 'Sid 2(2)', 8.0);
    $p2 .= $line(40, 42, 'NordBanken Aktiebolag (publ) | Säte: Storstad | Org nr: 556000-0001', 8.0);

    $p1c = gzcompress($p1);
    $p2c = gzcompress($p2);

    $pdf = "%PDF-1.5\n"
        . "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
        . "2 0 obj << /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >> endobj\n"
        . "3 0 obj << /Type /Page /Parent 2 0 R /Resources << /Font << /F1 5 0 R >> >> /Contents 6 0 R >> endobj\n"
        . "4 0 obj << /Type /Page /Parent 2 0 R /Resources << /Font << /F1 5 0 R >> >> /Contents 7 0 R >> endobj\n"
        . "5 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >> endobj\n"
        . "6 0 obj << /Filter /FlateDecode /Length " . strlen($p1c) . " >>\nstream\n" . $p1c . "\nendstream\nendobj\n"
        . "7 0 obj << /Filter /FlateDecode /Length " . strlen($p2c) . " >>\nstream\n" . $p2c . "\nendstream\nendobj\n"
        . "%%EOF\n";

    file_put_contents($path, $pdf);
}
