#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifieringsskript för Fas 1.2:
 *   1. Kontokryptering, Blind Index & maskning över flera kontoklasser
 *   2. Svensk standardmall (13 huvud- / 43 underkategorier)
 *   3. BudgetAndForecastEngine (v1 + revidering v2 fr.o.m. månad 7, bcmath-summor & helårsprognos)
 *   4. ExcelSeedImporter + XlsxReader:
 *      - Exakt layout för "Hjälp data" (konton i A–C som ignoreras, underkategori/huvudkategori i E–F,
 *        regler i H–I, glesa XML-rader utan A–D samt rich-text <r><t> i sharedStrings.xml)
 *      - Exakt layout för "Inmatning budget" (A=Typ, B=Huvudkategori, C=Kategori, D=År 2025/2026, E–P=Jan–Dec)
 *      - Verifiering av omedelbar filradering (@unlink)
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
// 4. ExcelSeedImporter + XlsxReader (exakt kolumnlayout + glesa XML-rader + rich-text sharedStrings)
// -----------------------------------------------------------------------------
$tmpXlsx = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'minekonomi_seed_test_' . bin2hex(random_bytes(6)) . '.xlsx';
createRealisticSeedXlsx($tmpXlsx);

$assert(is_file($tmpXlsx), 'Temporär test-.xlsx skapad inför importtest');

$importer = new ExcelSeedImporter();
$parsed = $importer->parseAndCleanupFile($tmpXlsx, ExcelSeedImporter::MODE_AUTO, 2026, 'Ekonomiuppföljning v4.xlsm');

$assert(!is_file($tmpXlsx), 'ExcelSeedImporter raderade temporär källfil omedelbart (unlink)');

// Verifiera att 0 konton från kolumn A–C hamnade som kategorier eller huvudkategorier
$importedCatNames = array_map(static fn (array $c): string => $c['category'], $parsed['rules_data']['categories']);
$importedGroupNames = array_unique(array_map(static fn (array $c): string => $c['group'], $parsed['rules_data']['categories']));

$forbiddenAccounts = ['Allkonto', 'Åsas konto', 'Bilkonto', 'Sparkonto', 'Huskonto', 'Kredikortskonto', 'Justering', 'Skandiabanken'];
$accountLeakFound = false;
foreach ($forbiddenAccounts as $accName) {
    if (in_array($accName, $importedCatNames, true) || in_array($accName, $importedGroupNames, true)) {
        $accountLeakFound = true;
    }
}
$assert(!$accountLeakFound, '0 kontonamn från kolumn A–C importerades som kategorier eller huvudkategorier');

// Verifiera att ALLA 5 testkategorier från kolumn E & F kom med (inkl. glesa rader 10 & 11 utan A–D och rich-text <r><t>)
$assert(count($parsed['rules_data']['categories']) === 5, 'Alla 5 underkategorier från kolumn E/F lästes in (inkl. glesa XML-rader)');
$assert(in_array('Hus - el', $importedCatNames, true), 'Underkategori "Hus - el" (från rad med A–C) hittades i kolumn E');
$assert(in_array('Nfj - el', $importedCatNames, true), 'Underkategori "Nfj - el" (från gles XML-rad utan A–D) hittades i kolumn E');
$assert(in_array('Presenter och julklappar', $importedGroupNames, true), 'Rich-text <r><t> sharedString "Presenter och julklappar" tolkades korrekt');

// Kontrollera flow_type på huvudkategorier
$flowByGroup = [];
foreach ($parsed['rules_data']['categories'] as $c) {
    $flowByGroup[$c['group']] = $c['flow_type'];
}
$assert(($flowByGroup['Intäkter'] ?? '') === 'INCOME', 'Huvudkategori "Intäkter" fick flow_type = INCOME');
$assert(($flowByGroup['Sparande'] ?? '') === 'SAVING', 'Huvudkategori "Sparande" fick flow_type = SAVING');
$assert(($flowByGroup['Hus kostnader'] ?? '') === 'EXPENSE', 'Huvudkategori "Hus kostnader" fick flow_type = EXPENSE');
$assert(($flowByGroup['Norrfjärd'] ?? '') === 'EXPENSE', 'Huvudkategori "Norrfjärd" fick flow_type = EXPENSE');

