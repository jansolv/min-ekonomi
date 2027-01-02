#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifieringsskript för Fas 1.4:
 *   1. AvanzaAccountGate (familjekonto godkänns, ignorerat pensionskonto lämnar 0 spår i DB,
 *      okänt konto pausar i STAGING tills beslut tas, omedelbar filradering).
 *   2. AvanzaCsvImporter + CorporateActionEngine (köp, utdelning, utländsk källskatt,
 *      2:1 split med ISIN-byte via parent_asset_id, del- & helförsäljning med exakt bcmath-GAV,
 *      ACTIVE/EXITED-status, Row_Hash-deduplicering samt FX=1.0-karantän).
 *   3. AvanzaPositionsImporter + PriceSyncService (mockad HTTP) + PortfolioOverviewService
 *      (kontomatris, innehavstabell, OMXSPI-serie och värdepappersdetalj).
 *
 * Körs via CLI: php tests/verify_phase1_4.php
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
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Import\AvanzaAccountGate;
use MinEkonomi\Services\Import\AvanzaCsvImporter;
use MinEkonomi\Services\Import\AvanzaPositionsImporter;
use MinEkonomi\Services\Import\BankImportService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use MinEkonomi\Services\Investments\PriceSyncService;
use MinEkonomi\Services\Transactions\TransactionService;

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
    fwrite(STDERR, "[FAIL] PDO SQLite-drivrutin krävs för verify_phase1_4.php\n");
    exit(1);
}

Config::loadArray([
    'app' => ['timezone' => 'Europe/Stockholm'],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY'          => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'market_data' => [
        'enable_yahoo_fallback' => true,
        'enable_ft_fallback'    => false,
    ],
    'storage' => [
        'tmp_uploads_path' => MIN_EKONOMI_ROOT . '/storage/tmp_uploads',
    ],
]);

$pdo = createInMemoryPhase14Db();
Database::setConnection($pdo);
$crypto = new CryptoService();

$ctx = new TenantContext(
    userId: 1,
    email: 'admin@familj1.se',
    displayName: 'Familjeadmin',
    isSystemAdmin: false,
    activeFamilyId: 1,
    activeFamilyName: 'Testfamiljen',
    familyRole: 'FAMILY_ADMIN',
    idleTimeoutMinutes: 120,
    csrfToken: 'csrf-test'
);

// Förregistrera ett känt familjekonto (1111-2222) och ett ignorerat pensionskonto (9999-0001)
$knownAcct = '1111-2222';
$knownBidx = $crypto->computeBlindIndex(1, 'Avanza', $knownAcct);
$pdo->prepare(
    "INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_enc, account_number_bidx, account_number_masked, is_active)
     VALUES (20, 1, 'INVESTMENT', 'Avanza', 'Avanza ISK Familj', :enc, :bidx, '****2222', 1)"
)->execute([
    ':enc'  => $crypto->encryptAccountNumber(1, $knownAcct),
    ':bidx' => $knownBidx,
]);

$ignoredAcct = '9999-0001';
$ignoredBidx = $crypto->computeBlindIndex(1, 'Avanza', $ignoredAcct);
$pdo->prepare(
    "INSERT INTO ignored_external_accounts (family_id, institution, account_number_bidx, label_masked, reason, created_by_user_id)
     VALUES (1, 'Avanza', :bidx, '****0001', 'Privat tjänstepension', 1)"
)->execute([':bidx' => $ignoredBidx]);

// Seed FX + OMXSPI + 23 Avanza-mappningar
$pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2026-12-01', '10.800000')");
$pdo->exec("INSERT INTO global_assets (id, isin, ticker, yahoo_symbol, name, asset_type, currency, is_active)
            VALUES (1, 'SE0000744195', 'OMXSPI', '^OMXSPI', 'OMX Stockholm PI', 'BENCHMARK', 'SEK', 1)");
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source)
            VALUES (1, '2026-12-15', '980.000000', 'SEK', 'YAHOO')");

$tmpDir = MIN_EKONOMI_ROOT . '/storage/tmp_uploads';
if (!is_dir($tmpDir)) {
    @mkdir($tmpDir, 0750, true);
}

// =============================================================================
// 1. AvanzaAccountGate + AvanzaCsvImporter (Pensionsfilter, Staging & FX=1.0-karantän)
// =============================================================================
$txCsvPath = $tmpDir . '/test_avanza_tx_' . bin2hex(random_bytes(4)) . '.csv';
$txCsv = "Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Courtage;Valuta;ISIN;Resultat\n"
    . "2026-12-01;1111-2222;Köp;Volvo B;100;200,00;-20 000,00;0,00;SEK;SE0000115446;\n"
    . "2026-12-02;1111-2222;Utdelning;Volvo B;;;-;0,00;SEK;SE0000115446;\n"; // ersätt med giltig utdelning nedan
$txCsv = "Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Courtage;Valuta;ISIN;Resultat\n"
    . "2026-12-01;1111-2222;Köp;Volvo B;100;200,00;-20 000,00;0,00;SEK;SE0000115446;\n"
    . "2026-12-02;1111-2222;Utdelning;Volvo B;;;500,00;0,00;SEK;SE0000115446;\n"
    . "2026-12-03;1111-2222;Split;Volvo B;-100;;0,00;0,00;SEK;SE0000115446;\n"
    . "2026-12-03;1111-2222;Split;Volvo B Split;200;;0,00;0,00;SEK;SE0000999999;\n"
    . "2026-12-05;1111-2222;Sälj;Volvo B Split;-50;150,00;7 500,00;0,00;SEK;SE0000999999;2 500,00\n"
    . "2026-12-06;1111-2222;Köp;Apple Inc (Preliminär FX=1);10;100,00;-1 000,00;0,00;USD;US0378331005;\n"
    . "2026-12-07;1111-2222;Utländsk källskatt;Apple Inc;;;-150,00;0,00;USD;US0378331005;\n"
    . "2026-12-01;3333-4444;Köp;SAAB B;10;100,00;-1 000,00;0,00;SEK;SE0000112385;\n"
    . "2026-12-08;3333-4444;Sälj;SAAB B;-10;130,00;1 300,00;0,00;SEK;SE0000112385;300,00\n"
    . "2026-12-01;9999-0001;Köp;HEMLIG PENSION;50;500,00;-25 000,00;0,00;SEK;SE0000990001;\n"
    . "2026-12-02;8888-9999;Köp;OKÄND PENSION;20;300,00;-6 000,00;0,00;SEK;SE0000889999;\n";

file_put_contents($txCsvPath, "\xEF\xBB\xBF" . $txCsv);

$gate = new AvanzaAccountGate($pdo, $crypto);
$csvImporter = new AvanzaCsvImporter($pdo, $crypto, $gate);

// Steg 1: Första körningen ska pausa på okända konton (3333-4444 & 8888-9999)
$paused = $csvImporter->importFromTempFile($ctx, $txCsvPath, 'transaktioner.csv');
$assert($paused['status'] === 'AWAITING_ACCOUNT_GATE', 'AvanzaAccountGate pausade import i STAGING vid okända konton');
$assert(count($paused['unknown_accounts']) === 2 && is_file($txCsvPath), 'Staging-filen behölls för 2 okända konton (utan råa kontonr i svar)');
$assert((int) $pdo->query('SELECT COUNT(*) FROM investment_transactions')->fetchColumn() === 0, 'Inga transaktioner skrevs före Account Gate-beslut');

// Besluta: 3333-4444 = Familjekonto, 8888-9999 = Ignorera permanent
$decisions = [];
foreach ($paused['unknown_accounts'] as $u) {
    if (str_contains((string) $u['label_masked'], '4444')) {
        $decisions[] = [
            'account_number_bidx' => $u['account_number_bidx'],
            'action'              => 'ADD_FAMILY_ACCOUNT',
            'display_name'        => 'Avanza Barnspar',
        ];
    } else {
        $decisions[] = [
            'account_number_bidx' => $u['account_number_bidx'],
            'action'              => 'IGNORE_PERMANENT',
            'reason'              => 'Privat IPS',
        ];
    }
}

$resolved = $gate->resolveGateDecisions($ctx, (int) $paused['batch_id'], $decisions);
$receiptTx = $csvImporter->importFromTempFile($ctx, (string) $resolved['staging_path'], 'transaktioner.csv', (int) $paused['batch_id']);

$assert(!is_file($txCsvPath), 'Avanza transaktionsfil raderades omedelbart (@unlink) efter slutförd gate');
$assert($receiptTx['status'] === 'COMMITTED' && $receiptTx['inserted_new'] === 8, '8 giltiga transaktioner importerades (6 på 1111-2222 + 2 på 3333-4444)');
$assert($receiptTx['skipped_ignored_accounts'] === 2, '2 rader från ignorerade pensionskonton hoppades över helt');
$assert($receiptTx['quarantined_rows'] === 1, '1 preliminär utlandsaffär (FX=1.0) lades i karantän');

// Säkerställ att 0 spår av pensionskonton finns någonstans i databasen
$secretCount = (int) $pdo->query("SELECT COUNT(*) FROM investment_transactions WHERE raw_row_json LIKE '%HEMLIG PENSION%' OR raw_row_json LIKE '%OKÄND PENSION%'")->fetchColumn();
$secretAssetCount = (int) $pdo->query("SELECT COUNT(*) FROM family_assets WHERE name LIKE '%PENSION%'")->fetchColumn();
$assert($secretCount === 0 && $secretAssetCount === 0, 'Ignorerade pensionskonton lämnade 0 rader i investment_transactions och family_assets');

