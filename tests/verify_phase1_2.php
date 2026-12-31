#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifieringsskript för Fas 1.2:
 *   1. Kontokryptering, Blind Index & maskning över flera kontoklasser
 *   2. Svensk standardmall (13 huvud- / 43 underkategorier)
 *   3. BudgetAndForecastEngine (v1 + revidering v2 fr.o.m. månad 7, bcmath-summor & helårsprognos)
 *   4. ExcelSeedImporter + XlsxReader för "Hjälp data" (Ekonomiuppföljning v4.xlsm):
 *      - Konton i A–C ignoreras, underkategori/huvudkategori i E–F, regler i H–I,
 *        glesa XML-rader utan A–D samt rich-text <r><t> i sharedStrings.xml
 *   5. ExcelSeedImporter + XlsxReader för "Budgetuträkning 2026 ny.xlsx":
 *      - Läser "Avstämning!C1" (budgetår), "Budget Diagram" (huvudkategorier),
 *        "Budget utgifter" (block med Summa:-rad, parentesrad "(inkl ...)", fallback utan Summa:,
 *        0-kr-kategorier, t="str" & <f>+<v> formler, sheet7 utan inledande '/') och
 *        "Budget inkomster" (D–O, detaljerade löner + 0-kr-rader)
 *      - Ignorerar fliken "Inmatning budget" helt
 *      - Verifierar exakta årssummor (1 038 500 kr intäkter / 974 303 kr utgifter & sparande)
 *      - Verifierar omedelbar filradering (@unlink)
 *
 * Körs via CLI: php tests/verify_phase1_2.php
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
use MinEkonomi\Services\Budget\BudgetAndForecastEngine;
use MinEkonomi\Services\Budget\CategoryService;
use MinEkonomi\Services\Import\ExcelSeedImporter;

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

// -----------------------------------------------------------------------------
// 1. Kontokryptering, Blind Index & maskning över flera kontoklasser
// -----------------------------------------------------------------------------
Config::loadArray([
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY'          => 'base64:' . base64_encode(random_bytes(32)),
    ],
]);

$crypto = new CryptoService();
$samples = [
    ['class' => 'LIQUID_BANK', 'inst' => 'Skandiabanken', 'num' => '9159-123.456-4', 'vis' => 1, 'mask' => '****-4'],
    ['class' => 'CREDIT_CARD', 'inst' => 'Skandiabanken', 'num' => '4539 1234 5678 9012', 'vis' => 4, 'mask' => '****-9012'],
    ['class' => 'INVESTMENT',  'inst' => 'Avanza',        'num' => '12348912', 'vis' => 4, 'mask' => '****-8912'],
    ['class' => 'LIABILITY',   'inst' => 'SBAB',          'num' => '8800-99112233', 'vis' => 4, 'mask' => '****-2233'],
];

foreach ($samples as $s) {
    $enc = $crypto->encryptAccountNumber(1, $s['num']);
    $dec = $crypto->decryptAccountNumber(1, $enc);
    $bidx1 = $crypto->computeBlindIndex(1, $s['inst'], $s['num']);
    $bidx2 = $crypto->computeBlindIndex(2, $s['inst'], $s['num']);
    $masked = $crypto->maskAccountNumber($s['num'], $s['vis']);

    $assert($dec === $s['num'], "Kryptering/dekryptering OK för {$s['class']}");
    $assert($bidx1 !== $bidx2, "Blind Index tenant-isolerat för {$s['class']}");
    $assert($masked === $s['mask'], "Maskning korrekt ({$masked}) för {$s['class']}");
}

// -----------------------------------------------------------------------------
// 2. Svensk standardmall (13 huvudkategorier, 43 underkategorier, 6 flow_types)
// -----------------------------------------------------------------------------
$template = CategoryService::swedishDefaultTemplate();
$totalSub = 0;
$flows = [];
foreach ($template as $g) {
    $totalSub += count($g['categories']);
    $flows[$g['flow_type']] = true;
}
$assert(count($template) === 13, 'Svensk standardmall innehåller exakt 13 huvudkategorier');
$assert($totalSub === 43, 'Svensk standardmall innehåller exakt 43 underkategorier');
$assert(count($flows) === 6, 'Svensk standardmall täcker alla 6 flow_types');

// -----------------------------------------------------------------------------
// 3. BudgetAndForecastEngine: v1 + revidering v2 fr.o.m. månad 7, bcmath & helårsprognos
// -----------------------------------------------------------------------------
$tree = [
    [
        'id' => 1, 'name' => 'Intäkter', 'flow_type' => 'INCOME', 'color_hex' => '#059669',
        'categories' => [['id' => 10, 'name' => 'Lön']],
    ],
    [
        'id' => 2, 'name' => 'Boende & Hus', 'flow_type' => 'EXPENSE', 'color_hex' => '#0F766E',
        'categories' => [['id' => 20, 'name' => 'Hus - el']],
    ],
    [
        'id' => 3, 'name' => 'Sparande', 'flow_type' => 'SAVING', 'color_hex' => '#059669',
        'categories' => [['id' => 30, 'name' => 'Avanza ISK']],
    ],
];

$versions = [
    ['id' => 101, 'budget_year' => 2026, 'version_no' => 1, 'effective_from_month' => 1, 'label' => 'v1'],
    ['id' => 102, 'budget_year' => 2026, 'version_no' => 2, 'effective_from_month' => 7, 'label' => 'v2 juli'],
];

$lines = [
    101 => [
        10 => array_fill(1, 12, '50000.00'),
        20 => array_fill(1, 12, '2000.00'),
        30 => array_fill(1, 12, '10000.00'),
    ],
    102 => [
        10 => array_fill(7, 6, '55000.00'),
        20 => array_fill(7, 6, '1500.00'),
        30 => array_fill(7, 6, '12000.00'),
    ],
];

$actuals = [
    10 => [1 => '50000.00', 2 => '50000.00', 3 => '50000.00'],
    20 => [1 => '-2500.00', 2 => '-2500.00', 3 => '-2500.00'],
    30 => [1 => '-10000.00', 2 => '-10000.00', 3 => '-10000.00'],
];

$result = BudgetAndForecastEngine::computeMatrixAndForecast($tree, $versions, $lines, $actuals, 3);

$assert($result['active_revision_split_month'] === 7, 'Aktiv revideringsgräns detekterad vid månad 7 (jul)');
$assert($result['effective_version_by_month'][6]['version_no'] === 1, 'Juni använder budgetversion v1');
$assert($result['effective_version_by_month'][7]['version_no'] === 2, 'Juli använder budgetversion v2');

$lonCat = $result['groups'][0]['categories'][0];
$assert($lonCat['annual_budget_sek'] === '630000.00', 'Effektiv årsbudget Lön = 630000.00');
$assert($lonCat['annual_budget_v1_sek'] === '600000.00', 'Ursprunglig v1 årsbudget Lön = 600000.00');
$assert($lonCat['revision_delta_sek'] === '30000.00', 'Revideringsdifferens Lön = +30000.00');
$assert($lonCat['full_year_forecast_sek'] === '630000.00', 'Helårsprognos Lön = 630000.00');

$elCat = $result['groups'][1]['categories'][0];
$assert($elCat['annual_budget_sek'] === '21000.00', 'Effektiv årsbudget Hus - el = 21000.00');
$assert($elCat['actual_ytd_sek'] === '7500.00', 'Utfall YTD Hus - el = 7500.00');
$assert($elCat['full_year_forecast_sek'] === '22500.00', 'Helårsprognos Hus - el = 22500.00 (7500 + 15000)');
$assert($elCat['variance_ytd_sek'] === '-1500.00', 'YTD-avvikelse Hus - el = -1500.00 (ogynnsam utgift över budget)');

$assert($result['summary']['saving']['annual_budget_sek'] === '132000.00', 'Totalt sparande årsbudget = 132000.00');
$assert($result['summary']['savings_rate_pct']['annual_budget_pct'] === '21.0', 'Sparkvot årsbudget = 21.0 %');

// Verifiera att BudgetAndForecastEngine visar aktiva kategorier även helt utan budget_lines / med 0 kr
$treeWithZero = array_merge($tree, [[
    'id' => 4, 'name' => 'Båt', 'flow_type' => 'EXPENSE', 'color_hex' => '#2563EB',
    'categories' => [['id' => 40, 'name' => 'Båt - underhåll']],
]]);
$resWithZero = BudgetAndForecastEngine::computeMatrixAndForecast($treeWithZero, $versions, $lines, $actuals, 3);
$boatCat = $resWithZero['groups'][3]['categories'][0] ?? null;
$assert(
    $boatCat !== null && $boatCat['annual_budget_sek'] === '0.00' && count($boatCat['months']) === 12,
    'BudgetAndForecastEngine visar aktiva kategorier med 0,00 kr / utan budget_lines i alla 12 månader'
);

// -----------------------------------------------------------------------------
// 4. ExcelSeedImporter: "Hjälp data" (Ekonomiuppföljning v4.xlsm)
// -----------------------------------------------------------------------------
$tmpRulesXlsx = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'minekonomi_rules_test_' . bin2hex(random_bytes(6)) . '.xlsx';
createHelpDataXlsx($tmpRulesXlsx);

$assert(is_file($tmpRulesXlsx), 'Temporär Hjälp data-.xlsx skapad inför importtest');

$importer = new ExcelSeedImporter();
$parsedRules = $importer->parseAndCleanupFile($tmpRulesXlsx, ExcelSeedImporter::MODE_RULES, null, 'Ekonomiuppföljning v4.xlsm');

$assert(!is_file($tmpRulesXlsx), 'ExcelSeedImporter raderade Hjälp data-källfil omedelbart (unlink)');

$importedCatNames = array_map(static fn (array $c): string => $c['category'], $parsedRules['rules_data']['categories']);
$importedGroupNames = array_unique(array_map(static fn (array $c): string => $c['group'], $parsedRules['rules_data']['categories']));

$forbiddenAccounts = ['Allkonto', 'Åsas konto', 'Bilkonto', 'Sparkonto', 'Huskonto', 'Kredikortskonto', 'Justering', 'Skandiabanken'];
$accountLeakFound = false;
foreach ($forbiddenAccounts as $accName) {
    if (in_array($accName, $importedCatNames, true) || in_array($accName, $importedGroupNames, true)) {
        $accountLeakFound = true;
    }
}
$assert(!$accountLeakFound, '0 kontonamn från kolumn A–C importerades som kategorier eller huvudkategorier');

$assert(count($parsedRules['rules_data']['categories']) === 5, 'Alla 5 underkategorier från kolumn E/F lästes in (inkl. glesa XML-rader)');
$assert(in_array('Hus - el', $importedCatNames, true), 'Underkategori "Hus - el" (från rad med A–C) hittades i kolumn E');
$assert(in_array('Nfj - el', $importedCatNames, true), 'Underkategori "Nfj - el" (från gles XML-rad utan A–D) hittades i kolumn E');
$assert(in_array('Presenter och julklappar', $importedGroupNames, true), 'Rich-text <r><t> sharedString "Presenter och julklappar" tolkades korrekt');

$flowByGroup = [];
foreach ($parsedRules['rules_data']['categories'] as $c) {
    $flowByGroup[$c['group']] = $c['flow_type'];
}
$assert(($flowByGroup['Intäkter'] ?? '') === 'INCOME', 'Huvudkategori "Intäkter" fick flow_type = INCOME');
$assert(($flowByGroup['Sparande'] ?? '') === 'SAVING', 'Huvudkategori "Sparande" fick flow_type = SAVING');
$assert(($flowByGroup['Hus kostnader'] ?? '') === 'EXPENSE', 'Huvudkategori "Hus kostnader" fick flow_type = EXPENSE');
$assert(($flowByGroup['Norrfjärd'] ?? '') === 'EXPENSE', 'Huvudkategori "Norrfjärd" fick flow_type = EXPENSE');

$assert(count($parsedRules['rules_data']['rules']) === 4, 'Alla 4 regler från kolumn H/I lästes in (inkl. gles rad utan A–G)');
$byPattern = [];
foreach ($parsedRules['rules_data']['rules'] as $r) {
    $byPattern[$r['pattern']] = $r;
}
$assert(($byPattern['Ellevio']['always_review'] ?? false) === true, 'Ellevio markerades automatiskt med always_review = true');
$assert(($byPattern['Fortum']['always_review'] ?? false) === true, 'Fortum markerades automatiskt med always_review = true');
$assert(($byPattern['ICA Maxi']['always_review'] ?? true) === false, 'ICA Maxi fick always_review = false');
$assert(($byPattern['Avanza']['category'] ?? '') === 'Månadssparande', 'Gles regelrad (enbart H15/I15) mappades exakt till Månadssparande');
$assert(($byPattern['Avanza']['priority'] ?? 0) === 15, 'Regelprioritet bevarar exakt Excel-radnummer (15)');

// -----------------------------------------------------------------------------
// 5. ExcelSeedImporter: "Budgetuträkning 2026 ny.xlsx"
//    (Budget utgifter + Budget inkomster + Budget Diagram + Avstämning!C1; ignorerar Inmatning budget)
// -----------------------------------------------------------------------------
$tmpBudgetXlsx = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'minekonomi_budget_test_' . bin2hex(random_bytes(6)) . '.xlsx';
createRealisticBudgetWorkbookXlsx($tmpBudgetXlsx);

$parsedBudget = $importer->parseAndCleanupFile(
    $tmpBudgetXlsx,
    ExcelSeedImporter::MODE_BUDGET,
    null,
    'Budgetuträkning_utan_ar_i_namn.xlsx'
);

$assert(!is_file($tmpBudgetXlsx), 'Budgetuträkning-.xlsx raderades omedelbart (unlink)');
$bd = $parsedBudget['budget_data'];

$assert($bd['budget_year'] === 2026, 'Budgetår 2026 detekterades från Avstämning!C1');
$assert($bd['has_detailed_salary_rows'] === true, 'Detaljerade lönerader (Lön Janne / Lön Åsa) identifierades i Budget inkomster');
$assert($bd['income_categories_count'] === 6, 'Exakt 6 intäktskategorier importerades från Budget inkomster (inkl. 0-kr-rader)');
$assert($bd['expense_categories_count'] === 10, 'Exakt 10 utgifts-/sparkategorier importerades från Budget utgifter (inkl. 0-kr-block & fallback-block)');
$assert($bd['income_annual_total_sek'] === '1038500.00', 'Kontrollerad årssumma intäkter = 1 038 500,00 kr');
$assert($bd['expense_annual_total_sek'] === '974303.00', 'Kontrollerad årssumma utgifter & sparande = 974 303,00 kr');

$entries2026 = $bd['years'][2026] ?? [];
$byCat = [];
foreach ($entries2026 as $entry) {
    $byCat[$entry['category']] = $entry;
}

// Verifiera att "Inmatning budget", parentesrader och summor INTE importerades
$assert(!isset($byCat['Lön']), 'Ihopslagen "Lön" från Inmatning budget ignorerades helt');
$assert(!isset($byCat['Falsk från Inmatning budget']), 'Fliken "Inmatning budget" ignorerades helt');
$assert(!isset($byCat['(inkl försäkr + service)']), 'Parentesrad "(inkl försäkr + service)" skapade INTE egen kategori');
$assert(!isset($byCat['Summa']) && !isset($byCat['Differens']), 'Summa- och differensrader ignorerades');

