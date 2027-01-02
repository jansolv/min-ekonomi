#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifieringsskript för Fas 1.3:
 *   1. SkandiabankenImporter (.csv Windows-1252, .xlsx, text-PDF) & GenericBankCsvImporter
 *      inkl. Blind Index-matchning, Intra_Day_Sequence, Row_Hash-deduplicering,
 *      karantän (rätta/importera & avfärda), omedelbar filradering (@unlink) och rollback.
 *   2. TransferMatcher (intern överföring & kreditkortsbetalning inom ±3 bankdagar).
 *   3. CategorizationPipeline (statisk regel -> kontextuell beloppsregel Ellevio/Fortum ->
 *      batchad AI med PiiScrubber + AiUsageLogger i ai_usage_logs -> Human-in-the-Loop).
 *   4. SplitService (DecimalMath-validering) & extraordinära poster i BudgetAndForecastEngine.
 *
 * Körs via CLI: php tests/verify_phase1_3.php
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
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Budget\BudgetAndForecastEngine;
use MinEkonomi\Services\Import\BankBalanceSnapshotSyncService;
use MinEkonomi\Services\Import\BankImportService;
use MinEkonomi\Services\Import\GenericBankCsvImporter;
use MinEkonomi\Services\Import\SkandiabankenImporter;
use MinEkonomi\Services\Transactions\CategorizationPipeline;
use MinEkonomi\Services\Transactions\RuleService;
use MinEkonomi\Services\Transactions\SplitService;
use MinEkonomi\Services\Transactions\TransactionService;
use MinEkonomi\Services\Transactions\TransferMatcher;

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
    fwrite(STDERR, "[FAIL] PDO SQLite-drivrutin krävs för verify_phase1_3.php\n");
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
        'workflows'               => ['categorize_batch' => 'categorize_batch'],
        'categorize_batch_size'   => 30,
        'auto_approve_confidence' => 90,
        'timeout_seconds'         => 10,
        'fallback_usd_sek_rate'   => 10.50,
    ],
]);

$pdo = createInMemoryPhase13Db();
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

// Skapa konton med krypterat kontonummer + Blind Index
$allkontoNum = '9159-123.456-4';
$allkontoBidx = $crypto->computeBlindIndex(1, 'Skandiabanken', $allkontoNum);
$pdo->prepare(
    "INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_enc, account_number_bidx, account_number_masked, is_active)
     VALUES (10, 1, 'LIQUID_BANK', 'Skandiabanken', 'Allkonto', :enc, :bidx, '****-4', 1)"
)->execute([
    ':enc'  => $crypto->encryptAccountNumber(1, $allkontoNum),
    ':bidx' => $allkontoBidx,
]);

$pdo->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, is_active)
            VALUES (11, 1, 'CREDIT_CARD', 'Skandiabanken', 'Kreditkort', '****-9012', 1),
                   (12, 1, 'LIQUID_BANK', 'Skandiabanken', 'Sparkonto', '****-8', 1),
                   (13, 1, 'LIQUID_BANK', 'Handelsbanken', 'SHB Lönekonto', '****-1122', 1)");

// Skapa kategorier
$pdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex, sort_order) VALUES
    (1, 1, 'Intäkter', 'INCOME', '#059669', 1),
    (2, 1, 'Mat & Hushåll', 'EXPENSE', '#0F766E', 2),
    (3, 1, 'Huset', 'EXPENSE', '#2563EB', 3),
    (4, 1, 'Norrfjärd', 'EXPENSE', '#D97706', 4),
    (5, 1, 'Interna överföringar', 'INTERNAL_TRANSFER', '#475569', 5)");

$pdo->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order) VALUES
    (100, 1, 1, 'Lön', 1),
    (101, 1, 2, 'Mat', 1),
    (102, 1, 2, 'Hushållsartiklar', 2),
    (103, 1, 3, 'Hus - el', 1),
    (104, 1, 4, 'Nfj - el', 1),
    (105, 1, 5, 'Intern överföring', 1),
    (106, 1, 2, 'Restaurang & Café', 3)");

$pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2026-12-15', '10.800000')");

$tmpDir = MIN_EKONOMI_ROOT . '/storage/tmp_uploads';
if (!is_dir($tmpDir)) {
    @mkdir($tmpDir, 0750, true);
}

// =============================================================================
// 1. SkandiabankenImporter (.csv Windows-1252, .xlsx, text-PDF) + Deduplicering + Karantän + Rollback
// =============================================================================
$csvPath = $tmpDir . '/test_skandia_' . bin2hex(random_bytes(4)) . '.csv';
$csvUtf8 = "Kontonummer:;9159-123.456-4\n"
    . "Bokföringsdag;Valutadag;Beskrivning;Belopp;Saldo\n"
    . "2026-12-01;2026-12-01;ICA Maxi Stormarknad;-450,50;24 549,50\n"
    . "2026-12-01;2026-12-01;ICA Maxi Stormarknad;-450,50;24 099,00\n"
    . "2026-12-02;2026-12-02;Ellevio AB;-2 450,00;21 649,00\n"
    . "2026-12-03;2026-12-03;Ellevio AB;-680,00;20 969,00\n"
    . "2026-12-04;2026-12-04;Överföring Sparkonto;-5 000,00;15 969,00\n"
    . "2026-12-05;2026-12-05;Betalning Kreditkort;-3 200,00;12 769,00\n"
    . "FELDATUM;;Trasig rad;ej_belopp;\n";

file_put_contents($csvPath, mb_convert_encoding($csvUtf8, 'Windows-1252', 'UTF-8'));

$importService = new BankImportService($pdo, $crypto);
$receipt1 = $importService->importFromTempFile($ctx, $csvPath, 'skandia_dec.csv', 'AUTO', null, ['run_pipeline' => false]);

$assert(!is_file($csvPath), 'Skandiabanken CSV källfil raderades omedelbart (@unlink)');
$assert($receipt1['account_id'] === 10 && $receipt1['auto_detected_account'] === true, 'Blind Index identifierade Allkonto (id 10) automatiskt');
$assert($receipt1['inserted_new'] === 6, '6 giltiga rader importerades (inkl. 2 identiska ICA Maxi samma dag med intra_day_seq 1 & 2)');
$assert($receipt1['quarantined_rows'] === 1, '1 ogiltig rad skickades till karantän');

// Verifiera intra_day_seq 1 och 2 på ICA Maxi
$icaRows = $pdo->query("SELECT intra_day_seq, row_hash FROM bank_transactions WHERE family_id = 1 AND description_clean = 'ICA Maxi Stormarknad' ORDER BY intra_day_seq ASC")->fetchAll();
$assert(count($icaRows) === 2 && (int) $icaRows[0]['intra_day_seq'] === 1 && (int) $icaRows[1]['intra_day_seq'] === 2, 'Intra_Day_Sequence 1 och 2 beräknad för identiska transaktioner samma dag');

// Importera överlappande CSV — alla 6 ska hoppas över som dubbletter
$csvOverlapPath = $tmpDir . '/test_skandia_overlap_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($csvOverlapPath, mb_convert_encoding($csvUtf8, 'Windows-1252', 'UTF-8'));
$receiptOverlap = $importService->importFromTempFile($ctx, $csvOverlapPath, 'skandia_overlap.csv', 'AUTO', null, ['run_pipeline' => false]);
$assert(!is_file($csvOverlapPath), 'Överlappande CSV raderades omedelbart');
$assert($receiptOverlap['inserted_new'] === 0 && $receiptOverlap['skipped_duplicates'] === 6, 'Överlappande import hoppade över samtliga 6 dubbletter via Row_Hash');

// Testa SkandiabankenImporter .xlsx
$xlsxPath = $tmpDir . '/test_skandia_' . bin2hex(random_bytes(4)) . '.xlsx';
createSkandiaXlsx($xlsxPath);
$skandiaParser = new SkandiabankenImporter($pdo);
$parsedXlsx = $skandiaParser->parseFile($xlsxPath, 'skandia_kort.xlsx', 1);
@unlink($xlsxPath);
$assert($parsedXlsx['source_type'] === 'SKANDIABANKEN_XLSX' && $parsedXlsx['sub_profile'] === 'SKANDIABANKEN_CREDIT_CARD', 'SkandiabankenImporter detekterade .xlsx kreditkortsformat');
$assert(count($parsedXlsx['rows']) === 1 && $parsedXlsx['rows'][0]['amount_sek'] === '-1250.00', 'SkandiabankenImporter .xlsx parsade svenskt belopp korrekt');

// Testa SkandiabankenImporter text-PDF (zlib FlateDecode)
$pdfPath = $tmpDir . '/test_skandia_' . bin2hex(random_bytes(4)) . '.pdf';
createMinimalTextPdf($pdfPath, "2026-12-10  Espresso House  -65,00  12704,00");
$parsedPdf = $skandiaParser->parseFile($pdfPath, 'kontoutdrag.pdf', 1);
@unlink($pdfPath);
$assert($parsedPdf['source_type'] === 'PDF_TEXT' && count($parsedPdf['rows']) === 1 && $parsedPdf['rows'][0]['amount_sek'] === '-65.00', 'SkandiabankenImporter text-PDF (zlib) parsade transaktionsrad');

// Testa GenericBankCsvImporter med sparad kolumnmappning i column_header_aliases
$genCsvPath = $tmpDir . '/test_shb_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($genCsvPath, "Transaktionsdag,Handelstext,Summa SEK\n2026-12-08,Espresso House Stockholm,-89.00\n2026-12-09,Systembolaget,-299.00\n");
$genericImporter = new GenericBankCsvImporter($pdo);
$insp = $genericImporter->inspectHeadersAndSample($genCsvPath, 'shb.csv', 1, 'SHB');
$assert(count($insp['headers']) === 3 && count($insp['sample_rows']) === 2, 'GenericBankCsvImporter inspekterade rubriker och exempelrader');

