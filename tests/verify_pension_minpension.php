<?php

declare(strict_types=1);

/**
 * Verifieringstest för minPension.se PDF-import, pensionsfonder med daglig kurssynk
 * och stackad uttagsprognos (Min Ekonomi v2.19.0).
 *
 * Kör med: php -d extension=pdo_sqlite tests/verify_pension_minpension.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Import\AiDocumentExtractor;
use MinEkonomi\Services\Import\BankImportService;
use MinEkonomi\Services\Import\UniversalImportGate;
use MinEkonomi\Services\Investments\PriceSyncService;
use MinEkonomi\Services\Pension\PensionOverviewService;
use MinEkonomi\Services\Pension\PensionPayoutProjectionService;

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

$tmpStorage = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'min_ekonomi_mp_' . bin2hex(random_bytes(5));
@mkdir($tmpStorage . '/logs', 0755, true);
@mkdir($tmpStorage . '/tmp_uploads', 0755, true);

register_shutdown_function(static function () use ($tmpStorage): void {
    if (!is_dir($tmpStorage)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpStorage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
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
    'market_data' => [
        'enable_yahoo_fallback' => true,
        'enable_ft_fallback'    => true,
    ],
]);

/**
 * Skapar en minimal giltig text-PDF med ASCII/Latin1-rader för testning av PdfTextExtractor -> MinPensionPdfParser.
 *
 * @param list<string> $lines
 */
function buildSyntheticPdf(array $lines, string $path): void
{
    $toWinAnsiOctal = static function (string $utf8): string {
        $latin = mb_convert_encoding($utf8, 'ISO-8859-1', 'UTF-8');
        $out = '';
        $len = strlen($latin);
        for ($i = 0; $i < $len; $i++) {
            $ch = $latin[$i];
            $ord = ord($ch);
            if ($ch === '(' || $ch === ')' || $ch === '\\') {
                $out .= '\\' . $ch;
            } elseif ($ord >= 128) {
                $out .= sprintf('\\%03o', $ord);
            } else {
                $out .= $ch;
            }
        }
        return $out;
    };

    $stream = "BT\n/F1 10 Tf\n1 0 0 1 40 780 Tm\n14 TL\n";
    foreach ($lines as $i => $line) {
        $encoded = $toWinAnsiOctal($line);
        $stream .= ($i === 0 ? "({$encoded}) Tj\n" : "T* ({$encoded}) Tj\n");
    }
    $stream .= "ET\n";

    $objs = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>",
        4 => "<< /Length " . strlen($stream) . " >>\nstream\n{$stream}endstream",
        5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objs as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objs); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";
    file_put_contents($path, $pdf);
}

echo "=== 1. AiDocumentExtractor PENSION_SNAPSHOT sanitisering & bcmath-verifiering ===\n";

$publicAccountsRaw = [
    [
        'institution'                  => 'Pensionsmyndigheten',
        'product_name'                 => 'Inkomstpension',
        'account_identifier'           => 'MINPENSION:INKOMSTPENSION',
        'pension_category'             => 'PUBLIC',
        'pension_subtype'              => 'INCOME_PENSION',
        'capital_sek'                  => '1500000.00',
        'value_date'                   => '2026-12-30',
        'agreed_payout_duration_type'  => 'LIFETIME',
        'funds'                        => [],
    ],
    [
        'institution'                  => 'Pensionsmyndigheten',
        'product_name'                 => 'Premiepension',
        'account_identifier'           => 'MINPENSION:PREMIEPENSION',
        'pension_category'             => 'PUBLIC',
        'pension_subtype'              => 'PREMIUM_PENSION',
        'capital_sek'                  => '450000.00',
        'value_date'                   => '2026-12-30',
        'agreed_payout_duration_type'  => 'LIFETIME',
        'funds'                        => [
            ['fund_name' => 'AP7 Såfa Testfond', 'value_sek' => '450000.00', 'units' => '1000.000000', 'nav_price' => '450.000000', 'value_date' => '2026-12-30'],
        ],
    ],
];

$pubSanitized = AiDocumentExtractor::sanitizePensionAccounts($publicAccountsRaw, '2026-12-30', 'PUBLIC');
$pubCheck = AiDocumentExtractor::verifyPensionSnapshot($pubSanitized, '1950000.00');
$assert(($pubCheck['status'] ?? '') === 'VERIFIED', 'Allmän pension: bcmath verifierar fondsumma och dokumentsumma');
$assert(count($pubSanitized) === 2, 'Separerar Inkomstpension och Premiepension (2 konton)');
$assert(($pubSanitized[0]['account_identifier'] ?? '') === 'MINPENSION:INKOMSTPENSION' && ($pubSanitized[0]['capital_sek'] ?? '') === '1500000.00', 'Inkomstpension har rätt nyckel & kapital');
$assert(($pubSanitized[1]['account_identifier'] ?? '') === 'MINPENSION:PREMIEPENSION' && count($pubSanitized[1]['funds'] ?? []) === 1, 'Premiepension extraherar fondtabell');
$assert(($pubSanitized[1]['funds'][0]['units'] ?? '') === '1000.000000' && ($pubSanitized[1]['funds'][0]['nav_price'] ?? '') === '450.000000', 'Premiepension fond har exakta andelar & kurs');

$occAccountsRaw = [
    [
        'institution'                  => 'Alecta',
        'product_name'                 => 'ITP2 Ålderspension',
        'account_identifier'           => 'ALECTA-TEST-001',
        'pension_category'             => 'OCCUPATIONAL',
        'pension_subtype'              => 'DEFINED_BENEFIT',
        'capital_sek'                  => '800000.00',
        'value_date'                   => '2026-12-30',
        'agreed_payout_start_month'    => '2028, juni',
        'agreed_payout_duration_type'  => 'LIFETIME',
        'earned_monthly_pension_sek'   => '4974.00',
        'funds'                        => [],
    ],
    [
        'institution'                  => 'Handelsbanken Liv',
        'product_name'                 => 'ITP Hållbar Pension',
        'account_identifier'           => 'SHB-TEST-002',
        'pension_category'             => 'OCCUPATIONAL',
        'pension_subtype'              => 'TRADITIONAL',
        'capital_sek'                  => '960000.00',
        'value_date'                   => '2026-12-30',
        'agreed_payout_start_month'    => '2028-07',
        'agreed_payout_duration_type'  => 'FIXED_YEARS',
        'agreed_payout_duration_years' => 5,
        'funds'                        => [],
    ],
    [
        'institution'                  => 'SEB',
        'product_name'                 => 'Avtalspension ITPK',
        'account_identifier'           => 'SEB-TEST-003',
        'pension_category'             => 'OCCUPATIONAL',
        'pension_subtype'              => 'FUND',
        'capital_sek'                  => '300000.00',
        'value_date'                   => '2026-12-30',
        'funds'                        => [
            ['fund_name' => 'SEB Global Index Test', 'value_sek' => '300000.00', 'units' => '2000.000000', 'nav_price' => '150.000000', 'value_date' => '2026-12-30'],
        ],
    ],
    [
        'institution'                  => 'Avanza',
        'product_name'                 => 'Tjänstepension Avanza',
        'account_identifier'           => '999888777',
        'pension_category'             => 'OCCUPATIONAL',
        'pension_subtype'              => 'DEPOT',
        'capital_sek'                  => '120000.00',
        'value_date'                   => '2026-12-30',
        'funds'                        => [],
    ],
];

$occSanitized = AiDocumentExtractor::sanitizePensionAccounts($occAccountsRaw, '2026-12-30', 'OCCUPATIONAL');
$occCheck = AiDocumentExtractor::verifyPensionSnapshot($occSanitized, '2180000.00');
$assert(($occCheck['status'] ?? '') === 'VERIFIED', 'Tjänstepension: bcmath verifierar samtliga 4 försäkringar och fondsumma');
$assert(($occSanitized[0]['agreed_payout_start_month'] ?? '') === '2028-06' && ($occSanitized[0]['earned_monthly_pension_sek'] ?? '') === '4974.00', 'Alecta ITP2 uttagsstart 2028-06 & 4 974 kr/mån');
$assert(($occSanitized[1]['agreed_payout_duration_type'] ?? '') === 'FIXED_YEARS' && ($occSanitized[1]['agreed_payout_duration_years'] ?? 0) === 5, 'Handelsbanken Liv 5 år fast uttag');
$occText = "Intjänat - minPension\nTjänstepension";
$publicText = "Intjänat - minPension\nAllmän pension";

// Setup SQLite in-memory database
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
Database::setConnection($pdo);

$pdo->exec("
CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE, currency TEXT NOT NULL DEFAULT 'SEK', is_active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, display_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1, is_system_admin INTEGER NOT NULL DEFAULT 0);
CREATE TABLE family_memberships (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'FAMILY_MEMBER', is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(family_id, user_id));
CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_category TEXT NOT NULL,
    owner_user_id INTEGER NULL, institution TEXT NOT NULL, display_name TEXT NOT NULL,
    account_number_enc TEXT NULL, account_number_bidx TEXT NULL, account_number_masked TEXT NULL,
    currency TEXT NOT NULL DEFAULT 'SEK', opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
    opening_balance_date TEXT NULL, credit_limit_sek TEXT NULL, interest_rate_pct TEXT NULL,
    include_in_net_worth INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1,
    archived_at TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE account_access_grants (
    id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
    granted_to_user_id INTEGER NOT NULL, granted_by_user_id INTEGER NOT NULL,
    access_level TEXT NOT NULL DEFAULT 'READ_ONLY', created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, account_id, granted_to_user_id)
);
CREATE TABLE pension_account_plans (
    account_id INTEGER PRIMARY KEY, family_id INTEGER NOT NULL,
    pension_category TEXT NOT NULL DEFAULT 'OCCUPATIONAL',
    pension_subtype TEXT NOT NULL DEFAULT 'FUND',
    expected_annual_return_pct TEXT NOT NULL DEFAULT '2.10',
    payout_start_month TEXT NULL,
    payout_duration_type TEXT NOT NULL DEFAULT 'LIFETIME',
    payout_duration_years INTEGER NULL,
    divisor_override TEXT NULL,
    fixed_monthly_payout_sek TEXT NULL,
    is_tax_free_payout INTEGER NOT NULL DEFAULT 0,
    contribution_mode TEXT NOT NULL DEFAULT 'NONE',
    contribution_monthly_sek TEXT NULL,
    contribution_salary_pct TEXT NULL,
    contribution_end_month TEXT NULL,
    target_monthly_pension_sek TEXT NULL,
    payout_schedule_json TEXT NULL,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE pension_user_profiles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    birth_month TEXT NULL,
    monthly_gross_salary_sek TEXT NULL,
    work_end_month TEXT NULL,
    ibb_sek TEXT NOT NULL DEFAULT '86600.00',
    estimated_tax_rate_pct TEXT NULL,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, user_id)
);
CREATE TABLE account_import_aliases (
    id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
    source_name TEXT NOT NULL, alias_bidx TEXT NOT NULL, alias_label_masked TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, source_name, alias_bidx)
);
CREATE TABLE ignored_external_accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, institution TEXT NOT NULL,
    account_number_bidx TEXT NOT NULL, label_masked TEXT NOT NULL, reason TEXT NULL,
    created_by_user_id INTEGER NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(family_id, account_number_bidx)
);
CREATE TABLE import_profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, source_name TEXT NOT NULL, file_kind TEXT NOT NULL, target_domain TEXT NOT NULL, format_fingerprint TEXT NOT NULL, profile_json TEXT NOT NULL, default_account_id INTEGER NULL, is_verified INTEGER NOT NULL DEFAULT 0, created_by_user_id INTEGER NULL, last_used_at TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE import_batches (
    id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NULL,
    import_profile_id INTEGER NULL, source_type TEXT NOT NULL, original_filename TEXT NOT NULL,
    file_hash_sha256 TEXT NULL, status TEXT NOT NULL DEFAULT 'STAGING',
    total_rows INTEGER NOT NULL DEFAULT 0, inserted_new INTEGER NOT NULL DEFAULT 0,
    skipped_duplicates INTEGER NOT NULL DEFAULT 0, skipped_ignored_accounts INTEGER NOT NULL DEFAULT 0,
    quarantined_rows INTEGER NOT NULL DEFAULT 0, summary_json TEXT NULL,
    uploaded_by_user_id INTEGER NOT NULL, committed_at TEXT NULL, rolled_back_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE import_staging_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL UNIQUE, family_id INTEGER NOT NULL,
    created_by_user_id INTEGER NOT NULL, original_filename_clean TEXT NOT NULL,
    file_kind TEXT NOT NULL DEFAULT 'CSV', matched_profile_id INTEGER NULL, proposed_profile_json TEXT NOT NULL,
    payload_enc TEXT NOT NULL, source_document_enc TEXT NULL, gate_reasons_json TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'AWAITING_CONFIRMATION', expires_at TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE ai_usage_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NULL,
    workflow_type TEXT NOT NULL, model_name TEXT NULL, model_mode TEXT NULL,
    tokens_in INTEGER NOT NULL DEFAULT 0, tokens_out INTEGER NOT NULL DEFAULT 0,
    cost_usd TEXT NOT NULL, cost_sek TEXT NOT NULL, fx_usd_sek TEXT NOT NULL,
    latency_ms INTEGER NULL, status TEXT NOT NULL DEFAULT 'SUCCESS',
    error_code TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE import_staging_rows (
    id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, import_batch_id INTEGER NOT NULL,
    row_index INTEGER NOT NULL, row_type TEXT NOT NULL DEFAULT 'BANK_TX', status TEXT NOT NULL DEFAULT 'READY',
    parsed_json TEXT NULL, raw_row_json TEXT NULL, confidence_pct INTEGER NULL, error_message TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE bank_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, booking_date TEXT NOT NULL, amount_sek TEXT NOT NULL DEFAULT '0.00', review_status TEXT NOT NULL DEFAULT 'VERIFIED');
CREATE TABLE account_balance_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
    snapshot_date TEXT NOT NULL, balance_sek TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'MANUAL',
    import_batch_id INTEGER NULL, note TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE reconciliation_checkpoints (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, checkpoint_date TEXT NOT NULL, expected_balance_sek TEXT NOT NULL, actual_balance_sek TEXT NOT NULL, difference_sek TEXT NOT NULL DEFAULT '0.00', status TEXT NOT NULL DEFAULT 'MATCHED', note TEXT NULL, created_by_user_id INTEGER NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE global_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, isin TEXT NULL UNIQUE, ticker TEXT NULL, yahoo_symbol TEXT NULL, ft_symbol TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'STOCK', currency TEXT NOT NULL DEFAULT 'SEK', exchange TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE daily_prices (id INTEGER PRIMARY KEY AUTOINCREMENT, global_asset_id INTEGER NOT NULL, price_date TEXT NOT NULL, close_price TEXT NOT NULL, currency TEXT NOT NULL DEFAULT 'SEK', source TEXT NOT NULL DEFAULT 'YAHOO', rsi_14 TEXT NULL, change_1v_pct TEXT NULL, change_1m_pct TEXT NULL, fetched_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(global_asset_id, price_date));
CREATE TABLE fx_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, base_currency TEXT NOT NULL, quote_currency TEXT NOT NULL DEFAULT 'SEK', rate_date TEXT NOT NULL, rate TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'RIKSBANK_OR_YAHOO', UNIQUE(base_currency, quote_currency, rate_date));
CREATE TABLE sectors (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, name TEXT NOT NULL, description TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1, sort_order INTEGER NOT NULL DEFAULT 0);
CREATE TABLE family_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, global_asset_id INTEGER NULL, parent_asset_id INTEGER NULL, underlying_asset_id INTEGER NULL, exposure_direction TEXT NULL, isin TEXT NULL, ticker TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'STOCK', sector_id INTEGER NULL, currency TEXT NOT NULL DEFAULT 'SEK', market_mic TEXT NULL, country TEXT NULL, price_symbol TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'ACTIVE', created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE investment_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, import_batch_id INTEGER NULL, family_asset_id INTEGER NULL, transaction_date TEXT NOT NULL, settlement_date TEXT NULL, broker_type_raw TEXT NOT NULL, canonical_behavior_code TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0.000000', price_native TEXT NULL, amount_native TEXT NULL, amount_sek TEXT NOT NULL DEFAULT '0.00', fee_sek TEXT NOT NULL DEFAULT '0.00', tax_sek TEXT NOT NULL DEFAULT '0.00', fx_rate TEXT NOT NULL DEFAULT '1.000000', currency TEXT NOT NULL DEFAULT 'SEK', intra_day_seq INTEGER NOT NULL DEFAULT 1, row_hash TEXT NOT NULL, is_quarantined INTEGER NOT NULL DEFAULT 0, quarantine_reason TEXT NULL, raw_row_json TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, row_hash));
CREATE TABLE position_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, family_asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0.000000', avg_cost_sek TEXT NOT NULL DEFAULT '0.000000', market_price_native TEXT NOT NULL DEFAULT '0.000000', fx_rate TEXT NOT NULL DEFAULT '1.000000', market_value_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00', import_batch_id INTEGER NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, account_id, family_asset_id, snapshot_date));
CREATE TABLE investment_performance_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NULL, snapshot_date TEXT NOT NULL, total_market_value_sek TEXT NOT NULL DEFAULT '0.00', total_cost_basis_sek TEXT NOT NULL DEFAULT '0.00', net_deposits_sek TEXT NOT NULL DEFAULT '0.00', realized_pnl_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00', dividends_sek TEXT NOT NULL DEFAULT '0.00', fees_sek TEXT NOT NULL DEFAULT '0.00', taxes_sek TEXT NOT NULL DEFAULT '0.00', twr_index TEXT NOT NULL DEFAULT '100.000000', created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE column_header_aliases (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, scope_key TEXT NOT NULL UNIQUE, source_profile TEXT NOT NULL, source_header TEXT NOT NULL, canonical_field TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
");

$pdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'Familj Test', 'fam-test')");
$pdo->exec("INSERT INTO users (id, email, display_name, is_active) VALUES (1, 'owner@test.se', 'Ägare Admin', 1), (2, 'viewer@test.se', 'Fullmakt Medlem', 1)");
$pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1), (1, 2, 'FAMILY_MEMBER', 1)");

$ctxOwner = new TenantContext(1, 'owner@test.se', 'Ägare Admin', false, 1, 'Familj Test', 'FAMILY_ADMIN', 120, 'csrf-1');
$ctxViewer = new TenantContext(2, 'viewer@test.se', 'Fullmakt Medlem', false, 1, 'Familj Test', 'FAMILY_MEMBER', 120, 'csrf-2');

echo "\n=== 2. UniversalImportGate Dokumentmall-pipeline -> Staging -> Commit -> Idempotens -> Rollback ===\n";
$pdfPath = $tmpStorage . '/tmp_uploads/minpension_occ_test.pdf';
buildSyntheticPdf(explode("\n", $occText), $pdfPath);

$mockAiPension = new MindStudioClient($pdo, static function (string $path, array $payload) use ($occAccountsRaw, $publicAccountsRaw): array {
    $fname = (string) ($payload['variables']['filename_clean'] ?? '');
    $isPub = str_contains(strtolower($fname), 'pub');
    $accts = $isPub ? $publicAccountsRaw : $occAccountsRaw;
    $cat = $isPub ? 'PUBLIC' : 'OCCUPATIONAL';
    $total = $isPub ? '1950000.00' : '2180000.00';
    return [
        'success'     => true,
        'model'       => 'test-model',
        'billingCost' => '$0.002000',
        'usage'       => ['tokensIn' => 1000, 'tokensOut' => 400],
        'result'      => [
            'document_template_result' => [
                'source_name'        => 'minPension',
                'target_domain'      => 'PENSION_SNAPSHOT',
                'pension_category'   => $cat,
                'document_total_sek' => $total,
                'confidence_pct'     => 96,
                'blueprint'          => [
                    'template_name'    => 'minPension — ' . $cat,
                    'source_name'      => 'minPension',
                    'target_domain'    => 'PENSION_SNAPSHOT',
                    'extraction_rules' => ["Använd Intjänat kapital."],
                    'ignore_rules'     => ['Ignorera sidfötter.'],
                ],
                'pension_accounts'   => $accts,
            ],
        ],
    ];
});

$gate = new UniversalImportGate($pdo, null, $mockAiPension);
$uploadRes = $gate->processUpload($ctxOwner, $pdfPath, 'minpension_tjanstepension.pdf');
$assert(!is_file($pdfPath), 'Uppladdad PDF raderades omedelbart efter extraktion');
$assert(($uploadRes['extraction_mode'] ?? '') === 'AI_DOCUMENT' && ($uploadRes['target_domain'] ?? '') === 'PENSION_SNAPSHOT', 'UniversalImportGate routade till generell AI_DOCUMENT PENSION_SNAPSHOT-pipeline');
$assert(($uploadRes['balance_check']['status'] ?? '') === 'VERIFIED', 'bcmath-kontroll verifierade pensionsöversikten');
$assert(count($uploadRes['unknown_accounts'] ?? []) === 4, '4 nya okända pensionskonton listades i Steg B');

$decisions = [];
foreach ($uploadRes['unknown_accounts'] as $ua) {
    $isAvanza = stripos((string) ($ua['suggested_institution'] ?? ''), 'Avanza') !== false
        || stripos((string) ($ua['suggested_display_name'] ?? ''), 'Avanza') !== false;
    $decisions[$ua['account_key']] = [
        'action'           => $isAvanza ? 'IGNORE_PERMANENT' : 'CREATE_NEW',
        'account_key'      => $ua['account_key'],
        'bidx'             => $ua['bidx'],
        'label_masked'     => $ua['label_masked'],
        'display_name'     => $ua['suggested_display_name'],
        'institution'      => $ua['suggested_institution'],
        'account_category' => 'PENSION',
        'owner_user_id'    => 1,
        'reason'           => 'Importeras via Avanza CSV',
    ];
}

$receipt1 = $gate->confirmStagingSession($ctxOwner, (string) $uploadRes['staging_token'], [
    'account_decisions' => $decisions,
]);
$assert(($receipt1['source_type'] ?? '') === 'PENSION_SNAPSHOT', 'Batch source_type är PENSION_SNAPSHOT');
$assert((int) ($receipt1['skipped_ignored_accounts'] ?? 0) === 1, 'Ignorerat Avanza-konto hoppades över');
$assert((int) ($receipt1['balance_snapshots_saved'] ?? 0) === 2, '2 saldosnapshots sparades (Alecta + Handelsbanken)');
$assert((int) ($receipt1['position_snapshots_saved'] ?? 0) === 1, '1 fondpositionssnapshots sparades (SEB)');
$assert((int) ($receipt1['plans_created'] ?? 0) === 3, '3 pension_account_plans förifylldes');

$minpPriceCnt = (int) $pdo->query("SELECT COUNT(*) FROM daily_prices WHERE source = 'MINPENSION_SNAPSHOT'")->fetchColumn();
$assert($minpPriceCnt === 1, 'Fondkurs sparades i daily_prices med source = MINPENSION_SNAPSHOT');

// Ändra manuellt Alecta-planen och återimportera samma PDF — verifiera att planen inte skrivs över!
$alectaAccId = (int) $pdo->query("SELECT id FROM accounts WHERE institution = 'Alecta' LIMIT 1")->fetchColumn();
$projSvc = new PensionPayoutProjectionService($pdo);
$projSvc->saveAccountPlan($ctxOwner, $alectaAccId, [
    'pension_category'           => 'OCCUPATIONAL',
    'pension_subtype'            => 'DEFINED_BENEFIT',
    'expected_annual_return_pct' => '3.50',
    'payout_start_month'         => '2029-01',
    'payout_duration_type'       => 'LIFETIME',
    'fixed_monthly_payout_sek'   => '5500.00',
]);

$pdfPath2 = $tmpStorage . '/tmp_uploads/minpension_occ_test2.pdf';
buildSyntheticPdf(explode("\n", $occText), $pdfPath2);
$uploadRes2 = $gate->processUpload($ctxOwner, $pdfPath2, 'minpension_tjanstepension_v2.pdf');
$assert(count($uploadRes2['unknown_accounts'] ?? []) === 0, 'Upprepad import matchar befintliga konton & ignorerade automatiskt');
$receipt2 = $gate->confirmStagingSession($ctxOwner, (string) $uploadRes2['staging_token'], []);
$assert((int) ($receipt2['plans_created'] ?? -1) === 0, 'Upprepad import skapar/skriver inte över befintliga planer');
$assert((int) ($receipt2['skipped_duplicates'] ?? 0) === 3, 'Idempotent upprepad import hoppar över dubbletter (2 saldosnapshots + 1 fondsnapshot)');

$planAfter = $pdo->query("SELECT payout_start_month, fixed_monthly_payout_sek FROM pension_account_plans WHERE account_id = {$alectaAccId}")->fetch();
$assert(($planAfter['payout_start_month'] ?? '') === '2029-01' && DecimalMath::compare((string) $planAfter['fixed_monthly_payout_sek'], '5500.00', 2) === 0, 'Manuell uttagsplan bevarades efter återimport');

// Testa rollback av batch 1 (PENSION_SNAPSHOT ska radera både account_balance_snapshots & position_snapshots)
$bankSvc = new BankImportService($pdo);
$rbRes = $bankSvc->rollbackBatch($ctxOwner, (int) $receipt1['batch_id']);
$assert(($rbRes['status'] ?? '') === 'ROLLED_BACK', 'Rollback av PENSION_SNAPSHOT lyckades');
$assert((int) ($rbRes['deleted_balance_snapshots'] ?? 0) === 2 && (int) ($rbRes['deleted_position_snapshots'] ?? 0) === 1, 'Rollback raderade både saldo- och positionssnapshots (bal=' . ($rbRes['deleted_balance_snapshots'] ?? 'null') . ', pos=' . ($rbRes['deleted_position_snapshots'] ?? 'null') . ')');

// Importera igen för prognostester
$pdfPath3 = $tmpStorage . '/tmp_uploads/minpension_occ_test3.pdf';
buildSyntheticPdf(explode("\n", $occText), $pdfPath3);
$u3 = $gate->processUpload($ctxOwner, $pdfPath3, 'occ_final.pdf');
$gate->confirmStagingSession($ctxOwner, (string) $u3['staging_token'], []);

