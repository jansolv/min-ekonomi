#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifieringsskript för Fas 1.2:
 *   1. Kontokryptering, Blind Index & maskning över flera kontoklasser
 *   2. Svensk standardmall (13 huvud- / 43 underkategorier)
 *   3. BudgetAndForecastEngine (v1 + revidering v2 fr.o.m. månad 7, bcmath-summor & helårsprognos)
 *   4. ExcelSeedImporter + XlsxReader (parsing av test-.xlsx + verifiering av omedelbar filradering)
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
        10 => array_fill(1, 12, '50000.00'), // Lön 50 000/mån i v1 => 600 000/år
        20 => array_fill(1, 12, '2000.00'),  // El 2 000/mån i v1 => 24 000/år
        30 => array_fill(1, 12, '10000.00'), // Spar 10 000/mån i v1 => 120 000/år
    ],
    102 => [
        // Fr.o.m. juli (mån 7..12): Lön höjs till 55 000, El sänks till 1 500, Sparande höjs till 12 000
        10 => array_fill(7, 6, '55000.00'),
        20 => array_fill(7, 6, '1500.00'),
        30 => array_fill(7, 6, '12000.00'),
    ],
];

// Utfall t.o.m. månad 3 (jan–mar): Lön +50 000 * 3, El -2 500 * 3 (över budget!), Sparande -10 000 * 3
$actuals = [
    10 => [1 => '50000.00', 2 => '50000.00', 3 => '50000.00'],
    20 => [1 => '-2500.00', 2 => '-2500.00', 3 => '-2500.00'],
    30 => [1 => '-10000.00', 2 => '-10000.00', 3 => '-10000.00'],
];

$result = BudgetAndForecastEngine::computeMatrixAndForecast($tree, $versions, $lines, $actuals, 3);

$assert($result['active_revision_split_month'] === 7, 'Aktiv revideringsgräns detekterad vid månad 7 (jul)');
$assert($result['effective_version_by_month'][6]['version_no'] === 1, 'Juni använder budgetversion v1');
$assert($result['effective_version_by_month'][7]['version_no'] === 2, 'Juli använder budgetversion v2');

// Lön: 6*50000 + 6*55000 = 630 000.00; v1 = 600 000.00; Prognos (3*50000 + 3*50000 + 6*55000) = 630 000.00
$lonCat = $result['groups'][0]['categories'][0];
$assert($lonCat['annual_budget_sek'] === '630000.00', 'Effektiv årsbudget Lön = 630000.00');
$assert($lonCat['annual_budget_v1_sek'] === '600000.00', 'Ursprunglig v1 årsbudget Lön = 600000.00');
$assert($lonCat['revision_delta_sek'] === '30000.00', 'Revideringsdifferens Lön = +30000.00');
$assert($lonCat['full_year_forecast_sek'] === '630000.00', 'Helårsprognos Lön = 630000.00');

// El: 6*2000 + 6*1500 = 21 000.00; Utfall YTD (mån 1..3) = 7 500.00; Återstående budget (3*2000 + 6*1500) = 15 000.00 => Prognos = 22 500.00
$elCat = $result['groups'][1]['categories'][0];
$assert($elCat['annual_budget_sek'] === '21000.00', 'Effektiv årsbudget Hus - el = 21000.00');
$assert($elCat['actual_ytd_sek'] === '7500.00', 'Utfall YTD Hus - el = 7500.00');
$assert($elCat['full_year_forecast_sek'] === '22500.00', 'Helårsprognos Hus - el = 22500.00 (7500 + 15000)');
$assert($elCat['variance_ytd_sek'] === '-1500.00', 'YTD-avvikelse Hus - el = -1500.00 (ogynnsam utgift över budget)');

// Sparkvot: Sparande (6*10000 + 6*12000 = 132000) / Intäkt (630000) * 100 = 20.952... => 21.0 %
$assert($result['summary']['saving']['annual_budget_sek'] === '132000.00', 'Totalt sparande årsbudget = 132000.00');
$assert($result['summary']['savings_rate_pct']['annual_budget_pct'] === '21.0', 'Sparkvot årsbudget = 21.0 %');

// -----------------------------------------------------------------------------
// 4. ExcelSeedImporter + XlsxReader (minimal test-.xlsx + verifiering av @unlink)
// -----------------------------------------------------------------------------
$tmpXlsx = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'minekonomi_seed_test_' . bin2hex(random_bytes(6)) . '.xlsx';
createMinimalSeedXlsx($tmpXlsx);

$assert(is_file($tmpXlsx), 'Temporär test-.xlsx skapad inför importtest');

$importer = new ExcelSeedImporter();
$parsed = $importer->parseAndCleanupFile($tmpXlsx, ExcelSeedImporter::MODE_AUTO, 2026, 'Budgetuträkning 2026 ny.xlsx');

$assert(!is_file($tmpXlsx), 'ExcelSeedImporter raderade temporär källfil omedelbart (unlink)');
$assert(count($parsed['rules_data']['rules']) === 3, 'ExcelSeedImporter extraherade 3 regler från fliken Hjälp data');