$receiptGen = $importService->importFromTempFile($ctx, $genCsvPath, 'shb.csv', 'GENERIC_CSV', 13, [
    'source_profile' => 'SHB',
    'column_mapping' => ['booking_date' => 'Transaktionsdag', 'description' => 'Handelstext', 'amount_sek' => 'Summa SEK'],
    'run_pipeline'   => false,
]);
$assert(!is_file($genCsvPath), 'GenericBankCsvImporter källfil raderades omedelbart');
$assert($receiptGen['inserted_new'] === 2, 'GenericBankCsvImporter importerade 2 rader för Handelsbanken');
$aliasCount = (int) $pdo->query("SELECT COUNT(*) FROM column_header_aliases WHERE family_id = 1 AND source_profile = 'SHB'")->fetchColumn();
$assert($aliasCount === 3, 'Kolumnmappning sparades i column_header_aliases för profil SHB');

// Testa Karantän: rätta & importera
$qRows = $importService->listQuarantineRows(1);
$assert(count($qRows) >= 1, 'Karantänlistan innehåller ogiltig rad');
$qRes = $importService->resolveQuarantineRow($ctx, (int) $qRows[0]['id'], 'IMPORT', [
    'booking_date'      => '2026-12-06',
    'description_clean' => 'Korrigerad rad',
    'amount_sek'        => '-120,00',
]);
$assert($qRes['status'] === 'COMMITTED' && $qRes['bank_transaction_id'] > 0, 'Karantänrad kunde korrigeras och importeras');

// Testa Rollback på Generic-batchen
$rollbackRes = $importService->rollbackBatch($ctx, (int) $receiptGen['batch_id']);
$assert($rollbackRes['status'] === 'ROLLED_BACK' && $rollbackRes['deleted_transactions'] === 2, 'Rollback raderade samtliga transaktioner i vald batch och satte ROLLED_BACK');

// =============================================================================
// 2. TransferMatcher (Interna överföringar & Kreditkortsbetalningar)
// =============================================================================
// Lägg in motparter på Sparkonto (12) och Kreditkort (11)
$pdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, categorization_source, review_status)
            VALUES
            (9001, 1, 12, '2026-12-05', 'Överföring från Allkonto', '5000.00', 1, 'hash_t_9001', 'UNASSIGNED', 'NEEDS_REVIEW'),
            (9002, 1, 11, '2026-12-06', 'Inbetalning kreditkort', '3200.00', 1, 'hash_t_9002', 'UNASSIGNED', 'NEEDS_REVIEW')");

$matcher = new TransferMatcher($pdo);
$matchResult = $matcher->matchForFamily($ctx);
$assert($matchResult['linked_pairs'] === 2, 'TransferMatcher parade ihop både intern överföring (5 000 kr) och kreditkortsbetalning (3 200 kr)');
$linkedCount = (int) $pdo->query("SELECT COUNT(*) FROM bank_transactions WHERE family_id = 1 AND is_internal_transfer = 1 AND category_id = 105")->fetchColumn();
$assert($linkedCount === 4, 'Alla 4 länkade transaktioner fick is_internal_transfer = 1 och INTERNAL_TRANSFER-kategori');

// =============================================================================
// 3. CategorizationPipeline (4 steg + PiiScrubber + AiUsageLogger)
// =============================================================================
$ruleService = new RuleService($pdo);
// Steg 1: Statisk regel
$ruleService->createRule($ctx, ['priority' => 10, 'match_type' => 'CONTAINS', 'pattern' => 'ICA Maxi', 'target_category_id' => 101]);
// Steg 2: Kontextuella regler för Ellevio (beloppsintervall skiljer Hus - el från Nfj - el)
$ruleService->createRule($ctx, ['priority' => 20, 'match_type' => 'CONTAINS', 'pattern' => 'Ellevio', 'min_amount' => '1500', 'max_amount' => '8000', 'target_category_id' => 103]);
$ruleService->createRule($ctx, ['priority' => 21, 'match_type' => 'CONTAINS', 'pattern' => 'Ellevio', 'min_amount' => '100', 'max_amount' => '1499.99', 'target_category_id' => 104]);

// Lägg till en oklassad rad som innehåller ett kontonummer i texten för att testa PiiScrubber + AI
$pdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, categorization_source, review_status)
            VALUES (9010, 1, 10, '2026-12-07', 'Bistro Kvarnen 9159-123.456-4', '-385.00', 1, 'hash_t_9010', 'UNASSIGNED', 'NEEDS_REVIEW')");

$capturedAiPayload = null;
$mockTransport = static function (string $path, array $payload) use (&$capturedAiPayload): array {
    $capturedAiPayload = $payload;
    return [
        'success'     => true,
        'model'       => 'gpt-4o-mini',
        'billingCost' => '$0.001200',
        'usage'       => ['tokensIn' => 420, 'tokensOut' => 85],
        'result'      => [
            'categorization_result' => [
                'suggestions' => [
                    ['tx_id' => 9010, 'category_id' => 106, 'confidence_pct' => 92, 'reason' => 'Restaurangbesök'],
                ],
            ],
        ],
    ];
};

$aiClient = new MindStudioClient($pdo, $mockTransport);
$pipeline = new CategorizationPipeline($pdo, $aiClient);
$pipeRes = $pipeline->runForTransactions($ctx, null, true);

$assert($pipeRes['static_matched'] >= 2, 'Steg 1: Statisk regel matchade ICA Maxi (0 AI-tokens)');
$assert($pipeRes['context_matched'] === 2, 'Steg 2: Kontextuella beloppsregler skilde Ellevio Hus (-2450) från Norrfjärd (-680)');

$elHusCat = (int) $pdo->query("SELECT category_id FROM bank_transactions WHERE family_id = 1 AND amount_sek = '-2450.00'")->fetchColumn();
$elNfjCat = (int) $pdo->query("SELECT category_id FROM bank_transactions WHERE family_id = 1 AND amount_sek = '-680.00'")->fetchColumn();
$assert($elHusCat === 103 && $elNfjCat === 104, 'Ellevio 2 450 kr mappades till Hus - el (103) och 680 kr till Nfj - el (104)');

$assert($pipeRes['ai_auto'] === 1, 'Steg 3: AI-förslag med 92 % konfidens sattes som AI_AUTO');
$aiPayloadJson = json_encode($capturedAiPayload);
$assert(is_string($aiPayloadJson) && !str_contains($aiPayloadJson, '9159-123.456-4') && str_contains($aiPayloadJson, '[KONTONR-MASKERAT]'), 'PiiScrubber maskerade kontonummer innan payload skickades till MindStudioClient');

$aiLog = $pdo->query("SELECT workflow_type, tokens_in, tokens_out, cost_usd, cost_sek, fx_usd_sek FROM ai_usage_logs WHERE family_id = 1 ORDER BY id DESC LIMIT 1")->fetch();
$assert(is_array($aiLog) && $aiLog['workflow_type'] === 'CATEGORIZE_BATCH' && (int) $aiLog['tokens_in'] === 420 && $aiLog['cost_usd'] === '0.001200' && DecimalMath::normalize((string) $aiLog['cost_sek'], 2) === '0.01', 'AiUsageLogger loggade workflow_type, tokens, billingCost (USD) och omräknad kostnad i SEK i ai_usage_logs');

// =============================================================================
// 4. SplitService & Extraordinära poster i BudgetAndForecastEngine
// =============================================================================
$splitService = new SplitService($pdo);
$icaId = (int) $pdo->query("SELECT id FROM bank_transactions WHERE family_id = 1 AND description_clean = 'ICA Maxi Stormarknad' LIMIT 1")->fetchColumn();

// Testa att felaktig split-summa avvisas av DecimalMath
$splitRejected = false;
try {
    $splitService->saveSplits($ctx, $icaId, [
        ['category_id' => 101, 'amount_sek' => '-300.00'],
        ['category_id' => 102, 'amount_sek' => '-150.00'], // -450.00 != -450.50
    ]);
} catch (InvalidArgumentException) {
    $splitRejected = true;
}
$assert($splitRejected, 'SplitService avvisade split med 0,50 kr differens via DecimalMath');

// Spara exakt split (-300.00 Mat + -150.50 Hushållsartiklar, där Hushållsartiklar markeras extraordinär)
$splitSaved = $splitService->saveSplits($ctx, $icaId, [
    ['category_id' => 101, 'amount_sek' => '-300.00', 'note' => 'Matvaror'],
    ['category_id' => 102, 'amount_sek' => '-150.50', 'note' => 'Köksmaskin', 'is_extraordinary' => true, 'extraordinary_note' => 'Engångsköp'],
]);
$assert($splitSaved['split_count'] === 2 && $splitSaved['total_sek'] === '-450.50', 'SplitService sparade exakt 2 delrader (-450,50 kr)');
$mainCatAfterSplit = $pdo->query("SELECT category_id, is_split FROM bank_transactions WHERE id = {$icaId}")->fetch();
$assert($mainCatAfterSplit['category_id'] === null && (int) $mainCatAfterSplit['is_split'] === 1, 'Huvudradens category_id sattes till NULL och is_split = 1');

// Verifiera BudgetAndForecastEngine i alla 3 lägen (exclude / include / only)
$engine = new BudgetAndForecastEngine($pdo);
$ovExclude = $engine->getBudgetOverview(1, 2026, BudgetAndForecastEngine::EXTRAORDINARY_EXCLUDE, 12);
$ovInclude = $engine->getBudgetOverview(1, 2026, BudgetAndForecastEngine::EXTRAORDINARY_INCLUDE, 12);
$ovOnly = $engine->getBudgetOverview(1, 2026, BudgetAndForecastEngine::EXTRAORDINARY_ONLY, 12);

$findCatActual = static function (array $overview, int $catId): string {
    foreach ($overview['groups'] as $g) {
        foreach ($g['categories'] as $c) {
            if ((int) $c['id'] === $catId) {
                return (string) $c['actual_ytd_sek'];
            }
        }
    }
    return '0.00';
};

// Mat (101) ska vara 300.00 (från splitten) + 450.50 (från ICA Maxi #2) = 750.50
$assert($findCatActual($ovExclude, 101) === '750.50', 'BudgetAndForecastEngine summerar Mat (osplittad + split) till 750,50 kr');
// Hushållsartiklar (102) är extraordinär (150.50): 0.00 i exclude, 150.50 i include & only
$assert($findCatActual($ovExclude, 102) === '0.00', 'BudgetAndForecastEngine exkluderar extraordinär split i standardläge (exclude)');
$assert($findCatActual($ovInclude, 102) === '150.50', 'BudgetAndForecastEngine inkluderar extraordinär split i include-läge');
$assert($findCatActual($ovOnly, 102) === '150.50', 'BudgetAndForecastEngine visar enbart extraordinär split (150,50 kr) i only-läge');

