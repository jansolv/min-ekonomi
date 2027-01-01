<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Investments\AssetRegistryService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$service = new AssetRegistryService();

try {
    if ($method === 'GET') {
        $ctx = TenantGuard::requireFamilyContext(false);
        TenantGuard::releaseSessionLock();
        $status = isset($_GET['status']) ? (string) $_GET['status'] : null;
        $search = isset($_GET['q']) ? (string) $_GET['q'] : null;
        Response::ok(['assets' => $service->listAssets($ctx, $status, $search)]);
    }

    $ctx = TenantGuard::requireFamilyContext(true);
    $body = Response::readJsonBody();

    if ($method === 'POST') {
        $created = $service->createAsset($ctx, $body);
        Response::ok(['asset' => $created], [], 201);
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $id = isset($body['id']) ? (int) $body['id'] : (isset($_GET['id']) ? (int) $_GET['id'] : 0);
        if ($id <= 0) {
            Response::error('Ogiltigt tillgångs-ID.', 422, 'INVALID_ID');
        }
        $updated = $service->updateAsset($ctx, $id, $body);
        Response::ok(['asset' => $updated]);
    }

    if ($method === 'DELETE') {
        $id = isset($body['id']) ? (int) $body['id'] : (isset($_GET['id']) ? (int) $_GET['id'] : 0);
        if ($id <= 0) {
            Response::error('Ogiltigt tillgångs-ID.', 422, 'INVALID_ID');
        }
        $service->deleteAsset($ctx, $id);
        Response::ok(['deleted_id' => $id]);
    }

    Response::error('HTTP-metoden stöds inte.', 405, 'METHOD_NOT_ALLOWED');
} catch (DomainException $e) {
    $msg = $e->getMessage();
    if (str_starts_with($msg, 'FORBIDDEN_')) {
        [$code, $text] = array_pad(explode(':', $msg, 2), 2, $msg);
        Response::error(trim($text), 403, trim($code));
    }
    if (str_starts_with($msg, 'CONFLICT_')) {
        [$code, $text] = array_pad(explode(':', $msg, 2), 2, $msg);
        Response::error(trim($text), 409, trim($code));
    }
    Response::error($msg, 400, 'DOMAIN_ERROR');
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $msg = $e->getMessage();
    if (str_starts_with($msg, 'NOT_FOUND:')) {
        Response::error(trim(substr($msg, 10)), 404, 'NOT_FOUND');
    }
    Response::error($msg, 500, 'ASSET_REGISTRY_ERROR');
}