$byPattern = [];
foreach ($parsed['rules_data']['rules'] as $r) {
    $byPattern[$r['pattern']] = $r;
}
$assert(($byPattern['Ellevio']['always_review'] ?? false) === true, 'Ellevio markerades automatiskt med always_review = true');
$assert(($byPattern['Fortum']['always_review'] ?? false) === true, 'Fortum markerades automatiskt med always_review = true');
$assert(($byPattern['ICA Maxi']['always_review'] ?? true) === false, 'ICA Maxi fick always_review = false');

$budget2026 = $parsed['budget_data']['years'][2026] ?? [];
$assert(count($budget2026) === 2, 'ExcelSeedImporter extraherade 2 budgetrader för 2026 från fliken Inmatning budget');
$assert(($budget2026[0]['months'][1] ?? '') === '50000.00', 'Budgetrad 1 månad 1 = 50000.00');
$assert(($budget2026[1]['months'][12] ?? '') === '2500.00', 'Budgetrad 2 månad 12 = 2500.00');

echo "\nResultat Fas 1.2: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);

/**
 * Skapar en minimal, giltig .xlsx-fil med ZipArchive innehållande flikarna "Hjälp data" och "Inmatning budget".
 */
function createMinimalSeedXlsx(string $path): void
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
    <sheet name="Hjälp data" sheetId="1" r:id="rId1"/>
    <sheet name="Inmatning budget" sheetId="2" r:id="rId2"/>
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
      <c r="A1" t="inlineStr"><is><t>Nyckelord</t></is></c>
      <c r="B1" t="inlineStr"><is><t>Huvudkategori</t></is></c>
      <c r="C1" t="inlineStr"><is><t>Underkategori</t></is></c>
    </row>
    <row r="2">
      <c r="A2" t="inlineStr"><is><t>ICA Maxi</t></is></c>
      <c r="B2" t="inlineStr"><is><t>Mat &amp; Hushåll</t></is></c>
      <c r="C2" t="inlineStr"><is><t>Dagligvaror</t></is></c>
    </row>
    <row r="3">
      <c r="A3" t="inlineStr"><is><t>Ellevio</t></is></c>
      <c r="B3" t="inlineStr"><is><t>Boende &amp; Hus</t></is></c>
      <c r="C3" t="inlineStr"><is><t>Hus - el</t></is></c>
    </row>
    <row r="4">
      <c r="A4" t="inlineStr"><is><t>Fortum</t></is></c>
      <c r="B4" t="inlineStr"><is><t>Boende &amp; Hus</t></is></c>
      <c r="C4" t="inlineStr"><is><t>Hus - el</t></is></c>
    </row>
  </sheetData>
</worksheet>');

    $zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="1">
      <c r="A1" t="inlineStr"><is><t>Budget 2026</t></is></c>
    </row>
    <row r="2">
      <c r="A2" t="inlineStr"><is><t>Huvudkategori</t></is></c>
      <c r="B2" t="inlineStr"><is><t>Underkategori</t></is></c>
      <c r="C2" t="inlineStr"><is><t>Jan</t></is></c>
      <c r="D2" t="inlineStr"><is><t>Feb</t></is></c>
      <c r="E2" t="inlineStr"><is><t>Mar</t></is></c>
      <c r="F2" t="inlineStr"><is><t>Apr</t></is></c>
      <c r="G2" t="inlineStr"><is><t>Maj</t></is></c>
      <c r="H2" t="inlineStr"><is><t>Jun</t></is></c>
      <c r="I2" t="inlineStr"><is><t>Jul</t></is></c>
      <c r="J2" t="inlineStr"><is><t>Aug</t></is></c>
      <c r="K2" t="inlineStr"><is><t>Sep</t></is></c>
      <c r="L2" t="inlineStr"><is><t>Okt</t></is></c>
      <c r="M2" t="inlineStr"><is><t>Nov</t></is></c>
      <c r="N2" t="inlineStr"><is><t>Dec</t></is></c>
    </row>
    <row r="3">
      <c r="A3" t="inlineStr"><is><t>Intäkter</t></is></c>
      <c r="B3" t="inlineStr"><is><t>Lön</t></is></c>
      <c r="C3"><v>50000</v></c><c r="D3"><v>50000</v></c><c r="E3"><v>50000</v></c>
      <c r="F3"><v>50000</v></c><c r="G3"><v>50000</v></c><c r="H3"><v>50000</v></c>
      <c r="I3"><v>50000</v></c><c r="J3"><v>50000</v></c><c r="K3"><v>50000</v></c>
      <c r="L3"><v>50000</v></c><c r="M3"><v>50000</v></c><c r="N3"><v>50000</v></c>
    </row>
    <row r="4">
      <c r="A4" t="inlineStr"><is><t>Boende &amp; Hus</t></is></c>
      <c r="B4" t="inlineStr"><is><t>Hus - el</t></is></c>
      <c r="C4"><v>2500</v></c><c r="D4"><v>2500</v></c><c r="E4"><v>2500</v></c>
      <c r="F4"><v>2500</v></c><c r="G4"><v>2500</v></c><c r="H4"><v>2500</v></c>
      <c r="I4"><v>2500</v></c><c r="J4"><v>2500</v></c><c r="K4"><v>2500</v></c>
      <c r="L4"><v>2500</v></c><c r="M4"><v>2500</v></c><c r="N4"><v>2500</v></c>
    </row>
  </sheetData>
</worksheet>');

    $zip->close();
}
