<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Transactions\RuleService;

$method = Response::requireMethod(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $search = (string) ($_GET['q'] ?? '');
    $onlyActive = ($_GET['only_active'] ?? '0') === '1';
    $accountFilter = isset($_GET['account_id']) && trim((string) $_GET['account_id']) !== ''
        ? trim((string) $_GET['account_id'])
        : null;

    $service = new RuleService();
    $rules = $service->listRules($ctx->requireFamilyId(), $search, $onlyActive, $accountFilter);
    Response::ok([
        'rules'      => $rules,
        'can_manage' => $ctx->isFamilyAdmin(),
    ]);
}

if ($method === 'POST') {
    $ctx = TenantGuard::requireFamilyContext(true);
    $body = Response::readJsonBody();
    $service = new RuleService();
    try {
        $rule = $service->createRule($ctx, $body);
        Response::ok(['rule' => $rule], [], 201);
    } catch (RuntimeException|InvalidArgumentException $e) {
        Response::error($e->getMessage(), 422, 'RULE_CREATE_ERROR');
    }
}

// PUT / PATCH / DELETE kräver FAMILY_ADMIN + CSRF
$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();
$ruleId = (int) ($body['id'] ?? $_GET['id'] ?? 0);
if ($ruleId <= 0) {
    Response::error('Ogiltigt regel-ID.', 400, 'INVALID_RULE_ID');
}

$service = new RuleService();

try {
    if ($method === 'DELETE') {
        $service->deleteRule($ctx, $ruleId);
        Response::ok(['deleted' => true, 'id' => $ruleId]);
    }

    $updated = $service->updateRule($ctx, $ruleId, $body);
    Response::ok(['rule' => $updated]);
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'RULE_UPDATE_ERROR');
}
