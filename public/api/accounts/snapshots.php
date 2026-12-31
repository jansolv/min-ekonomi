<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Accounts\AccountService;

$method = Response::requireMethod(['GET', 'POST', 'DELETE']);
$service = new AccountService();

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $accountId = isset($_GET['account_id']) && ctype_digit((string) $_GET['account_id'])
        ? (int) $_GET['account_id']
        : 0;

    if ($accountId <= 0) {
        Response::error('Ange ett giltigt account_id.', 400, 'INVALID_ACCOUNT_ID');
    }

    try {
        $data = $service->getSnapshotsAndCheckpoints($ctx->requireFamilyId(), $accountId, $ctx->userId);
        Response::ok($data);
    } catch (RuntimeException $e) {
        $status = $e->getCode() === 403 ? 403 : 404;
        Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'ACCOUNT_NOT_FOUND');
    }
}

if ($method === 'DELETE') {
    $ctx = TenantGuard::requireFamilyContext(true);
    $body = Response::readJsonBody();

    $accountId = (int) ($body['account_id'] ?? $_GET['account_id'] ?? 0);
    $recordId = (int) ($body['id'] ?? $_GET['id'] ?? 0);
    $type = strtolower(trim((string) ($body['type'] ?? $_GET['type'] ?? '')));

    if ($accountId <= 0) {
        Response::error('Ange ett giltigt konto.', 400, 'INVALID_ACCOUNT_ID');
    }
    if ($recordId <= 0) {
        Response::error('Ange ett giltigt post-ID.', 400, 'INVALID_RECORD_ID');
    }
    if (!in_array($type, ['snapshot', 'checkpoint'], true)) {
        Response::error('Ogiltig typ. Ange snapshot eller checkpoint.', 400, 'INVALID_SNAPSHOT_TYPE');
    }

    try {
        $result = $service->deleteSnapshotOrCheckpoint($ctx, $accountId, $type, $recordId);
        Response::ok($result, [], 200);
    } catch (InvalidArgumentException $e) {
        Response::error($e->getMessage(), 400, 'VALIDATION_ERROR');
    } catch (RuntimeException $e) {
        $status = $e->getCode() === 403 ? 403 : 404;
        Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'NOT_FOUND');
    }
}

// POST: både FAMILY_ADMIN (familjekonton) och ägare av eget PENSION-konto tillåts
$ctx = TenantGuard::requireFamilyContext(true);
$body = Response::readJsonBody();

$accountId = (int) ($body['account_id'] ?? 0);
$type = strtoupper(trim((string) ($body['type'] ?? 'SNAPSHOT')));

if ($accountId <= 0) {
    Response::error('Ange ett giltigt konto.', 400, 'INVALID_ACCOUNT_ID');
}

try {
    if ($type === 'CHECKPOINT') {
        $checkpoint = $service->recordReconciliationCheckpoint(
            $ctx,
            $accountId,
            (string) ($body['date'] ?? date('Y-m-d')),
            $body['actual_balance_sek'] ?? $body['balance_sek'] ?? '',
            $body['expected_balance_sek'] ?? null,
            isset($body['note']) ? (string) $body['note'] : null,
            array_key_exists('also_record_snapshot', $body) ? (bool) $body['also_record_snapshot'] : true
        );
        Response::ok(['checkpoint' => $checkpoint], [], 201);
    }

    if ($type === 'SNAPSHOT') {
        $snapshot = $service->recordBalanceSnapshot(
            $ctx,
            $accountId,
            (string) ($body['date'] ?? date('Y-m-d')),
            $body['balance_sek'] ?? '',
            isset($body['note']) ? (string) $body['note'] : null,
            'MANUAL'
        );
        Response::ok(['snapshot' => $snapshot], [], 201);
    }

    Response::error('Ogiltig typ. Ange SNAPSHOT eller CHECKPOINT.', 400, 'INVALID_SNAPSHOT_TYPE');
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $status = $e->getCode() === 403 ? 403 : 404;
    Response::error($e->getMessage(), $status, $status === 403 ? 'FORBIDDEN' : 'ACCOUNT_NOT_FOUND');
}