// Lägg även till Allmän & Privat pension för komplett stackad prognos
$pdfPub = $tmpStorage . '/tmp_uploads/minpension_pub.pdf';
buildSyntheticPdf(explode("\n", $publicText), $pdfPub);
$uPub = $gate->processUpload($ctxOwner, $pdfPub, 'pub.pdf');
$pubDecs = [];
foreach ($uPub['unknown_accounts'] as $ua) {
    $pubDecs[$ua['account_key']] = [
        'action' => 'CREATE_NEW', 'account_key' => $ua['account_key'], 'bidx' => $ua['bidx'],
        'label_masked' => $ua['label_masked'], 'display_name' => $ua['suggested_display_name'],
        'institution' => $ua['suggested_institution'], 'account_category' => 'PENSION', 'owner_user_id' => 1,
    ];
}
$gate->confirmStagingSession($ctxOwner, (string) $uPub['staging_token'], ['account_decisions' => $pubDecs]);

// Sätt uttagsstart 2028-06 på Inkomstpension (LIFETIME)
$incAccId = (int) $pdo->query("SELECT id FROM accounts WHERE display_name LIKE '%Inkomstpension%' LIMIT 1")->fetchColumn();
$projSvc->saveAccountPlan($ctxOwner, $incAccId, [
    'pension_category'           => 'PUBLIC',
    'pension_subtype'            => 'INCOME_PENSION',
    'expected_annual_return_pct' => '1.60',
    'payout_start_month'         => '2028-06',
    'payout_duration_type'       => 'LIFETIME',
    'divisor_override'           => '15.00',
]);

echo "\n=== 3. PensionPayoutProjectionService & RBAC-isolering ===\n";
$proj = $projSvc->getProjection(1, 1, 2028, 2036, null, '2026-12');
$byYm = [];
foreach ($proj['monthly_series'] as $ms) {
    $byYm[$ms['ym']] = $ms;
}
$assert(DecimalMath::compare($byYm['2028-05']['public_sek'], '0.00', 2) === 0, 'Före start (2028-05): 0 kr Allmän pension');
$assert(DecimalMath::compare($byYm['2028-06']['public_sek'], '8000.00', 2) > 0, 'Fr.o.m. 2028-06: Inkomstpension (LIFETIME, delningstal 15) betalas ut');
$assert(DecimalMath::compare($byYm['2035-12']['public_sek'], $byYm['2028-06']['public_sek'], 2) > 0, 'LIFETIME (1,60 %) fortsätter och räknas upp månadsvis under uttagsfasen');

// Handelsbanken (FIXED_YEARS = 5 år från 2028-07 -> sista månad 2033-06, därefter 0 kr)
$shbInPlan = array_values(array_filter($proj['accounts_plan'], static fn ($x) => str_contains((string) $x['institution'], 'Handelsbanken')))[0] ?? null;
$assert($shbInPlan !== null && ($shbInPlan['payout_end_month'] ?? '') === '2033-06', 'Handelsbanken 5 år slutar exakt 2033-06');
$assert(DecimalMath::compare($byYm['2033-06']['occupational_sek'], $byYm['2033-07']['occupational_sek'], 2) > 0, 'Tjänstepension sjunker exakt när 5-årigt uttag tar slut i 2033-07');

// Alecta (DEFINED_BENEFIT = 5 500 kr/mån bas, 3,50 % uppräkning från 2026-12)
$assert(DecimalMath::compare($byYm['2033-07']['occupational_sek'], '5500.00', 2) > 0, 'Efter 5-årsuttaget återstår uppräknad Alecta ITP2 (> 5 500 kr/mån vid 3,50 %)');

// RBAC: fullmaktsinnehavare får läsa men INTE ändra uttagsplan
$vis = new AccountVisibilityService($pdo);
$vis->grantAccess(1, 1, $alectaAccId, 2, 'FAMILY_ADMIN');
$viewerProj = $projSvc->getProjection(1, 2, 2028, 2030, null, '2026-12');
$assert(count($viewerProj['accounts_plan']) === 0, 'Strikt egen-användar-isolering: fullmaktsinnehavare ser 0 egna pensionskonton i Uttagsprognos');
$assertThrowsCode(static function () use ($projSvc, $ctxViewer, $alectaAccId): void {
    $projSvc->saveAccountPlan($ctxViewer, $alectaAccId, [
        'pension_category' => 'OCCUPATIONAL', 'pension_subtype' => 'DEFINED_BENEFIT',
        'expected_annual_return_pct' => '1.00', 'payout_start_month' => '2030-01',
        'payout_duration_type' => 'LIFETIME', 'fixed_monthly_payout_sek' => '1000.00',
    ]);
}, 403, 'Fullmaktsinnehavare får 403 vid försök att ändra uttagsplan');

echo "\n=== 4. PriceSyncService: Daglig kurssynk för pensionsfonder (aldrig 0.00) ===\n";
$sebFundId = (int) $pdo->query("SELECT id FROM global_assets WHERE name = 'SEB Global Index Test' LIMIT 1")->fetchColumn();
$pdo->exec("UPDATE global_assets SET isin = 'SE0001234567' WHERE id = {$sebFundId}");

// 4a. Lyckad FT NAV-hämtning
$syncOk = new PriceSyncService($pdo, static function (string $url): ?string {
    if (str_contains($url, 'SE0001234567')) {
        return '<span>Price (SEK)</span><span class="mod-ui-data-list__value">162.50</span>';
    }
    return null;
});
$resOk = $syncOk->syncAll(true, '2026-12-31');
$priceAfterOk = (string) $pdo->query("SELECT close_price FROM daily_prices WHERE global_asset_id = {$sebFundId} AND price_date = '2026-12-31'")->fetchColumn();
$assert(DecimalMath::compare($priceAfterOk, '162.500000', 6) === 0, 'PriceSyncService hämtade FT NAV (162,50 kr) för pensionsfond med ISIN');

// 4b. Misslyckad hämtning ska aldrig skriva 0.00 (behåll senaste kända kurs)
$syncFail = new PriceSyncService($pdo, static fn (string $url): ?string => null);
$syncFail->syncAll(true, '2027-01-02');
$priceAfterFail = (string) $pdo->query("SELECT close_price FROM daily_prices WHERE global_asset_id = {$sebFundId} AND price_date = '2027-01-02'")->fetchColumn();
$assert(DecimalMath::compare($priceAfterFail, '162.500000', 6) === 0, 'PriceSyncService skrev aldrig 0.00 vid misslyckad hämtning utan behöll senaste kända kurs');

// 4c. Fond utan ISIN ska behålla MINPENSION_SNAPSHOT oförändrad
$ap7Id = (int) $pdo->query("SELECT id FROM global_assets WHERE name = 'AP7 Såfa Testfond' LIMIT 1")->fetchColumn();
$syncFail->syncAll(true, '2027-01-03');
$ap7Price = (string) $pdo->query("SELECT close_price FROM daily_prices WHERE global_asset_id = {$ap7Id} ORDER BY price_date DESC LIMIT 1")->fetchColumn();
$assert(DecimalMath::compare($ap7Price, '450.000000', 6) === 0, 'Fond utan ISIN behåller MINPENSION_SNAPSHOT-kurs (450,00 kr)');

// 4d. PensionOverviewService ska sätta unrealized_pnl_sek = null för rena minPension fond-snapshots (cost_basis == 0)
$ov = (new PensionOverviewService($pdo))->getOverview(1, 1);
$sebOv = array_values(array_filter($ov['accounts'], static fn ($a) => str_contains((string) $a['institution'], 'SEB')))[0] ?? null;
$assert($sebOv !== null && $sebOv['unrealized_pnl_sek'] === null, 'PensionOverviewService sätter unrealized_pnl_sek=null när GAV saknas (cost_basis=0)');

echo "\n=== 5. PensionOverviewService: tidsspannsfiltrering & allocation_by_category ===\n";
// Lägg till ett PUBLIC-, ett PRIVATE- och ett okategoriserat (utan pension_account_plans) konto för ägare 1
$pdo->exec("INSERT INTO accounts (family_id, account_category, owner_user_id, institution, display_name, account_number_masked, opening_balance_sek, opening_balance_date, include_in_net_worth, is_active) VALUES (1, 'PENSION', 1, 'Pensionsmyndigheten', 'Inkomstpension Test', '****-1', '100000.00', '2025-06-01', 1, 1)");
$pubAccId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO pension_account_plans (account_id, family_id, pension_category, pension_subtype, expected_annual_return_pct, payout_start_month, payout_duration_type) VALUES ({$pubAccId}, 1, 'PUBLIC', 'INCOME_PENSION', '2.10', '2030-01', 'LIFETIME')");

$pdo->exec("INSERT INTO accounts (family_id, account_category, owner_user_id, institution, display_name, account_number_masked, opening_balance_sek, opening_balance_date, include_in_net_worth, is_active) VALUES (1, 'PENSION', 1, 'Nordnet', 'Privat IPS Test', '****-2', '50000.00', '2025-06-01', 1, 1)");
$prvAccId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO pension_account_plans (account_id, family_id, pension_category, pension_subtype, expected_annual_return_pct, payout_start_month, payout_duration_type) VALUES ({$prvAccId}, 1, 'PRIVATE', 'DEPOT', '4.00', '2032-01', 'LIFETIME')");

$pdo->exec("INSERT INTO accounts (family_id, account_category, owner_user_id, institution, display_name, account_number_masked, opening_balance_sek, opening_balance_date, include_in_net_worth, is_active) VALUES (1, 'PENSION', 1, 'Manuell Bank', 'Okategoriserat Test', '****-3', '25000.00', '2026-01-15', 1, 1)");
$unclAccId = (int) $pdo->lastInsertId();

// Historiska snapshots över > 1 år
$pdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source) VALUES
    (1, {$pubAccId}, '2025-06-01', '100000.00', 'MANUAL'),
    (1, {$pubAccId}, '2026-01-15', '120000.00', 'MANUAL'),
    (1, {$pubAccId}, '2026-12-05', '140000.00', 'MANUAL'),
    (1, {$pubAccId}, '2026-12-30', '150000.00', 'MANUAL'),
    (1, {$prvAccId}, '2025-06-01', '50000.00', 'MANUAL'),
    (1, {$prvAccId}, '2026-12-30', '60000.00', 'MANUAL'),
    (1, {$unclAccId}, '2026-01-15', '25000.00', 'MANUAL'),
    (1, {$unclAccId}, '2026-12-30', '25000.00', 'MANUAL')");

$ovSvc = new PensionOverviewService($pdo);

// 5a. ALL + allocation_by_category matchar total_pension_sek exakt
$ovAll = $ovSvc->getOverview(1, 1, null, null, 'ALL');
$hsAll = $ovAll['history_series'];
$assert($hsAll['available_min_date'] === '2025-06-01', 'ALL: available_min_date är 2025-06-01');
$assert($hsAll['period_change_sek'] !== null && $hsAll['period_change_pct'] !== null, 'ALL: period_change_sek och period_change_pct beräknas i DecimalMath');

$catSum = '0.00';
$catKeys = [];
foreach ($ovAll['allocation_by_category'] as $catRow) {
    $catKeys[] = (string) $catRow['key'];
    $catSum = DecimalMath::add($catSum, (string) $catRow['amount_sek'], 2);
}
$assert(
    in_array('PUBLIC', $catKeys, true)
        && in_array('OCCUPATIONAL', $catKeys, true)
        && in_array('PRIVATE', $catKeys, true)
        && in_array('UNCLASSIFIED', $catKeys, true),
    'allocation_by_category innehåller PUBLIC, OCCUPATIONAL, PRIVATE och UNCLASSIFIED'
);
$assert(
    DecimalMath::compare($catSum, (string) $ovAll['kpis']['total_pension_sek'], 2) === 0,
    'Summan av allocation_by_category matchar total_pension_sek exakt (' . $catSum . ')'
);

// 5b. 1M och YTD filtrerar korrekt
$ov1M = $ovSvc->getOverview(1, 1, null, null, '1M');
$hs1M = $ov1M['history_series'];
$all1MInRange = $hs1M['labels'] !== [] && min($hs1M['labels']) >= $hs1M['from_date'];
$assert($all1MInRange && !in_array('2025-06-01', $hs1M['labels'], true), '1M-filter exkluderar punkter äldre än en månad');

$ovYtd = $ovSvc->getOverview(1, 1, null, null, 'YTD');
$hsYtd = $ovYtd['history_series'];
$assert($hsYtd['labels'] !== [] && min($hsYtd['labels']) >= $hsYtd['from_date'] && !in_array('2025-06-01', $hsYtd['labels'], true), 'YTD-filter exkluderar föregående år');

// 5c. CUSTOM-intervall
$ovCustom = $ovSvc->getOverview(1, 1, null, $pubAccId, 'CUSTOM', '2026-01-01', '2026-12-30');
$hsCustom = $ovCustom['history_series'];
$assert(
    $hsCustom['labels'] === ['2026-01-15', '2026-12-05', '2026-12-30']
        && DecimalMath::compare((string) $hsCustom['period_change_sek'], '30000.00', 2) === 0
        && DecimalMath::compare((string) $hsCustom['period_change_pct'], '25.00', 2) === 0,
    'CUSTOM-filter ger exakt periodutveckling (+30 000,00 kr / +25,00 %)'
);

// 5d. Ogiltigt CUSTOM (from_date > to_date)
$invalidRangeThrown = false;
try {
    $ovSvc->getOverview(1, 1, null, null, 'CUSTOM', '2026-12-31', '2026-01-01');
} catch (\InvalidArgumentException) {
    $invalidRangeThrown = true;
}
$assert($invalidRangeThrown, 'CUSTOM med from_date > to_date kastar InvalidArgumentException');

