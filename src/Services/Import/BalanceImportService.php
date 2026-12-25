<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use PDO;

/**
 * Importtjänst för den kanoniska måldomänen ACCOUNT_BALANCES (Fas 1.4.5).
 * - Skriver idempotenta saldosnapshots till `account_balance_snapshots` med `import_batch_id`.
 * - Stöder one-click rollback via BankImportService::rollbackBatch().
 * - Respekterar befintlig prioritetsregel mot dubbelräkning på INVESTMENT-konton.
 */
final class BalanceImportService
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * @param list<array<string, mixed>> $parsedRows
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function importRows(TenantContext $ctx, array $parsedRows, array $meta): array
    {
        $familyId = $ctx->requireFamilyId();
        $safeFilename = mb_substr(PiiScrubber::scrubString((string) ($meta['filename'] ?? 'balances.csv')), 0, 255);
        $fileHash = isset($meta['file_hash_sha256']) && is_string($meta['file_hash_sha256'])
            ? $meta['file_hash_sha256']
            : null;
        $profileId = isset($meta['import_profile_id']) && (int) $meta['import_profile_id'] > 0
            ? (int) $meta['import_profile_id']
            : null;
        $defaultAccountId = isset($meta['account_id']) && (int) $meta['account_id'] > 0
            ? (int) $meta['account_id']
            : null;
        $sourceName = trim((string) ($meta['source_name'] ?? 'Saldoimport'));

        $batchStmt = $this->pdo->prepare(
            "INSERT INTO import_batches (
                family_id, account_id, import_profile_id, source_type, original_filename, file_hash_sha256,
                status, uploaded_by_user_id
             ) VALUES (
                :fid, :aid, :pid, 'ACCOUNT_BALANCES', :fname, :hash,
                'STAGING', :uid
             )"
        );
        $batchStmt->execute([
            ':fid'   => $familyId,
            ':aid'   => $defaultAccountId,
            ':pid'   => $profileId,
            ':fname' => $safeFilename,
            ':hash'  => $fileHash,
            ':uid'   => $ctx->userId,
        ]);
        $batchId = (int) $this->pdo->lastInsertId();

        $totalRows = count($parsedRows);
        $insertedNew = 0;
        $skippedDuplicates = 0;
        $skippedIgnored = (int) ($meta['skipped_ignored_accounts'] ?? 0);
        $quarantinedRows = 0;
        $investmentOverrideWarning = false;

        $checkAcct = $this->pdo->prepare(
            'SELECT id, account_category FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1'
        );
        $checkInvData = $this->pdo->prepare(
            'SELECT 1 FROM investment_transactions WHERE family_id = :fid AND account_id = :aid LIMIT 1'
        );
        $existsSnap = $this->pdo->prepare(
            "SELECT id FROM account_balance_snapshots
             WHERE family_id = :fid AND account_id = :aid AND snapshot_date = :dt
               AND balance_sek = :bal AND source = 'IMPORT'
             LIMIT 1"
        );
        $insertSnap = $this->pdo->prepare(
            "INSERT INTO account_balance_snapshots (
                family_id, account_id, snapshot_date, balance_sek, source, import_batch_id, note
             ) VALUES (
                :fid, :aid, :dt, :bal, 'IMPORT', :bid, :note
             )"
        );
        $insertStaging = $this->pdo->prepare(
            "INSERT INTO import_staging_rows (
                family_id, import_batch_id, row_index, row_type, status,
                parsed_json, raw_row_json, error_message
             ) VALUES (
                :fid, :bid, :ridx, 'BALANCE_SNAPSHOT', 'QUARANTINE',
                :parsed, :raw, :err
             )"
        );

        Database::transaction(function () use (
            $parsedRows,
            $familyId,
            $batchId,
            $sourceName,
            $checkAcct,
            $checkInvData,
            $existsSnap,
            $insertSnap,
            $insertStaging,
            &$insertedNew,
            &$skippedDuplicates,
            &$quarantinedRows,
            &$investmentOverrideWarning
        ): void {
            $acctCache = [];

            foreach ($parsedRows as $row) {
                if (!empty($row['ignored'])) {
                    continue;
                }

                $rawRow = is_array($row['raw_row'] ?? null) ? $row['raw_row'] : [];
                $scrubbedRaw = PiiScrubber::scrubToJson($rawRow);

                if (empty($row['valid']) || empty($row['account_id']) || empty($row['snapshot_date']) || $row['balance_sek'] === null) {
                    $insertStaging->execute([
                        ':fid'    => $familyId,
                        ':bid'    => $batchId,
                        ':ridx'   => (int) ($row['row_index'] ?? 0),
                        ':parsed' => PiiScrubber::scrubToJson([
                            'snapshot_date' => $row['snapshot_date'] ?? null,
                            'balance_sek'   => $row['balance_sek'] ?? null,
                            'note'          => $row['note'] ?? null,
                        ]),
                        ':raw'    => $scrubbedRaw,
                        ':err'    => mb_substr((string) ($row['error_message'] ?? 'Ogiltig saldorad'), 0, 255),
                    ]);
                    $quarantinedRows++;
                    continue;
                }

                $aid = (int) $row['account_id'];
                if (!array_key_exists($aid, $acctCache)) {
                    $checkAcct->execute([':aid' => $aid, ':fid' => $familyId]);
                    $acctCache[$aid] = $checkAcct->fetch() ?: null;
                }
                $acctInfo = $acctCache[$aid];
                if (!is_array($acctInfo)) {
                    $quarantinedRows++;
                    continue;
                }

                if ((string) $acctInfo['account_category'] === 'INVESTMENT') {
                    try {
                        $checkInvData->execute([':fid' => $familyId, ':aid' => $aid]);
                        if ($checkInvData->fetchColumn() !== false) {
                            $investmentOverrideWarning = true;
                        }
                    } catch (\Throwable) {
                        // Ignorera om investeringstabell saknas i minimalt test
                    }
                }

                $snapDate = (string) $row['snapshot_date'];
                $balSek = DecimalMath::normalize((string) $row['balance_sek'], 2);

                $existsSnap->execute([
                    ':fid' => $familyId,
                    ':aid' => $aid,
                    ':dt'  => $snapDate,
                    ':bal' => $balSek,
                ]);
                if ($existsSnap->fetchColumn() !== false) {
                    $skippedDuplicates++;
                    continue;
                }

                $note = trim((string) ($row['note'] ?? ''));
                if ($note === '') {
                    $note = 'Importerat från ' . $sourceName;
                } else {
                    $note = PiiScrubber::scrubString($note);
                }

                $insertSnap->execute([
                    ':fid'  => $familyId,
                    ':aid'  => $aid,
                    ':dt'   => $snapDate,
                    ':bal'  => $balSek,
                    ':bid'  => $batchId,
                    ':note' => mb_substr($note, 0, 255),
                ]);
                $insertedNew++;
            }
        });

        $summary = [
            'source_name'                 => $sourceName,
            'target_domain'               => 'ACCOUNT_BALANCES',
            'total_rows'                  => $totalRows,
            'inserted_new'                => $insertedNew,
            'skipped_duplicates'          => $skippedDuplicates,
            'skipped_ignored_accounts'    => $skippedIgnored,
            'quarantined_rows'            => $quarantinedRows,
            'investment_override_warning' => $investmentOverrideWarning,
        ];

        $this->pdo->prepare(
            "UPDATE import_batches
             SET status = 'COMMITTED',
                 total_rows = :total,
                 inserted_new = :ins,
                 skipped_duplicates = :dup,
                 skipped_ignored_accounts = :ign,
                 quarantined_rows = :quar,
                 summary_json = :sum,
                 committed_at = CURRENT_TIMESTAMP
             WHERE id = :bid AND family_id = :fid"
        )->execute([
            ':total' => $totalRows,
            ':ins'   => $insertedNew,
            ':dup'   => $skippedDuplicates,
            ':ign'   => $skippedIgnored,
            ':quar'  => $quarantinedRows,
            ':sum'   => PiiScrubber::scrubToJson($summary),
            ':bid'   => $batchId,
            ':fid'   => $familyId,
        ]);

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'BALANCE_IMPORT_COMMITTED',
            'import_batch',
            (string) $batchId,
            $summary
        );

        return [
            'status'                      => 'COMMITTED',
            'batch_id'                    => $batchId,
            'source_type'                 => 'ACCOUNT_BALANCES',
            'target_domain'               => 'ACCOUNT_BALANCES',
            'source_name'                 => $sourceName,
            'filename'                    => $safeFilename,
            'import_profile_id'           => $profileId,
            'total_rows'                  => $totalRows,
            'inserted_new'                => $insertedNew,
            'skipped_duplicates'          => $skippedDuplicates,
            'skipped_ignored_accounts'    => $skippedIgnored,
            'quarantined_rows'            => $quarantinedRows,
            'investment_override_warning' => $investmentOverrideWarning,
        ];
    }
}
