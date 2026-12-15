<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Transactions\SplitService;

$method = Response::requireMethod(['GET', 'POST', 'DELETE']);

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $txId = (int) ($_GET['transaction_id'] ?? $_GET['bank_transaction_id'] ?? 0);
    if ($txId <= 0) {
        Response::error('transaction_id krävs.', 400, 'INVALID_TRANSACTION_ID');
    }

    $service = new SplitService();
    $splits = $service->getSplitsForTransaction($ctx->requireFamilyId(), $txId);
    Response::ok(['splits' => $splits]);
}

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$txId = (int) ($body['bank_transaction_id'] ?? $body['transaction_id'] ?? ($_GET['transaction_id'] ?? 0));
if ($txId <= 0) {
    Response::error('Ogiltigt transaction_id.', 400, 'INVALID_TRANSACTION_ID');
}

$service = new SplitService();

try {
    if ($method === 'DELETE') {
        $restoreCatId = isset($body['restore_category_id']) && $body['restore_category_id'] !== ''
            ? (int) $body['restore_category_id']
            : null;
        $res = $service->removeSplits($ctx, $txId, $restoreCatId);
        Response::ok($res);
    }

    $splits = isset($body['splits']) && is_array($body['splits']) ? $body['splits'] : [];
    $res = $service->saveSplits($ctx, $txId, $splits);
    Response::ok($res);
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'TRANSACTION_SPLIT_ERROR');
}
