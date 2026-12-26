<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Reports\ReportAnalysisService;
use MinEkonomi\Services\Reports\ReportIngestionException;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$service = new ReportAnalysisService(Database::connection());

try {
    if ($method === 'GET') {
        $ctx = TenantGuard::requireFamilyAdmin(false);
        $yearRaw = $_GET['year'] ?? null;
        $year = is_numeric($yearRaw) && (int) $yearRaw > 0 ? (int) $yearRaw : null;
        $quarter = isset($_GET['quarter']) ? (string) $_GET['quarter'] : 'ALL';
        $result = $service->listAnalyzedReportsForEasyRead($ctx, $year, $quarter);
        Response::ok($result);
    }

    if ($method === 'POST') {
        if (function_exists('set_time_limit')) {
            @set_time_limit(200);
        }
        $ctx = TenantGuard::requireFamilyAdmin(true);
        $body = Response::readJsonBody();
        $reportId = isset($body['report_id']) && is_numeric($body['report_id']) ? (int) $body['report_id'] : 0;
        if ($reportId <= 0) {
            Response::error('Ogiltigt report_id.', 422, 'INVALID_REPORT_ID');
        }
        $result = $service->rewriteReportEasyRead($ctx, $reportId);
        Response::ok($result);
    }

    Response::error('HTTP-metoden stöds inte.', 405, 'METHOD_NOT_ALLOWED');
} catch (ReportIngestionException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Lättläst omskrivning misslyckades: ' . $e->getMessage(), 500, 'EASYREAD_REWRITE_ERROR');
}