// =============================================================================
// 5. Skandiabanken riktigt .xlsx-format (x:-prefix, saknad sharedStrings, t="str", /xl/..., rad 4 + rad 1 Kontonummer)
// =============================================================================
$realSkandiaAcctNum = '9150-443.374-4';
$realSkandiaBidx = $crypto->computeBlindIndex(1, 'Skandiabanken', $realSkandiaAcctNum);
$pdo->prepare(
    "INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_enc, account_number_bidx, account_number_masked, is_active)
     VALUES (14, 1, 'LIQUID_BANK', 'Skandiabanken', 'Skandia Lönekonto', :enc, :bidx, '****-4', 1)"
)->execute([
    ':enc'  => $crypto->encryptAccountNumber(1, $realSkandiaAcctNum),
    ':bidx' => $realSkandiaBidx,
]);

$realXlsxPath = $tmpDir . '/test_skandia_real_' . bin2hex(random_bytes(4)) . '.xlsx';
createSkandiaRealFormatXlsx($realXlsxPath);
$receiptRealXlsx = $importService->importFromTempFile($ctx, $realXlsxPath, 'skandia_transaktioner.xlsx', 'AUTO', null, ['run_pipeline' => false]);

$assert(!is_file($realXlsxPath), 'Skandiabanken riktigt .xlsx källfil raderades omedelbart (@unlink)');
$assert($receiptRealXlsx['account_id'] === 14 && $receiptRealXlsx['auto_detected_account'] === true, 'Blind Index matchade Kontonummer (9150-443.374-4) från rad 1 i .xlsx till konto id 14');
$assert(
    $receiptRealXlsx['source_type'] === 'SKANDIABANKEN_XLSX'
    && $receiptRealXlsx['inserted_new'] === 2
    && $receiptRealXlsx['quarantined_rows'] === 0,
    'Skandiabanken .xlsx (x:-prefix, t="str", rad 4 Bokf. datum) importerade 2 transaktioner utan karantänfel'
);

$realRows = $pdo->query(
    "SELECT booking_date, description_clean, amount_sek, running_balance_sek, raw_row_json
     FROM bank_transactions
     WHERE family_id = 1 AND account_id = 14
     ORDER BY booking_date ASC, id ASC"
)->fetchAll();
$assert(
    count($realRows) === 2
    && $realRows[0]['booking_date'] === '2026-12-12'
    && $realRows[0]['amount_sek'] === '-18.92'
    && $realRows[0]['running_balance_sek'] === '71479.63'
    && !str_contains((string) $realRows[0]['raw_row_json'], '9150-443.374-4')
    && str_contains((string) $realRows[0]['raw_row_json'], '[KONTONR-MASKERAT]'),
    'Rad 5 parsade rått XML-belopp (-18.92) och saldo (71479.63) samt PII-maskerade kontonummer i raw_row_json'
);
$assert(
    isset($realRows[1])
    && $realRows[1]['booking_date'] === '2026-12-13'
    && $realRows[1]['amount_sek'] === '-1234.50'
    && $realRows[1]['running_balance_sek'] === '70245.13',
    'Rad 6 parsade svenskt decimalformat (-1 234,50) och saldo (70245.13) korrekt'
);

$inspectXlsxPath = $tmpDir . '/test_skandia_inspect_' . bin2hex(random_bytes(4)) . '.xlsx';
createSkandiaRealFormatXlsx($inspectXlsxPath);
$inspReal = $genericImporter->inspectHeadersAndSample($inspectXlsxPath, 'skandia_transaktioner.xlsx', 1, 'SKANDIABANKEN_BANK');
@unlink($inspectXlsxPath);
$assert(
    $inspReal['headers'] === ['Bokf. datum', 'Beskrivning', 'Belopp', 'Saldo']
    && ($inspReal['suggested_mapping']['booking_date'] ?? null) === 'Bokf. datum'
    && ($inspReal['suggested_mapping']['description'] ?? null) === 'Beskrivning'
    && ($inspReal['suggested_mapping']['amount_sek'] ?? null) === 'Belopp'
    && ($inspReal['suggested_mapping']['running_balance_sek'] ?? null) === 'Saldo',
    'GenericBankCsvImporter hittade rubrikrad 4 och föreslog samtliga 4 kolumner i Skandiabankens .xlsx'
);

// =============================================================================
// 6. Omkörning av kategoriseringsregler (CategorizationPipeline::reprocessTransactions)
// =============================================================================
$reprocessAiCallCount = 0;
$reprocessAiClient = new MindStudioClient($pdo, static function () use (&$reprocessAiCallCount): array {
    $reprocessAiCallCount++;
    return [
        'success'     => true,
        'model'       => 'gpt-4o-mini',
        'billingCost' => '$0.000100',
        'usage'       => ['tokensIn' => 10, 'tokensOut' => 5],
        'result'      => [
            'categorization_result' => [
                'suggestions' => [],
            ],
        ],
    ];
});
$reprocessPipeline = new CategorizationPipeline($pdo, $reprocessAiClient);

// Skapa ny regel för Bistro Kvarnen (-> Mat 101) samt en always_review-regel (-> Hus - el 103)
$ruleService->createRule($ctx, ['priority' => 5, 'match_type' => 'CONTAINS', 'pattern' => 'Bistro Kvarnen', 'target_category_id' => 101]);
$ruleService->createRule($ctx, ['priority' => 6, 'match_type' => 'CONTAINS', 'pattern' => 'Tvetydig Leverantör', 'target_category_id' => 103, 'always_review' => true]);

$pdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, category_id, categorization_source, review_status)
            VALUES
            (9020, 1, 10, '2026-12-09', 'Gammal Regelbutik AB', '-199.00', 1, 'hash_t_9020', 101, 'AUTO_RULE', 'APPROVED'),
            (9021, 1, 10, '2026-12-09', 'Bistro Kvarnen City', '-250.00', 1, 'hash_t_9021', 102, 'AUTO_RULE', 'APPROVED'),
            (9022, 1, 10, '2026-12-09', 'Bistro Kvarnen Manuell', '-300.00', 1, 'hash_t_9022', 102, 'MANUAL', 'APPROVED'),
            (9023, 1, 10, '2026-12-09', 'Bistro Kvarnen Godkänd AI', '-310.00', 1, 'hash_t_9023', 102, 'AI_PENDING', 'APPROVED'),
            (9024, 1, 10, '2026-12-09', 'Tvetydig Leverantör AB', '-420.00', 1, 'hash_t_9024', 101, 'AUTO_RULE', 'APPROVED')");

$reprocessRes1 = $reprocessPipeline->reprocessTransactions(1, [
    'include_manual' => false,
    'run_ai'         => false,
    'ctx'            => $ctx,
]);

$assert($reprocessAiCallCount === 0, 'Omkörning med run_ai = false gjorde exakt 0 AI-anrop');
$assert(
    $reprocessRes1['updated_by_rule_count'] >= 3
    && $reprocessRes1['flagged_always_review_count'] >= 1
    && $reprocessRes1['reset_unmatched_count'] >= 1
    && $reprocessRes1['skipped_locked_or_split_count'] >= 3
    && $reprocessRes1['ai_categorized_count'] === 0,
    'reprocessTransactions returnerade korrekt statistik för uppdaterade, always_review, nollställda och skyddade rader'
);

$tx9010After = $pdo->query('SELECT category_id, categorization_source, review_status FROM bank_transactions WHERE id = 9010')->fetch();
$tx9010SuggCount = (int) $pdo->query('SELECT COUNT(*) FROM ai_categorization_suggestions WHERE bank_transaction_id = 9010')->fetchColumn();
$assert(
    (int) $tx9010After['category_id'] === 101
    && $tx9010After['categorization_source'] === 'AUTO_RULE'
    && $tx9010After['review_status'] === 'APPROVED'
    && $tx9010SuggCount === 0,
    'Ny regel skrev över tidigare AI_AUTO (9010) och rensade gammalt AI-förslag'
);

$tx9021After = $pdo->query('SELECT category_id, categorization_source FROM bank_transactions WHERE id = 9021')->fetch();
$assert((int) $tx9021After['category_id'] === 101 && $tx9021After['categorization_source'] === 'AUTO_RULE', 'Ny/uppdaterad regel skrev över tidigare AUTO_RULE (9021)');

$tx9020After = $pdo->query('SELECT category_id, categorization_source, review_status FROM bank_transactions WHERE id = 9020')->fetch();
$assert(
    $tx9020After['category_id'] === null
    && $tx9020After['categorization_source'] === 'AI_PENDING'
    && $tx9020After['review_status'] === 'NEEDS_REVIEW',
    'Tidigare AUTO_RULE utan regelträff (9020) nollställdes till category_id = NULL / AI_PENDING / NEEDS_REVIEW'
);

$tx9024After = $pdo->query('SELECT category_id, categorization_source, review_status FROM bank_transactions WHERE id = 9024')->fetch();
$assert(
    (int) $tx9024After['category_id'] === 103
    && $tx9024After['categorization_source'] === 'AI_PENDING'
    && $tx9024After['review_status'] === 'NEEDS_REVIEW',
    'Regel med always_review = 1 satte AI_PENDING / NEEDS_REVIEW vid regelomkörning'
);

$tx9022Protected = $pdo->query('SELECT category_id, categorization_source FROM bank_transactions WHERE id = 9022')->fetch();
$tx9023Protected = $pdo->query('SELECT category_id, categorization_source FROM bank_transactions WHERE id = 9023')->fetch();
$assert(
    (int) $tx9022Protected['category_id'] === 102 && $tx9022Protected['categorization_source'] === 'MANUAL'
    && (int) $tx9023Protected['category_id'] === 102 && $tx9023Protected['categorization_source'] === 'AI_PENDING',
    'Manuellt kategoriserad (9022) och mänskligt godkänd (9023) transaktion skyddades när include_manual = false'
);