// Kontrollera karantänraden för FX=1.0
$qFxRow = $pdo->query("SELECT row_type, status, error_message FROM import_staging_rows WHERE family_id = 1")->fetch();
$assert(is_array($qFxRow) && $qFxRow['row_type'] === 'INVESTMENT_TX' && $qFxRow['status'] === 'QUARANTINE', 'Preliminär USD-affär med FX=1.0 hamnade i import_staging_rows (QUARANTINE)');

// Testa idempotent om-import (0 nya, 8 dubbletter, 2 ignorerade, 1 karantän)
$dupCsvPath = $tmpDir . '/test_avanza_dup_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($dupCsvPath, $txCsv);
$dupReceipt = $csvImporter->importFromTempFile($ctx, $dupCsvPath, 'transaktioner_dup.csv');
$assert(!is_file($dupCsvPath) && $dupReceipt['inserted_new'] === 0 && $dupReceipt['skipped_duplicates'] === 8, 'Överlappande Avanza-import gav 0 nya och 8 överhoppade dubbletter via Row_Hash');

// =============================================================================
// 2. CorporateActionEngine (Split + ISIN-byte Parent_Asset_ID + GAV + ACTIVE/EXITED)
// =============================================================================
$volvoNewId = (int) $pdo->query("SELECT id FROM family_assets WHERE family_id = 1 AND isin = 'SE0000999999'")->fetchColumn();
$volvoOldRow = $pdo->query("SELECT id, parent_asset_id, is_active FROM family_assets WHERE family_id = 1 AND isin = 'SE0000115446'")->fetch();
$assert(
    is_array($volvoOldRow) && (int) $volvoOldRow['parent_asset_id'] === $volvoNewId && (int) $volvoOldRow['is_active'] === 0,
    'CorporateActionEngine länkade automatiskt gammal ISIN till ny ISIN via parent_asset_id efter split'
);

$saabRow = $pdo->query("SELECT id, is_active FROM family_assets WHERE family_id = 1 AND isin = 'SE0000112385'")->fetch();
$assert(is_array($saabRow) && (int) $saabRow['is_active'] === 0, 'Helt sålt innehav (SAAB B) sattes till is_active = 0 (EXITED)');

$engine = new CorporateActionEngine($pdo);
$calc = $engine->recalculateForFamily(1, true);
$volvoState = $calc['positions_by_root_asset'][$volvoNewId] ?? null;
$assert(
    is_array($volvoState)
    && $volvoState['quantity'] === '150.000000'
    && $volvoState['avg_cost_sek'] === '100.000000'
    && $volvoState['realized_pnl_sek'] === '2500.00'
    && $volvoState['dividends_sek'] === '500.00',
    'CorporateActionEngine beräknade exakt antal (150), GAV efter 2:1 split (100,00 kr), realiserat (2 500 kr) & utdelning (500 kr)'
);

// =============================================================================
// 3. AvanzaPositionsImporter + PriceSyncService (mockad HTTP) + PortfolioOverviewService
// =============================================================================
$posCsvPath = $tmpDir . '/test_avanza_pos_' . bin2hex(random_bytes(4)) . '.csv';
$posCsv = "Konto;Namn;ISIN;Volym;GAV (SEK);Senaste kurs;Marknadsvärde;Valuta\n"
    . "1111-2222;Volvo B Split;SE0000999999;150;100,00;130,00;19 500,00;SEK\n"
    . "9999-0001;HEMLIG PENSION;SE0000990001;50;500,00;510,00;25 500,00;SEK\n";
file_put_contents($posCsvPath, mb_convert_encoding($posCsv, 'ISO-8859-1', 'UTF-8'));

$posImporter = new AvanzaPositionsImporter($pdo, $crypto, $gate);
$posReceipt = $posImporter->importFromTempFile($ctx, $posCsvPath, 'positioner.csv', '2026-12-15');
$assert(!is_file($posCsvPath), 'Avanza positioner.csv raderades omedelbart (@unlink)');
$assert($posReceipt['inserted_new'] === 1 && $posReceipt['skipped_ignored_accounts'] === 1, 'AvanzaPositionsImporter importerade 1 familjeposition och skippade 1 pensionsrad');

// Mockad PriceSyncService (Yahoo FX + Yahoo Chart)
$mockHttp = static function (string $url): ?string {
    if (str_contains($url, 'SEK=X') || str_contains($url, 'SEK%3DX')) {
        return json_encode(['chart' => ['result' => [['meta' => ['regularMarketPrice' => 10.95]]]]]);
    }
    if (str_contains($url, 'finance/search')) {
        return json_encode(['quotes' => [['symbol' => 'VOLV-B.ST']]]);
    }
    if (str_contains($url, 'VOLV-B.ST')) {
        return json_encode(['chart' => ['result' => [['meta' => ['regularMarketPrice' => 135.0, 'currency' => 'SEK', 'regularMarketTime' => strtotime('2026-12-15')]]]]]);
    }
    if (str_contains($url, 'OMXSPI')) {
        return json_encode(['chart' => ['result' => [['meta' => ['regularMarketPrice' => 985.0, 'currency' => 'SEK', 'regularMarketTime' => strtotime('2026-12-15')]]]]]);
    }
    return null;
};

$priceSync = new PriceSyncService($pdo, $mockHttp);
$syncRes = $priceSync->syncAll(true, '2026-12-15');
$assert($syncRes['fx_updated'] === 6 && $syncRes['assets_synced'] >= 2, 'PriceSyncService uppdaterade valutakurser och globala tillgångskurser (inkl. OMXSPI)');

// PortfolioOverviewService: översikt (endast aktiva) + EXITED + värdepappersdetalj
$overviewSvc = new PortfolioOverviewService($pdo);
$ovActive = $overviewSvc->getOverview(1, null, false);
$ovWithExited = $overviewSvc->getOverview(1, null, true);

$assert(
    count($ovActive['holdings']) === 1
    && $ovActive['holdings'][0]['market_value_sek'] === '20250.00'
    && $ovActive['holdings'][0]['unrealized_pnl_sek'] === '5250.00'
    && $ovActive['holdings'][0]['merged_child_count'] === 1,
    'PortfolioOverviewService slog ihop parent_asset_id och beräknade marknadsvärde (20 250 kr) & orealiserat (+5 250 kr)'
);
$assert(count($ovWithExited['holdings']) >= 2, 'PortfolioOverviewService inkluderar EXITED-innehav när includeExited = true');
$assert(count($ovActive['accounts_matrix']) === 2, 'Kontomatrisen innehåller enbart familjens 2 godkända Avanza-konton');

$detail = $overviewSvc->getAssetDetail(1, $volvoNewId);
$assert(
    count($detail['transactions']) === 5 && $detail['summary']['quantity'] === '150.000000',
    'getAssetDetail returnerar sammanslagen historik (5 transaktioner över gammal + ny ISIN)'
);

// =============================================================================
// 4. Textbaserade Avanza-kontonamn + LINK_EXISTING_ACCOUNT + utökade typer
// =============================================================================
$assert(
    $crypto->buildAvanzaAccountBlindIndex(1, '6328575') === $crypto->computeBlindIndex(1, 'Avanza', '6328575'),
    'buildAvanzaAccountBlindIndex använder numerisk normalisering för rena sifferkonton'
);
$assert(
    $crypto->buildAvanzaAccountBlindIndex(1, 'Mitt pensionsspar') === $crypto->buildAvanzaAccountBlindIndex(1, '  mitt   pensionsspar '),
    'buildAvanzaAccountBlindIndex normaliserar textalias skiftläges- och blankstegsokänsligt'
);
$assert(
    $crypto->formatAvanzaAccountLabel('6328575') === '****8575'
    && $crypto->formatAvanzaAccountLabel('Bilspar') === 'Bilspar',
    'formatAvanzaAccountLabel maskar siffror (****8575) och behåller textalias (Bilspar)'
);

$mixedCsvPath = $tmpDir . '/test_avanza_mixed_' . bin2hex(random_bytes(4)) . '.csv';
$mixedCsv = "Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Courtage;Valuta;ISIN;Resultat\n"
    . "2026-12-10;6328575;Köp;Investor B;20;290,00;-5 800,00;0,00;SEK;SE0000107419;\n"
    . "2026-12-11;6328575;Utbetalning aktielån;Investor B;;;12,50;0,00;SEK;SE0000107419;\n"
    . "2026-12-10;Mitt pensionsspar;Flytt från annat pensionsbolag;Privat pension;;;3 000,00;0,00;SEK;;\n"
    . "2026-12-11;Bilspar;Prelskatt utdelning;Volvo B;;;-45,00;0,00;SEK;SE0000115446;\n"
    . "2026-12-12;Bilspar;Värdepappersinsättning;Ericsson B;10;80,00;0,00;0,00;SEK;SE0000108656;\n"
    . "2026-12-13;Bilspar;Teckning likvid;Ericsson B;;;-500,00;0,00;SEK;SE0000108656;\n";

file_put_contents($mixedCsvPath, "\xEF\xBB\xBF" . $mixedCsv);

$mixedPaused = $csvImporter->importFromTempFile($ctx, $mixedCsvPath, 'transaktioner_mixed.csv');
$assert(
    $mixedPaused['status'] === 'AWAITING_ACCOUNT_GATE' && count($mixedPaused['unknown_accounts']) === 3,
    'AvanzaAccountGate pausar för blandade okända konton (6328575, Mitt pensionsspar, Bilspar) utan undantag'
);

