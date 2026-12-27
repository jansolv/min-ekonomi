<?php

declare(strict_types=1);

/**
 * Verifieringstest för v2.4.0 — Primitiv-baserad självlärande importmotor:
 *   1. Okänd mäklare (Nordnet) med 4 okända transaktionstyper -> hel-filsskanning,
 *      strikt PII-fri statistikprofil, ImportTypeClassifier, live-preview, commit
 *      (0 karantänrader, INFO-rad ignorerad, skatt ändrar ej antal) & sparning i DB.
 *   2. Självlärande återimport -> 0 okända typer & 0 AI-anrop.
 *   3. Avanza 25-årsscenariot (31 typer + tom beskrivning + Preliminärskatt med antal
 *      + Byte/ISIN-swap med kostnadsöverföring + 2020 & 2023 parade emissionsrader).
 *   4. Befordra till global mall + RBAC (403 för FAMILY_ADMIN/MEMBER) + Familj 2
 *      får omedelbar matchning med 0 okända typer och 0 AI-tokens.
 */

define('MIN_EKONOMI_SKIP_ENV_LOAD', true);
require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Import\GlobalImportProfileService;
use MinEkonomi\Services\Import\ImportPrimitiveRegistry;
use MinEkonomi\Services\Import\ImportProfileMatcher;
use MinEkonomi\Services\Import\ImportTypeClassifier;
use MinEkonomi\Services\Import\UniversalImportGate;
use MinEkonomi\Services\Investments\CorporateActionEngine;

$pass = 0;
$fail = 0;
$assert = static function (bool $cond, string $label, string $detail = '') use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Skapa SQLite-kompatibelt testschema
$pdo->exec("
    CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE, is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, display_name TEXT NOT NULL DEFAULT '', is_system_admin INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE family_memberships (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'FAMILY_MEMBER', is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NOT NULL DEFAULT 'SYSTEM', action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_category TEXT NOT NULL,
        owner_user_id INTEGER NULL, institution TEXT NOT NULL, display_name TEXT NOT NULL,
        account_number_enc TEXT NULL, account_number_bidx TEXT NULL, account_number_masked TEXT NULL,
        currency TEXT NOT NULL DEFAULT 'SEK', opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
        include_in_net_worth INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE account_import_aliases (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, source_name TEXT NOT NULL, alias_bidx TEXT NOT NULL, alias_label_masked TEXT NOT NULL);
    CREATE TABLE account_access_grants (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, granted_to_user_id INTEGER NOT NULL, granted_by_user_id INTEGER NOT NULL, access_level TEXT NOT NULL DEFAULT 'READ_ONLY');
    CREATE TABLE column_header_aliases (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, scope_key TEXT NOT NULL UNIQUE, source_profile TEXT NOT NULL, source_header TEXT NOT NULL, canonical_field TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE ignored_external_accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, institution TEXT NOT NULL, account_number_bidx TEXT NOT NULL, label_masked TEXT NOT NULL, reason TEXT NULL, created_by_user_id INTEGER NULL);
    CREATE TABLE import_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, source_name TEXT NOT NULL, file_kind TEXT NOT NULL,
        target_domain TEXT NOT NULL, format_fingerprint TEXT NOT NULL, profile_json TEXT NOT NULL,
        default_account_id INTEGER NULL, is_verified INTEGER NOT NULL DEFAULT 0,
        deduplicate_paired_issue_qty INTEGER NOT NULL DEFAULT 1, created_by_user_id INTEGER NULL,
        last_used_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE import_type_mappings (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, profile_id INTEGER NULL,
        scope_key TEXT NOT NULL UNIQUE, raw_type_normalized TEXT NOT NULL, raw_type_sample TEXT NOT NULL,
        primitive_code TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'GLOBAL_SEED',
        confidence INTEGER NOT NULL DEFAULT 100, ai_reason TEXT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE import_staging_sessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL UNIQUE, family_id INTEGER NOT NULL,
        created_by_user_id INTEGER NOT NULL, original_filename_clean TEXT NOT NULL, file_kind TEXT NOT NULL,
        proposed_profile_json TEXT NOT NULL, payload_enc TEXT NOT NULL, gate_reasons_json TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'AWAITING_CONFIRMATION', expires_at TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE import_batches (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NULL, import_profile_id INTEGER NULL,
        source_type TEXT NOT NULL, original_filename TEXT NOT NULL, file_hash_sha256 TEXT NULL, status TEXT NOT NULL DEFAULT 'STAGING',
        total_rows INTEGER NOT NULL DEFAULT 0, inserted_new INTEGER NOT NULL DEFAULT 0, skipped_duplicates INTEGER NOT NULL DEFAULT 0,
        skipped_ignored_accounts INTEGER NOT NULL DEFAULT 0, quarantined_rows INTEGER NOT NULL DEFAULT 0, summary_json TEXT NULL,
        uploaded_by_user_id INTEGER NOT NULL, committed_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE import_staging_rows (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, import_batch_id INTEGER NOT NULL,
        row_index INTEGER NOT NULL, row_type TEXT NOT NULL, status TEXT NOT NULL,
        parsed_json TEXT NULL, raw_row_json TEXT NULL, error_message TEXT NULL
    );
    CREATE TABLE transaction_type_mappings (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, scope_key TEXT NOT NULL UNIQUE,
        institution TEXT NOT NULL, broker_type_raw TEXT NOT NULL, canonical_behavior_code TEXT NOT NULL,
        affects_quantity INTEGER NOT NULL DEFAULT 0, affects_cost_basis INTEGER NOT NULL DEFAULT 0, affects_cash INTEGER NOT NULL DEFAULT 0,
        description TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE global_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, isin TEXT UNIQUE, ticker TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'STOCK', currency TEXT NOT NULL DEFAULT 'SEK', is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE family_assets (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, global_asset_id INTEGER NULL,
        parent_asset_id INTEGER NULL, underlying_asset_id INTEGER NULL, exposure_direction TEXT NULL,
        isin TEXT NULL, ticker TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'STOCK',
        currency TEXT NOT NULL DEFAULT 'SEK', country TEXT NULL, market_mic TEXT NULL,
        is_active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'ACTIVE'
    );
    CREATE TABLE investment_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        import_batch_id INTEGER NULL, family_asset_id INTEGER NULL, transaction_date TEXT NOT NULL,
        settlement_date TEXT NULL, broker_type_raw TEXT NOT NULL, canonical_behavior_code TEXT NOT NULL,
        quantity TEXT NOT NULL DEFAULT '0.000000', price_native TEXT NULL, amount_native TEXT NULL,
        amount_sek TEXT NOT NULL DEFAULT '0.00', fee_sek TEXT NOT NULL DEFAULT '0.00', tax_sek TEXT NOT NULL DEFAULT '0.00',
        fx_rate TEXT NOT NULL DEFAULT '1.000000', currency TEXT NOT NULL DEFAULT 'SEK',
        intra_day_seq INTEGER NOT NULL DEFAULT 1, row_hash TEXT NOT NULL,
        is_quarantined INTEGER NOT NULL DEFAULT 0, quarantine_reason TEXT NULL, raw_row_json TEXT NULL,
        UNIQUE(family_id, row_hash)
    );
    CREATE TABLE position_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        family_asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL,
        quantity TEXT NOT NULL DEFAULT '0.000000', avg_cost_sek TEXT NOT NULL DEFAULT '0.000000',
        market_price_native TEXT NOT NULL DEFAULT '0.000000', fx_rate TEXT NOT NULL DEFAULT '1.000000',
        market_value_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00',
        import_batch_id INTEGER NULL, UNIQUE(family_id, account_id, family_asset_id, snapshot_date)
    );
    CREATE TABLE investment_performance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NULL,
        snapshot_date TEXT NOT NULL, total_market_value_sek TEXT NOT NULL DEFAULT '0.00',
        total_cost_basis_sek TEXT NOT NULL DEFAULT '0.00', net_deposits_sek TEXT NOT NULL DEFAULT '0.00',
        realized_pnl_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00',
        dividends_sek TEXT NOT NULL DEFAULT '0.00', fees_sek TEXT NOT NULL DEFAULT '0.00',
        taxes_sek TEXT NOT NULL DEFAULT '0.00', twr_index TEXT NOT NULL DEFAULT '100.000000'
    );
    CREATE TABLE daily_prices (id INTEGER PRIMARY KEY AUTOINCREMENT, global_asset_id INTEGER NOT NULL, price_date TEXT NOT NULL, close_price TEXT NOT NULL, currency TEXT NOT NULL DEFAULT 'SEK', UNIQUE(global_asset_id, price_date));
    CREATE TABLE fx_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, base_currency TEXT NOT NULL, quote_currency TEXT NOT NULL, rate_date TEXT NOT NULL, rate TEXT NOT NULL);
    CREATE TABLE ai_usage_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NULL,
        workflow_type TEXT NOT NULL, model_name TEXT NULL, model_mode TEXT NULL,
        tokens_in INTEGER NOT NULL DEFAULT 0, tokens_out INTEGER NOT NULL DEFAULT 0,
        cost_usd TEXT NOT NULL DEFAULT '0.000000', cost_sek TEXT NOT NULL DEFAULT '0.00',
        fx_usd_sek TEXT NOT NULL DEFAULT '10.500000', latency_ms INTEGER NULL,
        status TEXT NOT NULL DEFAULT 'SUCCESS', error_code TEXT NULL
    );
