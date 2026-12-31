<?php

declare(strict_types=1);

/**
 * Verifieringstest för Fas 2.2 (Min Ekonomi v2.2.0):
 *   1. owner_user_id-validering på PENSION-konton (obligatoriskt, aktiv medlem i samma family_id).
 *   2. Strikt integritet utan fullmakt: även FAMILY_ADMIN ser 0 spår av annan medlems
 *      PENSION-konto i AccountService, PensionOverviewService, DashboardAnalyticsService,
 *      PortfolioOverviewService, AssetDetailService, TransactionService, ChatContextBuilder,
 *      DailyNewsSweepService och WeeklyNewsletterService.
 *   3. Fullmakter (READ_ONLY): ägare ger/återkallar enskilt konto & ALL_OWN_PENSION;
 *      icke-ägare får 403; självfullmakt & cross-family nekas; mottagare kan läsa men inte skriva (403).
 *   4. Exakta bcmath-summor för PensionOverviewService, Dashboard (include_pension=0|1),
 *      PortfolioOverviewService (pension_mode=exclude|include|only) utan dubbelräkning.
 *   5. Konsoliderad Avanza CSV via UniversalImportGate (10-kol + 11-kol tx + 8-kol pos globala profiler,
 *      0 AI-tokens, auto-förslag PENSION, FAMILY_MEMBER eget PENSION ok / annans 403, rollback).
 *   6. Statisk kontroll av Response::ok(..., <int>) på alla nya/ändrade API-endpoints.
 *
 * Körs med: php -d extension=pdo_sqlite tests/verify_pension_accounts.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountService;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\AI\ChatContextBuilder;
use MinEkonomi\Services\Dashboard\DashboardAnalyticsService;
use MinEkonomi\Services\Import\BankImportService;
use MinEkonomi\Services\Import\UniversalImportGate;
use MinEkonomi\Services\Investments\AssetDetailService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use MinEkonomi\Services\News\DailyNewsSweepService;
use MinEkonomi\Services\News\WeeklyNewsletterService;
use MinEkonomi\Services\Pension\PensionOverviewService;
use MinEkonomi\Services\Transactions\SplitService;
use MinEkonomi\Services\Transactions\TransactionService;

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

$assertThrowsCode = static function (callable $fn, int $expectedCode, string $label) use ($assert): void {
    try {
        $fn();
        $assert(false, "{$label} (kastade inget fel, väntade {$expectedCode})");
    } catch (Throwable $e) {
        $actual = (int) $e->getCode();
        $assert($actual === $expectedCode, "{$label} (kod={$actual}, msg={$e->getMessage()})");
    }
};

$tmpStorage = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'min_ekonomi_p22_' . bin2hex(random_bytes(5));
@mkdir($tmpStorage . DIRECTORY_SEPARATOR . 'logs', 0755, true);
@mkdir($tmpStorage . DIRECTORY_SEPARATOR . 'tmp_uploads', 0755, true);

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
    'storage' => [
        'base_path'        => $tmpStorage,
        'logs_path'        => $tmpStorage . '/logs',
        'tmp_uploads_path' => $tmpStorage . '/tmp_uploads',
    ],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY'          => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_key'               => '',
        'app_id'                => '',
        'fallback_usd_sek_rate' => 10.50,
    ],
]);

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
Database::setConnection($pdo);

// Minimal SQLite-kompatibel schema som täcker alla berörda tabeller i Fas 2.2
$pdo->exec("
CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE, currency TEXT NOT NULL DEFAULT 'SEK', is_active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, display_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1, is_system_admin INTEGER NOT NULL DEFAULT 0);
CREATE TABLE family_memberships (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    role TEXT NOT NULL DEFAULT 'FAMILY_MEMBER',
    is_active INTEGER NOT NULL DEFAULT 1,
    UNIQUE(family_id, user_id),
    FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL,
    user_id INTEGER NULL,
    actor_role TEXT NULL,
    action TEXT NOT NULL,
    entity_type TEXT NULL,
    entity_id TEXT NULL,
    metadata_json TEXT NULL,
    ip_address TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_category TEXT NOT NULL,
    owner_user_id INTEGER NULL,
    institution TEXT NOT NULL,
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
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
    FOREIGN KEY (owner_user_id) REFERENCES users(id)
);
CREATE TABLE account_access_grants (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    granted_to_user_id INTEGER NOT NULL,
    granted_by_user_id INTEGER NOT NULL,
    access_level TEXT NOT NULL DEFAULT 'READ_ONLY',
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, account_id, granted_to_user_id),
    FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
    FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    FOREIGN KEY (granted_to_user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (granted_by_user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE account_import_aliases (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    source_name TEXT NOT NULL,
    alias_bidx TEXT NOT NULL,
    alias_label_masked TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, source_name, alias_bidx)
);
CREATE TABLE ignored_external_accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    institution TEXT NOT NULL,
    account_number_bidx TEXT NOT NULL,
    label_masked TEXT NOT NULL,
    reason TEXT NULL,
    created_by_user_id INTEGER NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, account_number_bidx)
);
CREATE TABLE import_profiles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL,
    source_name TEXT NOT NULL,
    file_kind TEXT NOT NULL,
    target_domain TEXT NOT NULL,
    format_fingerprint TEXT NOT NULL,
    profile_json TEXT NOT NULL,
    default_account_id INTEGER NULL,
    is_verified INTEGER NOT NULL DEFAULT 0,
    created_by_user_id INTEGER NULL,
    last_used_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE import_batches (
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
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE account_balance_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    snapshot_date TEXT NOT NULL,
    balance_sek TEXT NOT NULL,
    source TEXT NOT NULL DEFAULT 'MANUAL',
    import_batch_id INTEGER NULL,
    note TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE reconciliation_checkpoints (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    checkpoint_date TEXT NOT NULL,
    expected_balance_sek TEXT NOT NULL,
    actual_balance_sek TEXT NOT NULL,
    difference_sek TEXT NOT NULL DEFAULT '0.00',
    status TEXT NOT NULL DEFAULT 'MATCHED',
    note TEXT NULL,
    created_by_user_id INTEGER NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE category_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    flow_type TEXT NOT NULL DEFAULT 'EXPENSE',
    color_hex TEXT NOT NULL DEFAULT '#0F766E',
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
    label TEXT NOT NULL DEFAULT 'Ursprunglig budget',
    note TEXT NULL,
    created_by_user_id INTEGER NULL,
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
CREATE TABLE bank_transactions (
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
    is_extraordinary INTEGER NOT NULL DEFAULT 0,
    extraordinary_note TEXT NULL,
    is_internal_transfer INTEGER NOT NULL DEFAULT 0,
    is_split INTEGER NOT NULL DEFAULT 0,
    review_status TEXT NOT NULL DEFAULT 'NEEDS_REVIEW',
    raw_row_json TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, row_hash)
);
CREATE TABLE transaction_splits (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    bank_transaction_id INTEGER NOT NULL,
    category_id INTEGER NOT NULL,
    amount_sek TEXT NOT NULL,
    is_extraordinary INTEGER NOT NULL DEFAULT 0,
    extraordinary_note TEXT NULL,
    note TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE categorization_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    priority INTEGER NOT NULL DEFAULT 100,
    match_type TEXT NOT NULL DEFAULT 'CONTAINS',
    pattern TEXT NOT NULL,
    account_id INTEGER NULL,
    min_amount TEXT NULL,
    max_amount TEXT NULL,
    month_mask INTEGER NULL,
    target_category_id INTEGER NOT NULL,
    always_review INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    hit_count INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE column_header_aliases (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL,
    scope_key TEXT NOT NULL UNIQUE,
    source_profile TEXT NOT NULL,
    source_header TEXT NOT NULL,
    canonical_field TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE kpi_definitions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL,
    sector_id INTEGER NULL,
    name TEXT NOT NULL,
    unit TEXT NOT NULL DEFAULT '',
    extraction_hint TEXT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE ai_categorization_suggestions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    bank_transaction_id INTEGER NOT NULL,
    suggested_category_id INTEGER NOT NULL,
    confidence_pct INTEGER NOT NULL DEFAULT 0,
    reason TEXT NULL,
    model_name TEXT NULL,
    status TEXT NOT NULL DEFAULT 'PENDING',
    decided_by_user_id INTEGER NULL,
    decided_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE transfer_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    from_transaction_id INTEGER NOT NULL,
    to_transaction_id INTEGER NOT NULL,
    match_method TEXT NOT NULL DEFAULT 'AUTO',
    confidence_pct INTEGER NOT NULL DEFAULT 100,
    created_by_user_id INTEGER NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE import_staging_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    token_hash TEXT NOT NULL UNIQUE,
    family_id INTEGER NOT NULL,
    created_by_user_id INTEGER NOT NULL,
    original_filename_clean TEXT NOT NULL,
    file_kind TEXT NOT NULL DEFAULT 'CSV',
    proposed_profile_json TEXT NOT NULL,
    payload_enc TEXT NOT NULL,
    gate_reasons_json TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'AWAITING_CONFIRMATION',
    expires_at TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE import_staging_rows (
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
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE global_assets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    isin TEXT NULL UNIQUE,
    ticker TEXT NULL,
    yahoo_symbol TEXT NULL,
    ft_symbol TEXT NULL,
    name TEXT NOT NULL,
    asset_type TEXT NOT NULL DEFAULT 'STOCK',
    currency TEXT NOT NULL DEFAULT 'SEK',
    exchange TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE daily_prices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    global_asset_id INTEGER NOT NULL,
    price_date TEXT NOT NULL,
    close_price TEXT NOT NULL,
    currency TEXT NOT NULL DEFAULT 'SEK',
    source TEXT NOT NULL DEFAULT 'YAHOO',
    rsi_14 TEXT NULL,
    change_1v_pct TEXT NULL,
    change_1m_pct TEXT NULL,
    fetched_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(global_asset_id, price_date)
);
CREATE TABLE fx_rates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    base_currency TEXT NOT NULL,
    quote_currency TEXT NOT NULL DEFAULT 'SEK',
    rate_date TEXT NOT NULL,
    rate TEXT NOT NULL,
    source TEXT NOT NULL DEFAULT 'RIKSBANK_OR_YAHOO',
    UNIQUE(base_currency, quote_currency, rate_date)
);
CREATE TABLE sectors (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL,
    name TEXT NOT NULL,
    description TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    sort_order INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE family_assets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    global_asset_id INTEGER NULL,
    parent_asset_id INTEGER NULL,
    underlying_asset_id INTEGER NULL,
    exposure_direction TEXT NULL,
    isin TEXT NULL,
    ticker TEXT NULL,
    name TEXT NOT NULL,
    asset_type TEXT NOT NULL DEFAULT 'STOCK',
    sector_id INTEGER NULL,
    currency TEXT NOT NULL DEFAULT 'SEK',
    market_mic TEXT NULL,
    country TEXT NULL,
    price_symbol TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'ACTIVE',
    search_profile_json TEXT NULL,
    search_profile_updated_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE
);
CREATE TABLE transaction_type_mappings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL,
    scope_key TEXT NOT NULL UNIQUE,
    institution TEXT NOT NULL DEFAULT 'AVANZA',
    broker_type_raw TEXT NOT NULL,
    canonical_behavior_code TEXT NOT NULL,
    affects_quantity INTEGER NOT NULL DEFAULT 0,
    affects_cost_basis INTEGER NOT NULL DEFAULT 0,
    affects_cash INTEGER NOT NULL DEFAULT 0,
    description TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE investment_transactions (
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
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, row_hash)
);
CREATE TABLE position_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    family_asset_id INTEGER NOT NULL,
    snapshot_date TEXT NOT NULL,
    quantity TEXT NOT NULL DEFAULT '0.000000',
    avg_cost_sek TEXT NOT NULL DEFAULT '0.000000',
    market_price_native TEXT NOT NULL DEFAULT '0.000000',
    fx_rate TEXT NOT NULL DEFAULT '1.000000',
    market_value_sek TEXT NOT NULL DEFAULT '0.00',
    unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00',
    import_batch_id INTEGER NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, account_id, family_asset_id, snapshot_date)
);
CREATE TABLE investment_performance_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NULL,
    snapshot_date TEXT NOT NULL,
    total_market_value_sek TEXT NOT NULL DEFAULT '0.00',
    total_cost_basis_sek TEXT NOT NULL DEFAULT '0.00',
    net_deposits_sek TEXT NOT NULL DEFAULT '0.00',
    realized_pnl_sek TEXT NOT NULL DEFAULT '0.00',
    unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00',
    dividends_sek TEXT NOT NULL DEFAULT '0.00',
    fees_sek TEXT NOT NULL DEFAULT '0.00',
    taxes_sek TEXT NOT NULL DEFAULT '0.00',
    twr_index TEXT NOT NULL DEFAULT '100.000000',
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    family_asset_id INTEGER NOT NULL,
    report_year INTEGER NOT NULL,
    report_quarter TEXT NOT NULL,
    ai_analysis_json TEXT NULL,
    valuation_currency TEXT NULL,
    neg_min TEXT NULL,
    neg_max TEXT NULL,
    neutral_min TEXT NULL,
    neutral_max TEXT NULL,
    pos_min TEXT NULL,
    pos_max TEXT NULL,
    generated_analysis_pdf_path TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE asset_news (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    url_hash TEXT NOT NULL,
    source_url TEXT NOT NULL,
    headline TEXT NOT NULL,
    news_summary TEXT NULL,
    impact_analysis TEXT NULL,
    overall_sentiment TEXT NOT NULL DEFAULT 'NEUTRAL',
    published_at TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, url_hash)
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
    macro_summary TEXT NULL,
    macro_sentiment TEXT NOT NULL DEFAULT 'NEUTRAL',
    asset_cards_json TEXT NULL,
    html_body TEXT NULL,
    sent_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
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
CREATE TABLE news_search_sources (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    family_asset_id INTEGER NULL,
    source_type TEXT NOT NULL,
    label TEXT NOT NULL,
    value_url_or_topic TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
");

// Seed familjer & användare
$pdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'Familj A', 'fam-a'), (2, 'Familj B', 'fam-b')");
$pdo->exec("INSERT INTO users (id, email, display_name, is_active) VALUES
    (1, 'anna@a.se', 'Anna Admin', 1),
    (2, 'bjorn@a.se', 'Björn Medlem', 1),
    (3, 'carl@b.se', 'Carl AnnanFamilj', 1)
");
$pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES
    (1, 1, 'FAMILY_ADMIN', 1),
    (1, 2, 'FAMILY_MEMBER', 1),
    (2, 3, 'FAMILY_ADMIN', 1)
");

// Seed transaction_type_mappings för Avanza
$pdo->exec("INSERT INTO transaction_type_mappings (scope_key, institution, broker_type_raw, canonical_behavior_code, affects_quantity, affects_cost_basis, affects_cash) VALUES
    ('global:AVANZA:kop', 'AVANZA', 'Köp', 'BUY', 1, 1, 1),
    ('global:AVANZA:salj', 'AVANZA', 'Sälj', 'SELL', 1, 1, 1),
    ('global:AVANZA:utdelning', 'AVANZA', 'Utdelning', 'DIVIDEND', 0, 0, 1),
    ('global:AVANZA:insattning', 'AVANZA', 'Insättning', 'DEPOSIT', 0, 0, 1)
");

// Seed globala Avanza CSV-formatprofiler (exakt samma SHA-256-fingeravtryck som database/seed.sql)
$fp10 = '2d7ec1f9594d285a0351c099570f67e2315cf6fa566f122ebe79f26b198242a1';
$fp11 = '5178afa9583e6e671b8014932ce50922587ce8a8f6bd22c7c2878cafe6b9778f';
$fp13 = '585a65b2c5c17391c47b58cb1ba080695b6dcdefeec15c96a177a04968baa6ae';
$fpPos = 'be3c9a2adad2f66258aa6f155947521a665e26b95b6e75aeae6748ac12662e72';
$tx10ProfJson = '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Courtage","Valuta","ISIN"],"column_map":{"transaction_date":"Datum","account":"Konto","broker_type_raw":"Typ av transaktion","instrument_name":"Värdepapper/beskrivning","quantity":"Antal","price_native":"Kurs","amount_sek":"Belopp","fee_sek":"Courtage","currency":"Valuta","isin":"ISIN"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}';
$tx11ProfJson = '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Courtage","Valuta","ISIN","Resultat"],"column_map":{"transaction_date":"Datum","account":"Konto","broker_type_raw":"Typ av transaktion","instrument_name":"Värdepapper/beskrivning","quantity":"Antal","price_native":"Kurs","amount_sek":"Belopp","fee_sek":"Courtage","currency":"Valuta","isin":"ISIN","realized_result_sek":"Resultat"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}';
$tx13ProfJson = '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Transaktionsvaluta","Courtage","Valutakurs","Instrumentvaluta","ISIN","Resultat"],"column_map":{"transaction_date":"Datum","account":"Konto","broker_type_raw":"Typ av transaktion","instrument_name":"Värdepapper/beskrivning","quantity":"Antal","price_native":"Kurs","amount_sek":"Belopp","transaction_currency":"Transaktionsvaluta","fee_sek":"Courtage","fx_rate":"Valutakurs","instrument_currency":"Instrumentvaluta","isin":"ISIN","realized_result_sek":"Resultat"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}';
$posProfJson  = '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Konto","Namn","Volym","GAV","Marknadsvärde","Valuta","ISIN","Typ"],"column_map":{"account":"Konto","instrument_name":"Namn","quantity":"Volym","avg_cost_sek":"GAV","market_value_sek":"Marknadsvärde","currency":"Valuta","isin":"ISIN","asset_type":"Typ"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}';
$stmtProf = $pdo->prepare('INSERT INTO import_profiles (family_id, source_name, file_kind, format_fingerprint, target_domain, profile_json, is_verified) VALUES (NULL, ?, ?, ?, ?, ?, 1)');
$stmtProf->execute(['Avanza', 'CSV', $fp10, 'INVESTMENT_TRANSACTIONS', $tx10ProfJson]);
$stmtProf->execute(['Avanza', 'CSV', $fp11, 'INVESTMENT_TRANSACTIONS', $tx11ProfJson]);
$stmtProf->execute(['Avanza', 'CSV', $fp13, 'INVESTMENT_TRANSACTIONS', $tx13ProfJson]);
$stmtProf->execute(['Avanza', 'CSV', $fpPos, 'INVESTMENT_POSITIONS', $posProfJson]);

$ctxAdmin = new TenantContext(1, 'anna@a.se', 'Anna Admin', false, 1, 'Familj A', 'FAMILY_ADMIN', 120, 'test-csrf-admin');
$ctxMember = new TenantContext(2, 'bjorn@a.se', 'Björn Medlem', false, 1, 'Familj A', 'FAMILY_MEMBER', 120, 'test-csrf-member');

$accSvc = new AccountService($pdo);
$vis = new AccountVisibilityService($pdo);
$pensionSvc = new PensionOverviewService($pdo);
$dashSvc = new DashboardAnalyticsService($pdo);
$poSvc = new PortfolioOverviewService($pdo);
$adSvc = new AssetDetailService($pdo);
$txSvc = new TransactionService($pdo);
$chatCtx = new ChatContextBuilder($pdo);
$newsSvc = new DailyNewsSweepService($pdo);
$nlSvc = new WeeklyNewsletterService($pdo);

echo "=== 1. owner_user_id-validering på PENSION-konton ===\n";
$bankAcc = $accSvc->createAccount($ctxAdmin, [
    'account_category'    => 'LIQUID_BANK',
    'institution'         => 'Skandiabanken',
    'display_name'        => 'Allkonto',
    'opening_balance_sek' => '50000.00',
    'opening_balance_date' => '2026-01-01',
]);
$invAcc = $accSvc->createAccount($ctxAdmin, [
    'account_category'    => 'INVESTMENT',
    'institution'         => 'Avanza',
    'display_name'        => 'Avanza ISK Gemensam',
    'opening_balance_sek' => '20000.00',
    'opening_balance_date' => '2026-01-01',
]);
// Cross-family ägare ska nekas
try {
    $accSvc->createAccount($ctxAdmin, [
        'account_category'    => 'PENSION',
        'institution'         => 'Alecta',
        'display_name'        => 'Otillåten korsägare',
        'owner_user_id'       => 3, // Familj B
        'opening_balance_sek' => '100000.00',
    ]);
    $assert(false, 'Cross-family owner_user_id ska nekas');
} catch (InvalidArgumentException) {
    $assert(true, 'Cross-family owner_user_id nekades');
}
// FAMILY_MEMBER får skapa eget PENSION-konto, men inte för annan medlem
$bjornPensionBal = $accSvc->createAccount($ctxMember, [
    'account_category'     => 'PENSION',
    'institution'          => 'Alecta',
    'display_name'         => 'Björns Alecta ITP',
    'opening_balance_sek'  => '300000.00',
    'opening_balance_date' => '2026-01-01',
]);
$assert((int) ($bjornPensionBal['owner_user_id'] ?? 0) === 2, 'FAMILY_MEMBER skapade eget PENSION-konto med owner_user_id=2');
$assertThrowsCode(static function () use ($accSvc, $ctxMember): void {
    $accSvc->createAccount($ctxMember, [
        'account_category'    => 'PENSION',
        'institution'         => 'AMF',
        'display_name'        => 'Annas AMF',
        'owner_user_id'       => 1,
        'opening_balance_sek' => '100000.00',
    ]);
}, 403, 'FAMILY_MEMBER nekas skapa PENSION-konto åt annan medlem (403)');
$assertThrowsCode(static function () use ($accSvc, $ctxMember): void {
    $accSvc->createAccount($ctxMember, [
        'account_category'    => 'LIQUID_BANK',
        'institution'         => 'SEB',
        'display_name'        => 'Otillåtet bankkonto',
        'opening_balance_sek' => '1000.00',
    ]);
}, 403, 'FAMILY_MEMBER nekas skapa icke-PENSION-konto (403)');

// Admin skapar eget PENSION-konto för Anna + ett värdepappersbaserat PENSION-konto för Björn
$annaPension = $accSvc->createAccount($ctxAdmin, [
    'account_category'     => 'PENSION',
    'institution'          => 'AMF',
    'display_name'         => 'Annas AMF Pension',
    'owner_user_id'        => 1,
    'opening_balance_sek'  => '150000.00',
    'opening_balance_date' => '2026-01-01',
]);
$bjornPensionSec = $accSvc->createAccount($ctxAdmin, [
    'account_category'     => 'PENSION',
    'institution'          => 'Avanza',
    'display_name'         => 'Björns Tjänstepension Avanza',
    'owner_user_id'        => 2,
    'opening_balance_sek'  => '10000.00',
    'opening_balance_date' => '2026-01-01',
]);
$assert(!empty($bjornPensionSec['private_to_owner']), 'Admin får private_to_owner=true när PENSION skapas åt annan medlem');

// Lägg in delad aktie på gemensamt ISK + privat aktie ENDAST på Björns pensionskonto + en banktx
$pdo->exec("INSERT INTO global_assets (id, isin, ticker, name, asset_type, currency) VALUES
    (1, 'SE0000108656', 'ERIC-B', 'Ericsson B', 'STOCK', 'SEK'),
    (2, 'SE0009999999', 'PRIV', 'Björns Privata Aktie AB', 'STOCK', 'SEK')
");
$pdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, isin, ticker, name, asset_type, currency, status) VALUES
    (1, 1, 1, 'SE0000108656', 'ERIC-B', 'Ericsson B', 'STOCK', 'SEK', 'ACTIVE'),
    (2, 1, 2, 'SE0009999999', 'PRIV', 'Björns Privata Aktie AB', 'STOCK', 'SEK', 'ACTIVE')
");
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES
    (1, '2026-12-20', '100.00', 'SEK', 'MANUAL'),
    (2, '2026-12-20', '200.00', 'SEK', 'MANUAL')
");
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek, fee_sek, currency, fx_rate, row_hash) VALUES
    (1, {$invAcc['id']}, 1, '2026-02-01', 'Köp', 'BUY', '100.000000', '-8000.00', '0.00', 'SEK', '1.000000', 'tx-shared-1'),
    (1, {$bjornPensionSec['id']}, 2, '2026-02-05', 'Köp', 'BUY', '50.000000', '-7500.00', '0.00', 'SEK', '1.000000', 'tx-priv-1')
");
(new CorporateActionEngine($pdo))->recalculateForFamily(1);

// Lägg in banktransaktion på Björns privata pensionskonto och en vanlig banktx
$pdo->exec("INSERT INTO bank_transactions (family_id, account_id, booking_date, description_clean, amount_sek, row_hash, review_status) VALUES
    (1, {$bankAcc['id']}, '2026-03-01', 'ICA Maxi', '-500.00', 'btx-1', 'APPROVED'),
    (1, {$bjornPensionBal['id']}, '2026-03-02', 'Hemlig pensionsinsättning', '4000.00', 'ptx-1', 'APPROVED')
");
// Lägg in nyhetslänk för den privata aktien
$pdo->exec("INSERT INTO asset_news (id, family_id, url_hash, source_url, headline, news_summary, overall_sentiment, published_at) VALUES
    (1, 1, 'hash-shared', 'https://example.com/eric', 'Ericsson nyhet', 'Sammanfattning', 'POSITIVE', '2026-12-25 10:00:00'),
    (2, 1, 'hash-priv', 'https://example.com/priv', 'Privat bolagsnyhet', 'Bör inte synas i gemensamt flöde', 'NEUTRAL', '2026-12-25 11:00:00')
");
$pdo->exec("INSERT INTO asset_news_links (family_id, news_id, family_asset_id, matched_entity_or_term) VALUES
    (1, 1, 1, 'Ericsson B'),
    (1, 2, 2, 'Björns Privata Aktie AB')
");

echo "\n=== 2. Strikt integritet utan fullmakt (FAMILY_ADMIN ser 0 spår av Björns pension) ===\n";
$annaAccounts = $accSvc->listAccounts(1, true, 1, 'include');
$annaAccIds = array_map(static fn (array $a): int => (int) $a['id'], $annaAccounts);
$assert(in_array((int) $annaPension['id'], $annaAccIds, true), 'Anna ser sitt eget PENSION-konto');
$assert(!in_array((int) $bjornPensionBal['id'], $annaAccIds, true), 'Anna (FAMILY_ADMIN) ser INTE Björns Alecta utan fullmakt');
$assert(!in_array((int) $bjornPensionSec['id'], $annaAccIds, true), 'Anna (FAMILY_ADMIN) ser INTE Björns Avanza-pension utan fullmakt');

$annaPenOv = $pensionSvc->getOverview(1, 1);
$assert(DecimalMath::compare((string) $annaPenOv['kpis']['total_pension_sek'], '150000.00', 2) === 0, 'Annas pensionsöversikt summerar exakt 150 000,00 kr');
$assert(count($annaPenOv['holdings']) === 0, 'Annas pensionsöversikt innehåller 0 av Björns aktier');

$annaInvOnly = $poSvc->getOverview(1, null, false, 'ACTIVE', 1, 'only');
$assert(count($annaInvOnly['holdings']) === 0, 'PortfolioOverviewService(only) döljer Björns privata aktie för Anna');
$assertThrowsCode(static fn () => $poSvc->getOverview(1, (int) $bjornPensionSec['id'], false, 'ACTIVE', 1, 'include'), 403, 'PortfolioOverviewService nekar explicit privat account_id (403)');
$assertThrowsCode(static fn () => $adSvc->getAssetDetail(1, 2, 1), 403, 'AssetDetailService nekar privat-pensions-unik aktie för Anna (403)');

$annaTx = $txSvc->listTransactions(1, ['page' => 1, 'per_page' => 50], 1, 'FAMILY_ADMIN');
$annaTxDescs = array_map(static fn (array $t): string => (string) ($t['description_clean'] ?? ''), $annaTx['transactions']);
$assert(!in_array('Hemlig pensionsinsättning', $annaTxDescs, true), 'TransactionService döljer Björns privata pensionstransaktion för Anna');

$assertThrowsCode(static fn () => $chatCtx->build(1, ['year' => 2026], 2, 1, false, false), 403, 'ChatContextBuilder nekar context_asset_id till privat-pensions-unik aktie (403)');
$annaChat = $chatCtx->build(1, ['year' => 2026], null, 1, true, false);
$chatJson = json_encode($annaChat['family_context'] ?? [], JSON_UNESCAPED_UNICODE) ?: '';
$assert(!str_contains($chatJson, 'Björns Alecta') && !str_contains($chatJson, 'SE0009999999'), 'ChatContextBuilder läcker 0 spår av Björns pension för Anna');

$feed = $newsSvc->getFeed(1, []);
$feedAssetIds = array_map(static fn (array $a): int => (int) $a['id'], $feed['sweep_assets'] ?? $feed['asset_options'] ?? []);
$assert(!in_array(2, $feedAssetIds, true), 'DailyNewsSweepService exkluderar privat-pensions-unik aktie ur delade svep');
$assertThrowsCode(static fn () => $nlSvc->refreshSingleAssetAnalysis($ctxAdmin, 2), 403, 'WeeklyNewsletterService nekar refreshSingleAssetAnalysis på privat-pensions-unik aktie (403)');

echo "\n=== 3. Exakta bcmath-summor (Dashboard include_pension=0|1 & Portfolio pension_mode) ===\n";
// Björns konton: bank=50 000, ISK (100*100 - 8 000 = 2 000), Alecta (300 000 + 4 000 tx = 304 000), Avanza pension (50*200 - 7 500 = 2 500)
$bjornDashExcl = $dashSvc->getOverview(1, ['year' => 2026, 'period_mode' => 'YTD', 'include_pension' => false], 2);
$bjornDashIncl = $dashSvc->getOverview(1, ['year' => 2026, 'period_mode' => 'YTD', 'include_pension' => true], 2);
$exclNw = (string) $bjornDashExcl['kpis']['net_worth']['net_worth_sek'];
$inclNw = (string) $bjornDashIncl['kpis']['net_worth']['net_worth_sek'];
$diffNw = DecimalMath::sub($inclNw, $exclNw, 2);
$assert(DecimalMath::compare($diffNw, '306500.00', 2) === 0, "Dashboard include_pension differerar exakt 306 500,00 kr (faktisk diff={$diffNw})");
$hasPenClass = false;
foreach ($bjornDashIncl['accounts_by_class'] as $cls) {
    if (($cls['class_code'] ?? '') === 'PENSION' && ($cls['label'] ?? '') === 'Pensionssparande') {
        $hasPenClass = true;
    }
}
$assert($hasPenClass, 'Dashboard include_pension=1 visar 7:e kontoklassen Pensionssparande');

$bjornPoExcl = $poSvc->getOverview(1, null, false, 'ACTIVE', 2, 'exclude');
$bjornPoIncl = $poSvc->getOverview(1, null, false, 'ACTIVE', 2, 'include');
$bjornPoOnly = $poSvc->getOverview(1, null, false, 'ACTIVE', 2, 'only');
$assert(count($bjornPoExcl['holdings']) === 1, 'Portfolio exclude visar 1 delad aktie');
$assert(count($bjornPoIncl['holdings']) === 2, 'Portfolio include visar 2 aktier för Björn');
$assert(count($bjornPoOnly['holdings']) === 1 && (int) $bjornPoOnly['holdings'][0]['id'] === 2, 'Portfolio only visar enbart Björns privata aktie');

$bjornPenOv = $pensionSvc->getOverview(1, 2);
$assert(DecimalMath::compare((string) $bjornPenOv['kpis']['total_pension_sek'], '306500.00', 2) === 0, "PensionOverviewService för Björn summerar exakt 306 500,00 kr (faktisk={$bjornPenOv['kpis']['total_pension_sek']})");
$assert(DecimalMath::compare((string) $bjornPenOv['kpis']['balance_pension_sek'], '304000.00', 2) === 0, 'PensionOverviewService separerar saldobaserad pension (304 000,00)');
$assert(DecimalMath::compare((string) $bjornPenOv['kpis']['securities_pension_sek'], '10000.00', 2) === 0, 'PensionOverviewService separerar värdepappersinnehav (10 000,00)');
$assert(DecimalMath::compare((string) $bjornPenOv['kpis']['cash_sek'], '-7500.00', 2) === 0, 'PensionOverviewService separerar likvida medel från tx (-7 500,00)');

echo "\n=== 4. Fullmakter (READ_ONLY): grant/revoke, ALL_OWN_PENSION & skrivspärr ===\n";
$assertThrowsCode(static fn () => $vis->grantAccess(1, 1, (int) $bjornPensionBal['id'], 1, 'FAMILY_ADMIN'), 403, 'Icke-ägare (FAMILY_ADMIN) nekas ge fullmakt på Björns konto (403)');
try {
    $vis->grantAccess(1, 2, (int) $bjornPensionBal['id'], 2, 'FAMILY_MEMBER');
    $assert(false, 'Självfullmakt ska nekas');
} catch (InvalidArgumentException) {
    $assert(true, 'Självfullmakt nekades');
}
try {
    $vis->grantAccess(1, 2, (int) $bjornPensionBal['id'], 3, 'FAMILY_MEMBER');
    $assert(false, 'Cross-family fullmakt ska nekas');
} catch (InvalidArgumentException) {
    $assert(true, 'Cross-family fullmakt nekades');
}

// Björn ger ALL_OWN_PENSION läsfullmakt till Anna
$bulkRes = $vis->bulkSetAccessForAllOwnPension(1, 2, 1, true, 'FAMILY_MEMBER');
$assert((int) ($bulkRes['affected_count'] ?? 0) === 2, 'ALL_OWN_PENSION gav fullmakt för båda Björns konton');
$annaPenAfter = $pensionSvc->getOverview(1, 1);
$assert(DecimalMath::compare((string) $annaPenAfter['kpis']['total_pension_sek'], '456500.00', 2) === 0, "Anna ser nu 150 000 + 306 500 = 456 500,00 kr efter fullmakt (faktisk={$annaPenAfter['kpis']['total_pension_sek']})");
$assert($adSvc->getAssetDetail(1, 2, 1)['asset']['id'] === 2, 'Anna kan läsa Björns aktie i AssetDetailService efter fullmakt');

// READ_ONLY skrivspärr: Anna kan INTE uppdatera saldo, redigera konto eller splitta Björns pensionstransaktion
$assertThrowsCode(static fn () => $accSvc->recordBalanceSnapshot($ctxAdmin, (int) $bjornPensionBal['id'], '2026-12-26', '999999.00'), 403, 'Fullmaktsmottagare (även FAMILY_ADMIN) nekas skriva snapshot på READ_ONLY-konto (403)');
$assertThrowsCode(static fn () => $accSvc->updateAccount($ctxAdmin, (int) $bjornPensionBal['id'], ['display_name' => 'Kapat']), 403, 'Fullmaktsmottagare nekas redigera annans PENSION-konto (403)');
$privTxId = (int) $pdo->query("SELECT id FROM bank_transactions WHERE row_hash = 'ptx-1'")->fetchColumn();
$assertThrowsCode(static fn () => (new SplitService($pdo))->removeSplits($ctxAdmin, $privTxId), 403, 'Fullmaktsmottagare nekas ändra splittar på READ_ONLY PENSION-transaktion (403)');

// Björn återkallar fullmakt på Alecta
$vis->revokeAccess(1, 2, (int) $bjornPensionBal['id'], 1, 'FAMILY_MEMBER');
$annaPenRevoked = $pensionSvc->getOverview(1, 1);
$assert(DecimalMath::compare((string) $annaPenRevoked['kpis']['total_pension_sek'], '152500.00', 2) === 0, "Efter återkallning av Alecta ser Anna 150 000 + 2 500 = 152 500,00 kr (faktisk={$annaPenRevoked['kpis']['total_pension_sek']})");

echo "\n=== 5. Konsoliderad Avanza CSV via UniversalImportGate (0 AI-tokens & PENSION) ===\n";
$csv11Path = $tmpStorage . '/tmp_uploads/avanza_11.csv';
file_put_contents($csv11Path, implode("\n", [
    'Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Transaktionsvaluta;Courtage;Valuta;ISIN;Resultat',
    '2026-04-10;Tjänstepension 9988;Köp;Ericsson B;10;100,00;-1000,00;SEK;0,00;SEK;SE0000108656;0,00',
]));
// Testa 11-kol exakt header (Resultat = 11 kol)
file_put_contents($csv11Path, implode("\n", [
    'Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Courtage;Valuta;ISIN;Resultat',
    '2026-04-10;Tjänstepension 9988;Köp;Ericsson B;10;100,00;-1000,00;0,00;SEK;SE0000108656;0,00',
]));

$gate = new UniversalImportGate($pdo);
$uploadRes = $gate->processUpload($ctxMember, $csv11Path, 'avanza_11.csv');
$assert(($uploadRes['status'] ?? '') === 'NEEDS_CONFIRMATION', 'Okänt Avanza-konto pausas i UniversalImportGate');
$assert(($uploadRes['profile']['target_domain'] ?? '') === 'INVESTMENT_TRANSACTIONS', '11-kol Avanza CSV matchade global profil (0 AI-tokens) med INVESTMENT_TRANSACTIONS');
$assert(($uploadRes['ai_tokens_used'] ?? 0) === 0, 'Global Avanza 11-kol profil förbrukade 0 AI-tokens');
$assert(!empty($uploadRes['member_pension_only_mode']), 'FAMILY_MEMBER får member_pension_only_mode=true');
$unk = $uploadRes['unknown_accounts'][0] ?? null;
$assert($unk !== null && ($unk['suggested_account_category'] ?? '') === 'PENSION', 'Kontonamn "Tjänstepension 9988" auto-föreslås som PENSION');

// Bekräfta som FAMILY_MEMBER -> skapar nytt eget PENSION-konto och importerar 1 tx
$commitRes = $gate->confirmStagingSession($ctxMember, (string) $uploadRes['staging_token'], [
    'account_decisions' => [
        $unk['bidx'] => [
            'action'           => 'CREATE_NEW',
            'display_name'     => 'Björns Tjänstepension 9988',
            'institution'      => 'Avanza',
            'account_category' => 'PENSION',
            'owner_user_id'    => 2,
        ],
    ],
]);
$assert((int) ($commitRes['inserted_new'] ?? 0) === 1, 'UniversalImportGate importerade 1 Avanza-transaktion till nytt eget PENSION-konto');

// Rollback ska rensa och räkna om portföljen
$bankImport = new BankImportService($pdo);
$rb = $bankImport->rollbackBatch($ctxAdmin, (int) $commitRes['batch_id']);
$assert((int) ($rb['deleted_transactions'] ?? 0) === 1, "Rollback rullade tillbaka universal Avanza-batch (raderade={$rb['deleted_transactions']})");

echo "\n=== 5b. Avanza 13-kolumners UTF-8 BOM CSV, FX, 95%-spärr & karantän-rollback (v2.2.1) ===\n";
$computedFp13 = \MinEkonomi\Services\Import\ImportProfileMatcher::computeFingerprint('CSV', [
    'Datum', 'Konto', 'Typ av transaktion', 'Värdepapper/beskrivning', 'Antal', 'Kurs',
    'Belopp', 'Transaktionsvaluta', 'Courtage', 'Valutakurs', 'Instrumentvaluta', 'ISIN', 'Resultat',
]);
$assert($computedFp13 === $fp13, "13-kol Avanza SHA-256-fingeravtryck matchar seed.sql ({$computedFp13})");
$assert(\MinEkonomi\Services\Import\BankRowNormalizer::stripBom("\xEF\xBB\xBF\xEF\xBB\xBFDatum") === 'Datum', 'stripBom tar bort upprepade UTF-8 BOM');

$csv13Path = $tmpStorage . '/tmp_uploads/transaktioner_2026-01-01_2026-12-26.csv';
file_put_contents($csv13Path, "\xEF\xBB\xBF" . implode("\n", [
    'Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Transaktionsvaluta;Courtage;Valutakurs;Instrumentvaluta;ISIN;Resultat',
    '2026-12-23;Mitt och Åsas sparkonto;Insättning;J Å SPARANDE;;;2000;SEK;;;;;',
    '2026-12-23;Mitt pensionsspar;Insättning;Mitt pensionssparande;;;1500;SEK;;;;;',
    '2026-12-22;6328575;Köp;JD.com ADR;107;26,455;-29963,23;SEK;74,76;10,558721;USD;US47215P1066;',
    '2026-12-22;Mitt pensionsspar;Köp;JD.com ADR;71;26,44;-19870,77;SEK;49,52;10,558721;USD;US47215P1066;',
]));

$up13 = $gate->processUpload($ctxAdmin, $csv13Path, 'transaktioner_2026-01-01_2026-12-26.csv');
$assert(($up13['status'] ?? '') === 'NEEDS_CONFIRMATION', '13-kol Avanza med nya konton pausar i UniversalImportGate');
$assert(($up13['match_type'] ?? '') === 'EXACT', '13-kol UTF-8 BOM Avanza matchar global profil exakt');
$assert((int) ($up13['parse_stats']['valid_count'] ?? 0) === 4, '13-kol Avanza parsar 4/4 giltiga rader');
$assert((int) ($up13['parse_stats']['invalid_count'] ?? 0) === 0, '13-kol Avanza har 0 ogiltiga rader');
$assert((int) ($up13['parse_stats']['validity_pct'] ?? 0) === 100, '13-kol Avanza ger 100 % giltighetsgrad');
$assert(empty($up13['requires_format_step']), '13-kol Avanza hoppar över formatsteg (EXACT + 100 %)');

// Verifiera att tomma account_decisions stoppas med 422 i stället för att dumpa rader i karantän
$assertThrowsCode(
    static fn () => $gate->confirmStagingSession($ctxAdmin, (string) $up13['staging_token'], ['account_decisions' => []]),
    422,
    'confirmStagingSession stoppar commit (422) när okända konton saknar account_decisions'
);
$qAfterBlocked = (int) $pdo->query("SELECT COUNT(*) FROM import_staging_rows WHERE error_message = 'Ogiltig investeringsrad'")->fetchColumn();
$assert($qAfterBlocked === 0, 'Inga "Ogiltig investeringsrad"-poster skrevs till import_staging_rows');

$pensionUnk = null;
$decisions13 = [];
foreach ($up13['unknown_accounts'] as $ua) {
    $lbl = (string) ($ua['label_masked'] ?? '');
    if (str_contains(mb_strtolower($lbl, 'UTF-8'), 'pensionsspar')) {
        $pensionUnk = $ua;
        $decisions13[$ua['bidx']] = [
            'action'           => 'CREATE_NEW',
            'label_masked'     => $lbl,
            'display_name'     => 'Mitt pensionsspar',
            'institution'      => 'Avanza',
            'account_category' => 'PENSION',
            'owner_user_id'    => 1,
        ];
    } elseif (str_contains($lbl, 'sparkonto')) {
        $decisions13[$ua['bidx']] = [
            'action'           => 'CREATE_NEW',
            'label_masked'     => $lbl,
            'display_name'     => 'Mitt och Åsas sparkonto',
            'institution'      => 'Avanza',
            'account_category' => 'LIQUID_BANK',
        ];
    } else {
        $decisions13[$ua['bidx']] = [
            'action'           => 'CREATE_NEW',
            'label_masked'     => $lbl,
            'display_name'     => 'Avanza ISK 6328575',
            'institution'      => 'Avanza',
            'account_category' => 'INVESTMENT',
        ];
    }
}
$assert($pensionUnk !== null && ($pensionUnk['suggested_account_category'] ?? '') === 'PENSION', 'Kontonamn "Mitt pensionsspar" auto-föreslås som PENSION');

// Även om source_name justeras i Steg A ska label_masked matcha besluten korrekt
$commit13 = $gate->confirmStagingSession($ctxAdmin, (string) $up13['staging_token'], [
    'profile'           => ['source_name' => 'Avanza 2026'],
    'account_decisions' => $decisions13,
]);
$assert((int) ($commit13['inserted_new'] ?? 0) === 4, '13-kol Avanza E2E importerade 4/4 rader (inkl. source_name-ändring via label_masked)');
$assert((int) ($commit13['quarantined_rows'] ?? -1) === 0, '13-kol Avanza E2E gav 0 karantänrader');

$b13Id = (int) $commit13['batch_id'];
$storedTx13 = $pdo->query("SELECT it.account_id, a.display_name, a.account_category, it.broker_type_raw, it.quantity, it.amount_sek, it.currency, it.fx_rate, it.fee_sek, it.is_quarantined
    FROM investment_transactions it
    INNER JOIN accounts a ON a.id = it.account_id
    WHERE it.import_batch_id = {$b13Id}
    ORDER BY it.transaction_date DESC, it.id ASC")->fetchAll();
$assert(count($storedTx13) === 4, 'Alla 4 transaktioner finns lagrade i investment_transactions');

$acctByDisplay = [];
foreach ($storedTx13 as $r13) {
    $acctByDisplay[$r13['display_name']] = (int) $r13['account_id'];
}
$assert(isset($acctByDisplay['Mitt och Åsas sparkonto'], $acctByDisplay['Mitt pensionsspar'], $acctByDisplay['Avanza ISK 6328575']), 'Alla 3 målkonton skapades och kopplades till rätt transaktioner');

$jdRow = $pdo->query("SELECT currency, fx_rate, fee_sek, is_quarantined, amount_sek FROM investment_transactions WHERE import_batch_id = {$b13Id} AND account_id = " . (int) ($acctByDisplay['Avanza ISK 6328575'] ?? 0) . " AND broker_type_raw = 'Köp' LIMIT 1")->fetch();
$assert(is_array($jdRow) && $jdRow['currency'] === 'USD', 'JD.com ADR (6328575) behåller Instrumentvaluta = USD');
$assert(is_array($jdRow) && $jdRow['fx_rate'] === '10.558721', 'JD.com ADR (6328575) behåller Valutakurs = 10.558721');
$assert(is_array($jdRow) && (int) $jdRow['is_quarantined'] === 0, 'JD.com ADR (6328575) karantänas INTE som FX=1.0');
$assert(is_array($jdRow) && $jdRow['fee_sek'] === '74.76', 'JD.com ADR (6328575) behåller Courtage = 74.76');

$penTxCnt = (int) $pdo->query("SELECT COUNT(*) FROM investment_transactions WHERE import_batch_id = {$b13Id} AND account_id = " . (int) ($acctByDisplay['Mitt pensionsspar'] ?? 0))->fetchColumn();
$assert($penTxCnt === 2, 'Mitt pensionsspar (PENSION) fick båda raderna (Insättning 1500.00 + Köp 71 st JD.com ADR)');

// Verifiera CorporateActionEngine-beräkning (107 + 71 = 178 st JD.com ADR, korrekt kassa per konto)
$cae13 = (new \MinEkonomi\Services\Investments\CorporateActionEngine($pdo))->recalculateForFamily(1, true);
$jdAssetId = (int) $pdo->query("SELECT id FROM family_assets WHERE family_id = 1 AND isin = 'US47215P1066' LIMIT 1")->fetchColumn();
$assert($jdAssetId > 0, 'JD.com ADR (US47215P1066) skapades i family_assets');
$jdTotalQty = (string) ($cae13['positions_by_root_asset'][$jdAssetId]['quantity'] ?? '0');
$assert(DecimalMath::compare($jdTotalQty, '178.000000', 6) === 0, "CorporateActionEngine summerar 107 + 71 = 178 st JD.com ADR (faktisk={$jdTotalQty})");
$penCash = (string) ($cae13['account_summaries'][$acctByDisplay['Mitt pensionsspar']]['cash_balance_sek'] ?? '0.00');
$assert(DecimalMath::compare($penCash, '-18370.77', 2) === 0, "CorporateActionEngine kassa för Mitt pensionsspar: 1500 - 19870.77 = -18370.77 (faktisk={$penCash})");
$iskCash = (string) ($cae13['account_summaries'][$acctByDisplay['Avanza ISK 6328575']]['cash_balance_sek'] ?? '0.00');
$assert(DecimalMath::compare($iskCash, '-29963.23', 2) === 0, "CorporateActionEngine kassa för Avanza ISK 6328575: -29963.23 (faktisk={$iskCash})");

// Statisk kontroll: inga återanvända namngivna PDO-parametrar i CanonicalImportDispatcher / AvanzaCsvImporter
$reusedParamCount = 0;
foreach ([
    dirname(__DIR__) . '/src/Services/Import/CanonicalImportDispatcher.php',
    dirname(__DIR__) . '/src/Services/Import/AvanzaCsvImporter.php',
] as $impPath) {
    $impSrc = file_get_contents($impPath) ?: '';
    if (preg_match_all('/prepare\(\s*([\'"])([\s\S]*?)\1/s', $impSrc, $pm)) {
        foreach ($pm[2] as $sqlText) {
            if (preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*/', $sqlText, $np)) {
                $counts = array_count_values($np[0]);
                foreach ($counts as $pName => $cnt) {
                    if ($cnt > 1) {
                        echo "  REUSED PARAM {$pName} ({$cnt}x) in {$impPath}\n";
                        $reusedParamCount++;
                    }
                }
            }
        }
    }
}
$assert($reusedParamCount === 0, 'Inga återanvända namngivna PDO-parametrar i CanonicalImportDispatcher eller AvanzaCsvImporter');