$mixedDecisions = [];
foreach ($mixedPaused['unknown_accounts'] as $u) {
    $lbl = (string) $u['label_masked'];
    if ($lbl === '****8575') {
        $mixedDecisions[] = [
            'account_number_bidx' => $u['account_number_bidx'],
            'action'              => 'ADD_FAMILY_ACCOUNT',
            'display_name'        => 'Avanza 6328575',
        ];
    } elseif ($lbl === 'Mitt pensionsspar') {
        $mixedDecisions[] = [
            'account_number_bidx' => $u['account_number_bidx'],
            'action'              => 'IGNORE_PERMANENT',
            'reason'              => 'Privat pension (textalias)',
        ];
    } else {
        $mixedDecisions[] = [
            'account_number_bidx' => $u['account_number_bidx'],
            'action'              => 'LINK_EXISTING_ACCOUNT',
            'target_account_id'   => 20,
        ];
    }
}

$mixedResolved = $gate->resolveGateDecisions($ctx, (int) $mixedPaused['batch_id'], $mixedDecisions);
$mixedReceipt = $csvImporter->importFromTempFile(
    $ctx,
    (string) $mixedResolved['staging_path'],
    'transaktioner_mixed.csv',
    (int) $mixedPaused['batch_id']
);

$assert(!is_file($mixedCsvPath), 'Staging-filen raderades omedelbart efter blandad gate-slutföring');
$assert(
    $mixedReceipt['status'] === 'COMMITTED'
    && $mixedReceipt['inserted_new'] === 5
    && $mixedReceipt['skipped_ignored_accounts'] === 1,
    '5 transaktioner (6328575 + Bilspar->#20) importerades och 1 textpensionsrad hoppades över'
);

$acct20Check = $pdo->query('SELECT account_number_bidx, account_number_masked FROM accounts WHERE id = 20')->fetch();
$assert(
    is_array($acct20Check)
    && $acct20Check['account_number_bidx'] === $knownBidx
    && $acct20Check['account_number_masked'] === '****2222',
    'LINK_EXISTING_ACCOUNT ändrade inte kontots ursprungliga account_number_bidx eller maskade nummer'
);

$prelTaxRow = $pdo->query("SELECT canonical_behavior_code, account_id FROM investment_transactions WHERE broker_type_raw = 'Prelskatt utdelning' LIMIT 1")->fetch();
$lendRow = $pdo->query("SELECT canonical_behavior_code FROM investment_transactions WHERE broker_type_raw = 'Utbetalning aktielån' LIMIT 1")->fetch();
$secInRow = $pdo->query("SELECT canonical_behavior_code, account_id FROM investment_transactions WHERE broker_type_raw = 'Värdepappersinsättning' LIMIT 1")->fetch();
$subRow = $pdo->query("SELECT canonical_behavior_code FROM investment_transactions WHERE broker_type_raw = 'Teckning likvid' LIMIT 1")->fetch();
$assert(
    is_array($prelTaxRow) && $prelTaxRow['canonical_behavior_code'] === 'WITHHOLDING_TAX' && (int) $prelTaxRow['account_id'] === 20
    && is_array($lendRow) && $lendRow['canonical_behavior_code'] === 'LENDING_INTEREST'
    && is_array($secInRow) && $secInRow['canonical_behavior_code'] === 'SECURITY_TRANSFER' && (int) $secInRow['account_id'] === 20
    && is_array($subRow) && $subRow['canonical_behavior_code'] === 'SUBSCRIPTION',
    'Nya Avanza-transaktionstyper (Prelskatt utdelning, Utbetalning aktielån, Värdepappersinsättning, Teckning likvid) mappades korrekt'
);

$rawLeakCount = (int) $pdo->query("SELECT COUNT(*) FROM investment_transactions WHERE raw_row_json LIKE '%pensionsspar%'")->fetchColumn();
$assetLeakCount = (int) $pdo->query("SELECT COUNT(*) FROM family_assets WHERE name LIKE '%Privat pension%'")->fetchColumn();
$assert($rawLeakCount === 0 && $assetLeakCount === 0, 'Textbaserat pensionskonto (Mitt pensionsspar) lämnade 0 rader i investment_transactions och family_assets');

// Andra importen ska auto-matcha samtliga tre konton direkt utan ny paus
$reimportPath = $tmpDir . '/test_avanza_reimport_' . bin2hex(random_bytes(4)) . '.csv';
$reimportCsv = "Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Courtage;Valuta;ISIN;Resultat\n"
    . "2026-12-14;Bilspar;Preliminärskatt kapitalränta;Konto;;;-15,00;0,00;SEK;;\n"
    . "2026-12-14;6328575;Byte värdepapper;Investor B;0;;0,00;0,00;SEK;SE0000107419;\n"
    . "2026-12-14;Mitt pensionsspar;Swish insättning;Pension;;;1 000,00;0,00;SEK;;\n";
file_put_contents($reimportPath, "\xEF\xBB\xBF" . $reimportCsv);

$reimportReceipt = $csvImporter->importFromTempFile($ctx, $reimportPath, 'transaktioner_reimport.csv');
$assert(!is_file($reimportPath), 'Andra Avanza-filen raderades omedelbart efter auto-matchad import');
$assert(
    $reimportReceipt['status'] === 'COMMITTED'
    && $reimportReceipt['inserted_new'] === 2
    && $reimportReceipt['skipped_ignored_accounts'] === 1,
    'Nästa import auto-matchade Bilspar (alias), 6328575 (nytt konto) och skippade Mitt pensionsspar utan gate-paus'
);

// =============================================================================
// 5. Prioritetsregel mot dubbelräkning (manuell snapshot vs Avanza-import),
//    Avanza-vy i TransactionService och Rollback av Avanza-batcher
// =============================================================================
$acct30Num = '5555-6666';
$acct30Bidx = $crypto->buildAvanzaAccountBlindIndex(1, $acct30Num);
$pdo->prepare(
    "INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_enc, account_number_bidx, account_number_masked, opening_balance_sek, opening_balance_date, is_active)
     VALUES (30, 1, 'INVESTMENT', 'Avanza', 'Avanza Test 100k', :enc, :bidx, '****6666', '100000.00', '2026-12-01', 1)"
)->execute([
    ':enc'  => $crypto->encryptAccountNumber(1, $acct30Num),
    ':bidx' => $acct30Bidx,
]);
$pdo->exec(
    "INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source, import_batch_id, note)
     VALUES (1, 30, '2026-12-05', '100000.00', 'MANUAL', NULL, 'Manuellt saldosnapshot före Avanza-import')"
);

$findAcctMatrix = static function (array $overview, int $targetAid): ?array {
    foreach ($overview['accounts_matrix'] ?? [] as $m) {
        if ((int) $m['id'] === $targetAid) {
            return $m;
        }
    }
    return null;
};

// 5.1 Före import: manuellt snapshot ska gälla (100 000 kr)
$preOv = $overviewSvc->getOverview(1, 30, false);
$preMat30 = $findAcctMatrix($preOv, 30);
$assert(
    is_array($preMat30)
    && $preMat30['has_imported_data'] === false
    && $preMat30['valuation_source'] === 'MANUAL_SNAPSHOT'
    && $preMat30['total_value_sek'] === '100000.00',
    'Före Avanza-import visar kontomatrisen manuellt saldosnapshot (100 000,00 kr)'
);

// 5.2 Importera positioner.csv värda exakt 100 000 kr -> totalsaldo ska fortfarande vara 100 000 kr (INTE 200 000 kr)
$pos100kPath = $tmpDir . '/test_avanza_pos100k_' . bin2hex(random_bytes(4)) . '.csv';
$pos100kCsv = "Konto;Namn;ISIN;Volym;GAV (SEK);Senaste kurs;Marknadsvärde;Valuta\n"
    . "5555-6666;Handelsbanken A;SE0007100599;100;1000,00;1000,00;100 000,00;SEK\n";
file_put_contents($pos100kPath, "\xEF\xBB\xBF" . $pos100kCsv);
$pos100kReceipt = $posImporter->importFromTempFile($ctx, $pos100kPath, 'pos_100k.csv', '2026-12-15');
$assert(!is_file($pos100kPath) && $pos100kReceipt['status'] === 'COMMITTED', 'Positioner.csv (100 000 kr) importerades och filen raderades');

$postPosOv = $overviewSvc->getOverview(1, 30, false);
$postPosMat30 = $findAcctMatrix($postPosOv, 30);
$assert(
    is_array($postPosMat30)
    && $postPosMat30['has_imported_data'] === true
    && $postPosMat30['market_value_sek'] === '100000.00'
    && $postPosMat30['cash_balance_sek'] === '0.00'
    && $postPosMat30['total_value_sek'] === '100000.00'
    && $postPosOv['kpis']['total_portfolio_value_sek'] === '100000.00',
    'Manuellt snapshot (100k) + positioner.csv (100k) ger exakt 100 000,00 kr totalt (ingen dubbelräkning)'
);

// 5.3 Importera transaktioner.csv (Insättning +100 000, Köp -100 000) -> totalsaldo 100 000 kr (0 kr likvid)
$tx100kPath = $tmpDir . '/test_avanza_tx100k_' . bin2hex(random_bytes(4)) . '.csv';
$tx100kCsv = "Datum;Konto;Typ av transaktion;Värdepapper/beskrivning;Antal;Kurs;Belopp;Courtage;Valuta;ISIN;Resultat\n"
    . "2026-12-01;5555-6666;Insättning;;;;100 000,00;0,00;SEK;;\n"
    . "2026-12-02;5555-6666;Köp;Handelsbanken A;100;1000,00;-100 000,00;0,00;SEK;SE0007100599;\n";
