<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Transactions\CategorizationPipeline;
use MinEkonomi\Services\Transactions\TransferMatcher;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Orkestrerar bankimport (Skandiabanken + Generisk CSV/XLSX), idempotens via
 * Intra_Day_Sequence + SHA-256 Row_Hash, karantän (import_staging_rows),
 * batchhistorik med One-Click Rollback samt omedelbar filradering.
 */
final class BankImportService
{
    private PDO $pdo;
    private ?CryptoService $crypto;

    public function __construct(?PDO $pdo = null, ?CryptoService $crypto = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->crypto = $crypto;
    }

    /**
     * Beräknar deterministisk SHA-256 Row_Hash för en banktransaktion.
     */
    public static function computeRowHash(
        int $familyId,
        int $accountId,
        string $bookingDate,
        string $amountSek,
        string $descriptionClean,
        int $intraDaySeq
    ): string {
        $normalizedAmt = DecimalMath::normalize($amountSek, 2);
        $payload = sprintf(
            '%d|%d|%s|%s|%s|%d',
            $familyId,
            $accountId,
            $bookingDate,
            $normalizedAmt,
            $descriptionClean,
            $intraDaySeq
        );
        return hash('sha256', $payload);
    }

    /**
     * Importerar en uppladdad temporär bankfil till databasen och raderar alltid källfilen i finally.
     *
     * @param array<string, mixed> $options
     *   - source_profile: string (t.ex. 'GENERIC_BANK', 'SHB', 'SEB')
     *   - column_mapping: array<string, string>
     *   - persist_mapping: bool
     *   - run_pipeline: bool (default true)
     *   - invert_amounts: bool (default false, t.ex. kreditkort där köp anges positivt)
     * @return array<string, mixed>
     */
    public function importFromTempFile(
        TenantContext $ctx,
        string $tmpFilePath,
        string $originalFilename,
        string $importerMode = 'AUTO',
        ?int $explicitAccountId = null,
        array $options = []
    ): array {
        $familyId = $ctx->requireFamilyId();
        $safeFilename = mb_substr(PiiScrubber::scrubString(basename($originalFilename)), 0, 255);
        $fileHash = is_file($tmpFilePath) ? (hash_file('sha256', $tmpFilePath) ?: null) : null;

        $modeUpper = strtoupper(trim($importerMode));
        $initialSourceType = match ($modeUpper) {
            'SKANDIABANKEN_XLSX' => 'SKANDIABANKEN_XLSX',
            'SKANDIABANKEN_CSV'  => 'SKANDIABANKEN_CSV',
            'PDF_TEXT'           => 'PDF_TEXT',
            'GENERIC_CSV'        => 'GENERIC_CSV',
            default              => $this->guessSourceType($originalFilename, $tmpFilePath),
        };

        $batchStmt = $this->pdo->prepare(
            "INSERT INTO import_batches (
                family_id, account_id, source_type, original_filename, file_hash_sha256, status, uploaded_by_user_id
             ) VALUES (
                :fid, :aid, :stype, :fname, :hash, 'STAGING', :uid
             )"
        );
        $batchStmt->execute([
            ':fid'   => $familyId,
            ':aid'   => $explicitAccountId,
            ':stype' => $initialSourceType,
            ':fname' => $safeFilename,
            ':hash'  => $fileHash,
            ':uid'   => $ctx->userId,
        ]);
        $batchId = (int) $this->pdo->lastInsertId();

        try {
            if ($modeUpper === 'GENERIC_CSV') {
                $generic = new GenericBankCsvImporter($this->pdo);
                $parsed = $generic->parseFile(
                    $ctx,
                    $tmpFilePath,
                    $originalFilename,
                    (string) ($options['source_profile'] ?? 'GENERIC_BANK'),
                    is_array($options['column_mapping'] ?? null) ? $options['column_mapping'] : [],
                    (bool) ($options['persist_mapping'] ?? true)
                );
            } else {
                $skandia = new SkandiabankenImporter($this->pdo);
                $parsed = $skandia->parseFile($tmpFilePath, $originalFilename, $familyId);
            }
        } catch (Throwable $e) {
            if (is_file($tmpFilePath)) {
                @unlink($tmpFilePath);
            }
            $this->markBatchFailed($batchId, $familyId, $e->getMessage());
            throw $e;
        } finally {
            // Icke-förhandlingsbart krav: källfilen raderas omedelbart efter parsning
            if (is_file($tmpFilePath)) {
                @unlink($tmpFilePath);
            }
        }