// Verifiera regler i kolumn H & I (inkl. gles rad 15 utan A–G)
$assert(count($parsed['rules_data']['rules']) === 4, 'Alla 4 regler från kolumn H/I lästes in (inkl. gles rad utan A–G)');
$byPattern = [];
foreach ($parsed['rules_data']['rules'] as $r) {
    $byPattern[$r['pattern']] = $r;
}
$assert(($byPattern['Ellevio']['always_review'] ?? false) === true, 'Ellevio markerades automatiskt med always_review = true');
$assert(($byPattern['Fortum']['always_review'] ?? false) === true, 'Fortum markerades automatiskt med always_review = true');
$assert(($byPattern['ICA Maxi']['always_review'] ?? true) === false, 'ICA Maxi fick always_review = false');
$assert(($byPattern['Avanza']['category'] ?? '') === 'Månadssparande', 'Gles regelrad (enbart H15/I15) mappades exakt till Månadssparande');
$assert(($byPattern['Avanza']['priority'] ?? 0) === 15, 'Regelprioritet bevarar exakt Excel-radnummer (15)');

// Verifiera Inmatning budget (kolumn A=Typ, B=Huvudkategori, C=Kategori, D=År 2025 & 2026, E–P=Jan–Dec)
$budget2025 = $parsed['budget_data']['years'][2025] ?? [];
$budget2026 = $parsed['budget_data']['years'][2026] ?? [];
$assert(count($budget2025) === 1, 'Inmatning budget extraherade 1 rad för år 2025 (kolumn D)');
$assert(count($budget2026) === 2, 'Inmatning budget extraherade 2 rader för år 2026 (kolumn D)');
$assert(($budget2025[0]['months'][1] ?? '') === '48000.00', '2025 kolumn E (Jan) = 48000.00');
$assert(($budget2025[0]['months'][12] ?? '') === '48000.00', '2025 kolumn P (Dec) = 48000.00');
$assert(($budget2026[1]['months'][1] ?? '') === '2500.00', '2026 gles budgetrad kolumn E (Jan) = 2500.00');
$assert(($budget2026[1]['months'][6] ?? '') === '0.00', '2026 utelämnad cell (Jun) = 0.00');
$assert(($budget2026[1]['months'][7] ?? '') === '0.00', '2026 vetenskaplig notation (1.1368E-13) normaliseras säkert till 0.00');
$assert(($budget2026[1]['months'][12] ?? '') === '3100.00', '2026 gles budgetrad kolumn P (Dec) = 3100.00');

// -----------------------------------------------------------------------------
// 5. Formelceller (t="str" & <f>+<v>), sheet7-sökväg utan '/', saknad P1-rubrik samt 0-kr-rader
// -----------------------------------------------------------------------------
$tmpFormulaXlsx = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'minekonomi_formula_test_' . bin2hex(random_bytes(6)) . '.xlsx';
createFormulaAndZeroBudgetXlsx($tmpFormulaXlsx);

$parsedFormula = $importer->parseAndCleanupFile($tmpFormulaXlsx, ExcelSeedImporter::MODE_BUDGET, null, 'Budgetuträkning 2026 ny.xlsx');
$assert(!is_file($tmpFormulaXlsx), 'Formeltest-.xlsx raderades omedelbart (unlink)');
$assert($parsedFormula['sheet_name'] === 'Inmatning budget', 'Diagnostik rapporterar läst fliknamn "Inmatning budget"');
$assert($parsedFormula['rows_scanned'] === 4, 'Diagnostik rapporterar exakt antal skannade datarader (4)');

$f2026 = $parsedFormula['budget_data']['years'][2026] ?? [];
$assert(count($f2026) === 3, 'Alla 3 giltiga rader i Inmatning budget importerades (inkl. två rader med 0 kr i alla 12 månader)');