// Dry-run med include_manual = true ska räkna ändringar utan att skriva till DB
$dryRunRes = $reprocessPipeline->reprocessTransactions(1, [
    'include_manual' => true,
    'dry_run'        => true,
    'run_ai'         => false,
    'ctx'            => $ctx,
]);
$tx9022AfterDry = (int) $pdo->query('SELECT category_id FROM bank_transactions WHERE id = 9022')->fetchColumn();
$assert(
    $dryRunRes['dry_run'] === true && $dryRunRes['updated_by_rule_count'] >= 2 && $tx9022AfterDry === 102 && $reprocessAiCallCount === 0,
    'Dry-run beräknade uppdateringar utan att ändra databasen'
);

// Skarp körning med include_manual = true ska uppdatera MANUAL/godkända men fortfarande skydda splittade rader
$reprocessManualRes = $reprocessPipeline->reprocessTransactions(1, [
    'include_manual' => true,
    'dry_run'        => false,
    'run_ai'         => false,
    'ctx'            => $ctx,
]);
$tx9022AfterManual = $pdo->query('SELECT category_id, categorization_source FROM bank_transactions WHERE id = 9022')->fetch();
$tx9023AfterManual = $pdo->query('SELECT category_id, categorization_source FROM bank_transactions WHERE id = 9023')->fetch();
$splitAfterManual = $pdo->query("SELECT category_id, is_split FROM bank_transactions WHERE id = {$icaId}")->fetch();
$assert(
    (int) $tx9022AfterManual['category_id'] === 101 && $tx9022AfterManual['categorization_source'] === 'AUTO_RULE'
    && (int) $tx9023AfterManual['category_id'] === 101 && $tx9023AfterManual['categorization_source'] === 'AUTO_RULE'
    && $splitAfterManual['category_id'] === null && (int) $splitAfterManual['is_split'] === 1
    && $reprocessManualRes['skipped_locked_or_split_count'] >= 1,
    'include_manual = true uppdaterade manuella poster (9022, 9023) medan splittad transaktion fortfarande skyddades'
);

// Enskild regel (rule_id) får inte nollställa orelaterade AUTO_RULE-transaktioner
$specialRule = $ruleService->createRule($ctx, ['priority' => 7, 'match_type' => 'CONTAINS', 'pattern' => 'Specialbutik', 'target_category_id' => 106]);
$pdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, category_id, categorization_source, review_status)
            VALUES
            (9025, 1, 10, '2026-12-10', 'Ej Matchad Annan', '-99.00', 1, 'hash_t_9025', 102, 'AUTO_RULE', 'APPROVED'),
            (9026, 1, 10, '2026-12-10', 'Specialbutik Uppsala', '-149.00', 1, 'hash_t_9026', NULL, 'UNASSIGNED', 'NEEDS_REVIEW')");
$singleRuleRes = $reprocessPipeline->reprocessTransactions(1, [
    'rule_id' => (int) $specialRule['id'],
    'run_ai'  => false,
    'ctx'     => $ctx,
]);
$tx9025AfterSingle = (int) $pdo->query('SELECT category_id FROM bank_transactions WHERE id = 9025')->fetchColumn();
$tx9026AfterSingle = $pdo->query('SELECT category_id, categorization_source FROM bank_transactions WHERE id = 9026')->fetch();
$assert(
    $singleRuleRes['updated_by_rule_count'] === 1
    && $singleRuleRes['reset_unmatched_count'] === 0
    && $tx9025AfterSingle === 102
    && (int) $tx9026AfterSingle['category_id'] === 106
    && $tx9026AfterSingle['categorization_source'] === 'AUTO_RULE',
    'rule_id-läge applicerade endast den valda regeln (9026) utan att nollställa övriga AUTO_RULE-rader (9025)'
);

// =============================================================================
// 7. MindStudio API v2 categorize_batch mock-test (exakt verifierat svarsformat)
// =============================================================================
$pdoV2 = createInMemoryPhase13Db();
Database::setConnection($pdoV2);

$pdoV2->exec("INSERT INTO families (id, name) VALUES (2, 'Annan Familj')");
$pdoV2->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, is_active)
              VALUES (1, 1, 'LIQUID_BANK', 'Skandiabanken', 'Allkonto', '****-4', 1)");
$pdoV2->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex, sort_order) VALUES
    (1, 1, 'Mat & Hushåll', 'EXPENSE', '#0F766E', 1),
    (2, 1, 'Huset', 'EXPENSE', '#2563EB', 2),
    (3, 2, 'Övrigt Familj 2', 'EXPENSE', '#64748B', 1)");
$pdoV2->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order) VALUES
    (10, 1, 1, 'Mat', 1),
    (11, 1, 2, 'Hus - el', 1),
    (12, 1, 1, 'Övrigt', 2),
    (13, 1, 1, 'Restaurang', 3),
    (200, 2, 3, 'Hemlig Kategori F2', 1)");
$pdoV2->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2026-12-20', '10.800000')");

// always_review = 1 för tvetydiga elleverantörer (tx 2, 3, 5)
$ruleSvcV2 = new RuleService($pdoV2);
$ruleSvcV2->createRule($ctx, ['priority' => 10, 'match_type' => 'CONTAINS', 'pattern' => 'Ellevio', 'target_category_id' => 11, 'always_review' => true]);
$ruleSvcV2->createRule($ctx, ['priority' => 11, 'match_type' => 'CONTAINS', 'pattern' => 'Fortum', 'target_category_id' => 11, 'always_review' => true]);
$ruleSvcV2->createRule($ctx, ['priority' => 12, 'match_type' => 'CONTAINS', 'pattern' => 'Vattenfall', 'target_category_id' => 11, 'always_review' => true]);