        try {
            $account = $this->resolveTargetAccount(
                $familyId,
                $explicitAccountId,
                $parsed['detected_account_number'] ?? null,
                (string) ($parsed['institution'] ?? 'Skandiabanken')
            );
            $accountId = (int) $account['id'];
            $sourceType = (string) ($parsed['source_type'] ?? $initialSourceType);
            $invertAmounts = (bool) ($options['invert_amounts'] ?? false);

            $stats = $this->persistParsedRows(
                $familyId,
                $accountId,
                $batchId,
                $parsed['rows'] ?? [],
                $invertAmounts
            );

            $pipelineStats = null;
            $runPipeline = (bool) ($options['run_pipeline'] ?? true);
            if ($runPipeline && $stats['inserted_ids'] !== []) {
                $pipelineStats = $this->runPostImportEnrichment($ctx, $stats['inserted_ids']);
            }

            $balanceSync = (new BankBalanceSnapshotSyncService($this->pdo))->syncFromImportedRows(
                $familyId,
                $batchId,
                $stats['sync_rows'],
                $accountId,
                [
                    'source_name'          => (string) ($parsed['institution'] ?? 'Bankimport'),
                    'invert_amount_sign'   => $invertAmounts,
                    'closing_balance_sek'  => $parsed['closing_balance_sek'] ?? null,
                    'closing_balance_date' => $parsed['closing_balance_date'] ?? null,
                ]
            );

            $summaryPayload = [
                'account_id'                 => $accountId,
                'account_display_name'       => (string) $account['display_name'],
                'account_number_masked'      => $account['account_number_masked'],
                'sub_profile'                => $parsed['sub_profile'] ?? null,
                'total_rows'                 => $stats['total_rows'],
                'inserted_new'               => $stats['inserted_new'],
                'skipped_duplicates'         => $stats['skipped_duplicates'],
                'quarantined_rows'           => $stats['quarantined_rows'],
                'balance_snapshots_upserted' => (int) ($balanceSync['balance_snapshots_upserted'] ?? 0),
                'updated_account_balances'   => $balanceSync['updated_account_balances'] ?? [],
                'balance_sync'               => $balanceSync,
                'pipeline'                   => $pipelineStats,
            ];

            $this->pdo->prepare(
                "UPDATE import_batches
                 SET account_id = :aid,
                     source_type = :stype,
                     status = 'COMMITTED',
                     total_rows = :total,
                     inserted_new = :inserted,
                     skipped_duplicates = :dups,
                     quarantined_rows = :quar,
                     summary_json = :summary,
                     committed_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND family_id = :fid"
            )->execute([
                ':aid'      => $accountId,
                ':stype'    => $sourceType,
                ':total'    => $stats['total_rows'],
                ':inserted' => $stats['inserted_new'],
                ':dups'     => $stats['skipped_duplicates'],
                ':quar'     => $stats['quarantined_rows'],
                ':summary'  => PiiScrubber::scrubToJson($summaryPayload),
                ':id'       => $batchId,
                ':fid'      => $familyId,
            ]);

            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                'BANK_IMPORT_COMMITTED',
                'import_batch',
                (string) $batchId,
                [
                    'source_type'        => $sourceType,
                    'account_id'         => $accountId,
                    'inserted_new'               => $stats['inserted_new'],
                    'skipped_duplicates'         => $stats['skipped_duplicates'],
                    'quarantined_rows'           => $stats['quarantined_rows'],
                    'balance_snapshots_upserted' => (int) ($balanceSync['balance_snapshots_upserted'] ?? 0),
                ]
            );

