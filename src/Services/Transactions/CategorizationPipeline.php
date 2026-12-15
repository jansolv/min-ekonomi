<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Transactions;

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use PDO;

/**
 * 4-stegs Hybrid Kategoriseringspipeline (FR-5.1):
 *   Steg 1: Statiska textregler (0 AI-tokens)
 *   Steg 2: Kontextuella regler med account_id / min_amount / max_amount / month_mask (0 AI-tokens)
 *   Steg 3: Batchad AI-kategorisering via MindStudioClient (max 30 st/batch, PiiScrubber + AiUsageLogger)
 *   Steg 4: Human-in-the-loop i granskningskön (hanteras av TransactionService & /api/transactions/review.php)
 */
final class CategorizationPipeline
{
    public const AI_AUTO_CONFIDENCE_THRESHOLD = 85;

    private PDO $pdo;
    private ?MindStudioClient $aiClient;

    public function __construct(?PDO $pdo = null, ?MindStudioClient $aiClient = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->aiClient = $aiClient;
    }

    /**
     * Kör kategoriseringspipelinen för angivna transaktions-ID:n (eller alla UNASSIGNED i familjen).
     *
     * @param list<int>|null $transactionIds
     * @return array<string, mixed>
     */
    public function runForTransactions(
        TenantContext $ctx,
        ?array $transactionIds = null,
        bool $useAi = true
    ): array {
        $familyId = $ctx->requireFamilyId();

        $transactions = $this->loadCandidateTransactions($familyId, $transactionIds);
        if ($transactions === []) {
            return [
                'processed'        => 0,
                'static_matched'   => 0,
                'context_matched'  => 0,
                'ai_auto'          => 0,
                'ai_pending'       => 0,
                'unassigned'       => 0,
                'ai_skipped'       => false,
            ];
        }

        $rules = $this->loadActiveRules($familyId);
        $staticRules = [];
        $contextualRules = [];
        $alwaysReviewPatterns = [];

        foreach ($rules as $rule) {
            if ((int) $rule['always_review'] === 1) {
                $alwaysReviewPatterns[] = $rule;
            }
            if ($this->isContextualRule($rule)) {
                $contextualRules[] = $rule;
            } else {
                $staticRules[] = $rule;
            }
        }

        $updateTx = $this->pdo->prepare(
            'UPDATE bank_transactions
             SET category_id = :cid,
                 categorization_source = :src,
                 review_status = :rev
             WHERE id = :id AND family_id = :fid'
        );
        $bumpHit = $this->pdo->prepare(
            'UPDATE categorization_rules SET hit_count = hit_count + 1 WHERE id = :id AND family_id = :fid'
        );

        $staticMatched = 0;
        $contextMatched = 0;
        $aiCandidates = [];
        $ambiguousStaticHits = [];

        foreach ($transactions as $tx) {
            $txId = (int) $tx['id'];

            // Steg 1: Statiska textregler
            $staticMatch = $this->findFirstMatchingRule($tx, $staticRules);
            if ($staticMatch !== null && (int) $staticMatch['always_review'] === 0) {
                $updateTx->execute([
                    ':cid' => (int) $staticMatch['target_category_id'],
                    ':src' => 'AUTO_RULE',
                    ':rev' => 'APPROVED',
                    ':id'  => $txId,
                    ':fid' => $familyId,
                ]);
                $bumpHit->execute([':id' => (int) $staticMatch['id'], ':fid' => $familyId]);
                $staticMatched++;
                continue;
            }

            // Steg 2: Kontextuella regler (account_id, min/max belopp, month_mask)
            $contextMatch = $this->findFirstMatchingRule($tx, $contextualRules);
            if ($contextMatch !== null) {
                $isAlwaysReview = (int) $contextMatch['always_review'] === 1;
                $updateTx->execute([
                    ':cid' => (int) $contextMatch['target_category_id'],
                    ':src' => $isAlwaysReview ? 'AI_PENDING' : 'AUTO_RULE',
                    ':rev' => $isAlwaysReview ? 'NEEDS_REVIEW' : 'APPROVED',
                    ':id'  => $txId,
                    ':fid' => $familyId,
                ]);
                $bumpHit->execute([':id' => (int) $contextMatch['id'], ':fid' => $familyId]);
                $contextMatched++;
                continue;
            }

            // Om en statisk regel med always_review = 1 matchade (t.ex. Ellevio/Fortum utan kontextregel),
            // markera som AI_PENDING / NEEDS_REVIEW med regelns kategori som förslag och skicka även till AI vid behov
            if ($staticMatch !== null) {
                $updateTx->execute([
                    ':cid' => (int) $staticMatch['target_category_id'],
                    ':src' => 'AI_PENDING',
                    ':rev' => 'NEEDS_REVIEW',
                    ':id'  => $txId,
                    ':fid' => $familyId,
                ]);
                $bumpHit->execute([':id' => (int) $staticMatch['id'], ':fid' => $familyId]);
                $ambiguousStaticHits[$txId] = $staticMatch;
                $staticMatched++;
                continue;
            }

            $aiCandidates[] = $tx;
        }

        // Steg 3: Batchad AI-kategorisering
        $aiAuto = 0;
        $aiPending = count($ambiguousStaticHits);
        $aiSkipped = false;

        if ($useAi && $aiCandidates !== []) {
            $client = $this->aiClient ?? new MindStudioClient($this->pdo);
            if (!$client->isConfigured()) {
                $aiSkipped = true;
            } else {
                $categories = $this->loadCategoriesForAi($familyId);
                $examples = $this->loadAnonymizedExamples($familyId);
                $batchSize = Config::isLoaded()
                    ? max(1, min(50, (int) Config::get('mindstudio.categorize_batch_size', 30)))
                    : 30;

                $validCatIds = [];
                foreach ($categories as $c) {
                    $validCatIds[(int) $c['id']] = true;
                }

                $insertSuggestion = $this->pdo->prepare(
                    'INSERT INTO ai_categorization_suggestions (
                        family_id, bank_transaction_id, suggested_category_id,
                        confidence_pct, reason, model_name, status, decided_by_user_id, decided_at
                     ) VALUES (
                        :fid, :tx_id, :cat_id,
                        :conf, :reason, :model, :status, :dec_uid, :dec_at
                     )'
                );

                $txById = [];
                foreach ($aiCandidates as $cand) {
                    $txById[(int) $cand['id']] = $cand;
                }

                foreach (array_chunk($aiCandidates, $batchSize) as $chunk) {
                    $aiRes = $client->categorizeBatch($ctx, $chunk, $categories, $examples);
                    $modelName = (string) ($aiRes['model_name'] ?? 'mindstudio');

                    foreach ($aiRes['suggestions'] as $sugg) {
                        $txId = (int) $sugg['bank_transaction_id'];
                        $catId = (int) $sugg['category_id'];
                        $conf = (int) $sugg['confidence_pct'];
                        $reason = (string) $sugg['reason'];

                        if (!isset($txById[$txId], $validCatIds[$catId])) {
                            continue;
                        }

                        $txRow = $txById[$txId];
                        $matchesAlwaysReview = $this->findFirstMatchingRule($txRow, $alwaysReviewPatterns) !== null;
                        $isAutoApproved = $conf >= self::AI_AUTO_CONFIDENCE_THRESHOLD && !$matchesAlwaysReview;

                        $insertSuggestion->execute([
                            ':fid'     => $familyId,
                            ':tx_id'   => $txId,
                            ':cat_id'  => $catId,
                            ':conf'    => $conf,
                            ':reason'  => $reason !== '' ? $reason : null,
                            ':model'   => $modelName,
                            ':status'  => $isAutoApproved ? 'ACCEPTED' : 'PENDING',
                            ':dec_uid' => $isAutoApproved ? $ctx->userId : null,
                            ':dec_at'  => $isAutoApproved ? date('Y-m-d H:i:s') : null,
                        ]);

                        $updateTx->execute([
                            ':cid' => $catId,
                            ':src' => $isAutoApproved ? 'AI_AUTO' : 'AI_PENDING',
                            ':rev' => $isAutoApproved ? 'APPROVED' : 'NEEDS_REVIEW',
                            ':id'  => $txId,
                            ':fid' => $familyId,
                        ]);

                        if ($isAutoApproved) {
                            $aiAuto++;
                        } else {
                            $aiPending++;
                        }
                    }
                }
            }
        }

