<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Reports\ReportIngestionException;
use MinEkonomi\Services\Reports\ReportIngestionService;

Response::requireMethod('GET');

$ctx = TenantGuard::requireFamilyContext(false);

$rawId = $_GET['report_file_id'] ?? $_GET['file_id'] ?? '';
if (!is_string($rawId) || !ctype_digit($rawId) || (int) $rawId <= 0) {
    Response::error('Ogiltigt fil-ID (report_file_id).', 422, 'INVALID_FILE_ID');
}
$reportFileId = (int) $rawId;

$service = new ReportIngestionService(Database::connection());

try {
    $file = $service->resolveDownloadableFile($ctx, $reportFileId);
} catch (ReportIngestionException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Kunde inte hämta filen: ' . $e->getMessage(), 500, 'DOWNLOAD_ERROR');
}

$absPath = $file['absPath'];
$origName = str_replace(["\r", "\n", '"'], '', basename($file['originalFilename']));
if ($origName === '') {
    $origName = 'rapport_' . $reportFileId . '.bin';
}
$asciiFallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $origName) ?: ('rapport_' . $reportFileId);
$mimeType = $file['mimeType'] !== '' ? $file['mimeType'] : 'application/octet-stream';
$size = @filesize($absPath);

while (ob_get_level() > 0) {
    @ob_end_clean();
}

header('Content-Type: ' . $mimeType);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: attachment; filename="' . $asciiFallback . '"; filename*=UTF-8\'\'' . rawurlencode($origName));
header('Cache-Control: private, max-age=0, must-revalidate');
if ($size !== false) {
    header('Content-Length: ' . $size);
}
readfile($absPath);
exit;
