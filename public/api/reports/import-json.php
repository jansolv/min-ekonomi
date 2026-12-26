<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Reports\ReportIngestionException;
use MinEkonomi\Services\Reports\ReportIngestionService;

Response::requireMethod('POST');

$ctx = TenantGuard::requireFamilyContext(true);

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$isMultipart = str_contains($contentType, 'multipart/form-data');

if ($isMultipart) {
    $assetIdRaw = $_POST['asset_id'] ?? $_POST['family_asset_id'] ?? 0;
    $assetId = is_numeric($assetIdRaw) ? (int) $assetIdRaw : 0;
    $yearRaw = $_POST['year'] ?? $_POST['report_year'] ?? 0;
    $year = is_numeric($yearRaw) ? (int) $yearRaw : 0;
    $quarter = (string) ($_POST['quarter'] ?? $_POST['report_quarter'] ?? '');
    $forceOverwrite = in_array(strtolower(trim((string) ($_POST['force_overwrite'] ?? ''))), ['1', 'true', 'yes', 'on'], true);

    $rawJson = '';
    if (isset($_FILES['file']) && is_array($_FILES['file']) && (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $tmpName = (string) ($_FILES['file']['tmp_name'] ?? '');
        $size = (int) ($_FILES['file']['size'] ?? 0);
        if ($size > 5 * 1024 * 1024) {
            Response::error('JSON-filen är för stor (max 5 MB).', 422, 'FILE_TOO_LARGE');
        }
        $content = $tmpName !== '' && is_file($tmpName) ? file_get_contents($tmpName) : false;
        if ($content === false) {
            Response::error('Kunde inte läsa den uppladdade JSON-filen.', 422, 'READ_ERROR');
        }
        $rawJson = $content;
    } else {
        $rawJson = (string) ($_POST['analysis_json'] ?? $_POST['json'] ?? '');
    }
} else {
    $body = Response::readJsonBody();
    $assetIdRaw = $body['asset_id'] ?? $body['family_asset_id'] ?? 0;
    $assetId = is_numeric($assetIdRaw) ? (int) $assetIdRaw : 0;
    $yearRaw = $body['year'] ?? $body['report_year'] ?? 0;
    $year = is_numeric($yearRaw) ? (int) $yearRaw : 0;
    $quarter = (string) ($body['quarter'] ?? $body['report_quarter'] ?? '');
    $forceOverwrite = filter_var($body['force_overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN);

    $jsonInput = $body['analysis_json'] ?? $body['json'] ?? null;
    if (is_array($jsonInput)) {
        $encoded = json_encode($jsonInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rawJson = is_string($encoded) ? $encoded : '';
    } else {
        $rawJson = is_string($jsonInput) ? $jsonInput : '';
    }
}

if ($assetId <= 0) {
    Response::error('Ogiltigt värdepappers-ID (asset_id).', 422, 'INVALID_ASSET_ID');
}

$service = new ReportIngestionService(Database::connection());

try {
    $result = $service->importAnalysisJson($ctx, $assetId, $year, $quarter, $rawJson, $forceOverwrite);
    Response::ok($result, [], 201);
} catch (ReportIngestionException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Kunde inte importera analys-JSON: ' . $e->getMessage(), 500, 'IMPORT_JSON_ERROR');
}
