#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Verifieringsskript för globala importmallar (SYSTEM_ADMIN):
 *   1. RBAC: FAMILY_ADMIN och FAMILY_MEMBER nekas på samtliga metoder i GlobalImportProfileService
 *      (och public/api/sysadmin/import-profiles.php använder TenantGuard::requireSystemAdmin(true)).
 *   2. Befordran av verifierad familjeprofil med default_account_id + känsligt kontonummer/nycklar
 *      skapar en sanitiserad global kopia (family_id=NULL, default_account_id=NULL, is_verified=1, PII-tvättad)
 *      utan att röra källfamiljens profil.
 *   3. NULL-dubblettskydd: återbefordran av samma format_fingerprint utan overwrite ger conflict=true;
 *      med overwrite=true uppdateras den enda globala raden (COUNT(*)=1).
 *   4. Familj B (family_id=2) auto-matchar den nya globala mallen med 0 AI-tokens via ImportProfileMatcher;
 *      efter inaktivering (is_verified=0) matchar Familj B den inte längre.
 *   5. importGlobalJson(), updateGlobalProfile(), deleteGlobalProfile() (ON DELETE SET NULL på import_batches)
 *      och audit_logs (GLOBAL_IMPORT_PROFILE_PUBLISHED / UPDATED / DELETED).
 *   6. listDashboard() exponerar aldrig family_id, kontonamn eller default_account_id på promotable_family_profiles.
 *
 * Körs via CLI: php -d extension=pdo_sqlite tests/verify_global_profiles.php
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

define('MIN_EKONOMI_SKIP_ENV_LOAD', true);
require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Import\GlobalImportProfileService;
use MinEkonomi\Services\Import\ImportProfileMatcher;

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
    fwrite(STDERR, "[FAIL] PDO SQLite-drivrutin krävs för verify_global_profiles.php\n");
    exit(1);
}

