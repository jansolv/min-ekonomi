<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Reports\ReportAnalysisService;
use MinEkonomi\Services\Reports\ReportIngestionException;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyAdmin(false);
    $params = $_GET;
} elseif ($method === 'POST') {
    $ctx = TenantGuard::requireFamilyAdmin(true);
    $params = Response::readJsonBody();
} else {
    Response::error('HTTP-metoden stöds inte.', 405, 'METHOD_NOT_ALLOWED');
}

// ?last_run=1 visar senaste PII-tvättade MindStudio-loggen
$lastRun = filter_var($params['last_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
if ($lastRun) {
    $logPath = MindStudioClient::lastRunLogPath();
    if (!is_file($logPath)) {
        Response::error('Ingen MindStudio-körning har loggats ännu.', 404, 'LOG_NOT_FOUND');
    }
    $raw = file_get_contents($logPath);
    if ($raw === false) {
        Response::error('Kunde inte läsa loggfilen.', 500, 'LOG_READ_ERROR');
    }
    $apiKey = Config::isLoaded() ? trim((string) Config::get('mindstudio.api_key', '')) : '';
    if ($apiKey !== '' && strlen($apiKey) > 6) {
        $raw = str_replace($apiKey, '[REDACTED]', $raw);
    }
    $decoded = json_decode($raw, true);
    Response::ok([
        'mode' => 'last_run_log',
        'data' => is_array($decoded) ? $decoded : $raw,
    ]);
}

$reportId = isset($params['report_id']) && is_numeric($params['report_id']) && (int) $params['report_id'] > 0
    ? (int) $params['report_id']
    : null;
$assetIdRaw = $params['asset_id'] ?? $params['family_asset_id'] ?? null;
$assetId = is_numeric($assetIdRaw) && (int) $assetIdRaw > 0 ? (int) $assetIdRaw : null;
$yearRaw = $params['year'] ?? $params['report_year'] ?? null;
$year = is_numeric($yearRaw) && (int) $yearRaw > 0 ? (int) $yearRaw : null;
$quarterRaw = $params['quarter'] ?? $params['report_quarter'] ?? null;
$quarter = is_string($quarterRaw) && trim($quarterRaw) !== '' ? trim($quarterRaw) : null;

if ($reportId === null && ($assetId === null || $year === null || $quarter === null)) {
    Response::error('Ange report_id (eller asset_id, year, quarter) eller last_run=1.', 422, 'MISSING_PARAMETERS');
}

$service = new ReportAnalysisService(Database::connection());

try {
    $payload = $service->buildDebugPayload($ctx, $reportId, $assetId, $year, $quarter);
    Response::ok($payload);
} catch (ReportIngestionException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Kunde inte bygga debug-payload: ' . $e->getMessage(), 500, 'DEBUG_PAYLOAD_ERROR');
}