");

// Seed familjer & användare
$pdo->exec("
    INSERT INTO families (id, name, slug) VALUES (1, 'Familjen Ett', 'familjen-ett'), (2, 'Familjen Två', 'familjen-tva');
    INSERT INTO users (id, email, display_name, is_system_admin) VALUES
        (1, 'sysadmin@test.se', 'Sys Admin', 1),
        (2, 'admin1@test.se', 'Admin Ett', 0),
        (3, 'member1@test.se', 'Medlem Ett', 0),
        (4, 'admin2@test.se', 'Admin Två', 0);
    INSERT INTO family_memberships (family_id, user_id, role) VALUES
        (1, 2, 'FAMILY_ADMIN'), (1, 3, 'FAMILY_MEMBER'), (2, 4, 'FAMILY_ADMIN');
");

// Injicera test-PDO i Database::connection() via reflektion så Auth::auditLog() & Database::transaction() använder den
$dbRef = new ReflectionClass(\MinEkonomi\Core\Database::class);
$dbProp = $dbRef->getProperty('connection');
$dbProp->setAccessible(true);
$dbProp->setValue(null, $pdo);

// Seeda alla 44 globala primitivmappningar via ImportPrimitiveRegistry
$seedList = [];
foreach (ImportPrimitiveRegistry::globalSeedMappings() as $norm => $seed) {
    $seedList[] = [
        'raw_type_sample' => $seed['sample'],
        'primitive_code'  => $seed['primitive'],
        'source'          => 'GLOBAL_SEED',
        'confidence'      => 100,
        'ai_reason'       => $seed['reason'],
    ];
}
$seededCount = ImportPrimitiveRegistry::saveMappings($pdo, null, null, $seedList);
$assert($seededCount === 44, 'Global seed laddade exakt 44 primitivmappningar (31 Avanza + 13 Nordnet/SE/EN)', "Fick {$seededCount}");

// Kontrollera migreringsfilens innehåll
$migSql = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/2026_12_27_self_learning_type_mappings.sql');
$assert(str_contains($migSql, 'CREATE TABLE IF NOT EXISTS `import_type_mappings`'), 'Migrationsfilen skapar import_type_mappings');
$assert(str_contains($migSql, 'deduplicate_paired_issue_qty'), 'Migrationsfilen lägger till deduplicate_paired_issue_qty');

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
        'workflows'               => [
            'analyze_import_format' => 'analyze_import_format',
            'classify_import_types' => 'classify_import_types',
        ],
        'timeout_seconds'         => 10,
        'fallback_usd_sek_rate'   => 10.50,
    ],
]);

$crypto = new CryptoService();
$sysAdminCtx = new TenantContext(userId: 1, email: 'sysadmin@test.se', displayName: 'Sys Admin', isSystemAdmin: true, activeFamilyId: 1, activeFamilyName: 'Familjen Ett', familyRole: TenantContext::ROLE_FAMILY_ADMIN, idleTimeoutMinutes: 120, csrfToken: str_repeat('a', 64));
$fam1AdminCtx = new TenantContext(userId: 2, email: 'admin1@test.se', displayName: 'Admin Ett', isSystemAdmin: false, activeFamilyId: 1, activeFamilyName: 'Familjen Ett', familyRole: TenantContext::ROLE_FAMILY_ADMIN, idleTimeoutMinutes: 120, csrfToken: str_repeat('b', 64));
$fam1MemberCtx = new TenantContext(userId: 3, email: 'member1@test.se', displayName: 'Medlem Ett', isSystemAdmin: false, activeFamilyId: 1, activeFamilyName: 'Familjen Ett', familyRole: TenantContext::ROLE_FAMILY_MEMBER, idleTimeoutMinutes: 120, csrfToken: str_repeat('c', 64));
$fam2AdminCtx = new TenantContext(userId: 4, email: 'admin2@test.se', displayName: 'Admin Två', isSystemAdmin: false, activeFamilyId: 2, activeFamilyName: 'Familjen Två', familyRole: TenantContext::ROLE_FAMILY_ADMIN, idleTimeoutMinutes: 120, csrfToken: str_repeat('d', 64));

$tmpDir = sys_get_temp_dir() . '/min_ekonomi_sl_test_' . bin2hex(random_bytes(4));
@mkdir($tmpDir, 0700, true);