file_put_contents($tx100kPath, "\xEF\xBB\xBF" . $tx100kCsv);
$tx100kReceipt = $csvImporter->importFromTempFile($ctx, $tx100kPath, 'tx_100k.csv');
$assert($tx100kReceipt['status'] === 'COMMITTED' && $tx100kReceipt['inserted_new'] === 2, 'Avanza transaktioner.csv (Insättning + Köp) importerades');

$postTxOv = $overviewSvc->getOverview(1, 30, false);
$postTxMat30 = $findAcctMatrix($postTxOv, 30);
$assert(
    is_array($postTxMat30)
    && $postTxMat30['valuation_source'] === 'IMPORTED_TRANSACTIONS'
    && $postTxMat30['market_value_sek'] === '100000.00'
    && $postTxMat30['cash_balance_sek'] === '0.00'
    && $postTxMat30['total_value_sek'] === '100000.00',
    'Efter transaktionsimport kvarstår totalvärde 100 000,00 kr utan att opening_balance_sek/snapshot dubblas'
);

// 5.4 Idempotent omimport -> 0 nya rader, oförändrat saldo
$tx100kReimportPath = $tmpDir . '/test_avanza_tx100k_re_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($tx100kReimportPath, "\xEF\xBB\xBF" . $tx100kCsv);
$tx100kReReceipt = $csvImporter->importFromTempFile($ctx, $tx100kReimportPath, 'tx_100k_re.csv');
$postReOv = $overviewSvc->getOverview(1, 30, false);
$postReMat30 = $findAcctMatrix($postReOv, 30);
$assert(
    $tx100kReReceipt['inserted_new'] === 0
    && $tx100kReReceipt['skipped_duplicates'] === 2
    && is_array($postReMat30)
    && $postReMat30['total_value_sek'] === '100000.00',
    'Idempotent omimport av Avanza-fil ger 0 nya rader och oförändrat saldo (100 000,00 kr)'
);

// 5.5 TransactionService vid filtrering på INVESTMENT-konto -> skrivskyddade värdepappersposter
$txService = new TransactionService($pdo);
$invListRes = $txService->listTransactions(1, ['account_id' => 30]);
$assert(
    ($invListRes['mode'] ?? '') === 'INVESTMENT'
    && count($invListRes['transactions'] ?? []) === 2
    && ($invListRes['transactions'][0]['is_investment'] ?? false) === true
    && ($invListRes['transactions'][0]['read_only'] ?? false) === true
    && (int) ($invListRes['counts']['all'] ?? -1) === 0,
    'TransactionService returnerar skrivskyddade Avanza-transaktioner vid filtrering på INVESTMENT-konto utan att påverka budgeträknare'
);

// 5.6 Rollback av Avanza-batcher -> raderar investeringstransaktioner/positionssnapshots och återgår till manuellt snapshot
$bankImportSvc = new BankImportService($pdo, $crypto);
$rbTx = $bankImportSvc->rollbackBatch($ctx, (int) $tx100kReceipt['batch_id']);
$rbPos = $bankImportSvc->rollbackBatch($ctx, (int) $pos100kReceipt['batch_id']);

$txLeft30 = (int) $pdo->query('SELECT COUNT(*) FROM investment_transactions WHERE family_id = 1 AND account_id = 30')->fetchColumn();
$posLeft30 = (int) $pdo->query('SELECT COUNT(*) FROM position_snapshots WHERE family_id = 1 AND account_id = 30')->fetchColumn();
$afterRbOv = $overviewSvc->getOverview(1, 30, false);
$afterRbMat30 = $findAcctMatrix($afterRbOv, 30);
$assert(
    $rbTx['status'] === 'ROLLED_BACK'
    && (int) $rbTx['deleted_investment_transactions'] === 2
    && $rbPos['status'] === 'ROLLED_BACK'
    && (int) $rbPos['deleted_position_snapshots'] === 1
    && $txLeft30 === 0
    && $posLeft30 === 0
    && is_array($afterRbMat30)
    && $afterRbMat30['has_imported_data'] === false
    && $afterRbMat30['valuation_source'] === 'MANUAL_SNAPSHOT'
    && $afterRbMat30['total_value_sek'] === '100000.00',
    'Rollback av Avanza-batcher raderade transaktioner & snapshots och föll rent tillbaka på manuellt snapshot (100 000,00 kr)'
);

// =============================================================================
// 6. Fonder (Typ = FUND) + implicerad NAV-beräkning från Avanza positioner.csv
// =============================================================================
$fundPosPath = $tmpDir . '/test_avanza_funds_' . bin2hex(random_bytes(4)) . '.csv';
$fundPosCsv = "Kontonummer;Namn;Kortnamn;Volym;Marknadsvärde;GAV (SEK);GAV;Valuta;Land;ISIN;Marknad;Typ\n"
    . "5555-6666;Tele2 B;TEL2 B;73;12107,05;150,00;150,00;SEK;SE;SE0005190238;XSTO;STOCK\n"
    . "5555-6666;Spiltan Räntefond Sverige;Spiltan Räntefond Sverige;258,99065;39700,68;135,14;135,14;SEK;SE;SE0002152140;FUND;FUND\n";
file_put_contents($fundPosPath, "\xEF\xBB\xBF" . $fundPosCsv);

$fundPosReceipt = $posImporter->importFromTempFile($ctx, $fundPosPath, 'positioner_fonder.csv', '2026-12-15');
$assert(
    !is_file($fundPosPath) && $fundPosReceipt['status'] === 'COMMITTED' && $fundPosReceipt['inserted_new'] === 2,
    'Avanza positioner.csv med både STOCK (Tele2 B) och FUND (Spiltan Räntefond Sverige) importerades utan SQL-fel'
);

$spiltanGlobal = $pdo->query("SELECT id, ticker, asset_type, exchange FROM global_assets WHERE isin = 'SE0002152140' LIMIT 1")->fetch();
$spiltanDaily = $pdo->prepare("SELECT close_price, source FROM daily_prices WHERE global_asset_id = :gid AND price_date = '2026-12-15' LIMIT 1");
$spiltanDaily->execute([':gid' => (int) ($spiltanGlobal['id'] ?? 0)]);
$spiltanPriceRow = $spiltanDaily->fetch();

$assert(
    is_array($spiltanGlobal)
    && $spiltanGlobal['asset_type'] === 'FUND'
    && $spiltanGlobal['ticker'] === null
    && $spiltanGlobal['exchange'] === 'FUND',
    'Spiltan Räntefond Sverige fick asset_type = FUND och säker ticker = NULL (trots 25 tecken långt Kortnamn)'
);
$assert(
    is_array($spiltanPriceRow)
    && $spiltanPriceRow['source'] === 'AVANZA_POSITION'
    && $spiltanPriceRow['close_price'] === '153.290000',
    'Implicerad NAV-kurs (39700,68 / 258,99065 = 153,2900 kr) sparades i daily_prices som AVANZA_POSITION'
);

$fundOv = $overviewSvc->getOverview(1, 30, false);
$holdingsByIsin = [];
foreach ($fundOv['holdings'] as $h) {
    if (!empty($h['isin'])) {
        $holdingsByIsin[(string) $h['isin']] = $h;
    }
}
$spiltanHold = $holdingsByIsin['SE0002152140'] ?? null;
$tele2Hold = $holdingsByIsin['SE0005190238'] ?? null;

$assert(
    is_array($spiltanHold)
    && $spiltanHold['asset_type'] === 'FUND'
    && $spiltanHold['market_value_sek'] === '39700.68'
    && $spiltanHold['current_price_sek'] === '153.29'
    && $spiltanHold['unrealized_pnl_sek'] === '4700.68',
    'PortfolioOverviewService beräknade Spiltan Räntefond Sverige till exakt 39 700,68 kr (kurs 153,29 kr, orealiserat +4 700,68 kr)'
);
$assert(
    is_array($tele2Hold)
    && $tele2Hold['market_value_sek'] === '12107.05'
    && $tele2Hold['current_price_sek'] === '165.85',
    'PortfolioOverviewService beräknade Tele2 B till exakt 12 107,05 kr (kurs 165,85 kr)'
);

// Misslyckad extern kurssynk får aldrig skriva 0.00 eller förstöra fondvärdet
$failingHttp = static fn (string $url): ?string => null;
$failingSync = new PriceSyncService($pdo, $failingHttp);
$failingSync->syncAll(true, '2026-12-16');

$zeroPricesCount = (int) $pdo->query('SELECT COUNT(*) FROM daily_prices WHERE (close_price + 0) <= 0')->fetchColumn();
$assert($zeroPricesCount === 0, 'PriceSyncService skriver aldrig 0.00 eller negativa värden till daily_prices vid misslyckad extern hämtning');

// Även om en 0.00-kurs av misstag skulle finnas i daily_prices ska position_snapshots ha företräde framför 0
$pdo->prepare(
    "INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source)
     VALUES (:gid, '2026-12-17', '0.000000', 'SEK', 'BROKEN_SOURCE')"
)->execute([':gid' => (int) $spiltanGlobal['id']]);

$afterBrokenOv = $overviewSvc->getOverview(1, 30, false);
$spiltanAfterBroken = null;
foreach ($afterBrokenOv['holdings'] as $h) {
    if (($h['isin'] ?? '') === 'SE0002152140') {
        $spiltanAfterBroken = $h;
        break;
    }
}
$assert(
    is_array($spiltanAfterBroken)
    && $spiltanAfterBroken['market_value_sek'] === '39700.68'
    && $spiltanAfterBroken['current_price_sek'] === '153.29',
    'PortfolioOverviewService ignorerar 0.00-rader i daily_prices och bevarar fondens värde (39 700,68 kr)'
);

