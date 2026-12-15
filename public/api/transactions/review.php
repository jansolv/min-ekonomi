<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Transactions\RuleService;
use MinEkonomi\Services\Transactions\TransactionService;

Response::requireMethod('POST');

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$txIds = [];
if (isset($body['transaction_ids']) && is_array($body['transaction_ids'])) {
    $txIds = array_map('intval', $body['transaction_ids']);
} elseif (isset($body['transaction_id'])) {
    $txIds = [(int) $body['transaction_id']];
}

$action = strtoupper(trim((string) ($body['action'] ?? 'VERIFIED')));
$categoryId = isset($body['category_id']) && $body['category_id'] !== '' && $body['category_id'] !== null
    ? (int) $body['category_id']
    : null;

$service = new TransactionService();

try {
    $result = $service->reviewTransactions($ctx, $txIds, $action, $categoryId);

    // Valfritt: skapa regel direkt från transaktion
    if (!empty($body['create_rule']) && is_array($body['create_rule'])) {
        $ruleInput = $body['create_rule'];
        if (empty($ruleInput['target_category_id']) && $categoryId !== null) {
            $ruleInput['target_category_id'] = $categoryId;
        }
        $ruleService = new RuleService();
        $result['created_rule'] = $ruleService->createRule($ctx, $ruleInput);
    }

    Response::ok($result);
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'TRANSACTION_REVIEW_ERROR');
}
