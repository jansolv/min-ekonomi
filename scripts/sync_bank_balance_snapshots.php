<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Retroaktiv synk av kontosaldon i `account_balance_snapshots`
 * utifrån redan importerade `bank_transactions` med `running_balance_sek IS NOT NULL`.
 *
 * Exempel:
 *   php scripts/sync_bank_balance_snapshots.php --family=1 --dry-run
 *   php scripts/sync_bank_balance_snapshots.php --family=1
 *   php scripts/sync_bank_balance_snapshots.php --all-families
 *   php scripts/sync_bank_balance_snapshots.php --family=1 --account-id=10
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit('Endast CLI-körning tillåten.');
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Database;
use MinEkonomi\Services\Import\BankBalanceSnapshotSyncService;

$errOut = static function (string $msg): void {
    $line = sprintf("[%s] %s\n", date('Y-m-d H:i:s'), $msg);
    $stream = defined('STDERR') ? STDERR : fopen('php://stderr', 'wb');
    if (is_resource($stream)) {
        fwrite($stream, $line);
    } else {
        echo $line;
    }
};

$opts = getopt('', ['family::', 'all-families', 'account-id::', 'dry-run']);
$allFamilies = array_key_exists('all-families', $opts);
$dryRun = array_key_exists('dry-run', $opts);
$accountId = isset($opts['account-id']) && ctype_digit((string) $opts['account-id']) && (int) $opts['account-id'] > 0
    ? (int) $opts['account-id']
    : null;

$familyIds = [];
try {
    $pdo = Database::connection();
    if ($allFamilies) {
        $stmt = $pdo->query('SELECT id FROM families ORDER BY id ASC');
        foreach ($stmt ? ($stmt->fetchAll() ?: []) : [] as $row) {
            $familyIds[] = (int) $row['id'];
        }
    } elseif (isset($opts['family']) && ctype_digit((string) $opts['family']) && (int) $opts['family'] > 0) {
        $familyIds[] = (int) $opts['family'];
    } else {
        $errOut('Ange --family=<id> eller --all-families (valfritt: --account-id=<id>, --dry-run).');
        exit(1);
    }

    if ($familyIds === []) {
        echo sprintf("[%s] Inga familjer hittades.\n", date('Y-m-d H:i:s'));
        exit(0);
    }

    $syncService = new BankBalanceSnapshotSyncService($pdo);
    $modeLabel = $dryRun ? 'DRY-RUN' : 'LIVE';

    foreach ($familyIds as $fid) {
        $res = $syncService->syncFromExistingTransactions($fid, $accountId, $dryRun);
        echo sprintf(
            "[%s] [%s] Familj #%d: konton=%d, transaktioner=%d, datum=%d, nya=%d, uppdaterade=%d, överhoppade=%d\n",
            date('Y-m-d H:i:s'),
            $modeLabel,
            $fid,
            (int) $res['accounts_scanned'],
            (int) $res['transactions_scanned'],
            (int) $res['dates_evaluated'],
            (int) $res['balance_snapshots_inserted'],
            (int) $res['balance_snapshots_updated'],
            (int) $res['balance_snapshots_skipped']
        );

        foreach ($res['updated_account_balances'] ?? [] as $ub) {
            $masked = !empty($ub['account_number_masked']) ? " ({$ub['account_number_masked']})" : '';
            echo sprintf(
                "  -> %s%s: %s kr (%s, %d snapshot%s)\n",
                (string) $ub['account_display_name'],
                $masked,
                (string) $ub['latest_balance_sek'],
                (string) $ub['latest_snapshot_date'],
                (int) $ub['snapshots_upserted'],
                ((int) $ub['snapshots_upserted']) === 1 ? '' : 's'
            );
        }
    }

    exit(0);
} catch (Throwable $e) {
    $errOut('Fel vid synk av kontosaldon: ' . $e->getMessage());
    exit(1);
}
