<?php

declare(strict_types=1);

/**
 * Verifieringstest för Tvåspårsimport (Spår 2: MindStudio `extract_document_rows` + bcmath-saldokontroll)
 * samt härdad svensk datum-/talnormalisering i BankRowNormalizer.
 *
 * Körs med: php -d extension=pdo_sqlite tests/verify_ai_document_import.php
 * Använder enbart fiktiva testdata (inga riktiga kontonummer eller personuppgifter).
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Import\BankImportService;
use MinEkonomi\Services\Import\BankRowNormalizer;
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

// Konfiguration (testnycklar i minnet, aldrig hårdkodade produktionsnycklar)
Config::loadArray([
    'app'      => ['timezone' => 'Europe/Stockholm'],
    'security' => [
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => ['v1' => 'base64:' . base64_encode(random_bytes(32))],
        'APP_BIDX_KEY'          => 'base64:' . base64_encode(random_bytes(32)),
    ],
    'mindstudio' => [
        'api_base_url'              => 'https://api.mindstudio.ai/developer/v2',
        'api_key'                   => 'test-key',
        'app_id'                    => 'test-app',
        'extract_document_workflow' => 'extract_document_rows',
        'extract_max_file_bytes'    => 10 * 1024 * 1024,
        'import_auto_confidence'    => 90,
        'workflows'                 => [
            'categorize_batch'          => 'categorize_batch',
            'analyze_import_format'     => 'analyze_import_format',
            'extract_document_rows'     => 'extract_document_rows',
            'analyze_document_template' => 'analyze_document_template',
        ],
        'timeout_seconds'           => 30,
        'fallback_usd_sek_rate'     => 10.50,
    ],
]);

$pdo = createAiDocTestDb();
Database::setConnection($pdo);
$crypto = new CryptoService();

// Seeda testfamilj & admin
$pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Testfamiljen')");
$pdo->exec("INSERT INTO users (id, email) VALUES (1, 'admin@test.local')");
$pdo->exec("INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate) VALUES ('USD', 'SEK', '2026-12-25', '10.500000')");

$adminCtx = new TenantContext(
    userId: 1,
    email: 'admin@test.local',
    displayName: 'Test Admin',
    isSystemAdmin: false,
    activeFamilyId: 1,
    activeFamilyName: 'Testfamiljen',
    familyRole: 'FAMILY_ADMIN',
    idleTimeoutMinutes: 120,
    csrfToken: 'test-csrf-token'
);

$tmpDir = sys_get_temp_dir() . '/minekonomi_aidoc_' . bin2hex(random_bytes(4));
@mkdir($tmpDir, 0750, true);

// -----------------------------------------------------------------------------
// 1. SBAB-liknande 7-raders PDF (nyast först) -> VERIFIED saldokontroll,
//    EXTRACT_DOCUMENT_ROWS-logg, omedelbar unlink(), maskat kontonr,
//    gate-paus, commit, 0 import_profiles, dubblettskydd & rollback.
// -----------------------------------------------------------------------------
$sbabRows = [
    ['row_no' => 1, 'date' => '23 dec 2026', 'description' => 'Överföring till lönekonto', 'amount' => '-2986.00', 'balance' => '45000.00', 'account_identifier' => '9252 1234567'],
    ['row_no' => 2, 'date' => '18 dec 2026', 'description' => 'Räntebetalning',            'amount' => '186.00',   'balance' => '47986.00', 'account_identifier' => '9252 1234567'],
    ['row_no' => 3, 'date' => '12 dec 2026', 'description' => 'Insättning lön',            'amount' => '10000.00', 'balance' => '47800.00', 'account_identifier' => '9252 1234567'],
    ['row_no' => 4, 'date' => '05 dec 2026', 'description' => 'Uttag buffer',              'amount' => '-500.00',  'balance' => '37800.00', 'account_identifier' => '9252 1234567'],
    ['row_no' => 5, 'date' => '27 okt 2026', 'description' => 'Insättning spar',           'amount' => '2500.00',  'balance' => '38300.00', 'account_identifier' => '9252 1234567'],
    ['row_no' => 6, 'date' => '14 okt 2026', 'description' => 'Inköp kort',                'amount' => '-1200.00', 'balance' => '35800.00', 'account_identifier' => '9252 1234567'],
    ['row_no' => 7, 'date' => '01 maj 2026', 'description' => 'Startinsättning',           'amount' => '7000.00',  'balance' => '37000.00', 'account_identifier' => '9252 1234567'],
];

$capturedPayload = null;
$mockClient = new MindStudioClient($pdo, static function (string $path, array $payload) use (&$capturedPayload, &$sbabRows): array {
    $capturedPayload = $payload;
    return [
        'success'     => true,
        'model'       => 'claude-sonnet-4',
        'billingCost' => '$0.004250',
        'usage'       => ['tokensIn' => 1200, 'tokensOut' => 480],
        'result'      => [
            'extracted_document_result' => [
                'source_name'                 => 'SBAB',
                'target_domain'               => 'BANK_TRANSACTIONS',
                'suggested_account_category'  => 'LIQUID_BANK',
                'document_account_identifier' => '9252 1234567',
                'document_account_name'       => 'Sparkonto Privat',
                'snapshot_date'               => null,
                'confidence_pct'              => 98,
                'uncertainties'               => [],
                'summary'                     => '7 transaktioner extraherade från kontoutdrag.',
                'rows'                        => $sbabRows,
            ],
        ],
    ];
});

$tmpPdf = $tmpDir . '/sbab_test_92521234567.pdf';
file_put_contents($tmpPdf, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");

$gate = new UniversalImportGate($pdo, $crypto, $mockClient);
$res1 = $gate->processUpload($adminCtx, $tmpPdf, 'SBAB_utdrag_92521234567.pdf');
$res1Json = json_encode($res1, JSON_UNESCAPED_UNICODE);

$assert(($capturedPayload['workflow'] ?? '') === 'analyze_document_template', 'Nytt dokument anropade MindStudio med workflow analyze_document_template');
$assert(!is_file($tmpPdf), 'Original-PDF raderades omedelbart från disk i try...finally');
$assert(($res1['status'] ?? '') === 'NEEDS_CONFIRMATION', 'Spår 2 pausar alltid i Universal Pre-Import Gate trots confidence 98 %');
$assert(($res1['extraction_mode'] ?? '') === 'AI_DOCUMENT' && ($res1['file_kind'] ?? '') === 'PDF_AI', 'Rätt extraction_mode (AI_DOCUMENT) och file_kind (PDF_AI)');
$assert(
    ($res1['balance_check']['status'] ?? '') === 'VERIFIED'
    && ($res1['balance_check']['order'] ?? '') === 'NEWEST_FIRST'
    && ($res1['balance_check']['checked_transitions'] ?? 0) === 6,
    'bcmath-saldokontroll verifierade samtliga 6 saldoövergångar (nyast först) exakt på öret'
);
$assert(is_string($res1Json) && !str_contains($res1Json, '9252 1234567'), 'Rått kontonummer läcker inte i API-svaret till klienten');

$usageRow = $pdo->query("SELECT workflow_type, cost_usd, cost_sek FROM ai_usage_logs ORDER BY id DESC LIMIT 1")->fetch();
$assert(
    is_array($usageRow)
    && $usageRow['workflow_type'] === 'ANALYZE_DOCUMENT_TEMPLATE'
    && $usageRow['cost_usd'] === '0.004250'
    && $usageRow['cost_sek'] === '0.04',
    'ai_usage_logs loggade ANALYZE_DOCUMENT_TEMPLATE med korrekt USD- och SEK-kostnad'
);

// Commit med CREATE_NEW och kontrollera att 0 import_profiles sparas
$decisions = [];
foreach ($res1['unknown_accounts'] as $ua) {
    $decisions[$ua['bidx']] = [
        'action'           => 'CREATE_NEW',
        'display_name'     => 'SBAB Sparkonto',
        'institution'      => 'SBAB',
        'account_category' => 'LIQUID_BANK',
    ];
}
$commit1 = $gate->confirmStagingSession($adminCtx, (string) $res1['staging_token'], [
    'source_name'       => 'SBAB',
    'target_domain'     => 'BANK_TRANSACTIONS',
    'save_profile'      => true, // ska IGNORERAS för Spår 2!
    'account_decisions' => $decisions,
    'rows'              => $res1['rows'],
]);

$bankTxCount = (int) $pdo->query('SELECT COUNT(*) FROM bank_transactions WHERE family_id = 1')->fetchColumn();
$pdfAiProfileCount = (int) $pdo->query("SELECT COUNT(*) FROM import_profiles WHERE file_kind = 'PDF_AI'")->fetchColumn();
$batchRow = $pdo->query('SELECT id, source_type, import_profile_id FROM import_batches WHERE id = ' . (int) $commit1['batch_id'])->fetch();

$assert(
    ($commit1['status'] ?? '') === 'COMMITTED'
    && (int) ($commit1['inserted_new'] ?? 0) === 7
    && ($commit1['profile_saved'] ?? true) === false
    && $bankTxCount === 7
    && $pdfAiProfileCount === 0
    && is_array($batchRow)
    && $batchRow['source_type'] === 'AI_DOCUMENT'
    && $batchRow['import_profile_id'] === null,
    'Commit importerade 7 rader (source_type=AI_DOCUMENT) och sparade 0 rader i import_profiles'
);

// Uppladdning 2 av samma PDF -> kontot ska matchas automatiskt (known_accounts) och commit ska vara idempotent
$tmpPdf2 = $tmpDir . '/sbab_test_dup.pdf';
file_put_contents($tmpPdf2, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");
$res2 = $gate->processUpload($adminCtx, $tmpPdf2, 'SBAB_utdrag_igen.pdf');
$assert(
    count($res2['known_accounts'] ?? []) === 1
    && count($res2['unknown_accounts'] ?? []) === 0,
    'Uppladdning 2 auto-matchade befintligt konto via Blind Index (known_accounts = 1, unknown = 0)'
);
$commit2 = $gate->confirmStagingSession($adminCtx, (string) $res2['staging_token'], [
    'source_name'   => 'SBAB',
    'target_domain' => 'BANK_TRANSACTIONS',
    'rows'          => $res2['rows'],
]);
$assert(
    (int) ($commit2['inserted_new'] ?? -1) === 0
    && (int) ($commit2['skipped_duplicates'] ?? 0) === 7,
    'Idempotent Row_Hash hoppade över samtliga 7 dubbletter vid återimport'
);

// Rollback av AI_DOCUMENT-batch
$bankSvc = new BankImportService($pdo);
$rb = $bankSvc->rollbackBatch($adminCtx, (int) $commit1['batch_id']);
$remainingTx = (int) $pdo->query('SELECT COUNT(*) FROM bank_transactions WHERE family_id = 1')->fetchColumn();
$assert(
    ($rb['status'] ?? '') === 'ROLLED_BACK'
    && (int) ($rb['deleted_transactions'] ?? 0) === 7
    && $remainingTx === 0,
    'One-click rollback raderade alla 7 transaktioner från AI_DOCUMENT-batchen'
);

// -----------------------------------------------------------------------------
// 2. Saldokontroll-avvikelse: ändra 1 kr på rad 3 -> MISMATCH på rad 3,
//    rätta i previewStagingSession -> VERIFIED!
// -----------------------------------------------------------------------------
$sbabRows[2]['amount'] = '10001.00'; // 1 kr fel på rad 3!
$tmpPdfBad = $tmpDir . '/sbab_mismatch.pdf';
file_put_contents($tmpPdfBad, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");
$resBad = $gate->processUpload($adminCtx, $tmpPdfBad, 'SBAB_fel.pdf');

$mismatches = $resBad['balance_check']['mismatches'] ?? [];
$mismatchRows = array_map(static fn (array $m): int => (int) $m['row_no'], $mismatches);
$assert(
    ($resBad['balance_check']['status'] ?? '') === 'MISMATCH'
    && $mismatchRows === [3]
    && str_contains(implode(' ', $resBad['gate_reasons'] ?? []), 'Saldoavvikelse'),
    'bcmath-saldokontroll flaggade exakt rad 3 vid 1 kr avvikelse och lade varning i gate_reasons'
);

// Rätta rad 3 i live preview -> ska bli VERIFIED
$fixedRows = $resBad['rows'];
$fixedRows[2]['amount'] = '10000.00';
$prevFixed = $gate->previewStagingSession($adminCtx, (string) $resBad['staging_token'], [
    'source_name'   => 'SBAB',
    'target_domain' => 'BANK_TRANSACTIONS',
    'rows'          => $fixedRows,
]);
$assert(
    ($prevFixed['balance_check']['status'] ?? '') === 'VERIFIED',
    'Live previewStagingSession räknade om med bcmath och blev VERIFIED efter korrigering'
);

// -----------------------------------------------------------------------------
// 3. Skärmdump (image/png) med ACCOUNT_BALANCES -> BalanceImportService + rollback
// -----------------------------------------------------------------------------
$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$tmpPng = $tmpDir . '/kontooversikt.png';
file_put_contents($tmpPng, $pngBytes);

$imgMock = new MindStudioClient($pdo, static function (): array {
    return [
        'success'     => true,
        'model'       => 'claude-sonnet-4',
        'billingCost' => '$0.002100',
        'usage'       => ['tokensIn' => 900, 'tokensOut' => 180],
        'result'      => [
            'extracted_document_result' => [
                'source_name'                 => 'Avanza',
                'target_domain'               => 'ACCOUNT_BALANCES',
                'suggested_account_category'  => 'LIQUID_BANK',
                'document_account_identifier' => null,
                'document_account_name'       => null,
                'snapshot_date'               => '2026-12-20',
                'confidence_pct'              => 95,
                'uncertainties'               => [],
                'summary'                     => '2 kontosaldon från skärmdump.',
                'rows'                        => [
                    ['row_no' => 1, 'date' => '2026-12-20', 'description' => 'Sparkonto Buffert', 'balance_sek' => '52000.00'],
                    ['row_no' => 2, 'date' => '2026-12-20', 'description' => 'Semesterkonto',     'balance_sek' => '14500.50'],
                ],
            ],
        ],
    ];
});
$imgGate = new UniversalImportGate($pdo, $crypto, $imgMock);
$imgRes = $imgGate->processUpload($adminCtx, $tmpPng, 'saldo_skarmdump.png');
$targetAcctId = (int) $pdo->query('SELECT id FROM accounts WHERE family_id = 1 LIMIT 1')->fetchColumn();

$assert(
    ($imgRes['file_kind'] ?? '') === 'OCR_VISION'
    && !is_file($tmpPng)
    && ($imgRes['needs_default_account'] ?? false) === true,
    'PNG-skärmdump fick file_kind=OCR_VISION, originalfil raderades och bad om målkonto'
);

$imgCommit = $imgGate->confirmStagingSession($adminCtx, (string) $imgRes['staging_token'], [
    'source_name'        => 'Avanza',
    'target_domain'      => 'ACCOUNT_BALANCES',
    'snapshot_date'      => '2026-12-20',
    'default_account_id' => $targetAcctId,
    'rows'               => $imgRes['rows'],
]);
$snapCount = (int) $pdo->query('SELECT COUNT(*) FROM account_balance_snapshots WHERE family_id = 1')->fetchColumn();
$assert(
    ($imgCommit['status'] ?? '') === 'COMMITTED' && $snapCount === 2,
    'Skärmdump med ACCOUNT_BALANCES importerade 2 saldosnapshots'
);

$imgRb = $bankSvc->rollbackBatch($adminCtx, (int) $imgCommit['batch_id']);
$snapAfter = (int) $pdo->query('SELECT COUNT(*) FROM account_balance_snapshots WHERE family_id = 1')->fetchColumn();
$assert(
    ($imgRb['status'] ?? '') === 'ROLLED_BACK' && $snapAfter === 0,
    'Rollback rullade tillbaka samtliga 2 saldosnapshots rent'
);

// -----------------------------------------------------------------------------
// 4. Förfalskad .pdf (HTML-innehåll) avvisas och raderas omedelbart
// -----------------------------------------------------------------------------
$tmpSpoof = $tmpDir . '/fake_statement.pdf';
file_put_contents($tmpSpoof, "<html><body>not a pdf</body></html>");
$spoofRejected = false;
try {
    $gate->processUpload($adminCtx, $tmpSpoof, 'fake_statement.pdf');
} catch (RuntimeException $e) {
    $spoofRejected = str_contains($e->getMessage(), 'stöds inte');
}
$assert($spoofRejected && !is_file($tmpSpoof), 'Förfalskad .pdf (HTML) avvisades via MIME/magic-bytes och tempfilen raderades direkt');

// -----------------------------------------------------------------------------
// 5. BankRowNormalizer: svenska textdatum, Unicode-minus & hårda mellanslag
// -----------------------------------------------------------------------------
$assert(BankRowNormalizer::normalizeDate('23 dec 2026') === '2026-12-23', 'BankRowNormalizer: "23 dec 2026" -> 2026-12-23');
$assert(BankRowNormalizer::normalizeDate('27 okt 2026') === '2026-10-27', 'BankRowNormalizer: "27 okt 2026" -> 2026-10-27');
$assert(BankRowNormalizer::normalizeDate('1 maj 2026') === '2026-05-01', 'BankRowNormalizer: "1 maj 2026" -> 2026-05-01');
$assert(BankRowNormalizer::normalizeDate('3 januari 2026') === '2026-01-03', 'BankRowNormalizer: "3 januari 2026" -> 2026-01-03');
$assert(BankRowNormalizer::normalizeAmount("\u{2212}2\u{00A0}986,00 kr") === '-2986.00', 'BankRowNormalizer: Unicode-minus + hårt mellanslag + kr');
$assert(BankRowNormalizer::normalizeAmount("\u{2013}150,50 SEK") === '-150.50', 'BankRowNormalizer: en-dash + SEK');

// Städa tempkatalog
@rmdir($tmpDir);
Database::setConnection(null);

echo "\nResultat Tvåspårsimport (AI-dokument): {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);

// -----------------------------------------------------------------------------
// Minimal in-memory SQLite-schema för verifiering
// -----------------------------------------------------------------------------
function createAiDocTestDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec('CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE fx_rates (id INTEGER PRIMARY KEY AUTOINCREMENT, base_currency TEXT NOT NULL, quote_currency TEXT NOT NULL, rate_date TEXT NOT NULL, rate TEXT NOT NULL)');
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
        include_in_net_worth INTEGER NOT NULL DEFAULT 1,
        is_active INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE account_import_aliases (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        source_name TEXT NOT NULL,
        alias_bidx TEXT NOT NULL,
        alias_label_masked TEXT NOT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE ignored_external_accounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        institution TEXT NOT NULL,
        account_number_bidx TEXT NOT NULL,
        label_masked TEXT NOT NULL,
        reason TEXT NULL,
        created_by_user_id INTEGER NULL
    )");
    $pdo->exec("CREATE TABLE column_header_aliases (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        source_profile TEXT NOT NULL,
        source_header TEXT NOT NULL,
        canonical_field TEXT NOT NULL,
        is_active INTEGER NOT NULL DEFAULT 1
    )");
    $pdo->exec("CREATE TABLE import_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NULL,
        source_name TEXT NOT NULL,
        file_kind TEXT NOT NULL,
        target_domain TEXT NOT NULL,
        format_fingerprint TEXT NOT NULL,
        profile_json TEXT NOT NULL,
        default_account_id INTEGER NULL,
        is_verified INTEGER NOT NULL DEFAULT 0,
        created_by_user_id INTEGER NULL,
        last_used_at TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE import_batches (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NULL,
        import_profile_id INTEGER NULL,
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
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE import_staging_sessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token_hash TEXT NOT NULL UNIQUE,
        family_id INTEGER NOT NULL,
        created_by_user_id INTEGER NOT NULL,
        original_filename_clean TEXT NOT NULL,
        file_kind TEXT NOT NULL,
        matched_profile_id INTEGER NULL,
        proposed_profile_json TEXT NOT NULL,
        payload_enc TEXT NOT NULL,
        source_document_enc TEXT NULL,
        gate_reasons_json TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'AWAITING_CONFIRMATION',
        expires_at TEXT NOT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE import_staging_rows (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        import_batch_id INTEGER NOT NULL,
        row_index INTEGER NOT NULL,
        row_type TEXT NOT NULL,
        status TEXT NOT NULL,
        parsed_json TEXT NULL,
        raw_row_json TEXT NULL,
        error_message TEXT NULL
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
        review_status TEXT NOT NULL DEFAULT 'NEEDS_REVIEW',
        is_internal_transfer INTEGER NOT NULL DEFAULT 0,
        raw_row_json TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE transaction_splits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        bank_transaction_id INTEGER NOT NULL
    )");
    $pdo->exec("CREATE TABLE ai_categorization_suggestions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        bank_transaction_id INTEGER NOT NULL
    )");
    $pdo->exec("CREATE TABLE transfer_links (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        from_transaction_id INTEGER NOT NULL,
        to_transaction_id INTEGER NOT NULL
    )");
    $pdo->exec("CREATE TABLE account_balance_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        snapshot_date TEXT NOT NULL,
        balance_sek TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT 'IMPORT',
        import_batch_id INTEGER NULL,
        note TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE investment_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        import_batch_id INTEGER NULL
    )");
    $pdo->exec("CREATE TABLE position_snapshots (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL,
        import_batch_id INTEGER NULL
    )");
    $pdo->exec("CREATE TABLE ai_usage_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NOT NULL,
        user_id INTEGER NULL,
        workflow_type TEXT NOT NULL,
        model_name TEXT NULL,
        tokens_in INTEGER NOT NULL DEFAULT 0,
        tokens_out INTEGER NOT NULL DEFAULT 0,
        cost_usd TEXT NOT NULL,
        cost_sek TEXT NOT NULL,
        fx_usd_sek TEXT NOT NULL,
        latency_ms INTEGER NULL,
        status TEXT NOT NULL DEFAULT 'SUCCESS',
        error_code TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE audit_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        family_id INTEGER NULL,
        user_id INTEGER NULL,
        actor_role TEXT NULL,
        action TEXT NOT NULL,
        entity_type TEXT NULL,
        entity_id TEXT NULL,
        details_json TEXT NULL,
        ip_address TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, name TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE category_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL)");

    return $pdo;
}