// 5e. Enstaka punkt eller startvärde 0.00 ger null (ingen division med noll)
$ovSingle = $ovSvc->getOverview(1, 1, null, $pubAccId, 'CUSTOM', '2026-12-30', '2026-12-30');
$assert(
    $ovSingle['history_series']['period_change_sek'] === null && $ovSingle['history_series']['period_change_pct'] === null,
    'Period med 1 datapunkt returnerar null för period_change utan division med noll'
);

$pdo->exec("INSERT INTO accounts (family_id, account_category, owner_user_id, institution, display_name, account_number_masked, opening_balance_sek, opening_balance_date, include_in_net_worth, is_active) VALUES (1, 'PENSION', 1, 'Nollstart Bank', 'Nollstart Test', '****-4', '0.00', '2026-01-01', 1, 1)");
$zeroAccId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source) VALUES
    (1, {$zeroAccId}, '2026-01-01', '0.00', 'MANUAL'),
    (1, {$zeroAccId}, '2026-12-30', '10000.00', 'MANUAL')");
$ovZero = $ovSvc->getOverview(1, 1, null, $zeroAccId, 'CUSTOM', '2026-01-01', '2026-12-30');
$assert(
    DecimalMath::compare((string) $ovZero['history_series']['period_change_sek'], '10000.00', 2) === 0
        && $ovZero['history_series']['period_change_pct'] === null,
    'Startvärde 0.00 ger period_change_sek=10000.00 och period_change_pct=null (ingen division med noll)'
);

// 5f. AccountVisibilityService: fullmaktsinnehavare (user 2) ser endast delat OCCUPATIONAL-konto
$ovViewer = $ovSvc->getOverview(1, 2);
$assert(
    count($ovViewer['allocation_by_category']) === 1
        && $ovViewer['allocation_by_category'][0]['key'] === 'OCCUPATIONAL'
        && DecimalMath::compare((string) $ovViewer['allocation_by_category'][0]['share_pct'], '100.00', 2) === 0,
    'allocation_by_category respekterar AccountVisibilityService för fullmaktsinnehavare (100 % OCCUPATIONAL)'
);

echo "\n=== 6. Prestanda- & frågeräknartest (15 pensionskonton, 180 dagars historik) ===\n";
$perfPdo = new class('sqlite::memory:') extends PDO {
    /** @var list<string> */
    public array $queries = [];

    public function __construct(string $dsn)
    {
        parent::__construct($dsn, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    public function resetQueries(): void
    {
        $this->queries = [];
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        return $fetchMode !== null
            ? parent::query($query, $fetchMode, ...$fetchModeArgs)
            : parent::query($query);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::prepare($query, $options);
    }
};

$perfPdo->exec("
    CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);
    CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, display_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE family_memberships (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'FAMILY_MEMBER', is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(family_id, user_id));
    CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_category TEXT NOT NULL,
        owner_user_id INTEGER NULL, institution TEXT NOT NULL, display_name TEXT NOT NULL,
        account_number_masked TEXT NULL, opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
        opening_balance_date TEXT NULL, include_in_net_worth INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE account_access_grants (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        granted_to_user_id INTEGER NOT NULL, granted_by_user_id INTEGER NOT NULL, access_level TEXT NOT NULL DEFAULT 'READ_ONLY',
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(family_id, account_id, granted_to_user_id)
    );
    CREATE TABLE pension_account_plans (
        account_id INTEGER PRIMARY KEY, family_id INTEGER NOT NULL, pension_category TEXT NOT NULL DEFAULT 'OCCUPATIONAL',
        pension_subtype TEXT NOT NULL DEFAULT 'TRADITIONAL', expected_annual_return_pct TEXT NOT NULL DEFAULT '2.10',
        payout_start_month TEXT NULL, payout_duration_type TEXT NOT NULL DEFAULT 'LIFETIME',
        payout_duration_years INTEGER NULL, divisor_override TEXT NULL, fixed_monthly_payout_sek TEXT NULL
    );
    CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL, balance_sek TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'MANUAL'
    );
    CREATE TABLE reconciliation_checkpoints (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        checkpoint_date TEXT NOT NULL, expected_balance_sek TEXT NOT NULL, actual_balance_sek TEXT NOT NULL,
        difference_sek TEXT NOT NULL DEFAULT '0.00', status TEXT NOT NULL DEFAULT 'MATCHED'
    );
    CREATE TABLE global_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, isin TEXT NULL, ticker TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'FUND', currency TEXT NOT NULL DEFAULT 'SEK', is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE family_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, global_asset_id INTEGER NULL, parent_asset_id INTEGER NULL, underlying_asset_id INTEGER NULL, exposure_direction TEXT NULL, sector_id INTEGER NULL, isin TEXT NULL, ticker TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'FUND', currency TEXT NOT NULL DEFAULT 'SEK', market_mic TEXT NULL, country TEXT NULL, price_symbol TEXT NULL, status TEXT NOT NULL DEFAULT 'ACTIVE', is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE position_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        family_asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0.000000',
        avg_cost_sek TEXT NOT NULL DEFAULT '0.000000', market_price_native TEXT NOT NULL DEFAULT '0.000000',
        fx_rate TEXT NOT NULL DEFAULT '1.000000', market_value_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00'
    );
    CREATE TABLE daily_prices (id INTEGER PRIMARY KEY AUTOINCREMENT, global_asset_id INTEGER NOT NULL, price_date TEXT NOT NULL, close_price TEXT NOT NULL, currency TEXT NOT NULL DEFAULT 'SEK', source TEXT NOT NULL DEFAULT 'MINPENSION_SNAPSHOT', rsi_14 TEXT NULL, change_1v_pct TEXT NULL, change_1m_pct TEXT NULL);
    CREATE TABLE fx_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, base_currency TEXT NOT NULL, quote_currency TEXT NOT NULL DEFAULT 'SEK', rate_date TEXT NOT NULL, rate TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'YAHOO_FX');
    CREATE TABLE investment_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, family_asset_id INTEGER NULL, transaction_date TEXT NOT NULL, settlement_date TEXT NULL, intra_day_seq INTEGER NOT NULL DEFAULT 1, broker_type_raw TEXT NOT NULL, canonical_behavior_code TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0.000000', price_native TEXT NULL, amount_native TEXT NULL, amount_sek TEXT NOT NULL DEFAULT '0.00', fee_sek TEXT NOT NULL DEFAULT '0.00', tax_sek TEXT NOT NULL DEFAULT '0.00', fx_rate TEXT NOT NULL DEFAULT '1.000000', currency TEXT NOT NULL DEFAULT 'SEK', is_quarantined INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE investment_performance_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NULL, snapshot_date TEXT NOT NULL, total_market_value_sek TEXT NOT NULL DEFAULT '0.00', total_cost_basis_sek TEXT NOT NULL DEFAULT '0.00', net_deposits_sek TEXT NOT NULL DEFAULT '0.00', realized_pnl_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00', dividends_sek TEXT NOT NULL DEFAULT '0.00', fees_sek TEXT NOT NULL DEFAULT '0.00', taxes_sek TEXT NOT NULL DEFAULT '0.00', twr_index TEXT NOT NULL DEFAULT '100.000000');
");

$perfPdo->exec("INSERT INTO families (name) VALUES ('Perf Familj')");
$perfPdo->exec("INSERT INTO users (email, display_name) VALUES ('perf@test.se', 'Perf Ägare')");
$perfPdo->exec("INSERT INTO global_assets (isin, name, asset_type, currency) VALUES ('SE0000999001', 'Perf Fond', 'FUND', 'SEK')");
$pGid = (int) $perfPdo->lastInsertId();
$perfPdo->exec("INSERT INTO family_assets (family_id, global_asset_id, isin, name, asset_type, currency, status, is_active) VALUES (1, {$pGid}, 'SE0000999001', 'Perf Fond', 'FUND', 'SEK', 'ACTIVE', 1)");
$pFaId = (int) $perfPdo->lastInsertId();
$perfPdo->exec("INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source) VALUES ({$pGid}, '2026-12-30', '150.000000', 'SEK', 'MINPENSION_SNAPSHOT')");

$perfStartDate = new DateTimeImmutable('2026-07-04');
$expectedTotal = '0.00';
$perfPdo->beginTransaction();
$insAcc = $perfPdo->prepare("INSERT INTO accounts (family_id, account_category, owner_user_id, institution, display_name, account_number_masked, opening_balance_sek, opening_balance_date, include_in_net_worth, is_active) VALUES (1, 'PENSION', 1, 'Bolag', ?, ?, '0.00', '2026-07-04', 1, 1)");
$insPlan = $perfPdo->prepare("INSERT INTO pension_account_plans (account_id, family_id, pension_category, pension_subtype, expected_annual_return_pct, payout_start_month, payout_duration_type) VALUES (?, 1, ?, ?, '2.10', '2030-01', 'LIFETIME')");
$insBal = $perfPdo->prepare("INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source) VALUES (1, ?, ?, ?, 'MANUAL')");
$insPos = $perfPdo->prepare("INSERT INTO position_snapshots (family_id, account_id, family_asset_id, snapshot_date, quantity, market_price_native, market_value_sek) VALUES (1, ?, ?, '2026-12-30', '100.000000', '150.000000', '15000.00')");
$insPerf = $perfPdo->prepare("INSERT INTO investment_performance_snapshots (family_id, account_id, snapshot_date, total_market_value_sek) VALUES (1, ?, ?, ?)");

for ($a = 1; $a <= 15; $a++) {
    $cat = ($a <= 2) ? 'PUBLIC' : (($a <= 12) ? 'OCCUPATIONAL' : 'PRIVATE');
    $isFundAcc = ($a >= 11 && $a <= 13);
    $insAcc->execute(["Pension {$a}", "****-{$a}"]);
    $aid = (int) $perfPdo->lastInsertId();
    $insPlan->execute([$aid, $cat, $isFundAcc ? 'FUND' : 'TRADITIONAL']);
    if ($isFundAcc) {
        $insPos->execute([$aid, $pFaId]);
        for ($d = 0; $d < 180; $d++) {
            $dt = $perfStartDate->modify("+{$d} days")->format('Y-m-d');
            $val = DecimalMath::normalize((string) (10000 + $d * 25), 2);
            $insPerf->execute([$aid, $dt, $val]);
        }
        $expectedTotal = bcadd($expectedTotal, '15000.00', 2);
    } else {
        for ($d = 0; $d < 180; $d++) {
            $dt = $perfStartDate->modify("+{$d} days")->format('Y-m-d');
            $val = DecimalMath::normalize((string) (50000 + $a * 1000 + $d * 10), 2);
            $insBal->execute([$aid, $dt, $val]);
        }
        $expectedTotal = bcadd($expectedTotal, DecimalMath::normalize((string) (50000 + $a * 1000 + 179 * 10), 2), 2);
    }
}
$perfPdo->commit();

$perfPdo->resetQueries();
$t0 = microtime(true);
$perfOv = (new PensionOverviewService($perfPdo))->getOverview(1, 1);
$ovMs = (microtime(true) - $t0) * 1000.0;
$ovQueryCount = count($perfPdo->queries);
$assert(
    DecimalMath::compare((string) $perfOv['kpis']['total_pension_sek'], $expectedTotal, 2) === 0,
    'Perf-test (15 konton, 180 dagar): exakt total_pension_sek = ' . $expectedTotal . ' (fick ' . $perfOv['kpis']['total_pension_sek'] . ')'
);
$assert(
    count($perfOv['history_series']['labels']) >= 180,
    'Perf-test: history_series innehåller ' . count($perfOv['history_series']['labels']) . ' dagar via running pointers'
);
$ovDataQueries = count(array_filter(
    $perfPdo->queries,
    static fn (string $q): bool => !str_starts_with(strtoupper(ltrim($q)), 'PRAGMA')
        && stripos($q, 'sqlite_master') === false
        && stripos($q, 'INFORMATION_SCHEMA') === false
));
$assert(
    $ovDataQueries < 45 && $ovMs < 2000.0,
    sprintf('Perf-test getOverview(): %d datafrågor (%d totalt inkl. schema-cache) på %.1f ms', $ovDataQueries, $ovQueryCount, $ovMs)
);

$perfPdo->resetQueries();
$t1 = microtime(true);
$perfProj = (new PensionPayoutProjectionService($perfPdo))->getProjection(1, 1, 2030, 2050, null, '2026-12');
$projMs = (microtime(true) - $t1) * 1000.0;
$projQueryCount = count($perfPdo->queries);
$touchedPerfHistory = false;
foreach ($perfPdo->queries as $qStr) {
    if (stripos($qStr, 'investment_performance_snapshots') !== false) {
        $touchedPerfHistory = true;
        break;
    }
}
$projTotal = '0.00';
foreach ($perfProj['accounts_plan'] as $plRow) {
    $projTotal = bcadd($projTotal, (string) $plRow['current_value_sek'], 2);
}
$assert(
    DecimalMath::compare($projTotal, $expectedTotal, 2) === 0,
    'Perf-test getProjection(): matchar exakt totalt saldo (' . $projTotal . ')'
);
$projDataQueries = count(array_filter(
    $perfPdo->queries,
    static fn (string $q): bool => !str_starts_with(strtoupper(ltrim($q)), 'PRAGMA')
        && stripos($q, 'sqlite_master') === false
        && stripos($q, 'INFORMATION_SCHEMA') === false
));
$assert(
    !$touchedPerfHistory && $projDataQueries < 15 && $projMs < 1000.0,
    sprintf('Perf-test getProjection(): %d datafrågor (%d totalt), 0 historikfrågor på %.1f ms', $projDataQueries, $projQueryCount, $projMs)
);