// Testa numeriska kolumnindex i CanonicalImportDispatcher
$dispatcher13 = new \MinEkonomi\Services\Import\CanonicalImportDispatcher($pdo);
$extractor13 = new \MinEkonomi\Services\Import\TabularFileExtractor();
$csvIdxPath = $tmpStorage . '/tmp_uploads/avanza_13_idx.csv';
file_put_contents($csvIdxPath, "\xEF\xBB\xBF" . implode("\n", [
    'Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Transaktionsvaluta;Courtage;Valutakurs;Instrumentvaluta;ISIN;Resultat',
    '2026-12-22;6328575;Köp;JD.com ADR;107;26,455;-29963,23;SEK;74,76;10,558721;USD;US47215P1066;',
]));
$extractedIdx = $extractor13->extract($csvIdxPath, 'avanza_13_idx.csv');
@unlink($csvIdxPath);
$parsedByIdx = $dispatcher13->parseWithProfile(1, $extractedIdx, [
    'source_name'   => 'Avanza',
    'target_domain' => 'INVESTMENT_TRANSACTIONS',
    'profile_json'  => [
        'header_row_index' => 0,
        'column_map'       => [
            'transaction_date'    => 0,
            'broker_type_raw'     => 2,
            'instrument_name'     => 3,
            'quantity'            => 4,
            'price_native'        => 5,
            'amount_sek'          => 6,
            'transaction_currency'=> 7,
            'fee_sek'             => 8,
            'fx_rate'             => 9,
            'instrument_currency' => 10,
            'isin'                => 11,
        ],
        'parsing_rules'    => ['date_format' => 'YYYY-MM-DD', 'decimal_separator' => ',', 'invert_amount_sign' => false],
        'account_source'   => ['mode' => 'COLUMN', 'column_name' => 'Konto'],
    ],
]);
$assert((int) $parsedByIdx['valid_count'] === 1 && $parsedByIdx['rows'][0]['currency'] === 'USD' && $parsedByIdx['rows'][0]['fx_rate'] === '10.558721', 'CanonicalImportDispatcher stöder numeriska kolumnindex i column_map');