// =============================================================================
// 7. Index = 100-rebasering & Tidsspannsfilter (Graf + Kontomatris, v2.8.0)
// =============================================================================
$pdo->exec("DELETE FROM investment_performance_snapshots WHERE family_id = 1");
// Hämta befintlig OMXSPI-tillgång (eller skapa om den saknas) och seed:a kurser över flera månader
$omxGid = (int) $pdo->query("SELECT id FROM global_assets WHERE ticker = 'OMXSPI' OR isin = 'SE0000744195' LIMIT 1")->fetchColumn();
if ($omxGid <= 0) {
    $pdo->exec("INSERT INTO global_assets (id, isin, ticker, name, asset_type, currency, exchange) VALUES (9001, 'SE0000744195', 'OMXSPI', 'OMX Stockholm PI', 'INDEX', 'SEK', 'XSTO')");
    $omxGid = 9001;
}
$pdo->prepare("DELETE FROM daily_prices WHERE global_asset_id = :gid")->execute([':gid' => $omxGid]);
$insOmx = $pdo->prepare("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES (:gid, :dt, :px, 'SEK', 'TEST')");
foreach ([
    '2026-01-02' => '900.000000',
    '2026-11-15' => '1000.000000',
    '2026-12-01' => '1050.000000',
    '2026-12-15' => '1100.000000',
] as $dt => $px) {
    $insOmx->execute([':gid' => $omxGid, ':dt' => $dt, ':px' => $px]);
}

// Skapa konto 31 (utan historik: bara 1 snapshot) för 0-divisionsskydd
$pdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, opening_balance_sek, is_active)
            VALUES (31, 1, 'INVESTMENT', 'Avanza', 'Nytt Likvidkonto', '****7777', '25000.00', 1)");

