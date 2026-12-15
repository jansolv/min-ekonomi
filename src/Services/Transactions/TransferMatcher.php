<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Transactions;

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use PDO;

/**
 * Automatisk och manuell matchning av interna överföringar och kreditkortsbetalningar
 * mellan familjens egna konton (FR-5.1 Steg 1).
 */
final class TransferMatcher
{
    private const TRANSFER_KEYWORDS = [
        'överföring',
        'overforing',
        'intern',
        'allkonto',
        'sparkonto',
        'kreditkort',
        'kortfaktura',
        'betalning kort',
        'till konto',
        'från konto',
        'fran konto',
        'avanza',
        'autogiro',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Matchar obundna transaktioner i familjen inom ±3 bankdagar med exakt motsatt belopp.
     *
     * @param list<int>|null $focusTransactionIds Om angiven begränsas sökningen till par där minst en transaktion ingår i listan
     * @return array{linked_pairs: int, links: list<array<string, mixed>>}
     */
    public function matchForFamily(TenantContext $ctx, ?array $focusTransactionIds = null): array
    {
        $familyId = $ctx->requireFamilyId();
        $internalCategoryId = $this->findInternalTransferCategoryId($familyId);

        // Hämta aktiva kandidater som ännu inte är länkade eller splittade
        $stmt = $this->pdo->prepare(
            "SELECT bt.id, bt.account_id, bt.booking_date, bt.description_clean, bt.amount_sek,
                    a.account_category
             FROM bank_transactions bt
             INNER JOIN accounts a ON a.id = bt.account_id AND a.family_id = bt.family_id
             WHERE bt.family_id = :fid
               AND bt.is_internal_transfer = 0
               AND bt.is_split = 0
               AND bt.review_status <> 'QUARANTINE'
               AND NOT EXISTS (
                   SELECT 1 FROM transfer_links tl
                   WHERE tl.family_id = bt.family_id
                     AND (tl.from_transaction_id = bt.id OR tl.to_transaction_id = bt.id)
               )
             ORDER BY bt.booking_date ASC, bt.id ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        $candidates = $stmt->fetchAll();

        if (count($candidates) < 2) {
            return ['linked_pairs' => 0, 'links' => []];
        }

        $focusMap = $focusTransactionIds !== null ? array_flip($focusTransactionIds) : null;

        // Dela upp i utgående (< 0) och ingående (> 0) grupperade på absolutbelopp
        $outgoingByAbs = [];
        $incomingByAbs = [];

        foreach ($candidates as $row) {
            $amt = DecimalMath::normalize((string) $row['amount_sek'], 2);
            $cmp = DecimalMath::compare($amt, '0', 2);
            if ($cmp === 0) {
                continue;
            }
            $absAmt = DecimalMath::abs($amt, 2);
            if ($cmp < 0) {
                $outgoingByAbs[$absAmt][] = $row;
            } else {
                $incomingByAbs[$absAmt][] = $row;
            }
        }

        $usedIds = [];
        $linkedPairs = [];

        $insertLink = $this->pdo->prepare(
            "INSERT INTO transfer_links (family_id, from_transaction_id, to_transaction_id, match_method, confidence_pct, created_by_user_id)
             VALUES (:fid, :from_id, :to_id, 'AUTO', :conf, :uid)"
        );
        $updateTx = $this->pdo->prepare(
            "UPDATE bank_transactions
             SET is_internal_transfer = 1,
                 categorization_source = 'TRANSFER',
                 review_status = 'APPROVED',
                 category_id = COALESCE(:cat_id, category_id)
             WHERE id = :id AND family_id = :fid"
        );

        Database::transaction(function () use (
            $outgoingByAbs,
            $incomingByAbs,
            $focusMap,
            &$usedIds,
            &$linkedPairs,
            $insertLink,
            $updateTx,
            $familyId,
            $ctx,
            $internalCategoryId
        ): void {
            foreach ($outgoingByAbs as $absAmt => $outList) {
                if (!isset($incomingByAbs[$absAmt])) {
                    continue;
                }
                $inList = $incomingByAbs[$absAmt];

                foreach ($outList as $outTx) {
                    $outId = (int) $outTx['id'];
                    if (isset($usedIds[$outId])) {
                        continue;
                    }

                    $bestMatch = null;
                    $bestScore = -1;

                    foreach ($inList as $inTx) {
                        $inId = (int) $inTx['id'];
                        if (isset($usedIds[$inId])) {
                            continue;
                        }
                        if ((int) $outTx['account_id'] === (int) $inTx['account_id']) {
                            continue;
                        }

                        if ($focusMap !== null && !isset($focusMap[$outId]) && !isset($focusMap[$inId])) {
                            continue;
                        }

                        $bizDays = self::businessDaysBetween((string) $outTx['booking_date'], (string) $inTx['booking_date']);
                        if ($bizDays > 3) {
                            continue;
                        }

                        // Poängsätt kandidat (0 dagars avstånd + överföringsmönster/kreditkort ger högst poäng)
                        $score = (3 - $bizDays) * 20 + 60;
                        if ($this->hasTransferPattern((string) $outTx['description_clean'])
                            || $this->hasTransferPattern((string) $inTx['description_clean'])) {
                            $score += 20;
                        }
                        if ((string) $inTx['account_category'] === 'CREDIT_CARD'
                            || (string) $outTx['account_category'] === 'CREDIT_CARD') {
                            $score += 10;
                        }

                        if ($score > $bestScore) {
                            $bestScore = $score;
                            $bestMatch = $inTx;
                        }
                    }

                    if ($bestMatch !== null) {
                        $inId = (int) $bestMatch['id'];
                        $confidence = min(100, max(75, $bestScore));

                        $insertLink->execute([
                            ':fid'     => $familyId,
                            ':from_id' => $outId,
                            ':to_id'   => $inId,
                            ':conf'    => $confidence,
                            ':uid'     => $ctx->userId,
                        ]);

                        $updateTx->execute([
                            ':cat_id' => $internalCategoryId,
                            ':id'     => $outId,
                            ':fid'    => $familyId,
                        ]);
                        $updateTx->execute([
                            ':cat_id' => $internalCategoryId,
                            ':id'     => $inId,
                            ':fid'    => $familyId,
                        ]);

                        $usedIds[$outId] = true;
                        $usedIds[$inId] = true;
                        $linkedPairs[] = [
                            'from_transaction_id' => $outId,
                            'to_transaction_id'   => $inId,
                            'amount_sek'          => $absAmt,
                            'confidence_pct'      => $confidence,
                        ];
                    }
                }
            }
        });

        if ($linkedPairs !== []) {
            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                'TRANSFERS_AUTO_LINKED',
                'transfer_link',
                null,
                ['linked_pairs' => count($linkedPairs)]
            );
        }

        return [
            'linked_pairs' => count($linkedPairs),
            'links'        => $linkedPairs,
        ];
    }

    /**
     * Beräknar antal bankdagar (mån–fre) mellan två ISO-datum.
     */
    public static function businessDaysBetween(string $dateA, string $dateB): int
    {
        $tsA = strtotime($dateA);
        $tsB = strtotime($dateB);
        if ($tsA === false || $tsB === false) {
            return 999;
        }
        if ($tsA === $tsB) {
            return 0;
        }
        if ($tsA > $tsB) {
            [$tsA, $tsB] = [$tsB, $tsA];
        }

        $days = 0;
        $cursor = $tsA;
        while ($cursor < $tsB) {
            $cursor = strtotime('+1 day', $cursor);
            if ($cursor === false) {
                break;
            }
            $dow = (int) date('N', $cursor); // 1=mån .. 7=sön
            if ($dow <= 5) {
                $days++;
            }
        }

        return $days;
    }

    private function hasTransferPattern(string $description): bool
    {
        $lower = mb_strtolower($description, 'UTF-8');
        foreach (self::TRANSFER_KEYWORDS as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }
        return false;
    }

    private function findInternalTransferCategoryId(int $familyId): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT c.id
             FROM categories c
             INNER JOIN category_groups g ON g.id = c.category_group_id AND g.family_id = c.family_id
             WHERE c.family_id = :fid AND g.flow_type = 'INTERNAL_TRANSFER' AND c.is_active = 1
             ORDER BY c.sort_order ASC, c.id ASC
             LIMIT 1"
        );
        $stmt->execute([':fid' => $familyId]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (int) $val : null;
    }
}
