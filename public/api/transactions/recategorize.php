<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Transactions\CategorizationPipeline;

Response::requireMethod('POST');

$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$accountId = isset($body['account_id']) && $body['account_id'] !== '' && $body['account_id'] !== null
    ? (int) $body['account_id']
    : null;
$ruleId = isset($body['rule_id']) && $body['rule_id'] !== '' && $body['rule_id'] !== null
    ? (int) $body['rule_id']
    : null;

$options = [
    'include_manual'       => !empty($body['include_manual']),
    'account_id'           => $accountId,
    'date_from'            => isset($body['date_from']) ? trim((string) $body['date_from']) : null,
    'date_to'              => isset($body['date_to']) ? trim((string) $body['date_to']) : null,
    'rule_id'              => $ruleId,
    'dry_run'              => !empty($body['dry_run']),
    'run_ai'               => !empty($body['run_ai']),
    'run_transfer_matcher' => !empty($body['run_transfer_matcher']),
    'ctx'                  => $ctx,
];

$pipeline = new CategorizationPipeline();

try {
    $result = $pipeline->reprocessTransactions($ctx->requireFamilyId(), $options);
    Response::ok($result);
} catch (RuntimeException|InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422, 'RECATEGORIZE_ERROR');
}