// Testa 95%-giltighetsspärren med medvetet trasig familjespecifik profil för samma fingeravtryck
$brokenProfJson = '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Transaktionsvaluta","Courtage","Valutakurs","Instrumentvaluta","ISIN","Resultat"],"column_map":{"transaction_date":"FEL_DATUM","broker_type_raw":"FEL_TYP","amount_sek":"FEL_BELOPP"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}';
$pdo->prepare('INSERT INTO import_profiles (family_id, source_name, file_kind, format_fingerprint, target_domain, profile_json, is_verified) VALUES (1, ?, ?, ?, ?, ?, 1)')
    ->execute(['Trasig Avanza', 'CSV', $fp13, 'INVESTMENT_TRANSACTIONS', $brokenProfJson]);

$csvBrokenPath = $tmpStorage . '/tmp_uploads/avanza_13_broken.csv';
file_put_contents($csvBrokenPath, "\xEF\xBB\xBF" . implode("\n", [
    'Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Transaktionsvaluta;Courtage;Valutakurs;Instrumentvaluta;ISIN;Resultat',
    '2026-12-23;Mitt och Åsas sparkonto;Insättning;J Å SPARANDE;;;2000;SEK;;;;;',
    '2026-12-22;6328575;Köp;JD.com ADR;107;26,455;-29963,23;SEK;74,76;10,558721;USD;US47215P1066;',
]));
$upBroken = $gate->processUpload($ctxAdmin, $csvBrokenPath, 'avanza_13_broken.csv');
$assert(($upBroken['status'] ?? '') === 'NEEDS_CONFIRMATION', 'Trasig profil (< 95 % giltiga rader) pausar i UniversalImportGate i stället för att auto-committa');
$assert(!empty($upBroken['requires_format_step']), 'Trasig profil tvingar Steg A (requires_format_step=true)');
$hasLowValWarn = false;
foreach ($upBroken['gate_reasons'] ?? [] as $gr) {
    if (str_contains((string) $gr, 'Profilen matchade men kunde bara tolka')) {
        $hasLowValWarn = true;
    }
}
$assert($hasLowValWarn, 'Trasig profil visar tydlig svensk varning om låg tolkningsgrad');
$assertThrowsCode(
    static fn () => $gate->confirmStagingSession($ctxAdmin, (string) $upBroken['staging_token'], ['save_profile' => true]),
    422,
    'confirmStagingSession stoppar commit & profilsparning när 0 giltiga rader tolkas (422)'
);

