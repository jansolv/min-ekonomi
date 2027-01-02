<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Pension\PensionScenarioService;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST', 'DELETE'], true)) {
    Response::error('Ogiltig HTTP-metod. Endast GET, POST och DELETE stöds.', 405, 'METHOD_NOT_ALLOWED');
}

$service = new PensionScenarioService();

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    TenantGuard::releaseSessionLock();

    try {
        $scenarios = $service->listScenarios($ctx->requireFamilyId(), $ctx->userId);
        Response::ok(['scenarios' => $scenarios]);
    } catch (\Throwable $e) {
        Response::handleException($e);
    }
}

$ctx = TenantGuard::requireFamilyContext(true);

try {
    if ($method === 'DELETE') {
        $body = Response::readJsonBody();
        $id = isset($_GET['id']) && ctype_digit((string) $_GET['id'])
            ? (int) $_GET['id']
            : (int) ($body['scenario_id'] ?? ($body['id'] ?? 0));
        $deleted = $service->deleteScenario($ctx, $id);
        Response::ok([
            'deleted'   => $deleted,
            'scenarios' => $service->listScenarios($ctx->requireFamilyId(), $ctx->userId),
        ]);
    }

    $body = Response::readJsonBody();
    $action = strtolower(trim((string) ($body['action'] ?? 'create')));
    $scenarioId = (int) ($body['scenario_id'] ?? ($body['id'] ?? 0));

    switch ($action) {
        case 'create':
        case 'clone':
            $created = $service->createOrCloneScenario($ctx, $body);
            Response::ok([
                'scenario'  => $created,
                'scenarios' => $service->listScenarios($ctx->requireFamilyId(), $ctx->userId),
            ]);

        case 'rename':
        case 'update':
            $updated = $service->renameScenario($ctx, $scenarioId, $body);
            Response::ok([
                'scenario'  => $updated,
                'scenarios' => $service->listScenarios($ctx->requireFamilyId(), $ctx->userId),
            ]);

        case 'delete':
            $deleted = $service->deleteScenario($ctx, $scenarioId);
            Response::ok([
                'deleted'   => $deleted,
                'scenarios' => $service->listScenarios($ctx->requireFamilyId(), $ctx->userId),
            ]);

        case 'promote_to_base':
            $promoted = $service->promoteToBase($ctx, $scenarioId);
            Response::ok([
                'promoted'  => $promoted,
                'scenarios' => $service->listScenarios($ctx->requireFamilyId(), $ctx->userId),
            ]);

        default:
            Response::error('Ogiltig åtgärd (create, clone, rename, delete eller promote_to_base).', 422, 'INVALID_ACTION');
    }
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $code = (int) $e->getCode();
    $status = in_array($code, [403, 404, 500], true) ? $code : 422;
    $errCode = match ($status) {
        403     => 'FORBIDDEN',
        404     => 'NOT_FOUND',
        500     => 'SERVER_ERROR',
        default => 'SCENARIO_ERROR',
    };
    Response::error($e->getMessage(), $status, $errCode);
} catch (\Throwable $e) {
    Response::handleException($e);
}