// Godkänt historiskt exempel med känslig data som måste tvättas av PiiScrubber
$pdoV2->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, category_id, categorization_source, review_status)
              VALUES
              (100, 1, 1, '2026-12-01', 'ICA Kvantum personnr 19800101-1234', '-299.00', 1, 'v2_ex_100', 10, 'MANUAL', 'APPROVED'),
              (1, 1, 1, '2026-12-10', 'Willys Märsta kort 4539 1234 5678 9012', '-520.00', 1, 'v2_tx_1', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
              (2, 1, 1, '2026-12-11', 'Ellevio AB konto 9159-123.456-4', '-1250.00', 1, 'v2_tx_2', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
              (3, 1, 1, '2026-12-12', 'Fortum Sverige AB 19800101-1234', '-980.00', 1, 'v2_tx_3', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
              (4, 1, 1, '2026-12-13', 'Okänd Kortbutik AB', '-199.00', 1, 'v2_tx_4', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
              (5, 1, 1, '2026-12-14', 'Vattenfall Försäljning AB', '-1400.00', 1, 'v2_tx_5', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
              (6, 1, 1, '2026-12-15', 'Butik med kors-tenant kategori', '-75.00', 1, 'v2_tx_6', NULL, 'UNASSIGNED', 'NEEDS_REVIEW')");

$v2CapturedPath = null;
$v2CapturedPayload = null;
$v2MockClient = new MindStudioClient($pdoV2, static function (string $path, array $payload) use (&$v2CapturedPath, &$v2CapturedPayload): array {
    $v2CapturedPath = $path;
    $v2CapturedPayload = $payload;
    return [
        'success'     => true,
        'billingCost' => '$0.001425',
        'result'      => [
            'categorization_result' => [
                'suggestions' => [
                    ['tx_id' => 1, 'category_id' => 10, 'confidence_pct' => 95, 'reason' => 'Dagligvaror'],
                    ['tx_id' => 2, 'category_id' => 11, 'confidence_pct' => 62, 'reason' => 'Elräkning (tvetydig bostad)'],
                    ['tx_id' => 3, 'category_id' => 11, 'confidence_pct' => 55, 'reason' => 'Elräkning (tvetydig bostad)'],
                    ['tx_id' => 4, 'category_id' => 12, 'confidence_pct' => 30, 'reason' => 'Osäker transaktionstext'],
                    ['tx_id' => 5, 'category_id' => 11, 'confidence_pct' => 95, 'reason' => 'Hög konfidens men always_review'],
                    ['tx_id' => 999, 'category_id' => 10, 'confidence_pct' => 99, 'reason' => 'Hallucinerat tx_id'],
                    ['tx_id' => 6, 'category_id' => 200, 'confidence_pct' => 99, 'reason' => 'Annan familjs kategori'],
                ],
            ],
        ],
    ];
});

$v2Pipeline = new CategorizationPipeline($pdoV2, $v2MockClient);
$v2Res = $v2Pipeline->runForTransactions($ctx, null, true);

// Request-payload assertions
$sentTxDecoded = is_array($v2CapturedPayload) && is_string($v2CapturedPayload['variables']['transactions_json'] ?? null)
    ? json_decode($v2CapturedPayload['variables']['transactions_json'], true)
    : null;
$sentCatDecoded = is_array($v2CapturedPayload) && is_string($v2CapturedPayload['variables']['categories_json'] ?? null)
    ? json_decode($v2CapturedPayload['variables']['categories_json'], true)
    : null;
$sentExDecoded = is_array($v2CapturedPayload) && is_string($v2CapturedPayload['variables']['examples_json'] ?? null)
    ? json_decode($v2CapturedPayload['variables']['examples_json'], true)
    : null;
$v2PayloadStr = (string) json_encode($v2CapturedPayload, JSON_UNESCAPED_UNICODE);

$assert(
    $v2CapturedPath === '/apps/run'
    && ($v2CapturedPayload['workflow'] ?? null) === 'categorize_batch'
    && ($v2CapturedPayload['includeBillingCost'] ?? null) === true
    && is_array($sentTxDecoded)
    && is_array($sentCatDecoded)
    && is_array($sentExDecoded),
    'MindStudio v2 request använde /apps/run, workflow=categorize_batch, includeBillingCost=true och JSON-kodade variabler'
);

$hintByTxId = [];
$hasExpectedKeys = true;
foreach ($sentTxDecoded ?? [] as $sentRow) {
    $expectedKeys = ['tx_id', 'booking_date', 'amount_sek', 'description_clean', 'account_name', 'always_review_hint'];
    if (array_keys($sentRow) !== $expectedKeys) {
        $hasExpectedKeys = false;
    }
    $hintByTxId[(int) $sentRow['tx_id']] = (bool) $sentRow['always_review_hint'];
}
$assert(
    $hasExpectedKeys
    && ($hintByTxId[1] ?? null) === false
    && ($hintByTxId[2] ?? null) === true
    && ($hintByTxId[3] ?? null) === true
    && ($hintByTxId[4] ?? null) === false
    && ($hintByTxId[5] ?? null) === true
    && ($hintByTxId[6] ?? null) === false,
    'transactions_json innehöll exakta fält och korrekta always_review_hint-flaggor (true för 2, 3, 5)'
);

$assert(
    !str_contains($v2PayloadStr, '9159-123.456-4')
    && !str_contains($v2PayloadStr, '4539 1234 5678 9012')
    && !str_contains($v2PayloadStr, '19800101-1234')
    && str_contains($v2PayloadStr, '[KONTONR-MASKERAT]')
    && str_contains($v2PayloadStr, '[KORTNR-MASKERAT]')
    && str_contains($v2PayloadStr, '[PERSONNR-MASKERAT]'),
    'PiiScrubber maskerade kontonummer, kortnummer och personnummer i både transaktioner och exempel'
);

// Status- och förslagsassertions
$fetchTxAndSugg = static function (PDO $db, int $id): array {
    $tx = $db->query("SELECT category_id, categorization_source, review_status FROM bank_transactions WHERE id = {$id}")->fetch() ?: [];
    $sg = $db->query("SELECT suggested_category_id, confidence_pct, reason, status FROM ai_categorization_suggestions WHERE bank_transaction_id = {$id} ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    return ['tx' => $tx, 'sg' => $sg];
};

$r1 = $fetchTxAndSugg($pdoV2, 1);
$r2 = $fetchTxAndSugg($pdoV2, 2);
$r3 = $fetchTxAndSugg($pdoV2, 3);
$r4 = $fetchTxAndSugg($pdoV2, 4);
$r5 = $fetchTxAndSugg($pdoV2, 5);
$r6 = $fetchTxAndSugg($pdoV2, 6);
$sugg999Count = (int) $pdoV2->query('SELECT COUNT(*) FROM ai_categorization_suggestions WHERE bank_transaction_id = 999')->fetchColumn();

$assert(
    $v2Res['ai_auto'] === 1
    && $v2Res['ai_pending'] === 4
    && $v2Res['unassigned'] === 1
    && $v2Res['ai_error'] === null
    && (int) $r1['tx']['category_id'] === 10
    && $r1['tx']['categorization_source'] === 'AI_AUTO'
    && $r1['tx']['review_status'] === 'APPROVED'
    && is_array($r1['sg'])
    && $r1['sg']['status'] === 'ACCEPTED',
    'tx_id 1 (95 %, ej always_review) sattes till AI_AUTO / APPROVED och förslaget till ACCEPTED'
);

$assert(
    $r2['tx']['categorization_source'] === 'AI_PENDING' && $r2['tx']['review_status'] === 'NEEDS_REVIEW' && (int) ($r2['sg']['confidence_pct'] ?? 0) === 62 && ($r2['sg']['status'] ?? '') === 'PENDING'
    && $r3['tx']['categorization_source'] === 'AI_PENDING' && $r3['tx']['review_status'] === 'NEEDS_REVIEW' && (int) ($r3['sg']['confidence_pct'] ?? 0) === 55 && ($r3['sg']['status'] ?? '') === 'PENDING'
    && $r4['tx']['categorization_source'] === 'AI_PENDING' && $r4['tx']['review_status'] === 'NEEDS_REVIEW' && (int) ($r4['sg']['confidence_pct'] ?? 0) === 30 && ($r4['sg']['status'] ?? '') === 'PENDING',
    'tx_id 2 (62 %), 3 (55 %) och 4 (30 %) landade i AI_PENDING / NEEDS_REVIEW med PENDING-förslag'
);

$assert(
    (int) $r5['tx']['category_id'] === 11
    && $r5['tx']['categorization_source'] === 'AI_PENDING'
    && $r5['tx']['review_status'] === 'NEEDS_REVIEW'
    && is_array($r5['sg'])
    && (int) $r5['sg']['confidence_pct'] === 95
    && $r5['sg']['status'] === 'PENDING',
    'tx_id 5 (95 % men always_review_hint = true) landade i AI_PENDING / NEEDS_REVIEW (aldrig AI_AUTO)'
);

$assert(
    $sugg999Count === 0
    && $r6['tx']['category_id'] === null
    && $r6['tx']['categorization_source'] === 'UNASSIGNED'
    && $r6['sg'] === null,
    'Hallucinerat tx_id (999) och kors-tenant category_id (200) ignorerades strikt'
);

$v2Log = $pdoV2->query("SELECT family_id, user_id, workflow_type, cost_usd, cost_sek, fx_usd_sek, status FROM ai_usage_logs ORDER BY id DESC LIMIT 1")->fetch();
$assert(
    is_array($v2Log)
    && (int) $v2Log['family_id'] === 1
    && (int) $v2Log['user_id'] === 1
    && $v2Log['workflow_type'] === 'CATEGORIZE_BATCH'
    && $v2Log['cost_usd'] === '0.001425'
    && $v2Log['cost_sek'] === '0.02'
    && $v2Log['fx_usd_sek'] === '10.800000'
    && $v2Log['status'] === 'SUCCESS',
    'ai_usage_logs fick rätt USD ($0.001425 -> 0.001425), SEK (0.02 vid 10.80), workflow_type, family_id och user_id'
);

// Fallback USD/SEK-kurs (10.50) + JSON-sträng-fallback med markdown-kodstängsel
$pdoV2->exec('DELETE FROM fx_rates');
$pdoV2->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, category_id, categorization_source, review_status)
              VALUES (7, 1, 1, '2026-12-16', 'Espresso House Kungsgatan', '-65.00', 1, 'v2_tx_7', NULL, 'UNASSIGNED', 'NEEDS_REVIEW')");
$strFallbackClient = new MindStudioClient($pdoV2, static fn (): array => [
    'success'     => true,
    'billingCost' => '$0.001425',
    'result'      => [
        'categorization_result' => "```json\n{\"suggestions\":[{\"tx_id\":7,\"category_id\":13,\"confidence_pct\":91,\"reason\":\"Cafébesök\"}]}\n```",
    ],
]);
$strFallbackRes = (new CategorizationPipeline($pdoV2, $strFallbackClient))->runForTransactions($ctx, [7], true);
$r7 = $fetchTxAndSugg($pdoV2, 7);
$fallbackLog = $pdoV2->query('SELECT cost_usd, cost_sek, fx_usd_sek FROM ai_usage_logs ORDER BY id DESC LIMIT 1')->fetch();
$assert(
    $strFallbackRes['ai_auto'] === 1
    && (int) $r7['tx']['category_id'] === 13
    && $r7['tx']['categorization_source'] === 'AI_AUTO'
    && is_array($fallbackLog)
    && $fallbackLog['cost_usd'] === '0.001425'
    && $fallbackLog['cost_sek'] === '0.01'
    && $fallbackLog['fx_usd_sek'] === '10.500000',
    'Fallback-parsning av markdown-fenced JSON-sträng och fallback_usd_sek_rate (10.50 -> 0.01 SEK) fungerade'
);

// Felhantering: success = false kraschar inte pipelinen och loggar ERROR i ai_usage_logs
$pdoV2->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, category_id, categorization_source, review_status)
              VALUES (8, 1, 1, '2026-12-17', 'Felhanteringsbutik AB', '-120.00', 1, 'v2_tx_8', NULL, 'UNASSIGNED', 'NEEDS_REVIEW')");
$errClient = new MindStudioClient($pdoV2, static fn (): array => [
    'success' => false,
    'error'   => ['message' => 'Simulated MindStudio outage'],
]);
$errRes = (new CategorizationPipeline($pdoV2, $errClient))->runForTransactions($ctx, [8], true);
$errLog = $pdoV2->query('SELECT status, error_code FROM ai_usage_logs ORDER BY id DESC LIMIT 1')->fetch();
$assert(
    $errRes['ai_auto'] === 0
    && is_string($errRes['ai_error'])
    && str_contains($errRes['ai_error'], 'Simulated MindStudio outage')
    && is_array($errLog)
    && $errLog['status'] === 'ERROR',
    'MindStudio success=false kraschade inte pipelinen, returnerade ai_error och loggade status=ERROR'
);

// =============================================================================
// 8. Handlargruppering, Konsistensvakt & Dynamiska familjeexempel (v2.7.1)
// =============================================================================
$assert(
    CategorizationPipeline::buildMerchantKey('2025-10-18 MIO BARKARBY 25, JARFALLA') === 'MIO BARKARBY'
    && CategorizationPipeline::buildMerchantKey('2025-10-19 MIO BARKARBY 25, JARFALLA') === 'MIO BARKARBY',
    'buildMerchantKey ger identisk nyckel (MIO BARKARBY) för båda MIO-raderna'
);
$assert(
    CategorizationPipeline::buildMerchantKey('KORTKÖP 25-10-18 KLARNA*MIO BARKARBY 25, JARFALLA') === 'MIO BARKARBY'
    && CategorizationPipeline::buildMerchantKey('IZ *CAFE LILLA 12, STOCKHOLM') === 'CAFE LILLA'
    && CategorizationPipeline::buildMerchantKey('ZETTLE_*BAGERI 4') === 'BAGERI'
    && CategorizationPipeline::buildMerchantKey('SUMUP *FISKBILEN 99') === 'FISKBILEN'
    && CategorizationPipeline::buildMerchantKey('PAYPAL *SPOTIFY 12345') === 'SPOTIFY'
    && CategorizationPipeline::buildMerchantKey('SWISH ICA KVANTUM') === 'ICA KVANTUM'
    && CategorizationPipeline::buildMerchantKey('AB') === 'AB',
    'buildMerchantKey skalar bort datum, betalprefix, butiksnummer/ort och faller tillbaka vid < 3 tecken'
);

// Lägg till egen möbelkategori i Familj 1 + historik för MIO BARKARBY + hemlig historik i Familj 2
$pdoV2->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, is_active)
              VALUES (2, 2, 'LIQUID_BANK', 'Skandiabanken', 'Allkonto F2', '****-9', 1)");
$pdoV2->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order) VALUES (14, 1, 2, 'Möbler & Inredning', 2)");
$pdoV2->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, category_id, categorization_source, review_status)
              VALUES
              (200, 1, 1, '2025-09-01', '2025-09-01 MIO BARKARBY 25, JARFALLA', '-4500.00', 1, 's8_hist_1', 14, 'MANUAL', 'APPROVED'),
              (201, 1, 1, '2025-09-15', '2025-09-15 MIO BARKARBY 25, JARFALLA 19800101-1234', '-2100.00', 1, 's8_hist_2', 14, 'MANUAL', 'APPROVED'),
              (202, 2, 2, '2025-10-01', '2025-10-01 MIO BARKARBY 25, JARFALLA', '-9999.00', 1, 's8_hist_f2', 200, 'MANUAL', 'APPROVED'),
              (301, 1, 1, '2025-10-18', '2025-10-18 MIO BARKARBY 25, JARFALLA', '-18187.00', 1, 's8_tx_301', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
              (302, 1, 1, '2025-10-18', '2025-10-18 MIO BARKARBY 25, JARFALLA', '-1346.25', 2, 's8_tx_302', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
              (303, 1, 1, '2025-10-18', '2025-10-18 Ellevio AB', '-2400.00', 1, 's8_tx_303', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
              (304, 1, 1, '2025-10-19', '2025-10-19 Ellevio AB', '-650.00', 1, 's8_tx_304', NULL, 'UNASSIGNED', 'NEEDS_REVIEW')");

$s8CapturedPayload = null;
$s8MockClient = new MindStudioClient($pdoV2, static function (string $path, array $payload) use (&$s8CapturedPayload): array {
    $s8CapturedPayload = $payload;
    return [
        'success'     => true,
        'billingCost' => '$0.000500',
        'result'      => [
            'categorization_result' => [
                'suggestions' => [
                    ['tx_id' => 301, 'category_id' => 14, 'confidence_pct' => 94, 'reason' => 'Möbelinköp enligt familjehistorik'],
                    ['tx_id' => 303, 'category_id' => 11, 'confidence_pct' => 70, 'reason' => 'Elräkning (tvetydig)'],
                    ['tx_id' => 304, 'category_id' => 11, 'confidence_pct' => 65, 'reason' => 'Elräkning (tvetydig)'],
                ],
            ],
        ],
    ];
});

$s8Res = (new CategorizationPipeline($pdoV2, $s8MockClient))->runForTransactions($ctx, [301, 302, 303, 304], true);
$s8SentTx = json_decode((string) ($s8CapturedPayload['variables']['transactions_json'] ?? '[]'), true) ?: [];
$s8SentEx = json_decode((string) ($s8CapturedPayload['variables']['examples_json'] ?? '[]'), true) ?: [];
$s8SentTxIds = array_map(static fn (array $r): int => (int) $r['tx_id'], $s8SentTx);

$assert(
    count($s8SentTxIds) === 3
    && in_array(301, $s8SentTxIds, true)
    && !in_array(302, $s8SentTxIds, true)
    && in_array(303, $s8SentTxIds, true)
    && in_array(304, $s8SentTxIds, true),
    'MIO BARKARBY deduplicerades till 1 representant (-18187.00, tx 301) medan always_review Ellevio (303, 304) skickades individuellt'
);

$r301 = $fetchTxAndSugg($pdoV2, 301);
$r302 = $fetchTxAndSugg($pdoV2, 302);
$r303 = $fetchTxAndSugg($pdoV2, 303);
$r304 = $fetchTxAndSugg($pdoV2, 304);
$assert(
    $s8Res['ai_auto'] === 2
    && $s8Res['ai_pending'] === 2
    && (int) $r301['tx']['category_id'] === 14
    && (int) $r302['tx']['category_id'] === 14
    && (int) ($r301['sg']['confidence_pct'] ?? 0) === 94
    && (int) ($r302['sg']['confidence_pct'] ?? 0) === 94
    && $r301['tx']['categorization_source'] === 'AI_AUTO'
    && $r302['tx']['categorization_source'] === 'AI_AUTO'
    && $r303['tx']['categorization_source'] === 'AI_PENDING'
    && $r304['tx']['categorization_source'] === 'AI_PENDING',
    'Båda MIO-transaktionerna fick identisk category_id (14) och confidence_pct (94); Ellevio förblev AI_PENDING'
);

$s8FirstEx = $s8SentEx[0] ?? [];
$s8ExJson = (string) json_encode($s8SentEx, JSON_UNESCAPED_UNICODE);
$assert(
    is_array($s8FirstEx)
    && (int) ($s8FirstEx['category_id'] ?? 0) === 14
    && (int) ($s8FirstEx['times_chosen'] ?? 0) === 2
    && str_contains((string) ($s8FirstEx['description'] ?? ''), 'MIO BARKARBY')
    && str_contains((string) ($s8FirstEx['description'] ?? ''), '[PERSONNR-MASKERAT]')
    && !str_contains($s8ExJson, '19800101-1234')
    && !str_contains($s8ExJson, 'Hemlig Kategori F2')
    && !str_contains($s8ExJson, '"category_id":200'),
    'Dynamiska examples_json prioriterar familjens MIO-historik (times_chosen=2, PII-tvättad) utan cross-tenant-läcka'
);

// Konsistensvakt (efterkontroll): högst confidence_pct vinner
$consistent = CategorizationPipeline::enforceMerchantConsistency([
    401 => [
        'tx_id' => 401, 'tx_row' => [], 'merchant_key' => 'MIO BARKARBY', 'amount_sign' => 'NEG',
        'abs_amount' => '18187.00', 'always_review_hint' => false,
        'category_id' => 14, 'confidence_pct' => 93, 'reason' => 'Möbler', 'model_name' => 'm',
    ],
    402 => [
        'tx_id' => 402, 'tx_row' => [], 'merchant_key' => 'MIO BARKARBY', 'amount_sign' => 'NEG',
        'abs_amount' => '1346.25', 'always_review_hint' => false,
        'category_id' => 12, 'confidence_pct' => 61, 'reason' => 'Övrigt', 'model_name' => 'm',
    ],
]);
$assert(
    $consistent[401]['category_id'] === 14
    && $consistent[402]['category_id'] === 14
    && $consistent[402]['confidence_pct'] === 93,
    'enforceMerchantConsistency låter högst confidence_pct vinna för hela handlargruppen'
);

// =============================================================================
// 9. Kontobundna kategoriseringsregler (account_id & specificitetsordning, v2.7.2)
// =============================================================================
$pdoV2->exec("INSERT INTO accounts (id, family_id, account_category, institution, display_name, account_number_masked, is_active) VALUES
    (3, 1, 'LIQUID_BANK', 'Skandiabanken', 'Åsas konto', '****2815', 1),
    (4, 1, 'LIQUID_BANK', 'Skandiabanken', 'Gemensamt', '****5500', 1)");
$pdoV2->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex, sort_order) VALUES
    (4, 1, 'Inkomster', 'INCOME', '#059669', 0)");
$pdoV2->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order) VALUES
    (15, 1, 4, 'Lön Janne', 1),
    (16, 1, 4, 'Lön Åsa', 2),
    (17, 1, 4, 'Lön Övrigt', 3)");

// Cross-tenant account_id (konto 2 tillhör Familj 2) måste nekas
$crossTenantRejected = false;
try {
    $ruleSvcV2->createRule($ctx, [
        'priority'           => 50,
        'match_type'         => 'CONTAINS',
        'pattern'            => 'Lön',
        'account_id'         => 2,
        'target_category_id' => 15,
    ]);
} catch (InvalidArgumentException) {
    $crossTenantRejected = true;
}
$assert($crossTenantRejected, 'RuleService avvisar account_id som tillhör en annan familj (TenantGuard)');

// Generell regel med LÄGRE prioritetsnummer (1 = "högre prio") vs kontospecifika regler (100)
$ruleGenericLon = $ruleSvcV2->createRule($ctx, [
    'priority'           => 1,
    'match_type'         => 'CONTAINS',
    'pattern'            => 'Lön',
    'account_id'         => null,
    'target_category_id' => 17,
]);
$ruleJanneLon = $ruleSvcV2->createRule($ctx, [
    'priority'           => 100,
    'match_type'         => 'CONTAINS',
    'pattern'            => 'Lön',
    'account_id'         => 1, // Allkonto (****-4)
    'target_category_id' => 15, // Lön Janne
]);
$ruleAsaLon = $ruleSvcV2->createRule($ctx, [
    'priority'           => 100,
    'match_type'         => 'CONTAINS',
    'pattern'            => 'Lön',
    'account_id'         => 3, // Åsas konto (****2815)
    'target_category_id' => 16, // Lön Åsa
]);

$assert(
    $ruleAsaLon['account_id'] === 3
    && $ruleAsaLon['account_display_name'] === 'Åsas konto'
    && $ruleAsaLon['account_number_masked'] === '****2815'
    && count($ruleSvcV2->listRules(1, 'Lön', false, '3')) === 1
    && count($ruleSvcV2->listRules(1, 'Lön', false, 'global')) === 1,
    'RuleService returnerar kontonamn/maskat suffix och filtrerar på specifikt account_id & global'
);

$pdoV2->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, category_id, categorization_source, review_status) VALUES
    (501, 1, 1, '2026-12-25', 'Lön', '45000.00', 1, 's9_tx_501', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
    (502, 1, 3, '2026-12-25', 'Lön', '42000.00', 1, 's9_tx_502', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
    (503, 1, 4, '2026-12-25', 'Lön', '1000.00', 1, 's9_tx_503', NULL, 'UNASSIGNED', 'NEEDS_REVIEW')");

$s9Res = (new CategorizationPipeline($pdoV2))->runForTransactions($ctx, [501, 502, 503], false);
$t501 = $fetchTxAndSugg($pdoV2, 501);
$t502 = $fetchTxAndSugg($pdoV2, 502);
$t503 = $fetchTxAndSugg($pdoV2, 503);
$assert(
    (int) $t501['tx']['category_id'] === 15
    && (int) $t502['tx']['category_id'] === 16
    && (int) $t503['tx']['category_id'] === 17
    && $t501['tx']['categorization_source'] === 'AUTO_RULE'
    && $t502['tx']['categorization_source'] === 'AUTO_RULE'
    && $t503['tx']['categorization_source'] === 'AUTO_RULE',
    'Kontobundna regler (prio 100) vinner över generell Lön-regel (prio 1); 3:e kontot faller tillbaka på generell regel'
);

// Kör om regler (dry_run + rule_id): återställ 501/502 till annan kategori och bekräfta att single-rule-läge respekterar account_id
$pdoV2->exec("UPDATE bank_transactions SET category_id = 17, categorization_source = 'AUTO_RULE', review_status = 'APPROVED' WHERE id IN (501, 502)");
$s9Dry = (new CategorizationPipeline($pdoV2))->reprocessTransactions(1, [
    'rule_id' => (int) $ruleAsaLon['id'],
    'dry_run' => true,
    'ctx'     => $ctx,
]);
$s9Apply = (new CategorizationPipeline($pdoV2))->reprocessTransactions(1, [
    'rule_id' => (int) $ruleAsaLon['id'],
    'dry_run' => false,
    'ctx'     => $ctx,
]);
$assert(
    $s9Dry['scanned_count'] === 1
    && $s9Dry['updated_by_rule_count'] === 1
    && $s9Apply['updated_by_rule_count'] === 1
    && (int) $fetchTxAndSugg($pdoV2, 502)['tx']['category_id'] === 16
    && (int) $fetchTxAndSugg($pdoV2, 501)['tx']['category_id'] === 17,
    'Single-rule reprocess & dry_run filtrerar strikt på regelns account_id (Åsas konto uppdateras, Allkonto rörs ej)'
);

// =============================================================================
// 10. Inaktiva kategorier i regler, transaktioner, splittar & AI-pipeline (v2.17.0)
// =============================================================================
$pdoV2->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order, is_active) VALUES (18, 1, 2, 'Gammal Inaktiv', 99, 0)");

// 10a. RuleService blockerar ny regel mot inaktiv målkategori
$ruleInactiveBlocked = false;
try {
    $ruleSvcV2->createRule($ctx, [
        'priority'           => 90,
        'match_type'         => 'CONTAINS',
        'pattern'            => 'GammalButik',
        'target_category_id' => 18,
    ]);
} catch (InvalidArgumentException $e) {
    $ruleInactiveBlocked = str_contains($e->getMessage(), 'inaktiv kategori');
}
$assert($ruleInactiveBlocked, 'RuleService::createRule blockerar mappningsregel mot inaktiv kategori');

// 10b. TransactionService::reviewTransactions blockerar manuell kategorisering mot inaktiv kategori
$pdoV2->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, intra_day_seq, row_hash, category_id, categorization_source, review_status)
              VALUES
              (601, 1, 1, '2025-11-01', 'Historisk köp', '-100.00', 1, 's10_tx_601', 18, 'MANUAL', 'APPROVED'),
              (602, 1, 1, '2025-11-02', 'Ny köp', '-200.00', 1, 's10_tx_602', NULL, 'UNASSIGNED', 'NEEDS_REVIEW'),
              (603, 1, 1, '2025-11-03', 'Förslag inaktiv', '-150.00', 1, 's10_tx_603', 18, 'AI_PENDING', 'NEEDS_REVIEW')");

$txSvcV2 = new TransactionService($pdoV2);
$revManualBlocked = false;
try {
    $txSvcV2->reviewTransactions($ctx, [602], 'MANUAL', 18);
} catch (InvalidArgumentException $e) {
    $revManualBlocked = str_contains($e->getMessage(), 'inaktiv kategori');
}
$revApproveBlocked = false;
try {
    $txSvcV2->reviewTransactions($ctx, [603], 'APPROVE', null);
} catch (InvalidArgumentException $e) {
    $revApproveBlocked = str_contains($e->getMessage(), 'inaktiv kategori');
}
$assert($revManualBlocked && $revApproveBlocked, 'TransactionService::reviewTransactions blockerar både manuell mappning och godkännande mot inaktiv kategori');

// 10c. updateTransaction blockerar byte till inaktiv kategori, men tillåter extraordinär-redigering på befintlig inaktiv historik
$updInactiveBlocked = false;
try {
    $txSvcV2->updateTransaction($ctx, 602, ['category_id' => 18]);
} catch (InvalidArgumentException $e) {
    $updInactiveBlocked = str_contains($e->getMessage(), 'inaktiv kategori');
}
$histExtraUpdated = $txSvcV2->updateTransaction($ctx, 601, ['category_id' => 18, 'is_extraordinary' => true, 'extraordinary_note' => 'Engångs']);
$assert(
    $updInactiveBlocked && $histExtraUpdated['is_extraordinary'] === true && (int) $histExtraUpdated['category_id'] === 18,
    'TransactionService::updateTransaction blockerar byte till inaktiv kategori men bevarar befintlig historik vid ändring av extraordinär-flagga'
);

// 10d. SplitService blockerar split-rad mot inaktiv kategori
$splitSvcV2 = new SplitService($pdoV2);
$splitInactiveBlocked = false;
try {
    $splitSvcV2->saveSplits($ctx, 602, [
        ['category_id' => 14, 'amount_sek' => '-100.00'],
        ['category_id' => 18, 'amount_sek' => '-100.00'],
    ]);
} catch (InvalidArgumentException $e) {
    $splitInactiveBlocked = str_contains($e->getMessage(), 'inaktiv kategori');
}
$assert($splitInactiveBlocked, 'SplitService::saveSplits blockerar delrad mot inaktiv kategori');

// 10e. AI-pipeline exkluderar inaktiva kategorier från categories_json och avvisar AI-förslag mot inaktiv kategori
$s10Captured = null;
$s10Mock = new MindStudioClient($pdoV2, static function (string $path, array $payload) use (&$s10Captured): array {
    $s10Captured = $payload;
    return [
        'success'     => true,
        'billingCost' => '$0.000100',
        'result'      => [
            'categorization_result' => [
                'suggestions' => [
                    ['tx_id' => 602, 'category_id' => 18, 'confidence_pct' => 98, 'reason' => 'Försök mot inaktiv'],
                ],
            ],
        ],
    ];
});
(new CategorizationPipeline($pdoV2, $s10Mock))->runForTransactions($ctx, [602], true);
$s10SentCats = (string) ($s10Captured['variables']['categories_json'] ?? '');
$r602 = $fetchTxAndSugg($pdoV2, 602);
$assert(
    !str_contains($s10SentCats, 'Gammal Inaktiv') && $r602['tx']['category_id'] === null,
    'CategorizationPipeline exkluderar inaktiv kategori ur categories_json och avvisar AI-förslag mot inaktiv kategori'
);

// =============================================================================
// 11. Automatisk saldosynk vid bank- & kreditkortsimport + rollback + retroaktiv synk
// =============================================================================
Database::setConnection($pdo);
$pdo->exec("DELETE FROM account_balance_snapshots WHERE family_id = 1");

// 11a. Nyast först med flera transaktioner på samma datum (2026-12-20)
$newestFirstCsv = $tmpDir . '/sync_newest_first.csv';
file_put_contents($newestFirstCsv, implode("\n", [
    'Bokf. datum;Beskrivning;Belopp;Saldo',
    '2026-12-20;ICA Kvantum;-300,00;42 150,00',
    '2026-12-20;Kaffe Bar;-50,00;42 450,00',
    '2026-12-19;Lön;20 000,00;42 500,00',
]));
$resNewest = $importService->importFromTempFile($ctx, $newestFirstCsv, 'sync_newest_first.csv', 'SKANDIABANKEN_CSV', 12, ['run_pipeline' => false]);
$snap19 = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-19'")->fetchColumn();
$snap20 = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-20'")->fetchColumn();
$snap20Src = (string) $pdo->query("SELECT source FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-20'")->fetchColumn();
$assert(
    $snap19 === '42500.00'
    && $snap20 === '42150.00'
    && $snap20Src === 'IMPORT'
    && (int) ($resNewest['balance_snapshots_upserted'] ?? 0) === 2
    && ($resNewest['updated_account_balances'][0]['latest_balance_sek'] ?? '') === '42150.00'
    && ($resNewest['updated_account_balances'][0]['latest_snapshot_date'] ?? '') === '2026-12-20',
    'Nyast-först bankimport med flera transaktioner samma dag sparade exakt slutsaldo (42 150,00 kr) i account_balance_snapshots och returnerade kvitto'
);

// 11b. Äldst först med flera transaktioner på samma datum (2026-12-21)
$oldestFirstCsv = $tmpDir . '/sync_oldest_first.csv';
file_put_contents($oldestFirstCsv, implode("\n", [
    'Bokf. datum;Beskrivning;Belopp;Saldo',
    '2026-12-20;Tidigare rad;-100,00;42 150,00',
    '2026-12-21;Bageri;-40,00;42 110,00',
    '2026-12-21;Apotek;-110,00;42 000,00',
]));
$resOldest = $importService->importFromTempFile($ctx, $oldestFirstCsv, 'sync_oldest_first.csv', 'SKANDIABANKEN_CSV', 12, ['run_pipeline' => false]);
$snap21 = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-21'")->fetchColumn();
$assert(
    $snap21 === '42000.00' && (int) ($resOldest['balance_snapshots_upserted'] ?? 0) === 1,
    'Äldst-först bankimport med flera transaktioner samma dag sparade exakt slutsaldo (42 000,00 kr)'
);

// 11c. Kreditkort (invert_amounts = true + positiv skuldkolumn -> sparas negativt)
$ccCsv = $tmpDir . '/sync_credit_card.csv';
file_put_contents($ccCsv, implode("\n", [
    'Köpdatum;Inköpsställe;Belopp;Saldo',
    '2026-12-22;Hotell;2 450,00;12 450,00',
    '2026-12-21;Restaurang;1 000,00;10 000,00',
]));
$resCc = $importService->importFromTempFile($ctx, $ccCsv, 'sync_credit_card.csv', 'SKANDIABANKEN_CSV', 11, ['run_pipeline' => false, 'invert_amounts' => true]);
$ccSnap22 = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 11 AND snapshot_date = '2026-12-22'")->fetchColumn();
$ccSnap21 = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 11 AND snapshot_date = '2026-12-21'")->fetchColumn();
$assert(
    $ccSnap22 === '-12450.00' && $ccSnap21 === '-10000.00' && (int) ($resCc['balance_snapshots_upserted'] ?? 0) === 2,
    'Kreditkortsimport (CREDIT_CARD) med positiv skuldkolumn sparade negativt saldo (-12 450,00 kr)'
);

// 11d. Äldre fil skriver inte över nyare saldo och aldrig över MANUAL snapshot
$pdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source, note)
            VALUES (1, 12, '2026-12-15', '99999.00', 'MANUAL', 'Manuell kontroll')");
$olderCsv = $tmpDir . '/sync_older.csv';
file_put_contents($olderCsv, implode("\n", [
    'Bokf. datum;Beskrivning;Belopp;Saldo',
    '2026-12-15;Gammal rad;-50,00;30 000,00',
    '2026-12-14;Äldre rad;-20,00;30 050,00',
]));
$resOlder = $importService->importFromTempFile($ctx, $olderCsv, 'sync_older.csv', 'SKANDIABANKEN_CSV', 12, ['run_pipeline' => false]);
$snap15After = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-15'")->fetchColumn();
$snap21AfterOlder = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-21'")->fetchColumn();
$assert(
    $snap15After === '99999.00' && $snap21AfterOlder === '42000.00' && (int) ($resOlder['balance_sync']['balance_snapshots_skipped_manual'] ?? 0) === 1,
    'Äldre bankfil skrev inte över nyare saldo (2026-12-21) eller MANUAL-snapshot (2026-12-15)'
);

// 11e. Dubblettfil fyller i saknade snapshots
$pdo->exec("DELETE FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-14'");
$dupCsv = $tmpDir . '/sync_older_dup.csv';
file_put_contents($dupCsv, implode("\n", [
    'Bokf. datum;Beskrivning;Belopp;Saldo',
    '2026-12-15;Gammal rad;-50,00;30 000,00',
    '2026-12-14;Äldre rad;-20,00;30 050,00',
]));
$resDupBackfill = $importService->importFromTempFile($ctx, $dupCsv, 'sync_older_dup.csv', 'SKANDIABANKEN_CSV', 12, ['run_pipeline' => false]);
$snap14Backfilled = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-14'")->fetchColumn();
$assert(
    (int) ($resDupBackfill['inserted_new'] ?? -1) === 0
    && (int) ($resDupBackfill['skipped_duplicates'] ?? 0) === 2
    && $snap14Backfilled === '30050.00',
    'Ren dubblettfil (0 nya transaktioner) fyllde i saknad snapshot för 2026-12-14'
);

// 11f. Rollback av bankimport raderar både bank_transactions och batchens account_balance_snapshots
$rbBank = $importService->rollbackBatch($ctx, (int) $resOldest['batch_id']);
$snap21AfterRb = $pdo->query("SELECT COUNT(*) FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-21'")->fetchColumn();
$snap20StillThere = $pdo->query("SELECT COUNT(*) FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-20'")->fetchColumn();
$snap15ManualStillThere = $pdo->query("SELECT COUNT(*) FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-15' AND source = 'MANUAL'")->fetchColumn();
$assert(
    $rbBank['status'] === 'ROLLED_BACK'
    && (int) ($rbBank['deleted_balance_snapshots'] ?? 0) === 1
    && (int) $snap21AfterRb === 0
    && (int) $snap20StillThere === 1
    && (int) $snap15ManualStillThere === 1,
    'Rollback av bankimport raderade både bank_transactions och batchens snapshots utan att röra andra batcher eller MANUAL'
);

// 11g. Retroaktiv synk skapar saknade snapshots från befintliga bank_transactions och är idempotent
$pdo->exec("DELETE FROM account_balance_snapshots WHERE family_id = 1 AND source = 'IMPORT'");
$syncSvc = new BankBalanceSnapshotSyncService($pdo);
$retro1 = $syncSvc->syncFromExistingTransactions(1, null, false);
$retroSnap20 = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-20'")->fetchColumn();
$retroCc22 = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 11 AND snapshot_date = '2026-12-22'")->fetchColumn();
$retroManual15 = (string) $pdo->query("SELECT balance_sek FROM account_balance_snapshots WHERE family_id = 1 AND account_id = 12 AND snapshot_date = '2026-12-15' AND source = 'MANUAL'")->fetchColumn();
$retro2 = $syncSvc->syncFromExistingTransactions(1, null, false);
$assert(
    (int) ($retro1['balance_snapshots_inserted'] ?? 0) >= 4
    && $retroSnap20 === '42150.00'
    && $retroCc22 === '-12450.00'
    && $retroManual15 === '99999.00'
    && (int) ($retro2['balance_snapshots_upserted'] ?? -1) === 0,
    'Retroaktiv synk fyllde i saknade bank- och kreditkortssnapshots korrekt (idempotent på 2:a körning, bevarade MANUAL)'
);

Database::setConnection(null);

echo "\nResultat Fas 1.3: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);

// -----------------------------------------------------------------------------
// Hjälpfunktioner för testdata
// -----------------------------------------------------------------------------

function createInMemoryPhase13Db(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->sqliteCreateFunction('MONTH', static fn (string $date): int => (int) substr($date, 5, 2), 1);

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
    $pdo->exec("CREATE TABLE column_header_aliases (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NULL,
        scope_key TEXT NOT NULL UNIQUE,
        source_profile TEXT NOT NULL,
        source_header TEXT NOT NULL,
        canonical_field TEXT NOT NULL,
        is_active INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE category_groups (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        flow_type TEXT NOT NULL,
        color_hex TEXT NOT NULL DEFAULT '#0F766E',
        sort_order INTEGER NOT NULL DEFAULT 0,
        is_active INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        category_group_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        sort_order INTEGER NOT NULL DEFAULT 0,
        is_active INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec('CREATE TABLE budget_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_year INTEGER NOT NULL, version_no INTEGER NOT NULL DEFAULT 1, effective_from_month INTEGER NOT NULL DEFAULT 1, label TEXT NOT NULL, note TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    $pdo->exec("CREATE TABLE budget_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_version_id INTEGER NOT NULL, category_id INTEGER NOT NULL, month_no INTEGER NOT NULL, amount_sek TEXT NOT NULL DEFAULT '0.00')");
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
        raw_row_json TEXT NULL,
        UNIQUE (family_id, row_hash)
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
    $pdo->exec("CREATE TABLE categorization_rules (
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
        hit_count INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE ai_categorization_suggestions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        bank_transaction_id INTEGER NOT NULL,
        suggested_category_id INTEGER NOT NULL,
        confidence_pct INTEGER NOT NULL,
        reason TEXT NULL,
        model_name TEXT NULL,
        status TEXT NOT NULL DEFAULT 'PENDING',
        decided_by_user_id INTEGER NULL,
        decided_at TEXT NULL
    )");
    $pdo->exec("CREATE TABLE transfer_links (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        from_transaction_id INTEGER NOT NULL,
        to_transaction_id INTEGER NOT NULL,
        match_method TEXT NOT NULL DEFAULT 'AUTO',
        confidence_pct INTEGER NOT NULL DEFAULT 100,
        created_by_user_id INTEGER NULL
    )");
    $pdo->exec('CREATE TABLE fx_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, base_currency TEXT NOT NULL, quote_currency TEXT NOT NULL, rate_date TEXT NOT NULL, rate TEXT NOT NULL)');
    $pdo->exec("CREATE TABLE ai_usage_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        user_id INTEGER NULL,
        workflow_type TEXT NOT NULL,
        model_name TEXT NULL,
        tokens_in INTEGER NOT NULL DEFAULT 0,
        tokens_out INTEGER NOT NULL DEFAULT 0,
        cost_usd TEXT NOT NULL DEFAULT '0.000000',
        cost_sek TEXT NOT NULL DEFAULT '0.00',
        fx_usd_sek TEXT NOT NULL DEFAULT '10.500000',
        latency_ms INTEGER NULL,
        status TEXT NOT NULL DEFAULT 'SUCCESS',
        error_code TEXT NULL
    )");
    $pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NOT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL)');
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

    $pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Testfamiljen')");
    $pdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@familj1.se')");

    return $pdo;
}

function createSkandiaXlsx(string $path): void
{
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Kreditkort" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Köpdatum</t></is></c><c r="B1" t="inlineStr"><is><t>Inköpsställe</t></is></c><c r="C1" t="inlineStr"><is><t>Belopp</t></is></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>2026-12-11</t></is></c><c r="B2" t="inlineStr"><is><t>SJ AB</t></is></c><c r="C2" t="inlineStr"><is><t>-1 250,00</t></is></c></row></sheetData></worksheet>');
    $zip->close();
}

function createSkandiaRealFormatXlsx(string $path): void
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
        . '<x:row r="5"><x:c r="A5" t="str"><x:v>2026-12-12</x:v></x:c><x:c r="B5" t="str"><x:v>Pressbyrån 9150-443.374-4</x:v></x:c><x:c r="C5"><x:v>-18.92</x:v></x:c><x:c r="D5"><x:v>71479.63</x:v></x:c></x:row>'
        . '<x:row r="6"><x:c r="A6" t="str"><x:v>2026-12-13</x:v></x:c><x:c r="B6" t="str"><x:v>ICA Kvantum</x:v></x:c><x:c r="C6" t="str"><x:v>-1 234,50</x:v></x:c><x:c r="D6"><x:v>70245.13</x:v></x:c></x:row>'
        . '</x:sheetData>'
        . '</x:worksheet>';
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();
}

function createMinimalTextPdf(string $path, string $textLine): void
{
    $streamPayload = "BT /F1 12 Tf 50 750 Td (" . $textLine . ") Tj ET";
    $compressed = gzcompress($streamPayload);
    $pdf = "%PDF-1.4\n1 0 obj<< /Length " . strlen($compressed) . " /Filter /FlateDecode >>\nstream\n" . $compressed . "\nendstream\nendobj\n%%EOF";
    file_put_contents($path, $pdf);
}