// Mock-AI som fångar alla anrop för att verifiera PII-frihet & antal AI-anrop
$aiCalls = [];
$mockTransport = static function (string $path, array $payload) use (&$aiCalls): array {
    $aiCalls[] = $payload;
    $wf = (string) ($payload['workflow'] ?? '');
    if ($wf === 'classify_import_types') {
        $items = json_decode((string) ($payload['variables']['unknown_types_json'] ?? '[]'), true) ?: [];
        $classifications = [];
        foreach ($items as $it) {
            $rt = (string) ($it['raw_type'] ?? '');
            $rLow = mb_strtolower($rt, 'UTF-8');
            if (str_contains($rLow, 'omvandling')) {
                $classifications[] = ['raw_type' => $rt, 'primitive_code' => 'SECURITY_QTY_ADJUST', 'confidence' => 95, 'reason' => 'Endast antal med ISIN — bolagshändelse.'];
            } elseif (str_contains($rLow, 'källskatt')) {
                $classifications[] = ['raw_type' => $rt, 'primitive_code' => 'EXPENSE_OR_TAX', 'confidence' => 96, 'reason' => 'Källskatt ger negativt kassaflöde utan att ändra antal.'];
            } elseif (str_contains($rLow, 'sälj avslut')) {
                $classifications[] = ['raw_type' => $rt, 'primitive_code' => 'TRADE_SELL', 'confidence' => 94, 'reason' => 'Positivt belopp och negativt antal — sälj.'];
            } else {
                $classifications[] = ['raw_type' => $rt, 'primitive_code' => 'IGNORE_INFO_ROW', 'confidence' => 92, 'reason' => 'Informationsrad utan belopp/antal.'];
            }
        }
        return [
            'success'     => true,
            'model'       => 'claude-haiku-4',
            'billingCost' => '$0.000500',
            'usage'       => ['tokensIn' => 120, 'tokensOut' => 60],
            'result'      => ['classifications' => $classifications],
        ];
    }
    return [
        'success'     => true,
        'model'       => 'claude-haiku-4',
        'billingCost' => '$0.001200',
        'usage'       => ['tokensIn' => 300, 'tokensOut' => 110],
        'result'      => [
            'import_format_result' => [
                'source_name'                => 'Nordnet',
                'target_domain'              => 'INVESTMENT_TRANSACTIONS',
                'suggested_account_category' => 'INVESTMENT',
                'confidence_pct'             => 95,
                'header_row_index'           => 0,
                'column_map'                 => [
                    'transaction_date' => 'Bokföringsdag',
                    'account'          => 'Depå',
                    'broker_type_raw'  => 'Transaktionstyp',
                    'instrument_name'  => 'Värdepapper',
                    'quantity'         => 'Antal',
                    'price_native'     => 'Kurs',
                    'amount_sek'       => 'Belopp',
                    'currency'         => 'Valuta',
                    'isin'             => 'ISIN',
                ],
                'parsing_rules'  => ['date_format' => 'YYYY-MM-DD', 'decimal_separator' => ',', 'invert_amount_sign' => false],
                'account_source' => ['mode' => 'COLUMN', 'column_name' => 'Depå'],
                'uncertainties'  => [],
            ],
        ],
    ];
};

$aiClient = new MindStudioClient($pdo, $mockTransport);
$gate = new UniversalImportGate($pdo, $crypto, $aiClient);

// =============================================================================
// SCENARIO 1: Okänd mäklare (Nordnet) med 4 okända transaktionstyper
// =============================================================================
echo "\n--- Scenario 1: Okänd mäklare (Nordnet) med 4 okända transaktionstyper ---\n";
// Ta bort "omvandling inlägg" från seed så alla 4 typer är genuint okända i detta scenario
$pdo->exec("DELETE FROM import_type_mappings WHERE raw_type_normalized = 'omvandling inlägg'");

$nordnetCsv = $tmpDir . '/nordnet_1.csv';
file_put_contents(
    $nordnetCsv,
    "\xEF\xBB\xBFBokföringsdag;Depå;Transaktionstyp;Värdepapper;Antal;Kurs;Belopp;Valuta;ISIN\n"
    . "2026-01-10;9101-1234567;KÖPT;Erik Kundson AB;100;100,00;-10000,00;SEK;SE0001234567\n"
    . "2026-01-11;9101-1234567;KÖPT;Erik Kundson AB;50;100,00;-5000,00;SEK;SE0001234567\n"
    . "2026-01-12;9101-1234567;KÖPT;Erik Kundson AB;50;100,00;-5000,00;SEK;SE0001234567\n"
    . "2026-01-13;9101-1234567;KÖPT;Erik Kundson AB;10;100,00;-1000,00;SEK;SE0001234567\n"
    . "2026-01-14;9101-1234567;KÖPT;Erik Kundson AB;10;100,00;-1000,00;SEK;SE0001234567\n"
    // Alla 4 okända typer ligger EFTER rad 5 för att bevisa hel-filsskanning!
    . "2026-02-01;9101-1234567;OMVANDLING INLÄGG;Erik Kundson AB;20;;;SEK;SE0001234567\n"
    . "2026-02-05;9101-1234567;UTD. KÄLLSKATT;Erik Kundson AB;240;;-150,00;SEK;SE0001234567\n"
    . "2026-02-10;9101-1234567;SÄLJ AVSLUT;Erik Kundson AB;-40;120,00;4800,00;SEK;SE0001234567\n"
    . "2026-02-15;9101-1234567;INFO MEDDELANDE;Notis från mäklaren för erik@example.com;;;;SEK;\n"
);

$aiCalls = [];
$up1 = $gate->processUpload($fam1AdminCtx, $nordnetCsv, 'nordnet_2026.csv');
$assert(($up1['status'] ?? '') === 'NEEDS_CONFIRMATION', 'Nordnet pausar i Pre-Import Gate');
$assert(!empty($up1['requires_type_step']), 'Steg Transaktionstyper aktiveras');
$sugs = $up1['unknown_type_suggestions'] ?? [];
$assert(count($sugs) === 4, 'Hel-filsskanning hittade exakt 4 okända typer bortom rad 5', 'Fick ' . count($sugs));

$sugByNorm = [];
foreach ($sugs as $s) {
    $sugByNorm[$s['raw_type_normalized']] = $s;
}
$assert(($sugByNorm['omvandling inlägg']['suggested_primitive'] ?? '') === 'SECURITY_QTY_ADJUST', 'OMVANDLING INLÄGG -> SECURITY_QTY_ADJUST');
$assert(($sugByNorm['utd. källskatt']['suggested_primitive'] ?? '') === 'EXPENSE_OR_TAX', 'UTD. KÄLLSKATT -> EXPENSE_OR_TAX');
$assert(($sugByNorm['sälj avslut']['suggested_primitive'] ?? '') === 'TRADE_SELL', 'SÄLJ AVSLUT -> TRADE_SELL');
$assert(($sugByNorm['info meddelande']['suggested_primitive'] ?? '') === 'IGNORE_INFO_ROW', 'INFO MEDDELANDE -> IGNORE_INFO_ROW');

// Verifiera att PII aldrig skickades till klassificeringsanropet
$classifyPayload = '';
foreach ($aiCalls as $c) {
    if (($c['workflow'] ?? '') === 'classify_import_types') {
        $classifyPayload = json_encode($c, JSON_UNESCAPED_UNICODE);
    }
}
$assert($classifyPayload !== '', 'classify_import_types anropades via MindStudioClient');
$assert(!str_contains($classifyPayload, '9101-1234567'), '0 råa kontonummer skickades till classify_import_types');
$assert(!str_contains($classifyPayload, 'erik@example.com'), '0 e-postadresser skickades till classify_import_types');
$assert(!str_contains($classifyPayload, 'Erik Kundson'), '0 värdepappers-/kundnamn skickades till classify_import_types');