echo "\n=== 7. Matematiska tester för månatlig kapitaluppräkning i Uttagsprognos ===\n";
$mathPdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$mathPdo->exec("
    CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);
    CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, display_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE family_memberships (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'FAMILY_MEMBER', is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(family_id, user_id));
    CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_category TEXT NOT NULL,
        owner_user_id INTEGER NULL, institution TEXT NOT NULL, display_name TEXT NOT NULL,
        account_number_masked TEXT NULL, opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
        opening_balance_date TEXT NULL, include_in_net_worth INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE account_access_grants (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        granted_to_user_id INTEGER NOT NULL, granted_by_user_id INTEGER NOT NULL, access_level TEXT NOT NULL DEFAULT 'READ_ONLY',
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(family_id, account_id, granted_to_user_id)
    );
    CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL, balance_sek TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'MANUAL'
    );
    CREATE TABLE pension_account_plans (
        account_id INTEGER PRIMARY KEY, family_id INTEGER NOT NULL, pension_category TEXT NOT NULL DEFAULT 'OCCUPATIONAL',
        pension_subtype TEXT NOT NULL DEFAULT 'FUND', expected_annual_return_pct TEXT NOT NULL DEFAULT '0.00',
        payout_start_month TEXT NULL, payout_duration_type TEXT NOT NULL DEFAULT 'LIFETIME',
        payout_duration_years INTEGER NULL, divisor_override TEXT NULL, fixed_monthly_payout_sek TEXT NULL
    );
    CREATE TABLE investment_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, is_quarantined INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE position_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, market_value_sek TEXT NOT NULL DEFAULT '0.00');
");
$mathPdo->exec("INSERT INTO families (id, name) VALUES (1, 'MathFam')");
$mathPdo->exec("INSERT INTO users (id, email, display_name) VALUES (1, 'm@test.local', 'Math User')");
$mathSvc = new PensionPayoutProjectionService($mathPdo);

// 7a. FUND 100 000 kr, 0 % avkastning, FIXED_YEARS = 5 (60 månader fr.o.m. 2027-01)
$mathPdo->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date) VALUES (1, 1, 'PENSION', 1, 'SEB', 'Fond 0%', '100000.00', '2027-01-01')");
$mathPdo->exec("INSERT INTO pension_account_plans (account_id, family_id, pension_category, pension_subtype, expected_annual_return_pct, payout_start_month, payout_duration_type, payout_duration_years) VALUES (1, 1, 'OCCUPATIONAL', 'FUND', '0.00', '2027-01', 'FIXED_YEARS', 5)");
$p7a = $mathSvc->getProjection(1, 1, 2027, 2032, null, '2027-01');
$acc7a = $p7a['accounts_plan'][0];
$sum7a = '0.00';
$m7a = [];
foreach ($p7a['monthly_series'] as $row) {
    $m7a[$row['ym']] = $row['occupational_sek'];
    $sum7a = bcadd($sum7a, $row['occupational_sek'], 2);
}
$yr7a = [];
foreach ($p7a['yearly_summary'] as $y) {
    $yr7a[$y['year']] = $y;
}
$assert(
    $acc7a['projected_start_capital_sek'] === '100000.00'
        && $m7a['2027-01'] === '1666.67'
        && $sum7a === '100000.00'
        && $acc7a['projected_end_capital_sek'] === '0.00'
        && $yr7a[2031]['remaining_capital_year_end_sek'] === '0.00'
        && $m7a['2032-01'] === '0.00',
    'Test 7a (FUND 100k, 0%, 5 år): 1 666,67 kr/mån, summa exakt 100 000,00 kr och 0,00 kr kvar efter 60 mån'
);

// 7b. FUND 100 000 kr, 6 % avkastning, FIXED_YEARS = 5, start om 12 mån (2028-01), MED fixed_monthly_payout_sek satt
$mathPdo->exec("UPDATE pension_account_plans SET expected_annual_return_pct = '6.00', payout_start_month = '2028-01', fixed_monthly_payout_sek = '500.00' WHERE account_id = 1");
$p7b = $mathSvc->getProjection(1, 1, 2027, 2033, null, '2027-01');
$acc7b = $p7b['accounts_plan'][0];
$sum7b = '0.00';
$m7b = [];
foreach ($p7b['monthly_series'] as $row) {
    $m7b[$row['ym']] = $row['occupational_sek'];
    $sum7b = bcadd($sum7b, $row['occupational_sek'], 2);
}
$yr7b = [];
foreach ($p7b['annual_summary'] as $y) {
    $yr7b[$y['year']] = $y;
}
$startCap7b = (float) $acc7b['projected_start_capital_sek'];
$assert(
    abs($startCap7b - 106000.0) <= 1.0
        && DecimalMath::compare($m7b['2027-12'], '0.00', 2) === 0
        && DecimalMath::compare($m7b['2028-01'], '1700.00', 2) > 0
        && DecimalMath::compare($m7b['2030-06'], $m7b['2028-01'], 2) > 0
        && DecimalMath::compare($m7b['2032-12'], $m7b['2030-06'], 2) > 0
        && DecimalMath::compare($sum7b, '118000.00', 2) > 0
        && $acc7b['projected_end_capital_sek'] === '0.00'
        && $yr7b[2027]['remaining_capital_year_end_sek'] === $acc7b['projected_start_capital_sek']
        && DecimalMath::compare($yr7b[2029]['remaining_capital_year_end_sek'], '0.00', 2) > 0
        && $yr7b[2032]['remaining_capital_year_end_sek'] === '0.00'
        && $m7b['2033-01'] === '0.00',
    sprintf(
        'Test 7b (FUND 100k, 6%%, 5 år, ignorerar fixed=500): start=%.2f kr, mån1=%s < mån30=%s < mån60=%s, summa=%s kr, slut=0,00 kr',
        $startCap7b,
        $m7b['2028-01'],
        $m7b['2030-06'],
        $m7b['2032-12'],
        $sum7b
    )
);

// 7c. LIFETIME: 5 % vs 0 % avkastning
$mathPdo->exec("UPDATE pension_account_plans SET payout_duration_type = 'LIFETIME', payout_duration_years = NULL, divisor_override = '20.00', fixed_monthly_payout_sek = NULL, expected_annual_return_pct = '0.00', payout_start_month = '2029-01' WHERE account_id = 1");
$p7c0 = $mathSvc->getProjection(1, 1, 2027, 2035, null, '2027-01');
$mathPdo->exec("UPDATE pension_account_plans SET expected_annual_return_pct = '5.00' WHERE account_id = 1");
$p7c5 = $mathSvc->getProjection(1, 1, 2027, 2035, null, '2027-01');
$m7c0 = array_column($p7c0['monthly_series'], 'occupational_sek', 'ym');
$m7c5 = array_column($p7c5['monthly_series'], 'occupational_sek', 'ym');
$assert(
    DecimalMath::compare($p7c5['accounts_plan'][0]['projected_start_capital_sek'], $p7c0['accounts_plan'][0]['projected_start_capital_sek'], 2) > 0
        && DecimalMath::compare($m7c5['2029-01'], $m7c0['2029-01'], 2) > 0
        && DecimalMath::compare($m7c5['2035-12'], $m7c5['2029-01'], 2) > 0
        && $m7c0['2035-12'] === $m7c0['2029-01'],
    'Test 7c (LIFETIME 5% vs 0%): 5% ger högre startkapital och stigande utbetalningar under uttagsfasen'
);

// 7d. DEFINED_BENEFIT med 0 % avkastning förblir exakt konstant
$mathPdo->exec("UPDATE pension_account_plans SET pension_subtype = 'DEFINED_BENEFIT', expected_annual_return_pct = '0.00', fixed_monthly_payout_sek = '4974.00', payout_start_month = '2028-06', divisor_override = NULL WHERE account_id = 1");
$p7d = $mathSvc->getProjection(1, 1, 2027, 2032, null, '2027-01');
$m7d = array_column($p7d['monthly_series'], 'occupational_sek', 'ym');
$assert(
    $m7d['2028-05'] === '0.00' && $m7d['2028-06'] === '4974.00' && $m7d['2032-12'] === '4974.00',
    'Test 7d (DEFINED_BENEFIT, 0%): ger exakt konstant 4 974,00 kr/mån'
);

// 7e. LIFETIME 1 000 000 kr, rent livslängdsdelningstal 22.00 (N = 264 månader) utan dubbelräknad förskottsränta
$mathPdo->exec("UPDATE accounts SET opening_balance_sek = '1000000.00' WHERE id = 1");
$mathPdo->exec("UPDATE pension_account_plans SET pension_subtype = 'FUND', payout_duration_type = 'LIFETIME', payout_duration_years = NULL, divisor_override = NULL, fixed_monthly_payout_sek = NULL, expected_annual_return_pct = '0.00', payout_start_month = '2027-01' WHERE account_id = 1");
$p7e0 = $mathSvc->getProjection(1, 1, 2027, 2049, null, '2027-01');
$acc7e0 = $p7e0['accounts_plan'][0];
$m7e0 = array_column($p7e0['monthly_series'], 'occupational_sek', 'ym');
$yr7e0 = array_column($p7e0['annual_summary'], null, 'year');
$assert(
    $acc7e0['effective_divisor'] === '22.00'
        && $m7e0['2027-01'] === '3787.88'
        && $m7e0['2048-12'] === '3787.88'
        && $yr7e0[2048]['remaining_capital_year_end_sek'] === '0.00'
        && $m7e0['2049-01'] === '3787.88'
        && $yr7e0[2049]['remaining_capital_year_end_sek'] === '0.00',
    sprintf(
        'Test 7e (LIFETIME 1M, 0%%, D=22.00): div=%s, P1=%s, P264=%s, K264=%s, P265=%s, K2049=%s',
        (string) $acc7e0['effective_divisor'],
        $m7e0['2027-01'],
        $m7e0['2048-12'],
        $yr7e0[2048]['remaining_capital_year_end_sek'],
        $m7e0['2049-01'],
        $yr7e0[2049]['remaining_capital_year_end_sek']
    )
);

$mathPdo->exec("UPDATE pension_account_plans SET expected_annual_return_pct = '5.00' WHERE account_id = 1");
$p7e5 = $mathSvc->getProjection(1, 1, 2027, 2049, null, '2027-01');
$acc7e5 = $p7e5['accounts_plan'][0];
$m7e5 = array_column($p7e5['monthly_series'], 'occupational_sek', 'ym');
$yr7e5 = array_column($p7e5['annual_summary'], null, 'year');
$rem264 = (float) $yr7e5[2048]['remaining_capital_year_end_sek'];
$assert(
    $acc7e5['effective_divisor'] === '22.00'
        && DecimalMath::compare($m7e5['2027-02'], $m7e5['2027-01'], 2) > 0
        && DecimalMath::compare($m7e5['2037-12'], $m7e5['2027-02'], 2) > 0
        && DecimalMath::compare($m7e5['2048-12'], $m7e5['2037-12'], 2) > 0
        && DecimalMath::compare($yr7e5[2047]['remaining_capital_year_end_sek'], '0.00', 2) > 0
        && $rem264 >= 0.0 && $rem264 < 1.0
        && DecimalMath::compare($m7e5['2049-01'], $m7e5['2048-12'], 2) > 0
        && $yr7e5[2049]['remaining_capital_year_end_sek'] === '0.00',
    sprintf(
        'Test 7e (LIFETIME 1M, 5%%, D=22.00): div=%s, P1=%s < P132=%s < P264=%s < P265=%s, K2047=%s > 0, K264=%s (<1 kr), K2049=%s',
        (string) $acc7e5['effective_divisor'],
        $m7e5['2027-01'],
        $m7e5['2037-12'],
        $m7e5['2048-12'],
        $m7e5['2049-01'],
        $yr7e5[2047]['remaining_capital_year_end_sek'],
        $yr7e5[2048]['remaining_capital_year_end_sek'],
        $yr7e5[2049]['remaining_capital_year_end_sek']
    )
);

