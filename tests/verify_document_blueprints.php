<?php

declare(strict_types=1);

/**
 * Verifieringstest för generell, självlärande dokumentmall-arkitektur (v2.20.0):
 *   1. Lär-loop: analyze_document_template -> MISMATCH -> refine_template (krypterad source_document_enc)
 *      -> VERIFIED (bcmath) -> spara PII-fri mall -> commit PENSION_SNAPSHOT (saldo + fond) ->
 *      source_document_enc = NULL -> rollback.
 *   2. Återanvändning av sparad mall + textlös Microsoft: Print To PDF med UTF-16BE /Title:
 *      lokal signaturmatchning -> extract_document_rows med blueprint_json -> paus i gate -> cancel -> NULL.
 *   3. Global mallpublicering (SYSTEM_ADMIN) & strikt Tenant-isolering mellan Familj 1 och Familj 2.
 *
 * Kör med: php -d extension=pdo_sqlite tests/verify_document_blueprints.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Import\BankImportService;
use MinEkonomi\Services\Import\DocumentTemplateService;
use MinEkonomi\Services\Import\GlobalImportProfileService;
use MinEkonomi\Services\Import\PdfMetadataReader;
use MinEkonomi\Services\Import\UniversalImportGate;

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

$tmpStorage = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'min_ekonomi_bp_' . bin2hex(random_bytes(5));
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
        'api_base_url'              => 'https://api.mindstudio.ai/developer/v2',
        'api_key'                   => 'test-key',
        'app_id'                    => 'test-app',
        'import_auto_confidence'    => 90,
        'extract_max_file_bytes'    => 10 * 1024 * 1024,
        'workflows'                 => [
            'categorize_batch'          => 'categorize_batch',
            'analyze_import_format'     => 'analyze_import_format',
            'extract_document_rows'     => 'extract_document_rows',
            'analyze_document_template' => 'analyze_document_template',
        ],
        'timeout_seconds'           => 30,
        'long_timeout_seconds'      => 60,
        'fallback_usd_sek_rate'     => 10.50,
    ],
]);

function makeUtf16BeHexTitle(string $title): string
{
    $utf16 = mb_convert_encoding($title, 'UTF-16BE', 'UTF-8');
    return '<FEFF' . strtoupper(bin2hex($utf16)) . '>';
}

function makeUtf16BeLiteralTitle(string $title): string
{
    $utf16 = "\xFE\xFF" . mb_convert_encoding($title, 'UTF-16BE', 'UTF-8');
    $escaped = '';
    $len = strlen($utf16);
    for ($i = 0; $i < $len; $i++) {
        $ch = $utf16[$i];
        if ($ch === '(' || $ch === ')' || $ch === '\\') {
            $escaped .= '\\' . $ch;
        } else {
            $escaped .= $ch;
        }
    }
    return '(' . $escaped . ')';
}

function buildTextlessPrintPdf(string $titleEncoded, string $path): void
{
    $pdf = "%PDF-1.7\n"
        . "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
        . "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
        . "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>\nendobj\n"
        . "4 0 obj\n<< /Producer (Microsoft: Print To PDF) /Title {$titleEncoded} >>\nendobj\n"
        . "trailer\n<< /Size 5 /Root 1 0 R /Info 4 0 R >>\n%%EOF\n";
    file_put_contents($path, $pdf);
}

echo "=== 0. PdfMetadataReader (UTF-16BE hex & parenteser) ===\n";
$hexPdfPath = $tmpStorage . '/tmp_uploads/hex_title.pdf';
buildTextlessPrintPdf(makeUtf16BeHexTitle('Intjänat — Tjänstepension (minPension)'), $hexPdfPath);
$assert(
    PdfMetadataReader::readTitleFromFile($hexPdfPath) === 'Intjänat — Tjänstepension (minPension)',
    'PdfMetadataReader avkodar UTF-16BE hex-sträng inkl. åäö och tankstreck'
);

$litPdfPath = $tmpStorage . '/tmp_uploads/lit_title.pdf';
buildTextlessPrintPdf(makeUtf16BeLiteralTitle('Tjänstepension - minPension (Utskrift)'), $litPdfPath);
$assert(
    PdfMetadataReader::readTitleFromFile($litPdfPath) === 'Tjänstepension - minPension (Utskrift)',
    'PdfMetadataReader avkodar UTF-16BE parentes-sträng med nästlade/escapade parenteser'
);

// Setup SQLite in-memory schema
$pdo = createBlueprintTestDb();
Database::setConnection($pdo);
$crypto = new CryptoService();

$pdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'Familj Ett', 'fam-ett'), (2, 'Familj Två', 'fam-tva')");
$pdo->exec("INSERT INTO users (id, email, display_name, is_active, is_system_admin) VALUES (1, 'admin1@test.local', 'Admin Ett', 1, 1), (2, 'admin2@test.local', 'Admin Två', 1, 0)");
$pdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1), (2, 2, 'FAMILY_ADMIN', 1)");
$pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2027-01-01', '10.500000')");

$ctxFam1Sys = new TenantContext(1, 'admin1@test.local', 'Admin Ett', true, 1, 'Familj Ett', 'FAMILY_ADMIN', 120, 'csrf-1');
$ctxFam2 = new TenantContext(2, 'admin2@test.local', 'Admin Två', false, 2, 'Familj Två', 'FAMILY_ADMIN', 120, 'csrf-2');

echo "\n=== 1. Lär-loop: analyze_document_template -> MISMATCH -> refine_template -> VERIFIED -> commit -> rollback ===\n";

$callLog = [];
$mockAi = new MindStudioClient($pdo, static function (string $path, array $payload) use (&$callLog): array {
    $wf = (string) ($payload['workflow'] ?? '');
    $vars = is_array($payload['variables'] ?? null) ? $payload['variables'] : [];
    $callLog[] = ['workflow' => $wf, 'variables' => $vars];

    if ($wf === 'analyze_document_template') {
        $feedback = (string) ($vars['user_feedback'] ?? '');
        if ($feedback === '') {
            // Första analysen tar avsiktligt fel belopp (Summa inbetald pension) och smyger in PII i reglerna
            return [
                'success'     => true,
                'model'       => 'claude-sonnet-4',
                'billingCost' => '$0.006500',
                'usage'       => ['tokensIn' => 1800, 'tokensOut' => 620],
                'result'      => [
                    'document_template_result' => [
                        'source_name'        => 'minPension',
                        'target_domain'      => 'PENSION_SNAPSHOT',
                        'pension_category'   => 'OCCUPATIONAL',
                        'document_total_sek' => '1100000.00',
                        'confidence_pct'     => 78,
                        'uncertainties'      => ['Osäker på vilken beloppsrad som ska läsas.'],
                        'summary'            => 'Första analys av tjänstepensionsrapport.',
                        'blueprint'          => [
                            'template_name'      => 'minPension — Tjänstepension (konto 9159-123.456-4)',
                            'source_name'        => 'minPension',
                            'target_domain'      => 'PENSION_SNAPSHOT',
                            'document_signature' => [
                                'title_contains'    => ['Tjänstepension', 'minPension'],
                                'filename_contains' => ['minpension'],
                                'visual_markers'    => ['Intjänat kapital', 'Placering i fonder'],
                            ],
                            'extraction_rules'   => [
                                'Läs Summa inbetald pension (t.ex. 1 234 567 kr) för personnummer 19800101-1234.',
                            ],
                            'ignore_rules'       => [
                                'Ignorera sidfötter och Övriga innehav.',
                            ],
                        ],
                        'pension_accounts'   => [
                            [
                                'institution'        => 'Alecta',
                                'product_name'       => 'ITP2 Ålderspension',
                                'account_identifier' => 'ALECTA-SYNTH-001',
                                'pension_category'   => 'OCCUPATIONAL',
                                'pension_subtype'    => 'DEFINED_BENEFIT',
                                'capital_sek'        => '600000.00', // FEL belopp -> total 900k vs 1.1M!
                                'value_date'         => '2026-12-30',
                                'funds'              => [],
                            ],
                            [
                                'institution'        => 'SEB',
                                'product_name'       => 'Avtalspension ITPK',
                                'account_identifier' => 'SEB-SYNTH-002',
                                'pension_category'   => 'OCCUPATIONAL',
                                'pension_subtype'    => 'FUND',
                                'capital_sek'        => '300000.00',
                                'value_date'         => '2026-12-30',
                                'funds'              => [
                                    ['fund_name' => 'SEB Global Index Test', 'isin' => 'SE0009999991', 'value_sek' => '180000.00', 'units' => '1200.000000', 'nav_price' => '150.000000', 'value_date' => '2026-12-30'],
                                    ['fund_name' => 'SEB Sverige Index Test', 'isin' => 'SE0009999992', 'value_sek' => '120000.00', 'units' => '600.000000', 'nav_price' => '200.000000', 'value_date' => '2026-12-30'],
                                ],
                            ],
                        ],
                    ],
                ],
            ];
        }

        // Förfining med svensk user_feedback -> exakta belopp som klarar bcmath-kontrollen!
        return [
            'success'     => true,
            'model'       => 'claude-sonnet-4',
            'billingCost' => '$0.005200',
            'usage'       => ['tokensIn' => 2100, 'tokensOut' => 640],
            'result'      => [
                'document_template_result' => [
                    'source_name'        => 'minPension',
                    'target_domain'      => 'PENSION_SNAPSHOT',
                    'pension_category'   => 'OCCUPATIONAL',
                    'document_total_sek' => '1100000.00',
                    'confidence_pct'     => 96,
                    'uncertainties'      => [],
                    'summary'            => 'Förfinad extraktion av 2 tjänstepensionsförsäkringar.',
                    'blueprint'          => [
                        'template_name'      => 'minPension — Tjänstepension',
                        'source_name'        => 'minPension',
                        'target_domain'      => 'PENSION_SNAPSHOT',
                        'document_signature' => [
                            'title_contains'    => ['Tjänstepension', 'minPension'],
                            'filename_contains' => ['minpension'],
                            'visual_markers'    => ['Intjänat kapital', 'Placering i fonder'],
                        ],
                        'extraction_rules'   => [
                            "Använd alltid 'Intjänat kapital' som capital_sek, aldrig 'Summa inbetald pension'.",
                            'Hämta bolagsnamnet från rubriken ovanför försäkringsnumret.',
                            'Ignorera aldrig fondtabellen under Placering i fonder.',
                        ],
                        'ignore_rules'       => [
                            "Ignorera 'Övriga innehav', sidnummer och webbläsarsidfötter.",
                        ],
                    ],
                    'pension_accounts'   => [
                        [
                            'institution'                  => 'Alecta',
                            'product_name'                 => 'ITP2 Ålderspension',
                            'account_identifier'           => 'ALECTA-SYNTH-001',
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
                            'institution'                  => 'SEB',
                            'product_name'                 => 'Avtalspension ITPK',
                            'account_identifier'           => 'SEB-SYNTH-002',
                            'pension_category'             => 'OCCUPATIONAL',
                            'pension_subtype'              => 'FUND',
                            'capital_sek'                  => '300000.00',
                            'value_date'                   => '2026-12-30',
                            'agreed_payout_start_month'    => '2028-07',
                            'agreed_payout_duration_type'  => 'FIXED_YEARS',
                            'agreed_payout_duration_years' => 5,
                            'funds'                        => [
                                ['fund_name' => 'SEB Global Index Test', 'isin' => 'SE0009999991', 'value_sek' => '180000.00', 'units' => '1200.000000', 'nav_price' => '150.000000', 'value_date' => '2026-12-30'],
                                ['fund_name' => 'SEB Sverige Index Test', 'isin' => 'SE0009999992', 'value_sek' => '120000.00', 'units' => '600.000000', 'nav_price' => '200.000000', 'value_date' => '2026-12-30'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    // extract_document_rows (snabb väg med känd mall)
    return [
        'success'     => true,
        'model'       => 'gemini-2.5-flash',
        'billingCost' => '$0.001100',
        'usage'       => ['tokensIn' => 950, 'tokensOut' => 410],
        'result'      => [
            'extracted_document_result' => [
                'source_name'        => 'minPension',
                'target_domain'      => 'PENSION_SNAPSHOT',
                'document_total_sek' => '1120000.00',
                'confidence_pct'     => 99,
                'pension_accounts'   => [
                    [
                        'institution'        => 'Alecta',
                        'product_name'       => 'ITP2 Ålderspension',
                        'account_identifier' => 'ALECTA-SYNTH-001',
                        'pension_category'   => 'OCCUPATIONAL',
                        'pension_subtype'    => 'DEFINED_BENEFIT',
                        'capital_sek'        => '810000.00',
                        'value_date'         => '2027-01-01',
                        'funds'              => [],
                    ],
                    [
                        'institution'        => 'SEB',
                        'product_name'       => 'Avtalspension ITPK',
                        'account_identifier' => 'SEB-SYNTH-002',
                        'pension_category'   => 'OCCUPATIONAL',
                        'pension_subtype'    => 'FUND',
                        'capital_sek'        => '310000.00',
                        'value_date'         => '2027-01-01',
                        'funds'              => [
                            ['fund_name' => 'SEB Global Index Test', 'isin' => 'SE0009999991', 'value_sek' => '186000.00', 'units' => '1200.000000', 'nav_price' => '155.000000', 'value_date' => '2027-01-01'],
                            ['fund_name' => 'SEB Sverige Index Test', 'isin' => 'SE0009999992', 'value_sek' => '124000.00', 'units' => '600.000000', 'nav_price' => '206.666667', 'value_date' => '2027-01-01'],
                        ],
                    ],
                ],
            ],
        ],
    ];
});

$gate = new UniversalImportGate($pdo, $crypto, $mockAi);

$pdf1 = $tmpStorage . '/tmp_uploads/rapport_v1.pdf';
buildTextlessPrintPdf(makeUtf16BeHexTitle('Tjänstepension — minPension'), $pdf1);

$res1 = $gate->processUpload($ctxFam1Sys, $pdf1, 'rapport_v1.pdf');
$assert(!is_file($pdf1), 'Original-PDF raderades omedelbart från disk');
$assert(($callLog[0]['workflow'] ?? '') === 'analyze_document_template', 'Nytt dokument anropade analyze_document_template');
$assert(($res1['status'] ?? '') === 'NEEDS_CONFIRMATION', 'Pausar alltid i Universal Pre-Import Gate');
$assert(($res1['blueprint_source'] ?? '') === 'NEW_PROPOSED', 'blueprint_source = NEW_PROPOSED');
$assert(($res1['balance_check']['status'] ?? '') === 'MISMATCH', 'bcmath-kontrollen flaggade MISMATCH vid avvikande dokumentsumma (900k vs 1.1M)');

$bp1Json = json_encode($res1['blueprint'] ?? [], JSON_UNESCAPED_UNICODE) ?: '';
$assert(
    !str_contains($bp1Json, '9159-123.456-4')
    && !str_contains($bp1Json, '19800101-1234')
    && !str_contains($bp1Json, '1 234 567'),
    'PII-tvätt rensade kontonummer, personnummer och stora kundbelopp ur föreslagen mall'
);

$usage1 = $pdo->query("SELECT workflow_type FROM ai_usage_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
$assert($usage1 === 'ANALYZE_DOCUMENT_TEMPLATE', 'ai_usage_logs loggade ANALYZE_DOCUMENT_TEMPLATE');

$sessRow1 = $pdo->query("SELECT source_document_enc FROM import_staging_sessions WHERE id = " . (int) $res1['staging_session_id'])->fetch();
$assert(!empty($sessRow1['source_document_enc']) && !str_contains((string) $sessRow1['source_document_enc'], '%PDF-'), 'source_document_enc lagrades krypterat per tenant i DB');

// Kör refine_template via krypterad source_document_enc
$refRes = $gate->refineDocumentTemplate($ctxFam1Sys, (string) $res1['staging_token'], [
    'blueprint'     => $res1['blueprint'],
    'user_feedback' => "Använd 'Intjänat kapital' som belopp, inte 'Summa inbetald pension'.",
]);
$assert(($callLog[1]['workflow'] ?? '') === 'analyze_document_template', 'refine_template anropade analyze_document_template');
$assert(str_contains((string) ($callLog[1]['variables']['user_feedback'] ?? ''), 'Intjänat kapital'), 'user_feedback skickades till AI vid mallförfining');
$assert(($refRes['blueprint_source'] ?? '') === 'REFINED', 'blueprint_source = REFINED efter förfining');
$assert(($refRes['balance_check']['status'] ?? '') === 'VERIFIED', 'bcmath-kontrollen blev VERIFIED efter förfining (fondsumma + dokumentsumma stämmer)');
$assert(($refRes['pension_accounts'][0]['agreed_payout_start_month'] ?? '') === '2028-06', 'Svensk månad "2028, juni" normaliserades till 2028-06');

// Commit med save_blueprint = true
$decisions = [];
foreach ($refRes['unknown_accounts'] as $ua) {
    $decisions[$ua['account_key']] = [
        'action'           => 'CREATE_NEW',
        'account_key'      => $ua['account_key'],
        'bidx'             => $ua['bidx'],
        'label_masked'     => $ua['label_masked'],
        'display_name'     => $ua['suggested_display_name'],
        'institution'      => $ua['suggested_institution'],
        'account_category' => 'PENSION',
        'owner_user_id'    => 1,
    ];
}

$commitRes = $gate->confirmStagingSession($ctxFam1Sys, (string) $res1['staging_token'], [
    'source_name'        => 'minPension',
    'target_domain'      => 'PENSION_SNAPSHOT',
    'document_total_sek' => '1100000.00',
    'save_blueprint'     => true,
    'blueprint'          => $refRes['blueprint'],
    'account_decisions'  => $decisions,
    'pension_accounts'   => $refRes['pension_accounts'],
]);
$assert(($commitRes['status'] ?? '') === 'COMMITTED', 'Commit slutfördes');
$assert(($commitRes['profile_saved'] ?? false) === true && !empty($commitRes['import_profile_id']), 'Verifierad dokumentmall sparades och länkades till batch');
$assert((int) ($commitRes['balance_snapshots_saved'] ?? 0) === 1, '1 saldokonto sparades (Alecta)');
$assert((int) ($commitRes['position_snapshots_saved'] ?? 0) === 2, '2 fondpositioner sparades (SEB)');
$assert((int) ($commitRes['plans_created'] ?? 0) === 2, '2 pension_account_plans förifylldes');

$savedProfileId = (int) $commitRes['import_profile_id'];
$savedProfRow = $pdo->query("SELECT family_id, file_kind, target_domain, is_verified, profile_json FROM import_profiles WHERE id = {$savedProfileId}")->fetch();
$assert(
    is_array($savedProfRow)
    && (int) $savedProfRow['family_id'] === 1
    && $savedProfRow['file_kind'] === 'PDF_AI'
    && $savedProfRow['target_domain'] === 'PENSION_SNAPSHOT'
    && (int) $savedProfRow['is_verified'] === 1,
    'import_profiles har korrekt family_id, PDF_AI, PENSION_SNAPSHOT och is_verified=1'
);

$batchRow = $pdo->query("SELECT import_profile_id FROM import_batches WHERE id = " . (int) $commitRes['batch_id'])->fetch();
$assert((int) ($batchRow['import_profile_id'] ?? 0) === $savedProfileId, 'import_batches.import_profile_id länkad till sparad dokumentmall');

$sessAfterCommit = $pdo->query("SELECT status, payload_enc, source_document_enc FROM import_staging_sessions WHERE id = " . (int) $res1['staging_session_id'])->fetch();
$assert(
    ($sessAfterCommit['status'] ?? '') === 'COMMITTED'
    && ($sessAfterCommit['payload_enc'] ?? 'x') === ''
    && $sessAfterCommit['source_document_enc'] === null,
    'source_document_enc sattes till NULL direkt vid commit'
);

$priceCnt = (int) $pdo->query("SELECT COUNT(*) FROM daily_prices WHERE source = 'MINPENSION_SNAPSHOT'")->fetchColumn();
$assert($priceCnt === 2, '2 fondkurser sparades i daily_prices med source=MINPENSION_SNAPSHOT');

// Rollback verifiering
$rbRes = (new BankImportService($pdo))->rollbackBatch($ctxFam1Sys, (int) $commitRes['batch_id']);
$assert(
    ($rbRes['status'] ?? '') === 'ROLLED_BACK'
    && (int) ($rbRes['deleted_balance_snapshots'] ?? 0) === 1
    && (int) ($rbRes['deleted_position_snapshots'] ?? 0) === 2,
    'One-click rollback raderade både saldo- och fondpositionssnapshots rent'
);

echo "\n=== 2. Återanvändning av sparad mall + textlös Microsoft: Print To PDF (UTF-16BE /Title) ===\n";
$pdf2 = $tmpStorage . '/tmp_uploads/ny_utskrift.pdf';
buildTextlessPrintPdf(makeUtf16BeLiteralTitle('Tjänstepension - minPension (Utskrift)'), $pdf2);

$callCountBefore = count($callLog);
$res2 = $gate->processUpload($ctxFam1Sys, $pdf2, 'utskrift_2027.pdf');
$assert(count($callLog) === $callCountBefore + 1, 'Exakt 1 AI-anrop gjordes för matchad mall');
$assert(($callLog[$callCountBefore]['workflow'] ?? '') === 'extract_document_rows', 'Matchad mall routades lokalt till snabb extract_document_rows (inte analyze_document_template)');
$assert(!empty($callLog[$callCountBefore]['variables']['blueprint_json']), 'blueprint_json skickades med till extract_document_rows');
$assert(($res2['blueprint_source'] ?? '') === 'MATCHED_PROFILE' && ($res2['match_reason'] ?? '') === 'PDF_TITLE', 'Lokal PDF_TITLE-matchning träffade sparad mall');
$assert(($res2['status'] ?? '') === 'NEEDS_CONFIRMATION', 'Pausar alltid för manuell granskning även vid känd mall');
$assert(count($res2['known_accounts'] ?? []) === 2 && count($res2['unknown_accounts'] ?? []) === 0, 'Båda pensionskontona auto-matchades via Blind Index per pensionsbolag (Alecta & SEB)');

$usage2 = $pdo->query("SELECT workflow_type FROM ai_usage_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
$assert($usage2 === 'EXTRACT_DOCUMENT_ROWS', 'ai_usage_logs loggade EXTRACT_DOCUMENT_ROWS');

$gate->cancelStagingSession($ctxFam1Sys, (string) $res2['staging_token']);
$sessAfterCancel = $pdo->query("SELECT status, source_document_enc FROM import_staging_sessions WHERE id = " . (int) $res2['staging_session_id'])->fetch();
$assert(
    ($sessAfterCancel['status'] ?? '') === 'CANCELLED' && $sessAfterCancel['source_document_enc'] === null,
    'source_document_enc sattes till NULL direkt vid avbruten session'
);

echo "\n=== 3. Global mallpublicering (SYSTEM_ADMIN) & Tenant-isolering ===\n";
$globalSvc = new GlobalImportProfileService($pdo);
$promoted = $globalSvc->promoteFamilyProfile($ctxFam1Sys, $savedProfileId);
$globalProf = $promoted['profile'] ?? [];
$assert(
    ($promoted['action'] ?? '') === 'PUBLISHED'
    && array_key_exists('family_id', $globalProf)
    && $globalProf['family_id'] === null
    && ($globalProf['file_kind'] ?? '') === 'PDF_AI'
    && ($globalProf['target_domain'] ?? '') === 'PENSION_SNAPSHOT'
    && ($globalProf['profile_json']['blueprint_type'] ?? '') === 'DOCUMENT_BLUEPRINT'
    && !empty($globalProf['profile_json']['extraction_rules']),
    'GlobalImportProfileService publicerade dokumentmall med bevarade extraction_rules utan family_id'
);

// Familj 2 laddar upp matchande PDF -> ska träffa global mall lokalt utan att se Familj 1:s konton!
$pdf3 = $tmpStorage . '/tmp_uploads/fam2_print.pdf';
buildTextlessPrintPdf(makeUtf16BeHexTitle('Tjänstepension minPension 2027'), $pdf3);
$callCountBefore3 = count($callLog);
$res3 = $gate->processUpload($ctxFam2, $pdf3, 'fam2_rapport.pdf');

$assert(($callLog[$callCountBefore3]['workflow'] ?? '') === 'extract_document_rows', 'Familj 2 återanvände global dokumentmall lokalt (extract_document_rows)');
$assert(($res3['matched_profile_is_global'] ?? false) === true && (int) ($res3['matched_profile_id'] ?? 0) === (int) ($globalProf['id'] ?? -1), 'Familj 2 matchade den globala mallen');
$assert(count($res3['known_accounts'] ?? []) === 0 && count($res3['unknown_accounts'] ?? []) === 2, 'Tenant-isolering: 0 konton eller alias läckte från Familj 1 till Familj 2');

echo "\n=== 4. Flexibel svarsuppackning: template_analysis_result + extracted_document + alias ===\n";

$mockAliasAi = new MindStudioClient($pdo, static function (string $path, array $payload): array {
    $wf = (string) ($payload['workflow'] ?? '');
    if ($wf === 'analyze_document_template') {
        return [
            'success'     => true,
            'model'       => 'claude-sonnet-4',
            'billingCost' => '$0.004100',
            'usage'       => ['tokensIn' => 1400, 'tokensOut' => 450],
            'result'      => [
                'template_analysis_result' => [
                    'matched_profile_id' => null,
                    'blueprint'          => [
                        'template_name'      => 'minPension — Komplett översikt',
                        'source_name'        => 'minPension',
                        'target_domain'      => 'PENSION_SNAPSHOT',
                        'document_signature' => [
                            'title_contains'    => ['minPension'],
                            'filename_contains' => ['minpension'],
                            'visual_markers'    => ['Intjänat kapital'],
                        ],
                        'extraction_rules'   => ['Läs Intjänat kapital per försäkring.'],
                        'ignore_rules'       => ['Ignorera sidfötter.'],
                    ],
                    'extracted_document' => [
                        'snapshot_date'      => '2026-12-31',
                        'warnings'           => ['Kontrollera avrundning på premiepension.'],
                        'document_total_sek' => '1500000.00',
                        'pension_accounts'   => [
                            [
                                'institution'        => 'Pensionsmyndigheten',
                                'product_name'       => 'Inkomstpension',
                                'account_identifier' => 'PM-INK-001',
                                'pension_category'   => 'PUBLIC',
                                'pension_subtype'    => 'INCOME_PENSION',
                                'capital_sek'        => '1000000.00',
                                'funds'              => [],
                            ],
                            [
                                'institution'        => 'Pensionsmyndigheten',
                                'product_name'       => 'Premiepension',
                                'account_identifier' => 'PM-PREM-001',
                                'pension_category'   => 'PUBLIC',
                                'pension_subtype'    => 'PREMIUM_PENSION',
                                'capital_sek'        => '500000.00',
                                'funds'              => [
                                    [
                                        'fund_name' => 'AP7 Aktiefond Test',
                                        'isin'      => 'SE0009999995',
                                        'value_sek' => '500000.00',
                                        'units'     => '1000.000000',
                                        'nav_price' => '500.000000',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    // extract_document_rows: toppnivå + JSON-sträng med markdown-stängsel + document_date + warnings
    $jsonPayload = json_encode([
        'source_name'   => 'Skandiabanken',
        'target_domain' => 'ACCOUNT_BALANCES',
        'document_date' => '2026-12-31',
        'warnings'      => ['Exempelvarning via Output/markdown.'],
        'rows'          => [
            [
                'date'        => '2026-12-31',
                'description' => 'Sparkonto saldo',
                'balance'     => '125000.00',
            ],
        ],
    ], JSON_UNESCAPED_UNICODE);

    return [
        'success'     => true,
        'model'       => 'gemini-2.5-flash',
        'billingCost' => '$0.000900',
        'usage'       => ['tokensIn' => 600, 'tokensOut' => 180],
        'extracted_document_result' => "```json\n{$jsonPayload}\n```",
    ];
});

$extractorAlias = new \MinEkonomi\Services\Import\AiDocumentExtractor($mockAliasAi);
$aliasRes = $extractorAlias->analyzeAndExtractDocument(
    $ctxFam1Sys,
    base64_encode('%PDF-1.7 test'),
    'application/pdf',
    'PDF_AI',
    'minpension_alias.pdf',
    hash('sha256', 'alias-test-1')
);

$assert(($aliasRes['target_domain'] ?? '') === 'PENSION_SNAPSHOT', 'template_analysis_result: ärvde target_domain=PENSION_SNAPSHOT från blueprint');
$assert(($aliasRes['source_name'] ?? '') === 'minPension', 'template_analysis_result: ärvde source_name=minPension från blueprint');
$assert(($aliasRes['snapshot_date'] ?? '') === '2026-12-31' && ($aliasRes['document_date'] ?? '') === '2026-12-31', 'snapshot_date/document_date normaliserades identiskt');
$assert(in_array('Kontrollera avrundning på premiepension.', $aliasRes['uncertainties'] ?? [], true), 'warnings i extracted_document normaliserades till uncertainties');
$assert(count($aliasRes['pension_accounts'] ?? []) === 2 && ($aliasRes['pension_accounts'][0]['value_date'] ?? '') === '2026-12-31', 'pension_accounts ärvde value_date från snapshot_date');
$assert(($aliasRes['balance_check']['status'] ?? '') === 'VERIFIED', 'bcmath-kontroll verifierade template_analysis_result (1.5M == 1.5M)');

// Testa även toppnivå + markdown-stängsel + document_date via extractWithBlueprint
$topRes = $extractorAlias->extractWithBlueprint(
    $ctxFam1Sys,
    base64_encode('%PDF-1.7 top'),
    'application/pdf',
    'PDF_AI',
    'skandia_top.pdf',
    hash('sha256', 'alias-test-top'),
    ['source_name' => 'Skandiabanken', 'target_domain' => 'ACCOUNT_BALANCES', 'template_name' => 'Skandia Saldo']
);
$assert(($topRes['document_date'] ?? '') === '2026-12-31' && ($topRes['snapshot_date'] ?? '') === '2026-12-31', 'Toppnivå + markdown-stängsel: document_date normaliserades till snapshot_date');
$assert(in_array('Exempelvarning via Output/markdown.', $topRes['uncertainties'] ?? [], true), 'Toppnivå + markdown-stängsel: warnings normaliserades till uncertainties');

// Testa JSON-sträng under result.Output med markdown-stängsel
$mockOutputAi = new MindStudioClient($pdo, static function (string $path, array $payload): array {
    $inner = json_encode([
        'source_name'   => 'Avanza',
        'target_domain' => 'ACCOUNT_BALANCES',
        'document_date' => '2026-12-30',
        'warnings'      => ['Läst från result.Output.'],
        'rows'          => [['date' => '2026-12-30', 'description' => 'ISK saldo', 'balance' => '50000.00']],
    ], JSON_UNESCAPED_UNICODE);
    return [
        'success'     => true,
        'billingCost' => '$0.000500',
        'usage'       => ['tokensIn' => 400, 'tokensOut' => 120],
        'result'      => [
            'Output' => "Här kommer extraherad JSON:\n```json\n{$inner}\n```",
        ],
    ];
});
$outputRes = (new \MinEkonomi\Services\Import\AiDocumentExtractor($mockOutputAi))->extractWithBlueprint(
    $ctxFam1Sys,
    base64_encode('%PDF-1.7 out'),
    'application/pdf',
    'PDF_AI',
    'avanza_out.pdf',
    hash('sha256', 'alias-test-out'),
    ['source_name' => 'Avanza', 'target_domain' => 'ACCOUNT_BALANCES', 'template_name' => 'Avanza Saldo']
);
$assert(($outputRes['snapshot_date'] ?? '') === '2026-12-30' && in_array('Läst från result.Output.', $outputRes['uncertainties'] ?? [], true), 'result.Output med text + markdown-stängsel packades upp korrekt');

echo "\n=== 5. Diagnostik vid avklippt JSON & saknad nyckel ===\n";
$appErrLog = $tmpStorage . '/logs/app_errors.log';
$lastRunLog = $tmpStorage . '/logs/mindstudio_last_run.json';
@unlink($appErrLog);
@unlink($lastRunLog);

$mockTruncAi = new MindStudioClient($pdo, static function (): array {
    return [
        'success'     => true,
        'billingCost' => '$0.003000',
        'usage'       => ['tokensIn' => 1200, 'tokensOut' => 4096],
        'result'      => [
            'template_analysis_result' => "```json\n{\"blueprint\":{\"template_name\":\"Test 19800101-1234\"},\"extracted_document\":{\"pension_accounts\":[{\"institution\":\"Alecta\"",
        ],
    ];
});

$truncMsg = '';
try {
    (new \MinEkonomi\Services\Import\AiDocumentExtractor($mockTruncAi))->analyzeAndExtractDocument(
        $ctxFam1Sys,
        base64_encode('%PDF-1.7 truncated-bytes'),
        'application/pdf',
        'PDF_AI',
        'avklippt.pdf',
        hash('sha256', 'trunc-1')
    );
} catch (RuntimeException $e) {
    $truncMsg = $e->getMessage();
}

$assert(
    $truncMsg !== '' && str_contains($truncMsg, 'avklippt') && str_contains($truncMsg, 'Response Length'),
    'Avklippt JSON kastade tydligt svenskt felmeddelande med Response Length-tips'
);
$errLogContent = is_file($appErrLog) ? (string) file_get_contents($appErrLog) : '';
$lastRunContent = is_file($lastRunLog) ? (string) file_get_contents($lastRunLog) : '';
$assert(
    $errLogContent !== '' && str_contains($errLogContent, 'avklippt') && !str_contains($errLogContent, '19800101-1234'),
    'app_errors.log skapades vid avklippt JSON utan läckt personnummer'
);
$assert(
    $lastRunContent !== '' && str_contains($lastRunContent, '[BASE64_OMITTED:') && !str_contains($lastRunContent, '19800101-1234'),
    'mindstudio_last_run.json sparade PII-tvättad dump utan file_base64 och personnummer'
);

@unlink($appErrLog);
$mockMissingKeyAi = new MindStudioClient($pdo, static function (): array {
    return [
        'success'     => true,
        'billingCost' => '$0.000200',
        'usage'       => ['tokensIn' => 200, 'tokensOut' => 40],
        'result'      => [
            'unexpected_key' => 'hello',
        ],
    ];
});
$missingMsg = '';
try {
    (new \MinEkonomi\Services\Import\AiDocumentExtractor($mockMissingKeyAi))->analyzeAndExtractDocument(
        $ctxFam1Sys,
        base64_encode('%PDF-1.7 missing'),
        'application/pdf',
        'PDF_AI',
        'missing_key.pdf',
        hash('sha256', 'missing-1')
    );
} catch (RuntimeException $e) {
    $missingMsg = $e->getMessage();
}
$missingLogContent = is_file($appErrLog) ? (string) file_get_contents($appErrLog) : '';
$assert(
    $missingMsg !== '' && str_contains($missingMsg, 'saknar förväntad nyckel') && str_contains($missingMsg, 'unexpected_key'),
    'Saknad nyckel kastade tydligt svenskt felmeddelande med funna nycklar'
);
$assert(
    $missingLogContent !== '' && str_contains($missingLogContent, 'unexpected_key'),
    'Saknad nyckel loggades i app_errors.log'
);

echo "\n=== 6. Regressionstest: Database::reset() under AI-anrop + zlib-komprimerad source_document_enc ===\n";

$reconnectDbPath = $tmpStorage . '/reconnect_test.sqlite';
$reconnectDsn = 'sqlite:' . $reconnectDbPath;

$pdoOld = createBlueprintTestDb($reconnectDsn, DisconnectableSqlitePdo::class);
$pdoOld->exec("INSERT INTO families (id, name, slug) VALUES (1, 'Familj Reconnect', 'fam-rec')");
$pdoOld->exec("INSERT INTO users (id, email, display_name, is_active, is_system_admin) VALUES (1, 'rec@test.local', 'Rec Admin', 1, 0)");
$pdoOld->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1)");
$pdoOld->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2027-01-01', '10.500000')");
Database::setConnection($pdoOld);

$pdoFresh = null;
$pdoFresh2 = null;
$capturedRefineBase64 = '';
$reconnectCallNo = 0;

$mockReconnectAi = new MindStudioClient(null, static function (string $path, array $payload) use (
    &$pdoOld,
    &$pdoFresh,
    &$pdoFresh2,
    &$capturedRefineBase64,
    &$reconnectCallNo,
    $reconnectDsn
): array {
    $reconnectCallNo++;
    if ($reconnectCallNo === 1) {
        // Simulera att den gamla PDO-anslutningen dör under långt AI-anrop och ersätts efter Database::reset()
        $pdoOld->simulateDisconnect();
        Database::reset();
        $pdoFresh = new DisconnectableSqlitePdo($reconnectDsn, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdoFresh->exec('PRAGMA foreign_keys = ON');
        Database::setConnection($pdoFresh);

        return [
            'success'     => true,
            'model'       => 'claude-sonnet-4',
            'billingCost' => '$0.002100',
            'usage'       => ['tokensIn' => 900, 'tokensOut' => 300],
            'result'      => [
                'template_analysis_result' => [
                    'matched_profile_id' => null,
                    'blueprint'          => [
                        'template_name'      => 'Reconnect Testmall',
                        'source_name'        => 'minPension',
                        'target_domain'      => 'PENSION_SNAPSHOT',
                        'document_signature' => ['title_contains' => ['Reconnect'], 'filename_contains' => ['reconnect']],
                        'extraction_rules'   => ['Läs kapital.'],
                        'ignore_rules'       => [],
                    ],
                    'extracted_document' => [
                        'snapshot_date'      => '2027-01-01',
                        'warnings'           => [],
                        'document_total_sek' => '500000.00',
                        'pension_accounts'   => [
                            [
                                'institution'        => 'Alecta',
                                'product_name'       => 'ITP2 Test',
                                'account_identifier' => 'ALECTA-REC-1',
                                'pension_category'   => 'OCCUPATIONAL',
                                'pension_subtype'    => 'DEFINED_BENEFIT',
                                'capital_sek'        => '500000.00',
                                'funds'              => [],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    // Andra anropet (refine_template): simulera ny disconnect & fånga dekomprimerad file_base64
    $capturedRefineBase64 = (string) ($payload['variables']['file_base64'] ?? '');
    if ($pdoFresh instanceof DisconnectableSqlitePdo) {
        $pdoFresh->simulateDisconnect();
    }
    Database::reset();
    $pdoFresh2 = new DisconnectableSqlitePdo($reconnectDsn, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdoFresh2->exec('PRAGMA foreign_keys = ON');
    Database::setConnection($pdoFresh2);

    return [
        'success'     => true,
        'model'       => 'claude-sonnet-4',
        'billingCost' => '$0.001900',
        'usage'       => ['tokensIn' => 950, 'tokensOut' => 310],
        'result'      => [
            'template_analysis_result' => [
                'matched_profile_id' => null,
                'blueprint'          => [
                    'template_name'      => 'Reconnect Testmall v2',
                    'source_name'        => 'minPension',
                    'target_domain'      => 'PENSION_SNAPSHOT',
                    'document_signature' => ['title_contains' => ['Reconnect'], 'filename_contains' => ['reconnect']],
                    'extraction_rules'   => ['Läs alltid intjänat kapital.'],
                    'ignore_rules'       => [],
                ],
                'extracted_document' => [
                    'snapshot_date'      => '2027-01-01',
                    'warnings'           => [],
                    'document_total_sek' => '500000.00',
                    'pension_accounts'   => [
                        [
                            'institution'        => 'Alecta',
                            'product_name'       => 'ITP2 Test',
                            'account_identifier' => 'ALECTA-REC-1',
                            'pension_category'   => 'OCCUPATIONAL',
                            'pension_subtype'    => 'DEFINED_BENEFIT',
                            'capital_sek'        => '500000.00',
                            'funds'              => [],
                        ],
                    ],
                ],
            ],
        ],
    ];
});

$ctxRec = new TenantContext(1, 'rec@test.local', 'Rec Admin', false, 1, 'Familj Reconnect', 'FAMILY_ADMIN', 120, 'csrf-rec');
$recGate = new UniversalImportGate(null, $crypto, $mockReconnectAi);

$pdfRec = $tmpStorage . '/tmp_uploads/reconnect_doc.pdf';
buildTextlessPrintPdf(makeUtf16BeHexTitle('Reconnect Pensionsrapport'), $pdfRec);
$originalRecBytes = (string) file_get_contents($pdfRec);

$recRes = $recGate->processUpload($ctxRec, $pdfRec, 'reconnect_doc.pdf');
$assert(
    ($recRes['status'] ?? '') === 'NEEDS_CONFIRMATION' && ($recRes['balance_check']['status'] ?? '') === 'VERIFIED',
    'processUpload slutfördes via färsk PDO efter simulerad MySQL 2006 disconnect'
);
$recUsageCnt = (int) $pdoFresh->query("SELECT COUNT(*) FROM ai_usage_logs WHERE workflow_type = 'ANALYZE_DOCUMENT_TEMPLATE'")->fetchColumn();
$assert($recUsageCnt === 1, 'AiUsageLogger loggade ANALYZE_DOCUMENT_TEMPLATE på nya PDO-anslutningen');

$recSourceEnc = (string) $pdoFresh->query('SELECT source_document_enc FROM import_staging_sessions WHERE id = ' . (int) $recRes['staging_session_id'])->fetchColumn();
$recSourceMeta = $crypto->decryptJsonPayload(1, $recSourceEnc, 'import_staging_source_doc');
$assert(
    ($recSourceMeta['encoding'] ?? '') === 'zlib_base64' && !empty($recSourceMeta['file_gz_base64']) && !isset($recSourceMeta['file_base64']),
    'source_document_enc lagrades zlib-komprimerad (gzcompress nivå 6) före AES-256-GCM-kryptering'
);

$recRefRes = $recGate->refineDocumentTemplate($ctxRec, (string) $recRes['staging_token'], [
    'blueprint'     => $recRes['blueprint'],
    'user_feedback' => 'Förfina testmallen.',
]);
$assert(
    ($recRefRes['blueprint_source'] ?? '') === 'REFINED' && ($recRefRes['balance_check']['status'] ?? '') === 'VERIFIED',
    'refine_template fungerade via färsk PDO efter andra simulerade disconnecten'
);
$assert(
    base64_decode($capturedRefineBase64, true) === $originalRecBytes,
    'Dekomprimerat källdokument från source_document_enc matchar original-PDF byte-för-byte'
);

// Återställ ursprunglig in-memory DB och stäng temporära filhandtag (Windows cleanup)
Database::setConnection($pdo);
$pdoOld = null;
$pdoFresh = null;
$pdoFresh2 = null;
unset($recGate, $mockReconnectAi);
@unlink($reconnectDbPath);

echo "\n=== 7. Regressionstest: FK account_import_aliases & strikt SELECT 1 lastInsertId-simulering ===\n";

$fkDbPath = $tmpStorage . '/fk_alias_test.sqlite';
$fkDsn = 'sqlite:' . $fkDbPath;
$fkPdo = createBlueprintTestDb($fkDsn, DisconnectableSqlitePdo::class);
$fkPdo->enableStrictMysqlLastInsertIdSimulation();
$fkPdo->exec("PRAGMA foreign_keys = ON");
$fkEnabled = (int) $fkPdo->query('PRAGMA foreign_keys')->fetchColumn();
$assert($fkEnabled === 1, 'PRAGMA foreign_keys = ON är aktivt för FK-regressionstestet');

$fkPdo->exec("INSERT INTO families (id, name, slug) VALUES (1, 'Familj FK', 'fam-fk')");
$fkPdo->exec("INSERT INTO users (id, email, display_name, is_active, is_system_admin) VALUES (1, 'fk@test.local', 'FK Admin', 1, 0)");
$fkPdo->exec("INSERT INTO family_memberships (family_id, user_id, role, is_active) VALUES (1, 1, 'FAMILY_ADMIN', 1)");
$fkPdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2027-01-01', '10.500000')");
$fkPdo->exec("INSERT INTO accounts (family_id, account_category, owner_user_id, institution, display_name, currency, opening_balance_sek, include_in_net_worth, is_active) VALUES (1, 'PENSION', 1, 'Skandia', 'Skandia Trad', 'SEK', '0.00', 1, 1)");
$existingSkandiaId = (int) $fkPdo->lastInsertId();
Database::setConnection($fkPdo);

$mockFkAi = new MindStudioClient(null, static function (): array {
    return [
        'success'     => true,
        'model'       => 'claude-sonnet-4',
        'billingCost' => '$0.002000',
        'usage'       => ['tokensIn' => 800, 'tokensOut' => 300],
        'result'      => [
            'template_analysis_result' => [
                'matched_profile_id' => null,
                'blueprint'          => [
                    'template_name'      => 'minPension — FK Mix Test',
                    'source_name'        => 'minPension',
                    'target_domain'      => 'PENSION_SNAPSHOT',
                    'document_signature' => ['title_contains' => ['FK Mix'], 'filename_contains' => ['fk_mix']],
                    'extraction_rules'   => ['Läs Intjänat kapital.'],
                    'ignore_rules'       => [],
                ],
                'extracted_document' => [
                    'snapshot_date'      => '2027-01-01',
                    'warnings'           => [],
                    'document_total_sek' => '1200000.00',
                    'pension_accounts'   => [
                        [
                            'institution'        => 'Alecta',
                            'product_name'       => 'ITP2 Ålderspension',
                            'account_identifier' => 'ALECTA-FK-01',
                            'pension_category'   => 'OCCUPATIONAL',
                            'pension_subtype'    => 'DEFINED_BENEFIT',
                            'capital_sek'        => '600000.00',
                            'funds'              => [],
                        ],
                        [
                            'institution'        => 'Skandia',
                            'product_name'       => 'Traditionell Pension',
                            'account_identifier' => 'SKANDIA-FK-02',
                            'pension_category'   => 'OCCUPATIONAL',
                            'pension_subtype'    => 'TRADITIONAL',
                            'capital_sek'        => '400000.00',
                            'funds'              => [],
                        ],
                        [
                            'institution'        => 'Avanza',
                            'product_name'       => 'Externt Pensionskonto',
                            'account_identifier' => 'AVANZA-FK-03',
                            'pension_category'   => 'PRIVATE',
                            'pension_subtype'    => 'DEPOT',
                            'capital_sek'        => '200000.00',
                            'funds'              => [],
                        ],
                    ],
                ],
            ],
        ],
    ];
});

$ctxFk = new TenantContext(1, 'fk@test.local', 'FK Admin', false, 1, 'Familj FK', 'FAMILY_ADMIN', 120, 'csrf-fk');
$fkGate = new UniversalImportGate(null, $crypto, $mockFkAi);

$pdfFk = $tmpStorage . '/tmp_uploads/fk_mix.pdf';
buildTextlessPrintPdf(makeUtf16BeHexTitle('FK Mix Pensionsrapport'), $pdfFk);
$fkUp = $fkGate->processUpload($ctxFk, $pdfFk, 'fk_mix.pdf');
$assert(($fkUp['status'] ?? '') === 'NEEDS_CONFIRMATION' && count($fkUp['unknown_accounts'] ?? []) === 3, 'FK-test: 3 okända pensionskonton redo i Steg B');

$fkDecisions = [];
$ignoredBidx = '';
$linkedBidx = '';
$createdBidx = '';
foreach ($fkUp['unknown_accounts'] as $ua) {
    $inst = (string) ($ua['suggested_institution'] ?? '');
    if ($inst === 'Alecta') {
        $createdBidx = (string) $ua['bidx'];
        $fkDecisions[$ua['account_key']] = [
            'action'           => 'CREATE_NEW',
            'account_key'      => $ua['account_key'],
            'bidx'             => $ua['bidx'],
            'label_masked'     => $ua['label_masked'],
            'display_name'     => 'Alecta ITP2 Ny',
            'institution'      => 'Alecta',
            'account_category' => 'PENSION',
            'owner_user_id'    => 1,
        ];
    } elseif ($inst === 'Skandia') {
        $linkedBidx = (string) $ua['bidx'];
        $fkDecisions[$ua['account_key']] = [
            'action'            => 'LINK_EXISTING',
            'account_key'       => $ua['account_key'],
            'bidx'              => $ua['bidx'],
            'label_masked'      => $ua['label_masked'],
            'target_account_id' => $existingSkandiaId,
        ];
    } else {
        $ignoredBidx = (string) $ua['bidx'];
        $fkDecisions[$ua['account_key']] = [
            'action'       => 'IGNORE_PERMANENT',
            'account_key'  => $ua['account_key'],
            'bidx'         => $ua['bidx'],
            'label_masked' => $ua['label_masked'],
            'reason'       => 'Hanteras separat',
        ];
    }
}

$fkCommit = $fkGate->confirmStagingSession($ctxFk, (string) $fkUp['staging_token'], [
    'source_name'        => 'minPension',
    'target_domain'      => 'PENSION_SNAPSHOT',
    'document_total_sek' => '1200000.00',
    'save_blueprint'     => true,
    'blueprint'          => $fkUp['blueprint'],
    'account_decisions'  => $fkDecisions,
    'pension_accounts'   => $fkUp['pension_accounts'],
]);
$assert(
    ($fkCommit['status'] ?? '') === 'COMMITTED'
    && (int) ($fkCommit['balance_snapshots_saved'] ?? 0) === 2
    && (int) ($fkCommit['skipped_ignored_accounts'] ?? 0) === 1
    && ($fkCommit['profile_saved'] ?? false) === true
    && (int) ($fkCommit['import_profile_id'] ?? 0) > 0,
    'FK-test: commit av PENSION_SNAPSHOT (CREATE_NEW + LINK_EXISTING + IGNORE_PERMANENT) lyckades trots strikt lastInsertId-simulering'
);

$createdAcctId = (int) $fkPdo->query("SELECT id FROM accounts WHERE family_id = 1 AND display_name = 'Alecta ITP2 Ny' LIMIT 1")->fetchColumn();
$createdAliasAid = (int) $fkPdo->query("SELECT account_id FROM account_import_aliases WHERE family_id = 1 AND alias_bidx = " . $fkPdo->quote($createdBidx))->fetchColumn();
$linkedAliasAid = (int) $fkPdo->query("SELECT account_id FROM account_import_aliases WHERE family_id = 1 AND alias_bidx = " . $fkPdo->quote($linkedBidx))->fetchColumn();
$ignoredAliasCnt = (int) $fkPdo->query("SELECT COUNT(*) FROM account_import_aliases WHERE family_id = 1 AND alias_bidx = " . $fkPdo->quote($ignoredBidx))->fetchColumn();
$ignoredExtCnt = (int) $fkPdo->query("SELECT COUNT(*) FROM ignored_external_accounts WHERE family_id = 1 AND account_number_bidx = " . $fkPdo->quote($ignoredBidx))->fetchColumn();

$assert($createdAcctId > 0 && $createdAliasAid === $createdAcctId, 'FK-test: CREATE_NEW skapade konto och alias med korrekt account_id');
$assert($linkedAliasAid === $existingSkandiaId, 'FK-test: LINK_EXISTING sparade alias mot befintligt Skandia-konto');
$assert($ignoredAliasCnt === 0 && $ignoredExtCnt === 1, 'FK-test: IGNORE_PERMANENT skrevs enbart till ignored_external_accounts (0 rader i account_import_aliases)');

// Negativa tester: LINK_EXISTING med saknat / 0 / obefintligt target_account_id
// Rensa alias så samma PDF ger okända konton igen
$fkPdo->exec('DELETE FROM account_import_aliases WHERE family_id = 1');
$fkPdo->exec('DELETE FROM ignored_external_accounts WHERE family_id = 1');
$pdfFkNeg = $tmpStorage . '/tmp_uploads/fk_neg.pdf';
buildTextlessPrintPdf(makeUtf16BeHexTitle('FK Neg Pensionsrapport'), $pdfFkNeg);
$fkUpNeg = $fkGate->processUpload($ctxFk, $pdfFkNeg, 'fk_neg.pdf');
$assert(!empty($fkUpNeg['unknown_accounts']), 'Negativt test: har okända konton att validera');
$negUa = $fkUpNeg['unknown_accounts'][0];
$negMissingMsg = '';
try {
    $fkGate->confirmStagingSession($ctxFk, (string) $fkUpNeg['staging_token'], [
        'source_name'       => 'minPension',
        'target_domain'     => 'PENSION_SNAPSHOT',
        'account_decisions' => [
            $negUa['account_key'] => [
                'action'            => 'LINK_EXISTING',
                'account_key'       => $negUa['account_key'],
                'bidx'              => $negUa['bidx'],
                'label_masked'      => $negUa['label_masked'],
                'target_account_id' => 0,
            ],
        ],
        'pension_accounts' => $fkUpNeg['pension_accounts'],
    ]);
} catch (InvalidArgumentException $e) {
    $negMissingMsg = $e->getMessage();
}
$assert(str_contains($negMissingMsg, 'Välj ett befintligt målkonto'), 'Negativt test: LINK_EXISTING med target_account_id=0 gav snyggt valideringsfel (ej PDO 1452)');

$negBadIdMsg = '';
try {
    $fkGate->confirmStagingSession($ctxFk, (string) $fkUpNeg['staging_token'], [
        'source_name'       => 'minPension',
        'target_domain'     => 'PENSION_SNAPSHOT',
        'account_decisions' => [
            $negUa['account_key'] => [
                'action'            => 'LINK_EXISTING',
                'account_key'       => $negUa['account_key'],
                'bidx'              => $negUa['bidx'],
                'label_masked'      => $negUa['label_masked'],
                'target_account_id' => 999999,
            ],
        ],
        'pension_accounts' => $fkUpNeg['pension_accounts'],
    ]);
} catch (InvalidArgumentException $e) {
    $negBadIdMsg = $e->getMessage();
}
$assert(str_contains($negBadIdMsg, 'tillhör inte din familj'), 'Negativt test: LINK_EXISTING med obefintligt konto-ID stoppades före alias-sparning');

Database::setConnection($pdo);
$fkPdo = null;
unset($fkGate, $mockFkAi);
@unlink($fkDbPath);

echo "\n=== 8. Väntande staging-sessioner: filtrera utgångna, återuppta & avbryt ===\n";
$pdfPend = $tmpStorage . '/tmp_uploads/pending_doc.pdf';
buildTextlessPrintPdf(makeUtf16BeHexTitle('Tjänstepension - minPension'), $pdfPend);
$pendRes = $gate->processUpload($ctxFam1Sys, $pdfPend, 'pending_doc.pdf');
$pendSessionId = (int) $pendRes['staging_session_id'];

// Skapa en utgången session (expires_at i det förflutna) som aldrig får räknas med
$pdo->prepare(
    "INSERT INTO import_staging_sessions (token_hash, family_id, created_by_user_id, original_filename_clean, file_kind, proposed_profile_json, payload_enc, gate_reasons_json, status, expires_at)
     VALUES (:th, 1, 1, 'expired.pdf', 'PDF_AI', '{}', 'dummy', '[]', 'AWAITING_CONFIRMATION', :exp)"
)->execute([
    ':th'  => hash('sha256', 'expired-token-test'),
    ':exp' => date('Y-m-d H:i:s', time() - 3600),
]);

$pendingList = $gate->listPendingStagingSessions(1, 1, true);
$assert(
    count($pendingList) === 1 && (int) ($pendingList[0]['id'] ?? 0) === $pendSessionId,
    'listPendingStagingSessions exkluderade utgången session och returnerade enbart aktiv session'
);

$resumed = $gate->resumeStagingSessionById($ctxFam1Sys, $pendSessionId);
$assert(
    ($resumed['status'] ?? '') === 'NEEDS_CONFIRMATION'
    && (int) ($resumed['staging_session_id'] ?? 0) === $pendSessionId
    && !empty($resumed['staging_token'])
    && ($resumed['staging_token'] ?? '') !== ($pendRes['staging_token'] ?? '')
    && count($resumed['pension_accounts'] ?? []) === 2,
    'resumeStagingSessionById roterade staging_token och returnerade komplett granskningsvy'
);

$cancelRes = $gate->cancelStagingSessionById($ctxFam1Sys, $pendSessionId);
$sessCancelled = $pdo->query("SELECT status, payload_enc, source_document_enc FROM import_staging_sessions WHERE id = {$pendSessionId}")->fetch();
$assert(
    ($cancelRes['status'] ?? '') === 'CANCELLED'
    && ($sessCancelled['status'] ?? '') === 'CANCELLED'
    && ($sessCancelled['payload_enc'] ?? 'x') === ''
    && $sessCancelled['source_document_enc'] === null,
    'cancelStagingSessionById markerade CANCELLED och satte source_document_enc = NULL'
);

$pendingAfterCancel = $gate->listPendingStagingSessions(1, 1, true);
$assert(count($pendingAfterCancel) === 0, 'listPendingStagingSessions returnerade 0 aktiva sessioner efter avbryt');

echo "\n====================================\n";
echo "RESULTAT: {$passed} OK, {$failed} FAIL\n";
echo "====================================\n";
exit($failed > 0 ? 1 : 0);

final class DisconnectableSqlitePdo extends PDO
{
    private bool $disconnected = false;
    private bool $strictLastInsertId = false;
    private bool $lastInsertIdReset = false;

    public function simulateDisconnect(): void
    {
        $this->disconnected = true;
    }

    public function enableStrictMysqlLastInsertIdSimulation(): void
    {
        $this->strictLastInsertId = true;
    }

    private function throwGoneAway(): never
    {
        $e = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', 2006);
        $e->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
        throw $e;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->disconnected) {
            $this->throwGoneAway();
        }
        if ($this->strictLastInsertId && stripos(ltrim($query), 'INSERT') === 0) {
            $this->lastInsertIdReset = false;
        }
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($this->disconnected) {
            $this->throwGoneAway();
        }
        if ($this->strictLastInsertId && strtoupper(trim($query)) === 'SELECT 1') {
            $this->lastInsertIdReset = true;
        }
        return $fetchMode === null
            ? parent::query($query)
            : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        if ($this->strictLastInsertId && $this->lastInsertIdReset) {
            return '0';
        }
        return parent::lastInsertId($name);
    }

    public function exec(string $statement): int|false
    {
        if ($this->disconnected) {
            $this->throwGoneAway();
        }
        return parent::exec($statement);
    }
}

function createBlueprintTestDb(?string $dsn = null, string $pdoClass = PDO::class): PDO
{
    $pdo = new $pdoClass($dsn ?? 'sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec("
    CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE, currency TEXT NOT NULL DEFAULT 'SEK', is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, display_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1, is_system_admin INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE family_memberships (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'FAMILY_MEMBER', is_active INTEGER NOT NULL DEFAULT 1, UNIQUE(family_id, user_id));
    CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, details_json TEXT NULL, ip_address TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE fx_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, base_currency TEXT NOT NULL, quote_currency TEXT NOT NULL, rate_date TEXT NOT NULL, rate TEXT NOT NULL);
    CREATE TABLE accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_category TEXT NOT NULL,
        owner_user_id INTEGER NULL, institution TEXT NOT NULL, display_name TEXT NOT NULL,
        account_number_enc TEXT NULL, account_number_bidx TEXT NULL, account_number_masked TEXT NULL,
        currency TEXT NOT NULL DEFAULT 'SEK', opening_balance_sek TEXT NOT NULL DEFAULT '0.00',
        opening_balance_date TEXT NULL, include_in_net_worth INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1,
        archived_at TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE account_access_grants (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        granted_to_user_id INTEGER NOT NULL, granted_by_user_id INTEGER NOT NULL,
        access_level TEXT NOT NULL DEFAULT 'READ_ONLY', created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(family_id, account_id, granted_to_user_id)
    );
    CREATE TABLE account_import_aliases (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        source_name TEXT NOT NULL, alias_bidx TEXT NOT NULL, alias_label_masked TEXT NOT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, source_name, alias_bidx)
    );
    CREATE TABLE ignored_external_accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, institution TEXT NOT NULL,
        account_number_bidx TEXT NOT NULL, label_masked TEXT NOT NULL, reason TEXT NULL,
        created_by_user_id INTEGER NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE column_header_aliases (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, scope_key TEXT NOT NULL UNIQUE,
        source_profile TEXT NOT NULL, source_header TEXT NOT NULL, canonical_field TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE import_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, source_name TEXT NOT NULL,
        file_kind TEXT NOT NULL, target_domain TEXT NOT NULL, format_fingerprint TEXT NOT NULL,
        profile_json TEXT NOT NULL, default_account_id INTEGER NULL, is_verified INTEGER NOT NULL DEFAULT 0,
        created_by_user_id INTEGER NULL, last_used_at TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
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
    CREATE TABLE import_staging_sessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL UNIQUE, family_id INTEGER NOT NULL,
        created_by_user_id INTEGER NOT NULL, original_filename_clean TEXT NOT NULL,
        file_kind TEXT NOT NULL, matched_profile_id INTEGER NULL, proposed_profile_json TEXT NOT NULL,
        payload_enc TEXT NOT NULL, source_document_enc TEXT NULL, gate_reasons_json TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'AWAITING_CONFIRMATION', expires_at TEXT NOT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE import_staging_rows (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, import_batch_id INTEGER NOT NULL,
        row_index INTEGER NOT NULL, row_type TEXT NOT NULL, status TEXT NOT NULL,
        parsed_json TEXT NULL, raw_row_json TEXT NULL, error_message TEXT NULL
    );
    CREATE TABLE bank_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, import_batch_id INTEGER NULL, booking_date TEXT NOT NULL, amount_sek TEXT NOT NULL DEFAULT '0.00', review_status TEXT NOT NULL DEFAULT 'VERIFIED');
    CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL, balance_sek TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'IMPORT',
        import_batch_id INTEGER NULL, note TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE global_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, isin TEXT NULL UNIQUE, ticker TEXT NULL, yahoo_symbol TEXT NULL, ft_symbol TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'STOCK', currency TEXT NOT NULL DEFAULT 'SEK', exchange TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE daily_prices (id INTEGER PRIMARY KEY AUTOINCREMENT, global_asset_id INTEGER NOT NULL, price_date TEXT NOT NULL, close_price TEXT NOT NULL, currency TEXT NOT NULL DEFAULT 'SEK', source TEXT NOT NULL DEFAULT 'YAHOO', rsi_14 TEXT NULL, change_1v_pct TEXT NULL, change_1m_pct TEXT NULL, fetched_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(global_asset_id, price_date));
    CREATE TABLE family_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, global_asset_id INTEGER NULL, isin TEXT NULL, ticker TEXT NULL, name TEXT NOT NULL, asset_type TEXT NOT NULL DEFAULT 'FUND', currency TEXT NOT NULL DEFAULT 'SEK', is_active INTEGER NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'ACTIVE');
    CREATE TABLE investment_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, import_batch_id INTEGER NULL);
    CREATE TABLE position_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL,
        family_asset_id INTEGER NOT NULL, snapshot_date TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '0.000000',
        avg_cost_sek TEXT NOT NULL DEFAULT '0.000000', market_price_native TEXT NOT NULL DEFAULT '0.000000',
        fx_rate TEXT NOT NULL DEFAULT '1.000000', market_value_sek TEXT NOT NULL DEFAULT '0.00',
        unrealized_pnl_sek TEXT NOT NULL DEFAULT '0.00', import_batch_id INTEGER NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(family_id, account_id, family_asset_id, snapshot_date)
    );
    CREATE TABLE pension_account_plans (
        account_id INTEGER PRIMARY KEY, family_id INTEGER NOT NULL,
        pension_category TEXT NOT NULL DEFAULT 'OCCUPATIONAL',
        pension_subtype TEXT NOT NULL DEFAULT 'FUND',
        expected_annual_return_pct TEXT NOT NULL DEFAULT '2.10',
        payout_start_month TEXT NULL, payout_duration_type TEXT NOT NULL DEFAULT 'LIFETIME',
        payout_duration_years INTEGER NULL, divisor_override TEXT NULL,
        fixed_monthly_payout_sek TEXT NULL, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE ai_usage_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, user_id INTEGER NULL,
        workflow_type TEXT NOT NULL, model_name TEXT NULL, model_mode TEXT NULL,
        tokens_in INTEGER NOT NULL DEFAULT 0, tokens_out INTEGER NOT NULL DEFAULT 0,
        cost_usd TEXT NOT NULL, cost_sek TEXT NOT NULL, fx_usd_sek TEXT NOT NULL,
        latency_ms INTEGER NULL, status TEXT NOT NULL DEFAULT 'SUCCESS',
        error_code TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    ");

    return $pdo;
}