// Lokal heuristik-fallback fungerar utan AI
$localRes = ImportTypeClassifier::classifyUnknownTypes($fam1AdminCtx, [
    ['raw_type' => 'OMVANDLING INLÄGG', 'raw_type_normalized' => 'omvandling inlägg', 'row_count' => 2, 'has_amount_pct' => 0, 'amount_sign' => 'none', 'has_quantity_pct' => 100, 'quantity_sign' => 'positive', 'has_isin_pct' => 100, 'has_price_pct' => 0, 'institution_hint' => 'Nordnet', 'pattern_badge' => 'Endast antal'],
    ['raw_type' => 'UTD. KÄLLSKATT', 'raw_type_normalized' => 'utd. källskatt', 'row_count' => 1, 'has_amount_pct' => 100, 'amount_sign' => 'negative', 'has_quantity_pct' => 100, 'quantity_sign' => 'positive', 'has_isin_pct' => 100, 'has_price_pct' => 0, 'institution_hint' => 'Nordnet', 'pattern_badge' => 'Neg. belopp'],
    ['raw_type' => 'SÄLJ AVSLUT', 'raw_type_normalized' => 'sälj avslut', 'row_count' => 1, 'has_amount_pct' => 100, 'amount_sign' => 'positive', 'has_quantity_pct' => 100, 'quantity_sign' => 'negative', 'has_isin_pct' => 100, 'has_price_pct' => 100, 'institution_hint' => 'Nordnet', 'pattern_badge' => 'Pos. belopp'],
    ['raw_type' => 'INFO MEDDELANDE', 'raw_type_normalized' => 'info meddelande', 'row_count' => 1, 'has_amount_pct' => 0, 'amount_sign' => 'none', 'has_quantity_pct' => 0, 'quantity_sign' => 'none', 'has_isin_pct' => 0, 'has_price_pct' => 0, 'institution_hint' => 'Nordnet', 'pattern_badge' => 'Inget belopp/antal'],
], null);
$assert(
    $localRes[0]['suggested_primitive'] === 'SECURITY_QTY_ADJUST'
    && $localRes[1]['suggested_primitive'] === 'EXPENSE_OR_TAX'
    && $localRes[2]['suggested_primitive'] === 'TRADE_SELL'
    && $localRes[3]['suggested_primitive'] === 'IGNORE_INFO_ROW',
    'Lokal PHP-heuristik klassificerar alla 4 okända typer korrekt utan AI'
);

// Bekräfta & importera med sparad profil + typmappningar
$ua1 = $up1['unknown_accounts'][0];
$commit1 = $gate->confirmStagingSession($fam1AdminCtx, $up1['staging_token'], [
    'save_profile' => true,
    'profile'      => $up1['profile'],
    'transaction_type_mappings' => [
        'omvandling inlägg' => 'SECURITY_QTY_ADJUST',
        'utd. källskatt'    => 'EXPENSE_OR_TAX',
        'sälj avslut'       => 'TRADE_SELL',
        'info meddelande'   => 'IGNORE_INFO_ROW',
    ],
    'account_decisions' => [
        $ua1['account_key'] => [
            'action'           => 'CREATE_NEW',
            'account_key'      => $ua1['account_key'],
            'display_name'     => 'Nordnet Aktie',
            'institution'      => 'Nordnet',
            'account_category' => 'INVESTMENT',
        ],
    ],
]);
$assert(($commit1['quarantined_rows'] ?? -1) === 0, 'Scenario 1 commit: 0 karantänrader');
$assert(($commit1['inserted_new'] ?? 0) === 8, 'Scenario 1 commit: 8 transaktioner sparade (INFO-rad hoppades över rent)', 'Fick ' . ($commit1['inserted_new'] ?? 0));
$assert(($commit1['ignored_info_rows'] ?? 0) === 1, 'Scenario 1 commit: 1 IGNORE_INFO_ROW ignorerades utan karantän');

// Verifiera att UTD. KÄLLSKATT (med antal=240!) ALDRIG ändrade aktieantalet: 100+50+50+10+10 + 20 (omvandling) - 40 (sälj) = 200 st!
$engine = new CorporateActionEngine($pdo);
$recalc1 = $engine->recalculateForFamily(1, false);
$posQty1 = '0.000000';
foreach ($recalc1['positions_by_root_asset'] as $pRow) {
    $posQty1 = (string) $pRow['quantity'];
}
$assert(bccomp($posQty1, '200.000000', 6) === 0, 'UTD. KÄLLSKATT med antal=240 ändrade ej aktieantal (exakt 200 st)', "Fick {$posQty1}");

$savedMapsCount = (int) $pdo->query("SELECT COUNT(*) FROM import_type_mappings WHERE family_id = 1 AND source = 'AI_CONFIRMED'")->fetchColumn();
$assert($savedMapsCount === 4, 'Alla 4 bekräftade mappningar sparades i import_type_mappings (AI_CONFIRMED)', "Fick {$savedMapsCount}");

// =============================================================================
// SCENARIO 2: Självlärande återimport (0 okända typer, 0 AI-anrop)
// =============================================================================
echo "\n--- Scenario 2: Självlärande återimport ---\n";
$nordnetCsv2 = $tmpDir . '/nordnet_2.csv';
file_put_contents(
    $nordnetCsv2,
    "\xEF\xBB\xBFBokföringsdag;Depå;Transaktionstyp;Värdepapper;Antal;Kurs;Belopp;Valuta;ISIN\n"
    . "2026-03-01;9101-1234567;OMVANDLING INLÄGG;Erik Kundson AB;10;;;SEK;SE0001234567\n"
    . "2026-03-02;9101-1234567;INFO MEDDELANDE;Ny notis;;;;SEK;\n"
);
$aiCalls = [];
$up2 = $gate->processUpload($fam1AdminCtx, $nordnetCsv2, 'nordnet_mars.csv');
$assert(($up2['status'] ?? '') === 'COMMITTED', 'Återimport auto-committar direkt', 'Fick ' . ($up2['status'] ?? ''));
$assert(count($aiCalls) === 0, 'Återimport gjorde exakt 0 AI-anrop', 'Fick ' . count($aiCalls));
$recalc2 = $engine->recalculateForFamily(1, false);
$posQty2 = '0.000000';
foreach ($recalc2['positions_by_root_asset'] as $pRow) {
    $posQty2 = (string) $pRow['quantity'];
}
$assert(bccomp($posQty2, '210.000000', 6) === 0, 'Återimport lade till 10 st via OMVANDLING INLÄGG (200 -> 210)', "Fick {$posQty2}");

// =============================================================================
// SCENARIO 3: Avanza 25-årsscenariot (parade emissionsrader, tom beskrivning, skatt med antal, Byte/ISIN-swap)
// =============================================================================
echo "\n--- Scenario 3: Avanza 25-årsscenariot & generella sanitetsheuristiker ---\n";
// Återställ global omvandling inlägg
ImportPrimitiveRegistry::saveMappings($pdo, null, null, [
    ['raw_type_sample' => 'OMVANDLING INLÄGG', 'primitive_code' => 'SECURITY_QTY_ADJUST', 'source' => 'GLOBAL_SEED', 'confidence' => 100, 'ai_reason' => 'seed'],
]);

// Spara verifierad global Avanza 10-kolumners profil
$avanzaHeaders = ['Datum', 'Konto', 'Typ av transaktion', 'Värdepapper/beskrivning', 'Antal', 'Kurs', 'Belopp', 'Courtage', 'Valuta', 'ISIN'];
$avanzaFp = ImportProfileMatcher::computeFingerprint('CSV', $avanzaHeaders);
$pdo->prepare(
    "INSERT INTO import_profiles (family_id, source_name, file_kind, target_domain, format_fingerprint, profile_json, is_verified, deduplicate_paired_issue_qty)
     VALUES (NULL, 'Avanza', 'CSV', 'INVESTMENT_TRANSACTIONS', :fp, :pj, 1, 1)"
)->execute([
    ':fp' => $avanzaFp,
    ':pj' => json_encode([
        'adapter'          => 'AVANZA',
        'header_row_index' => 0,
        'expected_headers' => $avanzaHeaders,
        'column_map'       => [
            'transaction_date' => 'Datum', 'account' => 'Konto', 'broker_type_raw' => 'Typ av transaktion',
            'instrument_name'  => 'Värdepapper/beskrivning', 'quantity' => 'Antal', 'price_native' => 'Kurs',
            'amount_sek'       => 'Belopp', 'fee_sek' => 'Courtage', 'currency' => 'Valuta', 'isin' => 'ISIN',
        ],
        'parsing_rules'    => ['date_format' => 'YYYY-MM-DD', 'decimal_separator' => ',', 'invert_amount_sign' => false, 'deduplicate_paired_issue_qty' => true],
        'account_source'   => ['mode' => 'COLUMN', 'column_name' => 'Konto'],
    ], JSON_UNESCAPED_UNICODE),
]);