$byCatName = [];
foreach ($f2026 as $entry) {
    $byCatName[$entry['category']] = $entry;
}
$assert(isset($byCatName['Båt']) && count($byCatName['Båt']['months']) === 12, '0-kr-rad "Båt" (t="str" formelcell) importerades med alla 12 månader');
$assert(($byCatName['Båt']['months'][12] ?? '') === '0.00', '0-kr-rad "Båt" har 0.00 i december (trots saknad P1-rubrik)');
$assert(isset($byCatName['Vitvaror och hemelektronik']) && ($byCatName['Vitvaror och hemelektronik']['months'][1] ?? '') === '0.00', '0-kr-rad "Vitvaror och hemelektronik" importerades');
$assert(isset($byCatName['Nfj - el']) && ($byCatName['Nfj - el']['months'][1] ?? '') === '1250.00', 'Cachat formelvärde (<f>+<v> utan t) i kolumn E lästes som 1250.00');
$assert(($byCatName['Nfj - el']['months'][12] ?? '') === '1800.00', 'Kolumn P (december) lästes som 1800.00 även utan rubriktext i P1');
$assert(count($parsedFormula['budget_data']['skipped_rows']) === 1, 'Ogiltig rad utan 4-siffrigt årtal i kolumn D rapporteras i skipped_rows');

// -----------------------------------------------------------------------------
// 6. Budget inkomster (detaljerade löner D–O) + deduplicering mot samlingsraden "Lön" i Inmatning budget
// -----------------------------------------------------------------------------
$tmpIncomeXlsx = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'minekonomi_income_test_' . bin2hex(random_bytes(6)) . '.xlsx';
createDetailedIncomeBudgetXlsx($tmpIncomeXlsx);

$parsedIncome = $importer->parseAndCleanupFile($tmpIncomeXlsx, ExcelSeedImporter::MODE_BUDGET, null, 'Budgetuträkning 2026 ny.xlsx');
$assert(!is_file($tmpIncomeXlsx), 'Budget inkomster-testfil raderades omedelbart (unlink)');
$assert($parsedIncome['budget_data']['has_detailed_salary_rows'] === true, 'Detaljerade lönerader (Lön Janne / Lön Åsa) identifierades i Budget inkomster');

$inc2026 = $parsedIncome['budget_data']['years'][2026] ?? [];
$incCats = [];
foreach ($inc2026 as $entry) {
    $incCats[$entry['category']] = $entry;
}

$assert(!isset($incCats['Lön']), 'Ihopslagen samlingsrad "Lön" hoppades över (ingen dubbelräkning)');
$assert(!isset($incCats['Summa']) && !isset($incCats['Differens']), 'Summa- och differensrader (rad 9–10+) i Budget inkomster ignorerades');
$assert(
    isset($incCats['Lön Janne'], $incCats['Lön Åsa'], $incCats['Studiebidrag'], $incCats['Semestertillägg'], $incCats['Bonus'], $incCats['Skatteåterbäring']),
    'Alla 6 detaljerade intäktskategorier (inkl. 0-kr-rader) lästes in från Budget inkomster'
);

// Kör genom BudgetAndForecastEngine och verifiera exakta intäktssummor (88 000 / 85 500 / 95 500 / 1 038 500 kr)
$incTree = [[
    'id' => 1, 'name' => 'Intäkter', 'flow_type' => 'INCOME', 'color_hex' => '#059669',
    'categories' => [],
]];
$incLines = [201 => []];
$nextCid = 100;
foreach ($inc2026 as $entry) {
    if ($entry['group'] !== 'Intäkter') {
        continue;
    }
    $cid = $nextCid++;
    $incTree[0]['categories'][] = ['id' => $cid, 'name' => $entry['category']];
    $incLines[201][$cid] = $entry['months'];
}
$incVersions = [['id' => 201, 'budget_year' => 2026, 'version_no' => 1, 'effective_from_month' => 1, 'label' => 'v1']];
$incCalc = BudgetAndForecastEngine::computeMatrixAndForecast($incTree, $incVersions, $incLines, [], 0);
$incMonths = $incCalc['summary']['income']['months'];