echo "\n=== 8. Pensionsprofil, framtida inbetalningar, skattefria uttag & RBAC (v2.21.0) ===\n";
$s8Pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$s8Pdo->exec("
    CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);
    CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, display_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE family_memberships (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'FAMILY_MEMBER', is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(family_id, user_id));
    CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_category TEXT NOT NULL,
        owner_user_id INTEGER NULL, institution TEXT NOT NULL, display_name TEXT NOT NULL,
        account_number_masked TEXT NULL, opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
        opening_balance_date TEXT NULL, include_in_net_worth INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE account_access_grants (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        granted_to_user_id INTEGER NOT NULL, granted_by_user_id INTEGER NOT NULL, access_level TEXT NOT NULL DEFAULT 'READ_ONLY',
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(family_id, account_id, granted_to_user_id)
    );
    CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL, balance_sek TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'MANUAL', import_batch_id INTEGER NULL, note TEXT NULL
    );
    CREATE TABLE pension_account_plans (
        account_id INTEGER PRIMARY KEY, family_id INTEGER NOT NULL, pension_category TEXT NOT NULL DEFAULT 'OCCUPATIONAL',
        pension_subtype TEXT NOT NULL DEFAULT 'FUND', expected_annual_return_pct TEXT NOT NULL DEFAULT '2.10',
        payout_start_month TEXT NULL, payout_duration_type TEXT NOT NULL DEFAULT 'LIFETIME',
        payout_duration_years INTEGER NULL, divisor_override TEXT NULL, fixed_monthly_payout_sek TEXT NULL,
        is_tax_free_payout INTEGER NOT NULL DEFAULT 0, contribution_mode TEXT NOT NULL DEFAULT 'NONE',
        contribution_monthly_sek TEXT NULL, contribution_salary_pct TEXT NULL,
        contribution_end_month TEXT NULL, target_monthly_pension_sek TEXT NULL,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE pension_user_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
        birth_month TEXT NULL, monthly_gross_salary_sek TEXT NULL, work_end_month TEXT NULL,
        ibb_sek TEXT NOT NULL DEFAULT '86600.00', estimated_tax_rate_pct TEXT NULL,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, user_id)
    );
    CREATE TABLE import_batches (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NULL,
        import_profile_id INTEGER NULL, source_type TEXT NOT NULL, original_filename TEXT NOT NULL,
        file_hash_sha256 TEXT NULL, status TEXT NOT NULL DEFAULT 'STAGING',
        total_rows INTEGER NOT NULL DEFAULT 0, inserted_new INTEGER NOT NULL DEFAULT 0,
        skipped_duplicates INTEGER NOT NULL DEFAULT 0, skipped_ignored_accounts INTEGER NOT NULL DEFAULT 0,
        quarantined_rows INTEGER NOT NULL DEFAULT 0, summary_json TEXT NULL,
        uploaded_by_user_id INTEGER NOT NULL, committed_at TEXT NULL, rolled_back_at TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE investment_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, is_quarantined INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE position_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, family_asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0.000000', avg_cost_sek TEXT NOT NULL DEFAULT '0.000000', market_price_native TEXT NOT NULL DEFAULT '0.000000', fx_rate TEXT NOT NULL DEFAULT '1.000000', market_value_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00', import_batch_id INTEGER NULL);
    CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
");
$s8Pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Familj S8')");
$s8Pdo->exec("INSERT INTO users (id, email, display_name) VALUES (1, 's8owner@test.local', 'Ägare S8'), (2, 's8viewer@test.local', 'Fullmakt S8')");
$s8Pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1), (1, 2, 'FAMILY_MEMBER', 1)");
$s8CtxOwner = new TenantContext(1, 's8owner@test.local', 'Ägare S8', false, 1, 'Familj S8', 'FAMILY_ADMIN', 120, 'csrf-s8-1');
$s8CtxViewer = new TenantContext(2, 's8viewer@test.local', 'Fullmakt S8', false, 1, 'Familj S8', 'FAMILY_MEMBER', 120, 'csrf-s8-2');
$s8Svc = new PensionPayoutProjectionService($s8Pdo);

// Profil: född 1962-01 (fyller 65 i 2027-01), lön 65 000 kr/mån (över 7,5 IBB-taket), jobbar till 2028-12 (efter 65!), skatt 30 %
$savedProf = $s8Svc->saveUserProfile($s8CtxOwner, [
    'birth_month'              => '1962-01',
    'monthly_gross_salary_sek' => '65000.00',
    'work_end_month'           => '2028-12',
    'ibb_sek'                  => '86600.00',
    'estimated_tax_rate_pct'   => '30.00',
]);
$assert($savedProf['ibb_sek'] === '86600.00' && $savedProf['estimated_tax_rate_pct'] === '30.00', 'Pensionsprofil sparades med IBB 86 600 kr och 30 % skatt');

// Skapa 5 pensionskonton:
// 1. Inkomstpension (PUBLIC_INCOME, 0,00 % realt -> ~17,71 vid 65 år)
// 2. Premiepension (PUBLIC_PPM, 0,00 % för exakt inbetalningskontroll)
// 3. ITPK (SALARY_PCT 2 %, 0,00 %, stoppar vid 65 år = 2027-01)
// 4. ITP1 (ITP1, 6,00 %, stoppar vid 65 år = 2027-01 -> verifiera ränta på ränta på inbetalningar!)
// 5. Privat ISK skattefritt (is_tax_free_payout = 1, FIXED_YEARS = 5 år)
// 6. Alecta ITP2 (DEFINED_BENEFIT_TARGET: intjänad 5000 -> slutmål 6200)
$s8Pdo->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date) VALUES
    (1, 1, 'PENSION', 1, 'Pensionsmyndigheten', 'Inkomstpension', '1000000.00', '2026-01-01'),
    (2, 1, 'PENSION', 1, 'Pensionsmyndigheten', 'Premiepension', '200000.00', '2026-01-01'),
    (3, 1, 'PENSION', 1, 'SEB', 'ITPK Fond', '100000.00', '2026-01-01'),
    (4, 1, 'PENSION', 1, 'Alecta', 'ITP1 Fond', '100000.00', '2026-01-01'),
    (5, 1, 'PENSION', 1, 'Avanza', 'Mitt pensionsspar', '600000.00', '2026-01-01'),
    (6, 1, 'PENSION', 1, 'Alecta', 'ITP2 Förmånsbestämd', '0.00', '2026-01-01')");

$s8Svc->saveAccountPlan($s8CtxOwner, 1, [
    'pension_category' => 'PUBLIC', 'pension_subtype' => 'INCOME_PENSION',
    'expected_annual_return_pct' => '0.00', 'payout_start_month' => '2029-01',
    'payout_duration_type' => 'LIFETIME', 'contribution_mode' => 'PUBLIC_INCOME',
]);
$s8Svc->saveAccountPlan($s8CtxOwner, 2, [
    'pension_category' => 'PUBLIC', 'pension_subtype' => 'PREMIUM_PENSION',
    'expected_annual_return_pct' => '0.00', 'payout_start_month' => '2029-01',
    'payout_duration_type' => 'LIFETIME', 'contribution_mode' => 'PUBLIC_PPM',
]);
$s8Svc->saveAccountPlan($s8CtxOwner, 3, [
    'pension_category' => 'OCCUPATIONAL', 'pension_subtype' => 'FUND',
    'expected_annual_return_pct' => '0.00', 'payout_start_month' => '2029-01',
    'payout_duration_type' => 'LIFETIME', 'contribution_mode' => 'SALARY_PCT',
    'contribution_salary_pct' => '2.000',
]);
$s8Svc->saveAccountPlan($s8CtxOwner, 4, [
    'pension_category' => 'OCCUPATIONAL', 'pension_subtype' => 'FUND',
    'expected_annual_return_pct' => '6.00', 'payout_start_month' => '2029-01',
    'payout_duration_type' => 'LIFETIME', 'contribution_mode' => 'ITP1',
]);
$s8Svc->saveAccountPlan($s8CtxOwner, 5, [
    'pension_category' => 'PRIVATE', 'pension_subtype' => 'DEPOT',
    'expected_annual_return_pct' => '0.00', 'payout_start_month' => '2029-01',
    'payout_duration_type' => 'FIXED_YEARS', 'payout_duration_years' => 5,
    'is_tax_free_payout' => 1, 'contribution_mode' => 'NONE',
]);
$s8Svc->saveAccountPlan($s8CtxOwner, 6, [
    'pension_category' => 'OCCUPATIONAL', 'pension_subtype' => 'DEFINED_BENEFIT',
    'expected_annual_return_pct' => '0.00', 'payout_start_month' => '2029-01',
    'payout_duration_type' => 'LIFETIME', 'fixed_monthly_payout_sek' => '5000.00',
    'contribution_mode' => 'DEFINED_BENEFIT_TARGET', 'target_monthly_pension_sek' => '6200.00',
]);

// 8a. Verifiera PGI-taket: 7,5 * 86 600 = 649 500 -> PUBLIC_INCOME = 8 660,00 kr/mån, PUBLIC_PPM = 1 353,13 kr/mån
// Och att de fortsätter efter 65 år (2027-01) t.o.m. work_end_month (2028-12 = 36 månader från 2026-01)
$p8 = $s8Svc->getProjection(1, 1, 2026, 2034, null, '2026-01');
$p8ById = array_column($p8['accounts_plan'], null, 'account_id');
$assert(
    $p8ById[1]['monthly_contribution_sek'] === '8660.00'
        && $p8ById[1]['effective_contribution_end_month'] === '2028-12'
        && $p8ById[1]['projected_contributions_total_sek'] === '311760.00'
        && $p8ById[1]['projected_start_capital_sek'] === '1311760.00',
    'PUBLIC_INCOME (16 %): exakt 8 660,00 kr/mån mot PGI-taket, fortsätter efter 65 t.o.m. 2028-12 (36 × 8 660 = 311 760 kr)'
);
$assert(
    $p8ById[2]['monthly_contribution_sek'] === '1353.13'
        && $p8ById[2]['effective_contribution_end_month'] === '2028-12'
        && $p8ById[2]['projected_contributions_total_sek'] === '48712.68',
    'PUBLIC_PPM (2,5 %): exakt 1 353,13 kr/mån mot PGI-taket, fortsätter efter 65 t.o.m. 2028-12'
);
// Inkomstpension med 0,00 % realt använder Pensionsmyndighetens delningstal inkl. 1,60 % förskottsränta (~17,71 vid 65 år; här 67 år -> lägre)
$p8M = array_column($p8['monthly_series'], null, 'ym');
$assert(
    $p8ById[1]['effective_divisor'] !== null
        && (float) $p8ById[1]['effective_divisor'] < 18.0
        && (float) $p8ById[1]['effective_divisor'] > 14.0,
    'Inkomstpension (0,00 % realt) använder Pensionsmyndighetens delningstal inkl. 1,60 % förskottsränta (got=' . $p8ById[1]['effective_divisor'] . ')'
);

// Verifiera att Inkomstpension vid exakt 65 år ger ~17,71 och realt jämn utbetalning
$s8Svc->saveAccountPlan($s8CtxOwner, 1, [
    'pension_category' => 'PUBLIC', 'pension_subtype' => 'INCOME_PENSION',
    'expected_annual_return_pct' => '0.00', 'payout_start_month' => '2027-01',
    'payout_duration_type' => 'LIFETIME', 'contribution_mode' => 'PUBLIC_INCOME',
]);
$p8Age65 = $s8Svc->getProjection(1, 1, 2027, 2031, null, '2026-01');
$inc65 = array_column($p8Age65['accounts_plan'], null, 'account_id')[1];
$assert(
    $inc65['effective_divisor'] === '17.80',
    'Inkomstpension vid exakt 65 års ålder ger delningstal 17,80 (got=' . $inc65['effective_divisor'] . ')'
);

// 8b. ITPK (SALARY_PCT 2 %) & ITP1 stoppar automatiskt vid 65 år (2027-01 = 13 månader inkl. 2026-01..2027-01)
$assert(
    $p8ById[3]['monthly_contribution_sek'] === '1300.00'
        && $p8ById[3]['effective_contribution_end_month'] === '2027-01'
        && $p8ById[3]['projected_contributions_total_sek'] === '16900.00'
        && $p8ById[3]['projected_start_capital_sek'] === '116900.00',
    'ITPK (2 % av 65 000 kr = 1 300 kr/mån) stoppar automatiskt vid 65 år (2027-01, 13 mån = 16 900 kr)'
);
// ITP1: 4,5 % * 54 125 + 30 % * (65 000 - 54 125) = 2 435,625 + 3 262,50 = 5 698,13 kr/mån
// Med 6 % avkastning måste startkapitalet vara > 100 000 + 13 * 5 698,13 (= 174 075,69)
$expectedItp1Contrib = '74075.69';
$assert(
    $p8ById[4]['monthly_contribution_sek'] === '5698.13'
        && $p8ById[4]['effective_contribution_end_month'] === '2027-01'
        && $p8ById[4]['projected_contributions_total_sek'] === $expectedItp1Contrib
        && DecimalMath::compare($p8ById[4]['projected_start_capital_sek'], '180000.00', 2) > 0,
    'ITP1 (5 698,13 kr/mån, stopp vid 65 år) räknas upp med 6 % avkastning fram till uttagsstart (start=' . $p8ById[4]['projected_start_capital_sek'] . ')'
);

// 8c. DEFINED_BENEFIT_TARGET når fullt slutmål 6 200 kr/mån vid stopp >= 65 år
$assert(
    $p8ById[6]['estimated_monthly_payout_sek'] === '6200.00',
    'DEFINED_BENEFIT_TARGET når fullt slutmål 6 200,00 kr/mån när stoppmånad >= 65 år'
);

// 8d. Skattefritt uttag (Mitt pensionsspar, 600 000 kr / 60 mån = 10 000,00 kr/mån)
// Ska ligga i tax_free_payout_sek, INTE taxable_payout_sek, och 30 % skatt dras ENDAST på taxable_payout_sek
$m2901 = $p8M['2029-01'];
$expectedNet2901 = DecimalMath::round(
    bcadd(bcmul($m2901['taxable_payout_sek'], '0.70', 12), $m2901['tax_free_payout_sek'], 12),
    2
);
$assert(
    $p8['has_tax_free_accounts'] === true
        && $m2901['tax_free_payout_sek'] === '10000.00'
        && $m2901['private_tax_free_sek'] === '10000.00'
        && $m2901['private_taxable_sek'] === '0.00'
        && $m2901['estimated_net_payout_sek'] === $expectedNet2901
        && DecimalMath::compare($m2901['total_payout_sek'], bcadd($m2901['taxable_payout_sek'], '10000.00', 2), 2) === 0,
    'Skattefritt uttag (10 000 kr/mån) hamnar 100 % i tax_free_payout_sek och beskattas INTE i estimated_net_payout_sek'
);

