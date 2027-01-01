<?php

declare(strict_types=1);

/**
 * Verifieringstest för Fas 2.1a (Min Ekonomi v1.1.0):
 *   1. CorporateActionEngine härdningar:
 *      - CORPORATE_ACTION_SUB (UR/TR/BTU/BTA/TO) förvränger inte moderbolagets GAV
 *      - SUBSCRIPTION_PAYMENT_CASH ökar aldrig volym även om quantity är ifyllt
 *      - Intradagsordning quantity > 0 före < 0
 *      - Dust-tröskel 0.000001
 *      - WATCHLIST -> ACTIVE automatiskt vid BUY
 *   2. 5-stegs status & certifikatlänkar:
 *      - DELISTED_FROZEN ger exakt 0.00 SEK marknadsvärde (aldrig kostnadsbas-fallback)
 *      - underlying_asset_id (LONG/INVERSE) visas bidirektionellt utan dubbelräkning av NAV
 *      - INDIRECT_HOLDING skyddas från att auto-sättas till EXITED
 *      - AssetDetailService levererar 1D/1V/1M/YTD/RSI(14)/52V, MA50/MA200, trade_markers & switcher_assets
 *   3. AssetRegistryService RBAC, cykelskydd & sektorer:
 *      - FAMILY_MEMBER får CRUD:a WATCHLIST med 0 tx men nekas (FORBIDDEN_WATCHLIST_ONLY) på tx/annan status
 *      - Parent_Asset_ID-länkaren blockerar självlänk och cirkulära kedjor (CONFLICT_CYCLE)
 *      - Globala + familjescopade sektorer & KPI-definitioner
 *   4. PriceSyncService:
 *      - Wilder's RSI(14) kräver >= 15 kursdagar (DecimalMath/bcmath)
 *      - Helgsäker 1V (<= T-7d) och 1M (<= T-30d)
 *      - Parsning av AVANZA:<orderbookId> (mockat API-svar) & 90d backfill
 *      - Dynamisk FX-valutalista inkluderar KRW och CHF
 *   5. MindStudioClient & AiUsageLogger/AiUsageService:
 *      - App-ID fallback-kedja (report/news/entity/newsletter -> app_id)
 *      - Multi-step _debugInfo token-/modellutläsning
 *      - PII-skrubbad mindstudio_last_run.json
 *      - Nya workflow_type-värden & user_id = NULL (SYSTEM_CRON)
 *
 * Körs med: php -d extension=pdo_sqlite tests/verify_phase2_1a.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\AiUsageLogger;
use MinEkonomi\Services\AI\AiUsageService;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Investments\AssetDetailService;
use MinEkonomi\Services\Investments\AssetRegistryService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use MinEkonomi\Services\Investments\PriceSyncService;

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

Config::loadArray([
    'app' => ['timezone' => 'Europe/Stockholm'],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS' => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_base_url'          => 'https://api.mindstudio.ai/developer/v2',
        'api_key'               => 'secret-ms-test-key',
        'app_id'                => 'base-app-id',
        'report_app_id'         => 'report-app-id',
        'news_app_id'           => 'news-app-id',
        'entity_app_id'         => '',
        'newsletter_app_id'     => '',
        'timeout_seconds'       => 30,
        'long_timeout_seconds'  => 180,
        'fallback_usd_sek_rate' => 10.50,
    ],
]);

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
Database::setConnection($pdo);

// Skapa SQLite-schema motsvarande Min Ekonomi v1.1.0
$pdo->exec("
    CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);
    CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, display_name TEXT NOT NULL);
    CREATE TABLE audit_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NULL,
        user_id INTEGER NULL,
        actor_role TEXT NULL,
        action TEXT NOT NULL,
        entity_type TEXT NULL,
        entity_id INTEGER NULL,
        metadata_json TEXT NULL,
        ip_address TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_category TEXT NOT NULL,
        institution TEXT NOT NULL,
        display_name TEXT NOT NULL,
        account_number_masked TEXT NULL,
        opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
        opening_balance_date TEXT NULL,
        owner_user_id INTEGER NULL,
        is_private INTEGER NOT NULL DEFAULT 0,
        include_in_net_worth INTEGER NOT NULL DEFAULT 1,
        is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL,
        balance_sek TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT 'MANUAL'
    );
    CREATE TABLE sectors (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NULL,
        name TEXT NOT NULL,
        description TEXT NULL,
        is_active INTEGER NOT NULL DEFAULT 1,
        sort_order INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE kpi_definitions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NULL,
        sector_id INTEGER NOT NULL REFERENCES sectors(id) ON DELETE CASCADE,
        name TEXT NOT NULL,
        unit TEXT NOT NULL DEFAULT '%',
        extraction_hint TEXT NULL,
        sort_order INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE global_assets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        isin TEXT NULL,
        ticker TEXT NULL,
        yahoo_symbol TEXT NULL,
        ft_symbol TEXT NULL,
        name TEXT NOT NULL,
        asset_type TEXT NOT NULL DEFAULT 'STOCK',
        currency TEXT NOT NULL DEFAULT 'SEK',
        is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE daily_prices (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        global_asset_id INTEGER NOT NULL REFERENCES global_assets(id) ON DELETE CASCADE,
        price_date TEXT NOT NULL,
        close_price TEXT NOT NULL,
        currency TEXT NOT NULL,
        source TEXT NOT NULL,
        rsi_14 TEXT NULL,
        change_1v_pct TEXT NULL,
        change_1m_pct TEXT NULL,
        UNIQUE(global_asset_id, price_date)
    );
    CREATE TABLE fx_rates (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        base_currency TEXT NOT NULL,
        quote_currency TEXT NOT NULL DEFAULT 'SEK',
        rate_date TEXT NOT NULL,
        rate TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT 'YAHOO_FX',
        UNIQUE(base_currency, quote_currency, rate_date)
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
        market_mic TEXT NULL,
        country TEXT NULL,
        price_symbol TEXT NULL,
        search_profile_json TEXT NULL,
        search_profile_updated_at TEXT NULL,
        status TEXT NOT NULL DEFAULT 'ACTIVE',
        is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE investment_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        family_asset_id INTEGER NULL,
        import_batch_id INTEGER NULL,
        transaction_date TEXT NOT NULL,
        settlement_date TEXT NULL,
        intra_day_seq INTEGER NOT NULL DEFAULT 0,
        broker_type_raw TEXT NOT NULL,
        canonical_behavior_code TEXT NOT NULL,
        quantity TEXT NOT NULL DEFAULT '0.000000',
        price_native TEXT NULL,
        amount_native TEXT NOT NULL DEFAULT '0.00',
        amount_sek TEXT NOT NULL DEFAULT '0.00',
        fee_sek TEXT NOT NULL DEFAULT '0.00',
        tax_sek TEXT NOT NULL DEFAULT '0.00',
        fx_rate TEXT NOT NULL DEFAULT '1.0000',
        currency TEXT NOT NULL DEFAULT 'SEK',
        is_quarantined INTEGER NOT NULL DEFAULT 0,
        quarantine_reason TEXT NULL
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
        import_batch_id INTEGER NULL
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
        twr_index TEXT NOT NULL DEFAULT '100.000000'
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
");

// Seed grunddata
$pdo->exec("INSERT INTO families (name) VALUES ('Testfamilj A'), ('Testfamilj B')");
$pdo->exec("INSERT INTO users (email, display_name) VALUES ('admin@test.se', 'Admin'), ('member@test.se', 'Medlem'), ('sys@test.se', 'SysAdmin')");
$pdo->exec("INSERT INTO accounts (family_id, account_category, institution, display_name, account_number_masked, opening_balance_sek) VALUES (1, 'INVESTMENT', 'Avanza', 'ISK Huvud', '****-1', '100000.00')");
$pdo->exec("INSERT INTO sectors (family_id, name, description, sort_order) VALUES (NULL, 'Teknik & Mjukvara', 'SaaS och tech', 1), (NULL, 'Industri & Verkstad', 'Verkstad', 2)");
$pdo->exec("INSERT INTO kpi_definitions (family_id, sector_id, name, unit, extraction_hint, sort_order) VALUES (NULL, 1, 'ARR-tillväxt', '%', 'Annual Recurring Revenue', 1)");
$pdo->exec("INSERT INTO global_assets (isin, ticker, yahoo_symbol, name, asset_type, currency) VALUES ('^OMXSPI', 'OMXSPI', '^OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK')");

$adminCtx = new TenantContext(1, 'admin@test.se', 'Admin', false, 1, 'Testfamilj A', 'FAMILY_ADMIN', 120, 'csrf1');
$memberCtx = new TenantContext(2, 'member@test.se', 'Medlem', false, 1, 'Testfamilj A', 'FAMILY_MEMBER', 120, 'csrf2');
$sysCtx = new TenantContext(3, 'sys@test.se', 'SysAdmin', true, null, null, null, 120, 'csrf3');

echo "=== 1. CorporateActionEngine härdningar ===\n";
$pdo->exec("INSERT INTO global_assets (isin, ticker, name, asset_type, currency) VALUES ('SE0000108656', 'ERIC', 'Ericsson B', 'STOCK', 'SEK')");
$ericGid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO global_assets (isin, ticker, name, asset_type, currency) VALUES ('SE0000999991', 'ERIC TR', 'Ericsson TR', 'CORPORATE_ACTION_SUB', 'SEK')");
$ericTrGid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES ({$ericGid}, '2026-12-20', '100.00', 'SEK', 'YAHOO')");

$pdo->exec("INSERT INTO family_assets (family_id, global_asset_id, isin, ticker, name, asset_type, currency, status, is_active, sector_id) VALUES (1, {$ericGid}, 'SE0000108656', 'ERIC', 'Ericsson B', 'STOCK', 'SEK', 'ACTIVE', 1, 1)");
$ericId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO family_assets (family_id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, status, is_active) VALUES (1, {$ericTrGid}, {$ericId}, 'SE0000999991', 'ERIC TR', 'Ericsson TR', 'CORPORATE_ACTION_SUB', 'SEK', 'ACTIVE', 1)");
$ericTrId = (int) $pdo->lastInsertId();

// Köp 100 st Ericsson @ 80 kr = -8000 kr
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek) VALUES (1, 1, {$ericId}, '2026-01-10', 'Köp', 'BUY', '100.000000', '-8000.00')");
// Intradagsordning: sälj 40 st ligger FÖRE köp 50 st i id-ordning på samma dag -> ska ändå köra köp först!
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek) VALUES (1, 1, {$ericId}, '2026-02-01', 'Sälj', 'SELL', '-40.000000', '4000.00')");
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek) VALUES (1, 1, {$ericId}, '2026-02-01', 'Köp', 'BUY', '50.000000', '-5000.00')");
// Dotterinstrument (TR) mottaget & SUBSCRIPTION_PAYMENT_CASH med falsk quantity=100 (ska INTE öka volym!)
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek) VALUES (1, 1, {$ericTrId}, '2026-03-01', 'Inlösen/Tilldelning TR', 'RIGHT_ISSUE_RECEIVE', '100.000000', '0.00')");
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek) VALUES (1, 1, {$ericTrId}, '2026-03-05', 'Teckning likvid', 'SUBSCRIPTION_PAYMENT_CASH', '100.000000', '-500.00')");

// Test WATCHLIST -> ACTIVE vid BUY
$pdo->exec("INSERT INTO family_assets (family_id, global_asset_id, isin, ticker, name, asset_type, currency, status, is_active) VALUES (1, NULL, 'SE0001112223', 'WATCH', 'Watchlist AB', 'STOCK', 'SEK', 'WATCHLIST', 1)");
$watchBuyId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek) VALUES (1, 1, {$watchBuyId}, '2026-04-01', 'Köp', 'BUY', '10.000000', '-1000.00')");

// Test dust-tröskel (0.0000004 <= 0.000001 ska bli EXITED)
$pdo->exec("INSERT INTO family_assets (family_id, isin, name, asset_type, currency, status, is_active) VALUES (1, 'SE0003334445', 'Dust AB', 'STOCK', 'SEK', 'ACTIVE', 1)");
$dustId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek) VALUES (1, 1, {$dustId}, '2026-01-01', 'Köp', 'BUY', '1.000000', '-100.00')");
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek) VALUES (1, 1, {$dustId}, '2026-01-02', 'Sälj', 'SELL', '-0.9999996', '100.00')");

$engine = new CorporateActionEngine($pdo);
$calc = $engine->recalculateForFamily(1, true);
$ericPos = $calc['positions_by_account_asset']['1:' . $ericId];
// Köp 100 @ 80 (8000) + köp 50 @ 100 (5000) = 150 st @ 86.666667; sälj 40 => 110 st kvar, cost = 110 * 86.666667 = 9533.33
$assert($ericPos['quantity'] === '110.000000', 'Intradagsordning >0 före <0 samt TR/SUBSCRIPTION_PAYMENT_CASH förvränger inte Ericsson-volym (110.000000 st)');
$assert(abs((float) $ericPos['avg_cost_sek'] - 86.67) < 0.05, 'CORPORATE_ACTION_SUB & SUBSCRIPTION_PAYMENT_CASH förvränger inte moderbolagets GAV (~86.67 kr)');

$watchStatus = $pdo->query("SELECT status FROM family_assets WHERE id = {$watchBuyId}")->fetchColumn();
$assert($watchStatus === 'ACTIVE', 'WATCHLIST uppgraderas automatiskt till ACTIVE vid BUY');

$dustStatus = $pdo->query("SELECT status FROM family_assets WHERE id = {$dustId}")->fetchColumn();
$assert($dustStatus === 'EXITED', 'Dust-saldo (0.0000004 <= 0.000001) sätts automatiskt till EXITED');

echo "\n=== 2. DELISTED_FROZEN, certifikatlänkar & INDIRECT_HOLDING ===\n";
$pdo->exec("INSERT INTO family_assets (family_id, isin, name, asset_type, currency, status, is_active) VALUES (1, 'SE0005556667', 'Konkurs AB', 'STOCK', 'SEK', 'DELISTED_FROZEN', 0)");
$frozenId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek) VALUES (1, 1, {$frozenId}, '2025-01-01', 'Köp', 'BUY', '100.000000', '-5000.00')");

// Underliggande bolag (0 egna aktier, INDIRECT_HOLDING) + aktivt Bull-certifikat
$pdo->exec("INSERT INTO global_assets (isin, ticker, name, asset_type, currency) VALUES ('KR7005930003', '005930', 'Samsung Electronics', 'STOCK', 'KRW')");
$samsungGid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate, source) VALUES ('KRW', 'SEK', '2026-12-20', '0.0075', 'YAHOO_FX')");
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES ({$samsungGid}, '2026-12-20', '60000.00', 'KRW', 'YAHOO')");

$pdo->exec("INSERT INTO family_assets (family_id, global_asset_id, isin, ticker, name, asset_type, currency, status, is_active) VALUES (1, {$samsungGid}, 'KR7005930003', '005930', 'Samsung Electronics', 'STOCK', 'KRW', 'INDIRECT_HOLDING', 1)");
$samsungId = (int) $pdo->lastInsertId();

$pdo->exec("INSERT INTO global_assets (isin, ticker, name, asset_type, currency) VALUES ('CH0001234567', 'BULLSAMS', 'BULL SAMSUNG X2 AVA', 'CERTIFICATE', 'SEK')");
$certGid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES ({$certGid}, '2026-12-20', '200.00', 'SEK', 'AVANZA_API')");
$pdo->exec("INSERT INTO family_assets (family_id, global_asset_id, underlying_asset_id, exposure_direction, isin, name, asset_type, currency, status, is_active) VALUES (1, {$certGid}, {$samsungId}, 'LONG', 'CH0001234567', 'BULL SAMSUNG X2 AVA', 'CERTIFICATE', 'SEK', 'ACTIVE', 1)");
$certId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, amount_sek) VALUES (1, 1, {$certId}, '2026-06-01', 'Köp', 'BUY', '10.000000', '-1500.00')");

// Bear-certifikat (INVERSE) för auto-detektering
$assert(CorporateActionEngine::detectCertificateDirection('BEAR ERIC X5 AVA') === 'INVERSE', 'detectCertificateDirection känner igen BEAR som INVERSE');
$assert(CorporateActionEngine::detectCertificateDirection('BULL SAMSUNG X2 AVA') === 'LONG', 'detectCertificateDirection känner igen BULL som LONG');

$engine->recalculateForFamily(1, true);
$samsungStatusAfter = $pdo->query("SELECT status FROM family_assets WHERE id = {$samsungId}")->fetchColumn();
$assert($samsungStatusAfter === 'INDIRECT_HOLDING', 'INDIRECT_HOLDING skyddas från auto-EXITED när länkat certifikat är ACTIVE');

$overviewSvc = new PortfolioOverviewService($pdo);
$ovAll = $overviewSvc->getOverview(1, null, true, 'ALL');
$frozenRow = null;
$samsungRow = null;
$certRow = null;
foreach ($ovAll['holdings'] as $h) {
    if ($h['id'] === $frozenId) $frozenRow = $h;
    if ($h['id'] === $samsungId) $samsungRow = $h;
    if ($h['id'] === $certId) $certRow = $h;
}
$assert($frozenRow !== null && $frozenRow['market_value_sek'] === '0.00', 'DELISTED_FROZEN ger exakt 0.00 SEK marknadsvärde (aldrig kostnadsbas-fallback)');
$assert($samsungRow !== null && $samsungRow['market_value_sek'] === '0.00' && count($samsungRow['linked_certificates']) === 1, 'INDIRECT_HOLDING dubbelräknas ej och visar linked_certificates');
$assert($certRow !== null && $certRow['underlying_asset']['id'] === $samsungId && $certRow['exposure_direction'] === 'LONG', 'Certifikat visar underlying_asset och LONG-riktning');

// Kontrollera total_market_value_sek = Ericsson(110*100=11000) + Watch(10*100=1000) + Cert(10*200=2000) = 14000.00 (exkl. Konkurs & Samsung)
$assert($ovAll['kpis']['total_market_value_sek'] === '14000.00', 'Totalt marknadsvärde exkluderar DELISTED_FROZEN och INDIRECT_HOLDING (14000.00 kr, fick ' . $ovAll['kpis']['total_market_value_sek'] . ')');

echo "\n=== 3. AssetRegistryService RBAC, cykelskydd & sektorer ===\n";
$reg = new AssetRegistryService($pdo);
// FAMILY_MEMBER får skapa, ändra & ta bort WATCHLIST med 0 tx
$wl = $reg->createAsset($memberCtx, ['name' => 'Ny Kandidat AB', 'status' => 'WATCHLIST', 'currency' => 'CHF', 'asset_type' => 'STOCK']);
$assert($wl['status'] === 'WATCHLIST', 'FAMILY_MEMBER kan skapa WATCHLIST-kandidat');
$wlUpd = $reg->updateAsset($memberCtx, (int) $wl['id'], ['ticker' => 'KAND', 'country' => 'Schweiz']);
$assert($wlUpd['ticker'] === 'KAND', 'FAMILY_MEMBER kan uppdatera egen 0-tx WATCHLIST-kandidat');

// FAMILY_MEMBER nekas på ACTIVE / tillgång med transaktioner
$deniedCreate = false;
try {
    $reg->createAsset($memberCtx, ['name' => 'Otillåten AB', 'status' => 'ACTIVE', 'currency' => 'SEK']);
} catch (DomainException $e) {
    $deniedCreate = str_starts_with($e->getMessage(), 'FORBIDDEN_WATCHLIST_ONLY');
}
$assert($deniedCreate, 'FAMILY_MEMBER nekas (FORBIDDEN_WATCHLIST_ONLY) att skapa ACTIVE-tillgång');

$deniedEditTx = false;
try {
    $reg->updateAsset($memberCtx, $ericId, ['country' => 'Norge']);
} catch (DomainException $e) {
    $deniedEditTx = str_starts_with($e->getMessage(), 'FORBIDDEN_WATCHLIST_ONLY');
}
$assert($deniedEditTx, 'FAMILY_MEMBER nekas (FORBIDDEN_WATCHLIST_ONLY) att redigera tillgång med transaktioner');

$reg->deleteAsset($memberCtx, (int) $wl['id']);
$assert(true, 'FAMILY_MEMBER kan ta bort 0-tx WATCHLIST-kandidat');

// Cykelskydd i hierarchy
$selfCycle = false;
try {
    $reg->updateParentLink($adminCtx, $ericId, $ericId);
} catch (InvalidArgumentException) {
    $selfCycle = true;
}
$assert($selfCycle, 'Parent_Asset_ID-länkaren blockerar självlänk');

$twoNodeCycle = false;
try {
    $reg->updateParentLink($adminCtx, $ericId, $ericTrId); // ericTrId har redan parent = ericId!
} catch (DomainException $e) {
    $twoNodeCycle = str_starts_with($e->getMessage(), 'CONFLICT_CYCLE');
}
$assert($twoNodeCycle, 'Parent_Asset_ID-länkaren blockerar cirkulär kedja (CONFLICT_CYCLE)');

// Regressionstest ERR-cd2517ce: NULL i isin och ticker får aldrig kasta TypeError i CorporateActionEngine/getHierarchy()
$assert(CorporateActionEngine::isCorporateActionSubIsin(null) === false, 'isCorporateActionSubIsin(null) returnerar false utan TypeError');
$assert(CorporateActionEngine::isCorporateActionSubIsin('   ') === false, 'isCorporateActionSubIsin("   ") returnerar false utan TypeError');
$assert(CorporateActionEngine::extractBaseCompanyName(null) === '', 'extractBaseCompanyName(null) returnerar tom sträng utan TypeError');
$pdo->exec("INSERT INTO family_assets (family_id, isin, ticker, name, asset_type, currency, status, is_active) VALUES (1, NULL, NULL, 'Utan ISIN Fond', 'FUND', 'SEK', 'ACTIVE', 1)");
$pdo->exec("INSERT INTO family_assets (family_id, isin, ticker, name, asset_type, currency, status, is_active) VALUES (1, NULL, NULL, 'Ericsson TR', 'CORPORATE_ACTION_SUB', 'SEK', 'ACTIVE', 1)");
$nullSubId = (int) $pdo->lastInsertId();
$hier = $reg->getHierarchy($adminCtx);
$foundNullSub = false;
foreach ($hier['unlinked_candidates'] as $cand) {
    if ((int) $cand['id'] === $nullSubId && $cand['suggestedParentId'] === $ericId) {
        $foundNullSub = true;
    }
}
$assert($foundNullSub, 'getHierarchy() hanterar tillgångar med isin=NULL & ticker=NULL utan TypeError och föreslår rätt moder');

// Sektorer: FAMILY_ADMIN får skapa familjesektor men INTE global
$deniedGlobalSec = false;
try {
    $reg->createSector($adminCtx, ['name' => 'Global Hack', 'is_global' => true]);
} catch (DomainException $e) {
    $deniedGlobalSec = str_starts_with($e->getMessage(), 'FORBIDDEN_SYSADMIN_ONLY');
}
$assert($deniedGlobalSec, 'FAMILY_ADMIN nekas skapa global sektor');
$famSec = $reg->createSector($adminCtx, ['name' => 'Egen Nisch', 'description' => 'Familjens tema']);
$assert($famSec['family_id'] === 1 && $famSec['is_global'] === false, 'FAMILY_ADMIN kan skapa familjescopad sektor');
$secList = $reg->listSectorsAndKpis($adminCtx);
$assert(count($secList['sectors']) === 3, 'listSectorsAndKpis returnerar 2 globala + 1 familjesektor');
$reg->deleteSector($adminCtx, (int) $famSec['id']);
$globalSec = $reg->createSector($sysCtx, ['name' => 'Försvar & Säkerhet', 'is_global' => true]);
$assert($globalSec['is_global'] === true, 'SYSTEM_ADMIN kan skapa global sektor');

echo "\n=== 4. PriceSyncService: Wilder RSI(14), 1V/1M, AVANZA & dynamisk FX ===\n";
$rsiGid = $ericGid;
$pdo->exec("DELETE FROM daily_prices WHERE global_asset_id = {$rsiGid}");
$baseDate = new DateTimeImmutable('2026-10-01');
// Infoga 14 kursdagar först -> RSI(14) ska vara NULL!
for ($i = 0; $i < 14; $i++) {
    $dt = $baseDate->modify("+{$i} days")->format('Y-m-d');
    $px = (string) (100 + $i);
    $pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES ({$rsiGid}, '{$dt}', '{$px}', 'SEK', 'YAHOO')");
}
$mockHttp = static function (string $url): ?string {
    if (str_contains($url, 'avanza.se/_api/market-certificate/947022')) {
        return json_encode(['quote' => ['last' => 123.45, 'changePercent' => 2.5]]);
    }
    if (str_contains($url, 'avanza.se/_api/price-chart/stock/947022')) {
        return json_encode(['ohlc' => [
            ['timestamp' => strtotime('2026-12-01') * 1000, 'close' => 110.0],
            ['timestamp' => strtotime('2026-12-10') * 1000, 'close' => 120.0],
        ]]);
    }
    return null;
};
$priceSvc = new PriceSyncService($pdo, $mockHttp);
$priceSvc->recalculateIndicatorsForAsset($rsiGid);
$rsi14d = $pdo->query("SELECT rsi_14 FROM daily_prices WHERE global_asset_id = {$rsiGid} ORDER BY price_date DESC LIMIT 1")->fetchColumn();
$assert($rsi14d === null, 'Wilder RSI(14) är NULL när endast 14 kursdagar finns');

// Lägg till 15:e kursdagen (stiger rakt upp -> RSI(14) = 100.00) och även 35 dagar senare för 1V/1M
$dt15 = $baseDate->modify('+14 days')->format('Y-m-d');
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES ({$rsiGid}, '{$dt15}', '114.00', 'SEK', 'YAHOO')");
$priceSvc->recalculateIndicatorsForAsset($rsiGid);
$rsi15d = $pdo->query("SELECT rsi_14 FROM daily_prices WHERE global_asset_id = {$rsiGid} ORDER BY price_date DESC LIMIT 1")->fetchColumn();
$assert($rsi15d === '100.00', 'Wilder RSI(14) aktiveras på 15:e kursdagen (fick ' . var_export($rsi15d, true) . ')');

// Lägg till ett prisfall och kontrollera helgsäker 1V / 1M
$dt35 = $baseDate->modify('+40 days')->format('Y-m-d');
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES ({$rsiGid}, '{$dt35}', '110.00', 'SEK', 'YAHOO')");
$priceSvc->recalculateIndicatorsForAsset($rsiGid);
$lastInd = $pdo->query("SELECT rsi_14, change_1v_pct, change_1m_pct FROM daily_prices WHERE global_asset_id = {$rsiGid} ORDER BY price_date DESC LIMIT 1")->fetch();
$assert($lastInd['change_1v_pct'] !== null && $lastInd['change_1m_pct'] !== null, 'Helgsäker 1V/1M beräknas deterministiskt i DecimalMath');

// Testa AVANZA:947022-parsning & 90d backfill
$assert(PriceSyncService::extractAvanzaOrderbookId('AVANZA:947022') === '947022', 'extractAvanzaOrderbookId parsar AVANZA:947022');
$backfillCnt = $priceSvc->backfillHistoryForAsset($certGid, 'AVANZA:947022', 'SEK');
$assert($backfillCnt === 2, 'backfillHistoryForAsset hämtade 2 mockade Avanza-dagar');

// Dynamisk FX-valutalista ska innehålla KRW (från Samsung INDIRECT_HOLDING)
$pdo->exec("INSERT INTO family_assets (family_id, name, asset_type, currency, status, is_active) VALUES (1, 'Nestle SA', 'STOCK', 'CHF', 'WATCHLIST', 1)");
$targetCurrencies = $priceSvc->resolveTargetCurrencies();
$assert(in_array('KRW', $targetCurrencies, true) && in_array('CHF', $targetCurrencies, true), 'Dynamisk FX-valutalista inkluderar KRW och CHF');

// Kontrollera AssetRegistryService::getMarketStatus() mot riktiga fx_rates-kolumner
$mktStatus = $reg->getMarketStatus($adminCtx);
$krwRow = null;
$chfRow = null;
foreach ($mktStatus['fx_rates'] as $fxr) {
    if ($fxr['currency'] === 'KRW') {
        $krwRow = $fxr;
    }
    if ($fxr['currency'] === 'CHF') {
        $chfRow = $fxr;
    }
}
$assert(
    $krwRow !== null && $krwRow['rate_to_sek'] === '0.0075' && $krwRow['is_missing'] === false && $chfRow !== null && $chfRow['is_missing'] === true,
    'AssetRegistryService::getMarketStatus returnerar KRW (0.0075) och CHF som saknad från fx_rates'
);

// Testa AssetDetailService
$detailSvc = new AssetDetailService($pdo);
$detail = $detailSvc->getAssetDetail(1, $ericId);
$assert(
    isset($detail['summary']['indicators']['rsi_14'], $detail['switcher_assets'], $detail['trade_markers'], $detail['ma50_series'], $detail['ma200_series'])
    && count($detail['trade_markers']) === 3,
    'AssetDetailService returnerar indicators, switcher_assets, trade_markers (3 köp/sälj) & MA50/MA200-serier'
);

echo "\n=== 4b. PriceSyncService: Dagligt urval (aktiva/bevakade/indirekta/OMXSPI) & unmapped fonder ===\n";
$pdo->exec('ALTER TABLE families ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1');
$pdo->exec("INSERT INTO families (id, name, is_active) VALUES (99, 'Inaktiv Familj', 0)");

// Skapa isolerade testtillgångar i global_assets + family_assets
$pdo->exec("INSERT INTO global_assets (isin, ticker, yahoo_symbol, name, asset_type, currency, is_active) VALUES
    ('SE0000744195', 'OMXSPI', '^OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK', 1),
    ('SE0009000001', 'ACTS', 'ACTS.ST', 'Aktiv Aktie Test', 'STOCK', 'SEK', 1),
    ('SE0009000002', 'WTCH', 'WTCH.ST', 'Bevakad Aktie Test', 'STOCK', 'SEK', 1),
    ('SE0009000003', 'INDR', 'INDR.ST', 'Indirekt Aktie Test', 'STOCK', 'SEK', 1),
    ('SE0009000004', 'EXIT', 'EXIT.ST', 'Avslutad Aktie Test', 'STOCK', 'SEK', 1),
    ('SE0009000005', 'DLST', 'DLST.ST', 'Avnoterad Aktie Test', 'STOCK', 'SEK', 1),
    ('SE0009000006', 'INAF', 'INAF.ST', 'Inaktiv Familj Aktie', 'STOCK', 'SEK', 1),
    (NULL, NULL, NULL, 'minPension Fond Utan ISIN', 'FUND', 'SEK', 1)
");
$gaByName = [];
foreach ($pdo->query('SELECT id, name FROM global_assets')->fetchAll() as $gr) {
    $gaByName[(string) $gr['name']] = (int) $gr['id'];
}
$pdo->exec(sprintf(
    "INSERT INTO family_assets (family_id, global_asset_id, name, asset_type, currency, status, is_active) VALUES
        (1, %d, 'Aktiv Aktie Test', 'STOCK', 'SEK', 'ACTIVE', 1),
        (1, %d, 'Bevakad Aktie Test', 'STOCK', 'SEK', 'WATCHLIST', 1),
        (1, %d, 'Indirekt Aktie Test', 'STOCK', 'SEK', 'INDIRECT_HOLDING', 1),
        (1, %d, 'Avslutad Aktie Test', 'STOCK', 'SEK', 'EXITED', 1),
        (1, %d, 'Avnoterad Aktie Test', 'STOCK', 'SEK', 'DELISTED_FROZEN', 1),
        (99, %d, 'Inaktiv Familj Aktie', 'STOCK', 'SEK', 'ACTIVE', 1),
        (1, %d, 'minPension Fond Utan ISIN', 'FUND', 'SEK', 'ACTIVE', 1)",
    $gaByName['Aktiv Aktie Test'],
    $gaByName['Bevakad Aktie Test'],
    $gaByName['Indirekt Aktie Test'],
    $gaByName['Avslutad Aktie Test'],
    $gaByName['Avnoterad Aktie Test'],
    $gaByName['Inaktiv Familj Aktie'],
    $gaByName['minPension Fond Utan ISIN']
));
// Sätt en känd snapshot-kurs på fonden utan ISIN — den ska lämnas orörd!
$unmappedGid = $gaByName['minPension Fond Utan ISIN'];
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES ({$unmappedGid}, '2026-12-30', '215.500000', 'SEK', 'MINPENSION_SNAPSHOT')");

$requestedUrls = [];
$filterSync = new PriceSyncService($pdo, static function (string $url) use (&$requestedUrls): ?string {
    $requestedUrls[] = $url;
    if (preg_match('/\/chart\/([^?]+)/', $url, $m) === 1) {
        $sym = rawurldecode($m[1]);
        $ts = strtotime('2027-01-01 12:00:00 UTC');
        return json_encode([
            'chart' => [
                'result' => [[
                    'meta'       => ['currency' => 'SEK', 'regularMarketPrice' => 150.0, 'regularMarketTime' => $ts],
                    'timestamp'  => [$ts],
                    'indicators' => ['quote' => [['close' => [150.0]]]],
                ]],
            ],
        ]);
    }
    return null;
});

$filterRes = $filterSync->syncAll(true, '2027-01-01');
$detailsByName = [];
foreach ($filterRes['details'] as $d) {
    $detailsByName[(string) $d['name']] = $d;
}
$joinedUrls = implode("\n", $requestedUrls);

$assert(
    !isset($detailsByName['Avslutad Aktie Test']) && !str_contains($joinedUrls, 'EXIT.ST'),
    'EXITED-tillgång exkluderas ur daglig kurssynk (0 HTTP-anrop)'
);
$assert(
    !isset($detailsByName['Avnoterad Aktie Test']) && !str_contains($joinedUrls, 'DLST.ST'),
    'DELISTED_FROZEN-tillgång exkluderas ur daglig kurssynk (0 HTTP-anrop)'
);
$assert(
    !isset($detailsByName['Inaktiv Familj Aktie']) && !str_contains($joinedUrls, 'INAF.ST'),
    'Inaktiv familjs (is_active=0) tillgång exkluderas ur daglig kurssynk (0 HTTP-anrop)'
);
$assert(
    ($detailsByName['OMX Stockholm PI']['status'] ?? '') === 'SYNCED'
    && ($detailsByName['Aktiv Aktie Test']['status'] ?? '') === 'SYNCED'
    && ($detailsByName['Bevakad Aktie Test']['status'] ?? '') === 'SYNCED'
    && ($detailsByName['Indirekt Aktie Test']['status'] ?? '') === 'SYNCED',
    'OMXSPI, ACTIVE, WATCHLIST och INDIRECT_HOLDING inkluderas och synkas'
);
$assert(
    ($detailsByName['minPension Fond Utan ISIN']['status'] ?? '') === 'UNMAPPED'
    && (int) ($filterRes['assets_unmapped'] ?? 0) >= 1
    && !str_contains($joinedUrls, 'minPension'),
    'ACTIVE-fond utan ISIN/ticker/price_symbol räknas som assets_unmapped (UNMAPPED) utan HTTP-anrop'
);
$assert(
    (string) $pdo->query("SELECT close_price FROM daily_prices WHERE global_asset_id = {$unmappedGid} ORDER BY price_date DESC LIMIT 1")->fetchColumn() === '215.500000',
    'Befintlig MINPENSION_SNAPSHOT-kurs på omappad fond bevaras orörd'
);

// Bekräfta att historisk backfill fortfarande inkluderar EXITED-innehav!
$bfRequestedUrls = [];
$bfSync = new PriceSyncService($pdo, static function (string $url) use (&$bfRequestedUrls): ?string {
    $bfRequestedUrls[] = $url;
    return null;
});
$bfRes = $bfSync->backfillMarketHistoryForFamily(1, '1y', true);
$bfNames = array_map(static fn (array $r): string => (string) $r['name'], $bfRes['details'] ?? []);
$assert(
    in_array('Avslutad Aktie Test', $bfNames, true) && !in_array('Avnoterad Aktie Test', $bfNames, true),
    'Historisk backfill (backfillMarketHistoryForFamily) inkluderar fortfarande EXITED men inte DELISTED_FROZEN'
);

echo "\n=== 5. MindStudioClient & AiUsageLogger/AiUsageService ===\n";
$ms = new MindStudioClient($pdo, static function (string $endpoint, array $payload): array {
    return [
        'success' => true,
        'billingCost' => '$0.025000',
        'result' => ['ok' => true],
        'thread' => [
            'posts' => [
                ['chatMessage' => ['_debugInfo' => ['tokensSent' => 1000, 'tokensReceived' => 250, 'resolvedModelId' => 'gpt-4o-mini']]],
                ['chatMessage' => ['_debugInfo' => ['tokensSent' => 500, 'tokensReceived' => 150, 'resolvedModelId' => 'claude-3-5-sonnet']]],
            ],
        ],
    ];
});
$assert($ms->resolveAppId('report') === 'report-app-id', 'MindStudioClient resolveAppId använder report_app_id');
$assert($ms->resolveAppId('news') === 'news-app-id', 'MindStudioClient resolveAppId använder news_app_id');
$assert($ms->resolveAppId('entity') === 'news-app-id', 'MindStudioClient resolveAppId faller tillbaka entity -> news_app_id');
$assert($ms->resolveAppId('newsletter') === 'news-app-id', 'MindStudioClient resolveAppId faller tillbaka newsletter -> news_app_id');

$wfRes = $ms->runWorkflow(1, null, 'report', 'Main.flow', 'QUARTERLY_REPORT', ['company' => 'Ericsson B', 'note' => 'Konto 9159-123.456-4 och 19850101-1234']);
$assert($wfRes['tokens_in'] === 1500 && $wfRes['tokens_out'] === 400 && $wfRes['model_name'] === 'claude-3-5-sonnet', 'Multi-step _debugInfo summerar tokens (1500/400) och väljer sista modell');

$ms->writeSanitizedDebugLog(
    'report-app-id',
    'Main.flow',
    ['note' => 'Konto 9159-123.456-4 och 19850101-1234'],
    200,
    120,
    0,
    '',
    '{"apiKey":"secret-ms-test-key","note":"19850101-1234"}',
    'secret-ms-test-key'
);
$logPath = MindStudioClient::lastRunLogPath();
$logRaw = is_file($logPath) ? (string) file_get_contents($logPath) : '';
$assert($logRaw !== '' && !str_contains($logRaw, '9159-123.456-4') && !str_contains($logRaw, '19850101-1234') && !str_contains($logRaw, 'secret-ms-test-key'), 'mindstudio_last_run.json är PII-skrubbad och saknar hemliga nycklar');
if (is_file($logPath)) {
    @unlink($logPath);
}

$logger = new AiUsageLogger($pdo);
$logger->log(1, null, 'DAILY_NEWS_SWEEP', 'claude-3-5-sonnet', 500, 100, '0.010000', 1200, 'SUCCESS');
$logger->log(1, null, 'WEEKLY_NEWSLETTER', 'claude-3-5-sonnet', 800, 200, '0.015000', 1800, 'SUCCESS');
$usage = (new AiUsageService($pdo))->getUsageReport($adminCtx, ['months' => 6]);
$hasCronRow = false;
foreach ($usage['by_user'] as $uRow) {
    if (!empty($uRow['is_cron']) && str_contains((string) $uRow['display_name'], 'SYSTEM_CRON')) {
        $hasCronRow = true;
    }
}
$assert($hasCronRow && $usage['kpis']['ytd_calls'] >= 3, 'AiUsageLogger/AiUsageService stödjer nya workflows och user_id=NULL (SYSTEM_CRON)');

// Testa kanonisk mindstudio.workflows.* prioritet & tyst fallback till legacy-toppnycklar
Config::loadArray([
    'mindstudio' => [
        'workflows' => [
            'quarterly_report' => 'canonical_report.flow',
        ],
        'report_workflow' => 'legacy_report.flow',
        'chat_workflow'   => 'legacy_finance_chat.flow',
    ],
]);
$assert(MindStudioClient::resolveWorkflowName('quarterly_report', 'fallback.flow') === 'canonical_report.flow', 'resolveWorkflowName prioriterar mindstudio.workflows.* före legacy-toppnyckel');
$assert(MindStudioClient::resolveWorkflowName('finance_chat', 'fallback.flow') === 'legacy_finance_chat.flow', 'resolveWorkflowName faller tyst tillbaka på legacy-toppnyckel chat_workflow');

echo "\n=== 6. Statisk kontroll av Response::ok()-signatur i public/api/ ===\n";
$badResponseCalls = [];
$apiDir = dirname(__DIR__) . '/public/api';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($apiDir));
foreach ($it as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
        continue;
    }
    $tokens = token_get_all((string) file_get_contents($file->getPathname()));
    $n = count($tokens);
    for ($i = 0; $i < $n - 4; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || $tokens[$i][1] !== 'Response') {
            continue;
        }
        if (!is_array($tokens[$i + 1]) || $tokens[$i + 1][0] !== T_DOUBLE_COLON) {
            continue;
        }
        if (!is_array($tokens[$i + 2]) || $tokens[$i + 2][0] !== T_STRING || $tokens[$i + 2][1] !== 'ok') {
            continue;
        }
        $line = $tokens[$i][2];
        $j = $i + 3;
        while ($j < $n && $tokens[$j] !== '(') {
            $j++;
        }
        $depth = 0;
        $args = [''];
        $argIdx = 0;
        for ($k = $j + 1; $k < $n; $k++) {
            $t = $tokens[$k];
            $text = is_array($t) ? $t[1] : $t;
            if ($text === '(' || $text === '[') {
                $depth++;
                $args[$argIdx] .= $text;
            } elseif ($text === ')' || $text === ']') {
                if ($depth === 0 && $text === ')') {
                    break;
                }
                $depth--;
                $args[$argIdx] .= $text;
            } elseif ($text === ',' && $depth === 0) {
                $argIdx++;
                $args[$argIdx] = '';
            } else {
                $args[$argIdx] .= $text;
            }
        }
        $arg2 = isset($args[1]) ? trim($args[1]) : '';
        if ($arg2 !== '' && preg_match('/^\d+$/', $arg2) === 1) {
            $badResponseCalls[] = $file->getPathname() . ':' . $line . ' (arg2=' . $arg2 . ')';
        }
    }
}
$assert(
    $badResponseCalls === [],
    'Inga Response::ok(..., <int>) med heltal som $meta i public/api/'
        . ($badResponseCalls !== [] ? ' — hittade: ' . implode(', ', $badResponseCalls) : '')
);

echo "\n=== 7. Redigerbart ISIN i AssetRegistryService (validering, krock & pensionsägare) ===\n";
$isinTestReg = new AssetRegistryService($pdo);
$isinAsset = $isinTestReg->createAsset($adminCtx, [
    'name'       => 'Testfond Utan ISIN',
    'status'     => 'ACTIVE',
    'asset_type' => 'FUND',
    'currency'   => 'SEK',
]);
$isinAssetId = (int) $isinAsset['id'];
$isinAssetGid = (int) ($isinAsset['global_asset_id'] ?? 0);
$assert(
    $isinAsset['isin'] === null && $isinAssetGid > 0
        && $pdo->query("SELECT isin FROM global_assets WHERE id = {$isinAssetGid}")->fetchColumn() === null,
    'Ny fond utan ISIN skapas med isin=NULL i både family_assets och global_assets'
);

$isinUpdated = $isinTestReg->updateAsset($adminCtx, $isinAssetId, ['isin' => ' se0000123456 ']);
$gIsinAfter = $pdo->query("SELECT isin FROM global_assets WHERE id = {$isinAssetGid}")->fetchColumn();
$assert(
    $isinUpdated['isin'] === 'SE0000123456' && $gIsinAfter === 'SE0000123456',
    'updateAsset() normaliserar och sparar giltigt ISIN i både family_assets och global_assets'
);

$badIsin1 = false;
try {
    $isinTestReg->updateAsset($adminCtx, $isinAssetId, ['isin' => 'BAD123']);
} catch (InvalidArgumentException) {
    $badIsin1 = true;
}
$badIsin2 = false;
try {
    $isinTestReg->updateAsset($adminCtx, $isinAssetId, ['isin' => 'SE000012345X']);
} catch (InvalidArgumentException) {
    $badIsin2 = true;
}
$assert($badIsin1 && $badIsin2, 'Ogiltigt ISIN-format (kort eller bokstav som kontrollsiffra) avvisas med InvalidArgumentException');

$dupIsinErr = '';
try {
    $isinTestReg->updateAsset($adminCtx, $isinAssetId, ['isin' => 'SE0000108656']);
} catch (DomainException $e) {
    $dupIsinErr = $e->getMessage();
}
$assert(
    str_starts_with($dupIsinErr, 'CONFLICT_ISIN:') && str_contains($dupIsinErr, 'Ericsson'),
    'Dubblett-ISIN avvisas rent med CONFLICT_ISIN och namnet på krockande tillgång'
);

// Dubblett enbart i global_assets (ej i family_assets)
$pdo->exec("INSERT INTO global_assets (isin, ticker, name, asset_type, currency) VALUES ('SE0000888881', 'GLOB', 'Globalt Bolag AB', 'STOCK', 'SEK')");
$globDupErr = '';
try {
    $isinTestReg->updateAsset($adminCtx, $isinAssetId, ['isin' => 'SE0000888881']);
} catch (DomainException $e) {
    $globDupErr = $e->getMessage();
}
$assert(
    str_starts_with($globDupErr, 'CONFLICT_ISIN:') && str_contains($globDupErr, 'Globalt Bolag AB'),
    'Krock mot global_assets.UNIQUE(isin) fångas före UPDATE med CONFLICT_ISIN och bolagsnamn'
);

$isinCleared = $isinTestReg->updateAsset($adminCtx, $isinAssetId, ['isin' => '   ']);
$gIsinCleared = $pdo->query("SELECT isin FROM global_assets WHERE id = {$isinAssetGid}")->fetchColumn();
$assert(
    $isinCleared['isin'] === null && $gIsinCleared === null,
    'Tomt ISIN rensar fältet till NULL i både family_assets och global_assets'
);

// Test: FAMILY_MEMBER som äger PENSION-konto med innehavet får redigera ISIN; annan medlem nekas
$pdo->exec("INSERT INTO accounts (family_id, account_category, institution, display_name, account_number_masked, opening_balance_sek, owner_user_id, is_private) VALUES (1, 'PENSION', 'SEB', 'Tjänstepension Medlem', '****-9', '50000.00', 2, 0)");
$pensionAccId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO position_snapshots (family_id, account_id, family_asset_id, snapshot_date, quantity, market_value_sek) VALUES (1, {$pensionAccId}, {$isinAssetId}, '2026-12-30', '10.000000', '1500.00')");
$pdo->exec("INSERT INTO users (email, display_name) VALUES ('other@test.se', 'Annan Medlem')");
$otherMemberId = (int) $pdo->lastInsertId();
$otherMemberCtx = new TenantContext($otherMemberId, 'other@test.se', 'Annan Medlem', false, 1, 'Testfamilj A', 'FAMILY_MEMBER', 120, 'csrf4');

$ownerUpd = $isinTestReg->updateAsset($memberCtx, $isinAssetId, ['isin' => 'SE0000777772']);
$assert($ownerUpd['isin'] === 'SE0000777772', 'FAMILY_MEMBER som äger PENSION-kontot får uppdatera fondens ISIN');

$ownerStatusBlocked = false;
try {
    $isinTestReg->updateAsset($memberCtx, $isinAssetId, ['status' => 'EXITED']);
} catch (DomainException $e) {
    $ownerStatusBlocked = str_starts_with($e->getMessage(), 'FORBIDDEN_STATUS_CHANGE:');
}
$assert($ownerStatusBlocked, 'FAMILY_MEMBER som äger PENSION-kontot nekas att ändra status');

$nonOwnerBlocked = false;
try {
    $isinTestReg->updateAsset($otherMemberCtx, $isinAssetId, ['isin' => 'SE0000666663']);
} catch (RuntimeException $e) {
    $nonOwnerBlocked = str_starts_with($e->getMessage(), 'NOT_FOUND:');
} catch (DomainException $e) {
    $nonOwnerBlocked = str_starts_with($e->getMessage(), 'FORBIDDEN_');
}
$assert($nonOwnerBlocked, 'Annan FAMILY_MEMBER som inte äger PENSION-kontot nekas (NOT_FOUND/FORBIDDEN) att redigera ISIN');

echo "\n=== 8. Automatisk ISIN-backfill för fonder (Yahoo Search + Avanza Fond-API) ===\n";
$fundBase = new DateTimeImmutable('2026-11-01 12:00:00 UTC');

// 8a. FUND med enbart ISIN -> Yahoo Search (prioritera MUTUALFUND 0P...ST) -> 25 historiska kurser + RSI(14)
$pdo->exec("INSERT INTO global_assets (isin, ticker, yahoo_symbol, name, asset_type, currency, is_active) VALUES ('SE0000991122', NULL, NULL, 'Skandia Global Fond Test', 'FUND', 'SEK', 1)");
$yFundGid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO family_assets (family_id, global_asset_id, isin, ticker, name, asset_type, currency, status, is_active, price_symbol) VALUES (1, {$yFundGid}, 'SE0000991122', NULL, 'Skandia Global Fond Test', 'FUND', 'SEK', 'ACTIVE', 1, NULL)");
$yFundFaId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO position_snapshots (family_id, account_id, family_asset_id, snapshot_date, quantity, market_value_sek) VALUES (1, {$pensionAccId}, {$yFundFaId}, '2026-12-30', '20.000000', '4000.00')");

$yTimestamps = [];
$yCloses = [];
for ($i = 0; $i < 25; $i++) {
    $yTimestamps[] = $fundBase->modify("+{$i} days")->getTimestamp();
    $yCloses[] = round(100.0 + $i * 0.8 + (($i % 3 === 0) ? -0.3 : 0.2), 4);
}
$ySearchHit = json_encode([
    'quotes' => [
        ['symbol' => 'WRONG.ST', 'quoteType' => 'EQUITY', 'currency' => 'SEK', 'isYahooFinance' => true],
        ['symbol' => '0P00009NT9.ST', 'quoteType' => 'MUTUALFUND', 'currency' => 'SEK', 'isYahooFinance' => true],
    ],
]);
$yChartHit = json_encode([
    'chart' => [
        'result' => [[
            'meta'       => ['currency' => 'SEK'],
            'timestamp'  => $yTimestamps,
            'indicators' => ['quote' => [['close' => $yCloses]]],
        ]],
    ],
]);

// 8b. FUND med enbart ISIN där Yahoo saknar träff -> Avanza Fond-API fallback (procentserie -> bcmath NAV)
$pdo->exec("INSERT INTO global_assets (isin, ticker, yahoo_symbol, name, asset_type, currency, is_active) VALUES ('SE0000993344', NULL, NULL, 'AMF Aktiefond Sverige Test', 'FUND', 'SEK', 1)");
$aFundGid = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO family_assets (family_id, global_asset_id, isin, ticker, name, asset_type, currency, status, is_active, price_symbol) VALUES (1, {$aFundGid}, 'SE0000993344', NULL, 'AMF Aktiefond Sverige Test', 'FUND', 'SEK', 'ACTIVE', 1, NULL)");
$aFundFaId = (int) $pdo->lastInsertId();

$avzSerie = [];
for ($i = 0; $i < 22; $i++) {
    $tsMs = $fundBase->modify("+{$i} days")->getTimestamp() * 1000;
    if ($i === 0) {
        $y = 0.0;
    } elseif ($i === 3) {
        $y = -1.5;
    } elseif ($i === 21) {
        $y = 10.0;
    } else {
        $y = round(($i / 21.0) * 10.0, 4);
    }
    $avzSerie[] = ['x' => $tsMs, 'y' => $y];
}
$avzSerie[] = ['x' => $fundBase->modify('+22 days')->getTimestamp() * 1000, 'y' => null];

$fundSyncMock = new PriceSyncService($pdo, static function (string $url) use ($ySearchHit, $yChartHit, $avzSerie): ?string {
    if (str_contains($url, 'query1.finance.yahoo.com/v1/finance/search') && str_contains($url, 'SE0000991122')) {
        return $ySearchHit;
    }
    if (str_contains($url, 'query1.finance.yahoo.com/v8/finance/chart/0P00009NT9.ST')) {
        return $yChartHit;
    }
    if (str_contains($url, 'query1.finance.yahoo.com/v1/finance/search') && str_contains($url, 'SE0000993344')) {
        return json_encode(['quotes' => []]);
    }
    if (str_contains($url, 'avanza.se/_api/search/global-search') && str_contains($url, 'SE0000993344')) {
        return json_encode([
            'resultGroups' => [[
                'instrumentType' => 'FUND',
                'hits' => [['orderBookId' => '41567', 'isin' => 'SE0000993344', 'name' => 'AMF Aktiefond Sverige Test']],
            ]],
        ]);
    }
    if (str_contains($url, 'avanza.se/_api/fund-guide/guide/41567')) {
        return json_encode(['nav' => 220.00, 'currency' => 'SEK', 'navLastUpdated' => '2026-11-22']);
    }
    if (str_contains($url, 'avanza.se/_api/fund-guide/chart/41567/one_year')) {
        return json_encode(['currency' => 'SEK', 'dataSerie' => $avzSerie]);
    }
    return null;
});

$bfRes = $fundSyncMock->backfillMarketHistoryForFamily(1, '1y', true);
$yCachedGa = $pdo->query("SELECT yahoo_symbol FROM global_assets WHERE id = {$yFundGid}")->fetchColumn();
$yCachedFa = $pdo->query("SELECT price_symbol FROM family_assets WHERE id = {$yFundFaId}")->fetchColumn();
$yDays = (int) $pdo->query("SELECT COUNT(*) FROM daily_prices WHERE global_asset_id = {$yFundGid} AND source = 'YAHOO' AND (close_price + 0) > 0")->fetchColumn();
$yLastInd = $pdo->query("SELECT rsi_14, change_1v_pct FROM daily_prices WHERE global_asset_id = {$yFundGid} ORDER BY price_date DESC LIMIT 1")->fetch();

$assert(
    $yCachedGa === '0P00009NT9.ST' && $yCachedFa === '0P00009NT9.ST',
    'Yahoo Search prioriterade MUTUALFUND (0P00009NT9.ST) och cachade symbolen i global_assets och family_assets'
);
$assert($yDays >= 20, "backfillMarketHistoryForFamily inkluderade pensionsfond med enbart ISIN och sparade {$yDays} Yahoo-kurser");
$assert(
    is_array($yLastInd) && $yLastInd['rsi_14'] !== null && $yLastInd['change_1v_pct'] !== null,
    'Wilder RSI(14) och 1V % beräknades deterministiskt för Yahoo-backfillad fond'
);

$aCachedGa = $pdo->query("SELECT yahoo_symbol FROM global_assets WHERE id = {$aFundGid}")->fetchColumn();
$aCachedFa = $pdo->query("SELECT price_symbol FROM family_assets WHERE id = {$aFundFaId}")->fetchColumn();
$aRows = $pdo->query("SELECT price_date, close_price, source, rsi_14 FROM daily_prices WHERE global_asset_id = {$aFundGid} ORDER BY price_date ASC")->fetchAll();
$aCount = count($aRows);
$aMinPrice = $aCount > 0 ? min(array_map(static fn (array $r): float => (float) $r['close_price'], $aRows)) : 0.0;
$aFirstPrice = $aCount > 0 ? (string) $aRows[0]['close_price'] : '0';
$aLastPrice = $aCount > 0 ? (string) $aRows[$aCount - 1]['close_price'] : '0';
$aLastRsi = $aCount > 0 ? $aRows[$aCount - 1]['rsi_14'] : null;

$assert(
    $aCachedGa === 'AVANZA_FUND:41567' && $aCachedFa === 'AVANZA_FUND:41567',
    'Avanza Fond-API fallback cachade AVANZA_FUND:41567 när Yahoo saknade träff'
);
$assert(
    $aCount === 22 && $aMinPrice > 0.0 && $aRows[0]['source'] === 'AVANZA_FUND',
    "Avanza Fond-API sparade {$aCount} giltiga NAV-kurser (source='AVANZA_FUND', samtliga > 0, skippade null)"
);
$assert(
    \MinEkonomi\Core\DecimalMath::compare($aFirstPrice, '200.000000', 6) === 0
        && \MinEkonomi\Core\DecimalMath::compare($aLastPrice, '220.000000', 6) === 0
        && $aLastRsi !== null,
    'Avanza procentserie ankrades exakt i DecimalMath (200.00 -> 220.00 SEK) och RSI(14) beräknades'
);

// 8c. Felscenario: trasig/saknad HTTP-respons får aldrig skriva 0.00
$brokenSync = new PriceSyncService($pdo, static fn (string $url): ?string => null);
$brokenSync->syncAll(true, '2026-12-31');
$aAfterFail = (string) $pdo->query("SELECT close_price FROM daily_prices WHERE global_asset_id = {$aFundGid} AND price_date = '2026-12-31'")->fetchColumn();
$assert(
    \MinEkonomi\Core\DecimalMath::compare($aAfterFail, '220.000000', 6) === 0,
    'Misslyckad Avanza Fond-API-synk skriver aldrig 0.00 utan behåller senaste kända NAV (220.000000)'
);

echo "\n====================================\n";
echo "RESULTAT: {$passed} OK, {$failed} FAIL\n";
echo "====================================\n";
exit($failed > 0 ? 1 : 0);
