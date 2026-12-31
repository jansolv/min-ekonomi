#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Verifieringsskript för historisk backfill av portföljsnapshots & kurshistorik (v2.9.0):
 *  1. PriceSyncService: history_range ('1y'/'3y'/'3mo'), preserveExisting för daily_prices & fx_rates,
 *     backfillFxHistory och backfillMarketHistoryForFamily.
 *  2. SnapshotBackfillService: 30-dagars uppspelning över helger med köp, utdelning (antal oförändrat),
 *     USD-tillgång + FX-kurser, DELISTED_FROZEN (= 0.00 SEK), privat PENSION (exkl. ur account_id IS NULL),
 *     samt +50 000 kr insättning mitt i perioden (0.00 % falsk spik i twr_index & Index = 100).
 *  3. Idempotens: andra körningen skapar 0 dubbletter och ger exakt identiska twr_index-värden.
 *
 * Körs via CLI: php -d extension=pdo_sqlite tests/verify_snapshot_backfill.php
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

define('MIN_EKONOMI_SKIP_ENV_LOAD', true);
require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use MinEkonomi\Services\Investments\PriceSyncService;
use MinEkonomi\Services\Investments\SnapshotBackfillService;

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
    fwrite(STDERR, "[FAIL] PDO SQLite-drivrutin krävs för verify_snapshot_backfill.php\n");
    exit(1);
}

Config::loadArray([
    'app' => ['timezone' => 'Europe/Stockholm'],
    'market_data' => [
        'enable_yahoo_fallback' => true,
        'enable_ft_fallback'    => false,
    ],
]);

$pdo = createInMemoryBackfillDb();
Database::setConnection($pdo);

// ---------------------------------------------------------------------------
// 1. PriceSyncService: history_range ('1y'/'3y'), FX-backfill & preserveExisting
// ---------------------------------------------------------------------------
$assert(PriceSyncService::normalizeHistoryRange('1Y') === '1y', 'normalizeHistoryRange(1Y) -> 1y');
$assert(PriceSyncService::normalizeHistoryRange('3yr') === '3y', 'normalizeHistoryRange(3yr) -> 3y');
$assert(PriceSyncService::normalizeHistoryRange('90d') === '3mo', 'normalizeHistoryRange(90d) -> 3mo');
$assert(PriceSyncService::normalizeHistoryRange(null) === '1y', 'normalizeHistoryRange(null) -> 1y');

// Seed global_assets: OMXSPI (1), Svensk Aktie (2), US Aktie (3)
$pdo->exec("INSERT INTO global_assets (id, isin, ticker, yahoo_symbol, name, asset_type, currency, is_active) VALUES
    (1, 'SE0000744195', 'OMXSPI', '^OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK', 1),
    (2, 'SE0000108656', 'ERIC-B', 'ERIC-B.ST', 'Ericsson B', 'STOCK', 'SEK', 1),
    (3, 'US0378331005', 'AAPL', 'AAPL', 'Apple Inc', 'STOCK', 'USD', 1)");

// Befintlig färsk YAHOO-kurs (ska INTE skrivas över när preserveExisting = true)
// och en FALLBACK_LAST_KNOWN-kurs (SKA skrivas över av riktig historik)
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES
    (2, '2026-10-05', '105.000000', 'SEK', 'YAHOO'),
    (2, '2026-10-02', '99.000000', 'SEK', 'FALLBACK_LAST_KNOWN')");
$pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate, source) VALUES
    ('USD', 'SEK', '2026-10-05', '10.250000', 'YAHOO_FX'),
    ('USD', 'SEK', '2026-10-02', '9.500000', 'FALLBACK_PREVIOUS')");

$capturedUrls = [];
$tsOct01 = strtotime('2026-10-01 16:00:00 UTC');
$tsOct02 = strtotime('2026-10-02 16:00:00 UTC');
$tsOct05 = strtotime('2026-10-05 16:00:00 UTC');

$mockHttp = static function (string $url) use (&$capturedUrls, $tsOct01, $tsOct02, $tsOct05): ?string {
    $capturedUrls[] = $url;
    $decodedUrl = rawurldecode($url);
    if (str_contains($decodedUrl, 'USDSEK=X')) {
        return json_encode([
            'chart' => [
                'result' => [[
                    'meta' => ['currency' => 'SEK'],
                    'timestamp' => [$tsOct01, $tsOct02, $tsOct05],
                    'indicators' => ['quote' => [['close' => [10.00, 10.10, 99.99]]]],
                ]],
            ],
        ]);
    }
    if (str_contains($url, 'ERIC-B.ST')) {
        return json_encode([
            'chart' => [
                'result' => [[
                    'meta' => ['currency' => 'SEK'],
                    'timestamp' => [$tsOct01, $tsOct02, $tsOct05],
                    'indicators' => ['quote' => [['close' => [100.00, 101.00, 888.88]]]],
                ]],
            ],
        ]);
    }
    return json_encode(['chart' => ['result' => []]]);
};

$priceSync = new PriceSyncService($pdo, $mockHttp);
$writtenAsset = $priceSync->backfillHistoryForAsset(2, 'ERIC-B.ST', 'SEK', '1y', true);
$writtenFx = $priceSync->backfillFxHistory('USD', '1y', true);

$assert(
    count(array_filter($capturedUrls, static fn (string $u): bool => str_contains($u, 'ERIC-B.ST?interval=1d&range=1y'))) === 1,
    'Yahoo asset backfill URL contains range=1y'
);
$assert(
    count(array_filter($capturedUrls, static fn (string $u): bool => str_contains(rawurldecode($u), 'USDSEK=X?interval=1d&range=1y'))) === 1,
    'Yahoo FX backfill URL contains range=1y'
);
$assert($writtenAsset === 2, 'Asset backfill inserted 1 missing + replaced 1 fallback, skipped 1 real YAHOO price (got ' . $writtenAsset . ')');
$assert($writtenFx === 2, 'FX backfill inserted 1 missing + replaced 1 fallback, skipped 1 real YAHOO_FX rate (got ' . $writtenFx . ')');

$oct05Price = (string) $pdo->query("SELECT close_price FROM daily_prices WHERE global_asset_id = 2 AND price_date = '2026-10-05'")->fetchColumn();
$oct02Price = (string) $pdo->query("SELECT close_price FROM daily_prices WHERE global_asset_id = 2 AND price_date = '2026-10-02'")->fetchColumn();
$oct05Fx = (string) $pdo->query("SELECT rate FROM fx_rates WHERE base_currency = 'USD' AND rate_date = '2026-10-05'")->fetchColumn();
$oct02Fx = (string) $pdo->query("SELECT rate FROM fx_rates WHERE base_currency = 'USD' AND rate_date = '2026-10-02'")->fetchColumn();

$assert(DecimalMath::compare($oct05Price, '105.000000', 6) === 0, 'Existing YAHOO price preserved on 2026-10-05');
$assert(DecimalMath::compare($oct02Price, '101.000000', 6) === 0, 'FALLBACK_LAST_KNOWN price replaced on 2026-10-02');
$assert(DecimalMath::compare($oct05Fx, '10.250000', 6) === 0, 'Existing YAHOO_FX rate preserved on 2026-10-05');
$assert(DecimalMath::compare($oct02Fx, '10.100000', 6) === 0, 'FALLBACK_PREVIOUS FX rate replaced on 2026-10-02');

// Avanza 3y URL check
$capturedUrls = [];
$mockAvanza = static function (string $url) use (&$capturedUrls): ?string {
    $capturedUrls[] = $url;
    return json_encode(['ohlc' => []]);
};
(new PriceSyncService($pdo, $mockAvanza))->backfillHistoryForAsset(2, 'AVANZA:12345', 'SEK', '3y', true);
$assert(
    count(array_filter($capturedUrls, static fn (string $u): bool => str_contains($u, 'timePeriod=three_years'))) === 1,
    'Avanza asset backfill URL contains timePeriod=three_years'
);

// ---------------------------------------------------------------------------
// 2. SnapshotBackfillService: 30-dagars uppspelning inkl. helg, FX, utdelning,
//    DELISTED_FROZEN, privat PENSION och +50 000 kr insättning mitt i perioden
// ---------------------------------------------------------------------------
$pdo->exec('DELETE FROM daily_prices');
$pdo->exec('DELETE FROM fx_rates');

$pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Backfillfamiljen')");
$pdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@test.se')");
$pdo->exec("INSERT INTO family_members (family_id, user_id, role) VALUES (1, 1, 'FAMILY_ADMIN')");

// Konto 10 = ISK (INVESTMENT), Konto 20 = Privat Pension (PENSION)
$pdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, owner_user_id, is_active) VALUES
    (10, 1, 'INVESTMENT', 'Avanza', 'Familjens ISK', '****1010', 1, 1),
    (20, 1, 'PENSION', 'Avanza', 'Privat Pension', '****2020', 1, 1)");

// Tillgångar:
// 101 = Svensk aktie (ACTIVE)
// 102 = US aktie (ACTIVE, USD)
// 103 = Konkursbolag (DELISTED_FROZEN -> 0.00 SEK!)
$pdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, is_active, status) VALUES
    (101, 1, 2, NULL, 'SE0000108656', 'ERIC-B', 'Ericsson B', 'STOCK', 'SEK', 1, 'ACTIVE'),
    (102, 1, 3, NULL, 'US0378331005', 'AAPL', 'Apple Inc', 'STOCK', 'USD', 1, 'ACTIVE'),
    (103, 1, NULL, NULL, 'SE0009999999', 'BROKE', 'Konkursbolag AB', 'STOCK', 'SEK', 1, 'DELISTED_FROZEN')");

// 30-dagars fönster: 2026-10-01 (tors) -> 2026-10-30 (fre)
// Kurser enbart på vardagar (helgerna lör/sön saknar rader för att verifiera framåt-pekare)
$insPrice = $pdo->prepare('INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES (?, ?, ?, ?, ?)');
$insFx = $pdo->prepare('INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate, source) VALUES (?, ?, ?, ?, ?)');

$cur = new DateTimeImmutable('2026-10-01');
$end = new DateTimeImmutable('2026-10-30');
while ($cur <= $end) {
    $dow = (int) $cur->format('N');
    if ($dow <= 5) { // Mån-Fre
        $dt = $cur->format('Y-m-d');
        // Håll kursen helt platt 100.00 t.o.m. 2026-10-16 för att isolera +50 000 kr-insättningen på 2026-10-15!
        $ericPrice = $dt <= '2026-10-16' ? '100.000000' : '110.000000';
        $usdFx = $dt <= '2026-10-16' ? '10.000000' : '10.500000';
        $omxPrice = $dt <= '2026-10-16' ? '1000.000000' : '1050.000000';
        $insPrice->execute([1, $dt, $omxPrice, 'SEK', 'YAHOO']);
        $insPrice->execute([2, $dt, $ericPrice, 'SEK', 'YAHOO']);
        $insPrice->execute([3, $dt, '10.000000', 'USD', 'YAHOO']);
        $insFx->execute(['USD', 'SEK', $dt, $usdFx, 'YAHOO_FX']);
    }
    $cur = $cur->modify('+1 day');
}

// Transaktioner:
$insTx = $pdo->prepare(
    'INSERT INTO investment_transactions
        (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code,
         quantity, price_native, amount_sek, fee_sek, tax_sek, fx_rate, currency, intra_day_seq, row_hash, is_quarantined)
     VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
);