// Seed snapshots för familjetotal (account_id NULL) & konto 30 där t0 redan har upparbetad vinst (twr_index = 118.50)
// Under december sätts +20 000 kr in (cost ökar från 100k till 120k), medan orealiserat ökar från +18 500 till +24 500 (+6 000 kr avkastning)
$pdo->exec("INSERT INTO investment_performance_snapshots (family_id, account_id, snapshot_date, total_market_value_sek, total_cost_basis_sek, net_deposits_sek, realized_pnl_sek, unrealized_pnl_sek, dividends_sek, fees_sek, taxes_sek, twr_index) VALUES
    (1, NULL, '2026-01-02', '100000.00', '100000.00', '100000.00', '0.00', '0.00', '0.00', '0.00', '0.00', '100.000000'),
    (1, NULL, '2026-11-15', '118500.00', '100000.00', '100000.00', '0.00', '18500.00', '0.00', '0.00', '0.00', '118.500000'),
    (1, NULL, '2026-12-01', '142200.00', '120000.00', '120000.00', '0.00', '22200.00', '0.00', '0.00', '0.00', '121.000000'),
    (1, NULL, '2026-12-15', '144500.00', '120000.00', '120000.00', '0.00', '24500.00', '0.00', '0.00', '0.00', '130.350000'),
    (1, 30, '2026-01-02', '100000.00', '100000.00', '100000.00', '0.00', '0.00', '0.00', '0.00', '0.00', '100.000000'),
    (1, 30, '2026-11-15', '118500.00', '100000.00', '100000.00', '0.00', '18500.00', '0.00', '0.00', '0.00', '118.500000'),
    (1, 30, '2026-12-01', '142200.00', '120000.00', '120000.00', '0.00', '22200.00', '0.00', '0.00', '0.00', '121.000000'),
    (1, 30, '2026-12-15', '144500.00', '120000.00', '120000.00', '0.00', '24500.00', '0.00', '0.00', '0.00', '130.350000'),
    (1, 31, '2026-12-15', '25000.00', '0.00', '25000.00', '0.00', '0.00', '0.00', '0.00', '0.00', '100.000000')");

// CUSTOM intervall 2026-11-15 .. 2026-12-15 (portföljen har redan +18.5 % vid start!)
$customOv = $overviewSvc->getOverview(1, null, false, null, 1, 'exclude', null, 'CUSTOM', '2026-11-15', '2026-12-15');
$perfCustom = $customOv['performance_series'];
$assert(
    count($perfCustom['labels']) === 3
    && $perfCustom['portfolio_pct'][0] === 0.0
    && $perfCustom['omxspi_pct'][0] === 0.0
    && $perfCustom['portfolio_pct'][2] === 10.0
    && $perfCustom['omxspi_pct'][2] === 10.0
    && $perfCustom['portfolio_index'][0] === 100.0
    && $perfCustom['omxspi_index'][0] === 100.0
    && $perfCustom['portfolio_index'][2] === 110.0
    && $perfCustom['omxspi_index'][2] === 110.0
    && $perfCustom['portfolio_return_pct'] === '10.00'
    && $perfCustom['omxspi_return_pct'] === '10.00'
    && (float) $perfCustom['portfolio_return_pct'] === $perfCustom['portfolio_pct'][2]
    && (float) $perfCustom['omxspi_return_pct'] === $perfCustom['omxspi_pct'][2],
    'CUSTOM 2026-11-15..2026-12-15 omindexerar både portfölj och OMXSPI till exakt 0,00 % vid start och +10,00 % vid slut (bakåtkompatibelt Index = 100)'
);

// Kontrollera kontomatrisens kassaflödesjusterade periodavkastning (kronor = +6 000 kr, procent = kedjelänkad TWR +10,00 % exakt som grafen)
$matById = [];
foreach ($customOv['accounts_matrix'] as $m) {
    $matById[(int) $m['id']] = $m;
}
$assert(
    isset($matById[30], $matById[31])
    && $matById[30]['period_has_history'] === true
    && $matById[30]['period_return_sek'] === '6000.00'
    && $matById[30]['period_return_pct'] === '10.00'
    && $matById[30]['period_label'] === '2026-11-15 – 2026-12-15',
    'Kontomatrisen justerar för +20 000 kr insättning (period_return_sek = 6 000,00 kr, TWR = +10,00 % exakt som grafen)'
);
$assert(
    $matById[31]['period_has_history'] === false
    && $matById[31]['period_return_sek'] === '0.00'
    && $matById[31]['period_return_pct'] === '0.00',
    'Konto med endast 1 snapshot i perioden returnerar 0,00 kr / 0,00 % utan division med noll'
);

// ALL & YTD startar också alltid i exakt 0.00 % (bakåtkompatibelt Index = 100.00)
$allOv = $overviewSvc->getOverview(1, 30, false, null, 1, 'exclude', null, 'ALL');
$assert(
    $allOv['performance_series']['portfolio_pct'][0] === 0.0
    && $allOv['performance_series']['omxspi_pct'][0] === 0.0
    && $allOv['performance_series']['portfolio_index'][0] === 100.0
    && $allOv['performance_series']['omxspi_index'][0] === 100.0
    && $allOv['period_info']['period'] === 'ALL',
    'ALL-läge för enskilt konto (id=30) startar på exakt 0,00 % (och Index = 100,00) för både portfölj och OMXSPI'
);

// Ogiltigt CUSTOM-intervall (from > to) kastar InvalidArgumentException
$badPeriodThrew = false;
try {
    $overviewSvc->getOverview(1, null, false, null, 1, 'exclude', null, 'CUSTOM', '2026-12-31', '2026-01-01');
} catch (InvalidArgumentException) {
    $badPeriodThrew = true;
}
$assert($badPeriodThrew, 'Ogiltigt CUSTOM-intervall (from_date > to_date) kastar InvalidArgumentException');

// =============================================================================
// 8. Okalen-layout på /investments: 5 KPI-kort, 12-kolumners Kapitalmatris,
//    compare_date/value_date & klickbar kontofiltrering (v2.12.0)
// =============================================================================
$v212Ov = $overviewSvc->getOverview(1, null, false, null, 1, 'exclude', null, 'ALL', null, null, '2026-11-15', '2026-12-15');
$k12 = $v212Ov['kpis'];
$tm12 = $v212Ov['timeline_meta'] ?? [];
$matTotals = $v212Ov['accounts_matrix_totals'] ?? [];

$requiredKpiKeys = [
    'total_portfolio_value_sek', 'total_market_value_sek', 'cash_balance_sek',
    'invested_share_pct', 'cash_share_pct', 'all_reconciled',
    'portfolio_value_delta_sek', 'portfolio_value_delta_pct',
    'holdings_value_delta_sek', 'holdings_value_delta_pct',
    'cash_delta_sek', 'cash_delta_pct',
    'total_return_accum_sek', 'total_return_accum_pct',
    'period_return_sek', 'period_return_pct', 'period_omxspi_return_pct',
    'alpha_vs_omxspi_pct_pts',
];
$allKpisPresent = true;
foreach ($requiredKpiKeys as $kk) {
    if (!array_key_exists($kk, $k12)) {
        $allKpisPresent = false;
    }
}
$assert(
    $allKpisPresent
    && $k12['period_return_pct'] === '10.00'
    && $k12['period_omxspi_return_pct'] === '10.00'
    && $k12['alpha_vs_omxspi_pct_pts'] === '0.00',
    'PortfolioOverviewService returnerar alla 5 KPI-kortets fält inkl. alpha_vs_omxspi_pct_pts (0,00 %-enh)'
);

$requiredMatCols = [
    'deposited_sek', 'withdrawn_sek', 'transferred_sek', 'realized_sek',
    'dividends_sek', 'tax_fees_sek', 'interest_sek', 'other_sek',
    'invested_sek', 'cash_balance_sek', 'market_value_sek', 'total_value_sek',
];
$matColsOk = count($v212Ov['accounts_matrix']) >= 1;
foreach ($v212Ov['accounts_matrix'] as $mr) {
    foreach ($requiredMatCols as $mc) {
        if (!array_key_exists($mc, $mr)) {
            $matColsOk = false;
        }
    }
    if (!array_key_exists('is_reconciled', $mr) || !array_key_exists('reconciled_status', $mr)) {
        $matColsOk = false;
    }
}
foreach ($requiredMatCols as $mc) {
    if (!array_key_exists($mc, $matTotals)) {
        $matColsOk = false;
    }
}
$assert(
    $matColsOk && (int) ($matTotals['account_count'] ?? 0) === count($v212Ov['accounts_matrix']),
    'Kontomatrisen och accounts_matrix_totals innehåller samtliga 12 kapitalkolumner + avstämningsstatus'
);

$presetIds = array_map(static fn (array $p): string => (string) ($p['id'] ?? ''), $tm12['presets'] ?? []);
$assert(
    ($tm12['compare_date'] ?? '') === '2026-11-15'
    && ($tm12['value_date'] ?? '') === '2026-12-15'
    && $presetIds === ['1D', '1V', '1M', 'YTD', '1Y', 'ALL']
    && !in_array('BOARD_MEETING', $presetIds, true),
    'timeline_meta returnerar compare_date/value_date och snabbval 1D–Allt utan BOARD_MEETING'
);

$v212Acc = $overviewSvc->getOverview(1, 30, false, null, 1, 'exclude', null, 'ALL', null, null, '2026-11-15', '2026-12-15');
$assert(
    $v212Acc['performance_series']['portfolio_pct'][0] === 0.0
    && $v212Acc['performance_series']['omxspi_pct'][0] === 0.0
    && $v212Acc['performance_series']['portfolio_return_pct'] === '10.00'
    && count($v212Acc['performance_series']['full_series']['labels'] ?? []) === 4,
    'Kontofiltrerad overview (account_id=30, compare_date=2026-11-15) omindexerar till 0,0 % och skickar full_series (4 pkt)'
);

$badCmpThrew = false;
try {
    $overviewSvc->getOverview(1, null, false, null, 1, 'exclude', null, 'ALL', null, null, '2026-12-20', '2026-12-01');
} catch (InvalidArgumentException) {
    $badCmpThrew = true;
}
$assert($badCmpThrew, 'Ogiltig compare_date > value_date kastar InvalidArgumentException');

// Statisk kontroll av public/assets/investments.js
$invJsSrc = (string) file_get_contents(dirname(__DIR__) . '/public/assets/investments.js');
$assert(
    str_contains($invJsSrc, 'window.MinEkonomiInvestments')
    && !preg_match('/^\s*(import|export)\s/m', $invJsSrc),
    'investments.js använder strikt Vanilla JS IIFE utan ES-moduler'
);
$assert(
    str_contains($invJsSrc, 'Exkl. pension') && str_contains($invJsSrc, 'Inkl. pension') && str_contains($invJsSrc, 'Endast pension')
    && str_contains($invJsSrc, '+ Ny köpkandidat') && str_contains($invJsSrc, 'Importera fil (CSV / PDF)')
    && str_contains($invJsSrc, 'Synka kurser nu') && str_contains($invJsSrc, 'Alla familjekonton')
    && str_contains($invJsSrc, 'Sök bolag, sektor, ISIN'),
    'investments.js behåller översta kontrollraden och innehavstabellens huvud intakta'
);
$assert(
    str_contains($invJsSrc, 'inv-compare-date') && str_contains($invJsSrc, 'inv-value-date')
    && str_contains($invJsSrc, 'inv-timeline-slider-start') && str_contains($invJsSrc, 'inv-timeline-slider-end')
    && str_contains($invJsSrc, 'Totalt portföljvärde') && str_contains($invJsSrc, 'Innehavsvärde')
    && str_contains($invJsSrc, 'Kassa / Kontosaldo') && str_contains($invJsSrc, 'Total avkastning SEK')
    && str_contains($invJsSrc, 'Benchmark Alpha vs. OMXSPI')
    && str_contains($invJsSrc, 'Historisk utveckling vs. OMXSPI') && str_contains($invJsSrc, 'chart-clear-account-pill')
    && str_contains($invJsSrc, 'Konton – Kassa &amp; Kapitalmatris') && str_contains($invJsSrc, 'data-acc-view="cards"')
    && str_contains($invJsSrc, 'data-select-account') && str_contains($invJsSrc, 'data-clear-account-filter'),
    'investments.js innehåller tidslinjepanel, 5 KPI-kort, fullbreddsgraf med kontofilter-pill och klickbar kapitalmatris'
);
$assert(
    stripos($invJsSrc, 'styrelsemöte') === false
    && stripos($invJsSrc, 'board_meeting') === false
    && stripos($invJsSrc, 'SHB 260') === false
    && stripos($invJsSrc, 'bolagskostnader') === false,
    'investments.js innehåller inga styrelsemötes-, SHB- eller bolagskostnadsrester från Okalen'
);

// Statisk kontroll: declare(strict_types=1) & 0 dubbla :param i ändrade PHP-filer
$p212Files = [
    dirname(__DIR__) . '/src/Services/Investments/CorporateActionEngine.php',
    dirname(__DIR__) . '/src/Services/Investments/PortfolioOverviewService.php',
    dirname(__DIR__) . '/public/api/investments/overview.php',
];
$p212Strict = true;
$p212Dups = [];
foreach ($p212Files as $pf) {
    $ps = (string) file_get_contents($pf);
    if (!str_contains($ps, 'declare(strict_types=1);')) {
        $p212Strict = false;
    }
    if (preg_match_all("/->prepare\\s*\\(\\s*(['\"])((?:\\\\.|(?!\\1).)*)\\1/s", $ps, $pmAll, PREG_SET_ORDER)) {
        foreach ($pmAll as $m) {
            if (preg_match_all('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)\b/', $m[2], $pm)) {
                foreach (array_count_values($pm[1]) as $pName => $cnt) {
                    if ($cnt > 1) {
                        $p212Dups[] = basename($pf) . '::' . $pName;
                    }
                }
            }
        }
    }
}
$assert($p212Strict && $p212Dups === [], 'CorporateActionEngine, PortfolioOverviewService och overview.php har declare(strict_types=1) och 0 dubbla :param');

// =============================================================================
// 9. Del 2 av Okalen-layout (v2.13.0): 10-kolumners innehav, lokal valuta/GAV,
//    JMF-kolumn, Portföljallokering & Totalt värdeskapande (Totalt / Per år)
// =============================================================================
$fxHoldGid = 9050;
$pdo->exec("DELETE FROM daily_prices WHERE global_asset_id = {$fxHoldGid}");
$pdo->exec("DELETE FROM fx_rates WHERE base_currency = 'EUR'");
$pdo->exec("INSERT INTO global_assets (id, isin, ticker, name, asset_type, currency, exchange) VALUES ({$fxHoldGid}, 'IE00TEST0001', 'EUTEST', 'Euro Tech ETF', 'ETF', 'EUR', 'XETR')");
$pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate, source) VALUES ('EUR', 'SEK', '2026-11-15', '10.000000', 'TEST')");
$pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate, source) VALUES ('EUR', 'SEK', '2026-12-15', '11.000000', 'TEST')");
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES ({$fxHoldGid}, '2026-11-15', '100.000000', 'EUR', 'TEST')");
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES ({$fxHoldGid}, '2026-12-15', '110.000000', 'EUR', 'TEST')");
$pdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, isin, ticker, name, asset_type, currency, is_active) VALUES (950, 1, {$fxHoldGid}, 'IE00TEST0001', 'EUTEST', 'Euro Tech ETF', 'ETF', 'EUR', 1)");
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, price_native, amount_sek, fx_rate, currency, intra_day_seq, row_hash, is_quarantined)
    VALUES (1, 30, 950, '2026-11-10', 'Köp', 'BUY', '10.000000', '100.000000', '-11000.00', '11.000000', 'EUR', 1, 'hash_eutest_buy_v213', 0)");