// Förregistrera Avanza-konto för Familj 1
$avzBidx = $crypto->buildSourceAccountBlindIndex(1, 'Avanza', '6328575');
$pdo->prepare(
    "INSERT INTO accounts (family_id, account_category, institution, display_name, account_number_bidx, account_number_masked, is_active)
     VALUES (1, 'INVESTMENT', 'Avanza', 'Avanza ISK', :bidx, '****8575', 1)"
)->execute([':bidx' => $avzBidx]);

$avanzaCsv = $tmpDir . '/avanza_25y.csv';
file_put_contents(
    $avanzaCsv,
    "\xEF\xBB\xBFDatum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Courtage;Valuta;ISIN\n"
    // Tom beskrivning på ränta & preliminärskatt (10 kolumner: Datum;Konto;Typ;Beskr;Antal;Kurs;Belopp;Courtage;Valuta;ISIN)
    . "2020-01-05;6328575;Inlåningsränta;;;;125,00;;SEK;\n"
    . "2020-01-05;6328575;Preliminärskatt kapitalränta;;;;-37,50;;SEK;\n"
    // Preliminärskatt utdelning MED ifyllt Antal = 124 (ska EJ ändra antal!)
    . "2020-05-10;6328575;Köp;Alfa Bolag AB;124;100,00;-12400,00;;SEK;SE0000000001\n"
    . "2020-05-15;6328575;Preliminärskatt utdelning;Alfa Bolag AB;124;;-62,00;;SEK;SE0000000001\n"
    // 2020-mönstret: Teckning likvid (Antal=1000, -10000) + Nyemission (Antal=1000, 0) samma dag/ISIN -> exakt 1000 st!
    . "2020-06-20;6328575;Teckning likvid;Beta Emission AB;1000;10,00;-10000,00;;SEK;SE0000000002\n"
    . "2020-06-20;6328575;Nyemission;Beta Emission AB;1000;;;;SEK;SE0000000002\n"
    // 2023-mönstret: Teckning likvid (utan Antal, -69960) + Teckning inlägg (Antal=6996, 0) -> exakt 6996 st!
    . "2023-04-10;6328575;Teckning likvid;Gamma AB;;;-69960,00;;SEK;SE0000000003\n"
    . "2023-04-10;6328575;Teckning inlägg;Gamma AB;6996;;;;SEK;SE0000000003\n"
    // Byte / ISIN-swap samma dag (gammalt ISIN -> nytt ISIN) utan Belopp: kostnadsunderlag 12400 SEK förs över!
    . "2024-02-01;6328575;Byte;Alfa Bolag AB;-124;;;;SEK;SE0000000001\n"
    . "2024-02-01;6328575;Byte värdepapper;Alfa New AB;124;;;;SEK;SE0000000099\n"
    // Inlösen av värdelös rättighet utan belopp (0 div / ej negativt GAV)
    . "2024-03-01;6328575;Inlösen;Gamma TR;-50;;;;SEK;SE0000000088\n"
    // Sakutdelning utan belopp
    . "2024-04-01;6328575;Utdelning värdepapper;Delta Spin AB;15;;;;SEK;SE0000000004\n"
);

$aiCalls = [];
$avzRes = $gate->processUpload($fam1AdminCtx, $avanzaCsv, 'avanza_25y.csv');
$assert(($avzRes['status'] ?? '') === 'COMMITTED', 'Avanza 25-årsfil auto-committar direkt (0 okända typer)', 'Fick ' . ($avzRes['status'] ?? '') . ' ' . json_encode($avzRes['gate_reasons'] ?? []));
$assert(count($aiCalls) === 0, 'Avanza 25-årsfil gjorde 0 AI-anrop');
$assert(($avzRes['quarantined_rows'] ?? -1) === 0, 'Avanza 25-årsfil: 0 karantänrader');
$assert(($avzRes['paired_issue_deduplicated'] ?? 0) === 1, 'Detekterade & deduplicerade 2020-mönstret (1 parade emission)');

$recalc3 = $engine->recalculateForFamily(1, false);
$posByRoot = $recalc3['positions_by_root_asset'] ?? [];
$checkAssetQtyAndGav = static function (string $isin) use ($pdo, &$posByRoot): array {
    $s = $pdo->prepare('SELECT id FROM family_assets WHERE family_id = 1 AND isin = :isin LIMIT 1');
    $s->execute([':isin' => $isin]);
    $aid = (int) ($s->fetchColumn() ?: 0);
    if ($aid > 0 && isset($posByRoot[$aid])) {
        return [
            'quantity'     => (string) $posByRoot[$aid]['quantity'],
            'avg_cost_sek' => (string) $posByRoot[$aid]['avg_cost_sek'],
        ];
    }
    return ['quantity' => '0', 'avg_cost_sek' => '0'];
};

$beta = $checkAssetQtyAndGav('SE0000000002');
$assert(bccomp((string) $beta['quantity'], '1000.000000', 6) === 0 && bccomp((string) $beta['avg_cost_sek'], '10.000000', 2) === 0,
    '2020-mönster: Beta Emission har exakt 1 000 st & GAV 10,00 kr (ej dubbelräknad)',
    json_encode($beta)
);

$gamma = $checkAssetQtyAndGav('SE0000000003');
$assert(bccomp((string) $gamma['quantity'], '6996.000000', 6) === 0 && bccomp((string) $gamma['avg_cost_sek'], '10.000000', 2) === 0,
    '2023-mönster: Gamma AB har exakt 6 996 st & GAV 10,00 kr',
    json_encode($gamma)
);

$alfaOld = $checkAssetQtyAndGav('SE0000000001');
$alfaNew = $checkAssetQtyAndGav('SE0000000099');
$assert(bccomp((string) $alfaOld['quantity'], '0.000000', 6) === 0,
    'Byte ut: gamla Alfa ISIN har exakt 0 st (Preliminärskatt med antal=124 störde ej)',
    json_encode($alfaOld)
);
$assert(bccomp((string) $alfaNew['quantity'], '124.000000', 6) === 0 && bccomp((string) $alfaNew['avg_cost_sek'], '100.000000', 2) === 0,
    'Byte in: nya Alfa New AB fick exakt 124 st & överfört GAV 100,00 kr (12 400 kr)',
    json_encode($alfaNew)
);

$delta = $checkAssetQtyAndGav('SE0000000004');
$assert(bccomp((string) $delta['quantity'], '15.000000', 6) === 0, 'Utdelning värdepapper utan belopp gav 15 st');

// =============================================================================
// SCENARIO 4: Befordra till global mall + RBAC + Familj 2 instant 0-AI match
// =============================================================================
echo "\n--- Scenario 4: Befordra till global mall, RBAC & cross-family 0-AI ---\n";
$globalSvc = new GlobalImportProfileService($pdo);

