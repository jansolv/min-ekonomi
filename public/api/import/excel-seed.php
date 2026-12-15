<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\ExcelSeedImporter;

$method = Response::requireMethod(['GET', 'POST']);

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $pdo = Database::connection();

    $stmt = $pdo->prepare(
        "SELECT id, original_filename, status, total_rows, inserted_new, skipped_duplicates, summary_json, committed_at, created_at
         FROM import_batches
         WHERE family_id = :fid AND source_type = 'EXCEL_SEED'
         ORDER BY created_at DESC
         LIMIT 20"
    );
    $stmt->execute([':fid' => $ctx->requireFamilyId()]);
    $batches = array_map(static function (array $r): array {
        $summary = is_string($r['summary_json']) ? json_decode($r['summary_json'], true) : null;
        return [
            'id'                => (int) $r['id'],
            'original_filename' => (string) $r['original_filename'],
            'status'            => (string) $r['status'],
            'total_rows'        => (int) $r['total_rows'],
            'inserted_new'      => (int) $r['inserted_new'],
            'summary'           => is_array($summary) ? $summary : null,
            'committed_at'      => $r['committed_at'] !== null ? (string) $r['committed_at'] : null,
            'created_at'        => (string) $r['created_at'],
        ];
    }, $stmt->fetchAll());

    Response::ok([
        'batches'    => $batches,
        'can_manage' => $ctx->isFamilyAdmin(),
    ]);
}

// POST: antingen JSON-åtgärd (cleanup_misimported) eller multipart filuppladdning (.xlsx / .xlsm) — endast FAMILY_ADMIN
$ctx = TenantGuard::requireFamilyAdmin(true);
$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));

if (str_contains($contentType, 'application/json')) {
    $body = Response::readJsonBody();
    $action = strtolower(trim((string) ($body['action'] ?? '')));

    if ($action === 'cleanup_misimported') {
        $importer = new ExcelSeedImporter();
        $cleanup = $importer->cleanupMisimportedAccountCategories($ctx);
        Response::ok(['cleanup' => $cleanup]);
    }

    if ($action === 'reset_seed') {
        $importer = new ExcelSeedImporter();
        try {
            $reset = $importer->resetSeedData($ctx);
            Response::ok([
                'reset'   => $reset,
                'message' => 'Kategorier, kategoriregler och budgetar har rensats för familjen.',
            ]);
        } catch (RuntimeException $e) {
            Response::error($e->getMessage(), 409, 'SEED_RESET_BLOCKED');
        }
    }

    Response::error('Okänd åtgärd för Excel Seed-endpointen.', 400, 'INVALID_ACTION');
}

if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
    Response::error('Ingen fil laddades upp (fältet "file" saknas).', 400, 'FILE_MISSING');
}

$file = $_FILES['file'];
$uploadErr = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
if ($uploadErr !== UPLOAD_ERR_OK) {
    Response::error('Filuppladdningen misslyckades (felkod ' . $uploadErr . ').', 400, 'UPLOAD_ERROR');
}

$originalName = (string) ($file['name'] ?? 'upload.xlsx');
$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
if (!in_array($ext, ['xlsx', 'xlsm'], true)) {
    Response::error('Endast Excel-filer (.xlsx eller .xlsm) stöds för Excel Seed-import.', 400, 'INVALID_FILE_TYPE');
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

$tmpPath = $tmpDir . DIRECTORY_SEPARATOR . 'seed_' . bin2hex(random_bytes(16)) . '.tmp';
$phpTmpName = (string) ($file['tmp_name'] ?? '');

if (!is_uploaded_file($phpTmpName) || !move_uploaded_file($phpTmpName, $tmpPath)) {
    @unlink($tmpPath);
    Response::error('Kunde inte ta emot den uppladdade filen säkert.', 500, 'UPLOAD_MOVE_FAILED');
}

// Verifiera ZIP-magiska bytes ("PK") innan XML-parsning
$head = @file_get_contents($tmpPath, false, null, 0, 2);
if ($head !== 'PK') {
    @unlink($tmpPath);
    Response::error('Filen är inte ett giltigt .xlsx/.xlsm-arkiv.', 400, 'INVALID_XLSX_ARCHIVE');
}

$mode = strtoupper(trim((string) ($_POST['mode'] ?? ExcelSeedImporter::MODE_AUTO)));
$rawYear = $_POST['target_year'] ?? $_POST['budget_year'] ?? null;
$targetYear = ($rawYear !== null && ctype_digit((string) $rawYear))
    ? (int) $rawYear
    : null;
$cleanupMisimported = ($_POST['cleanup_misimported'] ?? '1') !== '0';

$importer = new ExcelSeedImporter();

try {
    $receipt = $importer->importFromTempFile($ctx, $tmpPath, $originalName, $mode, $targetYear, $cleanupMisimported);
    Response::ok($receipt, [], 201);
} catch (RuntimeException|InvalidArgumentException $e) {
    if (is_file($tmpPath)) {
        @unlink($tmpPath);
    }
    Response::error($e->getMessage(), 422, 'EXCEL_SEED_PARSE_ERROR');
}
