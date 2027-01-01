<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\UniversalImportGate;

Response::requireMethod('POST');

// Kräver aktiv familjekontext + CSRF-token (både FAMILY_ADMIN och FAMILY_MEMBER)
$ctx = TenantGuard::requireFamilyContext(true);

if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
    Response::error('Ingen fil laddades upp (fältet "file" saknas).', 400, 'FILE_MISSING');
}

$file = $_FILES['file'];
$uploadErr = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
if ($uploadErr !== UPLOAD_ERR_OK) {
    Response::error('Filuppladdningen misslyckades (felkod ' . $uploadErr . ').', 400, 'UPLOAD_ERROR');
}

$originalName = (string) ($file['name'] ?? 'import.csv');
$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
$allowedExt = ['csv', 'xlsx', 'xlsm', 'txt', 'pdf', 'png', 'jpg', 'jpeg', 'webp'];
if (!in_array($ext, $allowedExt, true)) {
    Response::error(
        'Endast .csv, .xlsx, .xlsm, .txt (Spår 1) samt .pdf, .png, .jpg, .jpeg, .webp (Spår 2) stöds för enhetlig import.',
        400,
        'INVALID_FILE_TYPE'
    );
}

$isAiDocument = in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true);
$maxBytes = $isAiDocument
    ? max(1024, (int) Config::get('mindstudio.extract_max_file_bytes', 10 * 1024 * 1024))
    : (max(1, (int) Config::get('storage.max_upload_mb', 15)) * 1024 * 1024);
$sizeBytes = (int) ($file['size'] ?? 0);
if ($sizeBytes <= 0 || $sizeBytes > $maxBytes) {
    $maxMbLabel = (int) round($maxBytes / (1024 * 1024));
    Response::error(sprintf('Filstorleken måste vara mellan 1 byte och %d MB.', $maxMbLabel), 400, 'FILE_TOO_LARGE');
}

$tmpDir = rtrim((string) Config::get('storage.tmp_uploads_path', MIN_EKONOMI_ROOT . '/storage/tmp_uploads'), '/\\');
if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0750, true)) {
    Response::error('Kunde inte förbereda temporär uppladdningskatalog.', 500, 'TMP_DIR_ERROR');
}

$tmpPath = $tmpDir . DIRECTORY_SEPARATOR . 'univ_' . bin2hex(random_bytes(16)) . '.tmp';
$phpTmpName = (string) ($file['tmp_name'] ?? '');

if (!is_uploaded_file($phpTmpName) || !move_uploaded_file($phpTmpName, $tmpPath)) {
    @unlink($tmpPath);
    Response::error('Kunde inte ta emot den uppladdade filen säkert.', 500, 'UPLOAD_MOVE_FAILED');
}

$forceAiAnalysis = !empty($_POST['force_ai_analysis']) && (string) $_POST['force_ai_analysis'] !== '0';
if ($forceAiAnalysis && !$ctx->isFamilyAdmin()) {
    @unlink($tmpPath);
    Response::error('Endast Familjeadministratör kan tvinga AI-formatanalys.', 403, 'FORBIDDEN');
}

$requestedProfileId = null;
if (isset($_POST['profile_id']) && is_numeric($_POST['profile_id']) && (int) $_POST['profile_id'] > 0) {
    $requestedProfileId = (int) $_POST['profile_id'];
}

$gate = new UniversalImportGate();

try {
    $result = $gate->processUpload($ctx, $tmpPath, $originalName, false, $forceAiAnalysis, $requestedProfileId);
    if (($result['status'] ?? '') === 'NEEDS_CONFIRMATION') {
        Response::ok($result, [], 202);
    }
    Response::ok($result, [], 201);
} catch (PDOException $e) {
    if (is_file($tmpPath)) {
        @unlink($tmpPath);
    }
    $errorId = Response::logError($e);
    $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
    $sqlState = isset($e->errorInfo[0]) ? (string) $e->errorInfo[0] : (string) $e->getCode();
    $details = [];
    if (Config::isLoaded() && Config::isDebug()) {
        $details = [
            'sqlstate'    => $sqlState,
            'driver_code' => $driverCode,
            'file'        => basename($e->getFile()),
            'line'        => $e->getLine(),
            'detail'      => PiiScrubber::scrubString($e->getMessage()),
        ];
    }
    $hint = ($driverCode === 1153 || $driverCode === 2006)
        ? ' Kontrollera MySQL wait_timeout och max_allowed_packet.'
        : '';
    Response::error(
        sprintf('Databasfel efter dokumentanalys (felkod %d).%s Försök igen eller kontakta administratören.', $driverCode, $hint),
        500,
        'DATABASE_ERROR',
        $details,
        $errorId
    );
} catch (RuntimeException|InvalidArgumentException $e) {
    if (is_file($tmpPath)) {
        @unlink($tmpPath);
    }
    $status = $e->getCode() === 403 ? 403 : 422;
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'UNIVERSAL_IMPORT_ERROR');
} catch (Throwable $e) {
    if (is_file($tmpPath)) {
        @unlink($tmpPath);
    }
    Response::handleException($e);
}
