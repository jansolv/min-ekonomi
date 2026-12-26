<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Accounts\AccountService;
use MinEkonomi\Services\Import\BankImportService;
use MinEkonomi\Services\Import\GenericBankCsvImporter;

$method = Response::requireMethod(['GET', 'POST']);

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $familyId = $ctx->requireFamilyId();

    $importService = new BankImportService();
    $genericImporter = new GenericBankCsvImporter();
    $accountService = new AccountService();

    $batches = $importService->listBatches($familyId, 30, $ctx->userId);
    $quarantine = $importService->listQuarantineRows($familyId);
    $accounts = $accountService->listAccounts($familyId, false, $ctx->userId);
    $aliases = $genericImporter->listAliases($familyId);

    Response::ok([
        'batches'          => $batches,
        'quarantine_count' => count($quarantine),
        'accounts'         => $accounts,
        'aliases'          => $aliases,
        'can_rollback'     => $ctx->isFamilyAdmin(),
    ]);
}

// POST: multipart filuppladdning (både FAMILY_ADMIN och FAMILY_MEMBER)
$ctx = TenantGuard::requireFamilyContext(true);
$familyId = $ctx->requireFamilyId();

if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
    Response::error('Ingen fil laddades upp (fältet "file" saknas).', 400, 'FILE_MISSING');
}

$file = $_FILES['file'];
$uploadErr = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
if ($uploadErr !== UPLOAD_ERR_OK) {
    Response::error('Filuppladdningen misslyckades (felkod ' . $uploadErr . ').', 400, 'UPLOAD_ERROR');
}

$originalName = (string) ($file['name'] ?? 'bank_import.csv');
$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
if (!in_array($ext, ['csv', 'xlsx', 'xlsm', 'pdf', 'txt'], true)) {
    Response::error('Endast .csv, .xlsx, .xlsm eller text-.pdf stöds för bankimport.', 400, 'INVALID_FILE_TYPE');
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

$tmpPath = $tmpDir . DIRECTORY_SEPARATOR . 'bank_' . bin2hex(random_bytes(16)) . '.tmp';
$phpTmpName = (string) ($file['tmp_name'] ?? '');

if (!is_uploaded_file($phpTmpName) || !move_uploaded_file($phpTmpName, $tmpPath)) {
    @unlink($tmpPath);
    Response::error('Kunde inte ta emot den uppladdade filen säkert.', 500, 'UPLOAD_MOVE_FAILED');
}

$action = strtolower(trim((string) ($_POST['action'] ?? 'import')));
$sourceProfile = trim((string) ($_POST['source_profile'] ?? 'GENERIC_BANK'));

if ($action === 'inspect') {
    try {
        $generic = new GenericBankCsvImporter();
        $inspection = $generic->inspectHeadersAndSample($tmpPath, $originalName, $familyId, $sourceProfile);
        Response::ok($inspection);
    } catch (RuntimeException|InvalidArgumentException $e) {
        Response::error($e->getMessage(), 422, 'BANK_INSPECT_ERROR');
    } finally {
        if (is_file($tmpPath)) {
            @unlink($tmpPath);
        }
    }
}

$importerMode = strtoupper(trim((string) ($_POST['importer_mode'] ?? 'AUTO')));
$rawAccountId = $_POST['account_id'] ?? null;
$accountId = ($rawAccountId !== null && ctype_digit((string) $rawAccountId) && (int) $rawAccountId > 0)
    ? (int) $rawAccountId
    : null;

$columnMapping = [];
if (!empty($_POST['column_mapping']) && is_string($_POST['column_mapping'])) {
    $decoded = json_decode($_POST['column_mapping'], true);
    if (is_array($decoded)) {
        $columnMapping = $decoded;
    }
}

$options = [
    'source_profile'  => $sourceProfile,
    'column_mapping'  => $columnMapping,
    'persist_mapping' => ($_POST['persist_mapping'] ?? '1') !== '0',
    'run_pipeline'    => ($_POST['run_pipeline'] ?? '1') !== '0',
    'invert_amounts'  => ($_POST['invert_amounts'] ?? '0') === '1',
];

$service = new BankImportService();

try {
    $receipt = $service->importFromTempFile($ctx, $tmpPath, $originalName, $importerMode, $accountId, $options);
    Response::ok($receipt, [], 201);
} catch (RuntimeException|InvalidArgumentException $e) {
    if (is_file($tmpPath)) {
        @unlink($tmpPath);
    }
    Response::error($e->getMessage(), 422, 'BANK_IMPORT_ERROR');
}
