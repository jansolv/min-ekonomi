<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\AvanzaAccountGate;
use MinEkonomi\Services\Import\AvanzaCsvImporter;
use MinEkonomi\Services\Import\AvanzaPositionsImporter;

$method = Response::requireMethod(['GET', 'POST']);

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $familyId = $ctx->requireFamilyId();

    $gate = new AvanzaAccountGate();
    $batches = $gate->listAvanzaBatches($familyId, 30);
    $ignored = $gate->listIgnoredAccounts($familyId);

    $invStmt = Database::connection()->prepare(
        "SELECT id, display_name, account_number_masked, institution
         FROM accounts
         WHERE family_id = :fid AND account_category = 'INVESTMENT' AND is_active = 1
         ORDER BY display_name ASC"
    );
    $invStmt->execute([':fid' => $familyId]);
    $investmentAccounts = array_map(static fn (array $r): array => [
        'id'                    => (int) $r['id'],
        'display_name'          => (string) $r['display_name'],
        'account_number_masked' => (string) ($r['account_number_masked'] ?? ''),
        'institution'           => (string) ($r['institution'] ?? 'Avanza'),
    ], $invStmt->fetchAll());

    Response::ok([
        'batches'               => $batches,
        'ignored_accounts'      => $ignored,
        'ignored_count'         => count($ignored),
        'investment_accounts'   => $investmentAccounts,
        'can_resolve_gate'      => $ctx->isFamilyAdmin(),
    ]);
}

// POST: multipart uppladdning av Avanza transaktioner.csv eller positioner.csv
$ctx = TenantGuard::requireFamilyContext(true);

if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
    Response::error('Ingen Avanza-fil laddades upp.', 400, 'FILE_MISSING');
}

$file = $_FILES['file'];
$uploadErr = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
if ($uploadErr !== UPLOAD_ERR_OK) {
    Response::error('Filuppladdningen misslyckades (felkod ' . $uploadErr . ').', 400, 'UPLOAD_ERROR');
}

$originalName = (string) ($file['name'] ?? 'avanza.csv');
$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
if (!in_array($ext, ['csv', 'txt'], true)) {
    Response::error('Endast .csv eller .txt stöds för Avanza-import.', 400, 'INVALID_FILE_TYPE');
}

$maxMb = max(1, (int) Config::get('storage.max_upload_mb', 15));
$sizeBytes = (int) ($file['size'] ?? 0);
if ($sizeBytes <= 0 || $sizeBytes > ($maxMb * 1024 * 1024)) {
    Response::error(sprintf('Filstorleken måste vara mellan 1 byte och %d MB.', $maxMb), 400, 'FILE_TOO_LARGE');
}

$tmpDir = rtrim((string) Config::get('storage.tmp_uploads_path', MIN_EKONOMI_ROOT . '/storage/tmp_uploads'), '/\\');
if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0750, true)) {
    Response::error('Kunde inte förbereda temporär uppladdningskatalog.', 500, 'TMP_DIR_ERROR');
}

$tmpPath = $tmpDir . DIRECTORY_SEPARATOR . 'avanza_' . bin2hex(random_bytes(16)) . '.tmp';
$phpTmpName = (string) ($file['tmp_name'] ?? '');

if (!is_uploaded_file($phpTmpName) || !move_uploaded_file($phpTmpName, $tmpPath)) {
    @unlink($tmpPath);
    Response::error('Kunde inte ta emot den uppladdade Avanza-filen säkert.', 500, 'UPLOAD_MOVE_FAILED');
}

$requestedType = strtoupper(trim((string) ($_POST['avanza_type'] ?? 'AUTO')));
$snapshotDate = isset($_POST['snapshot_date']) ? trim((string) $_POST['snapshot_date']) : null;

$gate = new AvanzaAccountGate();

try {
    $sourceType = in_array($requestedType, ['AVANZA_TRANSACTIONS', 'AVANZA_POSITIONS'], true)
        ? $requestedType
        : $gate->detectAvanzaSourceType($tmpPath, $originalName);

    if ($sourceType === 'AVANZA_POSITIONS') {
        $importer = new AvanzaPositionsImporter(null, null, $gate);
        $receipt = $importer->importFromTempFile($ctx, $tmpPath, $originalName, $snapshotDate);
    } else {
        $importer = new AvanzaCsvImporter(null, null, $gate);
        $receipt = $importer->importFromTempFile($ctx, $tmpPath, $originalName);
    }

    if (($receipt['status'] ?? '') === 'AWAITING_ACCOUNT_GATE') {
        // Behåll staging-filen tills FAMILY_ADMIN godkänner eller avbryter i avanza-gate.php
        Response::ok($receipt, [], 202);
    }

    Response::ok($receipt, [], 201);
} catch (RuntimeException|InvalidArgumentException $e) {
    if (is_file($tmpPath)) {
        @unlink($tmpPath);
    }
    Response::error($e->getMessage(), 422, 'AVANZA_IMPORT_ERROR');
}
