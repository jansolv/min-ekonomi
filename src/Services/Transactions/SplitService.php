<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Transactions;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use PDO;
use RuntimeException;

/**
 * Hanterar splittade transaktioner i transaction_splits med strikt bcmath-validering (FR-5.3).
 */
final class SplitService
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Skapar eller ersätter splittar för en banktransaktion.
     * Validerar med DecimalMath (bcmath) att delbeloppens summa exakt == bank_transactions.amount_sek.
     *
     * @param list<array{
     *   category_id: int,
     *   amount_sek: string|int|float,
     *   note?: ?string,
     *   is_extraordinary?: bool|int,
     *   extraordinary_note?: ?string
     * }> $splits
     * @return array<string, mixed>
     */
    public function saveSplits(TenantContext $ctx, int $transactionId, array $splits): array
    {
        $familyId = $ctx->requireFamilyId();

        if (count($splits) < 2) {
            throw new InvalidArgumentException('En splittad transaktion måste bestå av minst 2 delrader.');
        }

        $txStmt = $this->pdo->prepare(
            'SELECT id, account_id, amount_sek, is_internal_transfer
             FROM bank_transactions
             WHERE id = :id AND family_id = :fid
             LIMIT 1'
        );
        $txStmt->execute([':id' => $transactionId, ':fid' => $familyId]);
        $txRow = $txStmt->fetch();
        if (!is_array($txRow)) {
            throw new RuntimeException('Transaktionen hittades inte i din familj.');
        }
        $visibility = new AccountVisibilityService($this->pdo);
        $txAccId = (int) ($txRow['account_id'] ?? 0);
        if (!$visibility->canViewAccount($familyId, $ctx->userId, $txAccId)
            || !$visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $txAccId)) {
            throw new RuntimeException('Åtkomst nekad till denna transaktion.', 403);
        }
        if ((int) $txRow['is_internal_transfer'] === 1) {
            throw new InvalidArgumentException('Interna överföringar kan inte splittas.');
        }

        $expectedTotal = DecimalMath::normalize((string) $txRow['amount_sek'], 2);

        // Validera att alla category_id tillhör familjen och är aktiva
        $catStmt = $this->pdo->prepare('SELECT id, is_active FROM categories WHERE family_id = :fid');
        $catStmt->execute([':fid' => $familyId]);
        $validCats = [];
        foreach ($catStmt->fetchAll() as $c) {
            $validCats[(int) $c['id']] = (int) ($c['is_active'] ?? 1) === 1;
        }

        $normalizedSplits = [];
        $runningSum = '0.00';

        foreach ($splits as $idx => $s) {
            $catId = (int) ($s['category_id'] ?? 0);
            if (!array_key_exists($catId, $validCats)) {
                throw new InvalidArgumentException(sprintf('Ogiltig kategori på delrad %d.', $idx + 1));
            }
            if ($validCats[$catId] !== true) {
                throw new InvalidArgumentException(sprintf('Delrad %d använder en inaktiv kategori. Välj en aktiv kategori.', $idx + 1));
            }

            $amt = DecimalMath::normalize($s['amount_sek'] ?? '0', 2);
            if (DecimalMath::isZero($amt, 2)) {
                throw new InvalidArgumentException(sprintf('Delbelopp på rad %d kan inte vara 0,00 kr.', $idx + 1));
            }

            $runningSum = DecimalMath::add($runningSum, $amt, 2);
            $note = isset($s['note']) && trim((string) $s['note']) !== ''
                ? mb_substr(trim((string) $s['note']), 0, 255)
                : null;
            $isExtra = !empty($s['is_extraordinary']) ? 1 : 0;
            $extraNote = ($isExtra === 1 && isset($s['extraordinary_note']) && trim((string) $s['extraordinary_note']) !== '')
                ? mb_substr(trim((string) $s['extraordinary_note']), 0, 255)
                : null;

            $normalizedSplits[] = [
                'category_id'        => $catId,
                'amount_sek'         => $amt,
                'note'               => $note,
                'is_extraordinary'   => $isExtra,
                'extraordinary_note' => $extraNote,
            ];
        }

        $diff = DecimalMath::sub($expectedTotal, $runningSum, 2);
        if (!DecimalMath::isZero($diff, 2)) {
            throw new InvalidArgumentException(sprintf(
                'Summan av delraderna (%s kr) matchar inte transaktionens belopp (%s kr). Differens: %s kr.',
                $runningSum,
                $expectedTotal,
                $diff
            ));
        }

        Database::transaction(function (PDO $db) use ($familyId, $transactionId, $normalizedSplits): void {
            $db->prepare(
                'DELETE FROM transaction_splits WHERE family_id = :fid AND bank_transaction_id = :tx_id'
            )->execute([':fid' => $familyId, ':tx_id' => $transactionId]);

            $ins = $db->prepare(
                'INSERT INTO transaction_splits (
                    family_id, bank_transaction_id, category_id, amount_sek,
                    is_extraordinary, extraordinary_note, note
                 ) VALUES (
                    :fid, :tx_id, :cid, :amt, :extra, :enote, :note
                 )'
            );
            foreach ($normalizedSplits as $item) {
                $ins->execute([
                    ':fid'   => $familyId,
                    ':tx_id' => $transactionId,
                    ':cid'   => $item['category_id'],
                    ':amt'   => $item['amount_sek'],
                    ':extra' => $item['is_extraordinary'],
                    ':enote' => $item['extraordinary_note'],
                    ':note'  => $item['note'],
                ]);
            }

            $db->prepare(
                "UPDATE bank_transactions
                 SET category_id = NULL,
                     is_split = 1,
                     categorization_source = 'MANUAL',
                     review_status = 'APPROVED'
                 WHERE id = :id AND family_id = :fid"
            )->execute([':id' => $transactionId, ':fid' => $familyId]);
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'TRANSACTION_SPLITS_SAVED',
            'bank_transaction',
            (string) $transactionId,
            ['split_count' => count($normalizedSplits), 'total_sek' => $expectedTotal]
        );

        return [
            'bank_transaction_id' => $transactionId,
            'split_count'         => count($normalizedSplits),
            'total_sek'           => $expectedTotal,
            'splits'              => $this->getSplitsForTransaction($familyId, $transactionId),
        ];
    }

    /**
     * Tar bort alla splittar för en transaktion och återställer valfri kategori på huvudraden.
     *
     * @return array<string, mixed>
     */
    public function removeSplits(TenantContext $ctx, int $transactionId, ?int $restoreCategoryId = null): array
    {
        $familyId = $ctx->requireFamilyId();

        $txStmt = $this->pdo->prepare(
            'SELECT id, account_id FROM bank_transactions WHERE id = :id AND family_id = :fid LIMIT 1'
        );
        $txStmt->execute([':id' => $transactionId, ':fid' => $familyId]);
        $txRow = $txStmt->fetch();
        if (!is_array($txRow)) {
            throw new RuntimeException('Transaktionen hittades inte i din familj.');
        }
        $visibility = new AccountVisibilityService($this->pdo);
        $txAccId = (int) ($txRow['account_id'] ?? 0);
        if (!$visibility->canViewAccount($familyId, $ctx->userId, $txAccId)
            || !$visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $txAccId)) {
            throw new RuntimeException('Åtkomst nekad till denna transaktion.', 403);
        }

        if ($restoreCategoryId !== null) {
            $catStmt = $this->pdo->prepare('SELECT id, is_active FROM categories WHERE id = :cid AND family_id = :fid LIMIT 1');
            $catStmt->execute([':cid' => $restoreCategoryId, ':fid' => $familyId]);
            $catRow = $catStmt->fetch();
            if (!is_array($catRow)) {
                throw new InvalidArgumentException('Ogiltig kategori att återställa.');
            }
            if ((int) ($catRow['is_active'] ?? 1) !== 1) {
                throw new InvalidArgumentException('Kan inte återställa till en inaktiv kategori. Välj en aktiv kategori.');
            }
        }

        Database::transaction(function (PDO $db) use ($familyId, $transactionId, $restoreCategoryId): void {
            $db->prepare(
                'DELETE FROM transaction_splits WHERE family_id = :fid AND bank_transaction_id = :tx_id'
            )->execute([':fid' => $familyId, ':tx_id' => $transactionId]);

            $db->prepare(
                "UPDATE bank_transactions
                 SET is_split = 0,
                     category_id = :cid,
                     categorization_source = :src,
                     review_status = :rev
                 WHERE id = :id AND family_id = :fid"
            )->execute([
                ':cid' => $restoreCategoryId,
                ':src' => $restoreCategoryId !== null ? 'MANUAL' : 'UNASSIGNED',
                ':rev' => $restoreCategoryId !== null ? 'APPROVED' : 'NEEDS_REVIEW',
                ':id'  => $transactionId,
                ':fid' => $familyId,
            ]);
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'TRANSACTION_SPLITS_REMOVED',
            'bank_transaction',
            (string) $transactionId,
            ['restored_category_id' => $restoreCategoryId]
        );

        return [
            'bank_transaction_id' => $transactionId,
            'is_split'            => false,
            'category_id'         => $restoreCategoryId,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getSplitsForTransaction(int $familyId, int $transactionId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ts.id, ts.bank_transaction_id, ts.category_id, ts.amount_sek,
                    ts.is_extraordinary, ts.extraordinary_note, ts.note,
                    c.name AS category_name, g.name AS group_name, g.flow_type
             FROM transaction_splits ts
             INNER JOIN categories c ON c.id = ts.category_id AND c.family_id = ts.family_id
             INNER JOIN category_groups g ON g.id = c.category_group_id AND g.family_id = ts.family_id
             WHERE ts.family_id = :fid AND ts.bank_transaction_id = :tx_id
             ORDER BY ts.id ASC'
        );
        $stmt->execute([':fid' => $familyId, ':tx_id' => $transactionId]);

        return array_map(static fn (array $r): array => [
            'id'                 => (int) $r['id'],
            'category_id'        => (int) $r['category_id'],
            'category_name'      => (string) $r['category_name'],
            'group_name'         => (string) $r['group_name'],
            'flow_type'          => (string) $r['flow_type'],
            'amount_sek'         => DecimalMath::normalize((string) $r['amount_sek'], 2),
            'is_extraordinary'   => (int) $r['is_extraordinary'] === 1,
            'extraordinary_note' => $r['extraordinary_note'] !== null ? (string) $r['extraordinary_note'] : null,
            'note'               => $r['note'] !== null ? (string) $r['note'] : null,
        ], $stmt->fetchAll());
    }
}
