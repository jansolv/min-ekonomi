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

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($_POST === [] && $_FILES === [] && $contentLength > 0) {
    $postMax = (string) (ini_get('post_max_size') ?: 'okänd');
    $uploadMax = (string) (ini_get('upload_max_filesize') ?: 'okänd');
    Response::error(
        "Uppladdningen överskrider serverns storleksgräns (post_max_size={$postMax}, upload_max_filesize={$uploadMax}). Höj gränserna i cPanel (Select PHP Version → Options) eller komprimera PDF-filen.",
        413,
        'PAYLOAD_TOO_LARGE'
    );
}

$assetIdRaw = $_POST['family_asset_id'] ?? $_POST['asset_id'] ?? 0;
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
$uploadMaxLabel = (string) (ini_get('upload_max_filesize') ?: 'okänd');
$rawEntry = $_FILES['files'] ?? $_FILES['file'] ?? null;
if (is_array($rawEntry)) {
    if (is_array($rawEntry['name'] ?? null)) {
        $count = count($rawEntry['name']);
        for ($i = 0; $i < $count; $i++) {
            $err = (int) ($rawEntry['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            $fname = (string) ($rawEntry['name'][$i] ?? '');
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                Response::error(
                    "Filen \"{$fname}\" överskrider serverns storleksgräns (upload_max_filesize={$uploadMaxLabel}). Höj gränsen i cPanel eller komprimera filen.",
                    413,
                    'FILE_TOO_LARGE'
                );
            }
            $normalizedFiles[] = [
                'name'     => $fname,
                'tmp_name' => (string) ($rawEntry['tmp_name'][$i] ?? ''),
                'size'     => (int) ($rawEntry['size'][$i] ?? 0),
                'error'    => $err,
            ];
        }
    } else {
        $err = (int) ($rawEntry['error'] ?? UPLOAD_ERR_NO_FILE);
        $fname = (string) ($rawEntry['name'] ?? '');
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            Response::error(
                "Filen \"{$fname}\" överskrider serverns storleksgräns (upload_max_filesize={$uploadMaxLabel}). Höj gränsen i cPanel eller komprimera filen.",
                413,
                'FILE_TOO_LARGE'
            );
        }
        if ($err !== UPLOAD_ERR_NO_FILE) {
            $normalizedFiles[] = [
                'name'     => $fname,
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