$pdo->exec("INSERT INTO investment_transactions (family_id, account_id, family_asset_id, transaction_date, broker_type_raw, canonical_behavior_code, quantity, price_native, amount_sek, fx_rate, currency, intra_day_seq, row_hash, is_quarantined)
    VALUES (1, 30, 950, '2026-12-01', 'Utdelning', 'DIVIDEND', '10.000000', '5.000000', '550.00', '11.000000', 'SEK', 1, 'hash_eutest_div_v213', 0)");

$v213Ov = $overviewSvc->getOverview(1, 30, false, 'ACTIVE', 1, 'exclude', null, 'ALL', null, null, '2026-11-15', '2026-12-15');
$euRow = null;
foreach ($v213Ov['holdings'] as $hh) {
    if (($hh['isin'] ?? '') === 'IE00TEST0001') {
        $euRow = $hh;
        break;
    }
}
$assert(
    is_array($euRow)
    && $euRow['price_native'] === '110.00'
    && $euRow['currency'] === 'EUR'
    && $euRow['fx_rate_to_sek'] === '11.000000'
    && $euRow['gav_sek'] === '1100.00'
    && $euRow['gav_native'] === '100.00'
    && $euRow['dividends_sek'] === '550.00'
    && $euRow['jmf_change_pct'] === '21.00'
    && $euRow['jmf_change_sek'] === '2100.00'
    && array_key_exists('realized_sek', $euRow)
    && array_key_exists('unrealized_sek', $euRow)
    && array_key_exists('portfolio_weight_pct', $euRow),
    'v2.13.0 holding-rad berikas med lokal kurs, FX (11,00), lokal GAV (100,00 EUR), utdelning (550,00 kr) och JMF (+21,00 % / +2 100,00 kr)'
);

$alloc213 = $v213Ov['allocation'] ?? [];
$allocHoldSum = 0.0;
foreach ($alloc213['holdings_only'] ?? [] as $sl) {
    $allocHoldSum += (float) ($sl['weight_pct'] ?? 0);
}
$allocWithCashSum = 0.0;
$hasCashSlice = false;
foreach ($alloc213['with_cash'] ?? [] as $sl) {
    $allocWithCashSum += (float) ($sl['weight_pct'] ?? 0);
    if (!empty($sl['is_cash'])) {
        $hasCashSlice = true;
    }
}
$assert(
    isset($alloc213['with_cash'], $alloc213['holdings_only'])
    && count($alloc213['holdings_only']) >= 1
    && abs($allocHoldSum - 100.0) <= 0.5
    && abs($allocWithCashSum - 100.0) <= 0.5
    && ((float) ($alloc213['cash_total_sek'] ?? 0) <= 0 || $hasCashSlice),
    'v2.13.0 allocation (with_cash & holdings_only) summerar till ~100 %'
);

$vc213 = $v213Ov['value_creation'] ?? [];
$vcItems = $vc213['items'] ?? [];
$vcSumCheck = '0.00';
$vcLabels = [];
foreach ($vcItems as $vi) {
    $vcSumCheck = \MinEkonomi\Core\DecimalMath::add($vcSumCheck, (string) ($vi['value_sek'] ?? '0.00'), 2);
    $vcLabels[] = (string) ($vi['label'] ?? '');
}
$assert(
    count($vcItems) === 5
    && $vcSumCheck === ($vc213['total_sek'] ?? '')
    && !in_array('Skatt & Bolagskostnader', $vcLabels, true)
    && in_array('Skatt & Kostnader', $vcLabels, true),
    'v2.13.0 value_creation har 5 komponenter, exakt bcmath-summa == total_sek och använder "Skatt & Kostnader"'
);

$vcy213 = $v213Ov['value_creation_by_year'] ?? [];
$vcyDivSum = array_sum($vcy213['dividends'] ?? []);
$vcyUnrealSum = array_sum($vcy213['unrealized'] ?? []);
$assert(
    in_array('2026', $vcy213['years'] ?? [], true)
    && abs($vcyDivSum - (float) ($vc213['dividends_sek'] ?? 0)) < 0.01
    && abs($vcyUnrealSum - (float) ($vc213['unrealized_sek'] ?? 0)) < 0.01,
    'v2.13.0 value_creation_by_year matchar exakt totala utdelningar och orealiserat resultat'
);

// Statiska kontroller av investments.js & charts.js för Del 2
$chartsJsSrc = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/charts.js');
$assert(
    str_contains($chartsJsSrc, 'renderPortfolioAllocationChart')
    && str_contains($chartsJsSrc, 'renderValueCreationChart')
    && !preg_match('/^\s*(import|export)\s/m', $chartsJsSrc)
    && stripos($chartsJsSrc, 'bolagskostnader') === false
    && stripos($chartsJsSrc, 'substansvärde') === false,
    'charts.js exporterar renderPortfolioAllocationChart & renderValueCreationChart utan ES-moduler, Bolagskostnader eller Substansvärde'
);
$assert(
    str_contains($invJsSrc, '1V / 1M / RSI')
    && str_contains($invJsSrc, "sortTh('Tillgång'")
    && str_contains($invJsSrc, "sortTh('JMF'")
    && str_contains($invJsSrc, "sortTh('Utdeln.'")
    && str_contains($invJsSrc, "sortTh('Real.'")
    && str_contains($invJsSrc, "sortTh('Oreal.'")
    && str_contains($invJsSrc, 'data-holdings-view="cards"')
    && str_contains($invJsSrc, 'Portföljallokering')
    && str_contains($invJsSrc, 'Inkl. kassa')
    && str_contains($invJsSrc, 'Endast innehav')
    && str_contains($invJsSrc, 'Totalt värdeskapande')
    && str_contains($invJsSrc, 'Per år')
    && stripos($invJsSrc, 'substansvärde') === false,
    'investments.js innehåller Okalens 10-kolumners innehavstabell, Mobilkort/Tabell-växlare och bottendiagrammen Portföljallokering & Totalt värdeskapande'
);

// =============================================================================
// 10. Regressionstest: Deterministisk period_return_sek (v2.24.6)
//     Verifierar att period_return_sek = (V_slut - V_start) - Nettoinsättningar_(t0, t1]
//     summeras från investment_transactions och ALDRIG från stale snapshot.net_deposits_sek,
//     samt respekterar Exkl. pension / Inkl. pension / Endast pension & AccountVisibilityService.
// =============================================================================
$prPdo = createInMemoryPhase14Db();
$prPdo->exec('ALTER TABLE accounts ADD COLUMN owner_user_id INTEGER NULL');
$prPdo->exec('ALTER TABLE users ADD COLUMN display_name TEXT NULL');
$prPdo->exec("CREATE TABLE account_access_grants (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    account_id INTEGER NOT NULL,
    granted_to_user_id INTEGER NOT NULL,
    granted_by_user_id INTEGER NOT NULL,
    access_level TEXT NOT NULL DEFAULT 'READ_ONLY',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)");

$prPdo->exec("UPDATE users SET display_name = 'Ägare' WHERE id = 1");
$prPdo->exec("INSERT INTO users (id, email, display_name) VALUES (2, 'partner@test.se', 'Partner')");

// Konto 101: INVESTMENT (user 1), Konto 102: INVESTMENT (user 1, öppnat 2025-09-01), Konto 103: privat PENSION (user 1)
$prPdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, owner_user_id, is_active) VALUES
    (101, 1, 'INVESTMENT', 'Avanza', 'ISK Huvud', '****101', 1, 1),
    (102, 1, 'INVESTMENT', 'Avanza', 'ISK Barn',  '****102', 1, 1),
    (103, 1, 'PENSION',    'Avanza', 'Privat Pension', '****103', 1, 1)");

$prPdo->exec("INSERT INTO global_assets (id, isin, ticker, name, asset_type, currency, exchange) VALUES (9901, 'SE00PRTEST01', 'PRTEST', 'PR Test AB', 'STOCK', 'SEK', 'XSTO')");
$prPdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, isin, ticker, name, asset_type, currency, is_active) VALUES (1901, 1, 9901, 'SE00PRTEST01', 'PRTEST', 'PR Test AB', 'STOCK', 'SEK', 1)");
$prPdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES
    (9901, '2023-12-01', '100.000000', 'SEK', 'TEST'),
    (9901, '2023-12-30', '100.000000', 'SEK', 'TEST'),
    (9901, '2025-09-01', '100.000000', 'SEK', 'TEST'),
    (9901, '2027-01-01', '130.000000', 'SEK', 'TEST')");

$prInsTx = $prPdo->prepare(
    'INSERT INTO investment_transactions (
        family_id, account_id, family_asset_id, transaction_date, broker_type_raw,
        canonical_behavior_code, quantity, price_native, amount_sek, fx_rate, currency,
        intra_day_seq, row_hash, is_quarantined
    ) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
);
// Konto 101 före from_date (2023-12-30): +100k insättning, köp 1000 st @ 100 kr, extern värdepappersinbokning +500 st (50k)
$prInsTx->execute([101, null, '2023-12-01', 'Insättning', 'CASH_DEPOSIT', '0.000000', null, '100000.00', '1.000000', 'SEK', 1, 'pr_101_dep0']);
$prInsTx->execute([101, 1901, '2023-12-01', 'Köp', 'BUY', '1000.000000', '100.000000', '-100000.00', '1.000000', 'SEK', 2, 'pr_101_buy0']);
$prInsTx->execute([101, 1901, '2023-12-01', 'Övrigt', 'SECURITY_QTY_ADJUST', '500.000000', '0.000000', '0.00', '1.000000', 'SEK', 3, 'pr_101_inkind']);
// Konto 101 på själva from_date (2023-12-30): +10k insättning (redan i V_start = 160 000 kr, får EJ dras av igen!)
$prInsTx->execute([101, null, '2023-12-30', 'Insättning', 'CASH_DEPOSIT', '0.000000', null, '10000.00', '1.000000', 'SEK', 1, 'pr_101_dep_t0']);
// Konto 101 i (2023-12-30, 2027-01-01]: +40k insättning, -10k uttag, +5k utdelning, -20k intern överföring till 102
$prInsTx->execute([101, null, '2024-06-01', 'Insättning', 'CASH_DEPOSIT', '0.000000', null, '40000.00', '1.000000', 'SEK', 1, 'pr_101_dep1']);
$prInsTx->execute([101, null, '2025-02-01', 'Uttag', 'CASH_WITHDRAWAL', '0.000000', null, '-10000.00', '1.000000', 'SEK', 1, 'pr_101_wd1']);
$prInsTx->execute([101, 1901, '2025-06-01', 'Utdelning', 'DIVIDEND', '1500.000000', '3.333333', '5000.00', '1.000000', 'SEK', 1, 'pr_101_div1']);
$prInsTx->execute([101, null, '2025-09-01', 'Intern överföring', 'INTERNAL_TRANSFER', '0.000000', null, '-20000.00', '1.000000', 'SEK', 1, 'pr_101_int_out']);