$assert($incMonths[1] === '88000.00', 'INTÄKTER januari = 88 000,00 kr (52 000 + 33 500 + 2 500)');
$assert($incMonths[2] === '85500.00' && $incMonths[8] === '85500.00', 'INTÄKTER feb–aug = 85 500,00 kr/mån');
$assert($incMonths[9] === '95500.00', 'INTÄKTER september = 95 500,00 kr (52 000 + 33 500 + 10 000)');
$assert($incMonths[10] === '85500.00' && $incMonths[12] === '85500.00', 'INTÄKTER okt–dec = 85 500,00 kr/mån');
$assert($incCalc['summary']['income']['annual_budget_sek'] === '1038500.00', 'INTÄKTER helår = 1 038 500,00 kr utan dubbelräkning');

echo "\nResultat Fas 1.2: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);

/**
 * Skapar en realistisk test-.xlsx som exakt speglar:
 * - "Hjälp data" (rad 2 = rubriker, A–C = konton, E = underkategori, F = huvudkategori, H = Innehåller, I = Kategori,
 *   inklusive glesa XML-rader där A–D utelämnats samt rich-text <r><t> i sharedStrings.xml)
 * - "Inmatning budget" (rad 1 = rubriker, A = Typ, B = Huvudkategori, C = Kategori, D = År, E–P = Jan–Dec)
 */
function createRealisticSeedXlsx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Kunde inte skapa test-.xlsx');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

    // Medvetet omvänd flikordning i workbook.xml för att testa rId-uppslag via workbook.xml.rels
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Inmatning budget" sheetId="2" r:id="rId2"/>
    <sheet name="Hjälp data" sheetId="1" r:id="rId1"/>
  </sheets>
</workbook>');

    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="/xl/worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
</Relationships>');

    // SharedStrings inkl. rich-text <r><t>-nod på index 0
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?>
<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="2" uniqueCount="2">
  <si><r><t>Presenter och </t></r><r><t>julklappar</t></r></si>
  <si><t>Födelsedagar</t></si>
</sst>');

    // sheet1 = "Hjälp data": rad 2 rubriker, A–C = konton, E = underkategori, F = huvudkategori, H = Innehåller, I = Kategori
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
    <row r="6">
      <c r="B6" t="inlineStr"><is><t>Sparkonto</t></is></c>
      <c r="C6" t="inlineStr"><is><t>Skandiabanken</t></is></c>
    </row>
    <row r="7">
      <c r="B7" t="inlineStr"><is><t>Huskonto</t></is></c>
    </row>
    <row r="8">
      <c r="B8" t="inlineStr"><is><t>Kredikortskonto</t></is></c>
    </row>
    <row r="9">
      <c r="B9" t="inlineStr"><is><t>Justering</t></is></c>
    </row>
    <!-- Glesa XML-rader där kolumn A–D helt saknas i XML -->
    <row r="10">
      <c r="E10" t="inlineStr"><is><t>Nfj - el</t></is></c>
      <c r="F10" t="inlineStr"><is><t>Norrfjärd</t></is></c>
    </row>
    <row r="11">
      <c r="E11" t="s"><v>1</v></c>
      <c r="F11" t="s"><v>0</v></c>
    </row>
    <!-- Gles regelrad där kolumn A–G helt saknas -->
    <row r="15">
      <c r="H15" t="inlineStr"><is><t>Avanza</t></is></c>
      <c r="I15" t="inlineStr"><is><t>Månadssparande</t></is></c>
    </row>
  </sheetData>
