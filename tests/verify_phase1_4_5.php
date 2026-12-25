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
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Import\BankImportService;
use MinEkonomi\Services\Import\ImportFormatAnalyzer;
use MinEkonomi\Services\Import\ImportProfileMatcher;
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
