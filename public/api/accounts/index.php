<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Accounts\AccountService;
use MinEkonomi\Services\Accounts\AccountVisibilityService;

$method = Response::requireMethod(['GET', 'POST', 'PATCH']);

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $includeArchived = ($_GET['include_archived'] ?? '1') !== '0';
    $pensionMode = isset($_GET['pension_mode']) ? (string) $_GET['pension_mode'] : 'include';

    $service = new AccountService();
    $visibility = new AccountVisibilityService();
    $accounts = $service->listAccounts($ctx->requireFamilyId(), $includeArchived, $ctx->userId, $pensionMode);

    Response::ok([
        'accounts'           => $accounts,
        'can_manage'         => $ctx->isFamilyAdmin(),
        'can_create_pension' => true,
        'current_user_id'    => $ctx->userId,
        'family_members'     => $visibility->listActiveFamilyMembers($ctx->requireFamilyId()),
        'categories'         => AccountService::VALID_CATEGORIES,
    ]);
}

// POST/PATCH: FAMILY_MEMBER får skapa/redigera sina EGNA PENSION-konton; övriga kontoklasser kräver FAMILY_ADMIN
$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();
$service = new AccountService();

try {
    if ($method === 'POST') {
        $account = $service->createAccount($ctx, $body);
        Response::ok(['account' => $account], [], 201);
    }

    // PATCH
    $accountId = (int) ($body['id'] ?? 0);
    if ($accountId <= 0) {
        Response::error('Ogiltigt konto-ID.', 400, 'INVALID_ACCOUNT_ID');
    }

    $account = $service->updateAccount($ctx, $accountId, $body);
    Response::ok(['account' => $account]);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $status = $e->getCode() === 403 ? 403 : ($e->getCode() === 500 ? 500 : 404);
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'ACCOUNT_ERROR');
}