// Konto 102 öppnat 2025-09-01 (ingen snapshot 2023-12-30): tar emot intern överföring +20k och köper 200 st @ 100 kr
$prInsTx->execute([102, null, '2025-09-01', 'Intern överföring', 'INTERNAL_TRANSFER', '0.000000', null, '20000.00', '1.000000', 'SEK', 1, 'pr_102_int_in']);
$prInsTx->execute([102, 1901, '2025-09-01', 'Köp', 'BUY', '200.000000', '100.000000', '-20000.00', '1.000000', 'SEK', 2, 'pr_102_buy1']);

// Konto 103 (privat PENSION, user 1): +200k före from_date, köp 2000 st @ 100 kr, +50k insättning 2025-03-01
$prInsTx->execute([103, null, '2023-12-01', 'Insättning', 'CASH_DEPOSIT', '0.000000', null, '200000.00', '1.000000', 'SEK', 1, 'pr_103_dep0']);
$prInsTx->execute([103, 1901, '2023-12-01', 'Köp', 'BUY', '2000.000000', '100.000000', '-200000.00', '1.000000', 'SEK', 2, 'pr_103_buy0']);
$prInsTx->execute([103, null, '2025-03-01', 'Insättning', 'CASH_DEPOSIT', '0.000000', null, '50000.00', '1.000000', 'SEK', 1, 'pr_103_dep1']);

// Seeda medvetet STALE net_deposits_sek på 2023-12-30 (100k i stället för 160k) vs 2027-01-01 (190k -> fejkad +90k delta!)
// samt familjetotal (account_id IS NULL) för TWR-grafen
$prPdo->exec("INSERT INTO investment_performance_snapshots (family_id, account_id, snapshot_date, total_market_value_sek, total_cost_basis_sek, net_deposits_sek, realized_pnl_sek, unrealized_pnl_sek, dividends_sek, fees_sek, taxes_sek, twr_index) VALUES
    (1, NULL, '2023-12-30', '150000.00', '150000.00', '100000.00', '0.00', '0.00', '0.00', '0.00', '0.00', '100.000000'),
    (1, NULL, '2027-01-01', '221000.00', '170000.00', '190000.00', '0.00', '51000.00', '5000.00', '0.00', '0.00', '128.000000'),
    (1, 101,  '2023-12-30', '150000.00', '150000.00', '100000.00', '0.00', '0.00', '0.00', '0.00', '0.00', '100.000000'),
    (1, 101,  '2027-01-01', '195000.00', '150000.00', '190000.00', '0.00', '45000.00', '5000.00', '0.00', '0.00', '126.000000'),
    (1, 102,  '2025-09-01', '20000.00',  '20000.00',  '20000.00',  '0.00', '0.00', '0.00', '0.00', '0.00', '100.000000'),
    (1, 102,  '2027-01-01', '26000.00',  '20000.00',  '20000.00',  '0.00', '6000.00', '0.00', '0.00', '0.00', '130.000000'),
    (1, 103,  '2023-12-30', '200000.00', '200000.00', '200000.00', '0.00', '0.00', '0.00', '0.00', '0.00', '100.000000'),
    (1, 103,  '2027-01-01', '260000.00', '200000.00', '250000.00', '0.00', '60000.00', '0.00', '0.00', '0.00', '124.000000')");

$prSvc = new PortfolioOverviewService($prPdo);

// 10A: Exkl. pension (user 1) -> V_start = 160 000, V_slut = 246 000, delta = +86 000, CF_(t0,t1] = +40k -10k -20k +20k = +30k => +56 000,00 kr
$prExcl = $prSvc->getOverview(1, null, false, null, 1, 'exclude', null, 'ALL', null, null, '2023-12-30', '2027-01-01');
$assert(
    ($prExcl['kpis']['portfolio_value_delta_sek'] ?? '') === '86000.00'
    && ($prExcl['kpis']['period_return_sek'] ?? '') === '56000.00'
    && (float) ($prExcl['kpis']['period_return_pct'] ?? 0) > 0,
    sprintf(
        'v2.24.6 10A Exkl. pension: delta=86000.00, period_return_sek=56000.00 trots stale net_deposits_sek, from_date-insättning & intern överföring (got delta=%s, ret=%s, pct=%s)',
        $prExcl['kpis']['portfolio_value_delta_sek'] ?? 'null',
        $prExcl['kpis']['period_return_sek'] ?? 'null',
        $prExcl['kpis']['period_return_pct'] ?? 'null'
    )
);

// 10B: Inkl. pension (user 1) -> V_start = 360 000, V_slut = 556 000, delta = +196 000, CF = +80k => +116 000,00 kr
$prIncl = $prSvc->getOverview(1, null, false, null, 1, 'include', null, 'ALL', null, null, '2023-12-30', '2027-01-01');
$assert(
    ($prIncl['kpis']['portfolio_value_delta_sek'] ?? '') === '196000.00'
    && ($prIncl['kpis']['period_return_sek'] ?? '') === '116000.00',
    sprintf(
        'v2.24.6 10B Inkl. pension (ägare): delta=196000.00, period_return_sek=116000.00 (got delta=%s, ret=%s)',
        $prIncl['kpis']['portfolio_value_delta_sek'] ?? 'null',
        $prIncl['kpis']['period_return_sek'] ?? 'null'
    )
);

// 10C: Endast pension (user 1) -> V_start = 200 000, V_slut = 310 000, delta = +110 000, CF = +50k => +60 000,00 kr
$prOnly = $prSvc->getOverview(1, null, false, null, 1, 'only', null, 'ALL', null, null, '2023-12-30', '2027-01-01');
$assert(
    ($prOnly['kpis']['portfolio_value_delta_sek'] ?? '') === '110000.00'
    && ($prOnly['kpis']['period_return_sek'] ?? '') === '60000.00',
    sprintf(
        'v2.24.6 10C Endast pension (ägare): delta=110000.00, period_return_sek=60000.00 (got delta=%s, ret=%s)',
        $prOnly['kpis']['portfolio_value_delta_sek'] ?? 'null',
        $prOnly['kpis']['period_return_sek'] ?? 'null'
    )
);

// 10D: Inkl. pension (user 2 utan fullmakt) -> ser enbart konto 101+102 (56 000,00 kr), konto 103 isolerat
$prPartner = $prSvc->getOverview(1, null, false, null, 2, 'include', null, 'ALL', null, null, '2023-12-30', '2027-01-01');
$assert(
    ($prPartner['kpis']['portfolio_value_delta_sek'] ?? '') === '86000.00'
    && ($prPartner['kpis']['period_return_sek'] ?? '') === '56000.00',
    sprintf(
        'v2.24.6 10D Inkl. pension (partner utan fullmakt): privat pension isolerat, period_return_sek=56000.00 (got delta=%s, ret=%s)',
        $prPartner['kpis']['portfolio_value_delta_sek'] ?? 'null',
        $prPartner['kpis']['period_return_sek'] ?? 'null'
    )
);

Database::setConnection(null);

echo "\nResultat Fas 1.4: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);

// -----------------------------------------------------------------------------
// SQLite-schema för isolerad Fas 1.4-verifiering
// -----------------------------------------------------------------------------

function createInMemoryPhase14Db(): PDO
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
        credit_limit_sek TEXT NULL,
        interest_rate_pct TEXT NULL,
        include_in_net_worth INTEGER NOT NULL DEFAULT 1,
        is_active INTEGER NOT NULL DEFAULT 1,
        archived_at TEXT NULL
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
    $pdo->exec("CREATE TABLE import_batches (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NULL,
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
    $pdo->exec("CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL,
        balance_sek TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT 'MANUAL',
        import_batch_id INTEGER NULL,
        note TEXT NULL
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
    $pdo->exec("CREATE TABLE global_assets (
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
    )");
    $pdo->exec("CREATE TABLE daily_prices (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        global_asset_id INTEGER NOT NULL,
        price_date TEXT NOT NULL,
        close_price TEXT NOT NULL,
        currency TEXT NOT NULL DEFAULT 'SEK',
        source TEXT NOT NULL DEFAULT 'YAHOO',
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
        isin TEXT NULL,
        ticker TEXT NULL,
        name TEXT NOT NULL,
        asset_type TEXT NOT NULL DEFAULT 'STOCK',
        currency TEXT NOT NULL DEFAULT 'SEK',
        is_active INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE transaction_type_mappings (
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
        import_batch_id INTEGER NULL,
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
        is_extraordinary INTEGER NOT NULL DEFAULT 0,
        extraordinary_note TEXT NULL,
        is_internal_transfer INTEGER NOT NULL DEFAULT 0,
        is_split INTEGER NOT NULL DEFAULT 0,
        review_status TEXT NOT NULL DEFAULT 'NEEDS_REVIEW',
        raw_row_json TEXT NULL
    )");
    $pdo->exec("CREATE TABLE transaction_splits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        bank_transaction_id INTEGER NOT NULL,
        category_id INTEGER NOT NULL,
        amount_sek TEXT NOT NULL,
        is_extraordinary INTEGER NOT NULL DEFAULT 0,
        extraordinary_note TEXT NULL,
        note TEXT NULL
    )");
    $pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NOT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL)');

    $pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Testfamiljen')");
    $pdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@familj1.se')");

    return $pdo;
}