// Verifiera Budget utgifter-block (Summa:, fallback utan Summa:, 0-kr-block, Budget Diagram & prefix-fallback)
$assert(
    isset($byCat['Bil, leasing'])
    && $byCat['Bil, leasing']['group'] === 'Bilkostnader'
    && $byCat['Bil, leasing']['annual_total_sek'] === '60000.00',
    'Bil, leasing använde Summa:-raden (60 000,00 kr/år) utan dubbelräkning och mappades till Bilkostnader via Budget Diagram'
);
$assert(
    isset($byCat['Bil, bränsle'])
    && $byCat['Bil, bränsle']['group'] === 'Bilkostnader'
    && $byCat['Bil, bränsle']['annual_total_sek'] === '0.00'
    && count($byCat['Bil, bränsle']['months']) === 12,
    '0-kr-block "Bil, bränsle" importerades med 12 månader under Bilkostnader'
);
$assert(
    isset($byCat['Huset, lån'])
    && $byCat['Huset, lån']['group'] === 'Huset'
    && $byCat['Huset, lån']['months'][1] === '15000.00'
    && $byCat['Huset, lån']['annual_total_sek'] === '180000.00',
    'Block "Huset, lån" (t="str" utan Summa:-rad) använde fallback-summering av delrader (10 000 + 5 000 = 15 000 kr/mån)'
);
$assert(
    isset($byCat['SL-kort'])
    && $byCat['SL-kort']['group'] === 'Löpande utgifter'
    && $byCat['SL-kort']['annual_total_sek'] === '0.00',
    '0-kr-block "SL-kort" (Summa utan kolon) importerades under Löpande utgifter'
);
$assert(
    isset($byCat['Sparande, kortsiktigt'])
    && $byCat['Sparande, kortsiktigt']['group'] === 'Sparande'
    && $byCat['Sparande, kortsiktigt']['flow_type'] === 'SAVING'
    && $byCat['Sparande, kortsiktigt']['annual_total_sek'] === '0.00',
    '0-kr-block "Sparande, kortsiktigt" fick Sparande + flow_type = SAVING'
);
$assert(
    isset($byCat['Jämna Födelsedagar'])
    && $byCat['Jämna Födelsedagar']['group'] === 'Sparande'
    && $byCat['Jämna Födelsedagar']['flow_type'] === 'SAVING'
    && $byCat['Jämna Födelsedagar']['annual_total_sek'] === '0.00',
    '0-kr-block "Jämna Födelsedagar" fick Sparande + flow_type = SAVING'
);
$assert(
    isset($byCat['Studielån CSN'])
    && $byCat['Studielån CSN']['diagram_group'] === null
    && $byCat['Studielån CSN']['group'] === 'Studielån'
    && $byCat['Studielån CSN']['annual_total_sek'] === '12000.00',
    'Kategori utanför Budget Diagram ("Studielån CSN") föll tillbaka till huvudkategorin Studielån'
);
$assert(
    isset($byCat['Norrfjärd el'])
    && $byCat['Norrfjärd el']['group'] === 'Norrfjärd'
    && $byCat['Norrfjärd el']['months'][7] === '0.00'
    && $byCat['Norrfjärd el']['annual_total_sek'] === '4000.00',
    'Kategori "Norrfjärd el" mappades via fallback till Norrfjärd och normaliserade vetenskaplig notation nära 0 till 0.00'
);

// Kör samtliga importerade budgetrader genom BudgetAndForecastEngine och verifiera totalsummor
$groupedTree = [];
$groupIds = [];
$engineLines = [301 => []];
$nextGid = 1;
$nextCid = 100;
foreach ($entries2026 as $entry) {
    $gName = $entry['group'];
    if (!isset($groupIds[$gName])) {
        $gid = $nextGid++;
        $groupIds[$gName] = $gid;
        $groupedTree[$gid] = [
            'id'         => $gid,
            'name'       => $gName,
            'flow_type'  => $entry['flow_type'],
            'color_hex'  => '#0F766E',
            'categories' => [],
        ];
    }
    $gid = $groupIds[$gName];
    $cid = $nextCid++;
    $groupedTree[$gid]['categories'][] = ['id' => $cid, 'name' => $entry['category']];
    $engineLines[301][$cid] = $entry['months'];
}

$engineVersions = [['id' => 301, 'budget_year' => 2026, 'version_no' => 1, 'effective_from_month' => 1, 'label' => 'v1']];
$calc = BudgetAndForecastEngine::computeMatrixAndForecast(array_values($groupedTree), $engineVersions, $engineLines, [], 0);
$incMonths = $calc['summary']['income']['months'];

$assert($incMonths[1] === '88000.00', 'INTÄKTER januari = 88 000,00 kr (52 000 + 33 500 + 2 500)');
$assert($incMonths[2] === '85500.00' && $incMonths[8] === '85500.00', 'INTÄKTER feb–aug = 85 500,00 kr/mån');
$assert($incMonths[9] === '95500.00', 'INTÄKTER september = 95 500,00 kr (52 000 + 33 500 + 10 000)');
$assert($incMonths[10] === '85500.00' && $incMonths[12] === '85500.00', 'INTÄKTER okt–dec = 85 500,00 kr/mån');
$assert($calc['summary']['income']['annual_budget_sek'] === '1038500.00', 'Engine INTÄKTER helår = 1 038 500,00 kr');

$totalOutflowAndSaving = DecimalMath::add(
    $calc['summary']['expense']['annual_budget_sek'],
    $calc['summary']['saving']['annual_budget_sek'],
    2
);
$assert($calc['summary']['expense']['annual_budget_sek'] === '854303.00', 'Engine UTGIFTER helår = 854 303,00 kr');
$assert($calc['summary']['saving']['annual_budget_sek'] === '120000.00', 'Engine SPARANDE helår = 120 000,00 kr');
$assert($totalOutflowAndSaving === '974303.00', 'Engine UTGIFTER + SPARANDE helår = 974 303,00 kr');