// Städa bort trasig profil
$pdo->exec("DELETE FROM import_profiles WHERE family_id = 1 AND source_name = 'Trasig Avanza'");

// Testa rollback av en 100 %-karantänad UNIVERSAL_IMPORT-batch (0 insatta, 2 karantänrader)
$pdo->prepare("INSERT INTO import_batches (family_id, source_type, original_filename, status, total_rows, inserted_new, quarantined_rows, uploaded_by_user_id) VALUES (1, 'UNIVERSAL_IMPORT', 'quarantine_only.csv', 'COMMITTED', 2, 0, 2, 1)")
    ->execute();
$qBatchId = (int) $pdo->lastInsertId();
$insQ = $pdo->prepare("INSERT INTO import_staging_rows (family_id, import_batch_id, row_index, row_type, status, parsed_json, raw_row_json, error_message) VALUES (1, ?, ?, 'INVESTMENT_TX', 'QUARANTINE', '{}', '{}', 'Testfel')");
$insQ->execute([$qBatchId, 1]);
$insQ->execute([$qBatchId, 2]);
$rbQ = $bankImport->rollbackBatch($ctxAdmin, $qBatchId);
$assert((int) ($rbQ['deleted_staging_rows'] ?? 0) === 2, 'Rollback av 100 %-karantänad batch raderar alla 2 import_staging_rows');
$assert(($rbQ['status'] ?? '') === 'ROLLED_BACK', 'Rollback av karantänbatch sätter status = ROLLED_BACK');
$remQ = (int) $pdo->query("SELECT COUNT(*) FROM import_staging_rows WHERE import_batch_id = {$qBatchId}")->fetchColumn();
$assert($remQ === 0, '0 kvarvarande rader i import_staging_rows efter rollback');