$famAdminBlocked = false;
try {
    $globalSvc->listDashboard($fam1AdminCtx);
} catch (RuntimeException) {
    $famAdminBlocked = true;
}
$assert($famAdminBlocked, 'RBAC: FAMILY_ADMIN nekas åtkomst till GlobalImportProfileService');

$memberBlocked = false;
try {
    $globalSvc->listDashboard($fam1MemberCtx);
} catch (RuntimeException) {
    $memberBlocked = true;
}
$assert($memberBlocked, 'RBAC: FAMILY_MEMBER nekas åtkomst till GlobalImportProfileService');

$dash = $globalSvc->listDashboard($sysAdminCtx);
$nordnetFamProf = null;
foreach ($dash['promotable_family_profiles'] as $pf) {
    if (($pf['source_name'] ?? '') === 'Nordnet') {
        $nordnetFamProf = $pf;
        break;
    }
}
$assert($nordnetFamProf !== null, 'System Admin ser anonymiserad Nordnet-kandidat');
$assert(!array_key_exists('family_id', $nordnetFamProf ?? []), 'Kandidat exponerar aldrig family_id');
$assert((int) ($nordnetFamProf['type_mappings_count'] ?? 0) === 4, 'Kandidaten visar 4 kopplade typmappningar');

$promoted = $globalSvc->promoteFamilyProfile($sysAdminCtx, (int) $nordnetFamProf['id'], ['merge_on_exists' => true]);
$assert(($promoted['action'] ?? '') === 'PUBLISHED', 'Nordnet-mallen befordrades till ny global mall');
$assert((int) ($promoted['promoted_type_mappings_count'] ?? 0) === 4, 'Alla 4 typmappningar befordrades globalt (PROMOTED_GLOBAL)');

// Verifiera audit_logs
$auditHit = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'GLOBAL_IMPORT_PROFILE_PUBLISHED'")->fetchColumn();
$assert($auditHit >= 1, 'Befordran loggades i audit_logs');

// Familj 2 laddar upp samma Nordnet-format med alla 4 typerna -> 0 AI-anrop & 0 okända typer!
$nordnetFam2Csv = $tmpDir . '/nordnet_fam2.csv';
file_put_contents(
    $nordnetFam2Csv,
    "\xEF\xBB\xBFBokföringsdag;Depå;Transaktionstyp;Värdepapper;Antal;Kurs;Belopp;Valuta;ISIN\n"
    . "2026-05-01;9101-7778888;OMVANDLING INLÄGG;Bolag X;50;;;SEK;SE0009999991\n"
    . "2026-05-02;9101-7778888;UTD. KÄLLSKATT;Bolag X;50;;-45,00;SEK;SE0009999991\n"
    . "2026-05-03;9101-7778888;SÄLJ AVSLUT;Bolag X;-10;50,00;500,00;SEK;SE0009999991\n"
    . "2026-05-04;9101-7778888;INFO MEDDELANDE;Notis;;;;SEK;\n"
);
$aiCalls = [];
$fam2Up = $gate->processUpload($fam2AdminCtx, $nordnetFam2Csv, 'nordnet_fam2.csv');
$assert(($fam2Up['match_type'] ?? '') === 'EXACT', 'Familj 2 fick omedelbar EXACT-träff mot global Nordnet-mall');
$assert(empty($fam2Up['requires_format_step']), 'Familj 2 behöver inte Steg A (format)');
$assert(empty($fam2Up['requires_type_step']), 'Familj 2 har 0 okända transaktionstyper');
$assert(count($aiCalls) === 0, 'Familj 2 gjorde 0 AI-anrop (0 tokens)');

// =============================================================================
// SCENARIO 5: Polymorf Övrigt (och Other/Diverse/Misc) — rad-smart tolkning
// =============================================================================
echo "\n--- Scenario 5: Polymorf Övrigt & övriga slasktyper ---\n";

// Testa även mot gammal seed (övrigt -> EXPENSE_OR_TAX) för att bevisa att den rad-smarta
// resolvern skyddar både före och efter databasmigreringen!
$pdo->exec("UPDATE import_type_mappings SET primitive_code = 'EXPENSE_OR_TAX', source = 'GLOBAL_SEED' WHERE raw_type_normalized = 'övrigt' AND family_id IS NULL");

// Enhetskontroller på ImportPrimitiveRegistry::resolveRowPrimitive()
$assert(
    ImportPrimitiveRegistry::resolveRowPrimitive('EXPENSE_OR_TAX', 'Other', ['quantity' => '100', 'amount_sek' => '', 'isin' => 'SE0000108656']) === 'SECURITY_QTY_ADJUST',
    'Resolver: Other med Antal!=0 & tomt Belopp -> SECURITY_QTY_ADJUST'
);
$assert(
    ImportPrimitiveRegistry::resolveRowPrimitive('EXPENSE_OR_TAX', 'Diverse', ['quantity' => '6', 'amount_sek' => '-312.00', 'isin' => 'SE0009408520'], true, true) === 'COST_ADJUST_ONLY',
    'Resolver: Diverse parad nyemission (Antal>0, Belopp<0) -> COST_ADJUST_ONLY'
);
$assert(
    ImportPrimitiveRegistry::resolveRowPrimitive('EXPENSE_OR_TAX', 'Misc', ['quantity' => '10', 'amount_sek' => '-500.00', 'isin' => 'SE0000001111'], false, true) === 'TRADE_BUY',
    'Resolver: Misc fristående (Antal>0, Belopp<0) -> TRADE_BUY'
);
$assert(
    ImportPrimitiveRegistry::resolveRowPrimitive('EXPENSE_OR_TAX', 'Övrig transaktion', ['quantity' => '-10', 'amount_sek' => '600.00', 'isin' => 'SE0000001111']) === 'TRADE_SELL',
    'Resolver: Övrig transaktion (Antal<0, Belopp>0) -> TRADE_SELL'
);
$assert(
    ImportPrimitiveRegistry::resolveRowPrimitive('EXPENSE_OR_TAX', 'Övrigt', ['quantity' => '', 'amount_sek' => '-50.00', 'isin' => '']) === 'EXPENSE_OR_TAX',
    'Resolver: Övrigt utan Antal & Belopp=-50 -> EXPENSE_OR_TAX'
);
$assert(
    ImportPrimitiveRegistry::resolveRowPrimitive('EXPENSE_OR_TAX', 'Övrigt', ['quantity' => '', 'amount_sek' => '50.00', 'isin' => '']) === 'INCOME_CASH',
    'Resolver: Övrigt utan Antal & Belopp=+50 -> INCOME_CASH'
);
$assert(
    ImportPrimitiveRegistry::resolveRowPrimitive(null, 'OKÄND MÄKLARTYP', ['quantity' => '50', 'amount_sek' => '', 'isin' => 'SE0000108656']) === null,
    'Resolver: Genuint okänd typ ($basePrimitive=null) lämnas null så Transaktionstyper-steget triggas'
);
$assert(
    ImportPrimitiveRegistry::resolveRowPrimitive('INCOME_CASH', 'Känd utdelning', ['quantity' => '50', 'amount_sek' => '', 'isin' => 'SE0000108656']) === 'SECURITY_QTY_ADJUST',
    'Resolver: Känd typ utan belopp med Antal!=0 & ISIN -> SECURITY_QTY_ADJUST'
);