// -----------------------------------------------------------------------------
// 6. Databastest (SQLite in-memory + PRAGMA foreign_keys = ON):
//    - Normalisering av stavningsvarianter ("Studiellån" -> "Studielån")
//    - Import av Budgetuträkning 2026 ny.xlsx (inkl. omkörning utan dubbelräkning)
//      följt av Ekonomiuppföljning v4.xlsm (sammanslagna kategorier + global dubblettspärr)
//    - Verifiering av 0 dubbletter av underkategorier och exakta budgetsummor (1 038 500 / 974 303 kr)
//    - Reset-funktionen (blockeras vid transaktion i bank_transactions / transaction_splits,
//      rensar i korrekt FK-ordning när transaktioner saknas, tenant-isolerad)
// -----------------------------------------------------------------------------
$diagramTypoParsed = ExcelSeedImporter::parseBudgetDiagramSheet([
    4 => ['A' => 'Studiellån', 'B' => 'Studielån CSN'],
]);
$assert(
    ($diagramTypoParsed['map']['studielån csn'] ?? '') === 'Studielån',
    'Budget Diagram normaliserar stavningsvarianten "Studiellån" -> "Studielån"'
);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $assert(false, 'PDO SQLite-drivrutin krävs för databastester i verify_phase1_2.php');
} else {
    $pdo = createInMemorySeedTestDb();
    Database::setConnection($pdo);
    $dbImporter = new ExcelSeedImporter($pdo);

    $ctxFamily1 = new TenantContext(
        userId: 1,
        email: 'admin@familj1.se',
        displayName: 'Familjeadmin 1',
        isSystemAdmin: false,
        activeFamilyId: 1,
        activeFamilyName: 'Familj 1',
        familyRole: 'FAMILY_ADMIN',
        idleTimeoutMinutes: 120,
        csrfToken: 'test-csrf-token'
    );

    // Seed kontrollfamilj (family_id = 2) för att verifiera tenant-isolering vid reset
    $pdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex, sort_order, is_active)
                VALUES (900, 2, 'Familj2-grupp', 'EXPENSE', '#0F766E', 10, 1)");
    $pdo->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order, is_active)
                VALUES (901, 2, 900, 'Familj2-kategori', 10, 1)");

    // 6A. Importera Budgetuträkning 2026 ny.xlsx (inkl. "Studiellån" + alla 2026-målkategorier)
    $tmpBudgetDb1 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'minekonomi_db_budget1_' . bin2hex(random_bytes(6)) . '.xlsx';
    createFull2026BudgetForDbTestXlsx($tmpBudgetDb1);
    $budgetReceipt1 = $dbImporter->importFromTempFile(
        $ctxFamily1,
        $tmpBudgetDb1,
        'Budgetuträkning 2026 ny.xlsx',
        ExcelSeedImporter::MODE_BUDGET
    );
    $assert(!is_file($tmpBudgetDb1), 'DB-test: Budgetuträkning 2026 ny.xlsx raderades omedelbart');
    $assert($budgetReceipt1['stats']['income_annual_total_sek'] === '1038500.00', 'DB-test: Budgetimport 1 intäkter = 1 038 500,00 kr');
    $assert($budgetReceipt1['stats']['expense_annual_total_sek'] === '974303.00', 'DB-test: Budgetimport 1 utgifter = 974 303,00 kr');

    // Kör om Budgetuträkning 2026 ny.xlsx en andra gång för att verifiera att budgetrader ersätts (ingen ackumulering)
    $tmpBudgetDb2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'minekonomi_db_budget2_' . bin2hex(random_bytes(6)) . '.xlsx';
    createFull2026BudgetForDbTestXlsx($tmpBudgetDb2);
    $dbImporter->importFromTempFile(
        $ctxFamily1,
        $tmpBudgetDb2,
        'Budgetuträkning 2026 ny.xlsx',
        ExcelSeedImporter::MODE_BUDGET
    );

    // 6B. Importera Ekonomiuppföljning v4.xlsm (Hjälp data) EFTER Budgetuträkning 2026 ny.xlsx
    $tmpRulesDb = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'minekonomi_db_rules_' . bin2hex(random_bytes(6)) . '.xlsx';
    createMergedLegacyRulesXlsx($tmpRulesDb);
    $rulesReceipt = $dbImporter->importFromTempFile(
        $ctxFamily1,
        $tmpRulesDb,
        'Ekonomiuppföljning v4.xlsm',
        ExcelSeedImporter::MODE_RULES
    );
    $assert(!is_file($tmpRulesDb), 'DB-test: Ekonomiuppföljning v4.xlsm raderades omedelbart');
    $assert(($rulesReceipt['stats']['rules_aliased'] ?? 0) >= 14, 'DB-test: Alla 14 sammanslagna/omdöpta regelkategorier mappades till befintliga 2026-kategorier');

    // Verifiera 0 dubbletter av huvudkategorier och att "Studiellån" normaliserades till "Studielån"
    $groupRows = $pdo->query('SELECT id, name, flow_type FROM category_groups WHERE family_id = 1')->fetchAll();
    $seenGroups = [];
    $duplicateGroups = [];
    $hasTypoStudielan = false;
    $hasCorrectStudielan = false;
    foreach ($groupRows as $gr) {
        $norm = mb_strtolower(trim((string) $gr['name']), 'UTF-8');
        if ($norm === 'studiellån') {
            $hasTypoStudielan = true;
        }
        if ($norm === 'studielån') {
            $hasCorrectStudielan = true;
        }
        if (isset($seenGroups[$norm])) {
            $duplicateGroups[] = (string) $gr['name'];
        }
        $seenGroups[$norm] = true;
    }
    $assert($duplicateGroups === [], 'DB-test: 0 dubbletter av huvudkategorier efter Budget + Regler');
    $assert(!$hasTypoStudielan && $hasCorrectStudielan, 'DB-test: Endast "Studielån" finns (aldrig "Studiellån")');

    // Verifiera 0 dubbletter av underkategorier globalt över hela familjen
    $catRows = $pdo->query('SELECT id, category_group_id, name FROM categories WHERE family_id = 1')->fetchAll();
    $seenCats = [];
    $duplicateCats = [];
    $catNameById = [];
    foreach ($catRows as $cr) {
        $cid = (int) $cr['id'];
        $cname = (string) $cr['name'];
        $catNameById[$cid] = $cname;
        $norm = mb_strtolower(trim($cname), 'UTF-8');
        if (isset($seenCats[$norm])) {
            $duplicateCats[] = $cname;
        }
        $seenCats[$norm] = $cid;
    }
    $assert($duplicateCats === [], 'DB-test: 0 dubbletter av underkategorier efter Budgetuträkning 2026 + Ekonomiuppföljning v4');
    $assert(isset($seenCats['mat']) && !isset($seenCats['hus - el']), 'DB-test: "Mat" återanvändes globalt och äldre "Hus - el" skapades inte när "Huset, drift" fanns');

    // Verifiera att reglerna mappades till exakt rätt 2026-budgetkategorier
    $ruleRows = $pdo->query('SELECT pattern, target_category_id FROM categorization_rules WHERE family_id = 1')->fetchAll();
    $ruleTargetByPattern = [];
    foreach ($ruleRows as $rr) {
        $ruleTargetByPattern[(string) $rr['pattern']] = $catNameById[(int) $rr['target_category_id']] ?? '';
    }
    $expectedRuleMappings = [
        'LeasePlan'        => 'Bil, leasing',
        'Transportstyrelsen' => 'Bil, skatt',
        'Mekonomen Janne'  => 'Bil, service & rep.',
        'Mekonomen Åsa'    => 'Bil, service & rep.',
        'Ellevio'          => 'Huset, drift',
        'Sopor Kommun'     => 'Huset, drift',
        'VA-verket'        => 'Huset, drift',
        'Folksam Hus'      => 'Huset, drift',
        'SBAB Bolån'       => 'Huset, lån',
        'Telia Bredband'   => 'Tele & Media',
        'Synsam'           => 'Glasögon och Linser',
        'Trygg-Hansa'      => 'Försäkringar, övrigt',
        'Åhléns Present'   => 'Presenter & Julklappar',
        'Stadium Hobby'    => 'Fritid',
        'ICA Maxi'         => 'Mat',
    ];
    $allMappedOk = true;
    foreach ($expectedRuleMappings as $pat => $expectedCat) {
        if (($ruleTargetByPattern[$pat] ?? null) !== $expectedCat) {
            $allMappedOk = false;
            echo "  [DEBUG] Regel '{$pat}' mappades till '" . ($ruleTargetByPattern[$pat] ?? 'SAKNAS') . "', förväntade '{$expectedCat}'\n";
        }
    }
    $assert($allMappedOk, 'DB-test: Samtliga 14 sammanslagna kategorinamn + befintlig "Mat" mappade regler till exakta 2026-kategorier');

    // Verifiera exakta budgetsummor direkt från databasens budget_lines (efter 2x budgetimport + 1x regelimport)
    $dbLineStmt = $pdo->query(
        'SELECT g.flow_type, bl.amount_sek
         FROM budget_lines bl
         INNER JOIN budget_versions bv ON bv.id = bl.budget_version_id
         INNER JOIN categories c ON c.id = bl.category_id
         INNER JOIN category_groups g ON g.id = c.category_group_id
         WHERE bl.family_id = 1 AND bv.budget_year = 2026 AND bv.version_no = 1'
    );
    $dbIncomeTotal = '0.00';
    $dbExpenseAndSavingTotal = '0.00';
    foreach ($dbLineStmt->fetchAll() as $row) {
        $amt = DecimalMath::normalize((string) $row['amount_sek'], 2);
        if ((string) $row['flow_type'] === 'INCOME') {
            $dbIncomeTotal = DecimalMath::add($dbIncomeTotal, $amt, 2);
        } else {
            $dbExpenseAndSavingTotal = DecimalMath::add($dbExpenseAndSavingTotal, $amt, 2);
        }
    }
    $assert($dbIncomeTotal === '1038500.00', 'DB-test: Exakt årsbudget intäkter i DB = 1 038 500,00 kr (0 ackumulering)');
    $assert($dbExpenseAndSavingTotal === '974303.00', 'DB-test: Exakt årsbudget utgifter & sparande i DB = 974 303,00 kr (0 ackumulering)');

    // 6C. Test av reset-funktionen: måste blockeras om transaktion finns i bank_transactions
    $anyCatId = (int) $catRows[0]['id'];
    $pdo->prepare(
        "INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, row_hash, category_id)
         VALUES (500, 1, 10, '2026-01-15', 'ICA Maxi', '-450.00', 'hash_test_1', :cid)"
    )->execute([':cid' => $anyCatId]);

    $blockedByTx = false;
    $blockedMessage = '';
    try {
        $dbImporter->resetSeedData($ctxFamily1);
    } catch (RuntimeException $e) {
        $blockedByTx = true;
        $blockedMessage = $e->getMessage();
    }
    $assert(
        $blockedByTx && $blockedMessage === 'Kan inte rensa kategoriregistret eftersom det redan finns kopplade transaktioner.',
        'DB-test: Reset blockerades med exakt felmeddelande när banktransaktion finns'
    );
    $assert((int) $pdo->query('SELECT COUNT(*) FROM categories WHERE family_id = 1')->fetchColumn() > 0, 'DB-test: Inga kategorier raderades när reset blockerades');

    // Testa även spärr vid transaction_splits (utan kvarvarande bank_transactions krävs ej i praktiken, men verifiera med split kopplad)
    $pdo->prepare(
        "INSERT INTO transaction_splits (id, family_id, bank_transaction_id, category_id, amount_sek)
         VALUES (600, 1, 500, :cid, '-200.00')"
    )->execute([':cid' => $anyCatId]);
    $blockedBySplit = false;
    try {
        $dbImporter->resetSeedData($ctxFamily1);
    } catch (RuntimeException $e) {
        $blockedBySplit = str_contains($e->getMessage(), 'kopplade transaktioner');
    }
    $assert($blockedBySplit, 'DB-test: Reset blockerades även när transaction_splits finns');

    // Ta bort testtransaktionen och verifiera att reset nu rensar alla 5 tabeller i korrekt FK-ordning
    $pdo->exec('DELETE FROM transaction_splits WHERE family_id = 1');
    $pdo->exec('DELETE FROM bank_transactions WHERE family_id = 1');

    $resetStats = $dbImporter->resetSeedData($ctxFamily1);
    $assert($resetStats['deleted_budget_lines'] > 0, 'DB-test: Reset raderade budget_lines (' . $resetStats['deleted_budget_lines'] . ' st)');
    $assert($resetStats['deleted_budget_versions'] === 1, 'DB-test: Reset raderade budget_versions (1 st)');
    $assert($resetStats['deleted_rules'] >= 15, 'DB-test: Reset raderade categorization_rules (' . $resetStats['deleted_rules'] . ' st)');
    $assert($resetStats['deleted_categories'] > 0, 'DB-test: Reset raderade categories (' . $resetStats['deleted_categories'] . ' st)');
    $assert($resetStats['deleted_groups'] > 0, 'DB-test: Reset raderade category_groups (' . $resetStats['deleted_groups'] . ' st)');

    $remainingSum = (int) $pdo->query('SELECT COUNT(*) FROM budget_lines WHERE family_id = 1')->fetchColumn()
        + (int) $pdo->query('SELECT COUNT(*) FROM budget_versions WHERE family_id = 1')->fetchColumn()
        + (int) $pdo->query('SELECT COUNT(*) FROM categorization_rules WHERE family_id = 1')->fetchColumn()
        + (int) $pdo->query('SELECT COUNT(*) FROM categories WHERE family_id = 1')->fetchColumn()
        + (int) $pdo->query('SELECT COUNT(*) FROM category_groups WHERE family_id = 1')->fetchColumn();
    $assert($remainingSum === 0, 'DB-test: 0 rader kvar i alla 5 seed-tabeller för Familj 1 efter reset');

    // Verifiera multi-tenant-isolering: Familj 2 ska vara helt orörd
    $fam2Cats = (int) $pdo->query('SELECT COUNT(*) FROM categories WHERE family_id = 2')->fetchColumn();
    $fam2Groups = (int) $pdo->query('SELECT COUNT(*) FROM category_groups WHERE family_id = 2')->fetchColumn();
    $assert($fam2Cats === 1 && $fam2Groups === 1, 'DB-test: Multi-tenant-isolering OK — Familj 2 helt orörd av Familj 1:s reset');

    // 6D. Verifiera fallback efter reset: om endast Ekonomiuppföljning v4.xlsm importeras utan 2026-budget
    //     skapas de äldre underkategorierna utan budgetrader så reglerna ändå fungerar
    $tmpRulesOnly = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'minekonomi_db_rules_only_' . bin2hex(random_bytes(6)) . '.xlsx';
    createMergedLegacyRulesXlsx($tmpRulesOnly);
    $rulesOnlyReceipt = $dbImporter->importFromTempFile(
        $ctxFamily1,
        $tmpRulesOnly,
        'Ekonomiuppföljning v4.xlsm',
        ExcelSeedImporter::MODE_RULES
    );
    $assert(($rulesOnlyReceipt['stats']['rules_aliased'] ?? -1) === 0, 'DB-test: Utan 2026-budget skapas inga alias-mappningar till saknade kategorier');
    $legacyCatCount = (int) $pdo->query("SELECT COUNT(*) FROM categories WHERE family_id = 1 AND name = 'Hus - el'")->fetchColumn();
    $assert($legacyCatCount === 1, 'DB-test: Utan 2026-budget skapas "Hus - el" som egen underkategori utan budgetrader');

    // 6E. CategoryService: Permanent radering & Rollback av svensk standardmall (13/43)
    $dbImporter->resetSeedData($ctxFamily1);
    $catSvc = new CategoryService($pdo);

    $grpTest = $catSvc->createGroup($ctxFamily1, ['name' => 'Testgrupp Radering', 'flow_type' => 'EXPENSE', 'color_hex' => '#0F766E']);
    $catUnused = $catSvc->createCategory($ctxFamily1, ['category_group_id' => $grpTest['id'], 'name' => 'Oanvänd radering']);
    $catWithZeroBudget = $catSvc->createCategory($ctxFamily1, ['category_group_id' => $grpTest['id'], 'name' => 'Nollbudgetradering']);
    $catUsedByTx = $catSvc->createCategory($ctxFamily1, ['category_group_id' => $grpTest['id'], 'name' => 'Använd av transaktion']);
    $catUsedByRule = $catSvc->createCategory($ctxFamily1, ['category_group_id' => $grpTest['id'], 'name' => 'Använd av regel']);
    $catUsedByBudget = $catSvc->createCategory($ctxFamily1, ['category_group_id' => $grpTest['id'], 'name' => 'Använd av budget']);

    // Skapa nollbudgetrad + AI-förslag på oanvänd kategori -> ska gå att radera permanent
    $pdo->exec("INSERT INTO budget_versions (id, family_id, budget_year, version_no, effective_from_month, label)
                VALUES (701, 1, 2026, 1, 1, 'v1')");
    $pdo->prepare("INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (1, 701, :cid, 1, '0.00')")
        ->execute([':cid' => $catWithZeroBudget['id']]);
    $pdo->prepare("INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (1, 701, :cid, 1, '1250.00')")
        ->execute([':cid' => $catUsedByBudget['id']]);
    $pdo->prepare("INSERT INTO categorization_rules (family_id, priority, match_type, pattern, target_category_id) VALUES (1, 10, 'CONTAINS', 'RULEPAT', :cid)")
        ->execute([':cid' => $catUsedByRule['id']]);
    $pdo->prepare("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, row_hash, category_id)
                   VALUES (750, 1, 10, '2026-02-01', 'Köp Test', '-100.00', 'cat_del_hash_1', :cid)")
        ->execute([':cid' => $catUsedByTx['id']]);
    $pdo->prepare("INSERT INTO ai_categorization_suggestions (family_id, bank_transaction_id, suggested_category_id, confidence_pct, status)
                   VALUES (1, 750, :cid, 80, 'PENDING')")
        ->execute([':cid' => $catUnused['id']]);

    // Blockera radering av grupp när underkategorier finns kvar
    $groupBlocked = false;
    try {
        $catSvc->deleteGroup($ctxFamily1, (int) $grpTest['id']);
    } catch (RuntimeException $e) {
        $groupBlocked = $e->getCode() === 409 && str_contains($e->getMessage(), 'underkategorier');
    }
    $assert($groupBlocked, 'CategoryService: Radering av huvudkategori blockeras (409) när underkategorier finns kvar');

    // Radera oanvänd underkategori (med AI-förslag) samt underkategori med endast 0.00-budgetrad
    $delUnused = $catSvc->deleteCategory($ctxFamily1, (int) $catUnused['id']);
    $delZeroBudget = $catSvc->deleteCategory($ctxFamily1, (int) $catWithZeroBudget['id']);
    $assert(
        $delUnused['id'] === (int) $catUnused['id']
        && $delZeroBudget['id'] === (int) $catWithZeroBudget['id']
        && (int) $pdo->query('SELECT COUNT(*) FROM ai_categorization_suggestions WHERE family_id = 1')->fetchColumn() === 0,
        'CategoryService: Oanvänd underkategori raderas permanent (inkl. 0.00-budgetrader och AI-förslag)'
    );

    // Blockera radering vid transaktion, regel respektive aktivt budgetbelopp != 0
    $txBlocked = false;
    $ruleBlocked = false;
    $budgetBlocked = false;
    try {
        $catSvc->deleteCategory($ctxFamily1, (int) $catUsedByTx['id']);
    } catch (RuntimeException $e) {
        $txBlocked = $e->getCode() === 409 && str_contains($e->getMessage(), 'transaktion');
    }
    try {
        $catSvc->deleteCategory($ctxFamily1, (int) $catUsedByRule['id']);
    } catch (RuntimeException $e) {
        $ruleBlocked = $e->getCode() === 409 && str_contains($e->getMessage(), 'regel');
    }
    try {
        $catSvc->deleteCategory($ctxFamily1, (int) $catUsedByBudget['id']);
    } catch (RuntimeException $e) {
        $budgetBlocked = $e->getCode() === 409 && str_contains($e->getMessage(), 'budgetbelopp');
    }
    $assert($txBlocked && $ruleBlocked && $budgetBlocked, 'CategoryService: Radering blockeras (409) vid kopplad transaktion, regel eller aktivt budgetbelopp');

    // Tom grupp ska gå att radera
    $emptyGrp = $catSvc->createGroup($ctxFamily1, ['name' => 'Tom Grupp', 'flow_type' => 'EXPENSE', 'color_hex' => '#0F766E']);
    $delGrpRes = $catSvc->deleteGroup($ctxFamily1, (int) $emptyGrp['id']);
    $assert($delGrpRes['id'] === (int) $emptyGrp['id'], 'CategoryService: Tom huvudkategori kan raderas permanent');

    // Rensa upp testgruppen och testa rollbackStandardTemplate()
    $pdo->exec('DELETE FROM bank_transactions WHERE family_id = 1');
    $pdo->exec('DELETE FROM categorization_rules WHERE family_id = 1');
    $pdo->exec('DELETE FROM budget_lines WHERE family_id = 1');
    $pdo->exec('DELETE FROM budget_versions WHERE family_id = 1');
    $dbImporter->resetSeedData($ctxFamily1);

    $seedStats = $catSvc->seedSwedishDefaultTemplate($ctxFamily1);
    $assert($seedStats['groups_created'] === 13 && $seedStats['categories_created'] === 43, 'CategoryService: Svensk standardmall skapade 13 huvud- och 43 underkategorier');

    // Koppla en transaktion till 'Dagligvaror' och ett budgetbelopp till 'Hus - el'
    $dagId = (int) $pdo->query("SELECT id FROM categories WHERE family_id = 1 AND name = 'Dagligvaror' LIMIT 1")->fetchColumn();
    $husElId = (int) $pdo->query("SELECT id FROM categories WHERE family_id = 1 AND name = 'Hus - el' LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, description_clean, amount_sek, row_hash, category_id)
                   VALUES (751, 1, 10, '2026-02-02', 'ICA Nära', '-320.00', 'tpl_rb_hash_1', :cid)")
        ->execute([':cid' => $dagId]);
    $pdo->exec("INSERT INTO budget_versions (id, family_id, budget_year, version_no, effective_from_month, label)
                VALUES (702, 1, 2026, 1, 1, 'v1')");
    $pdo->prepare("INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (1, 702, :cid, 1, '1800.00')")
        ->execute([':cid' => $husElId]);

    // Kontrollera listTree() usage & can_delete före rollback
    $treeBefore = $catSvc->listTree(1, true);
    $dagCanDelete = true;
    $lonCanDelete = false;
    foreach ($treeBefore as $tg) {
        foreach ($tg['categories'] as $tc) {
            if ($tc['name'] === 'Dagligvaror') {
                $dagCanDelete = (bool) $tc['can_delete'];
            }
            if ($tc['name'] === 'Lön') {
                $lonCanDelete = (bool) $tc['can_delete'];
            }
        }
    }
    $assert($dagCanDelete === false && $lonCanDelete === true, 'CategoryService::listTree() markerar rätt can_delete-flaggor baserat på användning');

    $tplRollback = $catSvc->rollbackStandardTemplate($ctxFamily1);
    $remCatsAfterRb = (int) $pdo->query('SELECT COUNT(*) FROM categories WHERE family_id = 1')->fetchColumn();
    $remGroupsAfterRb = (int) $pdo->query('SELECT COUNT(*) FROM category_groups WHERE family_id = 1')->fetchColumn();
    $assert(
        $tplRollback['deleted_categories_count'] === 41
        && $tplRollback['deleted_groups_count'] === 11
        && $tplRollback['kept_in_use_count'] === 2
        && $remCatsAfterRb === 2
        && $remGroupsAfterRb === 2,
        'rollbackStandardTemplate raderade 41 oanvända standardkategorier & 11 tomma grupper men behöll Dagligvaror och Hus - el'
    );

    Database::setConnection(null);
}

// -----------------------------------------------------------------------------
// 6F. Flexibel budgetkopiering från valfritt år (även bakåt i tiden, v2.9.7)
// -----------------------------------------------------------------------------
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $copyPdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $copyPdo->exec('PRAGMA foreign_keys = ON');
    $copyPdo->exec('CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $copyPdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
    $copyPdo->exec("CREATE TABLE category_groups (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, name TEXT NOT NULL, flow_type TEXT NOT NULL, color_hex TEXT NOT NULL DEFAULT '#0F766E', sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $copyPdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, category_group_id INTEGER NOT NULL, name TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)');
    $copyPdo->exec("CREATE TABLE budget_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_year INTEGER NOT NULL, version_no INTEGER NOT NULL DEFAULT 1, effective_from_month INTEGER NOT NULL DEFAULT 1, label TEXT NOT NULL DEFAULT 'Ursprunglig budget', note TEXT NULL, created_by_user_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, budget_year, version_no))");
    $copyPdo->exec("CREATE TABLE budget_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_version_id INTEGER NOT NULL, category_id INTEGER NOT NULL, month_no INTEGER NOT NULL, amount_sek TEXT NOT NULL DEFAULT '0.00', UNIQUE(family_id, budget_version_id, category_id, month_no))");
    $copyPdo->exec("CREATE TABLE bank_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL DEFAULT 1, booking_date TEXT NOT NULL, amount_sek TEXT NOT NULL, category_id INTEGER NULL, is_internal_transfer INTEGER NOT NULL DEFAULT 0, is_split INTEGER NOT NULL DEFAULT 0, is_extraordinary INTEGER NOT NULL DEFAULT 0, review_status TEXT NOT NULL DEFAULT 'APPROVED')");
    $copyPdo->exec("CREATE TABLE transaction_splits (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, category_id INTEGER NOT NULL, amount_sek TEXT NOT NULL, is_extraordinary INTEGER NOT NULL DEFAULT 0)");
    $copyPdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NOT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');

    $copyPdo->exec("INSERT INTO families (id, name) VALUES (1, 'Familj 1'), (2, 'Familj 2')");
    $copyPdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@familj1.se')");
    $copyPdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex, sort_order, is_active) VALUES (1, 1, 'Boende', 'EXPENSE', '#0F766E', 1, 1), (2, 2, 'Boende F2', 'EXPENSE', '#0F766E', 1, 1)");
    $copyPdo->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order, is_active) VALUES (10, 1, 1, 'Hyra', 1, 1), (20, 2, 2, 'Hyra F2', 1, 1)");

    // Familj 1 har endast 2026 (v1: 10 000 kr/mån, v2 fr.o.m. juli: 12 000 kr/mån)
    // Familj 2 har 2024 (för cross-tenant-kontroll)
    $copyPdo->exec("INSERT INTO budget_versions (id, family_id, budget_year, version_no, effective_from_month, label) VALUES
        (1, 1, 2026, 1, 1, 'Ursprunglig 2026'),
        (2, 1, 2026, 2, 7, 'Revidering juli 2026'),
        (3, 2, 2024, 1, 1, 'Familj 2 2024')");
    $insBl = $copyPdo->prepare('INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES (:fid, :vid, :cid, :m, :amt)');
    for ($m = 1; $m <= 12; $m++) {
        $insBl->execute([':fid' => 1, ':vid' => 1, ':cid' => 10, ':m' => $m, ':amt' => '10000.00']);
        if ($m >= 7) {
            $insBl->execute([':fid' => 1, ':vid' => 2, ':cid' => 10, ':m' => $m, ':amt' => '12000.00']);
        }
        $insBl->execute([':fid' => 2, ':vid' => 3, ':cid' => 20, ':m' => $m, ':amt' => '8000.00']);
    }

    Database::setConnection($copyPdo);
    $copyEngine = new BudgetAndForecastEngine($copyPdo);
    $ctxCopy1 = new TenantContext(
        userId: 1,
        email: 'admin@familj1.se',
        displayName: 'Familjeadmin 1',
        isSystemAdmin: false,
        activeFamilyId: 1,
        activeFamilyName: 'Familj 1',
        familyRole: 'FAMILY_ADMIN',
        idleTimeoutMinutes: 120,
        csrfToken: 'test-csrf-token'
    );

    // 1. available_budget_years för 2025 utan budget ska enbart vara [2026]
    $ov2025Before = $copyEngine->getBudgetOverview(1, 2025);
    $assert(
        $ov2025Before['has_budget'] === false
        && $ov2025Before['available_budget_years'] === [2026]
        && $ov2025Before['available_years'] === [2026, 2025],
        'available_budget_years returnerar endast [2026] (exkl. tomt målår & annan familjs 2024)'
    );

    // 2. Bakåtkopiering 2026 -> 2025 skapar v1 och bevarar effektiv v1/v2-brytning
    $backCopy = $copyEngine->copyFromYear($ctxCopy1, 2025, 2026);
    $ov2025After = $copyEngine->getBudgetOverview(1, 2025);
    $cat2025 = $ov2025After['groups'][0]['categories'][0];
    $assert(
        $backCopy['source_year'] === 2026
        && $backCopy['target_year'] === 2025
        && $backCopy['version_no'] === 1
        && $backCopy['created_revision'] === false
        && $backCopy['copied_lines'] === 12
        && $cat2025['months'][6] === '10000.00'
        && $cat2025['months'][7] === '12000.00'
        && $ov2025After['has_budget'] === true
        && $ov2025After['available_budget_years'] === [2026, 2025],
        'Bakåtkopiering 2026 → 2025 skapade v1 med Jan–Jun (10 000) och Jul–Dec (12 000)'
    );

    // 3. Kopiering till målår som redan har budget skapar ny revidering v2 (bevarar v1)
    $copyPdo->exec("UPDATE budget_lines SET amount_sek = '15000.00' WHERE family_id = 1 AND budget_version_id = 2 AND month_no >= 7");
    $revCopy = $copyEngine->copyFromYear($ctxCopy1, 2025, 2026);
    $ov2025Rev = $copyEngine->getBudgetOverview(1, 2025);
    $cat2025Rev = $ov2025Rev['groups'][0]['categories'][0];
    $assert(
        $revCopy['version_no'] === 2
        && $revCopy['created_revision'] === true
        && $cat2025Rev['annual_budget_v1_sek'] === '132000.00'
        && $cat2025Rev['annual_budget_sek'] === '150000.00'
        && $cat2025Rev['months'][12] === '15000.00',
        'Kopiering till befintligt målår (2025) skapade revidering v2 och bevarade ursprunglig v1 (132 000 kr)'
    );

    // 4. Framåtkopiering 2025 -> 2027 fungerar också
    $fwdCopy = $copyEngine->copyFromYear($ctxCopy1, 2027, 2025);
    $assert(
        $fwdCopy['source_year'] === 2025 && $fwdCopy['target_year'] === 2027 && $fwdCopy['version_no'] === 1 && $fwdCopy['copied_lines'] === 12,
        'Framåtkopiering 2025 → 2027 skapade v1 med 12 budgetceller'
    );

    // 5. Samma år nekas (InvalidArgumentException)
    $sameYearRejected = false;
    try {
        $copyEngine->copyFromYear($ctxCopy1, 2026, 2026);
    } catch (InvalidArgumentException) {
        $sameYearRejected = true;
    }
    $assert($sameYearRejected, 'copyFromYear avvisar samma käll- och målår (InvalidArgumentException)');

    // 6. Cross-tenant nekas (RuntimeException)
    $crossTenantRejected = false;
    try {
        $copyEngine->copyFromYear($ctxCopy1, 2025, 2024);
    } catch (RuntimeException) {
        $crossTenantRejected = true;
    }
    $assert($crossTenantRejected, 'copyFromYear blockerar kopiering från annan familjs budgetår (2024)');

    // 6b. Direktredigering av kopierad v1 (2027) över alla 12 månader utan att skapa v2
    $quickFillCells = [];
    for ($m = 1; $m <= 12; $m++) {
        $quickFillCells[] = ['category_id' => 10, 'month_no' => $m, 'amount_sek' => '11000.00'];
    }
    $copyEngine->saveCells($ctxCopy1, 2027, $quickFillCells);
    $copyEngine->saveCells($ctxCopy1, 2027, [
        ['category_id' => 10, 'month_no' => 1, 'amount_sek' => '11500.00'],
        ['category_id' => 10, 'month_no' => 12, 'amount_sek' => '12500.00'],
    ]);
    $ov2027V1 = $copyEngine->getBudgetOverview(1, 2027);
    $cat2027V1 = $ov2027V1['groups'][0]['categories'][0];
    $assert(
        count($ov2027V1['versions']) === 1
        && (int) $ov2027V1['latest_version']['version_no'] === 1
        && $ov2027V1['active_revision_split_month'] === null
        && $cat2027V1['months'][1] === '11500.00'
        && $cat2027V1['months'][6] === '11000.00'
        && $cat2027V1['months'][12] === '12500.00'
        && $cat2027V1['annual_budget_sek'] === '134000.00',
        'Direktredigering av kopierad v1 (2027) uppdaterar Jan–Dec direkt utan att skapa v2'
    );

    // 6c. Revidering fr.o.m. januari (månad 1) skapar v2, döljer split-linje och bevarar v1 orörd
    $janRev = $copyEngine->createRevision($ctxCopy1, 2027, 1, 'Helårsrevidering januari');
    $ov2027JanRev = $copyEngine->getBudgetOverview(1, 2027);
    $copyEngine->saveCells($ctxCopy1, 2027, [
        ['category_id' => 10, 'month_no' => 1, 'amount_sek' => '14000.00'],
        ['category_id' => 10, 'month_no' => 12, 'amount_sek' => '16000.00'],
    ]);
    $ov2027AfterV2Edit = $copyEngine->getBudgetOverview(1, 2027);
    $cat2027V2 = $ov2027AfterV2Edit['groups'][0]['categories'][0];
    $assert(
        $janRev['version_no'] === 2
        && $janRev['effective_from_month'] === 1
        && $janRev['copied_lines'] === 12
        && $ov2027JanRev['active_revision_split_month'] === null
        && $ov2027AfterV2Edit['active_revision_split_month'] === null
        && $cat2027V2['months'][1] === '14000.00'
        && $cat2027V2['months'][12] === '16000.00'
        && $cat2027V2['months_v1'][1] === '11500.00'
        && $cat2027V2['months_v1'][12] === '12500.00'
        && $cat2027V2['annual_budget_v1_sek'] === '134000.00'
        && $cat2027V2['annual_budget_sek'] === '140000.00',
        'Revidering fr.o.m. januari (mån 1) skapar v2 utan split-linje och bevarar v1 orörd'
    );

    // 6d. Gränskontroll för revideringens startmånad samt regressionstest för juli-split-linje
    $month0Rejected = false;
    $month13Rejected = false;
    try {
        $copyEngine->createRevision($ctxCopy1, 2027, 0, 'Ogiltig månad 0');
    } catch (InvalidArgumentException) {
        $month0Rejected = true;
    }
    try {
        $copyEngine->createRevision($ctxCopy1, 2027, 13, 'Ogiltig månad 13');
    } catch (InvalidArgumentException) {
        $month13Rejected = true;
    }
    $ov2026Split = $copyEngine->getBudgetOverview(1, 2026);
    $assert(
        $month0Rejected && $month13Rejected && $ov2026Split['active_revision_split_month'] === 7,
        'createRevision avvisar månad 0 och 13, och juli-revidering (2026) behåller active_revision_split_month = 7'
    );

    // 7. Statisk kontroll: declare(strict_types=1) & 0 dubbla :param i budgetfiler
    $budgetFiles = [
        dirname(__DIR__) . '/src/Services/Budget/BudgetAndForecastEngine.php',
        dirname(__DIR__) . '/public/api/budget/index.php',
        dirname(__DIR__) . '/public/api/budget/revisions.php',
        dirname(__DIR__) . '/public/api/budget/suggest.php',
        dirname(__DIR__) . '/public/api/categories/reorder.php',
    ];
    $dupParamsFound = [];
    $allStrict = true;
    foreach ($budgetFiles as $bf) {
        $src = (string) file_get_contents($bf);
        if (!str_contains($src, 'declare(strict_types=1);')) {
            $allStrict = false;
        }
        if (preg_match_all("/->prepare\\s*\\(\\s*(['\"])((?:\\\\.|(?!\\1).)*)\\1/s", $src, $bm, PREG_SET_ORDER)) {
            foreach ($bm as $m) {
                if (preg_match_all('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)\b/', $m[2], $pm)) {
                    foreach (array_count_values($pm[1]) as $pName => $cnt) {
                        if ($cnt > 1) {
                            $dupParamsFound[] = basename($bf) . '::' . $pName;
                        }
                    }
                }
            }
        }
    }
    $assert($allStrict && $dupParamsFound === [], 'Samtliga budgetfiler har declare(strict_types=1) och 0 dubbla :param i PDO');

    Database::setConnection(null);
}

// -----------------------------------------------------------------------------
// 6G. 12-månaders budgetförslag från utfall (exkl. extraordinära), avrundat uppåt till 100 kr (v2.15.0)
// -----------------------------------------------------------------------------
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    // 1. Ren enhetskontroll av roundUpToNearest100()
    $assert(
        BudgetAndForecastEngine::roundUpToNearest100('1201.00') === '1300.00'
        && BudgetAndForecastEngine::roundUpToNearest100('1200.00') === '1200.00'
        && BudgetAndForecastEngine::roundUpToNearest100('1200.01') === '1300.00'
        && BudgetAndForecastEngine::roundUpToNearest100('0.00') === '0.00'
        && BudgetAndForecastEngine::roundUpToNearest100('-50.00') === '0.00'
        && BudgetAndForecastEngine::roundUpToNearest100('0.01') === '100.00',
        'roundUpToNearest100: 1201→1300, 1200→1200, 1200.01→1300, 0→0, −50→0, 0.01→100'
    );

    // 2. End-to-end SQLite-test för 12-månadersförslag, oregelbundenhet, exkludering & splits
    $sugPdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $sugPdo->exec('PRAGMA foreign_keys = ON');
    $sugPdo->exec('CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $sugPdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
    $sugPdo->exec("CREATE TABLE category_groups (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, name TEXT NOT NULL, flow_type TEXT NOT NULL, color_hex TEXT NOT NULL DEFAULT '#0F766E', sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $sugPdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, category_group_id INTEGER NOT NULL, name TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)');
    $sugPdo->exec("CREATE TABLE budget_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_year INTEGER NOT NULL, version_no INTEGER NOT NULL DEFAULT 1, effective_from_month INTEGER NOT NULL DEFAULT 1, label TEXT NOT NULL DEFAULT 'Ursprunglig budget', note TEXT NULL, created_by_user_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, budget_year, version_no))");
    $sugPdo->exec("CREATE TABLE budget_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_version_id INTEGER NOT NULL, category_id INTEGER NOT NULL, month_no INTEGER NOT NULL, amount_sek TEXT NOT NULL DEFAULT '0.00', UNIQUE(family_id, budget_version_id, category_id, month_no))");
    $sugPdo->exec("CREATE TABLE bank_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL DEFAULT 1, booking_date TEXT NOT NULL, amount_sek TEXT NOT NULL, category_id INTEGER NULL, is_internal_transfer INTEGER NOT NULL DEFAULT 0, is_split INTEGER NOT NULL DEFAULT 0, is_extraordinary INTEGER NOT NULL DEFAULT 0, review_status TEXT NOT NULL DEFAULT 'APPROVED')");
    $sugPdo->exec("CREATE TABLE transaction_splits (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, category_id INTEGER NOT NULL, amount_sek TEXT NOT NULL, is_extraordinary INTEGER NOT NULL DEFAULT 0)");
    $sugPdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NOT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');

    $sugPdo->exec("INSERT INTO families (id, name) VALUES (1, 'Familj 1'), (2, 'Familj 2')");
    $sugPdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@familj1.se')");
    $sugPdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex, sort_order, is_active) VALUES
        (1, 1, 'Inkomst', 'INCOME', '#059669', 1, 1),
        (2, 1, 'Utgifter', 'EXPENSE', '#0F766E', 2, 1),
        (3, 1, 'Sparande', 'SAVING', '#0284C7', 3, 1),
        (4, 1, 'Skuld', 'DEBT_AMORTIZATION', '#D97706', 4, 1),
        (5, 1, 'Utlägg', 'REIMBURSABLE', '#64748B', 5, 1),
        (6, 2, 'Utgifter F2', 'EXPENSE', '#0F766E', 1, 1)");
    $sugPdo->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order, is_active) VALUES
        (10, 1, 1, 'Lön', 1, 1),
        (11, 1, 2, 'Försäkring', 1, 1),
        (12, 1, 2, 'Mat', 2, 1),
        (13, 1, 3, 'Fondsparande', 1, 1),
        (14, 1, 4, 'Amortering', 1, 1),
        (15, 1, 5, 'Jobbutlägg', 1, 1),
        (20, 2, 6, 'Mat F2', 1, 1)");

    // Fiktivt referensdatum: 2026-12-31 => rullande 12 avslutade månader = 2025-12 – 2026-11
    $fixedToday = new DateTimeImmutable('2026-12-31');

    // Transaktioner för Familj 1:
    // - Försäkring (cat 11): oregelbunden — endast maj (-1245.50 -> 1300) och september (-3100.00 -> 3100)
    // - Mat (cat 12): direkt -800.00 i mars, split (parent category_id IS NULL!) -401.00 i mars => totalt 1201.00 -> 1300.00
    // - Mat (cat 12): extraordinär direkt -5000.00 i mars (ska EXKLUDERAS), extraordinär split -900.00 i mars (ska EXKLUDERAS)
    // - Mat (cat 12): intern överföring -2000.00 i mars (ska EXKLUDERAS), karantän -1500.00 i mars (ska EXKLUDERAS)
    // - Mat (cat 12): utanför fönstret 2025-11-30 -4000.00 (ska EXKLUDERAS), 2026-12-05 -3000.00 (ej avslutad månad, ska EXKLUDERAS)
    // - Lön (cat 10): +45210.00 i maj (ska ge 45300.00)
    // - Fondsparande (cat 13): -5000.00 i dec 2025 (mappas till mån 12 -> 5000.00)
    // - Amortering (cat 14): -2550.00 i juni (ska ge 2600.00)
    // - Jobbutlägg (cat 15, REIMBURSABLE): -1800.00 i juli (ska EXKLUDERAS helt från suggestions)
    // - Familj 2 (cat 20): -9999.00 i maj (cross-tenant isolering)
    $sugPdo->exec("INSERT INTO bank_transactions (id, family_id, account_id, booking_date, amount_sek, category_id, is_internal_transfer, is_split, is_extraordinary, review_status) VALUES
        (1, 1, 1, '2026-05-10', '-1245.50', 11, 0, 0, 0, 'APPROVED'),
        (2, 1, 1, '2026-09-15', '-3100.00', 11, 0, 0, 0, 'APPROVED'),
        (3, 1, 1, '2026-03-04', '-800.00', 12, 0, 0, 0, 'APPROVED'),
        (4, 1, 1, '2026-03-10', '-1301.00', NULL, 0, 1, 0, 'APPROVED'),
        (5, 1, 1, '2026-03-12', '-5000.00', 12, 0, 0, 1, 'APPROVED'),
        (6, 1, 1, '2026-03-14', '-2000.00', 12, 1, 0, 0, 'APPROVED'),
        (7, 1, 1, '2026-03-16', '-1500.00', 12, 0, 0, 0, 'QUARANTINE'),
        (8, 1, 1, '2025-11-30', '-4000.00', 12, 0, 0, 0, 'APPROVED'),
        (9, 1, 1, '2026-12-05', '-3000.00', 12, 0, 0, 0, 'APPROVED'),
        (10, 1, 1, '2026-05-25', '45210.00', 10, 0, 0, 0, 'APPROVED'),
        (11, 1, 1, '2025-12-28', '-5000.00', 13, 0, 0, 0, 'APPROVED'),
        (12, 1, 1, '2026-06-30', '-2550.00', 14, 0, 0, 0, 'APPROVED'),
        (13, 1, 1, '2026-07-08', '-1800.00', 15, 0, 0, 0, 'APPROVED'),
        (14, 2, 1, '2026-05-10', '-9999.00', 20, 0, 0, 0, 'APPROVED')");
    $sugPdo->exec("INSERT INTO transaction_splits (id, family_id, bank_transaction_id, category_id, amount_sek, is_extraordinary) VALUES
        (1, 1, 4, 12, '-401.00', 0),
        (2, 1, 4, 12, '-900.00', 1)");

    Database::setConnection($sugPdo);
    $sugEngine = new BudgetAndForecastEngine($sugPdo);
    $ctxSug1 = new TenantContext(
        userId: 1,
        email: 'admin@familj1.se',
        displayName: 'Familjeadmin 1',
        isSystemAdmin: false,
        activeFamilyId: 1,
        activeFamilyName: 'Familj 1',
        familyRole: 'FAMILY_ADMIN',
        idleTimeoutMinutes: 120,
        csrfToken: 'test-csrf-token'
    );

    $sugResult = $sugEngine->generateSuggestionsFromActuals(1, 2027, 1, $fixedToday);
    $assert(
        $sugResult['period_start_ym'] === '2025-12'
        && $sugResult['period_end_ym'] === '2026-11'
        && $sugResult['source_months'][12] === '2025-12'
        && $sugResult['source_months'][5] === '2026-05',
        'generateSuggestionsFromActuals väljer rullande 12 avslutade månader (2025-12 – 2026-11)'
    );

    // Oregelbundenhet: Försäkring (11) endast maj & september
    $insOnlyMayAndSep = $sugResult['suggestions'][11][5] === '1300.00'
        && $sugResult['suggestions'][11][9] === '3100.00'
        && $sugResult['prior_actuals'][11][5] === '1245.50'
        && $sugResult['prior_actuals'][11][9] === '3100.00';
    for ($m = 1; $m <= 12; $m++) {
        if ($m !== 5 && $m !== 9 && $sugResult['suggestions'][11][$m] !== '0.00') {
            $insOnlyMayAndSep = false;
        }
    }
    $assert($insOnlyMayAndSep, '12-månadersförslag bevarar månadsvis oregelbundenhet (maj 1245,50→1300, sep 3100→3100, övriga 0)');

    // Exkludering & splits: Mat (12) i mars = 800 + 401 = 1201 -> 1300 (extraordinär, split-extraordinär, intern, karantän exkluderade)
    $assert(
        $sugResult['prior_actuals'][12][3] === '1201.00'
        && $sugResult['suggestions'][12][3] === '1300.00'
        && $sugResult['prior_actuals'][12][11] === '0.00'
        && $sugResult['prior_actuals'][12][12] === '0.00',
        'Exkluderar extraordinära (direkt & split), interna överföringar, karantän & månader utanför fönstret; inkluderar transaction_splits'
    );

    // Alla 4 budgetrelevanta flow_types inkluderas, REIMBURSABLE och Familj 2 exkluderas
    $assert(
        $sugResult['suggestions'][10][5] === '45300.00'
        && $sugResult['suggestions'][13][12] === '5000.00'
        && $sugResult['suggestions'][14][6] === '2600.00'
        && !isset($sugResult['suggestions'][15])
        && !isset($sugResult['suggestions'][20]),
        'Inkluderar INCOME, EXPENSE, SAVING & DEBT_AMORTIZATION; exkluderar REIMBURSABLE och annan familj'
    );

    // Skapa v1 från föregående 12 månaders utfall för tomt målår (2027)
    $createdV1 = $sugEngine->createBudgetFromActuals($ctxSug1, 2027, $fixedToday);
    $ov2027Sug = $sugEngine->getBudgetOverview(1, 2027, BudgetAndForecastEngine::EXTRAORDINARY_EXCLUDE, null, $fixedToday);
    $assert(
        $createdV1['version_no'] === 1
        && $createdV1['period_label'] === '2025-12 – 2026-11'
        && $ov2027Sug['has_budget'] === true
        && $ov2027Sug['prior_actuals'][11][5] === '1245.50'
        && $ov2027Sug['prior_suggestions'][11][5] === '1300.00'
        && $ov2027Sug['prior_actuals_period']['period_label'] === '2025-12 – 2026-11',
        'createBudgetFromActuals skapar v1 och getBudgetOverview returnerar prior_actuals, prior_suggestions & prior_actuals_period'
    );

    // Revidering v2 fr.o.m. juli med prefill_source = actuals_12m behåller Jan–Jun oförändrade och fyller Jul–Dec med förslag
    $sugEngine->saveCells($ctxSug1, 2027, [
        ['category_id' => 11, 'month_no' => 5, 'amount_sek' => '2200.00'],
        ['category_id' => 11, 'month_no' => 9, 'amount_sek' => '4400.00'],
    ]);
    $revFromActuals = $sugEngine->createRevision($ctxSug1, 2027, 7, 'Revidering från utfall', null, BudgetAndForecastEngine::PREFILL_ACTUALS_12M, $fixedToday);
    $ov2027AfterRev = $sugEngine->getBudgetOverview(1, 2027, BudgetAndForecastEngine::EXTRAORDINARY_EXCLUDE, null, $fixedToday);
    $cat11Months = [];
    foreach ($ov2027AfterRev['groups'] as $grp) {
        foreach ($grp['categories'] as $cItem) {
            if ((int) $cItem['id'] === 11) {
                $cat11Months = $cItem['months'];
            }
        }
    }
    $assert(
        $revFromActuals['version_no'] === 2
        && $revFromActuals['prefill_source'] === 'actuals_12m'
        && $cat11Months[5] === '2200.00'
        && $cat11Months[9] === '3100.00',
        'Revidering med actuals_12m behåller maj (2200 kr) oförändrad och fyller september med förslaget (3100 kr)'
    );

    // Historiskt år (< 2026) använder hela targetYear - 1 (2024 för målår 2025)
    $histWindow = BudgetAndForecastEngine::resolvePriorActualsWindow(2025, $fixedToday);
    $assert(
        $histWindow['start_ym'] === '2024-01' && $histWindow['end_ym'] === '2024-12',
        'Historiskt målår (2025) använder hela föregående kalenderår (2024-01 – 2024-12)'
    );

    Database::setConnection(null);
}

// -----------------------------------------------------------------------------
// 6H. Anpassad sortering av huvud- och underkategorier (v2.16.0)
// -----------------------------------------------------------------------------
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $ordPdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $ordPdo->exec('PRAGMA foreign_keys = ON');
    $ordPdo->exec('CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $ordPdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
    $ordPdo->exec("CREATE TABLE category_groups (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, name TEXT NOT NULL, flow_type TEXT NOT NULL, color_hex TEXT NOT NULL DEFAULT '#0F766E', sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $ordPdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, category_group_id INTEGER NOT NULL, name TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)');
    $ordPdo->exec("CREATE TABLE budget_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_year INTEGER NOT NULL, version_no INTEGER NOT NULL DEFAULT 1, effective_from_month INTEGER NOT NULL DEFAULT 1, label TEXT NOT NULL DEFAULT 'Ursprunglig budget', note TEXT NULL, created_by_user_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, budget_year, version_no))");
    $ordPdo->exec("CREATE TABLE budget_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_version_id INTEGER NOT NULL, category_id INTEGER NOT NULL, month_no INTEGER NOT NULL, amount_sek TEXT NOT NULL DEFAULT '0.00', UNIQUE(family_id, budget_version_id, category_id, month_no))");
    $ordPdo->exec("CREATE TABLE bank_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL DEFAULT 1, booking_date TEXT NOT NULL, amount_sek TEXT NOT NULL, category_id INTEGER NULL, is_internal_transfer INTEGER NOT NULL DEFAULT 0, is_split INTEGER NOT NULL DEFAULT 0, is_extraordinary INTEGER NOT NULL DEFAULT 0, review_status TEXT NOT NULL DEFAULT 'APPROVED')");
    $ordPdo->exec("CREATE TABLE transaction_splits (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, category_id INTEGER NOT NULL, amount_sek TEXT NOT NULL, is_extraordinary INTEGER NOT NULL DEFAULT 0)");
    $ordPdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NOT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');

    $ordPdo->exec("INSERT INTO families (id, name) VALUES (1, 'Familj 1'), (2, 'Familj 2')");
    $ordPdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@familj1.se')");
    $ordPdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex, sort_order, is_active) VALUES
        (1, 1, 'Alpha', 'EXPENSE', '#0F766E', 1, 1),
        (2, 1, 'Beta', 'INCOME', '#059669', 2, 1),
        (3, 1, 'Gamma', 'SAVING', '#0284C7', 3, 1),
        (4, 2, 'Familj 2 Grupp', 'EXPENSE', '#0F766E', 1, 1)");
    $ordPdo->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order, is_active) VALUES
        (10, 1, 1, 'A-Ett', 1, 1),
        (11, 1, 1, 'A-Två', 2, 1),
        (12, 1, 1, 'A-Tre', 3, 1),
        (13, 1, 2, 'B-Ett', 1, 1),
        (20, 2, 4, 'F2-Kat', 1, 1)");

    Database::setConnection($ordPdo);
    $ordCatSvc = new CategoryService($ordPdo);
    $ordEngine = new BudgetAndForecastEngine($ordPdo);
    $ctxOrd1 = new TenantContext(
        userId: 1,
        email: 'admin@familj1.se',
        displayName: 'Familjeadmin 1',
        isSystemAdmin: false,
        activeFamilyId: 1,
        activeFamilyName: 'Familj 1',
        familyRole: 'FAMILY_ADMIN',
        idleTimeoutMinutes: 120,
        csrfToken: 'test-csrf-token'
    );

    // 1. Sortera om huvudkategorier: [Gamma(3), Alpha(1), Beta(2)]
    $reorderedGroups = $ordCatSvc->reorder($ctxOrd1, 'groups', [3, 1, 2]);
    $grpIdsAfter = array_map(static fn (array $g): int => (int) $g['id'], $reorderedGroups['groups']);
    $grpSortsAfter = array_map(static fn (array $g): int => (int) $g['sort_order'], $reorderedGroups['groups']);
    $assert(
        $grpIdsAfter === [3, 1, 2] && $grpSortsAfter === [1, 2, 3],
        'CategoryService::reorder sorterar om huvudkategorier och sätter sort_order = 1, 2, 3'
    );

    // 2. Sortera om underkategorier inom Alpha (group_id = 1): [A-Tre(12), A-Ett(10), A-Två(11)]
    $reorderedCats = $ordCatSvc->reorder($ctxOrd1, 'categories', [12, 10, 11], 1);
    $alphaAfter = array_values(array_filter($reorderedCats['groups'], static fn (array $g): bool => (int) $g['id'] === 1))[0];
    $catIdsAfter = array_map(static fn (array $c): int => (int) $c['id'], $alphaAfter['categories']);
    $catSortsAfter = array_map(static fn (array $c): int => (int) $c['sort_order'], $alphaAfter['categories']);
    $assert(
        $catIdsAfter === [12, 10, 11] && $catSortsAfter === [1, 2, 3],
        'CategoryService::reorder sorterar om underkategorier inom huvudkategori och sätter sort_order = 1, 2, 3'
    );

    // 3. Nya kategorier får MAX(sort_order) + 1 och hamnar sist
    $newGrp = $ordCatSvc->createGroup($ctxOrd1, ['name' => 'Delta', 'flow_type' => 'EXPENSE']);
    $newCat = $ordCatSvc->createCategory($ctxOrd1, ['category_group_id' => 1, 'name' => 'A-Fyra']);
    $assert(
        (int) $newGrp['sort_order'] === 4 && (int) $newCat['sort_order'] === 4,
        'Nya huvud- och underkategorier får sort_order = MAX(sort_order) + 1 och hamnar sist'
    );

    // 4. BudgetAndForecastEngine returnerar samma anpassade ordning
    $ordOverview = $ordEngine->getBudgetOverview(1, 2026);
    $ovGrpIds = array_map(static fn (array $g): int => (int) $g['id'], $ordOverview['groups']);
    $ovAlpha = array_values(array_filter($ordOverview['groups'], static fn (array $g): bool => (int) $g['id'] === 1))[0];
    $ovAlphaCatIds = array_map(static fn (array $c): int => (int) $c['id'], $ovAlpha['categories']);
    $assert(
        $ovGrpIds === [3, 1, 2, (int) $newGrp['id']]
        && $ovAlphaCatIds === [12, 10, 11, (int) $newCat['id']],
        'BudgetAndForecastEngine returnerar huvud- och underkategorier i ny sort_order-ordning'
    );

    // 5. TenantGuard & cross-group spärr: annan familjs ID eller fel grupp blockeras med 403
    $crossTenantBlocked = false;
    $crossGroupBlocked = false;
    try {
        $ordCatSvc->reorder($ctxOrd1, 'groups', [4, 1, 2]);
    } catch (RuntimeException $e) {
        $crossTenantBlocked = $e->getCode() === 403;
    }
    try {
        $ordCatSvc->reorder($ctxOrd1, 'categories', [13, 10, 11], 1);
    } catch (RuntimeException $e) {
        $crossGroupBlocked = $e->getCode() === 403;
    }
    $assert(
        $crossTenantBlocked && $crossGroupBlocked,
        'CategoryService::reorder blockerar annan familjs huvudkategori och underkategori från annan grupp (403)'
    );

    Database::setConnection(null);
}

// -----------------------------------------------------------------------------
// 6I. Inaktiva kategorier: regelspärr, villkorlig synlighet, totalsummor & skrivskydd (v2.17.0)
// -----------------------------------------------------------------------------
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $inaPdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $inaPdo->exec('PRAGMA foreign_keys = ON');
    $inaPdo->exec('CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $inaPdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
    $inaPdo->exec("CREATE TABLE category_groups (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, name TEXT NOT NULL, flow_type TEXT NOT NULL, color_hex TEXT NOT NULL DEFAULT '#0F766E', sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $inaPdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, category_group_id INTEGER NOT NULL, name TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)');
    $inaPdo->exec("CREATE TABLE categorization_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, priority INTEGER NOT NULL DEFAULT 100, match_type TEXT NOT NULL DEFAULT 'CONTAINS', pattern TEXT NOT NULL, target_category_id INTEGER NOT NULL, secondary_category_id INTEGER NULL, always_review INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)");
    $inaPdo->exec("CREATE TABLE budget_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_year INTEGER NOT NULL, version_no INTEGER NOT NULL DEFAULT 1, effective_from_month INTEGER NOT NULL DEFAULT 1, label TEXT NOT NULL DEFAULT 'Ursprunglig budget', note TEXT NULL, created_by_user_id INTEGER NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, budget_year, version_no))");
    $inaPdo->exec("CREATE TABLE budget_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, budget_version_id INTEGER NOT NULL, category_id INTEGER NOT NULL, month_no INTEGER NOT NULL, amount_sek TEXT NOT NULL DEFAULT '0.00', UNIQUE(family_id, budget_version_id, category_id, month_no))");
    $inaPdo->exec("CREATE TABLE bank_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL DEFAULT 1, booking_date TEXT NOT NULL, amount_sek TEXT NOT NULL, category_id INTEGER NULL, is_internal_transfer INTEGER NOT NULL DEFAULT 0, is_split INTEGER NOT NULL DEFAULT 0, is_extraordinary INTEGER NOT NULL DEFAULT 0, review_status TEXT NOT NULL DEFAULT 'APPROVED')");
    $inaPdo->exec("CREATE TABLE transaction_splits (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, bank_transaction_id INTEGER NOT NULL, category_id INTEGER NOT NULL, amount_sek TEXT NOT NULL, is_extraordinary INTEGER NOT NULL DEFAULT 0)");
    $inaPdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NOT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');

    $inaPdo->exec("INSERT INTO families (id, name) VALUES (1, 'Familj 1')");
    $inaPdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@familj1.se')");
    $inaPdo->exec("INSERT INTO category_groups (id, family_id, name, flow_type, color_hex, sort_order, is_active) VALUES (1, 1, 'Utgifter', 'EXPENSE', '#0F766E', 1, 1)");
    $inaPdo->exec("INSERT INTO categories (id, family_id, category_group_id, name, sort_order, is_active) VALUES
        (10, 1, 1, 'Aktiv Mat', 1, 1),
        (11, 1, 1, 'Regelbunden Kat', 2, 1),
        (12, 1, 1, 'Inaktiv Med Budget', 3, 0),
        (13, 1, 1, 'Inaktiv Med Tx', 4, 0),
        (14, 1, 1, 'Inaktiv Tom', 5, 0)");
    $inaPdo->exec("INSERT INTO categorization_rules (id, family_id, priority, pattern, target_category_id) VALUES (1, 1, 10, 'Ellevio', 11), (2, 1, 20, 'Fortum', 11)");
    $inaPdo->exec("INSERT INTO budget_versions (id, family_id, budget_year, version_no, effective_from_month, label) VALUES (1, 1, 2026, 1, 1, 'v1')");
    $inaPdo->exec("INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek) VALUES
        (1, 1, 10, 1, '1000.00'),
        (1, 1, 12, 1, '500.00')");
    $inaPdo->exec("INSERT INTO bank_transactions (id, family_id, booking_date, amount_sek, category_id) VALUES
        (1, 1, '2026-01-10', '-300.00', 10),
        (2, 1, '2026-01-12', '-250.00', 13)");

    Database::setConnection($inaPdo);
    $inaCatSvc = new CategoryService($inaPdo);
    $inaBudget = new BudgetAndForecastEngine($inaPdo);
    $ctxIna = new TenantContext(
        userId: 1,
        email: 'admin@familj1.se',
        displayName: 'Familjeadmin 1',
        isSystemAdmin: false,
        activeFamilyId: 1,
        activeFamilyName: 'Familj 1',
        familyRole: 'FAMILY_ADMIN',
        idleTimeoutMinutes: 120,
        csrfToken: 'test-csrf-token'
    );

    // 1. Inaktivering blockeras med 409 när mappningsregler pekar på kategorin
    $deactBlocked = false;
    $deactMsg = '';
    try {
        $inaCatSvc->updateCategory($ctxIna, 11, ['is_active' => false]);
    } catch (RuntimeException $e) {
        $deactBlocked = $e->getCode() === 409;
        $deactMsg = $e->getMessage();
    }
    $assert(
        $deactBlocked && str_contains($deactMsg, '2 mappningsregler') && str_contains($deactMsg, 'Ellevio') && str_contains($deactMsg, 'Fortum'),
        'Inaktivering blockeras (409) när 2 mappningsregler pekar på kategorin och listar reglernas namn'
    );

    // Ta bort reglerna och verifiera att inaktivering nu tillåts
    $inaPdo->exec('DELETE FROM categorization_rules WHERE target_category_id = 11');
    $deactOk = $inaCatSvc->updateCategory($ctxIna, 11, ['is_active' => false]);
    $assert($deactOk['is_active'] === false, 'Inaktivering tillåts så fort kopplade mappningsregler tagits bort');

    // 2. Budgetöversikt: dölj tom inaktiv (11, 14), visa inaktiv med budget (12) och tx (13), räkna med i totalsummor
    $ovIna = $inaBudget->getBudgetOverview(1, 2026, BudgetAndForecastEngine::EXTRAORDINARY_EXCLUDE, 12);
    $shownCats = [];
    foreach ($ovIna['groups'][0]['categories'] as $cItem) {
        $shownCats[(int) $cItem['id']] = $cItem['is_active'];
    }
    $assert(
        isset($shownCats[10]) && $shownCats[10] === true
        && isset($shownCats[12]) && $shownCats[12] === false
        && isset($shownCats[13]) && $shownCats[13] === false
        && !isset($shownCats[11])
        && !isset($shownCats[14])
        && $ovIna['summary']['expense']['annual_budget_sek'] === '1500.00'
        && $ovIna['summary']['expense']['actual_ytd_sek'] === '550.00',
        'BudgetAndForecastEngine döljer tomma inaktiva, visar inaktiva med budget/tx (is_active=false) och räknar med dem i totalsummor (1500 kr budget, 550 kr utfall)'
    );

    // 3. Skrivskydd: saveCells blockerar uppdatering av inaktiv kategori
    $budgetWriteBlocked = false;
    try {
        $inaBudget->saveCells($ctxIna, 2026, [['category_id' => 12, 'month_no' => 2, 'amount_sek' => '700.00']]);
    } catch (InvalidArgumentException $e) {
        $budgetWriteBlocked = str_contains($e->getMessage(), 'inaktiv kategori');
    }
    $assert($budgetWriteBlocked, 'BudgetAndForecastEngine::saveCells blockerar redigering av inaktiv kategori');

    // 4. Kopiera år hoppar över inaktiva kategorier
    $copyIna = $inaBudget->copyFromYear($ctxIna, 2027, 2026);
    $ov2027Ina = $inaBudget->getBudgetOverview(1, 2027);
    $copiedIds = array_map(static fn (array $c): int => (int) $c['id'], $ov2027Ina['groups'][0]['categories']);
    $assert(
        $copyIna['copied_lines'] === 1 && $copiedIds === [10],
        'copyFromYear hoppar över inaktiva kategorier så endast aktiva (id=10) kopieras till nytt år'
    );

    Database::setConnection(null);
}

echo "\nResultat Fas 1.2: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);

/**
 * Skapar en realistisk test-.xlsx för "Hjälp data" (Ekonomiuppföljning v4.xlsm):
 * rad 2 = rubriker, A–C = konton (ignoreras), E = underkategori, F = huvudkategori,
 * H = Innehåller, I = Kategori, inklusive glesa XML-rader utan A–D samt rich-text <r><t>.
 */
function createHelpDataXlsx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Kunde inte skapa Hjälp data-test-.xlsx');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Hjälp data" sheetId="1" r:id="rId1"/>
  </sheets>
</workbook>');

    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="/xl/worksheets/sheet1.xml"/>
</Relationships>');

    // SharedStrings inkl. rich-text <r><t>-nod på index 0
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?>
<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="2" uniqueCount="2">
  <si><r><t>Presenter och </t></r><r><t>julklappar</t></r></si>
  <si><t>Födelsedagar</t></si>
</sst>');

    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="2">
      <c r="A2" t="inlineStr"><is><t>Kontonummer</t></is></c>
      <c r="B2" t="inlineStr"><is><t>Kontonamn</t></is></c>
      <c r="C2" t="inlineStr"><is><t>Bank</t></is></c>
      <c r="E2" t="inlineStr"><is><t>Kategorier</t></is></c>
      <c r="F2" t="inlineStr"><is><t>Huvud kategori</t></is></c>
      <c r="H2" t="inlineStr"><is><t>Innehåller</t></is></c>
      <c r="I2" t="inlineStr"><is><t>Kategori</t></is></c>
    </row>
    <row r="3">
      <c r="A3" t="inlineStr"><is><t>9159-111111-1</t></is></c>
      <c r="B3" t="inlineStr"><is><t>Allkonto</t></is></c>
      <c r="C3" t="inlineStr"><is><t>Skandiabanken</t></is></c>
      <c r="E3" t="inlineStr"><is><t>Lön</t></is></c>
      <c r="F3" t="inlineStr"><is><t>Intäkter</t></is></c>
      <c r="H3" t="inlineStr"><is><t>ICA Maxi</t></is></c>
      <c r="I3" t="inlineStr"><is><t>Hus - el</t></is></c>
    </row>
    <row r="4">
      <c r="A4" t="inlineStr"><is><t>9159-222222-2</t></is></c>
      <c r="B4" t="inlineStr"><is><t>Åsas konto</t></is></c>
      <c r="C4" t="inlineStr"><is><t>Skandiabanken</t></is></c>
      <c r="E4" t="inlineStr"><is><t>Hus - el</t></is></c>
      <c r="F4" t="inlineStr"><is><t>Hus kostnader</t></is></c>
      <c r="H4" t="inlineStr"><is><t>Ellevio</t></is></c>
      <c r="I4" t="inlineStr"><is><t>Hus - el</t></is></c>
    </row>
    <row r="5">
      <c r="B5" t="inlineStr"><is><t>Bilkonto</t></is></c>
      <c r="C5" t="inlineStr"><is><t>Skandiabanken</t></is></c>
      <c r="E5" t="inlineStr"><is><t>Månadssparande</t></is></c>
      <c r="F5" t="inlineStr"><is><t>Sparande</t></is></c>
      <c r="H5" t="inlineStr"><is><t>Fortum</t></is></c>
      <c r="I5" t="inlineStr"><is><t>Nfj - el</t></is></c>
    </row>
    <row r="6"><c r="B6" t="inlineStr"><is><t>Sparkonto</t></is></c><c r="C6" t="inlineStr"><is><t>Skandiabanken</t></is></c></row>
    <row r="7"><c r="B7" t="inlineStr"><is><t>Huskonto</t></is></c></row>
    <row r="8"><c r="B8" t="inlineStr"><is><t>Kredikortskonto</t></is></c></row>
    <row r="9"><c r="B9" t="inlineStr"><is><t>Justering</t></is></c></row>
    <row r="10">
      <c r="E10" t="inlineStr"><is><t>Nfj - el</t></is></c>
      <c r="F10" t="inlineStr"><is><t>Norrfjärd</t></is></c>
    </row>
    <row r="11">
      <c r="E11" t="s"><v>1</v></c>
      <c r="F11" t="s"><v>0</v></c>
    </row>
    <row r="15">
      <c r="H15" t="inlineStr"><is><t>Avanza</t></is></c>
      <c r="I15" t="inlineStr"><is><t>Månadssparande</t></is></c>
    </row>
  </sheetData>
</worksheet>');

    $zip->close();
}

/**
 * Skapar en realistisk test-.xlsx som speglar exakt layout i "Budgetuträkning 2026 ny.xlsx":
 * - "Avstämning" (cell C1 = 2026)
 * - "Budget Diagram" (rad 4+ under Utgifter tills SUMMA i kolumn B)
 * - "Budget utgifter" (på xl/worksheets/sheet7.xml utan inledande '/', block med Summa:-rad,
 *   parentesrad "(inkl försäkr + service)", fallback-block utan Summa:-rad, 0-kr-block,
 *   t="str" och <f>+<v> formler, samt vetenskaplig notation nära 0)
 * - "Budget inkomster" (rad 3–8 med Lön Janne, Lön Åsa, Studiebidrag, Semestertillägg, Bonus, Skatteåterbäring i D–O)
 * - "Inmatning budget" (lockbetesflik som INTE ska läsas)
 */
function createRealisticBudgetWorkbookXlsx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Kunde inte skapa Budgetuträkning-test-.xlsx');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet4.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet7.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Avstämning" sheetId="1" r:id="rId1"/>
    <sheet name="Budget Diagram" sheetId="2" r:id="rId2"/>
    <sheet name="Budget inkomster" sheetId="3" r:id="rId3"/>
    <sheet name="Inmatning budget" sheetId="4" r:id="rId4"/>
    <sheet name="Budget utgifter" sheetId="7" r:id="rId7"/>
  </sheets>
</workbook>');

    // Medveten mix av relativa och "xl/worksheets/sheet7.xml" utan inledande '/'
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
  <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/>
  <Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet4.xml"/>
  <Relationship Id="rId7" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="xl/worksheets/sheet7.xml"/>
</Relationships>');

    // sheet1: Avstämning (C1 = 2026)
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="1">
      <c r="A1" t="inlineStr"><is><t>Budgetår</t></is></c>
      <c r="C1" t="n"><v>2026</v></c>
    </row>
  </sheetData>
</worksheet>');

    // sheet2: Budget Diagram (rad 4+ under Utgifter tills SUMMA i kolumn B)
    $zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="3">
      <c r="A3" t="inlineStr"><is><t>Utgifter</t></is></c>
    </row>
    <row r="4">
      <c r="A4" t="inlineStr"><is><t>Bilkostnader</t></is></c>
      <c r="B4" t="inlineStr"><is><t>Bil, leasing</t></is></c>
    </row>
    <row r="5">
      <c r="B5" t="inlineStr"><is><t>Bil, bränsle</t></is></c>
    </row>
    <row r="6">
      <c r="A6" t="inlineStr"><is><t>Huset</t></is></c>
      <c r="B6" t="inlineStr"><is><t>Huset, lån</t></is></c>
    </row>
    <row r="7">
      <c r="A7" t="inlineStr"><is><t>Löpande utgifter</t></is></c>
      <c r="B7" t="inlineStr"><is><t>SL-kort</t></is></c>
    </row>
    <row r="8">
      <c r="B8" t="inlineStr"><is><t>Mat</t></is></c>
    </row>
    <row r="9">
      <c r="A9" t="inlineStr"><is><t>Sparande</t></is></c>
      <c r="B9" t="inlineStr"><is><t>Sparande, kortsiktigt</t></is></c>
    </row>
    <row r="10">
      <c r="B10" t="inlineStr"><is><t>Jämna Födelsedagar</t></is></c>
    </row>
    <row r="11">
      <c r="B11" t="inlineStr"><is><t>Sparande, långsiktigt</t></is></c>
    </row>
    <row r="12">
      <c r="B12" t="inlineStr"><is><t>SUMMA</t></is></c>
    </row>
    <row r="13">
      <c r="A13" t="inlineStr"><is><t>Efter summa</t></is></c>
      <c r="B13" t="inlineStr"><is><t>Ska ignoreras</t></is></c>
    </row>
  </sheetData>
</worksheet>');

    // sheet3: Budget inkomster (rad 3–8, kolumn A & D–O = Jan–Dec; totalt 1 038 500 kr)
    $zip->addFromString('xl/worksheets/sheet3.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="2">
      <c r="A2" t="inlineStr"><is><t>Inkomster</t></is></c>
      <c r="D2" t="inlineStr"><is><t>Jan</t></is></c>
      <c r="O2" t="inlineStr"><is><t>Dec</t></is></c>
    </row>
    <row r="3">
      <c r="A3" t="inlineStr"><is><t>Lön Janne</t></is></c>
      <c r="D3"><v>52000</v></c><c r="E3"><v>52000</v></c><c r="F3"><v>52000</v></c>
      <c r="G3"><v>52000</v></c><c r="H3"><v>52000</v></c><c r="I3"><v>52000</v></c>
      <c r="J3"><v>52000</v></c><c r="K3"><v>52000</v></c><c r="L3"><v>52000</v></c>
      <c r="M3"><v>52000</v></c><c r="N3"><v>52000</v></c><c r="O3"><v>52000</v></c>
    </row>
    <row r="4">
      <c r="A4" t="inlineStr"><is><t>Lön Åsa</t></is></c>
      <c r="D4"><v>33500</v></c><c r="E4"><v>33500</v></c><c r="F4"><v>33500</v></c>
      <c r="G4"><v>33500</v></c><c r="H4"><v>33500</v></c><c r="I4"><v>33500</v></c>
      <c r="J4"><v>33500</v></c><c r="K4"><v>33500</v></c><c r="L4"><v>33500</v></c>
      <c r="M4"><v>33500</v></c><c r="N4"><v>33500</v></c><c r="O4"><v>33500</v></c>
    </row>
    <row r="5">
      <c r="A5" t="inlineStr"><is><t>Studiebidrag</t></is></c>
      <c r="D5"><v>0</v></c><c r="O5"><v>0</v></c>
    </row>
    <row r="6">
      <c r="A6" t="inlineStr"><is><t>Semestertillägg</t></is></c>
      <c r="D6"><v>2500</v></c>
      <c r="L6"><v>10000</v></c>
    </row>
    <row r="7"><c r="A7" t="inlineStr"><is><t>Bonus</t></is></c></row>
    <row r="8"><c r="A8" t="inlineStr"><is><t>Skatteåterbäring</t></is></c></row>
    <row r="9"><c r="A9" t="inlineStr"><is><t>Summa</t></is></c><c r="D9"><v>88000</v></c><c r="L9"><v>95500</v></c></row>
    <row r="10"><c r="A10" t="inlineStr"><is><t>Differens</t></is></c><c r="D10"><v>0</v></c></row>
  </sheetData>
</worksheet>');

    // sheet4: Inmatning budget (lockbete — SKA IGNORERAS HELT!)
    $zip->addFromString('xl/worksheets/sheet4.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="1">
      <c r="A1" t="inlineStr"><is><t>Typ</t></is></c>
      <c r="B1" t="inlineStr"><is><t>Huvudkategori</t></is></c>
      <c r="C1" t="inlineStr"><is><t>Kategori</t></is></c>
      <c r="D1" t="inlineStr"><is><t>År</t></is></c>
    </row>
    <row r="2">
      <c r="A2" t="inlineStr"><is><t>Intäkt</t></is></c>
      <c r="B2" t="inlineStr"><is><t>Intäkter</t></is></c>
      <c r="C2" t="inlineStr"><is><t>Lön</t></is></c>
      <c r="D2"><v>2026</v></c>
      <c r="E2"><v>85500</v></c>
    </row>
    <row r="3">
      <c r="A3" t="inlineStr"><is><t>Kostnad</t></is></c>
      <c r="B3" t="inlineStr"><is><t>Övrigt</t></is></c>
      <c r="C3" t="inlineStr"><is><t>Falsk från Inmatning budget</t></is></c>
      <c r="D3"><v>2026</v></c>
      <c r="E3"><v>99999</v></c>
    </row>
  </sheetData>
</worksheet>');

    // Hjälpfunktion för att bygga 12 månadsceller D..O med samma värde (valfritt formel + avvikande dec-värde)
    $monthCols = ['D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O'];
    $buildMonthsXml = static function (int $rowNum, string $val, ?string $decOverride = null, bool $asFormula = false) use ($monthCols): string {
        $xml = '';
        foreach ($monthCols as $idx => $col) {
            $v = ($idx === 11 && $decOverride !== null) ? $decOverride : $val;
            $xml .= $asFormula
                ? "<c r=\"{$col}{$rowNum}\"><f>SUM({$col}10:{$col}11)</f><v>{$v}</v></c>"
                : "<c r=\"{$col}{$rowNum}\"><v>{$v}</v></c>";
        }
        return $xml;
    };

    // sheet7: Budget utgifter (rad 3+, kolumn D–O = Jan–Dec; totalt exakt 974 303 kr)
    //   Bil, leasing            =  60 000 (Summa:-rad + parentesrad "(inkl försäkr + service)")
    //   Bil, bränsle            =       0 (0-kr-block)
    //   Huset, lån              = 180 000 (fallback utan Summa:-rad: 10 000 + 5 000 per mån)
    //   SL-kort                 =       0 (0-kr-block, "Summa" utan kolon)
    //   Sparande, kortsiktigt   =       0 (0-kr-block, SAVING)
    //   Jämna Födelsedagar      =       0 (0-kr-block, SAVING)
    //   Sparande, långsiktigt   = 120 000 (SAVING)
    //   Studielån CSN           =  12 000 (fallback -> Studielån)
    //   Norrfjärd el            =   4 000 (fallback -> Norrfjärd + vetenskaplig notation 1.1368E-13)
    //   Mat                     = 598 303 (11*50000 + 48303)
    //   SUMMA                   = 974 303 kr
    $sheet7 = '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="2">
      <c r="A2" t="inlineStr"><is><t>Utgifter</t></is></c>
      <c r="D2" t="inlineStr"><is><t>Jan</t></is></c>
      <c r="O2" t="inlineStr"><is><t>Dec</t></is></c>
    </row>
    <!-- Block 1: Bil, leasing med parentesrad "(inkl försäkr + service)" och Summa:-rad (formel) -->
    <row r="10">
      <c r="A10" t="inlineStr"><is><t>Bil, leasing</t></is></c>
      <c r="B10" t="inlineStr"><is><t>Leasingavgift</t></is></c>
      ' . $buildMonthsXml(10, '5000') . '
    </row>
    <row r="11">
      <c r="A11" t="inlineStr"><is><t>(inkl försäkr + service)</t></is></c>
    </row>
    <row r="12">
      <c r="B12" t="inlineStr"><is><t>Summa:</t></is></c>
      ' . $buildMonthsXml(12, '5000', null, true) . '
    </row>
    <!-- Block 2: 0-kr-kategori Bil, bränsle -->
    <row r="14">
      <c r="A14" t="inlineStr"><is><t>Bil, bränsle</t></is></c>
      <c r="B14" t="inlineStr"><is><t>Summa:</t></is></c>
      <c r="D14"><v>0</v></c><c r="O14"><v>0</v></c>
    </row>
    <!-- Block 3: Huset, lån (t="str" formel, UTAN Summa:-rad -> fallback-summering 10000 + 5000 = 15000/mån) -->
    <row r="16">
      <c r="A16" t="str"><f>Ref!A16</f><v>Huset, lån</v></c>
      <c r="B16" t="inlineStr"><is><t>Ränta</t></is></c>
      ' . $buildMonthsXml(16, '10000') . '
    </row>
    <row r="17">
      <c r="B17" t="inlineStr"><is><t>Amortering</t></is></c>
      ' . $buildMonthsXml(17, '5000') . '
    </row>
    <!-- Block 4: SL-kort (0 kr, "Summa" utan kolon) -->
    <row r="19">
      <c r="A19" t="inlineStr"><is><t>SL-kort</t></is></c>
      <c r="B19" t="inlineStr"><is><t>Summa</t></is></c>
    </row>
    <!-- Block 5 & 6: 0-kr sparkategorier -->
    <row r="21">
      <c r="A21" t="inlineStr"><is><t>Sparande, kortsiktigt</t></is></c>
      <c r="B21" t="inlineStr"><is><t>Summa:</t></is></c>
    </row>
    <row r="23">
      <c r="A23" t="inlineStr"><is><t>Jämna Födelsedagar</t></is></c>
      <c r="B23" t="inlineStr"><is><t>Summa:</t></is></c>
    </row>
    <!-- Block 7: Sparande, långsiktigt = 120 000 kr/år -->
    <row r="25">
      <c r="A25" t="inlineStr"><is><t>Sparande, långsiktigt</t></is></c>
      <c r="B25" t="inlineStr"><is><t>Summa:</t></is></c>
      ' . $buildMonthsXml(25, '10000') . '
    </row>
    <!-- Block 8: Studielån CSN (utanför Budget Diagram -> prefix-fallback Studielån) = 12 000 kr/år -->
    <row r="27">
      <c r="A27" t="inlineStr"><is><t>Studielån CSN</t></is></c>
      <c r="B27" t="inlineStr"><is><t>Summa:</t></is></c>
      ' . $buildMonthsXml(27, '1000') . '
    </row>
    <!-- Block 9: Norrfjärd el (utanför Budget Diagram -> prefix-fallback Norrfjärd) = 4 000 kr/år -->
    <row r="29">
      <c r="A29" t="inlineStr"><is><t>Norrfjärd el</t></is></c>
      <c r="B29" t="inlineStr"><is><t>Summa:</t></is></c>
      <c r="D29"><v>2000</v></c>
      <c r="J29"><v>1.13686837721616E-13</v></c>
      <c r="O29"><v>2000</v></c>
    </row>
    <!-- Block 10: Mat = 598 303 kr/år -->
    <row r="31">
      <c r="A31" t="inlineStr"><is><t>Mat</t></is></c>
      <c r="B31" t="inlineStr"><is><t>Summa:</t></is></c>
      ' . $buildMonthsXml(31, '50000', '48303') . '
    </row>
    <!-- Totalsumma längst ned på arket (ska ignoreras) -->
    <row r="34">
      <c r="A34" t="inlineStr"><is><t>Summa</t></is></c>
      <c r="D34"><v>999999</v></c>
    </row>
  </sheetData>
</worksheet>';

    $zip->addFromString('xl/worksheets/sheet7.xml', $sheet7);
    $zip->close();
}

/**
 * Skapar en in-memory SQLite-databas med PRAGMA foreign_keys = ON och relevanta tabeller
 * från database/schema.sql för end-to-end-test av ExcelSeedImporter och resetSeedData().
 */
function createInMemorySeedTestDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec('CREATE TABLE families (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL
    )');
    $pdo->exec('CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL
    )');
    $pdo->exec('CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        institution TEXT NOT NULL,
        display_name TEXT NOT NULL,
        FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE
    )');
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
        summary_json TEXT NULL,
        uploaded_by_user_id INTEGER NOT NULL,
        committed_at TEXT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec('CREATE TABLE audit_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NULL,
        user_id INTEGER NULL,
        actor_role TEXT NOT NULL,
        action TEXT NOT NULL,
        entity_type TEXT NULL,
        entity_id TEXT NULL,
        metadata_json TEXT NULL,
        ip_address TEXT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec("CREATE TABLE category_groups (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        flow_type TEXT NOT NULL,
        color_hex TEXT NOT NULL DEFAULT '#0F766E',
        sort_order INTEGER NOT NULL DEFAULT 0,
        is_active INTEGER NOT NULL DEFAULT 1,
        UNIQUE (family_id, name),
        FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE
    )");
    $pdo->exec('CREATE TABLE categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        category_group_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        sort_order INTEGER NOT NULL DEFAULT 0,
        is_active INTEGER NOT NULL DEFAULT 1,
        UNIQUE (family_id, category_group_id, name),
        FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
        FOREIGN KEY (category_group_id) REFERENCES category_groups(id) ON DELETE RESTRICT
    )');
    $pdo->exec('CREATE TABLE budget_versions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        budget_year INTEGER NOT NULL,
        version_no INTEGER NOT NULL DEFAULT 1,
        effective_from_month INTEGER NOT NULL DEFAULT 1,
        label TEXT NOT NULL,
        created_by_user_id INTEGER NULL,
        UNIQUE (family_id, budget_year, version_no),
        FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE
    )');
    $pdo->exec("CREATE TABLE budget_lines (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        budget_version_id INTEGER NOT NULL,
        category_id INTEGER NOT NULL,
        month_no INTEGER NOT NULL,
        amount_sek TEXT NOT NULL DEFAULT '0.00',
        UNIQUE (family_id, budget_version_id, category_id, month_no),
        FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
        FOREIGN KEY (budget_version_id) REFERENCES budget_versions(id) ON DELETE CASCADE,
        FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
    )");
    $pdo->exec("CREATE TABLE categorization_rules (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        priority INTEGER NOT NULL DEFAULT 100,
        match_type TEXT NOT NULL DEFAULT 'CONTAINS',
        pattern TEXT NOT NULL,
        target_category_id INTEGER NOT NULL,
        always_review INTEGER NOT NULL DEFAULT 0,
        is_active INTEGER NOT NULL DEFAULT 1,
        FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
        FOREIGN KEY (target_category_id) REFERENCES categories(id) ON DELETE CASCADE
    )");
    $pdo->exec('CREATE TABLE bank_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        booking_date TEXT NOT NULL,
        description_clean TEXT NOT NULL,
        amount_sek TEXT NOT NULL,
        row_hash TEXT NOT NULL,
        category_id INTEGER NULL,
        FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
        FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE RESTRICT,
        FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
    )');
    $pdo->exec('CREATE TABLE transaction_splits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        bank_transaction_id INTEGER NOT NULL,
        category_id INTEGER NOT NULL,
        amount_sek TEXT NOT NULL,
        FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
        FOREIGN KEY (bank_transaction_id) REFERENCES bank_transactions(id) ON DELETE CASCADE,
        FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE RESTRICT
    )');
    $pdo->exec("CREATE TABLE ai_categorization_suggestions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        bank_transaction_id INTEGER NOT NULL,
        suggested_category_id INTEGER NOT NULL,
        confidence_pct INTEGER NOT NULL,
        status TEXT NOT NULL DEFAULT 'PENDING'
    )");

    $pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Familj 1'), (2, 'Familj 2')");
    $pdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@familj1.se')");
    $pdo->exec("INSERT INTO accounts (id, family_id, institution, display_name) VALUES (10, 1, 'Skandiabanken', 'Allkonto')");

    return $pdo;
}

/**
 * Skapar en 2026-budgetfil för DB-test med:
 * - Exakt 1 038 500 kr intäkter och 974 303 kr utgifter & sparande
 * - Stavningsvarianten "Studiellån" i Budget Diagram (ska normaliseras till "Studielån")
 * - Samtliga sammanslagna 2026-kategorinamn som regelfilen ska mappa mot.
 */
function createFull2026BudgetForDbTestXlsx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Kunde inte skapa full 2026-budget test-.xlsx');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet4.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Avstämning" sheetId="1" r:id="rId1"/>
    <sheet name="Budget Diagram" sheetId="2" r:id="rId2"/>
    <sheet name="Budget inkomster" sheetId="3" r:id="rId3"/>
    <sheet name="Budget utgifter" sheetId="4" r:id="rId4"/>
  </sheets>
</workbook>');

    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
  <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/>
  <Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet4.xml"/>
</Relationships>');

    // sheet1: Avstämning (C1 = 2026)
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="1"><c r="A1" t="inlineStr"><is><t>Budgetår</t></is></c><c r="C1"><v>2026</v></c></row>
  </sheetData>
</worksheet>');

    // sheet2: Budget Diagram (med medveten stavningsvariant "Studiellån"!)
    $zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="3"><c r="A3" t="inlineStr"><is><t>Utgifter</t></is></c></row>
    <row r="4"><c r="A4" t="inlineStr"><is><t>Bilkostnader</t></is></c><c r="B4" t="inlineStr"><is><t>Bil, leasing</t></is></c></row>
    <row r="5"><c r="B5" t="inlineStr"><is><t>Bil, skatt</t></is></c></row>
    <row r="6"><c r="B6" t="inlineStr"><is><t>Bil, service &amp; rep.</t></is></c></row>
    <row r="7"><c r="A7" t="inlineStr"><is><t>Huset</t></is></c><c r="B7" t="inlineStr"><is><t>Huset, drift</t></is></c></row>
    <row r="8"><c r="B8" t="inlineStr"><is><t>Huset, lån</t></is></c></row>
    <row r="9"><c r="A9" t="inlineStr"><is><t>Löpande utgifter</t></is></c><c r="B9" t="inlineStr"><is><t>Tele &amp; Media</t></is></c></row>
    <row r="10"><c r="B10" t="inlineStr"><is><t>Glasögon och Linser</t></is></c></row>
    <row r="11"><c r="B11" t="inlineStr"><is><t>Försäkringar, övrigt</t></is></c></row>
    <row r="12"><c r="B12" t="inlineStr"><is><t>Presenter &amp; Julklappar</t></is></c></row>
    <row r="13"><c r="B13" t="inlineStr"><is><t>Fritid</t></is></c></row>
    <row r="14"><c r="B14" t="inlineStr"><is><t>Mat</t></is></c></row>
    <row r="15"><c r="A15" t="inlineStr"><is><t>Studiellån</t></is></c><c r="B15" t="inlineStr"><is><t>Studielån CSN</t></is></c></row>
    <row r="16"><c r="A16" t="inlineStr"><is><t>Sparande</t></is></c><c r="B16" t="inlineStr"><is><t>Sparande, långsiktigt</t></is></c></row>
    <row r="17"><c r="B17" t="inlineStr"><is><t>SUMMA</t></is></c></row>
  </sheetData>
</worksheet>');

    // sheet3: Budget inkomster = exakt 1 038 500 kr
    $zip->addFromString('xl/worksheets/sheet3.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="2"><c r="A2" t="inlineStr"><is><t>Inkomster</t></is></c></row>
    <row r="3">
      <c r="A3" t="inlineStr"><is><t>Lön Janne</t></is></c>
      <c r="D3"><v>52000</v></c><c r="E3"><v>52000</v></c><c r="F3"><v>52000</v></c>
      <c r="G3"><v>52000</v></c><c r="H3"><v>52000</v></c><c r="I3"><v>52000</v></c>
      <c r="J3"><v>52000</v></c><c r="K3"><v>52000</v></c><c r="L3"><v>52000</v></c>
      <c r="M3"><v>52000</v></c><c r="N3"><v>52000</v></c><c r="O3"><v>52000</v></c>
    </row>
    <row r="4">
      <c r="A4" t="inlineStr"><is><t>Lön Åsa</t></is></c>
      <c r="D4"><v>33500</v></c><c r="E4"><v>33500</v></c><c r="F4"><v>33500</v></c>
      <c r="G4"><v>33500</v></c><c r="H4"><v>33500</v></c><c r="I4"><v>33500</v></c>
      <c r="J4"><v>33500</v></c><c r="K4"><v>33500</v></c><c r="L4"><v>33500</v></c>
      <c r="M4"><v>33500</v></c><c r="N4"><v>33500</v></c><c r="O4"><v>33500</v></c>
    </row>
    <row r="5"><c r="A5" t="inlineStr"><is><t>Studiebidrag</t></is></c></row>
    <row r="6"><c r="A6" t="inlineStr"><is><t>Semestertillägg</t></is></c><c r="D6"><v>2500</v></c><c r="L6"><v>10000</v></c></row>
    <row r="7"><c r="A7" t="inlineStr"><is><t>Bonus</t></is></c></row>
    <row r="8"><c r="A8" t="inlineStr"><is><t>Skatteåterbäring</t></is></c></row>
    <row r="9"><c r="A9" t="inlineStr"><is><t>Summa</t></is></c></row>
  </sheetData>
</worksheet>');

    // sheet4: Budget utgifter = exakt 974 303 kr
    $monthCols = ['D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O'];
    $buildRow = static function (int $r, string $cat, string $val, ?string $decOverride = null) use ($monthCols): string {
        $escapedCat = htmlspecialchars($cat, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $cells = "<c r=\"A{$r}\" t=\"inlineStr\"><is><t>{$escapedCat}</t></is></c><c r=\"B{$r}\" t=\"inlineStr\"><is><t>Summa:</t></is></c>";
        foreach ($monthCols as $idx => $col) {
            $v = ($idx === 11 && $decOverride !== null) ? $decOverride : $val;
            $cells .= "<c r=\"{$col}{$r}\"><v>{$v}</v></c>";
        }
        return "<row r=\"{$r}\">{$cells}</row>\n";
    };

    $rowsXml = ''
        . $buildRow(4, 'Bil, leasing', '5000')             //  60 000
        . $buildRow(6, 'Bil, skatt', '500')                //   6 000
        . $buildRow(8, 'Bil, service & rep.', '1000')      //  12 000
        . $buildRow(10, 'Huset, drift', '4000')            //  48 000
        . $buildRow(12, 'Huset, lån', '15000')             // 180 000
        . $buildRow(14, 'Tele & Media', '1500')            //  18 000
        . $buildRow(16, 'Glasögon och Linser', '250')      //   3 000
        . $buildRow(18, 'Försäkringar, övrigt', '1000')    //  12 000
        . $buildRow(20, 'Presenter & Julklappar', '1000')  //  12 000
        . $buildRow(22, 'Fritid', '2000')                  //  24 000
        . $buildRow(24, 'Studielån CSN', '1000')           //  12 000
        . $buildRow(26, 'Sparande, långsiktigt', '10000')  // 120 000
        . $buildRow(28, 'Mat', '40000', '27303');          // 467 303  => Totalt 974 303 kr

    $zip->addFromString('xl/worksheets/sheet4.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="2"><c r="A2" t="inlineStr"><is><t>Utgifter</t></is></c></row>
    ' . $rowsXml . '
    <row r="30"><c r="A30" t="inlineStr"><is><t>Summa</t></is></c><c r="D30"><v>999999</v></c></row>
  </sheetData>
</worksheet>');

    $zip->close();
}

/**
 * Skapar en Ekonomiuppföljning v4.xlsm ("Hjälp data") för DB-test med:
 * - Alla 14 äldre kategorinamn som i 2026-budgeten slagits ihop / bytt namn
 * - Befintlig kategori "Mat" placerad under en ANNAN huvudkategori ("Mat & Hushåll") för att testa global unikhet
 * - Extra kategori "Nfj - el" under "Norrfjärd"
 * - Regler som pekar på samtliga kategorier ovan.
 */
function createMergedLegacyRulesXlsx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Kunde inte skapa legacy-regler test-.xlsx');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Hjälp data" sheetId="1" r:id="rId1"/>
  </sheets>
</workbook>');

    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
</Relationships>');

    $dataRows = [
        ['Jannes bil leasing',       'Bil',                      'LeasePlan',          'Jannes bil leasing'],
        ['Jannes bil skatt',         'Bil',                      'Transportstyrelsen', 'Jannes bil skatt'],
        ['Jannes bil övrigt',        'Bil',                      'Mekonomen Janne',    'Jannes bil övrigt'],
        ['Åsa bil övrigt',           'Bil',                      'Mekonomen Åsa',      'Åsa bil övrigt'],
        ['Hus - el',                 'Hus kostnader',            'Ellevio',            'Hus - el'],
        ['Hus - sopor',              'Hus kostnader',            'Sopor Kommun',       'Hus - sopor'],
        ['Hus - vatten och avlopp',  'Hus kostnader',            'VA-verket',          'Hus - vatten och avlopp'],
        ['Hus - försäkring',         'Hus kostnader',            'Folksam Hus',        'Hus - försäkring'],
        ['Lån - hus',                'Hus kostnader',            'SBAB Bolån',         'Lån - hus'],
        ['Tele Bredband Media',      'Övriga utgifter',          'Telia Bredband',     'Tele Bredband Media'],
        ['Glasögon',                 'Övriga utgifter',          'Synsam',             'Glasögon'],
        ['Försäkringar',             'Övriga utgifter',          'Trygg-Hansa',        'Försäkringar'],
        ['Presenter och julklappar', 'Presenter och julklappar', 'Åhléns Present',     'Presenter och julklappar'],
        ['Fritid och hobby',         'Övriga utgifter',          'Stadium Hobby',      'Fritid och hobby'],
        ['Mat',                      'Mat & Hushåll',            'ICA Maxi',           'Mat'],
        ['Nfj - el',                 'Norrfjärd',                'Fortum',             'Nfj - el'],
    ];

    $rowsXml = '<row r="2">
      <c r="E2" t="inlineStr"><is><t>Kategorier</t></is></c>
      <c r="F2" t="inlineStr"><is><t>Huvud kategori</t></is></c>
      <c r="H2" t="inlineStr"><is><t>Innehåller</t></is></c>
      <c r="I2" t="inlineStr"><is><t>Kategori</t></is></c>
    </row>';

    $r = 3;
    foreach ($dataRows as [$sub, $grp, $pat, $ruleCat]) {
        $eSub = htmlspecialchars($sub, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $eGrp = htmlspecialchars($grp, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $ePat = htmlspecialchars($pat, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $eRC = htmlspecialchars($ruleCat, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $rowsXml .= "
    <row r=\"{$r}\">
      <c r=\"E{$r}\" t=\"inlineStr\"><is><t>{$eSub}</t></is></c>
      <c r=\"F{$r}\" t=\"inlineStr\"><is><t>{$eGrp}</t></is></c>
      <c r=\"H{$r}\" t=\"inlineStr\"><is><t>{$ePat}</t></is></c>
      <c r=\"I{$r}\" t=\"inlineStr\"><is><t>{$eRC}</t></is></c>
    </row>";
        $r++;
    }

    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>' . $rowsXml . '</sheetData>
</worksheet>');

    $zip->close();
}