// 2026-10-01: ISK insättning +10 000, köp 100 ERIC-B @ 100 = -10 000
$insTx->execute([10, null, '2026-10-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '10000.00', '0', '0', '1', 'SEK', 1, 'h1']);
$insTx->execute([10, 101, '2026-10-01', 'Köp', 'BUY', '100', '100', '-10000.00', '0', '0', '1', 'SEK', 2, 'h2']);
// 2026-10-01: Privat Pension insättning +5 000, köp 50 ERIC-B @ 100 = -5 000 (SKA EXKLUDERAS ur family total!)
$insTx->execute([20, null, '2026-10-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '5000.00', '0', '0', '1', 'SEK', 1, 'h3']);
$insTx->execute([20, 101, '2026-10-01', 'Köp', 'BUY', '50', '100', '-5000.00', '0', '0', '1', 'SEK', 2, 'h4']);
// 2026-10-05: ISK insättning +1 000, köp 10 AAPL @ 10 USD (FX 10) = -1 000 SEK
$insTx->execute([10, null, '2026-10-05', 'Insättning', 'CASH_DEPOSIT', '0', null, '1000.00', '0', '0', '1', 'SEK', 1, 'h5']);
$insTx->execute([10, 102, '2026-10-05', 'Köp', 'BUY', '10', '10', '-1000.00', '0', '0', '10', 'USD', 2, 'h6']);
// 2026-10-08: Utdelning +500 kr på ERIC-B (med quantity = 100 som Avanza anger — får INTE öka antal andelar!)
$insTx->execute([10, 101, '2026-10-08', 'Utdelning', 'DIVIDEND', '100', '5', '500.00', '0', '0', '1', 'SEK', 1, 'h7']);
// 2026-10-12: Köp 50 DELISTED_FROZEN @ 20 = -1 000 kr + insättning +1 000 kr (marknadsvärde ska alltid bli 0.00 SEK)
$insTx->execute([10, null, '2026-10-12', 'Insättning', 'CASH_DEPOSIT', '0', null, '1000.00', '0', '0', '1', 'SEK', 1, 'h8']);
$insTx->execute([10, 103, '2026-10-12', 'Köp', 'BUY', '50', '20', '-1000.00', '0', '0', '1', 'SEK', 2, 'h9']);
// 2026-10-15: STOR insättning +50 000 kr mitt i perioden (får INTE ge falsk spik i twr_index!)
$insTx->execute([10, null, '2026-10-15', 'Insättning', 'CASH_DEPOSIT', '0', null, '50000.00', '0', '0', '1', 'SEK', 1, 'h10']);

$service = new SnapshotBackfillService($pdo);
$res1 = $service->backfillForFamily(1, '2026-10-01', '2026-10-30', '3M');

$assert($res1['days_processed'] === 30, 'Backfill processed exactly 30 calendar days');
$assert($res1['snapshots_inserted'] === 90, 'Backfill inserted 30 days x (ISK + Pension + ALL) = 90 rows');
$assert($res1['snapshots_updated'] === 0, 'First run had 0 updates');
$assert($res1['duplicates_removed'] === 0, 'First run had 0 duplicate removals');

$getAllSnap = static function (string $date) use ($pdo): array {
    $st = $pdo->prepare('SELECT * FROM investment_performance_snapshots WHERE family_id = 1 AND account_id IS NULL AND snapshot_date = ?');
    $st->execute([$date]);
    return $st->fetch() ?: [];
};
$getAccSnap = static function (int $aid, string $date) use ($pdo): array {
    $st = $pdo->prepare('SELECT * FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = ? AND snapshot_date = ?');
    $st->execute([$aid, $date]);
    return $st->fetch() ?: [];
};

// Dag 1: Familjetotal = 10 000 (exkl. Pension 5 000!)
$s01 = $getAllSnap('2026-10-01');
$p01 = $getAccSnap(20, '2026-10-01');
$assert(DecimalMath::compare((string) $s01['total_market_value_sek'], '10000.00', 2) === 0, 'Family total excludes PENSION on 2026-10-01 (10000.00 SEK)');
$assert(DecimalMath::compare((string) $p01['total_market_value_sek'], '5000.00', 2) === 0, 'PENSION account has its own snapshot (5000.00 SEK)');

// Helg (2026-10-03 lördag, 2026-10-04 söndag): ingen kursrad, ska behålla fredagens 10 000 kr!
$sSat = $getAllSnap('2026-10-03');
$assert(DecimalMath::compare((string) $sSat['total_market_value_sek'], '10000.00', 2) === 0, 'Weekend Saturday retains Friday price (10000.00 SEK)');

// Dag 2026-10-05: USD-tillgång tillagd (100*100 + 10*10*10 = 11 000)
$s05 = $getAllSnap('2026-10-05');
$assert(DecimalMath::compare((string) $s05['total_market_value_sek'], '11000.00', 2) === 0, 'USD asset valued with FX on 2026-10-05 (11000.00 SEK)');

// Dag 2026-10-12: DELISTED_FROZEN köpt för 1 000 kr men ska bidra med 0.00 kr i marknadsvärde -> fortfarande 11 000 kr
$s12 = $getAllSnap('2026-10-12');
$assert(DecimalMath::compare((string) $s12['total_market_value_sek'], '11000.00', 2) === 0, 'DELISTED_FROZEN contributes 0.00 SEK market value on 2026-10-12');

// Dag 2026-10-14 vs 2026-10-15: +50 000 kr insättning får INTE ge falsk spik i twr_index!
$s14 = $getAllSnap('2026-10-14');
$s15 = $getAllSnap('2026-10-15');
$assert(
    DecimalMath::compare((string) $s14['twr_index'], (string) $s15['twr_index'], 4) === 0,
    '+50 000 kr mid-period deposit produces 0.00% fake spike in twr_index (' . $s14['twr_index'] . ' -> ' . $s15['twr_index'] . ')'
);

// Dag 2026-10-30: ERIC-B = 100 * 110 = 11 000 (inte 200*110 efter utdelning!), AAPL = 10 * 10 * 10.50 = 1 050, DELISTED = 0 -> 12 050 kr
$s30 = $getAllSnap('2026-10-30');
$assert(
    DecimalMath::compare((string) $s30['total_market_value_sek'], '12050.00', 2) === 0,
    'End market value verifies dividend did not alter qty, FX updated to 10.50, DELISTED_FROZEN = 0.00 (12050.00 SEK)'
);
$assert(
    DecimalMath::compare((string) $s30['net_deposits_sek'], '62000.00', 2) === 0,
    'Family net_deposits_sek excludes PENSION deposit (62000.00 SEK)'
);

// Verifiera PortfolioOverviewService (Index = 100)
$overview = (new PortfolioOverviewService($pdo))->getOverview(
    familyId: 1,
    accountId: null,
    includeExited: false,
    statusFilter: null,
    userId: 1,
    pensionMode: 'exclude',
    period: 'ALL'
);
$ps = $overview['performance_series'];
$assert(count($ps['labels']) === 30, 'PortfolioOverviewService returns all 30 rebased points');
$assert($ps['portfolio_pct'][0] === 0.0, 'Portfolio pct series starts at exactly 0.00 %');
$assert($ps['omxspi_pct'][0] === 0.0, 'OMXSPI pct series starts at exactly 0.00 %');
$assert(abs($ps['portfolio_index'][0] - 100.0) < 0.001, 'Portfolio backward-compat series starts at exactly Index = 100.00');
$assert(abs($ps['omxspi_index'][0] - 100.0) < 0.001, 'OMXSPI backward-compat series starts at exactly Index = 100.00');
$pct14 = $ps['portfolio_pct'][13]; // 2026-10-14
$pct15 = $ps['portfolio_pct'][14]; // 2026-10-15 (+50 000 kr deposit)
$assert(abs($pct14 - $pct15) < 0.01, 'Portfolio pct series shows 0.00% fake spike on +50 000 kr deposit day (' . $pct14 . ' % vs ' . $pct15 . ' %)');
$lastIdx = count($ps['labels']) - 1;
$assert(
    abs((float) $ps['portfolio_return_pct'] - $ps['portfolio_pct'][$lastIdx]) < 0.001
    && abs((float) $ps['omxspi_return_pct'] - $ps['omxspi_pct'][$lastIdx]) < 0.001,
    'Summary return_pct matches final curve endpoints exactly'
);

// Statiska kontroller av 0 %-graf i investments.js & styles.css
$invJsSrc = (string) file_get_contents(dirname(__DIR__) . '/public/assets/investments.js');
$stylesSrc = (string) file_get_contents(dirname(__DIR__) . '/public/assets/styles.css');
$assert(
    !str_contains($invJsSrc, '(Index = 100)') && !str_contains($invJsSrc, 'Basdatum 100:'),
    'investments.js removed legacy (Index = 100) and Basdatum 100 labels'
);
$assert(
    str_contains($invJsSrc, 'Omindexerad till 0,0 % vid startdatum')
    && str_contains($invJsSrc, 'y: 0')
    && str_contains($invJsSrc, 'formatSignedChartPct(v, yDecimals)')
    && str_contains($invJsSrc, 'formatSignedChartPct(v, 2)')
    && str_contains($stylesSrc, '.apexcharts-tooltip'),
    'investments.js & styles.css include 0% subtitle, y=0 dashed line, % Y-axis, 2-dec tooltip, and tabular-nums'
);

// ---------------------------------------------------------------------------
// 3. Idempotens: andra körningen skapar 0 dubbletter & identiska värden
// ---------------------------------------------------------------------------
$twrBefore = (string) $s30['twr_index'];
$countBefore = (int) $pdo->query('SELECT COUNT(*) FROM investment_performance_snapshots WHERE family_id = 1')->fetchColumn();

$res2 = $service->backfillForFamily(1, '2026-10-01', '2026-10-30', '3M');
$countAfter = (int) $pdo->query('SELECT COUNT(*) FROM investment_performance_snapshots WHERE family_id = 1')->fetchColumn();
$twrAfter = (string) $getAllSnap('2026-10-30')['twr_index'];

$assert($res2['snapshots_inserted'] === 0, 'Second run inserts 0 new rows');
$assert($res2['snapshots_updated'] === 90, 'Second run updates all 90 existing rows');
$assert($countBefore === $countAfter && $countAfter === 90, 'Row count unchanged after second run (0 duplicates)');
$assert(DecimalMath::compare($twrBefore, $twrAfter, 6) === 0, 'Final twr_index identical after second run');

// ---------------------------------------------------------------------------
// 4. Statisk kontroll av bootstrap-sökväg i backfill-snapshots.php
// ---------------------------------------------------------------------------
$endpointPath = dirname(__DIR__) . '/public/api/investments/backfill-snapshots.php';
$endpointSrc = (string) file_get_contents($endpointPath);
$assert(
    str_contains($endpointSrc, "dirname(__DIR__, 3) . '/src/bootstrap.php'"),
    'backfill-snapshots.php uses dirname(__DIR__, 3) for bootstrap.php'
);
$assert(
    !str_contains($endpointSrc, "dirname(__DIR__) . '/src/bootstrap.php'"),
    'backfill-snapshots.php does not use broken dirname(__DIR__) bootstrap path'
);
$assert(
    str_contains($endpointSrc, 'Response::logError($e)'),
    'backfill-snapshots.php logs exceptions with Response::logError()'
);

// ---------------------------------------------------------------------------
// 5. Paritet mellan daglig synk (CorporateActionEngine) & SnapshotBackfillService:
//    - Kedjelänkad twr_index (ej enkel mkt/cst*100)
//    - Avslutat konto (mv == 0) behåller prev_twr_index
//    - Exakt identisk realized_pnl_sek vid intradagssälj före köp + unlinked BTA/TO1-rot
//    - 0.00% falsk spik vid +50 000 kr insättning + köp i daglig synk
// ---------------------------------------------------------------------------
$pPdo = createInMemoryBackfillDb();
Database::setConnection($pPdo);

$pPdo->exec("INSERT INTO families (id, name) VALUES (1, 'Paritetsfamiljen')");
$pPdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@paritet.se')");
$pPdo->exec("INSERT INTO family_members (family_id, user_id, role) VALUES (1, 1, 'FAMILY_ADMIN')");
// Konto 44 = aktivt ISK, Konto 51 = avslutat konto (mv == 0)
$pPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, owner_user_id, is_active) VALUES
    (44, 1, 'INVESTMENT', 'Avanza', 'ISK Aktiv', '****0044', 1, 1),
    (51, 1, 'INVESTMENT', 'Avanza', 'ISK Avslutat', '****0051', 1, 1)");
$pPdo->exec("INSERT INTO global_assets (id, isin, ticker, yahoo_symbol, name, asset_type, currency, is_active) VALUES
    (1, 'SE0000744195', 'OMXSPI', '^OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK', 1),
    (2, 'SE0001234567', 'BOL-A', 'BOL-A.ST', 'Bolag A', 'STOCK', 'SEK', 1),
    (3, 'SE0007654321', 'BTA-R', 'BTA-R.ST', 'Rootbolag BTA', 'STOCK', 'SEK', 1)");
// Tillgång 201 = aktiv aktie, 202 = o-länkad root-tillgång med "BTA" i namnet (ska INTE ignoreras som sub-asset!)
$pPdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, is_active, status) VALUES
    (201, 1, 2, NULL, 'SE0001234567', 'BOL-A', 'Bolag A', 'STOCK', 'SEK', 1, 'ACTIVE'),
    (202, 1, 3, NULL, 'SE0007654321', 'BTA-R', 'Rootbolag BTA', 'STOCK', 'SEK', 1, 'ACTIVE')");

$pInsPrice = $pPdo->prepare('INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES (?, ?, ?, ?, ?)');
$pInsPrice->execute([2, '2026-10-01', '100.000000', 'SEK', 'YAHOO']);
$pInsPrice->execute([3, '2026-10-01', '100.000000', 'SEK', 'YAHOO']);
$pInsPrice->execute([2, '2026-10-29', '120.000000', 'SEK', 'YAHOO']);
$pInsPrice->execute([3, '2026-10-29', '110.000000', 'SEK', 'YAHOO']);

$pInsTx = $pPdo->prepare(
    'INSERT INTO investment_transactions
        (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code,
         quantity, price_native, amount_sek, fee_sek, tax_sek, fx_rate, currency, intra_day_seq, row_hash, is_quarantined)
     VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
);
// Intradagsordningstest: SELL har LÄGRE intra_day_seq och LÄGRE id än BUY samma dag!
$pInsTx->execute([44, 201, '2026-10-01', 'Sälj', 'SELL', '-50', '110', '5500.00', '0', '0', '1', 'SEK', 1, 'p1']);
$pInsTx->execute([44, 201, '2026-10-01', 'Köp', 'BUY', '150', '100', '-15000.00', '0', '0', '1', 'SEK', 2, 'p2']);
$pInsTx->execute([44, null, '2026-10-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '20000.00', '0', '0', '1', 'SEK', 3, 'p3']);
// O-länkad root-tillgång med "BTA" i namnet: köp 100 @ 100, sälj 40 @ 120 (+800 realiserad vinst!)
$pInsTx->execute([44, 202, '2026-10-02', 'Köp', 'BUY', '100', '100', '-10000.00', '0', '0', '1', 'SEK', 1, 'p4']);
$pInsTx->execute([44, 202, '2026-10-03', 'Sälj', 'SELL', '-40', '120', '4800.00', '0', '0', '1', 'SEK', 1, 'p5']);

$pBackfill = new SnapshotBackfillService($pPdo);
$pBackfill->backfillForFamily(1, '2026-10-01', '2026-10-29', '3M');

// Sätt ett upparbetat twr_index = 142.500000 på avslutat konto 51 den 2026-10-29
$pPdo->prepare(
    'UPDATE investment_performance_snapshots SET total_market_value_sek = ?, twr_index = ? WHERE family_id = 1 AND account_id = 51 AND snapshot_date = ?'
)->execute(['0.00', '142.500000', '2026-10-29']);

// Även konto 44 och familjetotalen sätts till ett tydligt upparbetat historiskt twr_index (147.350000) som skiljer sig kraftigt från enkel mkt/cst*100
$pPdo->prepare(
    'UPDATE investment_performance_snapshots SET twr_index = ? WHERE family_id = 1 AND account_id = 44 AND snapshot_date = ?'
)->execute(['147.350000', '2026-10-29']);
$pPdo->prepare(
    'UPDATE investment_performance_snapshots SET twr_index = ? WHERE family_id = 1 AND account_id IS NULL AND snapshot_date = ?'
)->execute(['147.350000', '2026-10-29']);

$getSnap = static function (?int $aid, string $date) use ($pPdo): array {
    if ($aid === null) {
        $st = $pPdo->prepare('SELECT * FROM investment_performance_snapshots WHERE family_id = 1 AND account_id IS NULL AND snapshot_date = ?');
        $st->execute([$date]);
    } else {
        $st = $pPdo->prepare('SELECT * FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = ? AND snapshot_date = ?');
        $st->execute([$aid, $date]);
    }
    return $st->fetch() ?: [];
};

$s44_29 = $getSnap(44, '2026-10-29');
// Förväntad realiserad vinst konto 44: BOL-A (5500 - 5000 = +500) + Rootbolag BTA (4800 - 4000 = +800) = +1300.00
$assert(
    DecimalMath::compare((string) $s44_29['realized_pnl_sek'], '1300.00', 2) === 0,
    'Backfill matches intraday order + unlinked BTA root realized_pnl_sek (1300.00, got ' . $s44_29['realized_pnl_sek'] . ')'
);

// 2026-10-30: Kurser stiger +2% utan nya affärer -> kör daglig CorporateActionEngine
$pInsPrice->execute([2, '2026-10-30', '122.400000', 'SEK', 'YAHOO']);
$pInsPrice->execute([3, '2026-10-30', '112.200000', 'SEK', 'YAHOO']);

$engine = new CorporateActionEngine($pPdo);
$engine->recalculateForFamily(1, true, '2026-10-30');

$s44_30 = $getSnap(44, '2026-10-30');
$s51_30 = $getSnap(51, '2026-10-30');
$sAll_30 = $getSnap(null, '2026-10-30');

$assert(
    DecimalMath::compare((string) $s44_30['twr_index'], '147.350000', 6) > 0,
    'Daily sync chain-links account 44 twr_index upward from 147.35 (got ' . $s44_30['twr_index'] . ', no crash to mkt/cst*100)'
);
$assert(
    DecimalMath::compare((string) $sAll_30['twr_index'], '147.350000', 6) > 0,
    'Daily sync chain-links family total twr_index upward from 147.35 (got ' . $sAll_30['twr_index'] . ')'
);
$assert(
    DecimalMath::compare((string) $s51_30['twr_index'], '142.500000', 6) === 0,
    'Closed account 51 (mv == 0) preserves prev_twr_index 142.500000 instead of resetting to 100.000000 (got ' . $s51_30['twr_index'] . ')'
);
$assert(
    DecimalMath::compare((string) $s44_30['realized_pnl_sek'], (string) $s44_29['realized_pnl_sek'], 2) === 0,
    'Daily sync realized_pnl_sek on 2026-10-30 matches backfill on 2026-10-29 identically (' . $s44_30['realized_pnl_sek'] . ')'
);

// 2026-10-31: +50 000 kr insättning + köp till oförändrad kurs -> 0.00% falsk spik i twr_index
$pInsTx->execute([44, null, '2026-10-31', 'Insättning', 'CASH_DEPOSIT', '0', null, '50000.00', '0', '0', '1', 'SEK', 1, 'p6']);
$pInsTx->execute([44, 201, '2026-10-31', 'Köp', 'BUY', '408.496732', '122.40', '-50000.00', '0', '0', '1', 'SEK', 2, 'p7']);
$engine->recalculateForFamily(1, true, '2026-10-31');

$s44_31 = $getSnap(44, '2026-10-31');
$assert(
    DecimalMath::compare((string) $s44_30['twr_index'], (string) $s44_31['twr_index'], 4) === 0,
    'Daily sync +50 000 kr deposit + buy at flat price produces 0.00% fake spike (' . $s44_30['twr_index'] . ' -> ' . $s44_31['twr_index'] . ')'
);

// Full backfill t.o.m. 2026-10-31 -> verifiera identisk realized_pnl_sek & twr_index för 2026-10-30 och 2026-10-31
$pBackfill->backfillForFamily(1, '2026-10-01', '2026-10-31', '3M');
$bf44_29 = $getSnap(44, '2026-10-29');
$bf44_30 = $getSnap(44, '2026-10-30');
$bf44_31 = $getSnap(44, '2026-10-31');

$assert(
    DecimalMath::compare((string) $bf44_30['realized_pnl_sek'], (string) $s44_30['realized_pnl_sek'], 2) === 0
    && DecimalMath::compare((string) $bf44_31['realized_pnl_sek'], (string) $s44_31['realized_pnl_sek'], 2) === 0,
    'Backfill and daily sync realized_pnl_sek are 100% identical on 2026-10-30 and 2026-10-31'
);
$assert(
    DecimalMath::compare((string) $bf44_29['twr_index'], (string) $bf44_30['twr_index'], 6) < 0
    && DecimalMath::compare((string) $bf44_30['twr_index'], (string) $bf44_31['twr_index'], 4) === 0,
    'Full backfill TWR series rises on +2% day and stays flat on +50 000 kr deposit day'
);

// Verifiera att CorporateActionEngine & SnapshotBackfillService båda saknar dubbla :param i sina SQL-frågor
$findDupNamedParams = static function (string $filePath): array {
    $src = (string) file_get_contents($filePath);
    $dups = [];
    if (preg_match_all("/->prepare\\s*\\(\\s*(['\"])((?:\\\\.|(?!\\1).)*)\\1/s", $src, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $sql = $m[2];
            if (preg_match_all('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)\b/', $sql, $pm)) {
                $counts = array_count_values($pm[1]);
                foreach ($counts as $name => $cnt) {
                    if ($cnt > 1) {
                        $dups[] = basename($filePath) . ' :' . $name . ' (x' . $cnt . ')';
                    }
                }
            }
        }
    }
    return $dups;
};
$dupParams = array_merge(
    $findDupNamedParams(dirname(__DIR__) . '/src/Services/Investments/CorporateActionEngine.php'),
    $findDupNamedParams(dirname(__DIR__) . '/src/Services/Investments/SnapshotBackfillService.php'),
    $findDupNamedParams(dirname(__DIR__) . '/src/Services/Investments/PortfolioOverviewService.php'),
    $findDupNamedParams(dirname(__DIR__) . '/src/Services/Investments/PriceSyncService.php')
);
$assert(
    $dupParams === [],
    'Zero duplicate named :param placeholders in CorporateActionEngine, SnapshotBackfillService, PortfolioOverviewService & PriceSyncService'
    . ($dupParams !== [] ? ' (found: ' . implode(', ', $dupParams) . ')' : '')
);

// ---------------------------------------------------------------------------
// 6. Regressionskontroller v2.9.4:
//    - Bug 1: Konto som sålt allt till likvid (0 kr aktier, 12 225 kr kassa)
//      visar korrekt totalavkastning (-334 kr, matchar grafens TWR-%), ALDRIG -100,00 %
//    - Bug 2: Bilspar saknar daily_prices före 2026-09-28 -> använder tidigaste kurs
//      (0,00 kr trappsteg 2026-09-28), medan tillgång utan kurser behåller cost_basis
//    - Default backfill-range = 1y (Yahoo & Avanza)
// ---------------------------------------------------------------------------
$bPdo = createInMemoryBackfillDb();
Database::setConnection($bPdo);

$bPdo->exec("INSERT INTO families (id, name) VALUES (1, 'Bugfixfamiljen')");
$bPdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@bugfix.se')");
$bPdo->exec("INSERT INTO family_members (family_id, user_id, role) VALUES (1, 1, 'FAMILY_ADMIN')");
$bPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, owner_user_id, is_active) VALUES
    (45, 1, 'INVESTMENT', 'Avanza', 'Bilspar', '****0045', 1, 1),
    (46, 1, 'INVESTMENT', 'Avanza', 'Mitt och Åsas konto', '****0046', 1, 1)");
$bPdo->exec("INSERT INTO global_assets (id, isin, ticker, yahoo_symbol, name, asset_type, currency, is_active) VALUES
    (1, 'SE0000744195', 'OMXSPI', '^OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK', 1),
    (2, 'SE0001111111', 'SOLD', 'SOLD.ST', 'Såld Aktie', 'STOCK', 'SEK', 1),
    (3, 'SE0002222222', 'BIL', 'BIL.ST', 'Bilspar Aktie', 'STOCK', 'SEK', 1)");
$bPdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, is_active, status) VALUES
    (301, 1, 2, NULL, 'SE0001111111', 'SOLD', 'Såld Aktie', 'STOCK', 'SEK', 1, 'ACTIVE'),
    (302, 1, 3, NULL, 'SE0002222222', 'BIL', 'Bilspar Aktie', 'STOCK', 'SEK', 1, 'ACTIVE'),
    (303, 1, NULL, NULL, 'SE0003333333', 'NOCOURSE', 'Kurslös Fond', 'FUND', 'SEK', 1, 'ACTIVE')");

$bInsPrice = $bPdo->prepare('INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES (?, ?, ?, ?, ?)');
$bInsPrice->execute([1, '2026-01-02', '1000.000000', 'SEK', 'YAHOO']);
$bInsPrice->execute([2, '2026-01-02', '112.340000', 'SEK', 'YAHOO']);
// Bilspar-aktien har FÖRST kurs 2026-09-28 (144,3225 kr -> 100 st = 14 432,25 kr)
$bInsPrice->execute([3, '2026-09-28', '144.322500', 'SEK', 'YAHOO']);
$bInsPrice->execute([3, '2026-09-29', '145.000000', 'SEK', 'YAHOO']);

$bInsTx = $bPdo->prepare(
    'INSERT INTO investment_transactions
        (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code,
         quantity, price_native, amount_sek, fee_sek, tax_sek, fx_rate, currency, intra_day_seq, row_hash, is_quarantined)
     VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
);
// Konto 46 (Mitt och Åsas konto): start 12 559 kr (11 234 kr aktier + 1 325 kr kassa), säljer allt för 10 900 kr -> 0 kr aktier, 12 225 kr likvid (-334 kr)
$bInsTx->execute([46, null, '2026-01-02', 'Insättning', 'CASH_DEPOSIT', '0', null, '12559.00', '0', '0', '1', 'SEK', 1, 'b1']);
$bInsTx->execute([46, 301, '2026-01-02', 'Köp', 'BUY', '100', '112.34', '-11234.00', '0', '0', '1', 'SEK', 2, 'b2']);
$bInsTx->execute([46, 301, '2026-06-15', 'Sälj', 'SELL', '-100', '109.00', '10900.00', '0', '0', '1', 'SEK', 1, 'b3']);
// Konto 45 (Bilspar): köp 100 BIL @ 100 kr (-10 000 kr) den 2026-01-02 + kurslös fond 2 000 kr
$bInsTx->execute([45, null, '2026-01-02', 'Insättning', 'CASH_DEPOSIT', '0', null, '12000.00', '0', '0', '1', 'SEK', 1, 'b4']);
$bInsTx->execute([45, 302, '2026-01-02', 'Köp', 'BUY', '100', '100.00', '-10000.00', '0', '0', '1', 'SEK', 2, 'b5']);
$bInsTx->execute([45, 303, '2026-01-02', 'Köp', 'BUY', '10', '200.00', '-2000.00', '0', '0', '1', 'SEK', 3, 'b6']);

(new SnapshotBackfillService($bPdo))->backfillForFamily(1, '2026-01-02', '2026-09-29', '1Y');

$getBSnap = static function (int $aid, string $date) use ($bPdo): array {
    $st = $bPdo->prepare('SELECT * FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = ? AND snapshot_date = ?');
    $st->execute([$aid, $date]);
    return $st->fetch() ?: [];
};

// Bug 2 verifiering: 2026-09-27 och 2026-09-28 har SAMMA marknadsvärde (14 432,25 + 2 000,00 cost_basis för kurslös fond = 16 432,25 kr)
$bil27 = $getBSnap(45, '2026-09-27');
$bil28 = $getBSnap(45, '2026-09-28');
$assert(
    DecimalMath::compare((string) $bil27['total_market_value_sek'], '16432.25', 2) === 0
    && DecimalMath::compare((string) $bil28['total_market_value_sek'], '16432.25', 2) === 0,
    'Bilspar uses earliest daily_prices before 2026-09-28 (0.00 SEK step jump) and keeps cost_basis for asset without any quotes (16432.25)'
);

// Bug 1 verifiering: både YTD och ALL på konto 46 visar -334,00 kr och exakt samma TWR-% som grafen (-2,66 %)
$bOverview = new PortfolioOverviewService($bPdo);
$bAll = $bOverview->getOverview(1, 46, false, null, 1, 'exclude', null, 'ALL');
$bCard46 = null;
foreach ($bAll['accounts_matrix'] as $m) {
    if ((int) $m['id'] === 46) {
        $bCard46 = $m;
    }
}
$assert(
    $bCard46 !== null
    && $bCard46['period_return_sek'] === '-334.00'
    && $bCard46['period_return_pct'] === $bAll['performance_series']['portfolio_return_pct']
    && $bCard46['period_return_pct'] !== '-100.00',
    'All-cash account 46 (ALL) shows total-value return -334.00 SEK and matches chart TWR % (' . ($bCard46['period_return_pct'] ?? 'null') . ' %)'
);

$bCustom = $bOverview->getOverview(1, 46, false, null, 1, 'exclude', null, 'CUSTOM', '2026-01-02', '2026-09-29');
$bCard46C = null;
foreach ($bCustom['accounts_matrix'] as $m) {
    if ((int) $m['id'] === 46) {
        $bCard46C = $m;
    }
}
$assert(
    $bCard46C !== null
    && $bCard46C['period_return_sek'] === '-334.00'
    && $bCard46C['period_return_pct'] === $bCustom['performance_series']['portfolio_return_pct']
    && $bCard46C['period_return_pct'] !== '-100.00',
    'All-cash account 46 (YTD/CUSTOM) shows total-value return -334.00 SEK and matches chart TWR % (' . ($bCard46C['period_return_pct'] ?? 'null') . ' %)'
);

// Verifiera att default backfillHistoryForAsset använder 1y (Yahoo) och one_year (Avanza)
$defUrls = [];
$defHttp = static function (string $url) use (&$defUrls): ?string {
    $defUrls[] = $url;
    return json_encode(['chart' => ['result' => []], 'ohlc' => []]);
};
$defSync = new PriceSyncService($bPdo, $defHttp);
$defSync->backfillHistoryForAsset(2);
$defSync->backfillHistoryForAsset(2, 'AVANZA:99999');
$assert(
    count(array_filter($defUrls, static fn (string $u): bool => str_contains($u, 'range=1y'))) === 1
    && count(array_filter($defUrls, static fn (string $u): bool => str_contains($u, 'timePeriod=one_year'))) === 1,
    'PriceSyncService::backfillHistoryForAsset() defaults to range=1y (Yahoo) and timePeriod=one_year (Avanza)'
);

// ---------------------------------------------------------------------------
// 7. Regressionskontroller v2.13.1: TWR-kassaflödesjustering, INTERNAL_TRANSFER
//    in till Endast pension, SECURITY_TRANSFER_IN, utländskt TRADE_BUY utan FX-rad
//    och aktivt innehav som saknar daily_prices en enskild dag
// ---------------------------------------------------------------------------
$tPdo = createInMemoryBackfillDb();
Database::setConnection($tPdo);

$tPdo->exec("INSERT INTO families (id, name) VALUES (1, 'TWR-testfamiljen')");
$tPdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@twr.se')");
$tPdo->exec("INSERT INTO family_members (family_id, user_id, role) VALUES (1, 1, 'FAMILY_ADMIN')");
$tPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, owner_user_id, is_active) VALUES
    (60, 1, 'INVESTMENT', 'Avanza', 'Vanligt ISK', '****0060', 1, 1),
    (61, 1, 'PENSION', 'Avanza', 'Tjänstepension 1', '****0061', 1, 1),
    (62, 1, 'PENSION', 'Avanza', 'Tjänstepension 2', '****0062', 1, 1)");
$tPdo->exec("INSERT INTO global_assets (id, isin, ticker, yahoo_symbol, name, asset_type, currency, is_active) VALUES
    (1, 'SE0000744195', 'OMXSPI', '^OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK', 1),
    (10, 'SE0005000010', 'SE1', 'SE1.ST', 'Svensk Fond', 'FUND', 'SEK', 1),
    (11, 'IE0005000011', 'EU1', 'EU1.DE', 'Euro ETF', 'ETF', 'EUR', 1),
    (12, 'US0005000012', 'US1', 'US1', 'Dollar Aktie', 'STOCK', 'USD', 1)");
$tPdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, is_active, status) VALUES
    (401, 1, 10, NULL, 'SE0005000010', 'SE1', 'Svensk Fond', 'FUND', 'SEK', 1, 'ACTIVE'),
    (402, 1, 11, NULL, 'IE0005000011', 'EU1', 'Euro ETF', 'ETF', 'EUR', 1, 'ACTIVE'),
    (403, 1, 12, NULL, 'US0005000012', 'US1', 'Dollar Aktie', 'STOCK', 'USD', 1, 'ACTIVE')");

$tInsPrice = $tPdo->prepare('INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES (?, ?, ?, ?, ?)');
$tInsPrice->execute([1, '2026-10-01', '1000.000000', 'SEK', 'YAHOO']);
$tInsPrice->execute([1, '2026-10-10', '1000.000000', 'SEK', 'YAHOO']);
// SE1 startar på 100 kr, stiger till 130 kr den 2026-10-02 (+30 %), saknar kurs 2026-10-04, fortsatt 130 kr
$tInsPrice->execute([10, '2026-10-01', '100.000000', 'SEK', 'YAHOO']);
$tInsPrice->execute([10, '2026-10-02', '130.000000', 'SEK', 'YAHOO']);
$tInsPrice->execute([10, '2026-10-03', '130.000000', 'SEK', 'YAHOO']);
// Avsiktlig lucka 2026-10-04 -> ska falla tillbaka på 130.00 kr (aldrig 0.00 kr!)
$tInsPrice->execute([10, '2026-10-05', '130.000000', 'SEK', 'YAHOO']);
// EU1: 100 EUR (FX 11.00 i fx_rates)
$tInsPrice->execute([11, '2026-10-01', '100.000000', 'EUR', 'YAHOO']);
$tInsPrice->execute([11, '2026-10-06', '100.000000', 'EUR', 'YAHOO']);
// US1: 50 USD (AVSIKTLIGT ingen rad i fx_rates — måste falla tillbaka på transaktionens fx_rate = 10.50!)
$tInsPrice->execute([12, '2026-10-07', '50.000000', 'USD', 'YAHOO']);

$tPdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate, source) VALUES ('EUR', 'SEK', '2026-10-01', '11.000000', 'YAHOO_FX')");

$tInsTx = $tPdo->prepare(
    'INSERT INTO investment_transactions
        (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code,
         quantity, price_native, amount_sek, fee_sek, tax_sek, fx_rate, currency, intra_day_seq, row_hash, is_quarantined)
     VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
);
// 2026-10-01: Start på ISK (60) + Pension 1 (61) + Pension 2 (62)
$tInsTx->execute([60, null, '2026-10-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '100000.00', '0', '0', '1', 'SEK', 1, 't1']);
$tInsTx->execute([61, null, '2026-10-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '10000.00', '0', '0', '1', 'SEK', 1, 't2']);
$tInsTx->execute([61, 401, '2026-10-01', 'Köp', 'BUY', '100', '100.00', '-10000.00', '0', '0', '1', 'SEK', 2, 't3']);
$tInsTx->execute([62, null, '2026-10-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '5000.00', '0', '0', '1', 'SEK', 1, 't4']);
$tInsTx->execute([62, 401, '2026-10-01', 'Köp', 'BUY', '50', '100.00', '-5000.00', '0', '0', '1', 'SEK', 2, 't5']);
// 2026-10-03: INTERNAL_TRANSFER +50 000 kr från ISK (60) -> Pension 1 (61) + köp av SE1 @ 130 kr (tidigare gav NULL twr_index ett dyk!)
$tInsTx->execute([60, null, '2026-10-03', 'Överföring', 'INTERNAL_TRANSFER', '0', null, '-50000.00', '0', '0', '1', 'SEK', 1, 't6']);
$tInsTx->execute([61, null, '2026-10-03', 'Överföring', 'INTERNAL_TRANSFER', '0', null, '50000.00', '0', '0', '1', 'SEK', 1, 't7']);
$tInsTx->execute([61, 401, '2026-10-03', 'Köp', 'BUY', '384.615385', '130.00', '-50000.00', '0', '0', '1', 'SEK', 2, 't8']);
// 2026-10-05: SECURITY_TRANSFER_IN (Värdepappersinsättning utan kassaben, 200 st SE1 @ 130 kr = 26 000 kr)
$tInsTx->execute([62, 401, '2026-10-05', 'Värdepappersinsättning', 'SECURITY_QTY_ADJUST', '200', '130.00', '0.00', '0', '0', '1', 'SEK', 1, 't9']);
// 2026-10-06: Köp av EUR-ETF med primitivkod TRADE_BUY (10 st @ 100 EUR, FX 11.00 = -11 000 kr)
$tInsTx->execute([61, null, '2026-10-06', 'Insättning', 'CASH_DEPOSIT', '0', null, '11000.00', '0', '0', '1', 'SEK', 1, 't10']);
$tInsTx->execute([61, 402, '2026-10-06', 'Köp', 'TRADE_BUY', '10', '100.00', '-11000.00', '0', '0', '11.000000', 'EUR', 2, 't11']);
// 2026-10-07: Köp av USD-aktie utan fx_rates-rad (10 st @ 50 USD, tx fx_rate = 10.50 -> -5 250 kr)
$tInsTx->execute([61, null, '2026-10-07', 'Insättning', 'CASH_DEPOSIT', '0', null, '5250.00', '0', '0', '1', 'SEK', 1, 't12']);
$tInsTx->execute([61, 403, '2026-10-07', 'Köp', 'TRADE_BUY', '10', '50.00', '-5250.00', '0', '0', '10.500000', 'USD', 2, 't13']);

(new SnapshotBackfillService($tPdo))->backfillForFamily(1, '2026-10-01', '2026-10-08', '3M');
$tOv = new PortfolioOverviewService($tPdo);
$pOnly = $tOv->getOverview(1, null, false, null, 1, 'only', null, 'ALL');
$pSeries = $pOnly['performance_series']['full_series'] ?? [];
$pLabels = $pSeries['labels'] ?? [];
$pPct = $pSeries['portfolio_pct'] ?? [];
$pctByDate = array_combine($pLabels, $pPct);

// Dag 2 (2026-10-02): SE1 stiger 100 -> 130 kr = +30.00 %
$assert(
    isset($pctByDate['2026-10-02']) && abs((float) $pctByDate['2026-10-02'] - 30.0) < 0.05,
    'Endast pension visar +30.00 % på 2026-10-02 (got ' . ($pctByDate['2026-10-02'] ?? 'null') . ' %)'
);
// Test 1: INTERNAL_TRANSFER +50 000 kr in till Pension + köp den 2026-10-03 ger 0.00 % konstgjord spik
$assert(
    isset($pctByDate['2026-10-03']) && abs((float) $pctByDate['2026-10-03'] - 30.0) < 0.05,
    'INTERNAL_TRANSFER (+50 000 kr från ISK till Pension) + köp ger 0.00 % spik i Endast pension (kvar på ' . ($pctByDate['2026-10-03'] ?? 'null') . ' %)'
);
// Test 4: Lucka i daily_prices 2026-10-04 ger 0.00 % dipp (aldrig 0 kr)
$assert(
    isset($pctByDate['2026-10-04']) && abs((float) $pctByDate['2026-10-04'] - 30.0) < 0.05,
    'Saknad daily_prices en enskild dag (2026-10-04) behåller föregående kurs utan 0 kr-dipp (' . ($pctByDate['2026-10-04'] ?? 'null') . ' %)'
);
// Test 2: Värdepappersinsättning utan kassaben (2026-10-05) ger 0.00 % spik
$assert(
    isset($pctByDate['2026-10-05']) && abs((float) $pctByDate['2026-10-05'] - 30.0) < 0.05,
    'Värdepappersinsättning utan kassaben (2026-10-05) justeras i CF_t med 0.00 % spik (' . ($pctByDate['2026-10-05'] ?? 'null') . ' %)'
);
// Test 3a: Köp av EUR-ETF med TRADE_BUY + fx_rates (2026-10-06) ger 0.00 % nedgång
$assert(
    isset($pctByDate['2026-10-06']) && abs((float) $pctByDate['2026-10-06'] - 30.0) < 0.05,
    'Utländskt köp EUR (TRADE_BUY + fx_rates) ger 0.00 % konstgjord nedgång (' . ($pctByDate['2026-10-06'] ?? 'null') . ' %)'
);
// Test 3b: Köp av USD-aktie utan fx_rates-rad (2026-10-07) använder transaktionens fx_rate = 10.50 -> 0.00 % nedgång
$assert(
    isset($pctByDate['2026-10-07']) && abs((float) $pctByDate['2026-10-07'] - 30.0) < 0.05,
    'Utländskt köp USD utan fx_rates-rad faller tillbaka på transaktionens fx_rate (0.00 % nedgång, got ' . ($pctByDate['2026-10-07'] ?? 'null') . ' %)'
);
// Kontrollera även familjetotalen (exclude): INTERNAL_TRANSFER -50 000 kr från ISK -> Pension ger 0.00 % dipp i exkl. pension!
$pExcl = $tOv->getOverview(1, null, false, null, 1, 'exclude', null, 'ALL');
$exPct = array_combine(
    $pExcl['performance_series']['full_series']['labels'] ?? [],
    $pExcl['performance_series']['full_series']['portfolio_pct'] ?? []
);
$assert(
    isset($exPct['2026-10-03']) && abs((float) $exPct['2026-10-03']) < 0.05,
    'Familjetotal (exkl. pension) justerar INTERNAL_TRANSFER ut till Pension med 0.00 % dipp (' . ($exPct['2026-10-03'] ?? 'null') . ' %)'
);

$diagScriptPath = dirname(__DIR__) . '/scripts/diagnose_graph_jumps.php';
$diagSrc = (string) file_get_contents($diagScriptPath);
$assert(
    is_file($diagScriptPath)
    && str_contains($diagSrc, "\$_SERVER['REQUEST_METHOD']")
    && str_contains($diagSrc, "\$_SERVER['HTTP_HOST']")
    && str_contains($diagSrc, 'declare(strict_types=1);'),
    'scripts/diagnose_graph_jumps.php existerar med strict_types=1 och webbspärr'
);

// ---------------------------------------------------------------------------
// 8. Regressionskontroller v2.13.2: kvarvarande endagshopp för enskilda konton
//    - Test A: Sälj av vinnare utan daily_prices (linjär interpolering, 0 dagshopp > 4 %)
//    - Test B: Köp före framtida daily_prices (0 dagshopp > 4 % på köpdag & första kursdag)
//    - Test C: Nyemission Teckning likvid -> leverans 10 dgr senare (0 % dyk & 0 % hopp)
//    - Test D: 2:1-split med bakåtjusterade Yahoo daily_prices (0 % falskt hopp på splitdag)
//    - Test E: SECURITY_TRANSFER_IN med informativt amount_sek, PriceSyncService 5y, diagnose --masked
// ---------------------------------------------------------------------------
$sPdo = createInMemoryBackfillDb();
Database::setConnection($sPdo);

$sPdo->exec("INSERT INTO families (id, name) VALUES (1, 'Spiktestfamiljen')");
$sPdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@spik.se')");
$sPdo->exec("INSERT INTO family_members (family_id, user_id, role) VALUES (1, 1, 'FAMILY_ADMIN')");
$sPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, owner_user_id, is_active) VALUES
    (70, 1, 'INVESTMENT', 'Avanza', 'Avanza 8575', '****8575', 1, 1)");
$sPdo->exec("INSERT INTO global_assets (id, isin, ticker, yahoo_symbol, name, asset_type, currency, is_active) VALUES
    (1, 'SE0000744195', 'OMXSPI', '^OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK', 1),
    (20, 'SE0006000020', 'FUT', 'FUT.ST', 'Framtidskurs AB', 'STOCK', 'SEK', 1),
    (21, 'SE0006000021', 'SPL', 'SPL.ST', 'Split AB', 'STOCK', 'SEK', 1)");
$sPdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, is_active, status) VALUES
    (501, 1, NULL, NULL, 'SE0006000019', 'NOPX', 'Kurslös Vinnare', 'FUND', 'SEK', 1, 'ACTIVE'),
    (502, 1, 20, NULL, 'SE0006000020', 'FUT', 'Framtidskurs AB', 'STOCK', 'SEK', 1, 'ACTIVE'),
    (503, 1, NULL, NULL, 'SE0006000022', 'EMI', 'Emission AB', 'STOCK', 'SEK', 1, 'ACTIVE'),
    (504, 1, 21, NULL, 'SE0006000021', 'SPL', 'Split AB', 'STOCK', 'SEK', 1, 'ACTIVE'),
    (505, 1, 20, NULL, 'SE0006000025', 'TRNF', 'Flyttaktie', 'STOCK', 'SEK', 1, 'ACTIVE')");

$sInsPrice = $sPdo->prepare('INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES (?, ?, ?, ?, ?)');
$sInsPrice->execute([1, '2025-05-01', '1000.000000', 'SEK', 'YAHOO']);
// Test B: FUT får sin första kurs först 2025-05-20 (70 kr efter köp @ 100 kr den 2025-05-05)
$sInsPrice->execute([20, '2025-05-20', '70.000000', 'SEK', 'YAHOO']);
$sInsPrice->execute([20, '2025-05-21', '70.000000', 'SEK', 'YAHOO']);
// Test D: SPL har bakåtjusterade Yahoo-kurser (100 kr före & efter 2:1-split den 2025-05-10)
$sInsPrice->execute([21, '2025-05-01', '100.000000', 'SEK', 'YAHOO']);
$sInsPrice->execute([21, '2025-05-09', '100.000000', 'SEK', 'YAHOO']);
$sInsPrice->execute([21, '2025-05-10', '100.000000', 'SEK', 'YAHOO']);
$sInsPrice->execute([21, '2025-05-21', '100.000000', 'SEK', 'YAHOO']);

$sInsTx = $sPdo->prepare(
    'INSERT INTO investment_transactions
        (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code,
         quantity, price_native, amount_sek, fee_sek, tax_sek, fx_rate, currency, intra_day_seq, row_hash, is_quarantined)
     VALUES (1, 70, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
);
$maxDailyAbsReturn = static function (PDO $pdo, int $aid): float {
    $st = $pdo->prepare('SELECT snapshot_date, twr_index FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = ? ORDER BY snapshot_date ASC');
    $st->execute([$aid]);
    $rows = $st->fetchAll() ?: [];
    $max = 0.0;
    for ($i = 1, $n = count($rows); $i < $n; $i++) {
        $prev = (float) $rows[$i - 1]['twr_index'];
        $cur = (float) $rows[$i]['twr_index'];
        if ($prev > 0.0) {
            $r = abs((($cur / $prev) - 1.0) * 100.0);
            if ($r > $max) {
                $max = $r;
            }
        }
    }
    return $max;
};

// Test A: Sälj av vinnare utan daily_prices (+40 % över 18 dagar -> ~2 %/dag, aldrig +40 % på en dag)
$sInsTx->execute([null, '2025-05-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '10000.00', '0', '0', '1', 'SEK', 1, 'sa1']);
$sInsTx->execute([501, '2025-05-02', 'Köp', 'BUY', '100', '100.00', '-10000.00', '0', '0', '1', 'SEK', 2, 'sa2']);
$sInsTx->execute([501, '2025-05-20', 'Sälj', 'SELL', '-100', '140.00', '14000.00', '0', '0', '1', 'SEK', 1, 'sa3']);
(new SnapshotBackfillService($sPdo))->backfillForFamily(1, '2025-05-01', '2025-05-21', '3M');
$maxA = $maxDailyAbsReturn($sPdo, 70);
$lastA = (float) $sPdo->query("SELECT twr_index FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = 70 AND snapshot_date = '2025-05-21'")->fetchColumn();
$assert(
    $maxA < 4.0 && abs($lastA - 140.0) < 0.2,
    sprintf('v2.13.2 Test A: sälj utan daily_prices sprids jämnt (max dagshopp=%.2f%%, slut-TWR=%.2f)', $maxA, $lastA)
);

// Test B: Köp den 2025-05-05 @ 100 kr före första framtida daily_prices (2025-05-20 @ 70 kr)
$sPdo->exec('DELETE FROM investment_transactions');
$sPdo->exec('DELETE FROM investment_performance_snapshots');
$sInsTx->execute([null, '2025-05-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '10000.00', '0', '0', '1', 'SEK', 1, 'sb1']);
$sInsTx->execute([502, '2025-05-05', 'Köp', 'BUY', '100', '100.00', '-10000.00', '0', '0', '1', 'SEK', 2, 'sb2']);
(new SnapshotBackfillService($sPdo))->backfillForFamily(1, '2025-05-01', '2025-05-21', '3M');
$maxB = $maxDailyAbsReturn($sPdo, 70);
$lastB = (float) $sPdo->query("SELECT twr_index FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = 70 AND snapshot_date = '2025-05-21'")->fetchColumn();
$assert(
    $maxB < 4.0 && abs($lastB - 70.0) < 0.2,
    sprintf('v2.13.2 Test B: köp före framtida daily_prices ger inga vertikala hopp (max=%.2f%%, slut-TWR=%.2f)', $maxB, $lastB)
);

// Test C: Nyemission Teckning likvid (2025-05-03) -> leverans (2025-05-13)
$sPdo->exec('DELETE FROM investment_transactions');
$sPdo->exec('DELETE FROM investment_performance_snapshots');
$sInsTx->execute([null, '2025-05-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '20000.00', '0', '0', '1', 'SEK', 1, 'sc1']);
$sInsTx->execute([503, '2025-05-03', 'Teckning likvid', 'SUBSCRIPTION_PAYMENT_CASH', '0', null, '-20000.00', '0', '0', '1', 'SEK', 1, 'sc2']);
$sInsTx->execute([503, '2025-05-13', 'Inlägg nyemission', 'SUBSCRIPTION_DELIVERY_IN', '200', '0.00', '0.00', '0', '0', '1', 'SEK', 1, 'sc3']);
(new SnapshotBackfillService($sPdo))->backfillForFamily(1, '2025-05-01', '2025-05-21', '3M');
$maxC = $maxDailyAbsReturn($sPdo, 70);
$assert(
    $maxC < 0.01,
    sprintf('v2.13.2 Test C: Teckning likvid + leverans 10 dagar senare ger 0,00%% dyk/hopp (max=%.4f%%)', $maxC)
);

// Test D: 2:1-split den 2025-05-10 med bakåtjusterad Yahoo-kursserie (100 kr före & efter)
$sPdo->exec('DELETE FROM investment_transactions');
$sPdo->exec('DELETE FROM investment_performance_snapshots');
$sInsTx->execute([null, '2025-05-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '20000.00', '0', '0', '1', 'SEK', 1, 'sd1']);
$sInsTx->execute([504, '2025-05-01', 'Köp', 'BUY', '100', '200.00', '-20000.00', '0', '0', '1', 'SEK', 2, 'sd2']);
$sInsTx->execute([504, '2025-05-10', 'Split', 'SPLIT', '100', '0.00', '0.00', '0', '0', '1', 'SEK', 1, 'sd3']);
(new SnapshotBackfillService($sPdo))->backfillForFamily(1, '2025-05-01', '2025-05-21', '3M');
$maxD = $maxDailyAbsReturn($sPdo, 70);
$assert(
    $maxD < 0.01,
    sprintf('v2.13.2 Test D: 2:1-split med bakåtjusterade Yahoo-kurser ger 0,00%% falskt hopp (max=%.4f%%)', $maxD)
);

// Test E: SECURITY_TRANSFER_IN med informativt amount_sek != 0 + PriceSyncService 5y + diagnose --masked
$sPdo->exec('DELETE FROM investment_transactions');
$sPdo->exec('DELETE FROM investment_performance_snapshots');
$sInsTx->execute([null, '2025-05-01', 'Insättning', 'CASH_DEPOSIT', '0', null, '10000.00', '0', '0', '1', 'SEK', 1, 'se1']);
$sInsTx->execute([502, '2025-05-20', 'Köp', 'BUY', '100', '70.00', '-7000.00', '0', '0', '1', 'SEK', 2, 'se2']);
$sInsTx->execute([502, '2025-05-21', 'Värdepappersinsättning', 'SECURITY_TRANSFER_IN', '50', '70.00', '3500.00', '0', '0', '1', 'SEK', 1, 'se3']);
(new SnapshotBackfillService($sPdo))->backfillForFamily(1, '2025-05-19', '2025-05-21', '3M');
$maxE = $maxDailyAbsReturn($sPdo, 70);
$assert(
    $maxE < 0.01
    && CorporateActionEngine::isExternalSecurityTransferEvent('SECURITY_TRANSFER_IN', 'värdepappersinsättning', '3500.00') === true
    && PriceSyncService::normalizeHistoryRange('5y') === '5y'
    && SnapshotBackfillService::normalizeRange('5Y') === '5Y'
    && str_contains($diagSrc, 'masked')
    && str_contains($diagSrc, 'account-id'),
    sprintf('v2.13.2 Test E: SECURITY_TRANSFER_IN med informativt belopp (max=%.4f%%), 5y-intervall & diagnose --masked/--account-id', $maxE)
);

// ---------------------------------------------------------------------------
// 9. Regressionskontroller v2.13.3: Avanza ****8575 (Bancolombia -> Grupo Cibest SA ADR)
//    - 9A: Utländskt köp utan daily_prices med fx_rate=1.000000 + utdelning i okt + Byte till ny ISIN
//    - 9B: Byte (-95 / +95) på samma root_asset_id / parent_asset_id bevarar cost_basis_sek (35 697,30 kr)
// ---------------------------------------------------------------------------
$cPdo = createInMemoryBackfillDb();
Database::setConnection($cPdo);

$cPdo->exec("INSERT INTO families (id, name) VALUES (1, 'Cibesttestfamiljen')");
$cPdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@cibest.se')");
$cPdo->exec("INSERT INTO family_members (family_id, user_id, role) VALUES (1, 1, 'FAMILY_ADMIN')");
$cPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, owner_user_id, is_active) VALUES
    (80, 1, 'INVESTMENT', 'Avanza', 'Avanza 8575', '****8575', 1, 1)");
$cPdo->exec("INSERT INTO global_assets (id, isin, ticker, yahoo_symbol, name, asset_type, currency, is_active) VALUES
    (1, 'SE0000744195', 'OMXSPI', '^OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK', 1),
    (30, 'US40053A1079', 'CIB', 'CIB', 'Grupo Cibest SA ADR', 'STOCK', 'USD', 1)");
$cPdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, is_active, status) VALUES
    (601, 1, NULL, NULL, 'US05968L1026', 'BANCOL', 'Bancolombia ADR', 'STOCK', 'USD', 0, 'EXITED'),
    (602, 1, 30, NULL, 'US40053A1079', 'CIB', 'Grupo Cibest SA ADR', 'STOCK', 'USD', 1, 'ACTIVE')");

$cInsPrice = $cPdo->prepare('INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES (?, ?, ?, ?, ?)');
$cInsPrice->execute([1, '2024-05-30', '1000.000000', 'SEK', 'YAHOO']);
$cInsPrice->execute([30, '2025-05-19', '45.000000', 'USD', 'YAHOO']);
$cInsPrice->execute([30, '2025-05-20', '45.000000', 'USD', 'YAHOO']);
$cPdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate, source) VALUES ('USD', 'SEK', '2025-05-19', '10.000000', 'YAHOO_FX')");

$cInsTx = $cPdo->prepare(
    'INSERT INTO investment_transactions
        (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code,
         quantity, price_native, amount_sek, fee_sek, tax_sek, fx_rate, currency, intra_day_seq, row_hash, is_quarantined)
     VALUES (1, 80, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
);
$cInsTx->execute([null, '2024-05-30', 'Insättning', 'CASH_DEPOSIT', '0', null, '200000.00', '0', '0', '1', 'SEK', 1, 'c1']);
$cInsTx->execute([601, '2024-05-31', 'Köp', 'BUY', '95', '35.530000', '-35697.30', '0', '0', '1.000000', 'USD', 2, 'c2']);
$cInsTx->execute([601, '2024-10-03', 'Utdelning', 'DIVIDEND', '95', '0.850000', '800.00', '0', '0', '1.000000', 'SEK', 1, 'c3']);
$cInsTx->execute([601, '2025-05-19', 'Byte', 'SECURITY_QTY_ADJUST', '-95', '0.000000', '0.00', '0', '0', '1.000000', 'USD', 1, 'c4']);
$cInsTx->execute([602, '2025-05-19', 'Byte', 'SECURITY_QTY_ADJUST', '95', '0.000000', '0.00', '0', '0', '1.000000', 'USD', 2, 'c5']);

(new SnapshotBackfillService($cPdo))->backfillForFamily(1, '2024-05-30', '2025-05-20', '3Y');

$cSnaps = $cPdo->query('SELECT snapshot_date, total_market_value_sek, total_cost_basis_sek, twr_index FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = 80 ORDER BY snapshot_date ASC')->fetchAll() ?: [];
$cByDate = [];
$cDailyRet = [];
$cMaxAbs = 0.0;
for ($i = 0, $n = count($cSnaps); $i < $n; $i++) {
    $dt = (string) $cSnaps[$i]['snapshot_date'];
    $cByDate[$dt] = $cSnaps[$i];
    if ($i > 0) {
        $prev = (float) $cSnaps[$i - 1]['twr_index'];
        $cur = (float) $cSnaps[$i]['twr_index'];
        $ret = $prev > 0.0 ? (($cur / $prev) - 1.0) * 100.0 : 0.0;
        $cDailyRet[$dt] = $ret;
        if (abs($ret) > $cMaxAbs) {
            $cMaxAbs = abs($ret);
        }
    }
}

$assert(
    isset($cByDate['2024-05-31'])
    && (string) $cByDate['2024-05-31']['total_market_value_sek'] === '35697.30'
    && abs((float) ($cDailyRet['2024-05-31'] ?? 99.0)) < 0.05,
    sprintf(
        'v2.13.3 9A: 2024-05-31 foreign BUY uses SEK anchor 35697.30 (mv=%s, r=%.4f%%)',
        $cByDate['2024-05-31']['total_market_value_sek'] ?? 'null',
        $cDailyRet['2024-05-31'] ?? 99.0
    )
);
$assert(
    abs((float) ($cDailyRet['2024-10-03'] ?? 99.0)) < 1.0,
    sprintf(
        'v2.13.3 9A: 2024-10-03 DIVIDEND does not corrupt price/FX (r=%.4f%%)',
        $cDailyRet['2024-10-03'] ?? 99.0
    )
);
$assert(
    isset($cByDate['2025-05-19'])
    && (string) $cByDate['2025-05-19']['total_market_value_sek'] === '42750.00'
    && (string) $cByDate['2025-05-19']['total_cost_basis_sek'] === '35697.30'
    && abs((float) ($cDailyRet['2025-05-19'] ?? 99.0)) < 2.0,
    sprintf(
        'v2.13.3 9A: 2025-05-19 Byte swap transitions smoothly (mv=%s, cost=%s, r=%.4f%%)',
        $cByDate['2025-05-19']['total_market_value_sek'] ?? 'null',
        $cByDate['2025-05-19']['total_cost_basis_sek'] ?? 'null',
        $cDailyRet['2025-05-19'] ?? 99.0
    )
);
$assert(
    $cMaxAbs < 2.0,
    sprintf('v2.13.3 9A: max |daily_return| across entire 2024-05-30..2025-05-20 range < 2.0%% (max=%.4f%%)', $cMaxAbs)
);

// 9B: Byte (-95 / +95) där Bancolombia (601) har parent_asset_id = 602 (samma root_asset_id)
$cPdo->exec('UPDATE family_assets SET parent_asset_id = 602 WHERE id = 601');
$cPdo->exec('DELETE FROM investment_performance_snapshots');
(new SnapshotBackfillService($cPdo))->backfillForFamily(1, '2024-05-30', '2025-05-20', '3Y');

$cbSnaps = $cPdo->query('SELECT snapshot_date, total_market_value_sek, total_cost_basis_sek, twr_index FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = 80 ORDER BY snapshot_date ASC')->fetchAll() ?: [];
$cbByDate = [];
$cbDailyRet = [];
for ($i = 0, $n = count($cbSnaps); $i < $n; $i++) {
    $dt = (string) $cbSnaps[$i]['snapshot_date'];
    $cbByDate[$dt] = $cbSnaps[$i];
    if ($i > 0) {
        $prev = (float) $cbSnaps[$i - 1]['twr_index'];
        $cur = (float) $cbSnaps[$i]['twr_index'];
        $cbDailyRet[$dt] = $prev > 0.0 ? (($cur / $prev) - 1.0) * 100.0 : 0.0;
    }
}

$caeRes = (new CorporateActionEngine($cPdo))->recalculateForFamily(1, false);
$caePos = $caeRes['positions_by_account_asset']['80:602'] ?? [];
$caeCost = isset($caePos['cost_basis_sek']) ? DecimalMath::round((string) $caePos['cost_basis_sek'], 2) : '0.00';

$assert(
    isset($cbByDate['2025-05-19'])
    && (string) $cbByDate['2025-05-19']['total_cost_basis_sek'] === '35697.30'
    && $caeCost === '35697.30'
    && abs((float) ($cbDailyRet['2024-05-31'] ?? 99.0)) < 2.0
    && abs((float) ($cbDailyRet['2025-05-19'] ?? 99.0)) < 2.0,
    sprintf(
        'v2.13.3 9B: same-root Byte preserves cost_basis_sek=35697.30 (backfill=%s, engine=%s, r_buy=%.4f%%, r_swap=%.4f%%)',
        $cbByDate['2025-05-19']['total_cost_basis_sek'] ?? 'null',
        $caeCost,
        $cbDailyRet['2024-05-31'] ?? 99.0,
        $cbDailyRet['2025-05-19'] ?? 99.0
    )
);

// ---------------------------------------------------------------------------
// 10. Regressionskontroller v2.14.0: Externa värdepappersinsättningar (in-kind)
//     - 10A: AUTO med daily_prices (2016-08-31 Övrigt +530 Ericsson B @ 60,50 -> Sälj 2016-09-02 för 32 178,00)
//     - 10B: AUTO utan daily_prices (±45d säljkursfallback)
//     - 10C: MANUAL överskrivning (25 000,00 kr) & återställning till NULL/AUTO
//     - 10D: Skydd mot falska träffar (Byte, Övrigt med motpost, Teckning likvid, CORPORATE_ACTION_SUB)
//     - 10E: PriceSyncService::backfillHistoricalWindowForAsset() (Yahoo period1/period2) + endpoint-sanity
// ---------------------------------------------------------------------------
$ikPdo = createInMemoryBackfillDb();
Database::setConnection($ikPdo);

$ikPdo->exec("INSERT INTO families (id, name) VALUES (1, 'InKind-familjen')");
$ikPdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@inkind.se')");
$ikPdo->exec("INSERT INTO family_members (family_id, user_id, role) VALUES (1, 1, 'FAMILY_ADMIN')");
$ikPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, owner_user_id, is_active) VALUES
    (90, 1, 'INVESTMENT', 'Avanza', 'Avanza InKind', '****9090', 1, 1)");
$ikPdo->exec("INSERT INTO global_assets (id, isin, ticker, yahoo_symbol, name, asset_type, currency, is_active) VALUES
    (1, 'SE0000744195', 'OMXSPI', '^OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK', 1),
    (40, 'SE0000108656', 'ERIC-B', 'ERIC-B.ST', 'Ericsson B', 'STOCK', 'SEK', 1)");
$ikPdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, is_active, status) VALUES
    (701, 1, 40, NULL, 'SE0000108656', 'ERIC-B', 'Ericsson B', 'STOCK', 'SEK', 1, 'ACTIVE')");

$ikInsPrice = $ikPdo->prepare('INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES (?, ?, ?, ?, ?)');
$ikInsPrice->execute([1, '2016-08-30', '500.000000', 'SEK', 'YAHOO']);
$ikInsPrice->execute([40, '2016-08-31', '60.500000', 'SEK', 'YAHOO']);

$ikInsTx = $ikPdo->prepare(
    'INSERT INTO investment_transactions
        (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code,
         quantity, price_native, amount_sek, fee_sek, tax_sek, fx_rate, currency, intra_day_seq, row_hash, is_quarantined)
     VALUES (1, 90, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
);
$ikInsTx->execute([701, '2016-08-31', 'Övrigt', 'SECURITY_QTY_ADJUST', '530.000000', '0.000000', '0.00', '0.00', '0.00', '1.000000', 'SEK', 1, 'ik1']);
$ikInKindId = (int) $ikPdo->lastInsertId();
$ikInsTx->execute([701, '2016-09-02', 'Sälj', 'SELL', '-530.000000', '60.713208', '32178.00', '0.00', '0.00', '1.000000', 'SEK', 1, 'ik2']);

// 10A: AUTO med daily_prices
$ikEng = new CorporateActionEngine($ikPdo);
$ikCalcA = $ikEng->recalculateForFamily(1, false);
$ikSumA = $ikCalcA['account_summaries'][90] ?? [];
$ikRunA = $ikCalcA['tx_running_state'][$ikInKindId] ?? [];
$assert(
    ($ikSumA['deposited_sek'] ?? '') === '32065.00'
    && ($ikSumA['realized_pnl_sek'] ?? '') === '113.00'
    && ($ikSumA['cash_balance_sek'] ?? '') === '32178.00'
    && !empty($ikRunA['is_external_in_kind_deposit'])
    && ($ikRunA['cost_basis_source'] ?? '') === 'AUTO'
    && ($ikRunA['effective_cost_basis_sek'] ?? '') === '32065.00',
    sprintf(
        'v2.14.0 10A: AUTO daily_prices sets INSATT=32065.00, REALISERAT=113.00, cash=32178.00 (got dep=%s, real=%s, cash=%s, src=%s)',
        $ikSumA['deposited_sek'] ?? 'null',
        $ikSumA['realized_pnl_sek'] ?? 'null',
        $ikSumA['cash_balance_sek'] ?? 'null',
        $ikRunA['cost_basis_source'] ?? 'null'
    )
);

// SnapshotBackfillService TWR neutral på inbokningsdagen 2016-08-31
(new SnapshotBackfillService($ikPdo))->backfillForFamily(1, '2016-08-30', '2016-09-02', '3M');
$ikTwr30 = (string) $ikPdo->query("SELECT twr_index FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = 90 AND snapshot_date = '2016-08-30'")->fetchColumn();
$ikTwr31 = (string) $ikPdo->query("SELECT twr_index FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = 90 AND snapshot_date = '2016-08-31'")->fetchColumn();
$ikDep31 = (string) $ikPdo->query("SELECT net_deposits_sek FROM investment_performance_snapshots WHERE family_id = 1 AND account_id = 90 AND snapshot_date = '2016-08-31'")->fetchColumn();
$assert(
    DecimalMath::compare($ikTwr30, '100.000000', 4) === 0
    && DecimalMath::compare($ikTwr31, '100.000000', 4) === 0
    && $ikDep31 === '32065.00',
    sprintf('v2.14.0 10A: SnapshotBackfillService keeps TWR neutral on in-kind deposit day (twr30=%s, twr31=%s, dep31=%s)', $ikTwr30, $ikTwr31, $ikDep31)
);

// 10B: AUTO utan daily_prices (±45d säljkursfallback -> 32 178,00 kr, REALISERAT = 0,00 kr)
$ikPdo->exec('DELETE FROM daily_prices WHERE global_asset_id = 40');
$ikCalcB = $ikEng->recalculateForFamily(1, false);
$ikSumB = $ikCalcB['account_summaries'][90] ?? [];
$assert(
    ($ikSumB['deposited_sek'] ?? '') === '32178.00'
    && ($ikSumB['realized_pnl_sek'] ?? '') === '0.00'
    && ($ikSumB['cash_balance_sek'] ?? '') === '32178.00',
    sprintf(
        'v2.14.0 10B: AUTO sell-price fallback without daily_prices sets INSATT=32178.00, REALISERAT=0.00, cash=32178.00 (got dep=%s, real=%s, cash=%s)',
        $ikSumB['deposited_sek'] ?? 'null',
        $ikSumB['realized_pnl_sek'] ?? 'null',
        $ikSumB['cash_balance_sek'] ?? 'null'
    )
);

// Återställ daily_prices för 10C
$ikInsPrice->execute([40, '2016-08-31', '60.500000', 'SEK', 'YAHOO']);

// 10C: MANUAL överskrivning (25 000,00 kr) -> GAV = 47,17, INSATT = 25 000,00, REALISERAT = 7 178,00, cash = 32 178,00
$ikPdo->prepare('UPDATE investment_transactions SET manual_cost_basis_sek = ? WHERE id = ?')->execute(['25000.00', $ikInKindId]);
$ikCalcC = $ikEng->recalculateForFamily(1, false);
$ikSumC = $ikCalcC['account_summaries'][90] ?? [];
$ikRunC = $ikCalcC['tx_running_state'][$ikInKindId] ?? [];
$ikDetailC = (new \MinEkonomi\Services\Investments\AssetDetailService($ikPdo))->getAssetDetail(1, 701, 1, 'FAMILY_ADMIN');
$ikDetailTxC = null;
foreach ($ikDetailC['transactions'] as $dtRow) {
    if ((int) $dtRow['id'] === $ikInKindId) {
        $ikDetailTxC = $dtRow;
    }
}
$ikPdo->exec("CREATE TABLE IF NOT EXISTS bank_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, review_status TEXT NOT NULL DEFAULT 'AUTO', is_internal_transfer INTEGER NOT NULL DEFAULT 0, is_extraordinary INTEGER NOT NULL DEFAULT 0)");
$ikPdo->exec("CREATE TABLE IF NOT EXISTS transaction_splits (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, is_extraordinary INTEGER NOT NULL DEFAULT 0)");
$ikTxListC = (new \MinEkonomi\Services\Transactions\TransactionService($ikPdo))->listTransactions(1, ['account_id' => 90], 1, 'FAMILY_ADMIN');
$ikListTxC = null;
foreach ($ikTxListC['transactions'] as $ltRow) {
    if ((int) $ltRow['id'] === $ikInKindId) {
        $ikListTxC = $ltRow;
    }
}
$assert(
    ($ikSumC['deposited_sek'] ?? '') === '25000.00'
    && ($ikSumC['realized_pnl_sek'] ?? '') === '7178.00'
    && ($ikSumC['cash_balance_sek'] ?? '') === '32178.00'
    && DecimalMath::round((string) ($ikRunC['avg_cost_sek_after'] ?? '0'), 2) === '47.17'
    && ($ikRunC['cost_basis_source'] ?? '') === 'MANUAL'
    && is_array($ikDetailTxC) && $ikDetailTxC['can_edit_cost_basis'] === true && $ikDetailTxC['cost_basis_source'] === 'MANUAL'
    && is_array($ikListTxC) && $ikListTxC['can_edit_cost_basis'] === true && $ikListTxC['effective_cost_basis_sek'] === '25000.00',
    sprintf(
        'v2.14.0 10C: MANUAL=25000.00 updates INSATT=25000.00, GAV=47.17, REALISERAT=7178.00, cash=32178.00 & exposes API metadata (got dep=%s, gav=%s, real=%s)',
        $ikSumC['deposited_sek'] ?? 'null',
        DecimalMath::round((string) ($ikRunC['avg_cost_sek_after'] ?? '0'), 2),
        $ikSumC['realized_pnl_sek'] ?? 'null'
    )
);

// Återställning till NULL -> tillbaka till AUTO (32 065,00 / 113,00)
$ikPdo->prepare('UPDATE investment_transactions SET manual_cost_basis_sek = NULL WHERE id = ?')->execute([$ikInKindId]);
$ikCalcR = $ikEng->recalculateForFamily(1, false);
$ikSumR = $ikCalcR['account_summaries'][90] ?? [];
$ikRunR = $ikCalcR['tx_running_state'][$ikInKindId] ?? [];
$assert(
    ($ikSumR['deposited_sek'] ?? '') === '32065.00'
    && ($ikSumR['realized_pnl_sek'] ?? '') === '113.00'
    && ($ikRunR['cost_basis_source'] ?? '') === 'AUTO',
    'v2.14.0 10C: Resetting manual_cost_basis_sek to NULL reverts to AUTO (32065.00 / 113.00)'
);

// 10D: Skydd mot falska träffar
$byteTx = ['id' => 1, 'account_id' => 90, 'family_asset_id' => 701, 'transaction_date' => '2025-05-19', 'broker_type_raw' => 'Byte', 'canonical_behavior_code' => 'SECURITY_QTY_ADJUST', 'quantity' => '95.000000', 'amount_sek' => '0.00'];
$ovrPos = ['id' => 2, 'account_id' => 90, 'family_asset_id' => 701, 'transaction_date' => '2016-05-10', 'broker_type_raw' => 'Övrigt', 'canonical_behavior_code' => 'SECURITY_QTY_ADJUST', 'quantity' => '100.000000', 'amount_sek' => '0.00'];
$ovrNeg = ['id' => 3, 'account_id' => 90, 'family_asset_id' => 701, 'transaction_date' => '2016-05-10', 'broker_type_raw' => 'Övrigt', 'canonical_behavior_code' => 'SECURITY_QTY_ADJUST', 'quantity' => '-100.000000', 'amount_sek' => '0.00'];
$teckLikvid = ['id' => 4, 'account_id' => 90, 'family_asset_id' => 701, 'transaction_date' => '2016-05-10', 'broker_type_raw' => 'Teckning likvid', 'canonical_behavior_code' => 'SUBSCRIPTION_PAYMENT_CASH', 'quantity' => '0.000000', 'amount_sek' => '-1000.00'];
$inbokning = ['id' => 5, 'account_id' => 90, 'family_asset_id' => 701, 'transaction_date' => '2016-08-31', 'broker_type_raw' => 'Inbokning', 'canonical_behavior_code' => 'SECURITY_TRANSFER_IN', 'quantity' => '50.000000', 'amount_sek' => '0.00'];
$assert(
    CorporateActionEngine::isExternalInKindDeposit($byteTx, [], false) === false
    && CorporateActionEngine::isExternalInKindDeposit($ovrPos, [$ovrPos, $ovrNeg], false) === false
    && CorporateActionEngine::isExternalInKindDeposit($ovrPos, [$ovrPos, $teckLikvid], false) === false
    && CorporateActionEngine::isExternalInKindDeposit($inbokning, [], true) === false
    && CorporateActionEngine::isExternalInKindDeposit($inbokning, [], false) === true,
    'v2.14.0 10D: Byte, paired Övrigt (neg/Teckning likvid) & CORPORATE_ACTION_SUB rejected; Inbokning accepted'
);

// 10E: PriceSyncService::backfillHistoricalWindowForAsset (period1/period2) & statisk API-kontroll
$winUrls = [];
$winTs = strtotime('2016-08-31 16:00:00 UTC');
$winHttp = static function (string $url) use (&$winUrls, $winTs): ?string {
    $winUrls[] = $url;
    return json_encode([
        'chart' => [
            'result' => [[
                'meta' => ['currency' => 'SEK'],
                'timestamp' => [$winTs],
                'indicators' => ['quote' => [['close' => [60.75]]]],
            ]],
        ],
    ]);
};
$ikPdo->exec('DELETE FROM daily_prices WHERE global_asset_id = 40');
$winCount = (new PriceSyncService($ikPdo, $winHttp))->backfillHistoricalWindowForAsset(40, '2016-08-31', 5, 'ERIC-B.ST', 'SEK', true);
$epPath = dirname(__DIR__) . '/public/api/investments/transaction-cost-basis.php';
$epSrc = (string) file_get_contents($epPath);
$assert(
    $winCount === 1
    && count($winUrls) === 1
    && str_contains($winUrls[0], 'period1=')
    && str_contains($winUrls[0], 'period2=')
    && is_file($epPath)
    && str_contains($epSrc, 'declare(strict_types=1);')
    && str_contains($epSrc, 'TenantGuard::requireFamilyContext(true)')
    && str_contains($epSrc, 'canManageAccount')
    && $findDupNamedParams($epPath) === [],
    'v2.14.0 10E: PriceSyncService period1/period2 window fetch & transaction-cost-basis.php security/param checks pass'
);

echo "\nSummary: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);

function createInMemoryBackfillDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    $pdo->exec('CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, display_name TEXT NULL)');
    $pdo->exec('CREATE TABLE family_members (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL)');
    $pdo->exec("CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_category TEXT NOT NULL,
        institution TEXT NOT NULL,
        display_name TEXT NOT NULL,
        account_number_masked TEXT NOT NULL,
        owner_user_id INTEGER NULL,
        opening_balance_sek TEXT NULL,
        opening_balance_date TEXT NULL,
        is_active INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE account_access_grants (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        granted_to_user_id INTEGER NOT NULL,
        granted_by_user_id INTEGER NOT NULL DEFAULT 1,
        access_level TEXT NOT NULL DEFAULT 'READ_ONLY'
    )");
    $pdo->exec("CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL,
        balance_sek TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT 'MANUAL'
    )");
    $pdo->exec("CREATE TABLE global_assets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        isin TEXT NULL UNIQUE,
        ticker TEXT NULL,
        yahoo_symbol TEXT NULL,
        ft_symbol TEXT NULL,
        name TEXT NOT NULL,
        asset_type TEXT NOT NULL DEFAULT 'STOCK',
        currency TEXT NOT NULL DEFAULT 'SEK',
        is_active INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE daily_prices (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        global_asset_id INTEGER NOT NULL,
        price_date TEXT NOT NULL,
        close_price TEXT NOT NULL,
        currency TEXT NOT NULL DEFAULT 'SEK',
        source TEXT NOT NULL DEFAULT 'YAHOO',
        rsi_14 TEXT NULL,
        change_1v_pct TEXT NULL,
        change_1m_pct TEXT NULL,
        fetched_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (global_asset_id, price_date)
    )");
    $pdo->exec("CREATE TABLE fx_rates (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        base_currency TEXT NOT NULL,
        quote_currency TEXT NOT NULL DEFAULT 'SEK',
        rate_date TEXT NOT NULL,
        rate TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT 'YAHOO_FX',
        fetched_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (base_currency, quote_currency, rate_date)
    )");
    $pdo->exec("CREATE TABLE family_assets (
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
        status TEXT NOT NULL DEFAULT 'ACTIVE'
    )");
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
        manual_cost_basis_sek TEXT NULL,
        fee_sek TEXT NOT NULL DEFAULT '0.00',
        tax_sek TEXT NOT NULL DEFAULT '0.00',
        fx_rate TEXT NOT NULL DEFAULT '1.000000',
        currency TEXT NOT NULL DEFAULT 'SEK',
        intra_day_seq INTEGER NOT NULL DEFAULT 1,
        row_hash TEXT NOT NULL,
        is_quarantined INTEGER NOT NULL DEFAULT 0,
        UNIQUE (family_id, row_hash)
    )");
    $pdo->exec("CREATE TABLE position_snapshots (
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
        UNIQUE (family_id, account_id, family_asset_id, snapshot_date)
    )");
    $pdo->exec("CREATE TABLE investment_performance_snapshots (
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
    )");

    return $pdo;
}