        $unassigned = max(0, count($aiCandidates) - ($aiAuto + ($aiPending - count($ambiguousStaticHits))));

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORIZATION_PIPELINE_RUN',
            'bank_transaction',
            null,
            [
                'processed'       => count($transactions),
                'static_matched'  => $staticMatched,
                'context_matched' => $contextMatched,
                'ai_auto'         => $aiAuto,
                'ai_pending'      => $aiPending,
                'ai_skipped'      => $aiSkipped,
            ]
        );

        return [
            'processed'       => count($transactions),
            'static_matched'  => $staticMatched,
            'context_matched' => $contextMatched,
            'ai_auto'         => $aiAuto,
            'ai_pending'      => $aiPending,
            'unassigned'      => $unassigned,
            'ai_skipped'      => $aiSkipped,
        ];
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function isContextualRule(array $rule): bool
    {
        return $rule['account_id'] !== null
            || $rule['min_amount'] !== null
            || $rule['max_amount'] !== null
            || $rule['month_mask'] !== null;
    }

    /**
     * @param array<string, mixed> $tx
     * @param list<array<string, mixed>> $rules
     * @return array<string, mixed>|null
     */
    private function findFirstMatchingRule(array $tx, array $rules): ?array
    {
        $desc = (string) ($tx['description_clean'] ?? '');
        $txAccountId = (int) ($tx['account_id'] ?? 0);
        $txAmount = DecimalMath::normalize((string) ($tx['amount_sek'] ?? '0.00'), 2);
        $txAbsAmount = DecimalMath::abs($txAmount, 2);
        $txMonth = (int) substr((string) ($tx['booking_date'] ?? '2026-01-01'), 5, 2);

        foreach ($rules as $rule) {
            if (!$this->matchesPattern($desc, (string) $rule['match_type'], (string) $rule['pattern'])) {
                continue;
            }

            if ($rule['account_id'] !== null && (int) $rule['account_id'] !== $txAccountId) {
                continue;
            }

            if ($rule['month_mask'] !== null && $txMonth >= 1 && $txMonth <= 12) {
                $bit = 1 << ($txMonth - 1);
                if (((int) $rule['month_mask'] & $bit) === 0) {
                    continue;
                }
            }

            if ($rule['min_amount'] !== null) {
                $minAmt = DecimalMath::normalize((string) $rule['min_amount'], 2);
                $cmpSubject = DecimalMath::compare($minAmt, '0', 2) < 0 ? $txAmount : $txAbsAmount;
                if (DecimalMath::compare($cmpSubject, $minAmt, 2) < 0) {
                    continue;
                }
            }

            if ($rule['max_amount'] !== null) {
                $maxAmt = DecimalMath::normalize((string) $rule['max_amount'], 2);
                $cmpSubject = DecimalMath::compare($maxAmt, '0', 2) < 0 ? $txAmount : $txAbsAmount;
                if (DecimalMath::compare($cmpSubject, $maxAmt, 2) > 0) {
                    continue;
                }
            }

            return $rule;
        }

        return null;
    }

    private function matchesPattern(string $text, string $matchType, string $pattern): bool
    {
        $pattern = trim($pattern);
        if ($pattern === '') {
            return false;
        }

        $haystack = mb_strtolower($text, 'UTF-8');
        $needle = mb_strtolower($pattern, 'UTF-8');

        return match (strtoupper($matchType)) {
            'EXACT'       => $haystack === $needle,
            'STARTS_WITH' => str_starts_with($haystack, $needle),
            'REGEX'       => $this->safeRegexMatch($pattern, $text),
            default       => str_contains($haystack, $needle),
        };
    }

    private function safeRegexMatch(string $pattern, string $text): bool
    {
        $delimited = (str_starts_with($pattern, '/') && strlen($pattern) > 2)
            ? $pattern
            : ('/' . str_replace('/', '\\/', $pattern) . '/iu');

        $prev = set_error_handler(static fn (): bool => true);
        try {
            return preg_match($delimited, $text) === 1;
        } finally {
            if ($prev !== null) {
                set_error_handler($prev);
            } else {
                restore_error_handler();
            }
        }
    }

    /**
     * @param list<int>|null $transactionIds
     * @return list<array<string, mixed>>
     */
    private function loadCandidateTransactions(int $familyId, ?array $transactionIds): array
    {
        $sql = "SELECT bt.id, bt.account_id, bt.booking_date, bt.description_clean, bt.amount_sek,
                       a.display_name AS account_display_name
                FROM bank_transactions bt
                INNER JOIN accounts a ON a.id = bt.account_id AND a.family_id = bt.family_id
                WHERE bt.family_id = :fid
                  AND bt.is_internal_transfer = 0
                  AND bt.is_split = 0
                  AND bt.review_status <> 'QUARANTINE'
                  AND bt.categorization_source = 'UNASSIGNED'";
        $params = [':fid' => $familyId];

        if ($transactionIds !== null) {
            if ($transactionIds === []) {
                return [];
            }
            $ids = array_values(array_unique(array_map('intval', $transactionIds)));
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $sql = "SELECT bt.id, bt.account_id, bt.booking_date, bt.description_clean, bt.amount_sek,
                           a.display_name AS account_display_name
                    FROM bank_transactions bt
                    INNER JOIN accounts a ON a.id = bt.account_id AND a.family_id = bt.family_id
                    WHERE bt.family_id = ?
                      AND bt.is_internal_transfer = 0
                      AND bt.is_split = 0
                      AND bt.review_status <> 'QUARANTINE'
                      AND bt.categorization_source = 'UNASSIGNED'
                      AND bt.id IN ({$ph})
                    ORDER BY bt.booking_date ASC, bt.id ASC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge([$familyId], $ids));
            return $stmt->fetchAll();
        }

        $sql .= ' ORDER BY bt.booking_date ASC, bt.id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadActiveRules(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, priority, match_type, pattern, account_id, min_amount, max_amount,
                    month_mask, target_category_id, always_review
             FROM categorization_rules
             WHERE family_id = :fid AND is_active = 1
             ORDER BY priority ASC, id ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        return $stmt->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadCategoriesForAi(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.name, g.name AS group_name, g.flow_type
             FROM categories c
             INNER JOIN category_groups g ON g.id = c.category_group_id AND g.family_id = c.family_id
             WHERE c.family_id = :fid AND c.is_active = 1 AND g.is_active = 1
             ORDER BY g.sort_order ASC, c.sort_order ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        return $stmt->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadAnonymizedExamples(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT bt.description_clean, bt.amount_sek, c.id AS category_id, c.name AS category_name
             FROM bank_transactions bt
             INNER JOIN categories c ON c.id = bt.category_id AND c.family_id = bt.family_id
             WHERE bt.family_id = :fid
               AND bt.review_status = 'APPROVED'
               AND bt.is_internal_transfer = 0
               AND bt.category_id IS NOT NULL
             ORDER BY bt.booking_date DESC, bt.id DESC
             LIMIT 15"
        );
        $stmt->execute([':fid' => $familyId]);

        return array_map(static fn (array $r): array => [
            'description'   => PiiScrubber::scrubString((string) $r['description_clean']),
            'amount_sek'    => (string) $r['amount_sek'],
            'category_id'   => (int) $r['category_id'],
            'category_name' => (string) $r['category_name'],
        ], $stmt->fetchAll());
    }
}