// Rulla tillbaka 13-kol batchen också så efterföljande kontroller inte påverkas
$bankImport->rollbackBatch($ctxAdmin, (int) $commit13['batch_id']);

echo "\n=== 5c. Avanza 13-kol 5 konton & 9 transaktionstyper + AI verbose source_name (v2.2.3) ===\n";
// Ta bort 13-kol-raden ur import_profiles för att verifiera att inbyggd globalSystemProfileDefinitions()-fallback fungerar (0 AI-tokens)
$pdo->exec("DELETE FROM import_profiles WHERE family_id IS NULL AND format_fingerprint = '{$fp13}'");

$csvFullPath = $tmpStorage . '/tmp_uploads/transaktioner_5konton_9typer.csv';
file_put_contents($csvFullPath, "\xEF\xBB\xBF" . implode("\n", [
    'Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Transaktionsvaluta;Courtage;Valutakurs;Instrumentvaluta;ISIN;Resultat',
    '2026-12-23;Mitt och Åsas sparkonto;Insättning;J Å SPARANDE;;;2000;SEK;;;;;',
    '2026-12-23;Mitt pensionsspar;Insättning;Mitt pensionssparande;;;1500;SEK;;;;;',
    '2026-12-22;6328575;Köp;JD.com ADR;107;26,455;-29963,23;SEK;74,76;10,558721;USD;US47215P1066;',
    '2026-12-21;6328575;Sälj;JD.com ADR;-7;27,00;1880,00;SEK;10,00;10,558721;USD;US47215P1066;50,00',
    '2026-12-20;6328575;Utdelning;JD.com ADR;100;0,50;500,00;SEK;0,00;10,000000;USD;US47215P1066;',
    '2026-12-20;6328575;Utländsk källskatt;JD.com ADR;;;-75,00;SEK;0,00;10,000000;USD;US47215P1066;',
    '2026-12-19;Bilspar;Återbetalning utländsk källskatt;JD.com ADR;;;25,00;SEK;0,00;10,000000;USD;US47215P1066;',
    '2026-12-18;Mitt och Åsas konto;Utbetalning aktielån;Aktielån;;;42,50;SEK;;;;;',
    '2026-12-17;Mitt pensionsspar;Avkastningsskatt;Schablonskatt;;;-120,00;SEK;;;;;',
]));

