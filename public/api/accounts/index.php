<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Accounts\AccountService;

$method = Response::requireMethod(['GET', 'POST', 'PATCH']);

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $includeArchived = ($_GET['include_archived'] ?? '1') !== '0';

    $service = new AccountService();
    $accounts = $service->listAccounts($ctx->requireFamilyId(), $includeArchived);

    Response::ok([
        'accounts'     => $accounts,
        'can_manage'   => $ctx->isFamilyAdmin(),
        'categories'   => AccountService::VALID_CATEGORIES,
    ]);
}

$ctx = TenantGuard::requireFamilyAdmin(true);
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
    Response::error($e->getMessage(), 404, 'ACCOUNT_ERROR');
}
