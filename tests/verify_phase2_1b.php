<?php

declare(strict_types=1);

/**
 * Verifieringstest för Fas 2.1b (Min Ekonomi v1.2.0):
 *   1. Flerfilsuppladdning (syntetisk PDF + HTML + MD), tenant-isolerad lagring & SHA-256-dedup per familj
 *   2. Path traversal (../) & cross-tenant nedladdning blockeras (403/404)
 *   3. Mockad 6-sektions MindStudio-analys (QUARTERLY_REPORT), legacy Bear/Bull -> Negativ/Positiv,
 *      DecimalMath värderingsband, search_profile -> family_assets (rensas från reports) & ai_usage_logs
 *   4. 0-token JSON-import utan AI-anrop
 *   5. Lättläst omskrivning (REPORT_REWRITE): atomär JSON-backup, godkänner oförändrade band,
 *      avvisar ändrade band (VALUATION_BANDS_CHANGED, 422, DB oförändrad)
 *   6. Pure-PHP PDF 1.4 (SimpleSwedishPdfWriter / ReportPdfGenerator) med WinAnsi ÅÄÖåäö & Min Ekonomi-branding
 *   7. RBAC (FAMILY_MEMBER nekas force_overwrite/force_rerun/rewrite), AssetDetailService-integration
 *      (reports, latest_valuation, valuation_bands, 21 financial_glossary-begrepp) & statisk API-koll.
 *
 * Körs med: php -d extension=pdo_sqlite tests/verify_phase2_1b.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Investments\AssetDetailService;
use MinEkonomi\Services\Reports\FinancialGlossaryLoader;
use MinEkonomi\Services\Reports\ReportAnalysisService;
use MinEkonomi\Services\Reports\ReportIngestionException;
use MinEkonomi\Services\Reports\ReportIngestionService;
use MinEkonomi\Services\Reports\ReportPdfGenerator;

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

$tmpStorage = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'min_ekonomi_p21b_' . bin2hex(random_bytes(5));
$tmpUploads = $tmpStorage . DIRECTORY_SEPARATOR . 'uploads';
@mkdir($tmpUploads, 0755, true);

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
    'app' => ['timezone' => 'Europe/Stockholm'],
    'storage' => ['base_path' => $tmpStorage],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS' => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_base_url'          => 'https://api.mindstudio.ai/developer/v2',
        'api_key'               => 'secret-test-key-21b',
        'app_id'                => 'base-app-id',
        'report_app_id'         => 'report-app-id',
        'news_app_id'           => 'news-app-id',
        'entity_app_id'         => '',
        'newsletter_app_id'     => '',
        'timeout_seconds'       => 30,
        'long_timeout_seconds'  => 180,
        'fallback_usd_sek_rate' => 10.50,
        'workflows' => [
            'quarterly_report' => 'Main.flow',
            'report_rewrite'   => 'rewrite_reports.flow',
        ],
    ],
]);

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
Database::setConnection($pdo);

// Minimalt SQLite-schema som speglar produktionskolumnerna
$pdo->exec("
CREATE TABLE families (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    base_currency TEXT NOT NULL DEFAULT 'SEK',
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL UNIQUE,
    display_name TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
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
    sector_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    unit TEXT NOT NULL DEFAULT '%',
    extraction_hint TEXT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE global_assets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    isin TEXT NULL,
    ticker TEXT NULL,
    name TEXT NOT NULL,
    asset_type TEXT NOT NULL DEFAULT 'STOCK',
    currency TEXT NOT NULL DEFAULT 'SEK'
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
CREATE TABLE accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    display_name TEXT NOT NULL,
    account_number_masked TEXT NULL,
    account_category TEXT NOT NULL DEFAULT 'INVESTMENT',
    is_active INTEGER NOT NULL DEFAULT 1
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
    is_quarantined INTEGER NOT NULL DEFAULT 0,
    quarantine_reason TEXT NULL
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
    rate REAL NOT NULL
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
    uploaded_by_user_id INTEGER NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, family_asset_id, report_year, report_quarter)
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
    uploaded_by_user_id INTEGER NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, file_sha256)
);
");

// Seed: två familjer, användare, sektor, KPI, globalt bolag, kurshistorik
$pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Familjen Andersson'), (2, 'Familjen Bergström')");
$pdo->exec("INSERT INTO users (id, email, display_name) VALUES (1, 'admin1@test.se', 'Anna Admin'), (2, 'member1@test.se', 'Kalle Medlem'), (3, 'admin2@test.se', 'Berit Admin')");
$pdo->exec("INSERT INTO sectors (id, family_id, name) VALUES (1, NULL, 'Teknik & Mjukvara')");
$pdo->exec("INSERT INTO kpi_definitions (family_id, sector_id, name, unit, extraction_hint) VALUES (NULL, 1, 'ARR-tillväxt', '%', 'Årligen återkommande intäkter')");
$pdo->exec("INSERT INTO global_assets (id, isin, ticker, name, asset_type, currency) VALUES (10, 'SE0012673267', 'EVO', 'Evolution AB', 'STOCK', 'SEK')");
$pdo->exec("INSERT INTO family_assets (id, family_id, global_asset_id, sector_id, isin, ticker, name, asset_type, currency, status) VALUES
    (100, 1, 10, 1, 'SE0012673267', 'EVO', 'Evolution AB', 'STOCK', 'SEK', 'ACTIVE'),
    (200, 2, 10, 1, 'SE0012673267', 'EVO', 'Evolution AB', 'STOCK', 'SEK', 'ACTIVE')");
$pdo->exec("INSERT INTO accounts (id, family_id, display_name, account_number_masked, account_category) VALUES (1, 1, 'Avanza ISK', '****-1', 'INVESTMENT')");
$pdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES
    (10, '2026-10-01', 900.00, 'SEK', 'YAHOO'),
    (10, '2026-11-15', 1020.00, 'SEK', 'YAHOO')");

$ctxFam1Admin = new TenantContext(
    userId: 1,
    email: 'admin1@test.se',
    displayName: 'Anna Admin',
    isSystemAdmin: false,
    activeFamilyId: 1,
    activeFamilyName: 'Familjen Andersson',
    familyRole: 'FAMILY_ADMIN',
    idleTimeoutMinutes: 120,
    csrfToken: 'csrf-1'
);
$ctxFam1Member = new TenantContext(
    userId: 2,
    email: 'member1@test.se',
    displayName: 'Kalle Medlem',
    isSystemAdmin: false,
    activeFamilyId: 1,
    activeFamilyName: 'Familjen Andersson',
    familyRole: 'FAMILY_MEMBER',
    idleTimeoutMinutes: 120,
    csrfToken: 'csrf-2'
);
$ctxFam2Admin = new TenantContext(
    userId: 3,
    email: 'admin2@test.se',
    displayName: 'Berit Admin',
    isSystemAdmin: false,
    activeFamilyId: 2,
    activeFamilyName: 'Familjen Bergström',
    familyRole: 'FAMILY_ADMIN',
    idleTimeoutMinutes: 120,
    csrfToken: 'csrf-3'
);

// Hjälpare för syntetisk PDF (1 enkel sida med ASCII/Latin text)
$buildSyntheticPdf = static function (string $text): string {
    $safe = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    $stream = "BT /F1 12 Tf 50 750 Td ({$safe}) Tj ET";
    $objs = [
        "1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n",
        "2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n",
        "3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >> endobj\n",
        "4 0 obj << /Length " . strlen($stream) . " >> stream\n{$stream}\nendstream endobj\n",
        "5 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> endobj\n",
    ];
    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objs as $o) {
        $offsets[] = strlen($pdf);
        $pdf .= $o;
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objs); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer << /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";
    return $pdf;
};

$pdfFile = $tmpUploads . '/evo_q3.pdf';
$htmlFile = $tmpUploads . '/evo_q3_notes.html';
$mdFile = $tmpUploads . '/evo_q3_summary.md';

file_put_contents($pdfFile, $buildSyntheticPdf('Evolution Q3 2026 Omsattning 5200 MSEK EBIT 3100 MSEK'));
file_put_contents($htmlFile, '<html><body><h1>Pressmeddelande</h1><p>Stark tillväxt i Nordamerika och Asien.</p></body></html>');
file_put_contents($mdFile, "# Sammanfattning Q3\n\nFritt kassaflöde steg kraftigt.\n");

// --- 1. Flerfilsuppladdning & SHA-256-dedup per familj ---
$ingestion = new ReportIngestionService($pdo);
$uploadRes = $ingestion->ingestUploadedFiles($ctxFam1Member, 100, 2026, 'Q3', [
    ['name' => 'evo_q3.pdf', 'tmp_name' => $pdfFile, 'size' => (int) filesize($pdfFile), 'error' => UPLOAD_ERR_OK],
    ['name' => 'evo_q3_notes.html', 'tmp_name' => $htmlFile, 'size' => (int) filesize($htmlFile), 'error' => UPLOAD_ERR_OK],
    ['name' => 'evo_q3_summary.md', 'tmp_name' => $mdFile, 'size' => (int) filesize($mdFile), 'error' => UPLOAD_ERR_OK],
], false);

$reportIdFam1 = (int) $uploadRes['report_id'];
$assert($reportIdFam1 > 0 && (int) $uploadRes['saved_files_count'] === 3, '1a. Flerfilsuppladdning (PDF + HTML + MD) sparar 3 filer');
$assert((int) $uploadRes['total_extracted_chars'] > 60, '1b. Text extraheras från samtliga uppladdade filtyper');

$storedPathFam1 = (string) $pdo->query("SELECT stored_file_path FROM report_files WHERE family_id = 1 LIMIT 1")->fetchColumn();
$assert(str_starts_with(str_replace('\\', '/', $storedPathFam1), 'reports/raw/1/100/'), '1c. Fil lagras tenant-isolerat under reports/raw/<family_id>/<asset_id>/');

// Samma fil i Familj 1 igen -> SHA-256-deduplicering (409)
$dupErrCode = '';
try {
    $ingestion->ingestUploadedFiles($ctxFam1Member, 100, 2026, 'Q3', [
        ['name' => 'evo_q3_dup.pdf', 'tmp_name' => $pdfFile, 'size' => (int) filesize($pdfFile), 'error' => UPLOAD_ERR_OK],
    ], false);
} catch (ReportIngestionException $e) {
    $dupErrCode = $e->getErrorCode();
}
$assert(in_array($dupErrCode, ['DUPLICATE_REPORT_FILE', 'DUPLICATE_FILE', 'REPORT_ALREADY_EXISTS'], true), "1d. Dubblett i samma familj blockeras ({$dupErrCode})");

// Samma publika PDF i Familj 2 -> MÅSTE fungera oberoende!
$uploadFam2 = $ingestion->ingestUploadedFiles($ctxFam2Admin, 200, 2026, 'Q3', [
    ['name' => 'evo_q3.pdf', 'tmp_name' => $pdfFile, 'size' => (int) filesize($pdfFile), 'error' => UPLOAD_ERR_OK],
], false);
$assert((int) $uploadFam2['report_id'] > 0 && (int) $uploadFam2['saved_files_count'] === 1, '1e. Familj 2 kan ladda upp samma publika bolagsrapport oberoende');

// --- 2. Path traversal & cross-tenant nedladdning ---
$fam1FileId = (int) $pdo->query("SELECT id FROM report_files WHERE family_id = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
$dlOk = $ingestion->resolveDownloadableFile($ctxFam1Member, $fam1FileId);
$assert(is_file($dlOk['absPath']), '2a. Egen familj kan ladda ned originalfil');

$crossStatus = 0;
try {
    $ingestion->resolveDownloadableFile($ctxFam2Admin, $fam1FileId);
} catch (ReportIngestionException $e) {
    $crossStatus = $e->getHttpStatus();
}
$assert($crossStatus === 404 || $crossStatus === 403, "2b. Cross-tenant nedladdning blockeras (HTTP {$crossStatus})");

// Path traversal-försök i stored_file_path
$pdo->exec("INSERT INTO report_files (family_id, report_id, original_file_name, mime_type, stored_file_path, file_sha256, extracted_markdown_text)
    VALUES (1, {$reportIdFam1}, 'evil.pdf', 'application/pdf', 'reports/raw/1/100/../../../../etc/passwd', '" . str_repeat('a', 64) . "', 'x')");
$evilFileId = (int) $pdo->lastInsertId();
$travStatus = 0;
try {
    $ingestion->resolveDownloadableFile($ctxFam1Admin, $evilFileId);
} catch (ReportIngestionException $e) {
    $travStatus = $e->getHttpStatus();
}
$assert($travStatus === 403, "2c. Path traversal (../) i stored_file_path blockeras (HTTP {$travStatus})");
$pdo->exec("DELETE FROM report_files WHERE id = {$evilFileId}");

// --- 3. Mockad 6-sektionsanalys (QUARTERLY_REPORT) ---
$mockSixSection = [
    '1_sektor_och_bolagstyp' => [
        'sektor' => 'Teknik & Mjukvara',
        'bolagstyp' => 'Tillväxtbolag med hög marginal',
        'sammanfattning' => 'Starkt kvartal med god lönsamhet.',
    ],
    '2_radata_och_finansiella_nyckeltal' => [
        'standardnyckeltal' => [
            'omsattning' => ['aktuellt_kvartal' => '5 200', 'foregaende_ar' => '4 500', 'forandring_yoy' => '+15,6 %', 'enhet' => 'MSEK'],
            'rorelseresultat_ebit' => ['aktuellt_kvartal' => '3 100', 'foregaende_ar' => '2 700', 'forandring_yoy' => '+14,8 %', 'enhet' => 'MSEK'],
        ],
        'branschspecifika_nyckeltal' => [
            ['namn' => 'EBITDA-marginal', 'aktuellt_kvartal' => '68,0 %', 'foregaende_ar' => '69,0 %', 'forandring_yoy' => '-1,0 pp', 'enhet' => '%'],
        ],
        'nettoskuld' => 'Nettokassa på 6 500 MSEK.',
        'utestaende_aktier' => '208 miljoner aktier.',
    ],
    '3_sekventiell_analys' => [
        'kommentar' => 'Jämfört med föregående kvartal syns stabil tillväxt.',
    ],
    '4_risker_och_mojligheter' => [
        'bear_risks' => ['Regulatorisk osäkerhet i Asien.'],
        'bull_drivers' => ['Expansion av live-studior i USA.'],
    ],
    '5_fundamentalt_varderingsresonemang' => [
        'kommentar' => 'Kassaflödesgenereringen ger stöd åt EV/EBIT-multipeln.',
    ],
    '6_teoretiska_varderingsscenarier' => [
        'valuta' => 'SEK',
        'bear_bedomning' => ['motiverad_aktiekurs_spann' => '700 - 850 SEK', 'motivering' => 'Lägre tillväxt.'],
        'neutral_bedomning' => ['motiverad_aktiekurs_spann' => '850 - 1150 SEK', 'motivering' => 'Basfall.'],
        'bull_bedomning' => ['motiverad_aktiekurs_spann' => '1150 - 1400 SEK', 'motivering' => 'Stark expansion.'],
    ],
    'search_profile' => [
        'key_persons' => ['Martin Carlesund'],
        'board_members' => ['Jens von Bahr'],
        'group_companies' => ['Ezugi', 'NetEnt'],
        'macro_and_commodity_sensitivities' => ['USD/EUR valutakurs'],
    ],
];

$mockMode = 'analyze';
$capturedPayload = [];
$mockTransport = static function (string $endpoint, array $payload) use (&$mockMode, &$capturedPayload, $mockSixSection): array {
    $capturedPayload = $payload;
    if ($mockMode === 'analyze') {
        return [
            'success' => true,
            'result'  => ['analysis_json' => json_encode($mockSixSection, JSON_UNESCAPED_UNICODE)],
            'billingCost' => '$0.042',
            'thread' => [
                'posts' => [[
                    'chatMessage' => [
                        '_debugInfo' => [
                            'tokensSent' => 4500,
                            'tokensReceived' => 2100,
                            'resolvedModelId' => 'claude-3-7-sonnet',
                        ],
                    ],
                ]],
            ],
        ];
    }

    $rewrite = $mockSixSection;
    unset($rewrite['search_profile']);
    $rewrite['4_risker_och_mojligheter'] = [
        'negativ_risker' => ['Regulatorisk osäkerhet i Asien (lättläst).'],
        'positiv_mojligheter' => ['Nya studior i USA driver tillväxt (lättläst).'],
    ];
    $rewrite['6_teoretiska_varderingsscenarier'] = [
        'valuta' => 'SEK',
        'negativ_bedomning' => [
            'motiverad_aktiekurs_spann' => ($mockMode === 'rewrite_tampered') ? '650 - 800 SEK' : '700 - 850 SEK',
            'motivering' => 'Lägre tillväxt (lättläst).',
        ],
        'neutral_bedomning' => ['motiverad_aktiekurs_spann' => '850 - 1150 SEK', 'motivering' => 'Basfall (lättläst).'],
        'positiv_bedomning' => ['motiverad_aktiekurs_spann' => '1150 - 1400 SEK', 'motivering' => 'Stark expansion (lättläst).'],
    ];
    return [
        'success' => true,
        'result'  => ['rewritten_json' => json_encode($rewrite, JSON_UNESCAPED_UNICODE)],
        'billingCost' => '$0.015',
        'thread' => [
            'posts' => [[
                'chatMessage' => [
                    '_debugInfo' => [
                        'tokensSent' => 2000,
                        'tokensReceived' => 1500,
                        'resolvedModelId' => 'claude-3-7-sonnet',
                    ],
                ],
            ]],
        ],
    ];
};

$msClient = new MindStudioClient($pdo, $mockTransport);
$analysisService = new ReportAnalysisService($pdo, $msClient);
$analysisRes = $analysisService->analyzeReport($ctxFam1Member, $reportIdFam1);

$assert(($capturedPayload['appId'] ?? '') === 'report-app-id', '3a. QUARTERLY_REPORT använder report_app_id');
$assert((float) $analysisRes['bands']['neg_min'] === 700.0 && (float) $analysisRes['bands']['pos_max'] === 1400.0, '3b. Värderingsband extraheras deterministiskt (700–1400 SEK)');
$assert($analysisRes['overall_signal'] === 'NEUTRAL', '3c. overall_signal beräknas deterministiskt mot kurs 1020 SEK -> NEUTRAL');

$savedJsonStr = (string) $pdo->query("SELECT ai_analysis_json FROM reports WHERE id = {$reportIdFam1}")->fetchColumn();
$assert(!str_contains($savedJsonStr, 'search_profile'), '3d. search_profile rensas ur reports.ai_analysis_json');
$assert(!str_contains($savedJsonStr, 'bear_bedomning') && str_contains($savedJsonStr, 'negativ_bedomning'), '3e. Legacy bear_bedomning/bull_bedomning normaliseras till negativ/positiv');

$spJson = (string) $pdo->query("SELECT search_profile_json FROM family_assets WHERE id = 100")->fetchColumn();
$assert(str_contains($spJson, 'Martin Carlesund'), '3f. search_profile sparas på family_assets.search_profile_json');

$aiCount1 = (int) $pdo->query("SELECT COUNT(*) FROM ai_usage_logs WHERE family_id = 1 AND workflow_type = 'QUARTERLY_REPORT'")->fetchColumn();
$assert($aiCount1 === 1, '3g. QUARTERLY_REPORT loggas korrekt i ai_usage_logs');

// --- 4. 0-token JSON-import ---
$aiTotalBefore = (int) $pdo->query("SELECT COUNT(*) FROM ai_usage_logs")->fetchColumn();
$importRes = $ingestion->importAnalysisJson(
    $ctxFam1Member,
    100,
    2026,
    'Q2',
    json_encode($mockSixSection, JSON_UNESCAPED_UNICODE),
    false
);
$aiTotalAfter = (int) $pdo->query("SELECT COUNT(*) FROM ai_usage_logs")->fetchColumn();
$assert((int) $importRes['report_id'] > 0 && $aiTotalAfter === $aiTotalBefore, '4. 0-token JSON-import sparar analys utan AI-anrop');

// --- 5. Lättläst omskrivning (REPORT_REWRITE) ---
$mockMode = 'rewrite_tampered';
$tamperCode = '';
try {
    $analysisService->rewriteReportEasyRead($ctxFam1Admin, $reportIdFam1);
} catch (ReportIngestionException $e) {
    $tamperCode = $e->getErrorCode();
}
$assert($tamperCode === 'VALUATION_BANDS_CHANGED', "5a. Ändrade värderingsband avvisas ({$tamperCode})");
$negMinAfterTamper = (float) $pdo->query("SELECT neg_min FROM reports WHERE id = {$reportIdFam1}")->fetchColumn();
$assert($negMinAfterTamper === 700.0, '5b. Databasen lämnas helt orörd vid avvisad omskrivning');

$backupDir = $tmpStorage . '/reports/backups/1';
$backups = is_dir($backupDir) ? glob($backupDir . '/*.json') : [];
$assert(is_array($backups) && count($backups) >= 1, '5c. Atomär JSON-backup skapas i storage/reports/backups/<family_id>/ före AI-anrop');

$mockMode = 'rewrite_ok';
$erRes = $analysisService->rewriteReportEasyRead($ctxFam1Admin, $reportIdFam1);
$savedAfterEr = (string) $pdo->query("SELECT ai_analysis_json FROM reports WHERE id = {$reportIdFam1}")->fetchColumn();
$assert(!empty($erRes['report_id']) && str_contains($savedAfterEr, 'easyread_rewritten_at'), '5d. Lättläst omskrivning godkänns när neg_min..pos_max är oförändrade');

// --- 6. Pure-PHP PDF 1.4 med WinAnsi ÅÄÖåäö ---
$pdfGen = new ReportPdfGenerator($pdo);
$absPdf = $pdfGen->generateForReport(1, $reportIdFam1, true);
$pdfBytes = is_file($absPdf) ? (string) file_get_contents($absPdf) : '';
$assert(str_starts_with($pdfBytes, '%PDF-1.4'), '6a. Genererad PDF startar med %PDF-1.4');
$assert(strlen($pdfBytes) > 1500 && str_contains(basename($absPdf), 'MinEkonomi_Analys_EVO_2026_Q3.pdf'), '6b. Svensk PDF-analys skapas med korrekt filnamn (0 vendor/)');

// --- 7. RBAC, AssetDetailService & statisk Response::ok-kontroll ---
$rbacDeny = static function (callable $fn): int {
    try {
        $fn();
        return 200;
    } catch (ReportIngestionException $e) {
        return $e->getHttpStatus();
    }
};
$assert($rbacDeny(fn () => $ingestion->ingestUploadedFiles($ctxFam1Member, 100, 2026, 'Q3', [['name' => 'x.md', 'tmp_name' => $mdFile, 'size' => (int) filesize($mdFile), 'error' => UPLOAD_ERR_OK]], true)) === 403, '7a. FAMILY_MEMBER nekas force_overwrite (403)');
$assert($rbacDeny(fn () => $analysisService->analyzeReport($ctxFam1Member, $reportIdFam1, null, null, null, true)) === 403, '7b. FAMILY_MEMBER nekas force_rerun (403)');
$assert($rbacDeny(fn () => $analysisService->rewriteReportEasyRead($ctxFam1Member, $reportIdFam1)) === 403, '7c. FAMILY_MEMBER nekas rewriteReportEasyRead (403)');

$glossary = FinancialGlossaryLoader::load();
$assert(count($glossary) === 21, '7d. config/financial_glossary.json laddar exakt 21 svenska begrepp');

$detailSvc = new AssetDetailService($pdo);
$detail = $detailSvc->getAssetDetail(1, 100);
$assert(isset($detail['reports']) && count($detail['reports']) === 2, '7e. AssetDetailService returnerar familjens rapporter (Q3 + Q2)');
$assert(isset($detail['latest_valuation']['neg_min']) && (float) $detail['latest_valuation']['neg_min'] === 700.0, '7f. AssetDetailService returnerar latest_valuation');
$assert(isset($detail['valuation_bands']) && count($detail['valuation_bands']) === 2, '7g. AssetDetailService returnerar kronologiska valuation_bands');
$assert(isset($detail['financial_glossary']) && count($detail['financial_glossary']) === 21, '7h. AssetDetailService inkluderar 21 ordlistetermer');

// Statisk tokenizer-kontroll för Response::ok(..., <int>) i public/api/reports/
$badOkCalls = [];
foreach (glob(dirname(__DIR__) . '/public/api/reports/*.php') ?: [] as $apiFile) {
    $code = (string) file_get_contents($apiFile);
    $tokens = token_get_all($code);
    $n = count($tokens);
    for ($i = 0; $i < $n - 3; $i++) {
        if (is_array($tokens[$i]) && $tokens[$i][1] === 'Response'
            && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_DOUBLE_COLON
            && is_array($tokens[$i + 2]) && $tokens[$i + 2][1] === 'ok') {
            $depth = 0;
            $argIdx = 0;
            for ($j = $i + 3; $j < $n; $j++) {
                $t = $tokens[$j];
                if ($t === '(') {
                    $depth++;
                } elseif ($t === ')') {
                    $depth--;
                    if ($depth === 0) break;
                } elseif ($t === ',' && $depth === 1) {
                    $argIdx++;
                } elseif ($depth === 1 && $argIdx === 1 && is_array($t) && $t[0] === T_LNUMBER) {
                    $badOkCalls[] = basename($apiFile) . ':' . $t[2];
                }
            }
        }
    }
}
$assert($badOkCalls === [], '7i. Inga API-filer i public/api/reports/ skickar int som 2:a arg i Response::ok()');

// 7j. UPLOAD_ERR_INI_SIZE fångas med HTTP 413 & FILE_TOO_LARGE
$iniErrStatus = 0;
$iniErrCode = '';
$iniErrMsg = '';
try {
    $ingestion->ingestUploadedFiles($ctxFam1Member, 100, 2026, 'Q4', [
        ['name' => 'stor_rapport.pdf', 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_INI_SIZE],
    ], false);
} catch (ReportIngestionException $e) {
    $iniErrStatus = $e->getHttpStatus();
    $iniErrCode = $e->getErrorCode();
    $iniErrMsg = $e->getMessage();
}
$assert(
    $iniErrStatus === 413 && $iniErrCode === 'FILE_TOO_LARGE' && str_contains($iniErrMsg, 'upload_max_filesize'),
    '7j. UPLOAD_ERR_INI_SIZE returnerar HTTP 413 / FILE_TOO_LARGE med upload_max_filesize'
);

// 7k. Statisk kontroll av upload.php (family_asset_id/asset_id + PAYLOAD_TOO_LARGE + UPLOAD_ERR_INI_SIZE)
$uploadPhp = (string) file_get_contents(dirname(__DIR__) . '/public/api/reports/upload.php');
$assert(
    str_contains($uploadPhp, "family_asset_id")
    && str_contains($uploadPhp, "asset_id")
    && str_contains($uploadPhp, "PAYLOAD_TOO_LARGE")
    && str_contains($uploadPhp, "UPLOAD_ERR_INI_SIZE"),
    '7k. upload.php stödjer family_asset_id/asset_id samt fångar PAYLOAD_TOO_LARGE & UPLOAD_ERR_INI_SIZE'
);

// 7l. Statisk kontroll av report-viewer.js (anropar apiUpload istället för apiFetch)
$rvJs = (string) file_get_contents(dirname(__DIR__) . '/public/assets/report-viewer.js');
$assert(
    str_contains($rvJs, "apiUpload('/api/reports/upload.php', fd)")
    && !str_contains($rvJs, "apiFetch('/api/reports/upload.php'"),
    '7l. report-viewer.js använder apiUpload för rapportuppladdning (aldrig apiFetch)'
);

// --- 8. Regression: Bevara siffertabeller/datum, result.Output (stort O) & PDO-reconnect efter AI ---
$denseMd = "# Finansiell rapport\n\nPeriod: 2026-07-01 2026-09-30\nPeriodens resultat 8 537 8 160 24 201 23 074\n";
$denseFile = $tmpUploads . '/evo_q1_dense.md';
file_put_contents($denseFile, $denseMd);

$denseUpload = $ingestion->ingestUploadedFiles($ctxFam1Admin, 100, 2026, 'Q1', [
    ['name' => 'evo_q1_dense.md', 'tmp_name' => $denseFile, 'size' => (int) filesize($denseFile), 'error' => UPLOAD_ERR_OK],
], false);
$q1ReportId = (int) $denseUpload['report_id'];

$freshPdoHolder = ['pdo' => null];
$capturedQ1 = [];
$dbSwapped = false;
$q1Transport = static function (string $endpoint, array $payload) use (&$capturedQ1, &$dbSwapped, &$freshPdoHolder, $mockSixSection, $pdo): array {
    $capturedQ1 = $payload;
    // Simulera att MySQL stängde anslutningen och en ny PDO öppnas av Database::reconnect()
    $dbSwapped = true;
    Database::reset();
    Database::setConnection($pdo);
    $freshPdoHolder['pdo'] = $pdo;

    $outputObj = $mockSixSection;
    $outputObj['6_teoretiska_varderingsscenarier'] = [
        'valuta' => 'SEK',
        'negativ_bedomning' => ['motiverad_aktiekurs_spann' => '750 - 900 SEK', 'motivering' => 'Lägre tillväxt.'],
        'neutral_bedomning' => ['motiverad_aktiekurs_spann' => '900 - 1200 SEK', 'motivering' => 'Basfall.'],
        'positiv_bedomning' => ['motiverad_aktiekurs_spann' => '1200 - 1450 SEK', 'motivering' => 'Stark expansion.'],
    ];

    return [
        'success'     => true,
        'billingCost' => '$0.340036',
        'result'      => ['Output' => $outputObj], // stort O, redan avkodat JSON-objekt
        'thread'      => [
            'posts' => [[
                'chatMessage' => [
                    '_debugInfo' => [
                        'tokensSent'      => 6000,
                        'tokensReceived'  => 2400,
                        'resolvedModelId' => 'claude-3-7-sonnet',
                    ],
                ],
            ]],
        ],
    ];
};

// Instansiera utan cachad PDO (precis som analyze.php / rewrite-easyread.php gör)
$q1Client = new MindStudioClient(null, $q1Transport);
$q1Analysis = new ReportAnalysisService(null, $q1Client);
$q1Res = $q1Analysis->analyzeReport($ctxFam1Admin, $q1ReportId);

$sentReportText = (string) ($capturedQ1['variables']['report_text'] ?? '');
$assert(
    str_contains($sentReportText, '2026-07-01 2026-09-30')
    && str_contains($sentReportText, 'Periodens resultat 8 537 8 160 24 201 23 074')
    && !str_contains($sentReportText, 'MASKERAT'),
    '8a. Tabellrader och ISO-datum i publik rapport skickas 100 % intakta till MindStudio'
);
$assert(
    $dbSwapped && (float) $q1Res['bands']['neg_min'] === 750.0 && $q1Res['cost_usd'] === '0.340036',
    '8b. result.Output (stort O, avkodat objekt) packas upp rent och sparas via ny PDO efter reset'
);
$q1SavedJson = (string) $pdo->query("SELECT ai_analysis_json FROM reports WHERE id = {$q1ReportId}")->fetchColumn();
$q1AiCost = (string) $pdo->query("SELECT cost_usd FROM ai_usage_logs WHERE workflow_type = 'QUARTERLY_REPORT' ORDER BY id DESC LIMIT 1")->fetchColumn();
$assert(
    str_contains($q1SavedJson, '1_sektor_och_bolagstyp') && $q1AiCost === '0.340036',
    '8c. Både reports och ai_usage_logs (cost_usd=0.340036) sparas efter simulerad PDO-reconnect'
);

// Kontrollera även result.Output som JSON-sträng
$decodedFromStr = $q1Analysis->decodeMindStudioAnalysisPayload([
    'Output' => json_encode($mockSixSection, JSON_UNESCAPED_UNICODE),
]);
$assert(
    isset($decodedFromStr['analysis']['1_sektor_och_bolagstyp']) && is_array($decodedFromStr['search_profile']),
    '8d. decodeMindStudioAnalysisPayload klarar result.Output som JSON-sträng inkl. search_profile'
);

// Kontrollera att privata flöden (default scrubPii = true) fortfarande maskerar person-/kontonummer
$privateCaptured = [];
$privMs = new MindStudioClient(null, static function (string $endpoint, array $payload) use (&$privateCaptured): array {
    $privateCaptured = $payload;
    return ['success' => true, 'result' => ['ok' => true], 'billingCost' => '$0.001'];
});
$privMs->runWorkflow(1, 1, 'default', 'categorize_batch', 'CATEGORIZE_BATCH', [
    'note' => 'Konto 9159-123.456-4 och 19850101-1234',
]);
$privNote = (string) ($privateCaptured['variables']['note'] ?? '');
$assert(
    !str_contains($privNote, '9159-123.456-4') && !str_contains($privNote, '19850101-1234'),
    '8e. Privata AI-flöden (default scrubPii=true) maskerar fortfarande konto- och personnummer'
);

// Städa bort ev. mindstudio_last_run.json skapad av testet
@unlink($tmpStorage . '/logs/mindstudio_last_run.json');
@unlink(MindStudioClient::lastRunLogPath());

echo "\n====================================\n";
echo "RESULTAT FAS 2.1b: {$passed} OK, {$failed} FEL\n";
echo "====================================\n";

exit($failed > 0 ? 1 : 0);