// Lägg även till Uttag för att täcka exakt alla 9 typer? Byt ej — lägg till 10:e raden Uttag (10 rader, 9 typer? Vi testar alla 9!)
// Raderna ovan har: Insättning(2), Köp, Sälj, Utdelning, Utländsk källskatt, Återbetalning utländsk källskatt, Utbetalning aktielån, Avkastningsskatt + lägg till Uttag:
file_put_contents($csvFullPath, file_get_contents($csvFullPath) . "\n2026-12-16;Mitt och Åsas sparkonto;Uttag;Överföring ut;;;-500,00;SEK;;;;;");

$upFull = $gate->processUpload($ctxAdmin, $csvFullPath, 'transaktioner_5konton_9typer.csv');
$assert(($upFull['match_type'] ?? '') === 'EXACT', '13-kol Avanza matchar global inbyggd mall även utan DB-rad (0 AI-tokens)');
$assert(($upFull['unknown_transaction_types'] ?? []) === [], '0 okända transaktionstyper inkl. Återbetalning utländsk källskatt & Utbetalning aktielån');
$assert((int) ($upFull['parse_stats']['valid_count'] ?? 0) === 10, '10/10 giltiga rader i 5-kontons CSV');

// Verifiera ren förifyllning + stabil account_key på samtliga konton
$fullDecisions = [];
$prefillBad = 0;
$seenAccountKeys = 0;
foreach ($upFull['unknown_accounts'] as $ua) {
    $ak = (string) ($ua['account_key'] ?? '');
    if ($ak !== '') {
        $seenAccountKeys++;
    }
    $sName = (string) ($ua['suggested_display_name'] ?? '');
    $sInst = (string) ($ua['suggested_institution'] ?? '');
    if (str_contains(mb_strtolower($sName, 'UTF-8'), 'bankfil') || str_contains(mb_strtolower($sInst, 'UTF-8'), 'bankfil')) {
        $prefillBad++;
    }
    $lbl = (string) ($ua['label_masked'] ?? '');
    if ($lbl === '****8575') {
        $assert($sName === 'Avanza ****8575' && $sInst === 'Avanza', "Maskat numeriskt konto får ren förifyllning: '{$sName}' / '{$sInst}'");
        // Skicka som MAP_EXISTING (alias) nycklat på account_key precis som import.js
        $fullDecisions[$ak] = [
            'action'              => 'MAP_EXISTING',
            'account_key'         => $ak,
            'bidx'                => $ua['bidx'],
            'label_masked'        => $lbl,
            'existing_account_id' => (int) $invAcc['id'],
        ];
    } elseif (str_contains(mb_strtolower($lbl, 'UTF-8'), 'pensionsspar')) {
        $assert($sName === 'Mitt pensionsspar' && $sInst === 'Avanza', "Pensionskonto får ren förifyllning: '{$sName}' / '{$sInst}'");
        $fullDecisions[$ak] = [
            'action'           => 'CREATE_NEW',
            'account_key'      => $ak,
            'bidx'             => $ua['bidx'],
            'label_masked'     => $lbl,
            'new_account_name' => 'Mitt pensionsspar v223',
            'institution'      => 'Avanza',
            'account_category' => 'PENSION',
            'owner_user_id'    => 1,
        ];
    } else {
        $fullDecisions[$ak] = [
            'action'           => 'CREATE_NEW',
            'account_key'      => $ak,
            'bidx'             => $ua['bidx'],
            'label_masked'     => $lbl,
            'display_name'     => $lbl . ' v223',
            'institution'      => 'Avanza',
            'account_category' => str_contains($lbl, 'sparkonto') ? 'LIQUID_BANK' : 'INVESTMENT',
        ];
    }
}
$assert($prefillBad === 0, 'Ingen förifyllning innehåller generiska beskrivningsmeningar');
$assert($seenAccountKeys === count($upFull['unknown_accounts']), 'Samtliga okända konton har stabil account_key');

$commitFull = $gate->confirmStagingSession($ctxAdmin, (string) $upFull['staging_token'], [
    'account_decisions' => $fullDecisions,
]);
$assert((int) ($commitFull['inserted_new'] ?? 0) === 10, '5-kontons CSV med 9 transaktionstyper committade 10/10 rader');
$assert((int) ($commitFull['quarantined_rows'] ?? -1) === 0, '5-kontons CSV gav 0 karantänrader');

$bFullId = (int) $commitFull['batch_id'];
$refundRow = $pdo->query("SELECT canonical_behavior_code, amount_sek FROM investment_transactions WHERE import_batch_id = {$bFullId} AND broker_type_raw = 'Återbetalning utländsk källskatt' LIMIT 1")->fetch();
$assert(is_array($refundRow) && $refundRow['canonical_behavior_code'] === 'FOREIGN_TAX_REFUND' && $refundRow['amount_sek'] === '25.00', 'Återbetalning utländsk källskatt mappades till FOREIGN_TAX_REFUND (+25.00)');
$lendingRow = $pdo->query("SELECT canonical_behavior_code, amount_sek FROM investment_transactions WHERE import_batch_id = {$bFullId} AND broker_type_raw = 'Utbetalning aktielån' LIMIT 1")->fetch();
$assert(is_array($lendingRow) && $lendingRow['canonical_behavior_code'] === 'LENDING_INTEREST' && $lendingRow['amount_sek'] === '42.50', 'Utbetalning aktielån mappades till LENDING_INTEREST (+42.50)');

$caeFull = (new \MinEkonomi\Services\Investments\CorporateActionEngine($pdo))->recalculateForFamily(1, true);
$bilsparId = (int) $pdo->query("SELECT id FROM accounts WHERE family_id = 1 AND display_name = 'Bilspar v223' LIMIT 1")->fetchColumn();
$bilsparTax = (string) ($caeFull['account_summaries'][$bilsparId]['taxes_sek'] ?? '0.00');
$bilsparCash = (string) ($caeFull['account_summaries'][$bilsparId]['cash_balance_sek'] ?? '0.00');
$assert(DecimalMath::compare($bilsparTax, '-25.00', 2) === 0 && DecimalMath::compare($bilsparCash, '25.00', 2) === 0, "CorporateActionEngine: FOREIGN_TAX_REFUND minskar taxes_sek (-25.00) och ökar kassa (+25.00)");

$moaId = (int) $pdo->query("SELECT id FROM accounts WHERE family_id = 1 AND display_name = 'Mitt och Åsas konto v223' LIMIT 1")->fetchColumn();
$moaCash = (string) ($caeFull['account_summaries'][$moaId]['cash_balance_sek'] ?? '0.00');
$assert(DecimalMath::compare($moaCash, '42.50', 2) === 0, "CorporateActionEngine: LENDING_INTEREST ökar kassa (+42.50)");

$bankImport->rollbackBatch($ctxAdmin, $bFullId);