// End-to-end Avanza CSV med alla tre polymorfa Övrigt-fallen i samma fil
$ovrigtCsv = $tmpDir . '/avanza_ovrigt_polymorphic.csv';
file_put_contents(
    $ovrigtCsv,
    "\xEF\xBB\xBFDatum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Courtage;Valuta;ISIN\n"
    // Fall 1: Historiskt inlägg utan belopp (Ericsson B, 530 st)
    . "2015-05-10;6328575;Övrigt;Ericsson B;530;;;;SEK;SE0000108656\n"
    // Fall 2: Parad Övrigt-nyemission samma dag & ISIN (Tobii-emission 2016: 6 st för 312 kr)
    . "2016-12-22;6328575;Övrigt;Tobii Emission;6;52,00;-312,00;;SEK;SE0009408520\n"
    . "2016-12-22;6328575;Övrigt;Tobii Emission;6;;;;SEK;SE0009408520\n"
    // Fall 3a: Fristående Övrigt med Antal > 0 och Belopp < 0 -> TRADE_BUY
    . "2017-01-15;6328575;Övrigt;Omega AB;10;50,00;-500,00;;SEK;SE0000007777\n"
    // Fall 3b & 3c: Kontant Övrigt utan Antal -> EXPENSE_OR_TAX (-50) & INCOME_CASH (+50)
    . "2017-02-01;6328575;Övrigt;Övrig avgift;;;-50,00;;SEK;\n"
    . "2017-02-02;6328575;Övrigt;Övrig ersättning;;;50,00;;SEK;\n"
);

$aiCalls = [];
$ovrRes = $gate->processUpload($fam1AdminCtx, $ovrigtCsv, 'avanza_ovrigt_polymorphic.csv');
$assert(($ovrRes['status'] ?? '') === 'COMMITTED', 'Polymorf Övrigt-fil auto-committar direkt', 'Fick ' . ($ovrRes['status'] ?? '') . ' ' . json_encode($ovrRes['gate_reasons'] ?? []));
$assert(($ovrRes['quarantined_rows'] ?? -1) === 0, 'Polymorf Övrigt-fil: 0 karantänrader', 'Fick ' . ($ovrRes['quarantined_rows'] ?? -1));
$assert(($ovrRes['inserted_new'] ?? 0) === 6, 'Polymorf Övrigt-fil: alla 6 rader importerades rent', 'Fick ' . ($ovrRes['inserted_new'] ?? 0));
$assert(($ovrRes['paired_issue_deduplicated'] ?? 0) === 1, 'Parad Övrigt-emission deduplicerades (1 par)', 'Fick ' . ($ovrRes['paired_issue_deduplicated'] ?? 0));
$assert(count($aiCalls) === 0, 'Polymorf Övrigt-fil gjorde 0 AI-anrop');

// Kontrollera DB-beteendekoder för samtliga 6 rader
$codeRows = $pdo->query(
    "SELECT transaction_date, amount_sek, quantity, canonical_behavior_code
     FROM investment_transactions
     WHERE family_id = 1 AND broker_type_raw = 'Övrigt'
     ORDER BY transaction_date ASC, amount_sek ASC"
)->fetchAll(PDO::FETCH_ASSOC);
$assert(count($codeRows) === 6, '6 Övrigt-rader sparades i investment_transactions');

$byDateAmt = [];
foreach ($codeRows as $cr) {
    $byDateAmt[$cr['transaction_date'] . '|' . number_format((float) $cr['amount_sek'], 2, '.', '')] = $cr['canonical_behavior_code'];
}
$assert(($byDateAmt['2015-05-10|0.00'] ?? '') === 'SECURITY_QTY_ADJUST', 'Ericsson B (530 st, 0 kr) sparad som SECURITY_QTY_ADJUST');
$assert(($byDateAmt['2016-12-22|-312.00'] ?? '') === 'SUBSCRIPTION_PAYMENT_CASH', 'Tobii betald rad (-312 kr) sparad som SUBSCRIPTION_PAYMENT_CASH');
$assert(($byDateAmt['2016-12-22|0.00'] ?? '') === 'SECURITY_QTY_ADJUST', 'Tobii 0-kr-rad sparad som SECURITY_QTY_ADJUST');
$assert(($byDateAmt['2017-01-15|-500.00'] ?? '') === 'BUY', 'Fristående Övrigt (10 st, -500 kr) sparad som BUY');
$assert(($byDateAmt['2017-02-01|-50.00'] ?? '') === 'OTHER_FEE_OR_ADJUSTMENT', 'Kontant Övrigt (-50 kr, inget antal) sparad som OTHER_FEE_OR_ADJUSTMENT');
$assert(($byDateAmt['2017-02-02|50.00'] ?? '') === 'DIVIDEND', 'Kontant Övrigt (+50 kr, inget antal) sparad som DIVIDEND');

// Kontrollera att inget falskt family_asset skapades för "Övrig avgift"
$fakeFeeAssetCount = (int) $pdo->query("SELECT COUNT(*) FROM family_assets WHERE family_id = 1 AND name = 'Övrig avgift'")->fetchColumn();
$assert($fakeFeeAssetCount === 0, 'Inget falskt värdepapper skapades för kontant Övrig avgift (OTHER_FEE_OR_ADJUSTMENT)');

// Kontrollera innehav & GAV efter recalculation
$recalc5 = $engine->recalculateForFamily(1, false);
$posByRoot = $recalc5['positions_by_root_asset'] ?? [];
$eric = $checkAssetQtyAndGav('SE0000108656');
$assert(bccomp((string) $eric['quantity'], '530.000000', 6) === 0, 'Ericsson B har exakt 530 st', json_encode($eric));

$tobii = $checkAssetQtyAndGav('SE0009408520');
$assert(
    bccomp((string) $tobii['quantity'], '6.000000', 6) === 0
    && bccomp((string) $tobii['avg_cost_sek'], '52.000000', 2) === 0,
    'Tobii parad Övrigt-emission: exakt 6 st (inte 12 st) och GAV 52,00 kr (312 kr totalt)',
    json_encode($tobii)
);

$omega = $checkAssetQtyAndGav('SE0000007777');
$assert(
    bccomp((string) $omega['quantity'], '10.000000', 6) === 0
    && bccomp((string) $omega['avg_cost_sek'], '50.000000', 2) === 0,
    'Omega AB fristående Övrigt: exakt 10 st & GAV 50,00 kr',
    json_encode($omega)
);

// =============================================================================
// SCENARIO 6: Kontonamnmatchning (display_name), pensionssekretess,
//             tom-kontoradering & intradagsordning (samma datum & ISIN)
// =============================================================================
echo "\n--- Scenario 6: Kontonamnmatchning, pensionssekretess, tom-kontoradering & intradagsordning ---\n";

// 6a. Skapa konto från positionsfil (9553-2086216, display_name = 'Bilspar')
$bilBidx = $crypto->computeBlindIndex(1, 'Avanza', '9553-2086216');
$bilEnc = $crypto->encryptAccountNumber(1, '9553-2086216');
$pdo->prepare(
    "INSERT INTO accounts (family_id, account_category, institution, display_name, account_number_enc, account_number_bidx, account_number_masked, is_active)
     VALUES (1, 'INVESTMENT', 'Avanza', 'Bilspar', :enc, :bidx, '****6216', 1)"
)->execute([':enc' => $bilEnc, ':bidx' => $bilBidx]);
$bilsparId = (int) $pdo->lastInsertId();