// 8e. Återimport av PENSION_SNAPSHOT får ALDRIG skriva över is_tax_free_payout eller inbetalningsregler
$s8Disp = new \MinEkonomi\Services\Import\CanonicalImportDispatcher($s8Pdo);
$s8Disp->dispatchMinPensionSnapshot($s8CtxOwner, [[
    'target_account_id'            => 5,
    'institution'                  => 'Avanza',
    'product_name'                 => 'Mitt pensionsspar',
    'pension_category'             => 'PRIVATE',
    'pension_subtype'              => 'DEPOT',
    'capital_sek'                  => '625000.00',
    'value_date'                   => '2026-12-31',
    'agreed_payout_start_month'    => '2035-01',
    'agreed_payout_duration_type'  => 'LIFETIME',
    'funds'                        => [],
]], ['filename' => 'reimport_test.pdf', 'source_name' => 'minPension']);
$plan5After = $s8Pdo->query('SELECT is_tax_free_payout, contribution_mode, payout_start_month, payout_duration_type FROM pension_account_plans WHERE account_id = 5')->fetch();
$assert(
    (int) $plan5After['is_tax_free_payout'] === 1
        && $plan5After['payout_start_month'] === '2029-01'
        && $plan5After['payout_duration_type'] === 'FIXED_YEARS',
    'PENSION_SNAPSHOT-återimport bevarade is_tax_free_payout, uttagsstart och uttagslängd'
);

// 8f. READ_ONLY-fullmakt får 403 vid försök att ändra ägarens profil eller uttagsplan
$s8Vis = new AccountVisibilityService($s8Pdo);
$s8Vis->grantAccess(1, 1, 5, 2, 'FAMILY_ADMIN');
$assertThrowsCode(static function () use ($s8Svc, $s8CtxViewer): void {
    $s8Svc->saveUserProfile($s8CtxViewer, ['owner_user_id' => 1, 'monthly_gross_salary_sek' => '10000.00']);
}, 403, 'READ_ONLY-fullmakt får 403 vid försök att ändra ägarens pensionsprofil');
$viewerProf = $s8Svc->getUserProfile(1, 2, 1);
$assert($viewerProf['can_edit'] === false && $viewerProf['monthly_gross_salary_sek'] === '65000.00', 'READ_ONLY-fullmakt kan läsa ägarens profil (can_edit=false)');
$assertThrowsCode(static function () use ($s8Svc, $s8CtxViewer): void {
    $s8Svc->saveAccountPlan($s8CtxViewer, 5, [
        'pension_category' => 'PRIVATE', 'pension_subtype' => 'DEPOT',
        'expected_annual_return_pct' => '0.00', 'payout_start_month' => '2030-01',
        'payout_duration_type' => 'LIFETIME', 'is_tax_free_payout' => 0,
    ]);
}, 403, 'READ_ONLY-fullmakt får 403 vid försök att ändra uttagsplan');

echo "\n=== 9. Flerstegs-, del- och pausbart uttag (0/25/50/75/100 %) för Allmän pension (v2.22.0) ===\n";
$s9Pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$s9Pdo->exec("
    CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);
    CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, display_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE family_memberships (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'FAMILY_MEMBER', is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(family_id, user_id));
    CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_category TEXT NOT NULL,
        owner_user_id INTEGER NULL, institution TEXT NOT NULL, display_name TEXT NOT NULL,
        account_number_masked TEXT NULL, opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
        opening_balance_date TEXT NULL, include_in_net_worth INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE account_access_grants (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        granted_to_user_id INTEGER NOT NULL, granted_by_user_id INTEGER NOT NULL, access_level TEXT NOT NULL DEFAULT 'READ_ONLY',
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, account_id, granted_to_user_id)
    );
    CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL, balance_sek TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'MANUAL', import_batch_id INTEGER NULL, note TEXT NULL
    );
    CREATE TABLE pension_account_plans (
        account_id INTEGER PRIMARY KEY, family_id INTEGER NOT NULL, pension_category TEXT NOT NULL DEFAULT 'OCCUPATIONAL',
        pension_subtype TEXT NOT NULL DEFAULT 'FUND', expected_annual_return_pct TEXT NOT NULL DEFAULT '0.00',
        payout_start_month TEXT NULL, payout_duration_type TEXT NOT NULL DEFAULT 'LIFETIME',
        payout_duration_years INTEGER NULL, divisor_override TEXT NULL, fixed_monthly_payout_sek TEXT NULL,
        is_tax_free_payout INTEGER NOT NULL DEFAULT 0, contribution_mode TEXT NOT NULL DEFAULT 'NONE',
        contribution_monthly_sek TEXT NULL, contribution_salary_pct TEXT NULL,
        contribution_end_month TEXT NULL, target_monthly_pension_sek TEXT NULL,
        payout_schedule_json TEXT NULL, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE pension_user_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
        birth_month TEXT NULL, monthly_gross_salary_sek TEXT NULL, work_end_month TEXT NULL,
        ibb_sek TEXT NOT NULL DEFAULT '86600.00', estimated_tax_rate_pct TEXT NULL,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, user_id)
    );
    CREATE TABLE import_batches (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NULL,
        import_profile_id INTEGER NULL, source_type TEXT NOT NULL, original_filename TEXT NOT NULL,
        file_hash_sha256 TEXT NULL, status TEXT NOT NULL DEFAULT 'STAGING',
        total_rows INTEGER NOT NULL DEFAULT 0, inserted_new INTEGER NOT NULL DEFAULT 0,
        skipped_duplicates INTEGER NOT NULL DEFAULT 0, skipped_ignored_accounts INTEGER NOT NULL DEFAULT 0,
        quarantined_rows INTEGER NOT NULL DEFAULT 0, summary_json TEXT NULL,
        uploaded_by_user_id INTEGER NOT NULL, committed_at TEXT NULL, rolled_back_at TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE investment_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, is_quarantined INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE position_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, family_asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0.000000', avg_cost_sek TEXT NOT NULL DEFAULT '0.000000', market_price_native TEXT NOT NULL DEFAULT '0.000000', fx_rate TEXT NOT NULL DEFAULT '1.000000', market_value_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00', import_batch_id INTEGER NULL);
    CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
");
$s9Pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Familj S9')");
$s9Pdo->exec("INSERT INTO users (id, email, display_name) VALUES (1, 's9@test.local', 'Ägare S9')");
$s9Pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1)");
$s9Ctx = new TenantContext(1, 's9@test.local', 'Ägare S9', false, 1, 'Familj S9', 'FAMILY_ADMIN', 120, 'csrf-s9');
$s9Svc = new PensionPayoutProjectionService($s9Pdo);
$s9Svc->saveUserProfile($s9Ctx, [
    'birth_month'              => '1965-01', // 62 år i 2027-01, 64 år i 2029-01, 65 år i 2030-01
    'monthly_gross_salary_sek' => '65000.00',
    'work_end_month'           => '2028-12', // jobbonär under 2027–2028 trots uttag!
    'ibb_sek'                  => '86600.00',
]);

