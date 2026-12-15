<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Budget\CategoryService;

$method = Response::requireMethod(['GET', 'POST', 'PATCH']);
$service = new CategoryService();

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $includeInactive = ($_GET['include_inactive'] ?? '1') !== '0';
    $tree = $service->listTree($ctx->requireFamilyId(), $includeInactive);

    Response::ok([
        'groups'     => $tree,
        'flow_types' => CategoryService::VALID_FLOW_TYPES,
        'can_manage' => $ctx->isFamilyAdmin(),
    ]);
}

$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();

try {
    if ($method === 'POST') {
        $action = strtolower(trim((string) ($body['action'] ?? 'create_category')));

        if ($action === 'seed_template') {
            $stats = $service->seedSwedishDefaultTemplate($ctx);
            Response::ok([
                'stats'  => $stats,
                'groups' => $service->listTree($ctx->requireFamilyId(), true),
            ], [], 201);
        }

        if ($action === 'create_group') {
            $group = $service->createGroup($ctx, $body);
            Response::ok(['group' => $group], [], 201);
        }

        if ($action === 'create_category') {
            $category = $service->createCategory($ctx, $body);
            Response::ok(['category' => $category], [], 201);
        }

        Response::error('Okänd åtgärd för kategorier.', 400, 'INVALID_ACTION');
    }

    // PATCH
    $entity = strtolower(trim((string) ($body['entity'] ?? 'category')));
    $id = (int) ($body['id'] ?? 0);
    if ($id <= 0) {
        Response::error('Ogiltigt ID.', 400, 'INVALID_ID');
    }

    if ($entity === 'group') {
        $group = $service->updateGroup($ctx, $id, $body);
        Response::ok(['group' => $group]);
    }

    if ($entity === 'category') {
        $category = $service->updateCategory($ctx, $id, $body);
        Response::ok(['category' => $category]);
    }

    Response::error('Ogiltig entitet (ange group eller category).', 400, 'INVALID_ENTITY');
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400, 'VALIDATION_ERROR');
} catch (PDOException $e) {
    if ((string) $e->getCode() === '23000') {
        Response::error('En kategori eller huvudkategori med detta namn finns redan.', 409, 'DUPLICATE_CATEGORY');
    }
    throw $e;
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 404, 'CATEGORY_ERROR');
}
