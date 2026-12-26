<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\News\DailyNewsSweepService;
use MinEkonomi\Services\News\NewsSweepException;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$service = new DailyNewsSweepService();

try {
    if ($method === 'GET') {
        $ctx = TenantGuard::requireFamilyAdmin(false);
        Response::ok(['sources' => $service->listSources($ctx->requireFamilyId())]);
    }

    $ctx = TenantGuard::requireFamilyAdmin(true);
    $familyId = $ctx->requireFamilyId();
    $body = Response::readJsonBody();

    if ($method === 'POST') {
        $action = strtolower(trim((string) ($body['action'] ?? '')));
        if ($action === 'seed_defaults') {
            $res = $service->seedDefaultSourcesForFamily($familyId);
            Response::ok($res);
        }
        $created = $service->createSource($familyId, $body);
        Response::ok(['source' => $created], [], 201);
    }

    if ($method === 'PATCH' || $method === 'PUT') {
        $id = isset($body['id']) && is_numeric($body['id']) ? (int) $body['id'] : (isset($_GET['id']) ? (int) $_GET['id'] : 0);
        if ($id <= 0) {
            Response::error('Ogiltigt käll-ID.', 422, 'INVALID_ID');
        }
        $updated = $service->updateSource($familyId, $id, $body);
        Response::ok(['source' => $updated]);
    }

    if ($method === 'DELETE') {
        $id = isset($body['id']) && is_numeric($body['id']) ? (int) $body['id'] : (isset($_GET['id']) ? (int) $_GET['id'] : 0);
        if ($id <= 0) {
            Response::error('Ogiltigt käll-ID.', 422, 'INVALID_ID');
        }
        $service->deleteSource($familyId, $id);
        Response::ok(['deleted_id' => $id]);
    }

    Response::error('HTTP-metoden stöds inte.', 405, 'METHOD_NOT_ALLOWED');
} catch (NewsSweepException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Kunde inte hantera nyhetskällor: ' . $e->getMessage(), 500, 'NEWS_SOURCES_ERROR');
}
