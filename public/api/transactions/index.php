<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Accounts\AccountService;
use MinEkonomi\Services\Budget\CategoryService;
use MinEkonomi\Services\Transactions\CategorizationPipeline;
use MinEkonomi\Services\Transactions\TransactionService;
use MinEkonomi\Services\Transactions\TransferMatcher;

$method = Response::requireMethod(['GET', 'POST']);

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $familyId = $ctx->requireFamilyId();

    $service = new TransactionService();
    try {
        $result = $service->listTransactions($familyId, $_GET, $ctx->userId, $ctx->actorRole());
    } catch (RuntimeException $e) {
        $status = $e->getCode() === 403 ? 403 : 404;
        Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'TRANSACTION_ERROR');
    }

    if (($_GET['include_meta'] ?? '0') === '1') {
        $accService = new AccountService();
        $catService = new CategoryService();
        $result['accounts'] = $accService->listAccounts($familyId, true, $ctx->userId);
        $result['category_tree'] = $catService->listTree($familyId, false);
    }

    Response::ok($result);
}

// POST: manuell omkörning av TransferMatcher + 4-stegs CategorizationPipeline på okategoriserade poster
$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$useAi = array_key_exists('use_ai', $body) ? (bool) $body['use_ai'] : true;
$txIds = isset($body['transaction_ids']) && is_array($body['transaction_ids'])
    ? array_map('intval', $body['transaction_ids'])
    : null;

try {
    $matcher = new TransferMatcher();
    $transferRes = $matcher->matchForFamily($ctx, $txIds);

    $pipeline = new CategorizationPipeline();
    $catRes = $pipeline->runForTransactions($ctx, $txIds, $useAi);

    Response::ok([
        'transfers'      => $transferRes,
        'categorization' => $catRes,
    ]);
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'PIPELINE_ERROR');
}