// Skapa ett privat pensionskonto för en annan familjemedlem (user_id = 2)
$secretPenBidx = $crypto->computeBlindIndex(1, 'Avanza', '9553-9999999');
$pdo->prepare(
    "INSERT INTO accounts (family_id, account_category, owner_user_id, institution, display_name, account_number_bidx, account_number_masked, is_active)
     VALUES (1, 'PENSION', 2, 'Avanza', 'Hemlig Pension', :bidx, '****9999', 1)"
)->execute([':bidx' => $secretPenBidx]);

$bilCsv = $tmpDir . '/avanza_bilspar_textname.csv';
file_put_contents(
    $bilCsv,
    "\xEF\xBB\xBFDatum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Courtage;Valuta;ISIN\n"
    . "2024-06-15;Bilspar;Insättning;Månadsspar;;;1000,00;;SEK;\n"
    . "2024-06-15;Hemlig Pension;Insättning;Privat;;;500,00;;SEK;\n"
);
$bilRes = $gate->processUpload($fam1AdminCtx, $bilCsv, 'avanza_bilspar.csv');
$assert(($bilRes['status'] ?? '') === 'NEEDS_CONFIRMATION', 'CSV med Bilspar + Hemlig Pension pausar i Steg B');

$uaByLabel = [];
foreach (($bilRes['unknown_accounts'] ?? []) as $ua) {
    $uaByLabel[(string) ($ua['display_label'] ?? $ua['label_masked'] ?? '')] = $ua;
}

$bilUa = $uaByLabel['Bilspar'] ?? null;
$assert($bilUa !== null, 'Bilspar listades som okänt konto i Steg B');
$assert(($bilUa['suggested_action'] ?? '') === 'LINK_EXISTING', 'Bilspar förväljs automatiskt som LINK_EXISTING');
$assert((int) ($bilUa['suggested_target_account_id'] ?? 0) === $bilsparId, 'Bilspar matchade rätt konto-ID (9553-2086216)');
$assert(str_contains((string) ($bilUa['suggested_match_reason'] ?? ''), 'Bilspar'), 'Bilspar har tydlig förklaring i suggested_match_reason');

$penUa = $uaByLabel['Hemlig Pension'] ?? null;
$assert($penUa !== null, 'Hemlig Pension listades utan att kopplas');
$assert(($penUa['suggested_action'] ?? '') === 'CREATE_NEW', 'Annan medlems privata PENSION-konto föreslås ALDRIG som LINK_EXISTING');
$assert(($penUa['suggested_target_account_id'] ?? null) === null, 'Annan medlems privata PENSION-konto läcker inget konto-ID');

// 6b. Radering av helt tomt konto vs konto med transaktioner
$acctSvc = new \MinEkonomi\Services\Accounts\AccountService($pdo, $crypto);
$emptyDeleted = $acctSvc->deleteEmptyAccount($fam1AdminCtx, $bilsparId);
$assert(!empty($emptyDeleted['deleted']) && (int) $emptyDeleted['account_id'] === $bilsparId, 'AccountService::deleteEmptyAccount raderade helt tomt konto');

$avzAcctId = (int) $pdo->query("SELECT id FROM accounts WHERE family_id = 1 AND display_name = 'Avanza ISK' LIMIT 1")->fetchColumn();
$blocked409 = false;
try {
    $acctSvc->deleteEmptyAccount($fam1AdminCtx, $avzAcctId);
} catch (RuntimeException $e) {
    $blocked409 = ($e->getCode() === 409);
}
$assert($blocked409, 'AccountService::deleteEmptyAccount blockerar radering av konto med transaktioner (409)');

// 6c. Intradagsordning: Sälj (-69 st) insatt FÖRE Värdepappersinsättning (+69 st) samma datum & ISIN -> 0 st!
$pdo->prepare(
    "INSERT INTO family_assets (family_id, isin, name, asset_type, currency, is_active)
     VALUES (1, 'ZZ0000190126', 'Fraktion Test AB', 'STOCK', 'SEK', 1)"
)->execute();
$fracAssetId = (int) $pdo->lastInsertId();

// Lägg SÄLJ först (lägre id) med både negativt och positivt tecken för två olika datum
$insTx = $pdo->prepare(
    "INSERT INTO investment_transactions (
        family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code,
        quantity, price_native, amount_native, amount_sek, fee_sek, tax_sek, fx_rate, currency,
        intra_day_seq, row_hash, is_quarantined
     ) VALUES (
        1, :aid, :faid, :dt, :btype, :code,
        :qty, 10.000000, :amt, :amt2, 0.00, 0.00, 1.000000, 'SEK',
        :seq, :hash, 0
     )"
);
// Test 1: SELL (-69) före SECURITY_QTY_ADJUST (+69)
$insTx->execute([':aid' => $avzAcctId, ':faid' => $fracAssetId, ':dt' => '2024-06-15', ':btype' => 'Sälj', ':code' => 'SELL', ':qty' => '-69.000000', ':amt' => '690.00', ':amt2' => '690.00', ':seq' => 1, ':hash' => hash('sha256', 'frac_sell_1')]);
$insTx->execute([':aid' => $avzAcctId, ':faid' => $fracAssetId, ':dt' => '2024-06-15', ':btype' => 'Värdepappersinsättning', ':code' => 'SECURITY_QTY_ADJUST', ':qty' => '69.000000', ':amt' => '0.00', ':amt2' => '0.00', ':seq' => 2, ':hash' => hash('sha256', 'frac_in_1')]);
// Test 2: SELL (+69 sign edge-case) före SECURITY_QTY_ADJUST (+69)
$insTx->execute([':aid' => $avzAcctId, ':faid' => $fracAssetId, ':dt' => '2024-07-01', ':btype' => 'Sälj', ':code' => 'SELL', ':qty' => '69.000000', ':amt' => '690.00', ':amt2' => '690.00', ':seq' => 1, ':hash' => hash('sha256', 'frac_sell_2')]);
$insTx->execute([':aid' => $avzAcctId, ':faid' => $fracAssetId, ':dt' => '2024-07-01', ':btype' => 'Värdepappersinsättning', ':code' => 'SECURITY_QTY_ADJUST', ':qty' => '69.000000', ':amt' => '0.00', ':amt2' => '0.00', ':seq' => 2, ':hash' => hash('sha256', 'frac_in_2')]);

$recalc6 = $engine->recalculateForFamily(1, false);
$posByRoot = $recalc6['positions_by_root_asset'] ?? [];
$frac = $checkAssetQtyAndGav('ZZ0000190126');
$assert(
    bccomp((string) $frac['quantity'], '0.000000', 6) === 0,
    'Intradagsordning: Värdepappersinsättning (+69) körs alltid före Sälj (-69/+69) samma dag -> exakt 0 st',
    json_encode($frac)
);

// 6d. Statisk kontroll av UI-dubblettvarning & 1-klicksknapp i import.js & mobile.js
$importJsSrc = (string) @file_get_contents($root . '/public/assets/import.js');
$mobileJsSrc = (string) @file_get_contents($root . '/public/assets/mobile.js');
$assert(str_contains($importJsSrc, 'data-ug-switch-existing') && str_contains($importJsSrc, 'renderDuplicateAccountWarning'), 'import.js har dubblettvarning & 1-klicksknapp i Steg B');
$assert(str_contains($mobileJsSrc, 'data-mgate-switch-existing') && str_contains($mobileJsSrc, 'renderMobileDupWarning'), 'mobile.js har dubblettvarning & 1-klicksknapp i Steg B');

// Städa tempkatalog
array_map('unlink', glob($tmpDir . '/*') ?: []);
@rmdir($tmpDir);

echo "\nTotalt: {$pass} PASS, {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