// Test 2: AI-vägen (simulerat okänt format med verbose AI source_name och account_name-alias)
$assert(\MinEkonomi\Services\Import\UniversalImportGate::deriveShortInstitutionName(
    'Bankfil med värdepappersaffärer (transaktioner)',
    ['Datum', 'Konto', 'Typ av transaktion', 'Värdepapper/beskrivning', 'Courtage']
) === 'Avanza', 'deriveShortInstitutionName normaliserar lång AI-mening till "Avanza"');
$assert(\MinEkonomi\Services\Import\UniversalImportGate::deriveShortInstitutionName(
    'Bankfil med värdepappersaffärer (transaktioner)',
    ['Datum', 'Beskrivning', 'Belopp']
) === '', 'deriveShortInstitutionName returnerar tom sträng för okänt generiskt format');

$csvAiPath = $tmpStorage . '/tmp_uploads/avanza_ai_verbose.csv';
file_put_contents($csvAiPath, "\xEF\xBB\xBF" . implode("\n", [
    'Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Transaktionsvaluta;Courtage;Valutakurs;Instrumentvaluta;ISIN;Resultat;Notering',
    '2026-12-22;9988776;Köp;Testbolag X;10;100,00;-1000,00;SEK;0,00;1,000000;SEK;SE0000999999;;AI-test',
]));
// Skapa staging-session via processUpload (AI ej konfigurerat -> manuell profil) och simulera verbose AI-förslag
$upAi = $gate->processUpload($ctxAdmin, $csvAiPath, 'avanza_ai_verbose.csv');
$aiTokenHash = hash('sha256', (string) $upAi['staging_token']);
$simAiMeta = [
    'profile' => [
        'id'                 => null,
        'family_id'          => 1,
        'source_name'        => 'Bankfil med värdepappersaffärer (transaktioner)',
        'file_kind'          => 'CSV',
        'target_domain'      => 'INVESTMENT_TRANSACTIONS',
        'format_fingerprint' => 'dummy-ai-fp',
        'profile_json'       => [
            'header_row_index' => 0,
            'expected_headers' => ['Datum', 'Konto', 'Typ av transaktion', 'Värdepapper/beskrivning', 'Antal', 'Kurs', 'Belopp', 'Transaktionsvaluta', 'Courtage', 'Valutakurs', 'Instrumentvaluta', 'ISIN', 'Resultat', 'Notering'],
            'column_map'       => [
                'transaction_date'    => 'Datum',
                'account_name'        => 'Konto',
                'broker_type_raw'     => 'Typ av transaktion',
                'instrument_name'     => 'Värdepapper/beskrivning',
                'quantity'            => 'Antal',
                'price_native'        => 'Kurs',
                'amount_sek'          => 'Belopp',
                'fee_sek'             => 'Courtage',
                'instrument_currency' => 'Instrumentvaluta',
                'fx_rate'             => 'Valutakurs',
                'isin'                => 'ISIN',
            ],
            'parsing_rules'    => ['date_format' => 'YYYY-MM-DD', 'decimal_separator' => ',', 'invert_amount_sign' => false],
            'account_source'   => ['mode' => 'COLUMN', 'column_name' => 'Konto'],
            'value_mappings'   => [],
        ],
        'default_account_id' => null,
        'is_verified'        => false,
    ],
    'requires_format_step' => true,
    'requires_account_step' => true,
];
$pdo->prepare('UPDATE import_staging_sessions SET proposed_profile_json = ? WHERE token_hash = ?')
    ->execute([json_encode($simAiMeta, JSON_UNESCAPED_UNICODE), $aiTokenHash]);

$aiPreview = $gate->previewStagingSession($ctxAdmin, (string) $upAi['staging_token'], []);
$aiUnk = $aiPreview['unknown_accounts'][0] ?? null;
$assert($aiUnk !== null && ($aiUnk['suggested_institution'] ?? '') === 'Avanza', 'AI-vägen ger kort suggested_institution="Avanza" (inte lång beskrivning)');
$assert($aiUnk !== null && ($aiUnk['suggested_display_name'] ?? '') === 'Avanza ****776' || ($aiUnk['suggested_display_name'] ?? '') === 'Avanza ****8776', 'AI-vägen ger rent kontonamn utan beskrivningsmening');

// Ändra source_name till 'Avanza', skicka account_key och tomt account i column_map -> account_source måste bevaras!
$commitAi = $gate->confirmStagingSession($ctxAdmin, (string) $upAi['staging_token'], [
    'profile' => [
        'source_name' => 'Avanza',
        'column_map'  => [
            'transaction_date' => 'Datum',
            'broker_type_raw'  => 'Typ av transaktion',
            'instrument_name'  => 'Värdepapper/beskrivning',
            'quantity'         => 'Antal',
            'price_native'     => 'Kurs',
            'amount_sek'       => 'Belopp',
            'account'          => '',
        ],
    ],
    'account_decisions' => [
        $aiUnk['account_key'] => [
            'action'           => 'CREATE_NEW',
            'account_key'      => $aiUnk['account_key'],
            'bidx'             => $aiUnk['bidx'],
            'label_masked'     => $aiUnk['label_masked'],
            'display_name'     => 'Avanza AI 9988776',
            'institution'      => 'Avanza',
            'account_category' => 'INVESTMENT',
        ],
    ],
]);
$assert((int) ($commitAi['inserted_new'] ?? 0) === 1 && (int) ($commitAi['quarantined_rows'] ?? -1) === 0, 'AI-vägen committade 1/1 rad med 0 karantän även vid ändrat source_name & tomt account i column_map');
$bankImport->rollbackBatch($ctxAdmin, (int) $commitAi['batch_id']);

// Återställ 13-kol-raden i DB
$stmtProf->execute(['Avanza', 'CSV', $fp13, 'INVESTMENT_TRANSACTIONS', $tx13ProfJson]);

echo "\n=== 5d. Utländska utdelningar i SEK utan Valutakurs vs preliminärt USD-köp (v2.2.4) ===\n";
$csvDivPath = $tmpStorage . '/tmp_uploads/avanza_utdelningar_fx.csv';
file_put_contents($csvDivPath, "\xEF\xBB\xBF" . implode("\n", [
    'Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Transaktionsvaluta;Courtage;Valutakurs;Instrumentvaluta;ISIN;Resultat',
    '2026-12-02;6328575;Utdelning;Enbridge;34;0,678957;237,7;SEK;;;USD;CA29250N1050;',
    '2026-09-25;6328575;Utdelning;WOLTERS KLUWER;58;1,01;659,73;SEK;;;EUR;NL0000395903;',
    '2026-12-10;6328575;Köp;Preliminär USD-affär;10;100,00;-1000,00;SEK;0,00;1,0;USD;US0378331005;',
]));
$upDiv = $gate->processUpload($ctxAdmin, $csvDivPath, 'avanza_utdelningar_fx.csv');
$assert(
    (($upDiv['status'] ?? '') === 'COMMITTED' && (int) ($upDiv['total_rows'] ?? 0) === 3)
    || (int) ($upDiv['parse_stats']['valid_count'] ?? 0) === 3,
    'Utdelning USD/EUR + preliminärt USD-köp parsades/importerades 3/3 (0 AI-tokens)'
);
$divDecs = [];
foreach ($upDiv['unknown_accounts'] ?? [] as $ua) {
    $divDecs[$ua['account_key']] = [
        'action'              => 'MAP_EXISTING',
        'account_key'         => $ua['account_key'],
        'bidx'                => $ua['bidx'],
        'label_masked'        => $ua['label_masked'],
        'existing_account_id' => (int) $invAcc['id'],
    ];
}
$commitDiv = ($upDiv['status'] ?? '') === 'NEEDS_CONFIRMATION'
    ? $gate->confirmStagingSession($ctxAdmin, (string) $upDiv['staging_token'], ['account_decisions' => $divDecs])
    : $upDiv;
$bDivId = (int) $commitDiv['batch_id'];
$assert((int) ($commitDiv['inserted_new'] ?? 0) === 2, 'Enbridge (USD) & Wolters Kluwer (EUR) importerades rent (inserted_new=2)');
$assert((int) ($commitDiv['quarantined_rows'] ?? -1) === 1, 'Endast det preliminära USD-köpet (FX=1.0) hamnade i karantän (quarantined_rows=1)');

$enbRow = $pdo->query("SELECT amount_sek, fx_rate, currency, is_quarantined FROM investment_transactions WHERE import_batch_id = {$bDivId} AND broker_type_raw = 'Utdelning' AND currency = 'USD' LIMIT 1")->fetch();
$assert(is_array($enbRow) && (int) $enbRow['is_quarantined'] === 0 && $enbRow['amount_sek'] === '237.70', 'Enbridge USD-utdelning: ej karantän, amount_sek=237.70');
$assert(is_array($enbRow) && str_starts_with((string) $enbRow['fx_rate'], '10.2969'), "Enbridge USD-utdelning härledde implicit fx_rate ({$enbRow['fx_rate']})");

$wkRow = $pdo->query("SELECT amount_sek, fx_rate, currency, is_quarantined FROM investment_transactions WHERE import_batch_id = {$bDivId} AND broker_type_raw = 'Utdelning' AND currency = 'EUR' LIMIT 1")->fetch();
$assert(is_array($wkRow) && (int) $wkRow['is_quarantined'] === 0 && $wkRow['amount_sek'] === '659.73', 'Wolters Kluwer EUR-utdelning: ej karantän, amount_sek=659.73');
$assert(is_array($wkRow) && str_starts_with((string) $wkRow['fx_rate'], '11.2620'), "Wolters Kluwer EUR-utdelning härledde implicit fx_rate ({$wkRow['fx_rate']})");

$buyQuarRow = $pdo->query("SELECT is_quarantined, quarantine_reason FROM investment_transactions WHERE import_batch_id = {$bDivId} AND broker_type_raw = 'Köp' LIMIT 1")->fetch();
$assert(is_array($buyQuarRow) && (int) $buyQuarRow['is_quarantined'] === 1, 'Preliminärt USD-köp (FX=1.0) karantänsattes fortfarande');
$bankImport->rollbackBatch($ctxAdmin, $bDivId);

echo "\n=== 6. Statisk kontroll av Response::ok(..., <int>) ===\n";
$apiPaths = [
    dirname(__DIR__) . '/public/api/pension/overview.php',
    dirname(__DIR__) . '/public/api/accounts/pension-grants.php',
    dirname(__DIR__) . '/public/api/accounts/index.php',
    dirname(__DIR__) . '/public/api/accounts/snapshots.php',
    dirname(__DIR__) . '/public/api/dashboard/overview.php',
    dirname(__DIR__) . '/public/api/investments/overview.php',
    dirname(__DIR__) . '/public/api/investments/asset.php',
    dirname(__DIR__) . '/public/api/transactions/index.php',
    dirname(__DIR__) . '/public/api/import/universal.php',
    dirname(__DIR__) . '/public/api/import/universal-confirm.php',
    dirname(__DIR__) . '/public/api/import/bank.php',
];
$badCalls = 0;
foreach ($apiPaths as $p) {
    $src = file_get_contents($p) ?: '';
    if (preg_match('/Response::ok\([^,;\)]+,\s*\d+\s*\)/', $src)) {
        echo "  BAD Response::ok in {$p}\n";
        $badCalls++;
    }
}
$assert($badCalls === 0, 'Inga felaktiga Response::ok($data, <int>)-anrop i Fas 2.2-endpoints');