Config::loadArray([
    'app' => ['timezone' => 'Europe/Stockholm'],
]);

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('CREATE TABLE families (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
$pdo->exec("CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, display_name TEXT NOT NULL, account_number_masked TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1)");
$pdo->exec("CREATE TABLE account_import_aliases (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NOT NULL, account_id INTEGER NOT NULL, source_name TEXT NOT NULL, alias_bidx TEXT NOT NULL, alias_label_masked TEXT NOT NULL)");
$pdo->exec("CREATE TABLE import_profiles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NULL REFERENCES families(id) ON DELETE CASCADE,
    source_name TEXT NOT NULL,
    file_kind TEXT NOT NULL DEFAULT 'CSV',
    target_domain TEXT NOT NULL,
    format_fingerprint CHAR(64) NOT NULL,
    profile_json TEXT NOT NULL,
    default_account_id INTEGER NULL REFERENCES accounts(id) ON DELETE SET NULL,
    is_verified INTEGER NOT NULL DEFAULT 0,
    created_by_user_id INTEGER NULL,
    last_used_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("CREATE TABLE import_batches (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    family_id INTEGER NOT NULL,
    import_profile_id INTEGER NULL REFERENCES import_profiles(id) ON DELETE SET NULL,
    source_type TEXT NOT NULL,
    original_filename TEXT NOT NULL
)");
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, family_id INTEGER NULL, user_id INTEGER NULL, actor_role TEXT NOT NULL, action TEXT NOT NULL, entity_type TEXT NULL, entity_id TEXT NULL, metadata_json TEXT NULL, ip_address TEXT NULL)');

$pdo->exec("INSERT INTO families (id, name) VALUES (1, 'Familj A'), (2, 'Familj B')");
$pdo->exec("INSERT INTO users (id, email) VALUES (1, 'sysadmin@example.com'), (2, 'admin@familja.se'), (3, 'member@familja.se')");
$pdo->exec("INSERT INTO accounts (id, family_id, display_name, account_number_masked) VALUES (10, 1, 'Familj A Privatkonto', '****-4')");

Database::setConnection($pdo);

$sysadminCtx = new TenantContext(1, 'sysadmin@example.com', 'Sysadmin', true, 1, 'Familj A', 'FAMILY_ADMIN', 120, 'csrf-1');
$famAdminCtx = new TenantContext(2, 'admin@familja.se', 'Admin A', false, 1, 'Familj A', 'FAMILY_ADMIN', 120, 'csrf-2');
$famMemberCtx = new TenantContext(3, 'member@familja.se', 'Medlem A', false, 1, 'Familj A', 'FAMILY_MEMBER', 120, 'csrf-3');

$service = new GlobalImportProfileService($pdo);
$matcher = new ImportProfileMatcher($pdo);

// Seed: verifierad familjeprofil för Familj A med default_account_id och känsligt kontonummer/nycklar
$headers = ['Bokf.datum', 'Beskrivning', 'Belopp', 'Saldo'];
$fp = ImportProfileMatcher::computeFingerprint('PDF_TEXT', $headers);
$dirtyJson = [
    'header_row_index' => 6,
    'expected_headers' => $headers,
    'column_map'       => [
        'booking_date'        => 'Bokf.datum',
        'description'         => 'Beskrivning',
        'amount'              => 'Belopp',
        'running_balance_sek' => 'Saldo',
    ],
    'parsing_rules'    => [
        'date_format'          => 'YYYY-MM-DD',
        'decimal_separator'    => ',',
        'invert_amount_sign'   => false,
        'skip_footer_patterns' => ['Konto 9150-443.374-4 sidfot'],
    ],
    'account_source'   => [
        'mode'                 => 'METADATA_CELL',
        'metadata_row_index'   => 3,
        'metadata_col_index'   => 0,
        'detected_placeholder' => '<ACCOUNT_NO_1>',
    ],
    'default_account_id' => 10,
    'account_id'         => 10,
    'reasoning'          => 'Konto 9150-443.374-4 matchar bankutdrag',
    'value_mappings'     => [],
];
$pdo->prepare(
    "INSERT INTO import_profiles (family_id, source_name, file_kind, target_domain, format_fingerprint, profile_json, default_account_id, is_verified, created_by_user_id)
     VALUES (1, 'NordBanken 9150-443.374-4', 'PDF_TEXT', 'BANK_TRANSACTIONS', :fp, :pjson, 10, 1, 2)"
)->execute([
    ':fp'    => $fp,
    ':pjson' => json_encode($dirtyJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
]);
$familyProfileId = (int) $pdo->lastInsertId();

// 1. RBAC-kontroll
$apiCode = (string) file_get_contents(dirname(__DIR__) . '/public/api/sysadmin/import-profiles.php');
$assert(
    str_contains($apiCode, 'TenantGuard::requireSystemAdmin(true)'),
    'API-endpointen /api/sysadmin/import-profiles.php skyddas av TenantGuard::requireSystemAdmin(true)'
);

$blockedAdmin = 0;
foreach (['list', 'promote', 'import', 'update', 'delete'] as $op) {
    try {
        match ($op) {
            'list'    => $service->listDashboard($famAdminCtx),
            'promote' => $service->promoteFamilyProfile($famAdminCtx, $familyProfileId),
            'import'  => $service->importGlobalJson($famAdminCtx, ['source_name' => 'X', 'file_kind' => 'CSV', 'target_domain' => 'BANK_TRANSACTIONS', 'profile_json' => ['expected_headers' => ['Datum', 'Belopp']]]),
            'update'  => $service->updateGlobalProfile($famAdminCtx, 1, ['source_name' => 'Y']),
            'delete'  => $service->deleteGlobalProfile($famAdminCtx, 1),
        };
    } catch (RuntimeException) {
        $blockedAdmin++;
    }
}
$blockedMember = 0;
try {
    $service->listDashboard($famMemberCtx);
} catch (RuntimeException) {
    $blockedMember++;
}
try {
    $service->promoteFamilyProfile($famMemberCtx, $familyProfileId);
} catch (RuntimeException) {
    $blockedMember++;
}
$assert($blockedAdmin === 5 && $blockedMember === 2, 'RBAC: FAMILY_ADMIN och FAMILY_MEMBER nekas på samtliga globala malloperationer');

// 2. Dashboard-sekretess (inga privata familjefält läcker)
$dashBefore = $service->listDashboard($sysadminCtx);
$promoItem = $dashBefore['promotable_family_profiles'][0] ?? [];
$assert(
    count($dashBefore['promotable_family_profiles']) === 1
    && !array_key_exists('family_id', $promoItem)
    && !array_key_exists('default_account_id', $promoItem)
    && !array_key_exists('account_number_masked', $promoItem)
    && ($promoItem['has_global_match'] ?? true) === false,
    'listDashboard() exponerar enbart teknisk strukturmetadata (aldrig family_id, kontonamn eller default_account_id)'
);

// 3. Befordra verifierad familjeprofil -> global mall (sanitisering + PII-tvätt + behåll källprofil)
$promoted = $service->promoteFamilyProfile($sysadminCtx, $familyProfileId, [
    'source_name' => 'NordBanken Kontoutdrag PDF',
]);
$globalProf = $promoted['profile'] ?? [];
$globalId = (int) ($globalProf['id'] ?? 0);
$gpJsonStr = json_encode($globalProf['profile_json'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
$srcStillExists = (int) $pdo->query("SELECT COUNT(*) FROM import_profiles WHERE id = {$familyProfileId} AND family_id = 1 AND default_account_id = 10")->fetchColumn();

$assert(
    ($promoted['conflict'] ?? true) === false
    && ($promoted['action'] ?? '') === 'PUBLISHED'
    && $globalId > 0
    && $globalProf['family_id'] === null
    && $globalProf['default_account_id'] === null
    && $globalProf['is_verified'] === true
    && $globalProf['source_name'] === 'NordBanken Kontoutdrag PDF'
    && !str_contains($gpJsonStr, '9150-443.374-4')
    && !str_contains($gpJsonStr, 'default_account_id')
    && !str_contains($gpJsonStr, 'detected_placeholder')
    && !str_contains($gpJsonStr, '"account_id"')
    && str_contains($gpJsonStr, '[KONTONR-MASKERAT]')
    && $srcStillExists === 1,
    'Befordran skapade sanitiserad global mall (family_id=NULL, default_account_id=NULL, PII-tvättad) och lämnade källfamiljens profil orörd'
);

// 4. NULL-dubblettskydd
$conflictRes = $service->promoteFamilyProfile($sysadminCtx, $familyProfileId, [
    'source_name' => 'Dubblettförsök',
]);
$countGlobalBeforeOverwrite = (int) $pdo->query("SELECT COUNT(*) FROM import_profiles WHERE family_id IS NULL AND format_fingerprint = '{$fp}'")->fetchColumn();
$overwriteRes = $service->promoteFamilyProfile($sysadminCtx, $familyProfileId, [
    'source_name' => 'NordBanken Kontoutdrag PDF v2',
    'overwrite'   => true,
]);
$countGlobalAfterOverwrite = (int) $pdo->query("SELECT COUNT(*) FROM import_profiles WHERE family_id IS NULL AND format_fingerprint = '{$fp}'")->fetchColumn();

$assert(
    ($conflictRes['conflict'] ?? false) === true
    && $countGlobalBeforeOverwrite === 1
    && ($overwriteRes['action'] ?? '') === 'UPDATED'
    && (int) ($overwriteRes['profile']['id'] ?? 0) === $globalId
    && $overwriteRes['profile']['source_name'] === 'NordBanken Kontoutdrag PDF v2'
    && $countGlobalAfterOverwrite === 1,
    'NULL-dubblettskydd: återbefordran utan overwrite ger conflict=true och med overwrite=true uppdateras enda globala raden (COUNT=1)'
);

// 5. Familj B auto-matchar den globala mallen med 0 AI-tokens (och matchar inte om den inaktiveras)
$extractedFamB = [
    'file_kind' => 'PDF_TEXT',
    'rows'      => [
        ['row_index' => 0, 'cells' => ['Konto', '9169-999.888-1']],
        ['row_index' => 1, 'cells' => ['Bokf.datum', 'Beskrivning', 'Belopp', 'Saldo']],
        ['row_index' => 2, 'cells' => ['2026-12-20', 'ICA', '-100,00', '900,00']],
    ],
];
$matchFamB = $matcher->match(2, $extractedFamB);
$assert(
    $matchFamB['match_type'] === 'EXACT'
    && is_array($matchFamB['profile'])
    && $matchFamB['profile']['is_global'] === true
    && (int) $matchFamB['profile']['id'] === $globalId,
    'Familj B (helt annan tenant) matchar automatiskt den nya globala mallen med 0 AI-tokens'
);

// Inaktivera global mall -> Familj B ska inte längre matcha den
$service->updateGlobalProfile($sysadminCtx, $globalId, ['is_verified' => false]);
$matchFamBInactive = $matcher->match(2, $extractedFamB);
$assert(
    $matchFamBInactive['match_type'] !== 'EXACT',
    'Inaktiverad global mall (is_verified=0) matchas inte automatiskt av Familj B'
);

// Prioritetstest: Familj A:s verifierade lokala profil vinner alltid över aktiv global mall
$service->updateGlobalProfile($sysadminCtx, $globalId, ['is_verified' => true]);
$matchFamA = $matcher->match(1, $extractedFamB);
$assert(
    $matchFamA['match_type'] === 'EXACT'
    && $matchFamA['profile']['is_global'] === false
    && (int) $matchFamA['profile']['id'] === $familyProfileId,
    'Matchningsprioritet: Familj A:s egen verifierade profil väljs alltid före aktiv global mall'
);

// has_global_match flagga i listProfiles()
$famAProfiles = $matcher->listProfiles(1, true);
$famALocal = array_values(array_filter($famAProfiles, static fn (array $p): bool => (int) $p['id'] === $familyProfileId))[0] ?? null;
$assert(
    is_array($famALocal) && ($famALocal['has_global_match'] ?? false) === true,
    'listProfiles() sätter has_global_match = true när en matchande aktiv global mall finns'
);

// 6. importGlobalJson() + deleteGlobalProfile() (ON DELETE SET NULL på import_batches) + audit_logs
$jsonImportRes = $service->importGlobalJson($sysadminCtx, [
    'source_name'   => 'TestBank CSV',
    'file_kind'     => 'CSV',
    'target_domain' => 'BANK_TRANSACTIONS',
    'profile_json'  => [
        'header_row_index' => 0,
        'expected_headers' => ['Datum', 'Text', 'Belopp'],
        'column_map'       => ['booking_date' => 'Datum', 'description' => 'Text', 'amount' => 'Belopp'],
        'parsing_rules'    => ['date_format' => 'YYYY-MM-DD', 'decimal_separator' => ',', 'invert_amount_sign' => false],
        'account_source'   => ['mode' => 'NONE'],
    ],
]);
$importedId = (int) ($jsonImportRes['profile']['id'] ?? 0);
$pdo->prepare("INSERT INTO import_batches (family_id, import_profile_id, source_type, original_filename) VALUES (1, :pid, 'UNIVERSAL_IMPORT', 'test.csv')")
    ->execute([':pid' => $importedId]);
$batchId = (int) $pdo->lastInsertId();

$service->deleteGlobalProfile($sysadminCtx, $importedId);
$batchProfileAfterDelete = $pdo->query("SELECT import_profile_id FROM import_batches WHERE id = {$batchId}")->fetchColumn();
$assert(
    $importedId > 0 && $batchProfileAfterDelete === null,
    'importGlobalJson() och deleteGlobalProfile() fungerar samt nollställer historiska import_batches.import_profile_id säkert (ON DELETE SET NULL)'
);

$auditActions = $pdo->query("SELECT action FROM audit_logs ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
$assert(
    in_array('GLOBAL_IMPORT_PROFILE_PUBLISHED', $auditActions, true)
    && in_array('GLOBAL_IMPORT_PROFILE_UPDATED', $auditActions, true)
    && in_array('GLOBAL_IMPORT_PROFILE_DELETED', $auditActions, true),
    'audit_logs innehåller GLOBAL_IMPORT_PROFILE_PUBLISHED, GLOBAL_IMPORT_PROFILE_UPDATED och GLOBAL_IMPORT_PROFILE_DELETED'
);

Database::setConnection(null);

echo "\nResultat globala importmallar: {$passed} godkända, {$failed} misslyckade.\n";
exit($failed > 0 ? 1 : 0);