$s9Pdo->exec("INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date) VALUES
    (1, 1, 'PENSION', 1, 'Pensionsmyndigheten', 'Inkomstpension Direkt 100%', '2000000.00', '2027-01-01'),
    (2, 1, 'PENSION', 1, 'Pensionsmyndigheten', 'Inkomstpension Trappa 25-100%', '2000000.00', '2027-01-01'),
    (3, 1, 'PENSION', 1, 'Pensionsmyndigheten', 'Premiepension Paus 50-0-100%', '1000000.00', '2027-01-01')");

// 9a. Deluttag -> höjning (25 % i 2 år -> 100 %) utan inbetalningar jämfört med direkt 100 %
$s9Svc->saveAccountPlan($s9Ctx, 1, [
    'pension_category' => 'PUBLIC', 'pension_subtype' => 'INCOME_PENSION',
    'expected_annual_return_pct' => '0.00', 'payout_start_month' => '2027-01',
    'payout_duration_type' => 'LIFETIME', 'contribution_mode' => 'NONE',
]);
$s9Svc->saveAccountPlan($s9Ctx, 2, [
    'pension_category' => 'PUBLIC', 'pension_subtype' => 'INCOME_PENSION',
    'expected_annual_return_pct' => '0.00', 'payout_duration_type' => 'LIFETIME',
    'contribution_mode' => 'NONE',
    'payout_schedule' => [
        ['start_month' => '2029-01', 'payout_pct' => 100], // avsiktligt osorterat!
        ['start_month' => '2027-01', 'payout_pct' => 25],
    ],
]);
$p9Direct = $s9Svc->getProjection(1, 1, 2027, 2030, null, '2027-01');
// Hämta separat per konto via temporär borttagning för exakt jämförelse
$s9Pdo->exec('DELETE FROM pension_account_plans WHERE account_id = 2');
$s9Pdo->exec('UPDATE accounts SET is_active = 0 WHERE id IN (2, 3)');
$p9One = $s9Svc->getProjection(1, 1, 2027, 2030, null, '2027-01');
$m9One = array_column($p9One['monthly_series'], 'public_sek', 'ym');
$y9One = array_column($p9One['yearly_summary'], null, 'year');

$s9Pdo->exec('UPDATE accounts SET is_active = 1 WHERE id = 2');
$s9Pdo->exec('UPDATE accounts SET is_active = 0 WHERE id = 1');
$s9Svc->saveAccountPlan($s9Ctx, 2, [
    'pension_category' => 'PUBLIC', 'pension_subtype' => 'INCOME_PENSION',
    'expected_annual_return_pct' => '0.00', 'payout_duration_type' => 'LIFETIME',
    'contribution_mode' => 'NONE',
    'payout_schedule' => [
        ['start_month' => '2029-01', 'payout_pct' => 100],
        ['start_month' => '2027-01', 'payout_pct' => 25],
    ],
]);
$p9Step = $s9Svc->getProjection(1, 1, 2027, 2030, null, '2027-01');
$m9Step = array_column($p9Step['monthly_series'], 'public_sek', 'ym');
$y9Step = array_column($p9Step['yearly_summary'], null, 'year');
$acc9Step = $p9Step['accounts_plan'][0];

$assert(
    $acc9Step['payout_start_month'] === '2027-01'
        && $acc9Step['payout_schedule'][0]['start_month'] === '2027-01'
        && $acc9Step['payout_schedule'][1]['start_month'] === '2029-01',
    'Flerstegsschema sorteras kronologiskt och synkar payout_start_month till första aktiva steget'
);
$ratio25 = (float) $m9Step['2027-01'] / max(1.0, (float) $m9One['2027-01']);
$assert(
    abs($ratio25 - 0.25) < 0.001
        && DecimalMath::compare($y9Step[2028]['remaining_capital_year_end_sek'], $y9One[2028]['remaining_capital_year_end_sek'], 2) > 0
        && DecimalMath::compare($m9Step['2029-01'], $m9One['2029-01'], 2) > 0,
    sprintf('Deluttag 25%% -> 100%%: år1 ratio=%.4f (~0.25), mer kapital kvar efter 2 år, högre 100%%-uttag 2029-01 (%s > %s)', $ratio25, $m9Step['2029-01'], $m9One['2029-01'])
);

// 9b. Paus (50 % -> 0 % -> 100 %) på Premiepension med 6 % avkastning
$s9Pdo->exec('UPDATE accounts SET is_active = 0 WHERE id IN (1, 2)');
$s9Pdo->exec('UPDATE accounts SET is_active = 1 WHERE id = 3');
$s9Svc->saveAccountPlan($s9Ctx, 3, [
    'pension_category' => 'PUBLIC', 'pension_subtype' => 'PREMIUM_PENSION',
    'expected_annual_return_pct' => '6.00', 'payout_duration_type' => 'LIFETIME',
    'contribution_mode' => 'NONE',
    'payout_schedule' => [
        ['start_month' => '2027-01', 'payout_pct' => 50],
        ['start_month' => '2028-01', 'payout_pct' => 0],
        ['start_month' => '2029-01', 'payout_pct' => 100],
    ],
]);
$p9Pause = $s9Svc->getProjection(1, 1, 2027, 2030, null, '2027-01');
$m9Pause = array_column($p9Pause['monthly_series'], 'public_sek', 'ym');
$y9Pause = array_column($p9Pause['yearly_summary'], null, 'year');
$assert(
    DecimalMath::compare($m9Pause['2027-06'], '0.00', 2) > 0
        && $m9Pause['2028-01'] === '0.00'
        && $m9Pause['2028-12'] === '0.00'
        && DecimalMath::compare($y9Pause[2028]['remaining_capital_year_end_sek'], $y9Pause[2027]['remaining_capital_year_end_sek'], 2) > 0
        && DecimalMath::compare($m9Pause['2029-01'], $m9Pause['2027-06'], 2) > 0,
    sprintf('Paus 50%% -> 0%% -> 100%%: 0 kr under 2028, kapitalet växer (%s -> %s), återstart 2029-01=%s kr/mån', $y9Pause[2027]['remaining_capital_year_end_sek'], $y9Pause[2028]['remaining_capital_year_end_sek'], $m9Pause['2029-01'])
);

// 9c. Jobbonärs-intjänande: PUBLIC_INCOME fortsätter efter 25 %-uttag och höjer pensionen i januari
$s9Pdo->exec('UPDATE accounts SET is_active = 0 WHERE id IN (1, 3)');
$s9Pdo->exec('UPDATE accounts SET is_active = 1 WHERE id = 2');
$s9Svc->saveAccountPlan($s9Ctx, 2, [
    'pension_category' => 'PUBLIC', 'pension_subtype' => 'INCOME_PENSION',
    'expected_annual_return_pct' => '0.00', 'payout_duration_type' => 'LIFETIME',
    'contribution_mode' => 'PUBLIC_INCOME',
    'payout_schedule' => [
        ['start_month' => '2027-01', 'payout_pct' => 25],
    ],
]);
$p9Jobb = $s9Svc->getProjection(1, 1, 2027, 2029, null, '2027-01');
$m9Jobb = array_column($p9Jobb['monthly_series'], 'public_sek', 'ym');
$acc9Jobb = $p9Jobb['accounts_plan'][0];
$assert(
    $acc9Jobb['effective_contribution_end_month'] === '2028-12'
        && DecimalMath::compare($acc9Jobb['projected_contributions_total_sek'], '200000.00', 2) > 0
        && DecimalMath::compare($m9Jobb['2028-01'], $m9Jobb['2027-12'], 2) > 0
        && DecimalMath::compare($m9Jobb['2029-01'], $m9Jobb['2028-12'], 2) > 0,
    sprintf('Jobbonär 25%% + PUBLIC_INCOME t.o.m. 2028-12: inbet=%s kr, omräkning höjer 2027-12 (%s) -> 2028-01 (%s) -> 2029-01 (%s)', $acc9Jobb['projected_contributions_total_sek'], $m9Jobb['2027-12'], $m9Jobb['2028-01'], $m9Jobb['2029-01'])
);

// 9d. Validering av payout_schedule (ogiltig %, dubblettmånad, icke-PUBLIC)
$badPctThrown = false;
try {
    $s9Svc->saveAccountPlan($s9Ctx, 2, [
        'pension_category' => 'PUBLIC', 'pension_subtype' => 'INCOME_PENSION',
        'expected_annual_return_pct' => '0.00', 'payout_duration_type' => 'LIFETIME',
        'payout_schedule' => [['start_month' => '2027-01', 'payout_pct' => 33]],
    ]);
} catch (\InvalidArgumentException) {
    $badPctThrown = true;
}
$dupMonthThrown = false;
try {
    $s9Svc->saveAccountPlan($s9Ctx, 2, [
        'pension_category' => 'PUBLIC', 'pension_subtype' => 'INCOME_PENSION',
        'expected_annual_return_pct' => '0.00', 'payout_duration_type' => 'LIFETIME',
        'payout_schedule' => [
            ['start_month' => '2027-01', 'payout_pct' => 25],
            ['start_month' => '2027-01', 'payout_pct' => 100],
        ],
    ]);
} catch (\InvalidArgumentException) {
    $dupMonthThrown = true;
}
$nonPublicThrown = false;
try {
    $s9Svc->saveAccountPlan($s9Ctx, 2, [
        'pension_category' => 'OCCUPATIONAL', 'pension_subtype' => 'FUND',
        'expected_annual_return_pct' => '2.00', 'payout_duration_type' => 'LIFETIME',
        'payout_schedule' => [['start_month' => '2027-01', 'payout_pct' => 25]],
    ]);
} catch (\InvalidArgumentException) {
    $nonPublicThrown = true;
}
$planApiSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/pension/plan.php');
$accPlanApiSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/pension/account-plan.php');
$assert(
    $badPctThrown && $dupMonthThrown && $nonPublicThrown
        && str_contains($planApiSrc, 'account-plan.php')
        && str_contains($accPlanApiSrc, '422'),
    'Validering: 33 %, dubblettmånad och icke-PUBLIC avvisas med InvalidArgumentException (422 i plan.php)'
);

// 9e. Importskydd: PENSION_SNAPSHOT-återimport skriver ALDRIG över payout_schedule_json
$s9Disp = new \MinEkonomi\Services\Import\CanonicalImportDispatcher($s9Pdo);
$s9Disp->dispatchMinPensionSnapshot($s9Ctx, [[
    'target_account_id'           => 2,
    'institution'                 => 'Pensionsmyndigheten',
    'product_name'                => 'Inkomstpension',
    'pension_category'            => 'PUBLIC',
    'pension_subtype'             => 'INCOME_PENSION',
    'capital_sek'                 => '2100000.00',
    'value_date'                  => '2027-01-02',
    'agreed_payout_start_month'   => '2035-01',
    'agreed_payout_duration_type' => 'LIFETIME',
    'funds'                       => [],
]], ['filename' => 'pub_reimport.pdf', 'source_name' => 'minPension']);
$schedAfter = $s9Pdo->query('SELECT payout_schedule_json FROM pension_account_plans WHERE account_id = 2')->fetchColumn();
$decodedAfter = PensionPayoutProjectionService::decodePayoutSchedule($schedAfter);
$assert(
    count($decodedAfter) === 1 && $decodedAfter[0]['start_month'] === '2027-01' && $decodedAfter[0]['payout_pct'] === 25,
    'PENSION_SNAPSHOT-återimport bevarade payout_schedule_json oförändrat'
);

echo "\n=== 10. Regressionstest: följsamhetsindexering & real deflatering för Allmän pension (v2.24.4) ===\n";
$s10Pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$s10Pdo->exec("
    CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);
    CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, display_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE family_memberships (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'FAMILY_ADMIN', is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(family_id, user_id));
    CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_category TEXT NOT NULL,
        owner_user_id INTEGER NULL, institution TEXT NOT NULL, display_name TEXT NOT NULL,
        account_number_masked TEXT NULL, opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
        opening_balance_date TEXT NULL, include_in_net_worth INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE account_access_grants (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        granted_to_user_id INTEGER NOT NULL, granted_by_user_id INTEGER NOT NULL, access_level TEXT NOT NULL DEFAULT 'READ_ONLY',
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, account_id, granted_to_user_id)
    );
    CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL, balance_sek TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'MANUAL', import_batch_id INTEGER NULL, note TEXT NULL
    );
    CREATE TABLE pension_account_plans (
        account_id INTEGER PRIMARY KEY, family_id INTEGER NOT NULL, pension_category TEXT NOT NULL DEFAULT 'OCCUPATIONAL',
        pension_subtype TEXT NOT NULL DEFAULT 'FUND', expected_annual_return_pct TEXT NOT NULL DEFAULT '2.10',
        payout_start_month TEXT NULL, payout_duration_type TEXT NOT NULL DEFAULT 'LIFETIME',
        payout_duration_years INTEGER NULL, divisor_override TEXT NULL, fixed_monthly_payout_sek TEXT NULL,
        is_tax_free_payout INTEGER NOT NULL DEFAULT 0, contribution_mode TEXT NOT NULL DEFAULT 'NONE',
        contribution_monthly_sek TEXT NULL, contribution_salary_pct TEXT NULL,
        contribution_end_month TEXT NULL, target_monthly_pension_sek TEXT NULL,
        payout_schedule_json TEXT NULL,
        capital_fee_pct TEXT NOT NULL DEFAULT '0.000', fixed_annual_fee_sek TEXT NOT NULL DEFAULT '0.00',
        has_repayment_protection INTEGER NOT NULL DEFAULT 1, forecast_rate_pct TEXT NULL,
        guaranteed_monthly_sek TEXT NULL, payout_events_json TEXT NULL,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE pension_user_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
        birth_month TEXT NULL, monthly_gross_salary_sek TEXT NULL, work_end_month TEXT NULL,
        ibb_sek TEXT NOT NULL DEFAULT '86600.00', estimated_tax_rate_pct TEXT NULL,
        display_mode TEXT NOT NULL DEFAULT 'REAL', inflation_rate_pct TEXT NOT NULL DEFAULT '2.00',
        slr_rate_pct TEXT NOT NULL DEFAULT '2.50', target_retirement_age INTEGER NULL,
        municipal_tax_rate_pct TEXT NOT NULL DEFAULT '32.40', state_tax_threshold_sek TEXT NOT NULL DEFAULT '643100.00',
        pbb_sek TEXT NOT NULL DEFAULT '59600.00',
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, user_id)
    );
    CREATE TABLE investment_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, is_quarantined INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE position_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, family_asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0.000000', avg_cost_sek TEXT NOT NULL DEFAULT '0.000000', market_price_native TEXT NOT NULL DEFAULT '0.000000', fx_rate TEXT NOT NULL DEFAULT '1.000000', market_value_sek TEXT NOT NULL DEFAULT '0.00', unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00', import_batch_id INTEGER NULL);
    CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
");
$s10Pdo->exec("
    INSERT INTO families (id, name) VALUES (1, 'Familj S10');
    INSERT INTO users (id, email, display_name) VALUES (1, 's10@test.local', 'Test S10');
    INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1);
    INSERT INTO accounts (id, family_id, account_category, owner_user_id, institution, display_name, opening_balance_sek, opening_balance_date, is_active) VALUES
        (1, 1, 'PENSION', 1, 'Pensionsmyndigheten', 'Inkomstpension', '4033114.00', '2027-01-01', 1),
        (2, 1, 'PENSION', 1, 'Pensionsmyndigheten', 'Premiepension', '688941.00', '2027-01-01', 1);
    INSERT INTO pension_user_profiles (family_id, user_id, birth_month, monthly_gross_salary_sek, work_end_month, ibb_sek, display_mode, inflation_rate_pct, slr_rate_pct, municipal_tax_rate_pct, state_tax_threshold_sek, pbb_sek)
    VALUES (1, 1, '1963-06', '50000.00', '2027-05', '86600.00', 'REAL', '2.00', '2.50', '32.40', '643100.00', '59600.00');
");
$s10Ctx = new TenantContext(1, 's10@test.local', 'Test S10', false, 1, 'Familj S10', 'FAMILY_ADMIN', 120, 'csrf-s10');
$s10Svc = new PensionPayoutProjectionService($s10Pdo);
$s10Svc->saveAccountPlan($s10Ctx, 1, [
    'pension_category'           => 'PUBLIC',
    'pension_subtype'            => 'INCOME_PENSION',
    'expected_annual_return_pct' => '3.00',
    'payout_duration_type'       => 'LIFETIME',
    'divisor_override'           => '18.43',
    'contribution_mode'          => 'PUBLIC_INCOME',
    'payout_schedule'            => [
        ['start_month' => '2027-06', 'payout_pct' => 25],
        ['start_month' => '2028-06', 'payout_pct' => 100],
    ],
]);
$s10Svc->saveAccountPlan($s10Ctx, 2, [
    'pension_category'           => 'PUBLIC',
    'pension_subtype'            => 'PREMIUM_PENSION',
    'expected_annual_return_pct' => '5.00',
    'payout_start_month'         => '2027-06',
    'payout_duration_type'       => 'LIFETIME',
    'divisor_override'           => '23.00',
    'contribution_mode'          => 'NONE',
]);

// 10a. Endast Inkomstpension
$s10Pdo->exec('UPDATE accounts SET is_active = 0 WHERE id = 2');
$p10Inc = $s10Svc->getProjection(1, 1, 2027, 2052, null, '2027-01', 'REAL');
$m10Inc = array_column($p10Inc['monthly_series'], 'public_sek', 'ym');
$inc2028 = (float) $m10Inc['2028-06'];
$inc2052 = (float) $m10Inc['2052-06'];
$inc2912 = (float) $m10Inc['2029-12'];
$inc3001 = (float) $m10Inc['2030-01'];
$assert(
    $inc2052 >= 15000.0 && $inc2052 <= 21000.0 && $inc2052 < $inc2028,
    sprintf('10a: Inkomstpension 2052-06 (realt)=%.2f kr/mån (spann 15 000–21 000, svagt sjunkande från 2028-06=%.2f)', $inc2052, $inc2028)
);
$assert(
    $inc3001 <= $inc2912 && abs($inc3001 - $inc2912) / max(1.0, $inc2912) < 0.01,
    sprintf('10b: Ingen felaktig januari-omräkning efter work_end_month (2029-12=%.2f -> 2030-01=%.2f)', $inc2912, $inc3001)
);

// 10c. Endast Premiepension
$s10Pdo->exec('UPDATE accounts SET is_active = 0 WHERE id = 1');
$s10Pdo->exec('UPDATE accounts SET is_active = 1 WHERE id = 2');
$p10Ppm = $s10Svc->getProjection(1, 1, 2027, 2052, null, '2027-01', 'REAL');
$m10Ppm = array_column($p10Ppm['monthly_series'], 'public_sek', 'ym');
$ppm2027 = (float) $m10Ppm['2027-06'];
$ppm2052 = (float) $m10Ppm['2052-06'];
$assert(
    $ppm2052 >= 4500.0 && $ppm2052 <= 6000.0 && $ppm2052 > $ppm2027,
    sprintf('10c: Premiepension 2052-06 (realt)=%.2f kr/mån (spann 4 500–6 000, från 2027-06=%.2f)', $ppm2052, $ppm2027)
);

// 10d. Total Allmän pension kombinerat
$s10Pdo->exec('UPDATE accounts SET is_active = 1 WHERE id IN (1, 2)');
$p10All = $s10Svc->getProjection(1, 1, 2027, 2052, null, '2027-01', 'REAL');
$m10All = array_column($p10All['monthly_series'], 'public_sek', 'ym');
$all2052 = (float) $m10All['2052-06'];
$assert(
    $all2052 >= 20000.0 && $all2052 <= 27000.0,
    sprintf('10d: Total Allmän pension 2052-06 (realt)=%.2f kr/mån (spann 20 000–27 000)', $all2052)
);

echo "\n====================================\n";
echo "RESULTAT: {$passed} OK, {$failed} FAIL\n";
echo "====================================\n";
exit($failed > 0 ? 1 : 0);