            return [
                'batch_id'                   => $batchId,
                'source_type'                => $sourceType,
                'filename'                   => $safeFilename,
                'account_id'                 => $accountId,
                'account_display_name'       => (string) $account['display_name'],
                'account_number_masked'      => $account['account_number_masked'],
                'auto_detected_account'      => $explicitAccountId === null,
                'source_deleted'             => !is_file($tmpFilePath),
                'total_rows'                 => $stats['total_rows'],
                'inserted_new'               => $stats['inserted_new'],
                'skipped_duplicates'         => $stats['skipped_duplicates'],
                'quarantined_rows'           => $stats['quarantined_rows'],
                'balance_snapshots_upserted' => (int) ($balanceSync['balance_snapshots_upserted'] ?? 0),
                'updated_account_balances'   => $balanceSync['updated_account_balances'] ?? [],
                'balance_sync'               => $balanceSync,
                'pipeline'                   => $pipelineStats,
            ];
        } catch (Throwable $e) {
            $this->markBatchFailed($batchId, $familyId, $e->getMessage());
            throw $e;
        }
    }

    /**
     * Listar importerade bankbatcher för familjen.
     *
     * @return list<array<string, mixed>>
     */
    public function listBatches(int $familyId, int $limit = 30, ?int $userId = null): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT b.id, b.account_id, b.source_type, b.original_filename, b.status,
                    b.total_rows, b.inserted_new, b.skipped_duplicates, b.quarantined_rows,
                    b.summary_json, b.committed_at, b.rolled_back_at, b.created_at,
                    a.display_name AS account_display_name, a.account_number_masked
             FROM import_batches b
             LEFT JOIN accounts a ON a.id = b.account_id AND a.family_id = b.family_id
             WHERE b.family_id = :fid
               AND b.source_type IN ('SKANDIABANKEN_XLSX', 'SKANDIABANKEN_CSV', 'GENERIC_CSV', 'PDF_TEXT', 'ACCOUNT_BALANCES', 'UNIVERSAL_IMPORT', 'AI_DOCUMENT', 'VISION_OCR', 'AVANZA_TRANSACTIONS', 'AVANZA_POSITIONS', 'PENSION_SNAPSHOT')
             ORDER BY b.created_at DESC, b.id DESC
             LIMIT {$limit}"
        );
        $stmt->execute([':fid' => $familyId]);
        $rows = $stmt->fetchAll();

        $hiddenPensionSet = [];
        if ($userId !== null) {
            $hiddenPensionSet = array_flip((new \MinEkonomi\Services\Accounts\AccountVisibilityService($this->pdo))->getHiddenPensionAccountIds($familyId, $userId));
        }

        $out = [];
        foreach ($rows as $r) {
            $aid = $r['account_id'] !== null ? (int) $r['account_id'] : null;
            if ($aid !== null && isset($hiddenPensionSet[$aid])) {
                continue;
            }
            $summary = is_string($r['summary_json']) ? json_decode($r['summary_json'], true) : null;
            $out[] = [
                'id'                    => (int) $r['id'],
                'account_id'            => $aid,
                'account_display_name'  => $r['account_display_name'] !== null ? (string) $r['account_display_name'] : null,
                'account_number_masked' => $r['account_number_masked'] !== null ? (string) $r['account_number_masked'] : null,
                'source_type'           => (string) $r['source_type'],
                'original_filename'     => (string) $r['original_filename'],
                'status'                => (string) $r['status'],
                'total_rows'            => (int) $r['total_rows'],
                'inserted_new'          => (int) $r['inserted_new'],
                'skipped_duplicates'    => (int) $r['skipped_duplicates'],
                'quarantined_rows'      => (int) $r['quarantined_rows'],
                'summary'               => is_array($summary) ? $summary : null,
                'committed_at'          => $r['committed_at'] !== null ? (string) $r['committed_at'] : null,
                'rolled_back_at'        => $r['rolled_back_at'] !== null ? (string) $r['rolled_back_at'] : null,
                'created_at'            => (string) $r['created_at'],
            ];
        }
        return $out;
    }

    /**
     * Listar karantänrader (status = QUARANTINE) för familjen.
     *
     * @return list<array<string, mixed>>
     */
    public function listQuarantineRows(int $familyId, ?int $batchId = null): array
    {
        $sql = "SELECT s.id, s.import_batch_id, s.row_index, s.row_type, s.status,
                       s.parsed_json, s.raw_row_json, s.error_message, s.created_at,
                       b.original_filename, b.account_id,
                       a.display_name AS account_display_name, a.account_number_masked
                FROM import_staging_rows s
                INNER JOIN import_batches b ON b.id = s.import_batch_id AND b.family_id = s.family_id
                LEFT JOIN accounts a ON a.id = b.account_id AND a.family_id = b.family_id
                WHERE s.family_id = :fid AND s.status = 'QUARANTINE'";
        $params = [':fid' => $familyId];

        if ($batchId !== null) {
            $sql .= ' AND s.import_batch_id = :bid';
            $params[':bid'] = $batchId;
        }

        $sql .= ' ORDER BY s.created_at DESC, s.id ASC LIMIT 200';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map(static function (array $r): array {
            $parsed = is_string($r['parsed_json']) ? json_decode($r['parsed_json'], true) : null;
            $raw = is_string($r['raw_row_json']) ? json_decode($r['raw_row_json'], true) : null;
            return [
                'id'                    => (int) $r['id'],
                'import_batch_id'       => (int) $r['import_batch_id'],
                'original_filename'     => (string) $r['original_filename'],
                'account_id'            => $r['account_id'] !== null ? (int) $r['account_id'] : null,
                'account_display_name'  => $r['account_display_name'] !== null ? (string) $r['account_display_name'] : null,
                'account_number_masked' => $r['account_number_masked'] !== null ? (string) $r['account_number_masked'] : null,
                'row_index'             => (int) $r['row_index'],
                'status'                => (string) $r['status'],
                'parsed'                => is_array($parsed) ? $parsed : [],
                'raw_row'               => is_array($raw) ? $raw : [],
                'error_message'         => $r['error_message'] !== null ? (string) $r['error_message'] : null,
                'created_at'            => (string) $r['created_at'],
            ];
        }, $stmt->fetchAll());
    }

    /**
     * Åtgärdar en karantänrad: 'IMPORT' (med korrigerade fält) eller 'DISCARD'.
     *
     * @param array<string, mixed> $corrected
     * @return array<string, mixed>
     */
    public function resolveQuarantineRow(
        TenantContext $ctx,
        int $stagingId,
        string $action,
        array $corrected = []
    ): array {
        $familyId = $ctx->requireFamilyId();
        $stmt = $this->pdo->prepare(
            "SELECT s.*, b.account_id AS batch_account_id
             FROM import_staging_rows s
             INNER JOIN import_batches b ON b.id = s.import_batch_id AND b.family_id = s.family_id
             WHERE s.id = :id AND s.family_id = :fid AND s.status = 'QUARANTINE'
             LIMIT 1"
        );
        $stmt->execute([':id' => $stagingId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('Karantänraden hittades inte eller är redan hanterad.');
        }

        $actionUpper = strtoupper(trim($action));
        if ($actionUpper === 'DISCARD') {
            $this->pdo->prepare(
                "UPDATE import_staging_rows SET status = 'DISCARDED' WHERE id = :id AND family_id = :fid"
            )->execute([':id' => $stagingId, ':fid' => $familyId]);

            return ['staging_id' => $stagingId, 'status' => 'DISCARDED'];
        }

        if ($actionUpper !== 'IMPORT') {
            throw new InvalidArgumentException('Ogiltig karantänåtgärd (ange IMPORT eller DISCARD).');
        }

        $accountId = isset($corrected['account_id']) && (int) $corrected['account_id'] > 0
            ? (int) $corrected['account_id']
            : (int) ($row['batch_account_id'] ?? 0);

        $account = $this->resolveTargetAccount($familyId, $accountId, null, '');
        $resolvedAccountId = (int) $account['id'];

        $bookingDate = BankRowNormalizer::normalizeDate((string) ($corrected['booking_date'] ?? ''));
        $descClean = BankRowNormalizer::cleanDescription((string) ($corrected['description_clean'] ?? ''));
        $amountSek = BankRowNormalizer::normalizeAmount((string) ($corrected['amount_sek'] ?? ''));

        if ($bookingDate === null || $descClean === '' || $amountSek === null) {
            throw new InvalidArgumentException('Korrigerad rad kräver giltigt datum (ÅÅÅÅ-MM-DD), beskrivning och belopp.');
        }

        $batchId = (int) $row['import_batch_id'];

        // Hitta ledig intra_day_seq
        $seq = 1;
        $checkStmt = $this->pdo->prepare(
            'SELECT id FROM bank_transactions WHERE family_id = :fid AND row_hash = :hash LIMIT 1'
        );
        $rowHash = '';
        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $candidateHash = self::computeRowHash($familyId, $resolvedAccountId, $bookingDate, $amountSek, $descClean, $attempt);
            $checkStmt->execute([':fid' => $familyId, ':hash' => $candidateHash]);
            if ($checkStmt->fetch() === false) {
                $seq = $attempt;
                $rowHash = $candidateHash;
                break;
            }
        }
        if ($rowHash === '') {
            throw new RuntimeException('Kunde inte generera unikt rad-hash för korrigerad transaktion.');
        }

        $txId = Database::transaction(function (PDO $tx) use (
            $familyId,
            $resolvedAccountId,
            $batchId,
            $bookingDate,
            $descClean,
            $amountSek,
            $seq,
            $rowHash,
            $row,
            $stagingId
        ): int {
            $tx->prepare(
                "INSERT INTO bank_transactions (
                    family_id, account_id, import_batch_id, booking_date, value_date,
                    description_clean, amount_sek, running_balance_sek, intra_day_seq, row_hash,
                    categorization_source, review_status, raw_row_json
                 ) VALUES (
                    :fid, :aid, :bid, :bdate, NULL,
                    :desc, :amt, NULL, :seq, :hash,
                    'UNASSIGNED', 'NEEDS_REVIEW', :raw
                 )"
            )->execute([
                ':fid'   => $familyId,
                ':aid'   => $resolvedAccountId,
                ':bid'   => $batchId,
                ':bdate' => $bookingDate,
                ':desc'  => $descClean,
                ':amt'   => $amountSek,
                ':seq'   => $seq,
                ':hash'  => $rowHash,
                ':raw'   => $row['raw_row_json'],
            ]);
            $newTxId = (int) $tx->lastInsertId();

            $tx->prepare(
                "UPDATE import_staging_rows SET status = 'COMMITTED' WHERE id = :id AND family_id = :fid"
            )->execute([':id' => $stagingId, ':fid' => $familyId]);

            $tx->prepare(
                'UPDATE import_batches SET inserted_new = inserted_new + 1 WHERE id = :bid AND family_id = :fid'
            )->execute([':bid' => $batchId, ':fid' => $familyId]);

            return $newTxId;
        });

        $this->runPostImportEnrichment($ctx, [$txId]);

        return [
            'staging_id'          => $stagingId,
            'status'              => 'COMMITTED',
            'bank_transaction_id' => $txId,
        ];
    }

    /**
     * Rullar tillbaka en hel import-batch i en databastransaktion (kräver FAMILY_ADMIN).
     *
     * @return array<string, mixed>
     */
    public function rollbackBatch(TenantContext $ctx, int $batchId): array
    {
        $familyId = $ctx->requireFamilyId();
        $isAvanzaBatch = false;

        $result = Database::transaction(function (PDO $tx) use ($familyId, $batchId, &$isAvanzaBatch): array {
            $bStmt = $tx->prepare(
                'SELECT id, status, source_type, original_filename FROM import_batches WHERE id = :id AND family_id = :fid LIMIT 1'
            );
            $bStmt->execute([':id' => $batchId, ':fid' => $familyId]);
            $batch = $bStmt->fetch();

            if (!is_array($batch)) {
                throw new RuntimeException('Import-batchen hittades inte i din familj.');
            }
            if ((string) $batch['status'] === 'ROLLED_BACK') {
                throw new RuntimeException('Import-batchen är redan tillbakarullad.');
            }

            $sourceType = strtoupper((string) $batch['source_type']);
            $isAvanzaBatch = in_array($sourceType, ['AVANZA_TRANSACTIONS', 'AVANZA_CSV', 'AVANZA_POSITIONS'], true);
            $isBalanceBatch = ($sourceType === 'ACCOUNT_BALANCES');
            $isPensionSnapshotBatch = ($sourceType === 'PENSION_SNAPSHOT');
            $isUniversalBatch = in_array($sourceType, ['UNIVERSAL_IMPORT', 'AI_DOCUMENT', 'VISION_OCR'], true);

            if ($isPensionSnapshotBatch) {
                $deletedBalanceSnaps = 0;
                $deletedPositionSnaps = 0;
                try {
                    $delBalSnap = $tx->prepare(
                        'DELETE FROM account_balance_snapshots WHERE family_id = :fid AND import_batch_id = :bid'
                    );
                    $delBalSnap->execute([':fid' => $familyId, ':bid' => $batchId]);
                    $deletedBalanceSnaps = $delBalSnap->rowCount();
                } catch (\Throwable) {
                }
                try {
                    $delPosSnap = $tx->prepare(
                        'DELETE FROM position_snapshots WHERE family_id = :fid AND import_batch_id = :bid'
                    );
                    $delPosSnap->execute([':fid' => $familyId, ':bid' => $batchId]);
                    $deletedPositionSnaps = $delPosSnap->rowCount();
                } catch (\Throwable) {
                }

                $delStaging = $tx->prepare(
                    'DELETE FROM import_staging_rows WHERE family_id = :fid AND import_batch_id = :bid'
                );
                $delStaging->execute([':fid' => $familyId, ':bid' => $batchId]);
                $deletedStaging = $delStaging->rowCount();

                $tx->prepare(
                    "UPDATE import_batches
                     SET status = 'ROLLED_BACK', rolled_back_at = CURRENT_TIMESTAMP
                     WHERE id = :bid AND family_id = :fid"
                )->execute([':bid' => $batchId, ':fid' => $familyId]);

                return [
                    'batch_id'                   => $batchId,
                    'source_type'                => $sourceType,
                    'status'                     => 'ROLLED_BACK',
                    'deleted_transactions'       => $deletedBalanceSnaps + $deletedPositionSnaps,
                    'deleted_balance_snapshots'  => $deletedBalanceSnaps,
                    'deleted_position_snapshots' => $deletedPositionSnaps,
                    'deleted_splits'             => 0,
                    'deleted_suggestions'        => 0,
                    'deleted_transfer_links'     => 0,
                    'deleted_staging_rows'       => $deletedStaging,
                ];
            }

            if ($isBalanceBatch) {
                $delBalSnap = $tx->prepare(
                    'DELETE FROM account_balance_snapshots WHERE family_id = :fid AND import_batch_id = :bid'
                );
                $delBalSnap->execute([':fid' => $familyId, ':bid' => $batchId]);
                $deletedBalanceSnaps = $delBalSnap->rowCount();

                $delStaging = $tx->prepare(
                    'DELETE FROM import_staging_rows WHERE family_id = :fid AND import_batch_id = :bid'
                );
                $delStaging->execute([':fid' => $familyId, ':bid' => $batchId]);
                $deletedStaging = $delStaging->rowCount();

                $tx->prepare(
                    "UPDATE import_batches
                     SET status = 'ROLLED_BACK', rolled_back_at = CURRENT_TIMESTAMP
                     WHERE id = :bid AND family_id = :fid"
                )->execute([':bid' => $batchId, ':fid' => $familyId]);

                return [
                    'batch_id'                  => $batchId,
                    'source_type'               => $sourceType,
                    'status'                    => 'ROLLED_BACK',
                    'deleted_transactions'      => $deletedBalanceSnaps,
                    'deleted_balance_snapshots' => $deletedBalanceSnaps,
                    'deleted_splits'            => 0,
                    'deleted_suggestions'       => 0,
                    'deleted_transfer_links'    => 0,
                    'deleted_staging_rows'      => $deletedStaging,
                ];
            }

            if ($isAvanzaBatch || $isUniversalBatch) {
                $deletedInvestmentTx = 0;
                $deletedPositionSnaps = 0;
                $deletedBalanceSnaps = 0;
                try {
                    $delInvTx = $tx->prepare(
                        'DELETE FROM investment_transactions WHERE family_id = :fid AND import_batch_id = :bid'
                    );
                    $delInvTx->execute([':fid' => $familyId, ':bid' => $batchId]);
                    $deletedInvestmentTx = $delInvTx->rowCount();
                } catch (\Throwable) {
                }
                try {
                    $delPosSnap = $tx->prepare(
                        'DELETE FROM position_snapshots WHERE family_id = :fid AND import_batch_id = :bid'
                    );
                    $delPosSnap->execute([':fid' => $familyId, ':bid' => $batchId]);
                    $deletedPositionSnaps = $delPosSnap->rowCount();
                } catch (\Throwable) {
                }
                try {
                    $delBalSnap = $tx->prepare(
                        'DELETE FROM account_balance_snapshots WHERE family_id = :fid AND import_batch_id = :bid'
                    );
                    $delBalSnap->execute([':fid' => $familyId, ':bid' => $batchId]);
                    $deletedBalanceSnaps = $delBalSnap->rowCount();
                } catch (\Throwable) {
                }

                if ($isAvanzaBatch || ($isUniversalBatch && ($deletedInvestmentTx > 0 || $deletedPositionSnaps > 0))) {
                    $delStaging = $tx->prepare(
                        'DELETE FROM import_staging_rows WHERE family_id = :fid AND import_batch_id = :bid'
                    );
                    $delStaging->execute([':fid' => $familyId, ':bid' => $batchId]);
                    $deletedStaging = $delStaging->rowCount();

                    $tx->prepare(
                        "UPDATE import_batches
                         SET status = 'ROLLED_BACK', rolled_back_at = CURRENT_TIMESTAMP
                         WHERE id = :bid AND family_id = :fid"
                    )->execute([':bid' => $batchId, ':fid' => $familyId]);

                    try {
                        (new \MinEkonomi\Services\Investments\CorporateActionEngine($tx))->recalculateForFamily($familyId, true);
                    } catch (\Throwable) {
                    }

                    return [
                        'batch_id'                        => $batchId,
                        'source_type'                     => $sourceType,
                        'status'                          => 'ROLLED_BACK',
                        'deleted_transactions'            => $deletedInvestmentTx + $deletedPositionSnaps,
                        'deleted_investment_transactions' => $deletedInvestmentTx,
                        'deleted_position_snapshots'      => $deletedPositionSnaps,
                        'deleted_balance_snapshots'       => $deletedBalanceSnaps,
                        'deleted_splits'                  => 0,
                        'deleted_suggestions'             => 0,
                        'deleted_transfer_links'          => 0,
                        'deleted_staging_rows'            => $deletedStaging,
                    ];
                }
            }

            $txIdStmt = $tx->prepare(
                'SELECT id FROM bank_transactions WHERE family_id = :fid AND import_batch_id = :bid'
            );
            $txIdStmt->execute([':fid' => $familyId, ':bid' => $batchId]);
            $txIds = array_map(static fn (array $r): int => (int) $r['id'], $txIdStmt->fetchAll());

            $deletedSplits = 0;
            $deletedSuggestions = 0;
            $deletedTransferLinks = 0;
            $deletedTransactions = 0;

            if ($txIds !== []) {
                $placeholders = implode(',', array_fill(0, count($txIds), '?'));

                $delSplits = $tx->prepare(
                    "DELETE FROM transaction_splits WHERE family_id = ? AND bank_transaction_id IN ({$placeholders})"
                );
                $delSplits->execute(array_merge([$familyId], $txIds));
                $deletedSplits = $delSplits->rowCount();

                $delSugg = $tx->prepare(
                    "DELETE FROM ai_categorization_suggestions WHERE family_id = ? AND bank_transaction_id IN ({$placeholders})"
                );
                $delSugg->execute(array_merge([$familyId], $txIds));
                $deletedSuggestions = $delSugg->rowCount();

                // Hitta motpartstransaktioner från andra batcher som var länkade till denna batch
                $pairStmt = $tx->prepare(
                    "SELECT from_transaction_id, to_transaction_id
                     FROM transfer_links
                     WHERE family_id = ? AND (from_transaction_id IN ({$placeholders}) OR to_transaction_id IN ({$placeholders}))"
                );
                $pairStmt->execute(array_merge([$familyId], $txIds, $txIds));
                $txIdLookup = array_flip($txIds);
                $counterpartyIds = [];
                foreach ($pairStmt->fetchAll() as $pair) {
                    $fromId = (int) $pair['from_transaction_id'];
                    $toId = (int) $pair['to_transaction_id'];
                    if (!isset($txIdLookup[$fromId])) {
                        $counterpartyIds[$fromId] = true;
                    }
                    if (!isset($txIdLookup[$toId])) {
                        $counterpartyIds[$toId] = true;
                    }
                }

                $delLinks = $tx->prepare(
                    "DELETE FROM transfer_links
                     WHERE family_id = ? AND (from_transaction_id IN ({$placeholders}) OR to_transaction_id IN ({$placeholders}))"
                );
                $delLinks->execute(array_merge([$familyId], $txIds, $txIds));
                $deletedTransferLinks = $delLinks->rowCount();

                if ($counterpartyIds !== []) {
                    $cpList = array_keys($counterpartyIds);
                    $cpPh = implode(',', array_fill(0, count($cpList), '?'));
                    $tx->prepare(
                        "UPDATE bank_transactions
                         SET is_internal_transfer = 0,
                             categorization_source = CASE WHEN categorization_source = 'TRANSFER' THEN 'UNASSIGNED' ELSE categorization_source END,
                             category_id = CASE WHEN categorization_source = 'TRANSFER' THEN NULL ELSE category_id END
                         WHERE family_id = ? AND id IN ({$cpPh})"
                    )->execute(array_merge([$familyId], $cpList));
                }

                $delTx = $tx->prepare(
                    'DELETE FROM bank_transactions WHERE family_id = :fid AND import_batch_id = :bid'
                );
                $delTx->execute([':fid' => $familyId, ':bid' => $batchId]);
                $deletedTransactions = $delTx->rowCount();
            }

            if (!isset($deletedBalanceSnaps)) {
                $deletedBalanceSnaps = 0;
                if (CorporateActionEngine::hasTable($tx, 'account_balance_snapshots')) {
                    $delBalSnap = $tx->prepare(
                        'DELETE FROM account_balance_snapshots WHERE family_id = :fid AND import_batch_id = :bid'
                    );
                    $delBalSnap->execute([':fid' => $familyId, ':bid' => $batchId]);
                    $deletedBalanceSnaps = $delBalSnap->rowCount();
                }
            }

            $delStaging = $tx->prepare(
                'DELETE FROM import_staging_rows WHERE family_id = :fid AND import_batch_id = :bid'
            );
            $delStaging->execute([':fid' => $familyId, ':bid' => $batchId]);
            $deletedStaging = $delStaging->rowCount();

            $tx->prepare(
                "UPDATE import_batches
                 SET status = 'ROLLED_BACK', rolled_back_at = CURRENT_TIMESTAMP
                 WHERE id = :bid AND family_id = :fid"
            )->execute([':bid' => $batchId, ':fid' => $familyId]);

            $deletedTotal = $deletedTransactions > 0
                ? $deletedTransactions
                : (($deletedInvestmentTx ?? 0) + ($deletedPositionSnaps ?? 0) + $deletedBalanceSnaps);

            return [
                'batch_id'                        => $batchId,
                'source_type'                     => $sourceType,
                'status'                          => 'ROLLED_BACK',
                'deleted_transactions'            => $deletedTotal,
                'deleted_investment_transactions' => $deletedInvestmentTx ?? 0,
                'deleted_position_snapshots'      => $deletedPositionSnaps ?? 0,
                'deleted_balance_snapshots'       => $deletedBalanceSnaps,
                'deleted_splits'                  => $deletedSplits,
                'deleted_suggestions'             => $deletedSuggestions,
                'deleted_transfer_links'          => $deletedTransferLinks,
                'deleted_staging_rows'            => $deletedStaging,
            ];
        });

        if ($isAvanzaBatch) {
            (new CorporateActionEngine($this->pdo))->recalculateForFamily($familyId, true);
        }

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'IMPORT_BATCH_ROLLED_BACK',
            'import_batch',
            (string) $batchId,
            $result
        );

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $parsedRows
     * @return array{
     *   total_rows: int,
     *   inserted_new: int,
     *   skipped_duplicates: int,
     *   quarantined_rows: int,
     *   inserted_ids: list<int>,
     *   sync_rows: list<array<string, mixed>>
     * }
     */
    private function persistParsedRows(
        int $familyId,
        int $accountId,
        int $batchId,
        array $parsedRows,
        bool $invertAmounts
    ): array {
        $totalRows = count($parsedRows);
        $insertedNew = 0;
        $skippedDuplicates = 0;
        $quarantinedRows = 0;
        $insertedIds = [];
        $syncRows = [];

        // Räknare för Intra_Day_Sequence inom samma import/dag: key = "date|amount|desc"
        $intraDayCounters = [];

        $existsStmt = $this->pdo->prepare(
            'SELECT id FROM bank_transactions WHERE family_id = :fid AND row_hash = :hash LIMIT 1'
        );
        $insertTxStmt = $this->pdo->prepare(
            "INSERT INTO bank_transactions (
                family_id, account_id, import_batch_id, booking_date, value_date,
                description_clean, amount_sek, running_balance_sek, intra_day_seq, row_hash,
                categorization_source, review_status, raw_row_json
             ) VALUES (
                :fid, :aid, :bid, :bdate, :vdate,
                :desc, :amt, :bal, :seq, :hash,
                'UNASSIGNED', 'NEEDS_REVIEW', :raw
             )"
        );
        $insertStagingStmt = $this->pdo->prepare(
            "INSERT INTO import_staging_rows (
                family_id, import_batch_id, row_index, row_type, status,
                parsed_json, raw_row_json, error_message
             ) VALUES (
                :fid, :bid, :ridx, 'BANK_TX', 'QUARANTINE',
                :parsed, :raw, :err
             )"
        );

        Database::transaction(function () use (
            $parsedRows,
            $familyId,
            $accountId,
            $batchId,
            $invertAmounts,
            &$intraDayCounters,
            $existsStmt,
            $insertTxStmt,
            $insertStagingStmt,
            &$insertedNew,
            &$skippedDuplicates,
            &$quarantinedRows,
            &$insertedIds,
            &$syncRows
        ): void {
            foreach ($parsedRows as $row) {
                $rawRow = is_array($row['raw_row'] ?? null) ? $row['raw_row'] : [];
                $scrubbedRawJson = PiiScrubber::scrubToJson($rawRow);

                if (empty($row['valid'])) {
                    $parsedPreview = PiiScrubber::scrubToJson([
                        'booking_date'        => $row['booking_date'] ?? null,
                        'description_clean'   => $row['description_clean'] ?? '',
                        'amount_sek'          => $row['amount_sek'] ?? null,
                        'running_balance_sek' => $row['running_balance_sek'] ?? null,
                    ]);
                    $insertStagingStmt->execute([
                        ':fid'    => $familyId,
                        ':bid'    => $batchId,
                        ':ridx'   => (int) ($row['row_index'] ?? 0),
                        ':parsed' => $parsedPreview,
                        ':raw'    => $scrubbedRawJson,
                        ':err'    => mb_substr((string) ($row['error_message'] ?? 'Ogiltig rad'), 0, 255),
                    ]);
                    $quarantinedRows++;
                    continue;
                }

                $bookingDate = (string) $row['booking_date'];
                $valueDate = $row['value_date'] !== null ? (string) $row['value_date'] : null;
                $descClean = (string) $row['description_clean'];
                $amountSek = DecimalMath::normalize((string) $row['amount_sek'], 2);
                if ($invertAmounts) {
                    $amountSek = DecimalMath::negate($amountSek, 2);
                }
                $balanceSek = $row['running_balance_sek'] !== null
                    ? DecimalMath::normalize((string) $row['running_balance_sek'], 2)
                    : null;

                $dayKey = $bookingDate . '|' . $amountSek . '|' . $descClean;
                $intraDayCounters[$dayKey] = ($intraDayCounters[$dayKey] ?? 0) + 1;
                $seq = $intraDayCounters[$dayKey];

                // Behåll samtliga giltiga rader (även dubbletter) med faktiskt belopp efter ev. inversion för saldosynk
                $syncRows[] = [
                    'valid'               => true,
                    'ignored'             => false,
                    'account_id'          => $accountId,
                    'booking_date'        => $bookingDate,
                    'amount_sek'          => $amountSek,
                    'running_balance_sek' => $balanceSek,
                    'intra_day_seq'       => $seq,
                ];

                $rowHash = self::computeRowHash($familyId, $accountId, $bookingDate, $amountSek, $descClean, $seq);

                $existsStmt->execute([':fid' => $familyId, ':hash' => $rowHash]);
                if ($existsStmt->fetch() !== false) {
                    $skippedDuplicates++;
                    continue;
                }

                $insertTxStmt->execute([
                    ':fid'   => $familyId,
                    ':aid'   => $accountId,
                    ':bid'   => $batchId,
                    ':bdate' => $bookingDate,
                    ':vdate' => $valueDate,
                    ':desc'  => $descClean,
                    ':amt'   => $amountSek,
                    ':bal'   => $balanceSek,
                    ':seq'   => $seq,
                    ':hash'  => $rowHash,
                    ':raw'   => $scrubbedRawJson,
                ]);
                $insertedIds[] = (int) $this->pdo->lastInsertId();
                $insertedNew++;
            }
        });

        return [
            'total_rows'         => $totalRows,
            'inserted_new'       => $insertedNew,
            'skipped_duplicates' => $skippedDuplicates,
            'quarantined_rows'   => $quarantinedRows,
            'inserted_ids'       => $insertedIds,
            'sync_rows'          => $syncRows,
        ];
    }

    /**
     * @param list<int> $insertedIds
     * @return array<string, mixed>
     */
    private function runPostImportEnrichment(TenantContext $ctx, array $insertedIds): array
    {
        $summary = [
            'transfers_linked' => 0,
            'categorized'      => null,
        ];

        if (class_exists(TransferMatcher::class)) {
            try {
                $matcher = new TransferMatcher($this->pdo);
                $matchRes = $matcher->matchForFamily($ctx, $insertedIds);
                $summary['transfers_linked'] = (int) ($matchRes['linked_pairs'] ?? 0);
            } catch (Throwable $e) {
                Response::logError($e);
            }
        }

        if (class_exists(CategorizationPipeline::class)) {
            try {
                $pipeline = new CategorizationPipeline($this->pdo);
                $summary['categorized'] = $pipeline->runForTransactions($ctx, $insertedIds, false);
            } catch (Throwable $e) {
                Response::logError($e);
            }
        }

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveTargetAccount(
        int $familyId,
        ?int $explicitAccountId,
        ?string $detectedAccountNumber,
        string $institution
    ): array {
        if ($explicitAccountId !== null && $explicitAccountId > 0) {
            $stmt = $this->pdo->prepare(
                'SELECT id, display_name, account_number_masked, account_category, institution
                 FROM accounts
                 WHERE id = :id AND family_id = :fid AND is_active = 1
                 LIMIT 1'
            );
            $stmt->execute([':id' => $explicitAccountId, ':fid' => $familyId]);
            $row = $stmt->fetch();
            if (!is_array($row)) {
                throw new RuntimeException('Valt målkonto hittades inte eller är arkiverat.');
            }
            return $row;
        }

        if ($detectedAccountNumber !== null && trim($detectedAccountNumber) !== '') {
            $crypto = $this->crypto ?? new CryptoService();
            $candidates = array_unique(array_filter([
                $institution,
                'Skandiabanken',
                'Skandia',
            ]));

            $bidxStmt = $this->pdo->prepare(
                'SELECT id, display_name, account_number_masked, account_category, institution
                 FROM accounts
                 WHERE family_id = :fid AND account_number_bidx = :bidx AND is_active = 1
                 LIMIT 1'
            );

            foreach ($candidates as $inst) {
                try {
                    $bidx = $crypto->computeBlindIndex($familyId, $inst, $detectedAccountNumber);
                    $bidxStmt->execute([':fid' => $familyId, ':bidx' => $bidx]);
                    $found = $bidxStmt->fetch();
                    if (is_array($found)) {
                        return $found;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        throw new RuntimeException(
            'Kunde inte identifiera målkonto automatiskt via kontonummer. Välj målkonto manuellt i listan.'
        );
    }

    private function guessSourceType(string $originalFilename, string $tmpPath): string
    {
        $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        if ($ext === 'xlsx' || $ext === 'xlsm') {
            return 'SKANDIABANKEN_XLSX';
        }
        if ($ext === 'pdf') {
            return 'PDF_TEXT';
        }
        $head = @file_get_contents($tmpPath, false, null, 0, 4);
        if ($head !== false && str_starts_with($head, 'PK')) {
            return 'SKANDIABANKEN_XLSX';
        }
        if ($head !== false && str_starts_with($head, '%PDF')) {
            return 'PDF_TEXT';
        }
        return 'SKANDIABANKEN_CSV';
    }

    private function markBatchFailed(int $batchId, int $familyId, string $message): void
    {
        try {
            $this->pdo->prepare(
                "UPDATE import_batches
                 SET status = 'FAILED', summary_json = :summary
                 WHERE id = :id AND family_id = :fid"
            )->execute([
                ':summary' => PiiScrubber::scrubToJson(['error' => $message]),
                ':id'      => $batchId,
                ':fid'     => $familyId,
            ]);
        } catch (Throwable) {
            // Svälj sekundärt fel
        }
    }
}