</worksheet>');

    // sheet2 = "Inmatning budget": rad 1 rubriker, A=Typ, B=Huvudkategori, C=Kategori, D=År, E–P=Jan–Dec
    $zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="1">
      <c r="A1" t="inlineStr"><is><t>Typ</t></is></c>
      <c r="B1" t="inlineStr"><is><t>Huvudkategori</t></is></c>
      <c r="C1" t="inlineStr"><is><t>Kategori</t></is></c>
      <c r="D1" t="inlineStr"><is><t>År</t></is></c>
      <c r="E1" t="inlineStr"><is><t>Januari</t></is></c>
      <c r="F1" t="inlineStr"><is><t>Februari</t></is></c>
      <c r="G1" t="inlineStr"><is><t>Mars</t></is></c>
      <c r="H1" t="inlineStr"><is><t>April</t></is></c>
      <c r="I1" t="inlineStr"><is><t>Maj</t></is></c>
      <c r="J1" t="inlineStr"><is><t>Juni</t></is></c>
      <c r="K1" t="inlineStr"><is><t>Juli</t></is></c>
      <c r="L1" t="inlineStr"><is><t>Augusti</t></is></c>
      <c r="M1" t="inlineStr"><is><t>September</t></is></c>
      <c r="N1" t="inlineStr"><is><t>Oktober</t></is></c>
      <c r="O1" t="inlineStr"><is><t>November</t></is></c>
      <c r="P1" t="inlineStr"><is><t>December</t></is></c>
    </row>
    <row r="2">
      <c r="A2" t="inlineStr"><is><t>Intäkt</t></is></c>
      <c r="B2" t="inlineStr"><is><t>Intäkter</t></is></c>
      <c r="C2" t="inlineStr"><is><t>Lön</t></is></c>
      <c r="D2"><v>2025</v></c>
      <c r="E2"><v>48000</v></c><c r="F2"><v>48000</v></c><c r="G2"><v>48000</v></c>
      <c r="H2"><v>48000</v></c><c r="I2"><v>48000</v></c><c r="J2"><v>48000</v></c>
      <c r="K2"><v>48000</v></c><c r="L2"><v>48000</v></c><c r="M2"><v>48000</v></c>
      <c r="N2"><v>48000</v></c><c r="O2"><v>48000</v></c><c r="P2"><v>48000</v></c>
    </row>
    <row r="3">
      <c r="A3" t="inlineStr"><is><t>Intäkt</t></is></c>
      <c r="B3" t="inlineStr"><is><t>Intäkter</t></is></c>
      <c r="C3" t="inlineStr"><is><t>Lön</t></is></c>
      <c r="D3"><v>2026</v></c>
      <c r="E3"><v>50000</v></c><c r="P3"><v>50000</v></c>
    </row>
    <!-- Gles budgetrad (F–J saknas i XML, K har vetenskaplig notation nära 0) -->
    <row r="4">
      <c r="A4" t="inlineStr"><is><t>Kostnad</t></is></c>
      <c r="B4" t="inlineStr"><is><t>Hus kostnader</t></is></c>
      <c r="C4" t="inlineStr"><is><t>Hus - el</t></is></c>
      <c r="D4"><v>2026</v></c>
      <c r="E4"><v>-2500</v></c>
      <c r="K4"><v>1.13686837721616E-13</v></c>
      <c r="P4"><v>-3100</v></c>
    </row>
  </sheetData>
</worksheet>');

    $zip->close();
}

/**
 * Skapar test-.xlsx med fliken "Inmatning budget" på xl/worksheets/sheet7.xml (utan inledande '/'),
 * t="str"-formelceller, numeriska <f>+<v>-formler, saknad rubrik i P1 samt rader med 0 kr i alla 12 månader.
 */
function createFormulaAndZeroBudgetXlsx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Kunde inte skapa formeltest-.xlsx');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet7.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Inmatning budget" sheetId="7" r:id="rId7"/>
  </sheets>
