<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Accounts\AccountVisibilityService;

$method = Response::requireMethod(['GET', 'POST']);
$service = new AccountVisibilityService();

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    TenantGuard::releaseSessionLock();
    Response::ok($service->getPensionAccessSummary($ctx->requireFamilyId(), $ctx->userId));
}

// POST: tillgänglig för både FAMILY_ADMIN och FAMILY_MEMBER — enbart ägaren får ändra sina egna konton
$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$action = strtolower(trim((string) ($body['action'] ?? '')));
$scope = strtoupper(trim((string) ($body['scope'] ?? 'SINGLE')));
$targetUserId = isset($body['target_user_id']) && is_numeric($body['target_user_id'])
    ? (int) $body['target_user_id']
    : (isset($body['granted_to_user_id']) && is_numeric($body['granted_to_user_id']) ? (int) $body['granted_to_user_id'] : 0);
$accountId = isset($body['account_id']) && is_numeric($body['account_id']) ? (int) $body['account_id'] : 0;

if (!in_array($action, ['grant', 'revoke'], true)) {
    Response::error('Ogiltig åtgärd. Ange grant eller revoke.', 422, 'INVALID_ACTION');
}
if ($targetUserId <= 0) {
    Response::error('Ange en giltig familjemedlem (target_user_id).', 422, 'INVALID_TARGET_USER');
}

try {
    $familyId = $ctx->requireFamilyId();
    if ($scope === 'ALL_OWN_PENSION') {
        $opResult = $service->bulkSetAccessForAllOwnPension(
            $familyId,
            $ctx->userId,
            $targetUserId,
            $action === 'grant',
            $ctx->actorRole()
        );
    } else {
        if ($accountId <= 0) {
            Response::error('Ange ett giltigt pensionskonto (account_id).', 422, 'INVALID_ACCOUNT_ID');
        }
        if ($action === 'grant') {
            $opResult = $service->grantAccess($familyId, $ctx->userId, $accountId, $targetUserId, $ctx->actorRole());
        } else {
            $opResult = $service->revokeAccess($familyId, $ctx->userId, $accountId, $targetUserId, $ctx->actorRole());
        }
    }

    $summary = $service->getPensionAccessSummary($familyId, $ctx->userId);
    Response::ok(array_merge(['result' => $opResult], $summary), [], 200);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $code = $e->getCode() === 403 ? 403 : ($e->getCode() === 404 ? 404 : 500);
    Response::error($e->getMessage(), $code, $code === 403 ? 'FORBIDDEN' : 'GRANT_ERROR');
}
