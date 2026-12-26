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
        Response::ok($service->getHierarchy($ctx));
    }

    if ($method === 'POST') {
        $ctx = TenantGuard::requireFamilyAdmin(true);
        $body = Response::readJsonBody();
        $assetId = isset($body['asset_id']) ? (int) $body['asset_id'] : (isset($body['id']) ? (int) $body['id'] : 0);
        if ($assetId <= 0) {
            Response::error('Ogiltigt asset_id.', 422, 'INVALID_ID');
        }
        $rawParent = $body['parent_asset_id'] ?? null;
        $parentId = ($rawParent !== null && $rawParent !== '' && (int) $rawParent > 0) ? (int) $rawParent : null;

        $result = $service->updateParentLink($ctx, $assetId, $parentId);
        Response::ok($result);
    }

    Response::error('HTTP-metoden stöds inte.', 405, 'METHOD_NOT_ALLOWED');
} catch (DomainException $e) {
    $msg = $e->getMessage();
    if (str_starts_with($msg, 'CONFLICT_')) {
        [$code, $text] = array_pad(explode(':', $msg, 2), 2, $msg);
        Response::error(trim($text), 409, trim($code));
    }
    Response::error($msg, 400, 'HIERARCHY_ERROR');
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $msg = $e->getMessage();
    if (str_starts_with($msg, 'NOT_FOUND:')) {
        Response::error(trim(substr($msg, 10)), 404, 'NOT_FOUND');
    }
    Response::error($msg, 500, 'HIERARCHY_ERROR');
}
