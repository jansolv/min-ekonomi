<?php

declare(strict_types=1);

/**
 * Verifieringstest för Fas 2.1d (Min Ekonomi v2.0.0):
 *   1. ChatContextBuilder: berikad family_context_json innehåller ai_base_context,
 *      full investments-lista (värderingsband, zon, RSI, 1V/1M/52V, WATCHLIST,
 *      INDIRECT_HOLDING, DELISTED_FROZEN, certifikatlänk) samt focused_asset
 *      (6-sektionsrapport, 5 nyheter, senaste analyskort, kopplade certifikat) —
 *      med 0 PII-läckage (kontonummer, personnummer, kortnummer, e-post maskeras)
 *      och intakta publika ISIN/datum/siffror.
 *   2. Tenant-isolering: context_asset_id tillhörande en annan familj avvisas (404).
 *   3. ai_base_context: <= 4 000 tecken sparas för FAMILY_ADMIN, > 4 000 nekas (422),
 *      FAMILY_MEMBER nekas skrivning (403) och strikt familjeisolering.
 *   4. ChatService: sanitisering av stacked, sort (asc/desc/none) och [[CHART:i]]
 *      (bevarar giltiga, rensar ogiltiga), AES-256-GCM-kryptering av chat_messages,
 *      context_asset på sessionsobjekt & Database::reset()/reconnect()-stöd.
 *   5. AiUsageService: komplett sammanställning med färger & svenska etiketter
 *      för samtliga 10 v2.0-workflows inkl. SYSTEM_CRON (user_id IS NULL).
 *   6. Statisk kontroll av chat.js (XSS-säker GFM-tabellrendering) och nya API-endpoints.
 *
 * Körs med: php -d extension=pdo_sqlite tests/verify_phase2_1d.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\AiUsageService;
use MinEkonomi\Services\AI\ChatContextBuilder;
use MinEkonomi\Services\AI\ChatException;
use MinEkonomi\Services\AI\ChatService;
use MinEkonomi\Services\AI\MindStudioClient;

$passed = 0;
$failed = 0;

$assert = static function (bool $cond, string $label) use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "[OK]   {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
};

$tmpStorage = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'min_ekonomi_p21d_' . bin2hex(random_bytes(5));
@mkdir($tmpStorage . DIRECTORY_SEPARATOR . 'logs', 0755, true);

register_shutdown_function(static function () use ($tmpStorage): void {
    if (!is_dir($tmpStorage)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpStorage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($tmpStorage);
});

Config::loadArray([
    'app' => ['name' => 'Min Ekonomi', 'timezone' => 'Europe/Stockholm'],
    'storage' => ['base_path' => $tmpStorage, 'logs_path' => $tmpStorage . '/logs'],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS' => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_base_url'          => 'https://api.mindstudio.ai/developer/v2',
        'api_key'               => 'secret-test-key-21d',
        'app_id'                => 'base-app-id',
        'timeout_seconds'       => 30,
        'long_timeout_seconds'  => 180,
        'fallback_usd_sek_rate' => 10.50,
        'workflows' => [
            'finance_chat' => 'finance_chat',
        ],
    ],
]);

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
Database::setConnection($pdo);

$pdo->exec("
CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE, is_active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, display_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL,
    actor_user_id INTEGER NULL,
    actor_role TEXT NULL,
    action TEXT NOT NULL,
    entity_type TEXT NULL,
    entity_id TEXT NULL,
    metadata_json TEXT NULL,
    ip_address TEXT NULL,
    user_agent TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE category_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    flow_type TEXT NOT NULL,
    color_hex TEXT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    category_group_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE budget_versions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    budget_year INTEGER NOT NULL,
    version_no INTEGER NOT NULL DEFAULT 1,
    effective_from_month INTEGER NOT NULL DEFAULT 1,
    label TEXT NULL,
    note TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE budget_lines (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    budget_version_id INTEGER NOT NULL,
    category_id INTEGER NOT NULL,
    month_no INTEGER NOT NULL,
    amount_sek TEXT NOT NULL DEFAULT '0.00'
);
CREATE TABLE accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_category TEXT NOT NULL,
    institution TEXT NULL,
    display_name TEXT NOT NULL,
    account_number_enc TEXT NULL,
    account_number_bidx TEXT NULL,
    account_number_masked TEXT NULL,
    currency TEXT NOT NULL DEFAULT 'SEK',
    opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
    opening_balance_date TEXT NULL,
    credit_limit_sek TEXT NULL,
    interest_rate_pct TEXT NULL,
    include_in_net_worth INTEGER NOT NULL DEFAULT 1,
    is_active INTEGER NOT NULL DEFAULT 1,
    archived_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE account_balance_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    snapshot_date TEXT NOT NULL,
    balance_sek TEXT NOT NULL DEFAULT '0.00',
    source TEXT NOT NULL DEFAULT 'MANUAL',
    import_batch_id INTEGER NULL,
    note TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE bank_transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    booking_date TEXT NOT NULL,
    description_clean TEXT NOT NULL,
    amount_sek TEXT NOT NULL,
    category_id INTEGER NULL,
    is_extraordinary INTEGER NOT NULL DEFAULT 0,
    is_internal_transfer INTEGER NOT NULL DEFAULT 0,
    is_split INTEGER NOT NULL DEFAULT 0,
    review_status TEXT NOT NULL DEFAULT 'APPROVED',
    categorization_source TEXT NULL,
    row_hash TEXT NOT NULL
);
CREATE TABLE transaction_splits (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, category_id INTEGER NOT NULL, amount_sek TEXT NOT NULL, is_extraordinary INTEGER NOT NULL DEFAULT 0, extraordinary_note TEXT NULL, note TEXT NULL);
CREATE TABLE reconciliation_checkpoints (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, checkpoint_date TEXT NOT NULL, expected_balance_sek TEXT NOT NULL, actual_balance_sek TEXT NOT NULL, difference_sek TEXT NOT NULL DEFAULT '0.00', status TEXT NOT NULL DEFAULT 'MATCHED', note TEXT NULL);
CREATE TABLE ai_categorization_suggestions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, suggested_category_id INTEGER NOT NULL, confidence_pct INTEGER NOT NULL, reason TEXT NULL, model_name TEXT NULL, status TEXT NOT NULL DEFAULT 'PENDING');
CREATE TABLE import_staging_rows (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, import_batch_id INTEGER NOT NULL, status TEXT NOT NULL);
CREATE TABLE import_staging_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, status TEXT NOT NULL, expires_at TEXT NOT NULL);
CREATE TABLE sectors (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL,
    name TEXT NOT NULL,
    description TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    sort_order INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE global_assets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    isin TEXT NULL UNIQUE,
    ticker TEXT NULL,
    name TEXT NOT NULL,
    asset_type TEXT NOT NULL DEFAULT 'STOCK',
    currency TEXT NOT NULL DEFAULT 'SEK',
    price_symbol TEXT NULL
);
CREATE TABLE family_assets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    global_asset_id INTEGER NULL,
    parent_asset_id INTEGER NULL,
    underlying_asset_id INTEGER NULL,
    exposure_direction TEXT NULL,
    sector_id INTEGER NULL,
    isin TEXT NULL,
    ticker TEXT NULL,
    name TEXT NOT NULL,
    asset_type TEXT NOT NULL DEFAULT 'STOCK',
    currency TEXT NOT NULL DEFAULT 'SEK',
    country TEXT NULL,
    market_mic TEXT NULL,
    price_symbol TEXT NULL,
    status TEXT NOT NULL DEFAULT 'ACTIVE',
    is_active INTEGER NOT NULL DEFAULT 1,
    search_profile_json TEXT NULL,
    search_profile_updated_at TEXT NULL
);
CREATE TABLE daily_prices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    global_asset_id INTEGER NOT NULL,
    price_date TEXT NOT NULL,
    close_price REAL NOT NULL,
    currency TEXT NOT NULL DEFAULT 'SEK',
    source TEXT NOT NULL DEFAULT 'YAHOO',
    rsi_14 REAL NULL,
    change_1v_pct REAL NULL,
    change_1m_pct REAL NULL
);
CREATE TABLE fx_rates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    base_currency TEXT NOT NULL,
    quote_currency TEXT NOT NULL DEFAULT 'SEK',
    rate_date TEXT NOT NULL,
    rate TEXT NOT NULL
);
CREATE TABLE investment_transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    family_asset_id INTEGER NOT NULL,
    import_batch_id INTEGER NULL,
    transaction_date TEXT NOT NULL,
    settlement_date TEXT NULL,
    intra_day_seq INTEGER NOT NULL DEFAULT 0,
    broker_type_raw TEXT NOT NULL DEFAULT 'Köp',
    canonical_behavior_code TEXT NOT NULL DEFAULT 'BUY',
    quantity REAL NOT NULL DEFAULT 0,
    price_native REAL NULL,
    amount_native REAL NULL,
    amount_sek REAL NOT NULL DEFAULT 0,
    fee_sek REAL NOT NULL DEFAULT 0,
    tax_sek REAL NOT NULL DEFAULT 0,
    fx_rate REAL NOT NULL DEFAULT 1,
    currency TEXT NOT NULL DEFAULT 'SEK',
    is_quarantined INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE position_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    family_asset_id INTEGER NOT NULL,
    snapshot_date TEXT NOT NULL,
    quantity REAL NOT NULL DEFAULT 0,
    avg_cost_sek REAL NOT NULL DEFAULT 0,
    market_price_native REAL NULL,
    fx_rate REAL NOT NULL DEFAULT 1,
    market_value_sek REAL NOT NULL DEFAULT 0,
    unrealized_pnl_sek REAL NOT NULL DEFAULT 0,
    import_batch_id INTEGER NULL
);
CREATE TABLE investment_performance_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NULL,
    snapshot_date TEXT NOT NULL,
    total_market_value_sek REAL NOT NULL DEFAULT 0,
    total_cost_basis_sek REAL NOT NULL DEFAULT 0,
    twr_index REAL NOT NULL DEFAULT 100
);
CREATE TABLE reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    family_asset_id INTEGER NOT NULL,
    report_year INTEGER NOT NULL,
    report_quarter TEXT NOT NULL,
    ai_analysis_json TEXT NULL,
    valuation_currency TEXT NULL,
    neg_min REAL NULL,
    neg_max REAL NULL,
    neutral_min REAL NULL,
    neutral_max REAL NULL,
    pos_min REAL NULL,
    pos_max REAL NULL,
    generated_analysis_pdf_path TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE report_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    report_id INTEGER NOT NULL,
    original_file_name TEXT NOT NULL,
    mime_type TEXT NOT NULL,
    stored_file_path TEXT NOT NULL,
    file_sha256 TEXT NOT NULL,
    extracted_markdown_text TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE asset_news (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    url_hash TEXT NOT NULL,
    source_url TEXT NOT NULL,
    headline TEXT NOT NULL,
    news_summary TEXT NOT NULL,
    impact_analysis TEXT NULL,
    overall_sentiment TEXT NOT NULL DEFAULT 'NEUTRAL',
    published_at TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE asset_news_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    news_id INTEGER NOT NULL,
    family_asset_id INTEGER NULL,
    matched_entity_or_term TEXT NULL,
    asset_impact_sentiment TEXT NOT NULL DEFAULT 'NEUTRAL',
    asset_impact_note TEXT NULL
);
CREATE TABLE asset_analyses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    family_asset_id INTEGER NOT NULL,
    analysis_date TEXT NOT NULL,
    source TEXT NOT NULL DEFAULT 'ON_DEMAND',
    card_json TEXT NOT NULL,
    created_by_user_id INTEGER NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE weekly_newsletters (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    year_week TEXT NOT NULL,
    newsletter_date TEXT NOT NULL,
    asset_cards_json TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE family_newsletter_settings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL UNIQUE,
    news_sweep_enabled INTEGER NOT NULL DEFAULT 0,
    newsletter_enabled INTEGER NOT NULL DEFAULT 0,
    recipient_mode TEXT NOT NULL DEFAULT 'ALL_ACTIVE',
    recipient_user_ids_json TEXT NULL,
    ai_base_context TEXT NULL,
    updated_by_user_id INTEGER NULL,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE ai_usage_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    user_id INTEGER NULL,
    workflow_type TEXT NOT NULL,
    model_name TEXT NULL,
    model_mode TEXT NULL,
    tokens_in INTEGER NOT NULL DEFAULT 0,
    tokens_out INTEGER NOT NULL DEFAULT 0,
    cost_usd TEXT NOT NULL DEFAULT '0.000000',
    cost_sek TEXT NOT NULL DEFAULT '0.00',
    fx_usd_sek TEXT NOT NULL DEFAULT '10.500000',
    latency_ms INTEGER NULL,
    status TEXT NOT NULL DEFAULT 'SUCCESS',
    error_code TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE chat_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    context_family_asset_id INTEGER NULL,
    title TEXT NOT NULL DEFAULT 'Ny chatt',
    model_mode TEXT NOT NULL DEFAULT 'standard',
    total_cost_usd TEXT NOT NULL DEFAULT '0.000000',
    total_cost_sek TEXT NOT NULL DEFAULT '0.00',
    last_message_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE chat_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    chat_session_id INTEGER NOT NULL,
    role TEXT NOT NULL,
    content TEXT NOT NULL,
    charts_json TEXT NULL,
    follow_up_json TEXT NULL,
    model_used TEXT NULL,
    model_mode TEXT NULL,
    tokens_in INTEGER NOT NULL DEFAULT 0,
    tokens_out INTEGER NOT NULL DEFAULT 0,
    cost_usd TEXT NOT NULL DEFAULT '0.000000',
    cost_sek TEXT NOT NULL DEFAULT '0.00',
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
");

$crypto = new CryptoService();
$pdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'Familjen Alpha', 'alpha'), (2, 'Familjen Beta', 'beta')");
$pdo->exec("INSERT INTO users (id, email, display_name) VALUES (1, 'admin1@alpha.se', 'Alpha Admin'), (2, 'member1@alpha.se', 'Alpha Medlem'), (3, 'admin2@beta.se', 'Beta Admin')");
$pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2026-12-26', '10.500000')");
$pdo->exec("INSERT INTO sectors (id, family_id, name) VALUES (1, NULL, 'Teknik & Mjukvara')");

$encAcct = $crypto->encryptAccountNumber(1, '9159-123.456-4');
$pdo->prepare("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_enc, account_number_masked, is_active) VALUES
    (1, 1, 'LIQUID_BANK', 'Skandiabanken', 'Allkonto 9159-123.456-4', ?, '****-4', 1),
    (2, 1, 'INVESTMENT', 'Avanza', 'Avanza ISK', NULL, '****8575', 1)")->execute([$encAcct]);
$pdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source) VALUES (1, 1, '2026-12-20', '100000.00', 'MANUAL')");

$pdo->exec("INSERT INTO global_assets (id, isin, ticker, name, asset_type, currency) VALUES
    (10, 'SE0012673267', 'EVO', 'Evolution AB', 'STOCK', 'SEK')");
$pdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, underlying_asset_id, exposure_direction, sector_id, isin, ticker, name, asset_type, currency, status, is_active) VALUES
    (100, 1, 10, NULL, NULL, 1, 'SE0012673267', 'EVO', 'Evolution AB', 'STOCK', 'SEK', 'ACTIVE', 1),
    (101, 1, NULL, 100, 'INVERSE', 1, 'SE0000999001', 'BEAR EVO', 'BEAR EVO X3', 'CERTIFICATE', 'SEK', 'ACTIVE', 1),
    (102, 1, NULL, NULL, NULL, 1, 'SE0000115446', 'VOLV B', 'Volvo B', 'STOCK', 'SEK', 'WATCHLIST', 1),
    (103, 1, NULL, NULL, NULL, 1, 'SE0000222333', 'INDIR', 'Indirekt Bolag AB', 'STOCK', 'SEK', 'INDIRECT_HOLDING', 1),
    (105, 1, NULL, 103, 'LONG', 1, 'SE0000222999', 'BULL INDIR', 'BULL INDIR X2', 'CERTIFICATE', 'SEK', 'ACTIVE', 1),
    (104, 1, NULL, NULL, NULL, 1, 'SE0000444555', 'DEAD', 'Avnoterat Bolag AB', 'STOCK', 'SEK', 'DELISTED_FROZEN', 1),
    (200, 2, 10, NULL, NULL, 1, 'SE0012673267', 'EVO', 'Evolution AB', 'STOCK', 'SEK', 'ACTIVE', 1)");

$today = date('Y-m-d');
$pdo->prepare("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source, rsi_14, change_1v_pct, change_1m_pct) VALUES
    (10, ?, 800.0, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (10, ?, 1200.0, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (10, ?, 1020.0, 'SEK', 'YAHOO', 54.2, 2.5, 6.1)")
    ->execute([date('Y-m-d', strtotime('-180 days')), date('Y-m-d', strtotime('-60 days')), $today]);

$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, price_native, amount_sek) VALUES
    (1, 2, 100, '2026-06-01', 'Köp', 'BUY', 10, 900.0, -9000.0),
    (1, 2, 105, '2026-06-02', 'Köp', 'BUY', 5, 100.0, -500.0)");

// 6-sektionsrapport med publika siffror, ISO-datum och ISIN
$sixSec = [
    '1_sektor_och_bolagstyp' => ['sektor' => 'Teknik', 'sammanfattning' => 'Omsättning 5 200 MSEK per 2026-09-30 (ISIN SE0012673267).'],
    '2_radata_och_finansiella_nyckeltal' => ['omsattning' => '5 200 MSEK'],
    '3_sekventiell_analys' => ['kommentar' => 'Stabil tillväxt.'],
    '4_risker_och_mojligheter' => ['negativ_risker' => ['Reglering'], 'positiv_mojligheter' => ['USA-expansion']],
    '5_fundamentalt_varderingsresonemang' => ['kommentar' => 'Stark nettokassa.'],
    '6_teoretiska_varderingsscenarier' => ['valuta' => 'SEK'],
];
$pdo->prepare("INSERT INTO reports (family_id, family_asset_id, report_year, report_quarter, ai_analysis_json, valuation_currency, neg_min, neg_max, neutral_min, neutral_max, pos_min, pos_max) VALUES
    (1, 100, 2026, 'Q3', ?, 'SEK', 700, 850, 850, 1150, 1150, 1400)")
    ->execute([json_encode($sixSec, JSON_UNESCAPED_UNICODE)]);

// 6 bolagsnyheter (ska kappas till 5 i focused_asset)
for ($i = 1; $i <= 6; $i++) {
    $pdo->prepare("INSERT INTO asset_news (id, family_id, url_hash, source_url, headline, news_summary, overall_sentiment, published_at) VALUES (?, 1, ?, ?, ?, ?, 'POSITIVE', ?)")
        ->execute([$i, hash('sha256', "https://news.test/{$i}"), "https://news.test/{$i}", "Nyhet {$i} om Evolution", "Sammanfattning {$i}", date('Y-m-d H:i:s', time() - ($i * 3600))]);
    $pdo->prepare("INSERT INTO asset_news_links (family_id, news_id, family_asset_id, asset_impact_sentiment) VALUES (1, ?, 100, 'POSITIVE')")->execute([$i]);
}
$pdo->exec("INSERT INTO asset_analyses (family_id, family_asset_id, analysis_date, source, card_json) VALUES
    (1, 100, '2026-12-25 10:00:00', 'ON_DEMAND', '{\"sentiment\":\"POSITIVE\",\"signal_label\":\"Positiv\",\"conclusion\":\"Färsk bedömning\"}')");

$adminCtx = new TenantContext(1, 'admin1@alpha.se', 'Alpha Admin', false, 1, 'Familjen Alpha', 'FAMILY_ADMIN', 120, 'csrf-1');
$memberCtx = new TenantContext(2, 'member1@alpha.se', 'Alpha Medlem', false, 1, 'Familjen Alpha', 'FAMILY_MEMBER', 120, 'csrf-2');
$fam2Ctx = new TenantContext(3, 'admin2@beta.se', 'Beta Admin', false, 2, 'Familjen Beta', 'FAMILY_ADMIN', 120, 'csrf-3');

$builder = new ChatContextBuilder($pdo);

// --- 1. ai_base_context CRUD, max 4 000 tecken & RBAC ---
$dirtyPolicy = 'Horisont 10 år. Kontakta hemlig@familj.se, pnr 19850101-1234, kort 4539 1234 5678 9012, konto 9159-123.456-4.';
$savedCtx = $builder->saveBaseContext($adminCtx, $dirtyPolicy);
$assert($savedCtx['char_count'] === mb_strlen($dirtyPolicy, 'UTF-8'), '1a. saveBaseContext() sparar giltig text <= 4 000 tecken');
$assert($builder->getBaseContext(2)['ai_base_context'] === null, '1b. ai_base_context är strikt familjeisolerad');

$tooLong = str_repeat('a', 4001);
$rejectedLong = false;
try {
    $builder->saveBaseContext($adminCtx, $tooLong);
} catch (ChatException $e) {
    $rejectedLong = $e->getHttpStatus() === 422 && $e->getErrorCode() === 'AI_CONTEXT_TOO_LONG';
}
$assert($rejectedLong, '1c. saveBaseContext() nekar 4 001 tecken med HTTP 422');

$rejectedMember = false;
try {
    $builder->saveBaseContext($memberCtx, 'Otillåten ändring');
} catch (ChatException $e) {
    $rejectedMember = $e->getHttpStatus() === 403;
}
$assert($rejectedMember, '1d. FAMILY_MEMBER nekas spara ai_base_context (403)');

// --- 2. ChatContextBuilder berikad kontext & 0 PII-läckage ---
$ctxArr = $builder->build(1, ['year' => 2026], 100);
$ctxJson = json_encode($ctxArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

$assert(
    !str_contains($ctxJson, '9159-123.456-4')
    && !str_contains($ctxJson, '19850101-1234')
    && !str_contains($ctxJson, '4539 1234 5678 9012')
    && !str_contains($ctxJson, 'hemlig@familj.se'),
    '2a. 0 PII-läckage (kontonummer, personnummer, kortnummer och e-post helt maskerade)'
);
$assert(
    str_contains($ctxJson, 'SE0012673267')
    && str_contains($ctxJson, '2026-09-30')
    && str_contains($ctxJson, '5 200 MSEK'),
    '2b. Publika bolagsdata (ISIN, rapportdatum och siffertabeller) bevaras intakta'
);
$assert(
    isset($ctxArr['investments']['holdings'][0]['valuation']['zone'])
    && $ctxArr['investments']['holdings'][0]['valuation']['zone'] === 'Neutral'
    && $ctxArr['investments']['holdings'][0]['rsi_14'] === '54.20'
    && $ctxArr['investments']['holdings'][0]['range_52w']['min'] === '800.0000'
    && count($ctxArr['investments']['watchlist']) === 1
    && count($ctxArr['investments']['indirect']) === 1
    && count($ctxArr['investments']['delisted_frozen']) === 1,
    '2c. investments innehåller värderingszon, RSI, 52V, WATCHLIST, INDIRECT_HOLDING & DELISTED_FROZEN'
);
$assert(
    ($ctxArr['focused_asset']['family_asset_id'] ?? 0) === 100
    && isset($ctxArr['focused_asset']['latest_report']['ai_analysis']['1_sektor_och_bolagstyp'])
    && count($ctxArr['focused_asset']['latest_news'] ?? []) === 5
    && ($ctxArr['focused_asset']['latest_analysis_card']['source'] ?? '') === 'ON_DEMAND'
    && count($ctxArr['focused_asset']['linked_certificates'] ?? []) === 1,
    '2d. focused_asset innehåller 6-sektionsrapport, max 5 nyheter, senaste analyskort & länkade certifikat'
);

// --- 3. Tenant-isolering för context_asset_id ---
$capturedPayload = [];
$mockTransport = static function (string $endpoint, array $payload) use (&$capturedPayload): array {
    $capturedPayload = $payload;
    return [
        'success' => true,
        'result' => [
            'chat_result' => [
                'answer_markdown' => "Se grafen nedan:\n\n[[CHART:0]]\n\nOgiltig referens: [[CHART:5]]",
                'follow_up_suggestions' => ['Jämför med Volvo B'],
                'charts' => [
                    [
                        'type' => 'horizontal_bar',
                        'title' => 'Toppinnehav',
                        'unit' => 'SEK',
                        'stacked' => true,
                        'sort' => 'desc',
                        'categories' => ['A', 'B'],
                        'series' => [['name' => 'Värde', 'data' => [100, 200]]],
                    ],
                ],
            ],
        ],
        'billingCost' => '$0.015',
    ];
};

$msClient = new MindStudioClient($pdo, $mockTransport);
$chatSvc = new ChatService($pdo, $crypto, $msClient);

$blockedCrossTenant = false;
try {
    $chatSvc->sendMessage($adminCtx, ['user_message' => 'Berätta om bolaget', 'context_asset_id' => 200]);
} catch (ChatException $e) {
    $blockedCrossTenant = $e->getHttpStatus() === 404;
}
$assert($blockedCrossTenant, '3a. sendMessage() med annan familjs context_asset_id (200) avvisas med 404');

$blockedCreateCross = false;
try {
    $chatSvc->createSession($fam2Ctx, 'standard', 100);
} catch (ChatException $e) {
    $blockedCreateCross = $e->getHttpStatus() === 404;
}
$assert($blockedCreateCross, '3b. createSession() med annan familjs context_asset_id avvisas med 404');

// --- 4. ChatService: stacked/sort/[[CHART:i]], kryptering & context_asset ---
$sendRes = $chatSvc->sendMessage($adminCtx, [
    'user_message' => 'Analysera Evolution',
    'model_mode' => 'deep',
    'context_asset_id' => 100,
]);
$chart0 = $sendRes['assistant_message']['charts'][0] ?? [];
$ansText = (string) ($sendRes['assistant_message']['content'] ?? '');
$assert(
    ($chart0['stacked'] ?? false) === true
    && ($chart0['sort'] ?? '') === 'desc'
    && str_contains($ansText, '[[CHART:0]]')
    && !str_contains($ansText, '[[CHART:5]]'),
    '4a. sanitizeChatResult() bevarar stacked, sort, [[CHART:0]] och rensar ogiltig [[CHART:5]]'
);
$assert(
    ($sendRes['session']['context_asset']['id'] ?? 0) === 100
    && ($sendRes['session']['context_asset']['ticker'] ?? '') === 'EVO',
    '4b. session.context_asset returneras korrekt'
);

$rawEncRow = (string) $pdo->query("SELECT content FROM chat_messages WHERE role = 'ASSISTANT' ORDER BY id DESC LIMIT 1")->fetchColumn();
$assert(
    str_starts_with($rawEncRow, 'v1:') && !str_contains($rawEncRow, 'Se grafen'),
    '4c. chat_messages förblir krypterade med AES-256-GCM'
);

$hist = $chatSvc->listHistory($adminCtx, (int) $sendRes['session']['id']);
$assert(($hist['active_session']['context_asset']['id'] ?? 0) === 100, '4d. listHistory() returnerar context_asset på aktiv session');

$sentVarsJson = (string) ($capturedPayload['variables']['family_context_json'] ?? '');
$assert(
    str_contains($sentVarsJson, 'SE0012673267')
    && !str_contains($sentVarsJson, 'hemlig@familj.se')
    && !str_contains($sentVarsJson, '19850101-1234'),
    '4e. MindStudio finance_chat får intakt ISIN & 0 läckt PII'
);

// --- 5. AiUsageService: samtliga 10 workflows + färger + SYSTEM_CRON ---
$wfs = [
    'CATEGORIZE_BATCH', 'ANALYZE_IMPORT_FORMAT', 'EXTRACT_DOCUMENT_ROWS', 'FINANCE_CHAT',
    'QUARTERLY_REPORT', 'REPORT_REWRITE', 'ENTITY_DISCOVERY', 'DAILY_NEWS_SWEEP',
    'WEEKLY_NEWSLETTER', 'SINGLE_ASSET_ANALYSIS',
];
foreach ($wfs as $idx => $wf) {
    $uid = $idx >= 6 ? null : 1; // simulera cron-körningar
    $pdo->prepare("INSERT INTO ai_usage_logs (family_id, user_id, workflow_type, tokens_in, tokens_out, cost_usd, cost_sek, status, created_at) VALUES (1, ?, ?, 100, 50, '0.010000', '0.11', 'SUCCESS', ?)")
        ->execute([$uid, $wf, date('Y-m-d H:i:s')]);
}
$usageRep = (new AiUsageService($pdo))->getUsageReport($adminCtx, ['months' => 6]);
$foundWfs = array_column($usageRep['by_workflow'] ?? [], 'workflow_type');
$allColorsOk = true;
foreach ($usageRep['by_workflow'] ?? [] as $row) {
    if (empty($row['color']) || !str_starts_with((string) $row['color'], '#')) {
        $allColorsOk = false;
    }
}
$hasCronRow = false;
foreach ($usageRep['by_user'] ?? [] as $uRow) {
    if (!empty($uRow['is_cron']) && $uRow['user_id'] === null) {
        $hasCronRow = true;
    }
}
$assert(count(array_intersect($wfs, $foundWfs)) === 10 && $allColorsOk && $hasCronRow, '5a. AiUsageService returnerar alla 10 workflows med hex-färger och SYSTEM_CRON-rad');

// --- 6. Statiska XSS- & API-kontroller ---
$chatJs = (string) file_get_contents(dirname(__DIR__) . '/public/assets/chat.js');
$assert(
    str_contains($chatJs, 'isMarkdownTableSeparator')
    && str_contains($chatJs, 'renderMarkdownTableHTML')
    && str_contains($chatJs, 'formatInlineMarkdown(cellText)')
    && str_contains($chatJs, 'const escaped = esc(String(rawText'),
    '6a. chat.js escapear all GFM-tabellcelltext före HTML-formatering (XSS-säker)'
);

$apiFiles = [
    dirname(__DIR__) . '/public/api/admin/ai-context.php',
    dirname(__DIR__) . '/public/api/chat/send.php',
    dirname(__DIR__) . '/public/api/chat/history.php',
];
$badCalls = [];
foreach ($apiFiles as $file) {
    $tokens = token_get_all((string) file_get_contents($file));
    $cnt = count($tokens);
    for ($i = 0; $i < $cnt - 3; $i++) {
        $t = $tokens[$i];
        if (is_array($t) && $t[0] === T_STRING && $t[1] === 'Response') {
            $j = $i + 1;
            while ($j < $cnt && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (($tokens[$j][0] ?? null) !== T_DOUBLE_COLON) {
                continue;
            }
            $j++;
            while ($j < $cnt && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (!is_array($tokens[$j]) || $tokens[$j][1] !== 'ok') {
                continue;
            }
            $j++;
            while ($j < $cnt && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if ($tokens[$j] !== '(') {
                continue;
            }
            $depth = 1;
            $argIdx = 0;
            $arg2 = [];
            for ($k = $j + 1; $k < $cnt && $depth > 0; $k++) {
                $tk = $tokens[$k];
                if ($tk === '(' || $tk === '[') {
                    $depth++;
                } elseif ($tk === ')' || $tk === ']') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                } elseif ($tk === ',' && $depth === 1) {
                    $argIdx++;
                    continue;
                }
                if ($argIdx === 1 && $depth === 1 && (!is_array($tk) || $tk[0] !== T_WHITESPACE)) {
                    $arg2[] = $tk;
                }
            }
            if (count($arg2) === 1 && is_array($arg2[0]) && $arg2[0][0] === T_LNUMBER) {
                $badCalls[] = basename($file);
            }
        }
    }
}
$assert($badCalls === [], '6b. Inga Response::ok(..., <int>) i ai-context.php, chat/send.php eller chat/history.php');

echo "\n--- Resultat Fas 2.1d: {$passed} OK, {$failed} FAIL ---\n";
exit($failed > 0 ? 1 : 0);
