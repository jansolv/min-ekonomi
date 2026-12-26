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
        $ctx = TenantGuard::requireAuth(false);
        Response::ok($service->listSectorsAndKpis($ctx));
    }

    $ctx = TenantGuard::requireAuth(true);
    $body = Response::readJsonBody();
    $entity = strtolower(trim((string) ($body['entity'] ?? $_GET['entity'] ?? 'sector')));
    $id = isset($body['id']) ? (int) $body['id'] : (isset($_GET['id']) ? (int) $_GET['id'] : 0);

    if ($method === 'POST') {
        if ($entity === 'kpi') {
            Response::ok(['kpi' => $service->createKpi($ctx, $body)], [], 201);
        }
        Response::ok(['sector' => $service->createSector($ctx, $body)], [], 201);
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        if ($id <= 0) {
            Response::error('Ogiltigt ID.', 422, 'INVALID_ID');
        }
        if ($entity === 'kpi') {
            Response::ok(['kpi' => $service->updateKpi($ctx, $id, $body)]);
        }
        Response::ok(['sector' => $service->updateSector($ctx, $id, $body)]);
    }

    if ($method === 'DELETE') {
        if ($id <= 0) {
            Response::error('Ogiltigt ID.', 422, 'INVALID_ID');
        }
        if ($entity === 'kpi') {
            $service->deleteKpi($ctx, $id);
        } else {
            $service->deleteSector($ctx, $id);
        }
        Response::ok(['deleted_id' => $id, 'entity' => $entity]);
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
    Response::error($msg, 400, 'SECTOR_ERROR');
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $msg = $e->getMessage();
    if (str_starts_with($msg, 'NOT_FOUND:')) {
        Response::error(trim(substr($msg, 10)), 404, 'NOT_FOUND');
    }
    Response::error($msg, 500, 'SECTOR_ERROR');
}
