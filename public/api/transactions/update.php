<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Transactions\TransactionService;

Response::requireMethod(['POST', 'PATCH']);

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$txId = (int) ($body['id'] ?? $body['transaction_id'] ?? $body['bank_transaction_id'] ?? 0);
if ($txId <= 0) {
    Response::error('Ogiltigt transaktions-ID.', 400, 'INVALID_TRANSACTION_ID');
}

$service = new TransactionService();

try {
    $updated = $service->updateTransaction($ctx, $txId, $body);
    Response::ok(['transaction' => $updated]);
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'TRANSACTION_UPDATE_ERROR');
}