</workbook>');

    // Target="xl/worksheets/sheet7.xml" UTAN inledande snedstreck (verkligt Excel-kantfall!)
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId7" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="xl/worksheets/sheet7.xml"/>
</Relationships>');

    // P1 saknas medvetet i rubrikraden; t="str" formler + <f>+<v> numerisk formel + 0-kr-rader + 1 ogiltig rad
    $zip->addFromString('xl/worksheets/sheet7.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="1">
      <c r="A1" t="inlineStr"><is><t>Typ</t></is></c>
      <c r="B1" t="inlineStr"><is><t>Huvudkategori</t></is></c>
      <c r="C1" t="inlineStr"><is><t>Kategori</t></is></c>
      <c r="D1" t="inlineStr"><is><t>År</t></is></c>
      <c r="E1" t="inlineStr"><is><t>Januari</t></is></c>
      <c r="O1" t="inlineStr"><is><t>November</t></is></c>
    </row>
    <row r="2">
      <c r="A2" t="str"><f>IF(TRUE,"Kostnad","")</f><v>Kostnad</v></c>
      <c r="B2" t="str"><f>VLOOKUP(C2,Ref!A:B,2,0)</f><v>Båt</v></c>
      <c r="C2" t="str"><f>Ref!A10</f><v>Båt</v></c>
      <c r="D2" t="n"><v>2026</v></c>
      <c r="E2"><f>0</f><v>0</v></c>
      <c r="P2"><f>0</f><v>0</v></c>
    </row>
    <row r="3">
      <c r="A3" t="inlineStr"><is><t>Kostnad</t></is></c>
      <c r="B3" t="inlineStr"><is><t>Sällan  köp</t></is></c>
      <c r="C3" t="inlineStr"><is><t>Vitvaror och  hemelektronik</t></is></c>
      <c r="D3"><v>2026.0</v></c>
    </row>
    <row r="4">
      <c r="A4" t="inlineStr"><is><t>Kostnad</t></is></c>
      <c r="B4" t="str"><f>Ref!B12</f><v>Norrfjärd</v></c>
      <c r="C4" t="str"><f>Ref!A12</f><v>Nfj - el</v></c>
      <c r="D4"><v>2026</v></c>
      <c r="E4"><f>1000+250</f><v>1250</v></c>
      <c r="P4"><f>1500+300</f><v>1800</v></c>
    </row>
    <row r="5">
      <c r="A5" t="inlineStr"><is><t>Summa</t></is></c>
      <c r="B5" t="inlineStr"><is><t>Totalt</t></is></c>
      <c r="C5" t="inlineStr"><is><t>Totalt alla</t></is></c>
      <c r="D5" t="inlineStr"><is><t>—</t></is></c>
    </row>
  </sheetData>
</worksheet>');

    $zip->close();
}

/**
 * Skapar test-.xlsx med både "Inmatning budget" (inkl. ihopslagen Lön = 85500)
 * och "Budget inkomster" (rad 3–8 med Lön Janne, Lön Åsa, Studiebidrag, Semestertillägg, Bonus, Skatteåterbäring i D–O,
 * följt av Summa/Differens på rad 9–10).
 */
function createDetailedIncomeBudgetXlsx(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Kunde inte skapa Budget inkomster-testfil');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Inmatning budget" sheetId="1" r:id="rId1"/>
    <sheet name="Budget inkomster" sheetId="2" r:id="rId2"/>
  </sheets>
</workbook>');

    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
</Relationships>');

    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?>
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
      <c r="E2"><v>85500</v></c><c r="F2"><v>85500</v></c><c r="G2"><v>85500</v></c>
      <c r="H2"><v>85500</v></c><c r="I2"><v>85500</v></c><c r="J2"><v>85500</v></c>
      <c r="K2"><v>85500</v></c><c r="L2"><v>85500</v></c><c r="M2"><v>85500</v></c>
      <c r="N2"><v>85500</v></c><c r="O2"><v>85500</v></c><c r="P2"><v>85500</v></c>
    </row>
    <row r="3">
      <c r="A3" t="inlineStr"><is><t>Kostnad</t></is></c>
      <c r="B3" t="inlineStr"><is><t>Hus kostnader</t></is></c>
      <c r="C3" t="inlineStr"><is><t>Hus - el</t></is></c>
      <c r="D3"><v>2026</v></c>
      <c r="E3"><v>2000</v></c><c r="P3"><v>2000</v></c>
    </row>
  </sheetData>
</worksheet>');

    // Budget inkomster: A = underkategori, D..O = Jan..Dec (D=1, L=9, O=12)
    $zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="2">
      <c r="A2" t="inlineStr"><is><t>Intäkt</t></is></c>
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
    <row r="7">
      <c r="A7" t="inlineStr"><is><t>Bonus</t></is></c>
    </row>
    <row r="8">
      <c r="A8" t="inlineStr"><is><t>Skatteåterbäring</t></is></c>
    </row>
    <row r="9">
      <c r="A9" t="inlineStr"><is><t>Summa</t></is></c>
      <c r="D9"><v>88000</v></c><c r="L9"><v>95500</v></c>
    </row>
    <row r="10">
      <c r="A10" t="inlineStr"><is><t>Differens</t></is></c>
      <c r="D10"><v>0</v></c>
    </row>
  </sheetData>
</worksheet>');

    $zip->close();
}
