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

$assetIdRaw = $_POST['asset_id'] ?? $_POST['family_asset_id'] ?? 0;
$assetId = is_numeric($assetIdRaw) ? (int) $assetIdRaw : 0;
$yearRaw = $_POST['year'] ?? $_POST['report_year'] ?? 0;
$year = is_numeric($yearRaw) ? (int) $yearRaw : 0;
$quarter = (string) ($_POST['quarter'] ?? $_POST['report_quarter'] ?? '');
$forceRaw = $_POST['force_overwrite'] ?? false;
$forceOverwrite = in_array(strtolower(trim((string) $forceRaw)), ['1', 'true', 'yes', 'on'], true);

if ($assetId <= 0) {
    Response::error('Ogiltigt värdepappers-ID (asset_id).', 422, 'INVALID_ASSET_ID');
}

/**
 * Normaliserar PHP $_FILES (både files[] och enskild file) till en platt lista.
 *
 * @return list<array{name: string, tmp_name: string, size: int, error: int}>
 */
$normalizedFiles = [];
$rawEntry = $_FILES['files'] ?? $_FILES['file'] ?? null;
if (is_array($rawEntry)) {
    if (is_array($rawEntry['name'] ?? null)) {
        $count = count($rawEntry['name']);
        for ($i = 0; $i < $count; $i++) {
            $err = (int) ($rawEntry['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $normalizedFiles[] = [
                'name'     => (string) ($rawEntry['name'][$i] ?? ''),
                'tmp_name' => (string) ($rawEntry['tmp_name'][$i] ?? ''),
                'size'     => (int) ($rawEntry['size'][$i] ?? 0),
                'error'    => $err,
            ];
        }
    } else {
        $err = (int) ($rawEntry['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_NO_FILE) {
            $normalizedFiles[] = [
                'name'     => (string) ($rawEntry['name'] ?? ''),
                'tmp_name' => (string) ($rawEntry['tmp_name'] ?? ''),
                'size'     => (int) ($rawEntry['size'] ?? 0),
                'error'    => $err,
            ];
        }
    }
}

$service = new ReportIngestionService(Database::connection());

try {
    $result = $service->ingestUploadedFiles($ctx, $assetId, $year, $quarter, $normalizedFiles, $forceOverwrite);
    Response::ok($result, [], 201);
} catch (ReportIngestionException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Kunde inte spara kvartalsrapporten: ' . $e->getMessage(), 500, 'REPORT_UPLOAD_ERROR');
}
