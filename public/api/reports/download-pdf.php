<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Reports\ReportIngestionException;
use MinEkonomi\Services\Reports\ReportPdfGenerator;

Response::requireMethod('GET');

$ctx = TenantGuard::requireFamilyContext(false);
$familyId = $ctx->requireFamilyId();

$rawId = $_GET['report_id'] ?? '';
if (!is_string($rawId) || !ctype_digit($rawId) || (int) $rawId <= 0) {
    Response::error('Ogiltigt rapport-ID (report_id).', 422, 'INVALID_REPORT_ID');
}
$reportId = (int) $rawId;

$regenerate = isset($_GET['regenerate']) && in_array(strtolower(trim((string) $_GET['regenerate'])), ['1', 'true', 'yes'], true);
if ($regenerate && !$ctx->isFamilyAdmin()) {
    Response::error('Endast familjeadministratörer (FAMILY_ADMIN) får tvinga omgenerering av PDF.', 403, 'FORBIDDEN_FAMILY_ADMIN_ONLY');
}

$generator = new ReportPdfGenerator(Database::connection());

try {
    $pdf = $generator->resolveDownloadablePdf($familyId, $reportId, $regenerate);
} catch (ReportIngestionException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Kunde inte generera analys-PDF: ' . $e->getMessage(), 500, 'PDF_ERROR');
}

$absPath = $pdf['absPath'];
$filename = str_replace(["\r", "\n", '"'], '', basename($pdf['downloadFilename']));
$size = @filesize($absPath);

while (ob_get_level() > 0) {
    @ob_end_clean();
}

header('Content-Type: application/pdf');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, max-age=0, must-revalidate');
if ($size !== false) {
    header('Content-Length: ' . $size);
}
readfile($absPath);
exit;
