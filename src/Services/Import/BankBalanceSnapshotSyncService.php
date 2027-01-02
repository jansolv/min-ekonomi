<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use PDO;

/**
 * Deterministisk synkronisering av kontosaldon i `account_balance_snapshots`
 * utifrån importerade bank- och kreditkortstransaktioner (`running_balance_sek`
 * eller dokumentslutsaldo).
 *
 * - 100 % PHP `bcmath` (`DecimalMath`, Zero AI Math)
 * - `account_balance_snapshots.source` sätts alltid till `'IMPORT'` (ENUM-kompatibelt
 *   i MySQL strict mode), med `'BANK_IMPORT: <källa>'` i `note`.
 * - Teckenkonvention: `CREDIT_CARD`-skuld lagras som negativt belopp i `balance_sek`
 *   (matchar `DashboardAnalyticsService::buildAccountsSummary()`).
 * - Skriver aldrig över manuella snapshots (`source = 'MANUAL'`) eller datum utanför importfilen.
 */
final class BankBalanceSnapshotSyncService
{
    private ?PDO $injectedPdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->injectedPdo = $pdo;
    }

    private function db(): PDO
    {
        return Database::resolveLive($this->injectedPdo);
    }

    /**
     * Synkar `account_balance_snapshots` för de konton och datum som ingår i en bankimport-batch.
     *
     * @param list<array<string, mixed>> $rows Inkluderar giltiga rader (även dubbletter som hoppades över i `bank_transactions`).
     * @param array<string, mixed> $options
     *   - source_name: string
     *   - invert_amount_sign: bool
     *   - closing_balance_sek: ?string
     *   - closing_balance_date: ?string
     * @return array<string, mixed>
     */
    public function syncFromImportedRows(
        int $familyId,
        int $batchId,
        array $rows,
        ?int $defaultAccountId = null,
        array $options = []
    ): array {
        $pdo = $this->db();
        if (!CorporateActionEngine::hasTable($pdo, 'account_balance_snapshots')) {
            return $this->emptyImportSyncResult();
        }

        $sourceName = trim((string) ($options['source_name'] ?? 'Bankimport'));
        $noteText = $sourceName !== ''
            ? mb_substr('BANK_IMPORT: ' . PiiScrubber::scrubString($sourceName), 0, 255)
            : 'BANK_IMPORT';

        $rawClosingBal = $options['closing_balance_sek']
            ?? $options['closing_balance']
            ?? $options['ending_balance']
            ?? null;
        $closingBalanceSek = (is_scalar($rawClosingBal) && trim((string) $rawClosingBal) !== '')
            ? BankRowNormalizer::normalizeAmount((string) $rawClosingBal)
            : null;

        $rawClosingDate = $options['closing_balance_date'] ?? null;
        $closingBalanceDate = (is_scalar($rawClosingDate) && trim((string) $rawClosingDate) !== '')
            ? BankRowNormalizer::normalizeDate((string) $rawClosingDate)
            : null;

        // Gruppera giltiga, icke-ignorerade rader per konto (bevara filordning).
        // Dubbletter tas med så att saknade snapshots ändå fylls i!
        /** @var array<int, list<array{booking_date: string, amount_sek: string, running_balance_sek: ?string, intra_day_seq: int}>> $rowsByAccount */
        $rowsByAccount = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !empty($row['ignored']) || empty($row['valid'])) {
                continue;
            }
            $acctId = isset($row['account_id']) && (int) $row['account_id'] > 0
                ? (int) $row['account_id']
                : ($defaultAccountId !== null && $defaultAccountId > 0 ? $defaultAccountId : 0);
            if ($acctId <= 0) {
                continue;
            }

            $bDate = isset($row['booking_date']) && is_string($row['booking_date'])
                ? BankRowNormalizer::normalizeDate($row['booking_date'])
                : null;
            if ($bDate === null) {
                continue;
            }

            $rawAmt = $row['amount_sek'] ?? null;
            if ($rawAmt === null || !is_scalar($rawAmt) || trim((string) $rawAmt) === '') {
                continue;
            }
            $normAmt = self::normalizeDecimalSafe((string) $rawAmt);
            if ($normAmt === null) {
                continue;
            }

            $normBal = null;
            if (isset($row['running_balance_sek']) && $row['running_balance_sek'] !== null && is_scalar($row['running_balance_sek'])) {
                $balStr = trim((string) $row['running_balance_sek']);
                if ($balStr !== '') {
                    $normBal = self::normalizeDecimalSafe($balStr);
                }
            }

            $rowsByAccount[$acctId][] = [
                'booking_date'        => $bDate,
                'amount_sek'          => $normAmt,
                'running_balance_sek' => $normBal,
                'intra_day_seq'       => isset($row['intra_day_seq']) && is_numeric($row['intra_day_seq'])
                    ? (int) $row['intra_day_seq']
                    : 0,
            ];
        }

        if ($rowsByAccount === []) {
            // Om inga transaktionsrader fanns men ett ensamt default-konto och dokumentslutsaldo + datum angavs
            if ($defaultAccountId !== null && $defaultAccountId > 0 && $closingBalanceSek !== null && $closingBalanceDate !== null) {
                $rowsByAccount[$defaultAccountId] = [];
            } else {
                return $this->emptyImportSyncResult();
            }
        }

        $accountMeta = $this->loadAccountMetaMap($pdo, $familyId, array_keys($rowsByAccount));
        if ($accountMeta === []) {
            return $this->emptyImportSyncResult();
        }

        $singleAccountMode = count($rowsByAccount) === 1;
        $inserted = 0;
        $updated = 0;
        $unchanged = 0;
        $skippedManual = 0;
        $updatedAccounts = [];

        /** @var list<array{account_id: int, meta: array<string, mixed>, daily: array<string, array{balance_sek: string, import_batch_id: ?int}>, source_kind: string}> $plans */
        $plans = [];

        foreach ($rowsByAccount as $acctId => $acctRows) {
            if (!isset($accountMeta[$acctId])) {
                continue;
            }
            $meta = $accountMeta[$acctId];
            $category = strtoupper((string) ($meta['account_category'] ?? 'LIQUID_BANK'));

            $rowsWithBal = array_values(array_filter(
                $acctRows,
                static fn (array $r): bool => $r['running_balance_sek'] !== null
            ));

            $daily = [];
            $sourceKind = 'ROW_RUNNING_BALANCE';

            if ($rowsWithBal !== []) {
                $daily = self::resolveAccountDailyClosingBalances($rowsWithBal, $category, $batchId);
            } elseif ($singleAccountMode && $closingBalanceSek !== null) {
                $snapDate = $closingBalanceDate;
                if ($snapDate === null && $acctRows !== []) {
                    $dates = array_column($acctRows, 'booking_date');
                    $snapDate = max($dates);
                }
                if ($snapDate !== null) {
                    $effBal = $closingBalanceSek;
                    if ($category === 'CREDIT_CARD' && DecimalMath::compare($effBal, '0.00', 2) > 0) {
                        $effBal = DecimalMath::negate($effBal, 2);
                    }
                    $daily[$snapDate] = [
                        'balance_sek'     => self::normalizeZero($effBal),
                        'import_batch_id' => $batchId,
                    ];
                    $sourceKind = 'DOCUMENT_CLOSING_BALANCE';
                }
            }

            if ($daily !== []) {
                ksort($daily);
                $plans[] = [
                    'account_id'  => $acctId,
                    'meta'        => $meta,
                    'daily'       => $daily,
                    'source_kind' => $sourceKind,
                ];
            }
        }

        if ($plans === []) {
            return $this->emptyImportSyncResult();
        }

        $selectExisting = $pdo->prepare(
            "SELECT id, balance_sek, source, import_batch_id, note
             FROM account_balance_snapshots
             WHERE family_id = :fid AND account_id = :aid AND snapshot_date = :dt
             ORDER BY CASE WHEN source = 'MANUAL' THEN 0 ELSE 1 END ASC, id DESC"
        );
        $updateStmt = $pdo->prepare(
            "UPDATE account_balance_snapshots
             SET balance_sek = :bal,
                 source = 'IMPORT',
                 import_batch_id = :bid,
                 note = :note
             WHERE id = :id AND family_id = :fid"
        );
        $insertStmt = $pdo->prepare(
            "INSERT INTO account_balance_snapshots (
                family_id, account_id, snapshot_date, balance_sek, source, import_batch_id, note
             ) VALUES (
                :fid, :aid, :dt, :bal, 'IMPORT', :bid, :note
             )"
        );

        Database::transaction(function () use (
            $plans,
            $familyId,
            $batchId,
            $noteText,
            $selectExisting,
            $updateStmt,
            $insertStmt,
            &$inserted,
            &$updated,
            &$unchanged,
            &$skippedManual,
            &$updatedAccounts
        ): void {
            foreach ($plans as $plan) {
                $acctId = $plan['account_id'];
                $meta = $plan['meta'];
                $acctUpserted = 0;
                $latestDate = null;
                $latestBalance = null;

                foreach ($plan['daily'] as $snapDate => $entry) {
                    $balanceSek = self::normalizeZero($entry['balance_sek']);

                    $selectExisting->execute([
                        ':fid' => $familyId,
                        ':aid' => $acctId,
                        ':dt'  => $snapDate,
                    ]);
                    $existingRows = $selectExisting->fetchAll() ?: [];

                    $hasManual = false;
                    $existingNonManual = null;
                    foreach ($existingRows as $er) {
                        if (strtoupper((string) ($er['source'] ?? '')) === 'MANUAL') {
                            $hasManual = true;
                            break;
                        }
                        if ($existingNonManual === null) {
                            $existingNonManual = $er;
                        }
                    }

                    if ($hasManual) {
                        $skippedManual++;
                        continue;
                    }

                    if (is_array($existingNonManual)) {
                        $existingBal = self::normalizeDecimalSafe((string) ($existingNonManual['balance_sek'] ?? '0.00')) ?? '0.00';
                        if (DecimalMath::compare($existingBal, $balanceSek, 2) === 0) {
                            $unchanged++;
                            continue;
                        }
                        $updateStmt->execute([
                            ':bal'  => $balanceSek,
                            ':bid'  => $batchId,
                            ':note' => $noteText,
                            ':id'   => (int) $existingNonManual['id'],
                            ':fid'  => $familyId,
                        ]);
                        $updated++;
                        $acctUpserted++;
                        $latestDate = $snapDate;
                        $latestBalance = $balanceSek;
                    } else {
                        $insertStmt->execute([
                            ':fid'  => $familyId,
                            ':aid'  => $acctId,
                            ':dt'   => $snapDate,
                            ':bal'  => $balanceSek,
                            ':bid'  => $batchId,
                            ':note' => $noteText,
                        ]);
                        $inserted++;
                        $acctUpserted++;
                        $latestDate = $snapDate;
                        $latestBalance = $balanceSek;
                    }
                }

                if ($acctUpserted > 0 && $latestDate !== null && $latestBalance !== null) {
                    $updatedAccounts[] = [
                        'account_id'            => $acctId,
                        'account_display_name'  => (string) $meta['display_name'],
                        'account_number_masked' => $meta['account_number_masked'] !== null ? (string) $meta['account_number_masked'] : null,
                        'account_category'      => (string) $meta['account_category'],
                        'latest_snapshot_date'  => $latestDate,
                        'latest_balance_sek'    => $latestBalance,
                        'snapshots_upserted'    => $acctUpserted,
                        'source_kind'           => $plan['source_kind'],
                    ];
                }
            }
        });

        return [
            'balance_snapshots_upserted'       => $inserted + $updated,
            'balance_snapshots_inserted'       => $inserted,
            'balance_snapshots_updated'        => $updated,
            'balance_snapshots_unchanged'      => $unchanged,
            'balance_snapshots_skipped_manual' => $skippedManual,
            'updated_account_balances'         => $updatedAccounts,
        ];
    }

    /**
     * Retroaktiv idempotent synk från redan importerade `bank_transactions` där
     * `running_balance_sek IS NOT NULL`. Skriver aldrig över `MANUAL`-snapshots
     * eller explicita saldoimporter (icke-`BANK_IMPORT`).
     *
     * @return array<string, mixed>
     */
    public function syncFromExistingTransactions(int $familyId, ?int $accountId = null, bool $dryRun = false): array
    {
        $pdo = $this->db();
        if (
            !CorporateActionEngine::hasTable($pdo, 'account_balance_snapshots')
            || !CorporateActionEngine::hasTable($pdo, 'bank_transactions')
        ) {
            return [
                'family_id'                  => $familyId,
                'dry_run'                    => $dryRun,
                'accounts_scanned'           => 0,
                'transactions_scanned'       => 0,
                'dates_evaluated'            => 0,
                'balance_snapshots_inserted' => 0,
                'balance_snapshots_updated'  => 0,
                'balance_snapshots_upserted' => 0,
                'balance_snapshots_skipped'  => 0,
                'updated_account_balances'   => [],
            ];
        }

        $sql = "SELECT bt.id, bt.account_id, bt.import_batch_id, bt.booking_date,
                       bt.amount_sek, bt.running_balance_sek, bt.intra_day_seq,
                       a.account_category, a.display_name, a.account_number_masked
                FROM bank_transactions bt
                INNER JOIN accounts a ON a.id = bt.account_id AND a.family_id = bt.family_id
                WHERE bt.family_id = :fid
                  AND bt.running_balance_sek IS NOT NULL
                  AND bt.review_status <> 'QUARANTINE'";
        $params = [':fid' => $familyId];
        if ($accountId !== null && $accountId > 0) {
            $sql .= ' AND bt.account_id = :aid';
            $params[':aid'] = $accountId;
        }
        $sql .= ' ORDER BY bt.account_id ASC, COALESCE(bt.import_batch_id, 0) ASC, bt.id ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $allRows = $stmt->fetchAll() ?: [];

        if ($allRows === []) {
            return [
                'family_id'                  => $familyId,
                'dry_run'                    => $dryRun,
                'accounts_scanned'           => 0,
                'transactions_scanned'       => 0,
                'dates_evaluated'            => 0,
                'balance_snapshots_inserted' => 0,
                'balance_snapshots_updated'  => 0,
                'balance_snapshots_upserted' => 0,
                'balance_snapshots_skipped'  => 0,
                'updated_account_balances'   => [],
            ];
        }

        /** @var array<int, array<string, mixed>> $metaByAcct */
        $metaByAcct = [];
        /** @var array<int, array<int, list<array{booking_date: string, amount_sek: string, running_balance_sek: string, intra_day_seq: int}>>> $grouped */
        $grouped = [];

        foreach ($allRows as $r) {
            $aid = (int) $r['account_id'];
            $bidKey = $r['import_batch_id'] !== null ? (int) $r['import_batch_id'] : 0;
            $bDate = BankRowNormalizer::normalizeDate((string) $r['booking_date']);
            $amt = self::normalizeDecimalSafe((string) $r['amount_sek']);
            $bal = self::normalizeDecimalSafe((string) $r['running_balance_sek']);
            if ($bDate === null || $amt === null || $bal === null) {
                continue;
            }
            if (!isset($metaByAcct[$aid])) {
                $metaByAcct[$aid] = [
                    'account_category'      => (string) $r['account_category'],
                    'display_name'          => (string) $r['display_name'],
                    'account_number_masked' => $r['account_number_masked'] !== null ? (string) $r['account_number_masked'] : null,
                ];
            }
            $grouped[$aid][$bidKey][] = [
                'booking_date'        => $bDate,
                'amount_sek'          => $amt,
                'running_balance_sek' => $bal,
                'intra_day_seq'       => (int) ($r['intra_day_seq'] ?? 0),
            ];
        }

        $inserted = 0;
        $updated = 0;
        $skipped = 0;
        $datesEvaluated = 0;
        $updatedAccounts = [];
        $retroNote = 'BANK_IMPORT (retroaktiv synk)';

        $selectExisting = $pdo->prepare(
            "SELECT id, balance_sek, source, import_batch_id, note
             FROM account_balance_snapshots
             WHERE family_id = :fid AND account_id = :aid AND snapshot_date = :dt
             ORDER BY CASE WHEN source = 'MANUAL' THEN 0 ELSE 1 END ASC, id DESC"
        );
        $insertStmt = $pdo->prepare(
            "INSERT INTO account_balance_snapshots (
                family_id, account_id, snapshot_date, balance_sek, source, import_batch_id, note
             ) VALUES (
                :fid, :aid, :dt, :bal, 'IMPORT', :bid, :note
             )"
        );
        $updateStmt = $pdo->prepare(
            "UPDATE account_balance_snapshots
             SET balance_sek = :bal,
                 source = 'IMPORT',
                 import_batch_id = :bid,
                 note = :note
             WHERE id = :id AND family_id = :fid"
        );

        $runSync = function () use (
            $grouped,
            $metaByAcct,
            $familyId,
            $dryRun,
            $retroNote,
            $selectExisting,
            $insertStmt,
            $updateStmt,
            &$inserted,
            &$updated,
            &$skipped,
            &$datesEvaluated,
            &$updatedAccounts
        ): void {
            foreach ($grouped as $aid => $byBatch) {
                $meta = $metaByAcct[$aid];
                $category = strtoupper((string) $meta['account_category']);

                // Beräkna dagliga slutsaldon per batch (respekterar batch-intern filordning via id ASC)
                /** @var array<string, array{balance_sek: string, import_batch_id: ?int}> $mergedDaily */
                $mergedDaily = [];
                foreach ($byBatch as $bidKey => $batchRows) {
                    $batchIdOrNull = $bidKey > 0 ? $bidKey : null;
                    $batchDaily = self::resolveAccountDailyClosingBalances($batchRows, $category, $batchIdOrNull);
                    foreach ($batchDaily as $dt => $entry) {
                        $mergedDaily[$dt] = $entry;
                    }
                }
                ksort($mergedDaily);

                $acctUpserted = 0;
                $latestDate = null;
                $latestBalance = null;

                foreach ($mergedDaily as $snapDate => $entry) {
                    $datesEvaluated++;
                    $balanceSek = self::normalizeZero($entry['balance_sek']);
                    $chosenBatchId = $entry['import_batch_id'];

                    $selectExisting->execute([
                        ':fid' => $familyId,
                        ':aid' => $aid,
                        ':dt'  => $snapDate,
                    ]);
                    $existingRows = $selectExisting->fetchAll() ?: [];

                    $hasManual = false;
                    $existingNonManual = null;
                    foreach ($existingRows as $er) {
                        if (strtoupper((string) ($er['source'] ?? '')) === 'MANUAL') {
                            $hasManual = true;
                            break;
                        }
                        if ($existingNonManual === null) {
                            $existingNonManual = $er;
                        }
                    }

                    if ($hasManual) {
                        $skipped++;
                        continue;
                    }

                    if (is_array($existingNonManual)) {
                        $existingBal = self::normalizeDecimalSafe((string) ($existingNonManual['balance_sek'] ?? '0.00')) ?? '0.00';
                        $existingNote = (string) ($existingNonManual['note'] ?? '');
                        if (
                            !str_starts_with($existingNote, 'BANK_IMPORT')
                            || DecimalMath::compare($existingBal, $balanceSek, 2) === 0
                        ) {
                            $skipped++;
                            continue;
                        }

                        if (!$dryRun) {
                            $updateStmt->execute([
                                ':bal'  => $balanceSek,
                                ':bid'  => $chosenBatchId,
                                ':note' => $retroNote,
                                ':id'   => (int) $existingNonManual['id'],
                                ':fid'  => $familyId,
                            ]);
                        }
                        $updated++;
                        $acctUpserted++;
                        $latestDate = $snapDate;
                        $latestBalance = $balanceSek;
                    } else {
                        if (!$dryRun) {
                            $insertStmt->execute([
                                ':fid'  => $familyId,
                                ':aid'  => $aid,
                                ':dt'   => $snapDate,
                                ':bal'  => $balanceSek,
                                ':bid'  => $chosenBatchId,
                                ':note' => $retroNote,
                            ]);
                        }
                        $inserted++;
                        $acctUpserted++;
                        $latestDate = $snapDate;
                        $latestBalance = $balanceSek;
                    }
                }

                if ($acctUpserted > 0 && $latestDate !== null && $latestBalance !== null) {
                    $updatedAccounts[] = [
                        'account_id'            => $aid,
                        'account_display_name'  => (string) $meta['display_name'],
                        'account_number_masked' => $meta['account_number_masked'],
                        'account_category'      => (string) $meta['account_category'],
                        'latest_snapshot_date'  => $latestDate,
                        'latest_balance_sek'    => $latestBalance,
                        'snapshots_upserted'    => $acctUpserted,
                        'source_kind'           => 'ROW_RUNNING_BALANCE',
                    ];
                }
            }
        };

        if ($dryRun) {
            $runSync();
        } else {
            Database::transaction($runSync);
        }

        return [
            'family_id'                  => $familyId,
            'dry_run'                    => $dryRun,
            'accounts_scanned'           => count($grouped),
            'transactions_scanned'       => count($allRows),
            'dates_evaluated'            => $datesEvaluated,
            'balance_snapshots_inserted' => $inserted,
            'balance_snapshots_updated'  => $updated,
            'balance_snapshots_upserted' => $inserted + $updated,
            'balance_snapshots_skipped'  => $skipped,
            'updated_account_balances'   => $updatedAccounts,
        ];
    }

    /**
     * Härleder dagens kronologiskt sista saldo per `booking_date` deterministiskt med `DecimalMath`.
     *
     * @param list<array{booking_date: string, amount_sek: string, running_balance_sek: ?string, intra_day_seq: int}> $accountRowsWithBal
     * @return array<string, array{balance_sek: string, import_batch_id: ?int}>
     */
    public static function resolveAccountDailyClosingBalances(
        array $accountRowsWithBal,
        string $accountCategory,
        ?int $importBatchId = null
    ): array {
        $rows = array_values(array_filter(
            $accountRowsWithBal,
            static fn (array $r): bool => $r['running_balance_sek'] !== null
        ));
        $count = count($rows);
        if ($count === 0) {
            return [];
        }

        // Avgör teckenkonvention för CREDIT_CARD (skuld ska vara negativ i account_balance_snapshots)
        $negateBalances = false;
        $isCreditCard = strtoupper($accountCategory) === 'CREDIT_CARD';

        [$newestNormal, $oldestNormal] = self::countOrderTransitions($rows, false);
        $maxNormal = max($newestNormal, $oldestNormal);

        if ($isCreditCard) {
            [$newestNeg, $oldestNeg] = self::countOrderTransitions($rows, true);
            $maxNeg = max($newestNeg, $oldestNeg);

            if ($maxNeg > $maxNormal) {
                $negateBalances = true;
            } elseif ($maxNormal > $maxNeg) {
                $negateBalances = false;
            } else {
                // Inga verifierbara övergångar (t.ex. 1 rad): positivt kreditkortssaldo tolkas som skuld
                $negateBalances = false;
                $applyPerRowPositiveNegate = true;
            }
        }

        $applyPerRowPositiveNegate = $applyPerRowPositiveNegate ?? false;

        $effectiveRows = [];
        foreach ($rows as $r) {
            $bal = (string) $r['running_balance_sek'];
            if ($negateBalances) {
                $bal = DecimalMath::negate($bal, 2);
            } elseif ($applyPerRowPositiveNegate && DecimalMath::compare($bal, '0.00', 2) > 0) {
                $bal = DecimalMath::negate($bal, 2);
            }
            $effectiveRows[] = [
                'booking_date'  => $r['booking_date'],
                'amount_sek'    => $r['amount_sek'],
                'eff_balance'   => self::normalizeZero($bal),
                'intra_day_seq' => $r['intra_day_seq'],
            ];
        }

        // Bestäm filnivå-ordning (nyast först vs. äldst först)
        $fileNewest = 0;
        $fileOldest = 0;
        $descDatePairs = 0;
        $ascDatePairs = 0;
        for ($i = 0; $i < $count - 1; $i++) {
            $curr = $effectiveRows[$i];
            $next = $effectiveRows[$i + 1];
            if (DecimalMath::compare($curr['eff_balance'], DecimalMath::add($next['eff_balance'], $curr['amount_sek'], 2), 2) === 0) {
                $fileNewest++;
            }
            if (DecimalMath::compare($next['eff_balance'], DecimalMath::add($curr['eff_balance'], $next['amount_sek'], 2), 2) === 0) {
                $fileOldest++;
            }
            if ($curr['booking_date'] > $next['booking_date']) {
                $descDatePairs++;
            } elseif ($curr['booking_date'] < $next['booking_date']) {
                $ascDatePairs++;
            }
        }

        $fileOrder = null;
        if ($fileNewest > $fileOldest) {
            $fileOrder = 'NEWEST_FIRST';
        } elseif ($fileOldest > $fileNewest) {
            $fileOrder = 'OLDEST_FIRST';
        } elseif ($descDatePairs > $ascDatePairs) {
            $fileOrder = 'NEWEST_FIRST';
        } elseif ($ascDatePairs > $descDatePairs) {
            $fileOrder = 'OLDEST_FIRST';
        }

        // Gruppera per booking_date med bevarad filordning inom dagen
        /** @var array<string, list<array{booking_date: string, amount_sek: string, eff_balance: string, intra_day_seq: int}>> $byDate */
        $byDate = [];
        foreach ($effectiveRows as $er) {
            $byDate[$er['booking_date']][] = $er;
        }
        ksort($byDate);

        $daily = [];
        foreach ($byDate as $date => $dayRows) {
            $dCount = count($dayRows);
            if ($dCount === 1) {
                $chosen = $dayRows[0];
            } else {
                $dayNewest = 0;
                $dayOldest = 0;
                for ($j = 0; $j < $dCount - 1; $j++) {
                    $a = $dayRows[$j];
                    $b = $dayRows[$j + 1];
                    if (DecimalMath::compare($a['eff_balance'], DecimalMath::add($b['eff_balance'], $a['amount_sek'], 2), 2) === 0) {
                        $dayNewest++;
                    }
                    if (DecimalMath::compare($b['eff_balance'], DecimalMath::add($a['eff_balance'], $b['amount_sek'], 2), 2) === 0) {
                        $dayOldest++;
                    }
                }

                if ($dayNewest > $dayOldest) {
                    $chosen = $dayRows[0];
                } elseif ($dayOldest > $dayNewest) {
                    $chosen = $dayRows[$dCount - 1];
                } elseif ($fileOrder === 'NEWEST_FIRST') {
                    $chosen = $dayRows[0];
                } elseif ($fileOrder === 'OLDEST_FIRST') {
                    $chosen = $dayRows[$dCount - 1];
                } else {
                    // Fallback: högsta intra_day_seq, vid lika välj sista raden i gruppen
                    $bestIdx = $dCount - 1;
                    $bestSeq = $dayRows[$bestIdx]['intra_day_seq'];
                    for ($j = $dCount - 2; $j >= 0; $j--) {
                        if ($dayRows[$j]['intra_day_seq'] > $bestSeq) {
                            $bestSeq = $dayRows[$j]['intra_day_seq'];
                            $bestIdx = $j;
                        }
                    }
                    $chosen = $dayRows[$bestIdx];
                }
            }

            $daily[$date] = [
                'balance_sek'     => self::normalizeZero($chosen['eff_balance']),
                'import_batch_id' => $importBatchId,
            ];
        }

        return $daily;
    }

    /**
     * @param list<array{booking_date: string, amount_sek: string, running_balance_sek: ?string, intra_day_seq: int}> $rows
     * @return array{0: int, 1: int} [newestMatches, oldestMatches]
     */
    private static function countOrderTransitions(array $rows, bool $negateBalance): array
    {
        $newest = 0;
        $oldest = 0;
        $count = count($rows);
        for ($i = 0; $i < $count - 1; $i++) {
            $bCurr = (string) $rows[$i]['running_balance_sek'];
            $bNext = (string) $rows[$i + 1]['running_balance_sek'];
            if ($negateBalance) {
                $bCurr = DecimalMath::negate($bCurr, 2);
                $bNext = DecimalMath::negate($bNext, 2);
            }
            $aCurr = $rows[$i]['amount_sek'];
            $aNext = $rows[$i + 1]['amount_sek'];

            if (DecimalMath::compare($bCurr, DecimalMath::add($bNext, $aCurr, 2), 2) === 0) {
                $newest++;
            }
            if (DecimalMath::compare($bNext, DecimalMath::add($bCurr, $aNext, 2), 2) === 0) {
                $oldest++;
            }
        }
        return [$newest, $oldest];
    }

    /**
     * @param list<int> $accountIds
     * @return array<int, array<string, mixed>>
     */
    private function loadAccountMetaMap(PDO $pdo, int $familyId, array $accountIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $accountIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($cleanIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, account_category, display_name, account_number_masked
             FROM accounts
             WHERE family_id = ? AND id IN ({$ph})"
        );
        $stmt->execute(array_merge([$familyId], $cleanIds));
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyImportSyncResult(): array
    {
        return [
            'balance_snapshots_upserted'       => 0,
            'balance_snapshots_inserted'       => 0,
            'balance_snapshots_updated'        => 0,
            'balance_snapshots_unchanged'      => 0,
            'balance_snapshots_skipped_manual' => 0,
            'updated_account_balances'         => [],
        ];
    }

    private static function normalizeDecimalSafe(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $norm = BankRowNormalizer::normalizeAmount($trimmed);
        if ($norm !== null) {
            return self::normalizeZero($norm);
        }
        try {
            return self::normalizeZero(DecimalMath::normalize($trimmed, 2));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private static function normalizeZero(string $val): string
    {
        return DecimalMath::compare($val, '0.00', 2) === 0 ? '0.00' : $val;
    }
}
