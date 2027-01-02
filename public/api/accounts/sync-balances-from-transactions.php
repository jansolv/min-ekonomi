<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Import\BankBalanceSnapshotSyncService;

Response::requireMethod('POST');

// Kräver FAMILY_ADMIN + CSRF-token
$ctx = TenantGuard::requireFamilyAdmin(true);
$familyId = $ctx->requireFamilyId();
$body = Response::readJsonBody();

$accountId = null;
if (isset($body['account_id']) && $body['account_id'] !== '' && $body['account_id'] !== null) {
    if (!is_numeric($body['account_id']) || (int) $body['account_id'] <= 0) {
        Response::error('Ogiltigt account_id.', 400, 'INVALID_ACCOUNT_ID');
    }
    $accountId = (int) $body['account_id'];

    $pdo = Database::connection();
    $chk = $pdo->prepare('SELECT id FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1');
    $chk->execute([':aid' => $accountId, ':fid' => $familyId]);
    if ($chk->fetchColumn() === false) {
        Response::error('Kontot hittades inte i din familj.', 404, 'ACCOUNT_NOT_FOUND');
    }
}

$dryRun = !empty($body['dry_run']);

try {
    $service = new BankBalanceSnapshotSyncService();
    $result = $service->syncFromExistingTransactions($familyId, $accountId, $dryRun);

    if (!$dryRun) {
        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'BANK_BALANCE_SNAPSHOTS_SYNCED',
            'family',
            (string) $familyId,
            [
                'account_id'                 => $accountId,
                'accounts_scanned'           => $result['accounts_scanned'],
                'transactions_scanned'       => $result['transactions_scanned'],
                'balance_snapshots_inserted' => $result['balance_snapshots_inserted'],
                'balance_snapshots_updated'  => $result['balance_snapshots_updated'],
                'balance_snapshots_skipped'  => $result['balance_snapshots_skipped'],
            ]
        );
    }

    Response::ok($result);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 422, 'BALANCE_SYNC_ERROR');
}
