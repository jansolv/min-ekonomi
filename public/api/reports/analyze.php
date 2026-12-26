<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Reports\ReportAnalysisService;
use MinEkonomi\Services\Reports\ReportIngestionException;

Response::requireMethod('POST');

if (function_exists('set_time_limit')) {
    @set_time_limit(200);
}

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$reportId = isset($body['report_id']) && is_numeric($body['report_id']) ? (int) $body['report_id'] : null;
if ($reportId !== null && $reportId <= 0) {
    $reportId = null;
}

$assetIdRaw = $body['asset_id'] ?? $body['family_asset_id'] ?? null;
$assetId = is_numeric($assetIdRaw) && (int) $assetIdRaw > 0 ? (int) $assetIdRaw : null;

$yearRaw = $body['year'] ?? $body['report_year'] ?? null;
$year = is_numeric($yearRaw) && (int) $yearRaw > 0 ? (int) $yearRaw : null;

$quarterRaw = $body['quarter'] ?? $body['report_quarter'] ?? null;
$quarter = is_string($quarterRaw) && trim($quarterRaw) !== '' ? trim($quarterRaw) : null;

$forceRerun = filter_var($body['force_rerun'] ?? $body['force_overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN);

if ($reportId === null && ($assetId === null || $year === null || $quarter === null)) {
    Response::error('Ange antingen report_id eller kombinationen asset_id, year och quarter.', 422, 'MISSING_PARAMETERS');
}

$service = new ReportAnalysisService(Database::connection());

try {
    $result = $service->analyzeReport($ctx, $reportId, $assetId, $year, $quarter, $forceRerun);
    Response::ok($result);
} catch (ReportIngestionException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('AI-analysen misslyckades: ' . $e->getMessage(), 502, 'REPORT_ANALYSIS_ERROR');
}