echo "\n=== 7. Historisk likvid i Pensionssidans Kapitalutveckling (SEK) (v2.10.2) ===\n";
$phPdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$phPdo->exec('PRAGMA foreign_keys = ON');
$phPdo->exec("CREATE TABLE families (id INTEGER PRIMARY KEY, name TEXT NOT NULL)");
$phPdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL, display_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1)");
$phPdo->exec("CREATE TABLE family_members (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'FAMILY_ADMIN', is_active INTEGER NOT NULL DEFAULT 1)");
$phPdo->exec("CREATE TABLE accounts (
    id INTEGER PRIMARY KEY, family_id INTEGER NOT NULL, account_category TEXT NOT NULL, owner_user_id INTEGER NULL,
    institution TEXT NOT NULL, display_name TEXT NOT NULL, account_number_enc TEXT NULL, account_number_bidx TEXT NULL,
    account_number_masked TEXT NULL, currency TEXT NOT NULL DEFAULT 'SEK', opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
    opening_balance_date TEXT NULL, credit_limit_sek TEXT NULL, interest_rate_pct TEXT NULL, include_in_net_worth INTEGER NOT NULL DEFAULT 1,
    is_active INTEGER NOT NULL DEFAULT 1, archived_at TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
$phPdo->exec("CREATE TABLE account_access_grants (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, granted_to_user_id INTEGER NOT NULL, granted_by_user_id INTEGER NOT NULL, permission TEXT NOT NULL DEFAULT 'READ_ONLY', created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$phPdo->exec("CREATE TABLE account_balance_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, balance_sek TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'MANUAL')");
$phPdo->exec("CREATE TABLE reconciliation_checkpoints (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, checkpoint_date TEXT NOT NULL, status TEXT NOT NULL, difference_sek TEXT NOT NULL DEFAULT '0.00')");
$phPdo->exec("CREATE TABLE bank_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, amount_sek TEXT NOT NULL, review_status TEXT NOT NULL DEFAULT 'APPROVED')");
$phPdo->exec("CREATE TABLE global_assets (id INTEGER PRIMARY KEY, isin TEXT NULL, ticker TEXT NULL, currency TEXT NOT NULL DEFAULT 'SEK')");
$phPdo->exec("CREATE TABLE daily_prices (id INTEGER PRIMARY KEY AUTOINCREMENT, global_asset_id INTEGER NOT NULL, price_date TEXT NOT NULL, close_price TEXT NOT NULL, currency TEXT NOT NULL DEFAULT 'SEK', source TEXT NOT NULL)");
$phPdo->exec("CREATE TABLE fx_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, base_currency TEXT NOT NULL, quote_currency TEXT NOT NULL, rate_date TEXT NOT NULL, rate TEXT NOT NULL)");
$phPdo->exec("CREATE TABLE family_assets (id INTEGER PRIMARY KEY, family_id INTEGER NOT NULL, global_asset_id INTEGER NULL, parent_asset_id INTEGER NULL, isin TEXT NULL, ticker TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'STOCK', currency TEXT NOT NULL DEFAULT 'SEK', is_active INTEGER NOT NULL DEFAULT 1)");
$phPdo->exec("CREATE TABLE transaction_type_mappings (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, scope_key TEXT NOT NULL, institution TEXT NOT NULL DEFAULT 'AVANZA', broker_type_raw TEXT NOT NULL, canonical_behavior_code TEXT NOT NULL, affects_quantity INTEGER NOT NULL DEFAULT 0, affects_cost_basis INTEGER NOT NULL DEFAULT 0, affects_cash INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
$phPdo->exec("CREATE TABLE investment_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, import_batch_id INTEGER NULL, family_asset_id INTEGER NULL, transaction_date TEXT NOT NULL, settlement_date TEXT NULL, broker_type_raw TEXT NOT NULL, canonical_behavior_code TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0', price_native TEXT NULL, amount_native TEXT NULL, amount_sek TEXT NOT NULL DEFAULT '0', fee_sek TEXT NOT NULL DEFAULT '0', tax_sek TEXT NOT NULL DEFAULT '0', fx_rate TEXT NOT NULL DEFAULT '1', currency TEXT NOT NULL DEFAULT 'SEK', intra_day_seq INTEGER NOT NULL DEFAULT 1, is_quarantined INTEGER NOT NULL DEFAULT 0)");
$phPdo->exec("CREATE TABLE position_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, family_asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, quantity TEXT NOT NULL, avg_cost_sek TEXT NOT NULL, market_price_native TEXT NOT NULL DEFAULT '0', fx_rate TEXT NOT NULL DEFAULT '1.000000', market_value_sek TEXT NOT NULL, unrealized_pnl_sek TEXT NOT NULL DEFAULT '0')");
$phPdo->exec("CREATE TABLE investment_performance_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NULL, snapshot_date TEXT NOT NULL, total_market_value_sek TEXT NOT NULL DEFAULT '0.00', total_cost_basis_sek TEXT NOT NULL DEFAULT '0.00', net_deposits_sek TEXT NOT NULL DEFAULT '0.00', realized_pnl_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00', dividends_sek TEXT NOT NULL DEFAULT '0.00', fees_sek TEXT NOT NULL DEFAULT '0.00', taxes_sek TEXT NOT NULL DEFAULT '0.00', twr_index TEXT NOT NULL DEFAULT '100.000000')");

$phPdo->exec("INSERT INTO families VALUES (1, 'Test')");
$phPdo->exec("INSERT INTO users VALUES (1, 'a@test.se', 'Anna', 1)");
$phPdo->exec("INSERT INTO family_members (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1)");
$phPdo->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name) VALUES
    (43, 1, 'PENSION', 1, 'Avanza', 'Tjänstepension Avanza'),
    (50, 1, 'PENSION', 1, 'Alecta', 'Alecta ITP')");
$phPdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek) VALUES
    (1, 50, '2026-12-01', '150000.00'),
    (1, 43, '2026-12-01', '999999.00')"); // Manuellt snapshot på SECURITIES-konto ska ignoreras (ingen dubbelräkning)
$phPdo->exec("INSERT INTO global_assets VALUES (1, 'SE0000108656', 'ERIC-B', 'SEK')");
$phPdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES (1, '2026-12-22', '100.00', 'SEK', 'YAHOO')");
$phPdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, isin, ticker, name, asset_type, currency, is_active) VALUES (1, 1, 1, 'SE0000108656', 'ERIC-B', 'Ericsson B', 'STOCK', 'SEK', 1)");
$phPdo->exec("INSERT INTO transaction_type_mappings (family_id, scope_key, institution, broker_type_raw, canonical_behavior_code, affects_quantity, affects_cost_basis, affects_cash, is_active) VALUES
    (NULL, 'GLOBAL', 'AVANZA', 'Insättning', 'CASH_DEPOSIT', 0, 0, 1, 1),
    (NULL, 'GLOBAL', 'AVANZA', 'Köp', 'BUY', 1, 1, 1, 1)");
// Kassa 106 358 kr sätts in 2026-12-15, investeras 2026-12-22, plus en karantänsatt rad som SKA ignoreras
$phPdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, price_native, amount_sek, fx_rate, currency, intra_day_seq, is_quarantined) VALUES
    (1, 43, NULL, '2026-12-15', 'Insättning', 'CASH_DEPOSIT', '0', NULL, '106358.00', '1', 'SEK', 1, 0),
    (1, 43, 1,    '2026-12-22', 'Köp',        'BUY',          '1063.58', '100.00', '-106358.00', '1', 'SEK', 1, 0),
    (1, 43, NULL, '2026-12-16', 'Insättning', 'CASH_DEPOSIT', '0', NULL, '999000.00', '1', 'SEK', 1, 1)");
$phPdo->exec("INSERT INTO investment_performance_snapshots (family_id, account_id, snapshot_date, total_market_value_sek) VALUES
    (1, 43, '2026-12-21', '0.00'),
    (1, 43, '2026-12-22', '106358.00')");
$phPdo->exec("INSERT INTO position_snapshots (family_id, account_id, family_asset_id, snapshot_date, quantity, avg_cost_sek, market_price_native, market_value_sek) VALUES
    (1, 43, 1, '2026-12-22', '1063.580000', '100.000000', '100.000000', '106358.00')");

$phSvc = new PensionOverviewService($phPdo);
$phOv = $phSvc->getOverview(1, 1);
$phHist = $phOv['history_series'];
$phByDate = array_combine($phHist['labels'], $phHist['total_sek']);
$phAccSum = 0.0;
foreach ($phOv['accounts'] as $pa) {
    $phAccSum += (float) $pa['total_value_sek'];
}
$assert(
    isset($phByDate['2026-12-21'], $phByDate['2026-12-22'])
    && $phByDate['2026-12-21'] === 256358.0
    && $phByDate['2026-12-22'] === 256358.0,
    'Kapitalutveckling (SEK) inkluderar pensionskassa (0 kr falskt hopp 2026-12-21 -> 2026-12-22, 0 dubbelräkning & ignorerar karantän)'
);
$assert(
    end($phHist['total_sek']) === (float) $phOv['kpis']['total_pension_sek']
    && abs(end($phHist['total_sek']) - $phAccSum) < 0.01,
    'Sista datapunkten i Kapitalutveckling (SEK) matchar exakt kontokortens summa (värdepapper + likvid + saldo)'
);

$phFiles = [
    dirname(__DIR__) . '/src/Services/Pension/PensionOverviewService.php',
    dirname(__DIR__) . '/public/api/pension/overview.php',
];
$phStrict = true;
$phDups = [];
foreach ($phFiles as $pf) {
    $ps = (string) file_get_contents($pf);
    if (!str_contains($ps, 'declare(strict_types=1);')) {
        $phStrict = false;
    }
    if (preg_match_all("/->prepare\\s*\\(\\s*(['\"])((?:\\\\.|(?!\\1).)*)\\1/s", $ps, $pmAll, PREG_SET_ORDER)) {
        foreach ($pmAll as $m) {
            if (preg_match_all('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)\b/', $m[2], $pm)) {
                foreach (array_count_values($pm[1]) as $pName => $cnt) {
                    if ($cnt > 1) {
                        $phDups[] = basename($pf) . '::' . $pName;
                    }
                }
            }
        }
    }
}
$assert($phStrict && $phDups === [], 'PensionOverviewService.php och overview.php har declare(strict_types=1) och 0 dubbla :param');

echo "\nRESULTAT: {$passed} OK, {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
