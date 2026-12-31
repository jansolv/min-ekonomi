<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Transactions;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use PDO;
use PDOStatement;

/**
 * 4-stegs Hybrid Kategoriseringspipeline (FR-5.1):
 *   Steg 1: Statiska textregler (0 AI-tokens)
 *   Steg 2: Kontextuella regler med account_id / min_amount / max_amount / month_mask (0 AI-tokens)
 *   Steg 3: Batchad AI-kategorisering via MindStudioClient (max 30 st/batch, PiiScrubber + AiUsageLogger)
 *   Steg 4: Human-in-the-loop i granskningskön (hanteras av TransactionService & /api/transactions/review.php)
 */
final class CategorizationPipeline
{
    public const AI_AUTO_CONFIDENCE_THRESHOLD = 90;
    public const MAX_AI_EXAMPLES = 30;
    public const MAX_DIRECT_MERCHANT_EXAMPLES = 18;
    public const MAX_AMBIGUOUS_RANGE_EXAMPLES = 6;

    private PDO $pdo;
    private ?MindStudioClient $aiClient;
    private ?bool $pairColumnsSupported = null;

    public function __construct(?PDO $pdo = null, ?MindStudioClient $aiClient = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->aiClient = $aiClient;
    }

    /**
     * Kontrollerar om categorization_rules har parregelskolumnerna (bakåtkompatibelt mot äldre scheman/tester).
     */
    private function hasPairColumns(): bool
    {
        if ($this->pairColumnsSupported !== null) {
            return $this->pairColumnsSupported;
        }

        try {
            $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->query('PRAGMA table_info(categorization_rules)');
                if ($stmt !== false) {
                    foreach ($stmt->fetchAll() as $col) {
                        if (($col['name'] ?? '') === 'rule_mode') {
                            return $this->pairColumnsSupported = true;
                        }
                    }
                }
                return $this->pairColumnsSupported = false;
            }

            $stmt = $this->pdo->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'categorization_rules'
                   AND COLUMN_NAME = 'rule_mode'"
            );
            return $this->pairColumnsSupported = ($stmt !== false && (int) $stmt->fetchColumn() > 0);
        } catch (\Throwable) {
            return $this->pairColumnsSupported = false;
        }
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

        $transactions = $this->loadCandidateTransactions($familyId, $transactionIds, $useAi);
        if ($transactions === []) {
            return [
                'processed'        => 0,
                'static_matched'   => 0,
                'context_matched'  => 0,
                'ai_auto'          => 0,
                'ai_pending'       => 0,
                'unassigned'       => 0,
                'ai_skipped'       => false,
                'ai_error'         => null,
            ];
        }

        $rules = $this->loadActiveRules($familyId);
        $pairRules = [];
        $accountSpecificRules = [];
        $staticRules = [];
        $contextualRules = [];
        $alwaysReviewPatterns = [];

        foreach ($rules as $rule) {
            if ($this->isPairRule($rule)) {
                $pairRules[] = $rule;
                continue;
            }
            if ((int) $rule['always_review'] === 1) {
                $alwaysReviewPatterns[] = $rule;
            }
            if ($rule['account_id'] !== null) {
                $accountSpecificRules[] = $rule;
            } elseif ($this->isContextualRule($rule)) {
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
        $handledPairIds = [];

        // Steg 2a: Kontextuella parregler (PAIR_BY_AMOUNT, 0 AI-tokens)
        if ($pairRules !== []) {
            $maxWindow = 0;
            foreach ($pairRules as $pr) {
                $maxWindow = max($maxWindow, min(RuleService::MAX_PAIR_WINDOW_DAYS, max(0, (int) ($pr['pair_window_days'] ?? 0))));
            }
            $candidateIdSet = [];
            foreach ($transactions as $t) {
                $candidateIdSet[(int) $t['id']] = true;
            }
            $peerPool = $this->loadPairPeerPoolForRun($familyId, $transactions, $candidateIdSet, $maxWindow);
            $pairAssignments = $this->resolvePairMatchesInPool($peerPool, $pairRules);

            foreach ($pairAssignments as $txId => $assign) {
                $partnerId = (int) $assign['partner_tx_id'];
                // Applicera bara par där minst en av transaktionerna ingår i denna körning
                if (!isset($candidateIdSet[$txId]) && !isset($candidateIdSet[$partnerId])) {
                    continue;
                }
                $rule = $assign['rule'];
                $isAlwaysReview = (int) $rule['always_review'] === 1;
                $updateTx->execute([
                    ':cid' => (int) $assign['category_id'],
                    ':src' => $isAlwaysReview ? 'AI_PENDING' : 'AUTO_RULE',
                    ':rev' => $isAlwaysReview ? 'NEEDS_REVIEW' : 'APPROVED',
                    ':id'  => $txId,
                    ':fid' => $familyId,
                ]);
                $bumpHit->execute([':id' => (int) $rule['id'], ':fid' => $familyId]);
                $handledPairIds[$txId] = true;
                if (isset($candidateIdSet[$txId])) {
                    $contextMatched++;
                }
            }
        }

        foreach ($transactions as $tx) {
            $txId = (int) $tx['id'];
            if (isset($handledPairIds[$txId])) {
                continue;
            }

            // Steg 0 (högst specificitet): Kontospecifika regler (account_id IS NOT NULL)
            $accountMatch = $accountSpecificRules !== []
                ? $this->findBestMatchingRuleForReprocess($tx, $accountSpecificRules)
                : null;
            if ($accountMatch !== null) {
                $isAlwaysReview = (int) $accountMatch['always_review'] === 1;
                $updateTx->execute([
                    ':cid' => (int) $accountMatch['target_category_id'],
                    ':src' => $isAlwaysReview ? 'AI_PENDING' : 'AUTO_RULE',
                    ':rev' => $isAlwaysReview ? 'NEEDS_REVIEW' : 'APPROVED',
                    ':id'  => $txId,
                    ':fid' => $familyId,
                ]);
                $bumpHit->execute([':id' => (int) $accountMatch['id'], ':fid' => $familyId]);
                $contextMatched++;
                if ($isAlwaysReview) {
                    $ambiguousStaticHits[$txId] = $accountMatch;
                    if ($useAi) {
                        $tx['always_review_hint'] = true;
                        $aiCandidates[] = $tx;
                    }
                }
                continue;
            }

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
                if ($useAi) {
                    $tx['always_review_hint'] = true;
                    $aiCandidates[] = $tx;
                }
                continue;
            }

            $tx['always_review_hint'] = $this->findFirstMatchingRule($tx, $alwaysReviewPatterns) !== null;
            $aiCandidates[] = $tx;
        }

        // Steg 3: Batchad AI-kategorisering
        $aiResult = $this->runAiCategorizationForCandidates(
            $ctx,
            $familyId,
            $useAi ? $aiCandidates : [],
            $alwaysReviewPatterns,
            $updateTx,
            false
        );
        $matchedIds = $aiResult['matched_ids'];
        $unmatchedAmbiguous = 0;
        foreach (array_keys($ambiguousStaticHits) as $ambId) {
            if (!isset($matchedIds[$ambId])) {
                $unmatchedAmbiguous++;
            }
        }
        $aiAuto = $aiResult['ai_auto'];
        $aiPending = $unmatchedAmbiguous + $aiResult['ai_pending'];
        $aiSkipped = $aiResult['ai_skipped'];
        $aiError = $aiResult['ai_error'];

        $unassigned = 0;
        foreach ($aiCandidates as $cand) {
            $cid = (int) $cand['id'];
            if (!isset($ambiguousStaticHits[$cid]) && !isset($matchedIds[$cid])) {
                $unassigned++;
            }
        }

        $auditMeta = [
            'processed'       => count($transactions),
            'static_matched'  => $staticMatched,
            'context_matched' => $contextMatched,
            'ai_auto'         => $aiAuto,
            'ai_pending'      => $aiPending,
            'ai_skipped'      => $aiSkipped,
        ];
        if ($aiError !== null) {
            $auditMeta['ai_error'] = mb_substr($aiError, 0, 200);
        }

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORIZATION_PIPELINE_RUN',
            'bank_transaction',
            null,
            $auditMeta
        );

        return [
            'processed'       => count($transactions),
            'static_matched'  => $staticMatched,
            'context_matched' => $contextMatched,
            'ai_auto'         => $aiAuto,
            'ai_pending'      => $aiPending,
            'unassigned'      => $unassigned,
            'ai_skipped'      => $aiSkipped,
            'ai_error'        => $aiError,
        ];
    }

    /**
     * Kör om familjens aktiva kategoriseringsregler (och valfritt AI-kategorisering)
     * på befintliga transaktioner när regler har skapats, ändrats eller tagits bort.
     *
     * @param array<string, mixed> $options
     *   - include_manual: bool (default false; skyddar annars MANUAL/VERIFIED)
     *   - account_id: ?int
     *   - date_from: ?string (YYYY-MM-DD)
     *   - date_to: ?string (YYYY-MM-DD)
     *   - rule_id: ?int (kör enbart en specifik regel utan att nollställa övriga)
     *   - dry_run: bool (default false)
     *   - run_ai: bool (default false; 0 kr AI-kostnad när false)
     *   - run_transfer_matcher: bool (default false)
     *   - ctx: ?TenantContext
     * @return array<string, mixed>
     */
    public function reprocessTransactions(int $familyId, array $options = []): array
    {
        if ($familyId <= 0) {
            throw new InvalidArgumentException('Ogiltigt familje-ID.');
        }

        $includeManual = !empty($options['include_manual']);
        $dryRun = !empty($options['dry_run']);
        $runAi = !empty($options['run_ai']);
        $runTransferMatcher = !empty($options['run_transfer_matcher']);

        $accountId = isset($options['account_id']) && $options['account_id'] !== '' && $options['account_id'] !== null
            ? (int) $options['account_id']
            : null;
        if ($accountId !== null && $accountId <= 0) {
            $accountId = null;
        }
        if ($accountId !== null) {
            $accCheck = $this->pdo->prepare('SELECT id FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1');
            $accCheck->execute([':aid' => $accountId, ':fid' => $familyId]);
            if ($accCheck->fetch() === false) {
                throw new InvalidArgumentException('Valt konto tillhör inte din familj.');
            }
        }

        $dateFrom = $this->parseOptionalDate($options['date_from'] ?? null, 'från-datum');
        $dateTo = $this->parseOptionalDate($options['date_to'] ?? null, 'till-datum');
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            throw new InvalidArgumentException('Från-datum får inte vara senare än till-datum.');
        }

        $ruleId = isset($options['rule_id']) && $options['rule_id'] !== '' && $options['rule_id'] !== null
            ? (int) $options['rule_id']
            : null;
        if ($ruleId !== null && $ruleId <= 0) {
            $ruleId = null;
        }

        $ctx = $options['ctx'] instanceof TenantContext ? $options['ctx'] : null;
        if ($ctx !== null && $ctx->requireFamilyId() !== $familyId) {
            throw new InvalidArgumentException('TenantContext matchar inte angivet family_id.');
        }

        $transfersLinkedCount = 0;
        if (!$dryRun && $runTransferMatcher) {
            $ctx ??= $this->resolveContextForFamily($familyId, $options);
            $transferRes = (new TransferMatcher($this->pdo))->matchForFamily($ctx);
            $transfersLinkedCount = (int) ($transferRes['linked_pairs'] ?? 0);
        }

        $isSingleRuleMode = $ruleId !== null;
        if ($isSingleRuleMode) {
            $selectCols = $this->hasPairColumns()
                ? 'id, priority, match_type, pattern, rule_mode, account_id, min_amount, max_amount,
                   month_mask, target_category_id, secondary_category_id, pair_window_days, always_review'
                : 'id, priority, match_type, pattern, account_id, min_amount, max_amount,
                   month_mask, target_category_id, always_review';
            $rStmt = $this->pdo->prepare(
                "SELECT {$selectCols}
                 FROM categorization_rules
                 WHERE family_id = :fid AND id = :rid AND is_active = 1
                 LIMIT 1"
            );
            $rStmt->execute([':fid' => $familyId, ':rid' => $ruleId]);
            $singleRule = $rStmt->fetch();
            if (!is_array($singleRule)) {
                throw new InvalidArgumentException('Vald kategoriseringsregel hittades inte eller är inaktiv.');
            }
            $rules = [$this->normalizeRuleRow($singleRule)];
            $alwaysReviewPatterns = array_values(array_filter(
                $this->loadActiveRules($familyId),
                fn (array $r): bool => (int) $r['always_review'] === 1 && !$this->isPairRule($r)
            ));
        } else {
            $rules = $this->loadActiveRules($familyId);
            $alwaysReviewPatterns = array_values(array_filter(
                $rules,
                fn (array $r): bool => (int) $r['always_review'] === 1 && !$this->isPairRule($r)
            ));
        }

        $pairRules = [];
        $singleRules = [];
        foreach ($rules as $r) {
            if ($this->isPairRule($r)) {
                $pairRules[] = $r;
            } else {
                $singleRules[] = $r;
            }
        }

        $effectiveAccountId = $accountId;
        if ($isSingleRuleMode && $effectiveAccountId === null && $rules[0]['account_id'] !== null) {
            $effectiveAccountId = (int) $rules[0]['account_id'];
        }

        $transactions = $this->loadReprocessCandidateTransactions($familyId, $effectiveAccountId, $dateFrom, $dateTo);

        $scannedCount = 0;
        $updatedByRuleCount = 0;
        $flaggedAlwaysReviewCount = 0;
        $resetUnmatchedCount = 0;
        $aiCategorizedCount = 0;
        $skippedLockedOrSplitCount = 0;
        $unchangedCount = 0;
        $aiSkipped = false;
        $aiError = null;

        $ruleUpdates = [];
        $unmatchedResets = [];
        $aiCandidates = [];
        $eligibleTxs = [];

        foreach ($transactions as $tx) {
            $source = (string) ($tx['categorization_source'] ?? 'UNASSIGNED');
            $reviewStatus = (string) ($tx['review_status'] ?? 'NEEDS_REVIEW');

            // Bevara alltid interna överföringar
            if ((int) $tx['is_internal_transfer'] === 1 || $source === 'TRANSFER') {
                continue;
            }

            // Skydda alltid splittade transaktioner (oavsett include_manual)
            if ((int) $tx['is_split'] === 1 || (int) ($tx['has_splits'] ?? 0) === 1) {
                $skippedLockedOrSplitCount++;
                continue;
            }

            // Skydda manuellt kategoriserade eller manuellt godkända transaktioner om inte include_manual = true
            $isManuallyLocked = ($source === 'MANUAL')
                || ($source === 'AI_PENDING' && $reviewStatus === 'APPROVED')
                || in_array($reviewStatus, ['VERIFIED', 'MANUAL'], true);
            if ($isManuallyLocked && !$includeManual) {
                $skippedLockedOrSplitCount++;
                continue;
            }

            $eligibleTxs[] = $tx;
        }

        $pairAssignments = [];
        if ($pairRules !== [] && $eligibleTxs !== []) {
            if ($dateFrom === null && $dateTo === null) {
                $peerPool = $eligibleTxs;
            } else {
                $maxWindow = 0;
                foreach ($pairRules as $pr) {
                    $maxWindow = max($maxWindow, min(RuleService::MAX_PAIR_WINDOW_DAYS, max(0, (int) ($pr['pair_window_days'] ?? 0))));
                }
                $extFrom = $dateFrom !== null ? $this->shiftIsoDate($dateFrom, -$maxWindow) : null;
                $extTo = $dateTo !== null ? $this->shiftIsoDate($dateTo, $maxWindow) : null;
                $extTxs = $this->loadReprocessCandidateTransactions($familyId, $effectiveAccountId, $extFrom, $extTo);
                $peerPool = [];
                foreach ($extTxs as $etx) {
                    $eSrc = (string) ($etx['categorization_source'] ?? 'UNASSIGNED');
                    $eRev = (string) ($etx['review_status'] ?? 'NEEDS_REVIEW');
                    if ((int) $etx['is_internal_transfer'] === 1 || $eSrc === 'TRANSFER') {
                        continue;
                    }
                    if ((int) $etx['is_split'] === 1 || (int) ($etx['has_splits'] ?? 0) === 1) {
                        continue;
                    }
                    $eLocked = ($eSrc === 'MANUAL')
                        || ($eSrc === 'AI_PENDING' && $eRev === 'APPROVED')
                        || in_array($eRev, ['VERIFIED', 'MANUAL'], true);
                    if ($eLocked && !$includeManual) {
                        continue;
                    }
                    $peerPool[] = $etx;
                }
            }
            $pairAssignments = $this->resolvePairMatchesInPool($peerPool, $pairRules);
        }

        foreach ($eligibleTxs as $tx) {
            $txId = (int) $tx['id'];
            $source = (string) ($tx['categorization_source'] ?? 'UNASSIGNED');
            $reviewStatus = (string) ($tx['review_status'] ?? 'NEEDS_REVIEW');

            $scannedCount++;
            $matchedRule = null;
            $targetCatId = 0;
            if (isset($pairAssignments[$txId])) {
                $matchedRule = $pairAssignments[$txId]['rule'];
                $targetCatId = (int) $pairAssignments[$txId]['category_id'];
            } else {
                $matchedRule = $this->findBestMatchingRuleForReprocess($tx, $singleRules);
                if ($matchedRule !== null) {
                    $targetCatId = (int) $matchedRule['target_category_id'];
                }
            }
            $currentCatId = $tx['category_id'] !== null ? (int) $tx['category_id'] : null;

            if ($matchedRule !== null) {
                $isAlwaysReview = (int) $matchedRule['always_review'] === 1;
                $newSource = $isAlwaysReview ? 'AI_PENDING' : 'AUTO_RULE';
                $newReview = $isAlwaysReview ? 'NEEDS_REVIEW' : 'APPROVED';
                $hasSuggestions = (int) ($tx['has_ai_suggestions'] ?? 0) === 1;

                $changed = ($currentCatId !== $targetCatId)
                    || ($source !== $newSource)
                    || ($reviewStatus !== $newReview)
                    || $hasSuggestions;

                if ($changed) {
                    $ruleUpdates[] = [
                        'tx_id'         => $txId,
                        'rule_id'       => (int) $matchedRule['id'],
                        'category_id'   => $targetCatId,
                        'source'        => $newSource,
                        'review_status' => $newReview,
                    ];
                    $updatedByRuleCount++;
                    if ($isAlwaysReview) {
                        $flaggedAlwaysReviewCount++;
                    }
                } else {
                    $unchangedCount++;
                }
                continue;
            }

            // Ingen regel matchade
            if ($isSingleRuleMode) {
                $unchangedCount++;
                continue;
            }

            $hasSuggestions = (int) ($tx['has_ai_suggestions'] ?? 0) === 1;
            $shouldReset = ($source === 'AUTO_RULE')
                || ($includeManual && $source !== 'AI_AUTO' && ($currentCatId !== null || $source === 'MANUAL'))
                || ($source === 'AI_PENDING' && $reviewStatus === 'NEEDS_REVIEW' && $currentCatId !== null && !$hasSuggestions);

            if ($shouldReset) {
                $unmatchedResets[] = $txId;
                $resetUnmatchedCount++;
                $aiCandidates[] = $tx;
            } elseif ($source === 'UNASSIGNED' || ($source === 'AI_PENDING' && $currentCatId === null)) {
                $aiCandidates[] = $tx;
                $unchangedCount++;
            } else {
                $unchangedCount++;
            }
        }

        $updateTx = $this->pdo->prepare(
            'UPDATE bank_transactions
             SET category_id = :cid,
                 categorization_source = :src,
                 review_status = :rev
             WHERE id = :id AND family_id = :fid'
        );

        if (!$dryRun && ($ruleUpdates !== [] || $unmatchedResets !== [])) {
            $deleteSuggestions = $this->pdo->prepare(
                'DELETE FROM ai_categorization_suggestions WHERE family_id = :fid AND bank_transaction_id = :tx_id'
            );
            $bumpHit = $this->pdo->prepare(
                'UPDATE categorization_rules SET hit_count = hit_count + 1 WHERE id = :id AND family_id = :fid'
            );

            Database::transaction(function () use (
                $ruleUpdates,
                $unmatchedResets,
                $updateTx,
                $deleteSuggestions,
                $bumpHit,
                $familyId
            ): void {
                foreach ($ruleUpdates as $upd) {
                    $updateTx->execute([
                        ':cid' => $upd['category_id'],
                        ':src' => $upd['source'],
                        ':rev' => $upd['review_status'],
                        ':id'  => $upd['tx_id'],
                        ':fid' => $familyId,
                    ]);
                    $deleteSuggestions->execute([
                        ':fid'   => $familyId,
                        ':tx_id' => $upd['tx_id'],
                    ]);
                    $bumpHit->execute([
                        ':id'  => $upd['rule_id'],
                        ':fid' => $familyId,
                    ]);
                }

                foreach ($unmatchedResets as $resetTxId) {
                    $updateTx->execute([
                        ':cid' => null,
                        ':src' => 'AI_PENDING',
                        ':rev' => 'NEEDS_REVIEW',
                        ':id'  => $resetTxId,
                        ':fid' => $familyId,
                    ]);
                }
            });
        }

        if (!$dryRun && $runAi && $aiCandidates !== []) {
            $ctx ??= $this->resolveContextForFamily($familyId, $options);
            $aiResult = $this->runAiCategorizationForCandidates(
                $ctx,
                $familyId,
                $aiCandidates,
                $alwaysReviewPatterns,
                $updateTx,
                true
            );
            $aiCategorizedCount = $aiResult['ai_auto'] + $aiResult['ai_pending'];
            $aiSkipped = $aiResult['ai_skipped'];
            $aiError = $aiResult['ai_error'];
        }

        $stats = [
            'dry_run'                      => $dryRun,
            'scanned_count'                => $scannedCount,
            'updated_by_rule_count'        => $updatedByRuleCount,
            'flagged_always_review_count'  => $flaggedAlwaysReviewCount,
            'reset_unmatched_count'        => $resetUnmatchedCount,
            'ai_categorized_count'         => $aiCategorizedCount,
            'skipped_locked_or_split_count'=> $skippedLockedOrSplitCount,
            'unchanged_count'              => $unchangedCount,
            'transfers_linked_count'       => $transfersLinkedCount,
            'ai_candidates_count'          => count($aiCandidates),
            'ai_skipped'                   => $aiSkipped,
            'ai_error'                     => $aiError,
        ];

        if (!$dryRun) {
            Auth::auditLog(
                $familyId,
                $ctx?->userId,
                $ctx?->actorRole() ?? 'SYSTEM',
                'TRANSACTIONS_REPROCESSED',
                'bank_transaction',
                $ruleId !== null ? (string) $ruleId : null,
                $stats
            );
        }

        return $stats;
    }

    /**
     * Skapar en deterministisk, normaliserad handlarsignatur för gruppering och historikmatchning.
     * Exempel: "2025-10-18 MIO BARKARBY 25, JARFALLA" -> "MIO BARKARBY".
     */
    public static function buildMerchantKey(string $descriptionClean): string
    {
        $normalized = preg_replace('/[\s\x{00A0}]+/u', ' ', trim($descriptionClean)) ?? trim($descriptionClean);
        $fallback = mb_strtoupper(trim($normalized), 'UTF-8');
        if ($fallback === '') {
            return '';
        }

        $s = $fallback;
        $maxIterations = 8;
        $i = 0;
        do {
            $prev = $s;
            $s = ltrim($s, " \t-*\/.,_:");
            // Skala bort inledande transaktionsdatum (YYYY-MM-DD, YY-MM-DD, YYYY/MM/DD, YYYY.MM.DD m.fl.)
            $s = preg_replace('/^(?:\d{4}[-\/\.]\d{2}[-\/\.]\d{2}|\d{2}[-\/\.]\d{2}[-\/\.]\d{2})\s+/u', '', $s) ?? $s;
            // Skala bort vanliga kort- och betalprefix
            $s = preg_replace('/^KORTK[ÖO]P\s+/u', '', $s) ?? $s;
            $s = preg_replace('/^(?:KLARNA|IZ|SUMUP|PAYPAL)\s*\*\s*/u', '', $s) ?? $s;
            $s = preg_replace('/^ZETTLE[_\s]*(?:\*\s*)?/u', '', $s) ?? $s;
            $s = preg_replace('/^SWISH\s+/u', '', $s) ?? $s;
            $i++;
        } while ($s !== $prev && $i < $maxIterations);

        // Skala bort ort/tillägg efter första kommat om det finns text före kommat
        $commaPos = mb_strpos($s, ',', 0, 'UTF-8');
        if ($commaPos !== false) {
            $beforeComma = trim(mb_substr($s, 0, $commaPos, 'UTF-8'));
            if ($beforeComma !== '') {
                $s = $beforeComma;
            }
        }

        // Skala bort efterföljande butiks-/löpnummer och avslutande skiljetecken
        $s = preg_replace('/(?:\s+(?:#?\d+|NR\.?\s*\d+))+\s*$/u', '', $s) ?? $s;
        $s = rtrim($s, " \t-*\/.,_:");
        $s = preg_replace('/\s+/u', ' ', trim($s)) ?? trim($s);

        if (mb_strlen($s, 'UTF-8') < 3) {
            return $fallback;
        }

        return $s;
    }

    /**
     * Konsistensvakt efter AI-körning: om två transaktioner med samma merchant_key
     * (och samma beloppstecken, ej always_review_hint) fått olika category_id
     * vinner förslaget med högst confidence_pct för hela gruppen.
     *
     * @param array<int, array{
     *   tx_id: int,
     *   tx_row: array<string, mixed>,
     *   merchant_key: string,
     *   amount_sign: string,
     *   abs_amount: string,
     *   always_review_hint: bool,
     *   category_id: int,
     *   confidence_pct: int,
     *   reason: string,
     *   model_name: string
     * }> $resolvedByTxId
     * @return array<int, array{
     *   tx_id: int,
     *   tx_row: array<string, mixed>,
     *   merchant_key: string,
     *   amount_sign: string,
     *   abs_amount: string,
     *   always_review_hint: bool,
     *   category_id: int,
     *   confidence_pct: int,
     *   reason: string,
     *   model_name: string
     * }>
     */
    public static function enforceMerchantConsistency(array $resolvedByTxId): array
    {
        $groups = [];
        foreach ($resolvedByTxId as $txId => $entry) {
            if (!empty($entry['always_review_hint'])) {
                continue;
            }
            $mKey = (string) ($entry['merchant_key'] ?? '');
            if ($mKey === '') {
                continue;
            }
            $groupKey = $mKey . '|' . (string) ($entry['amount_sign'] ?? 'NEG');
            $groups[$groupKey][] = (int) $txId;
        }

        foreach ($groups as $memberIds) {
            if (count($memberIds) < 2) {
                continue;
            }

            $uniqueCats = [];
            foreach ($memberIds as $mid) {
                $uniqueCats[(int) $resolvedByTxId[$mid]['category_id']] = true;
            }
            if (count($uniqueCats) <= 1) {
                continue;
            }

            $winner = null;
            foreach ($memberIds as $mid) {
                $cand = $resolvedByTxId[$mid];
                if ($winner === null) {
                    $winner = $cand;
                    continue;
                }
                if ((int) $cand['confidence_pct'] > (int) $winner['confidence_pct']) {
                    $winner = $cand;
                    continue;
                }
                if ((int) $cand['confidence_pct'] === (int) $winner['confidence_pct']) {
                    $cmpAmt = DecimalMath::compare(
                        DecimalMath::normalize((string) ($cand['abs_amount'] ?? '0.00'), 2),
                        DecimalMath::normalize((string) ($winner['abs_amount'] ?? '0.00'), 2),
                        2
                    );
                    if ($cmpAmt > 0 || ($cmpAmt === 0 && (int) $cand['tx_id'] < (int) $winner['tx_id'])) {
                        $winner = $cand;
                    }
                }
            }

            if ($winner === null) {
                continue;
            }

            foreach ($memberIds as $mid) {
                $resolvedByTxId[$mid]['category_id'] = (int) $winner['category_id'];
                $resolvedByTxId[$mid]['confidence_pct'] = (int) $winner['confidence_pct'];
                $resolvedByTxId[$mid]['reason'] = (string) $winner['reason'];
                $resolvedByTxId[$mid]['model_name'] = (string) $winner['model_name'];
            }
        }

        return $resolvedByTxId;
    }

    /**
     * Delat steg 3: Batchad AI-kategorisering med handlargruppering, konsistensvakt,
     * dynamiska familjeexempel, MindStudioClient, PiiScrubber och AiUsageLogger.
     *
     * @param list<array<string, mixed>> $aiCandidates
     * @param list<array<string, mixed>> $alwaysReviewPatterns
     * @return array{ai_auto: int, ai_pending: int, ai_skipped: bool, ai_error: ?string, matched_ids: array<int, true>}
     */
    private function runAiCategorizationForCandidates(
        TenantContext $ctx,
        int $familyId,
        array $aiCandidates,
        array $alwaysReviewPatterns,
        PDOStatement $updateTx,
        bool $deleteExistingSuggestions
    ): array {
        $aiAuto = 0;
        $aiPending = 0;
        $aiSkipped = false;
        $aiErrors = [];
        $matchedIds = [];

        if ($aiCandidates === []) {
            return [
                'ai_auto'     => 0,
                'ai_pending'  => 0,
                'ai_skipped'  => false,
                'ai_error'    => null,
                'matched_ids' => [],
            ];
        }

        $client = $this->aiClient ?? new MindStudioClient($this->pdo);
        if (!$client->isConfigured()) {
            return [
                'ai_auto'     => 0,
                'ai_pending'  => 0,
                'ai_skipped'  => true,
                'ai_error'    => null,
                'matched_ids' => [],
            ];
        }

        $categories = $this->loadCategoriesForAi($familyId);
        $batchSize = Config::isLoaded()
            ? max(1, min(50, (int) Config::get('mindstudio.categorize_batch_size', 30)))
            : 30;
        $autoApproveThreshold = Config::isLoaded()
            ? max(0, min(100, (int) Config::get('mindstudio.auto_approve_confidence', self::AI_AUTO_CONFIDENCE_THRESHOLD)))
            : self::AI_AUTO_CONFIDENCE_THRESHOLD;

        $validCatIds = [];
        foreach ($categories as $c) {
            $validCatIds[(int) $c['id']] = true;
        }

        $deleteSuggestion = $deleteExistingSuggestions
            ? $this->pdo->prepare('DELETE FROM ai_categorization_suggestions WHERE family_id = :fid AND bank_transaction_id = :tx_id')
            : $this->pdo->prepare("DELETE FROM ai_categorization_suggestions WHERE family_id = :fid AND bank_transaction_id = :tx_id AND status = 'PENDING'");
        $insertSuggestion = $this->pdo->prepare(
            'INSERT INTO ai_categorization_suggestions (
                family_id, bank_transaction_id, suggested_category_id,
                confidence_pct, reason, model_name, status, decided_by_user_id, decided_at
             ) VALUES (
                :fid, :tx_id, :cat_id,
                :conf, :reason, :model, :status, :dec_uid, :dec_at
             )'
        );

        // Förbered & gruppera kandidater (sparar tokens och garanterar identisk kategori per handlare)
        $dispatchItems = [];
        $membersByRepTxId = [];
        $groupedPool = [];
        $groupOrder = [];

        foreach ($aiCandidates as $cand) {
            $hasAlwaysReview = !empty($cand['always_review_hint'])
                || $this->findFirstMatchingRule($cand, $alwaysReviewPatterns) !== null;
            $cand['always_review_hint'] = $hasAlwaysReview;

            $amtNorm = DecimalMath::normalize((string) ($cand['amount_sek'] ?? '0.00'), 2);
            $absAmt = DecimalMath::abs($amtNorm, 2);
            $sign = DecimalMath::compare($amtNorm, '0.00', 2) < 0 ? 'NEG' : 'POS';
            $merchantKey = self::buildMerchantKey((string) ($cand['description_clean'] ?? ''));

            $cand['_merchant_key'] = $merchantKey;
            $cand['_amount_sign'] = $sign;
            $cand['_abs_amount'] = $absAmt;

            if ($hasAlwaysReview || $merchantKey === '') {
                // Tvetydiga rader (t.ex. Ellevio/Fortum) skickas alltid individuellt
                $txId = (int) $cand['id'];
                $dispatchItems[] = $cand;
                $membersByRepTxId[$txId] = [$cand];
                continue;
            }

            $groupKey = $merchantKey . '|' . $sign;
            if (!isset($groupedPool[$groupKey])) {
                $groupedPool[$groupKey] = [];
                $groupOrder[] = $groupKey;
            }
            $groupedPool[$groupKey][] = $cand;
        }

        foreach ($groupOrder as $groupKey) {
            $members = $groupedPool[$groupKey];
            // Välj representant med störst absolutbelopp (tie-break: första raden i gruppen)
            $rep = $members[0];
            foreach ($members as $m) {
                if (DecimalMath::compare((string) $m['_abs_amount'], (string) $rep['_abs_amount'], 2) > 0) {
                    $rep = $m;
                }
            }
            $repId = (int) $rep['id'];
            $dispatchItems[] = $rep;
            $membersByRepTxId[$repId] = $members;
        }

        $resolvedByTxId = [];

        foreach (array_chunk($dispatchItems, $batchSize) as $chunk) {
            $chunkTxById = [];
            foreach ($chunk as $cand) {
                $chunkTxById[(int) $cand['id']] = $cand;
            }

            $examples = $this->loadAnonymizedExamples($familyId, $chunk, $alwaysReviewPatterns);

            try {
                $aiRes = $client->categorizeBatch($ctx, $chunk, $categories, $examples);
            } catch (\Throwable $e) {
                $msg = $e->getMessage();
                error_log('[MinEkonomi AI] ' . $msg);
                $aiErrors[] = $msg;
                continue;
            }

            $modelName = (string) ($aiRes['model_name'] ?? 'mindstudio');

            foreach ($aiRes['suggestions'] as $sugg) {
                $repId = (int) ($sugg['tx_id'] ?? $sugg['bank_transaction_id'] ?? 0);
                $catId = (int) $sugg['category_id'];
                $conf = (int) $sugg['confidence_pct'];
                $reason = (string) $sugg['reason'];

                if (!isset($chunkTxById[$repId], $validCatIds[$catId])) {
                    continue;
                }

                $groupMembers = $membersByRepTxId[$repId] ?? [$chunkTxById[$repId]];
                foreach ($groupMembers as $memberRow) {
                    $mId = (int) $memberRow['id'];
                    $resolvedByTxId[$mId] = [
                        'tx_id'              => $mId,
                        'tx_row'             => $memberRow,
                        'merchant_key'       => (string) ($memberRow['_merchant_key'] ?? ''),
                        'amount_sign'        => (string) ($memberRow['_amount_sign'] ?? 'NEG'),
                        'abs_amount'         => (string) ($memberRow['_abs_amount'] ?? '0.00'),
                        'always_review_hint' => !empty($memberRow['always_review_hint']),
                        'category_id'        => $catId,
                        'confidence_pct'     => $conf,
                        'reason'             => $reason,
                        'model_name'         => $modelName,
                    ];
                }
            }
        }

        // Konsistensvakt (säkerhetsnät om olika batchar gav skilda kategorier för samma handlare)
        $resolvedByTxId = self::enforceMerchantConsistency($resolvedByTxId);

        foreach ($resolvedByTxId as $txId => $resolved) {
            $catId = (int) $resolved['category_id'];
            $conf = (int) $resolved['confidence_pct'];
            $reason = (string) $resolved['reason'];
            $modelName = (string) $resolved['model_name'];
            $txRow = $resolved['tx_row'];

            $matchesAlwaysReview = !empty($resolved['always_review_hint'])
                || $this->findFirstMatchingRule($txRow, $alwaysReviewPatterns) !== null;
            $isAutoApproved = $conf >= $autoApproveThreshold && !$matchesAlwaysReview;

            $deleteSuggestion->execute([
                ':fid'   => $familyId,
                ':tx_id' => $txId,
            ]);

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

            $matchedIds[$txId] = true;
            if ($isAutoApproved) {
                $aiAuto++;
            } else {
                $aiPending++;
            }
        }

        return [
            'ai_auto'     => $aiAuto,
            'ai_pending'  => $aiPending,
            'ai_skipped'  => $aiSkipped,
            'ai_error'    => $aiErrors !== [] ? implode(' | ', array_unique($aiErrors)) : null,
            'matched_ids' => $matchedIds,
        ];
    }

    /**
     * Utvärderar regler i prioritetsordning för omkörning.
     * Statiska regler med always_review = 1 sparas som fallback så en efterföljande kontextuell regel kan vinna.
     *
     * @param array<string, mixed> $tx
     * @param list<array<string, mixed>> $rules
     * @return array<string, mixed>|null
     */
    private function findBestMatchingRuleForReprocess(array $tx, array $rules): ?array
    {
        $fallbackAlwaysReview = null;
        $cursor = $rules;

        while ($cursor !== []) {
            $match = $this->findFirstMatchingRule($tx, $cursor);
            if ($match === null) {
                break;
            }

            $isAlwaysReview = (int) $match['always_review'] === 1;
            if (!$isAlwaysReview || $this->isContextualRule($match)) {
                return $match;
            }

            if ($fallbackAlwaysReview === null) {
                $fallbackAlwaysReview = $match;
            }

            $matchedId = (int) $match['id'];
            $idx = null;
            foreach ($cursor as $k => $r) {
                if ((int) $r['id'] === $matchedId) {
                    $idx = $k;
                    break;
                }
            }
            if ($idx === null) {
                break;
            }
            $cursor = array_slice($cursor, $idx + 1);
        }

        return $fallbackAlwaysReview;
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function isPairRule(array $rule): bool
    {
        return ($rule['rule_mode'] ?? 'SINGLE') === 'PAIR_BY_AMOUNT'
            && !empty($rule['secondary_category_id']);
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function isContextualRule(array $rule): bool
    {
        return $this->isPairRule($rule)
            || $rule['account_id'] !== null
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
        foreach ($rules as $rule) {
            if ($this->isPairRule($rule)) {
                continue;
            }
            if ($this->matchesRuleCriteria($tx, $rule)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Gemensam basmatchning för textmönster, konto, månadsmask och beloppsspann.
     *
     * @param array<string, mixed> $tx
     * @param array<string, mixed> $rule
     */
    private function matchesRuleCriteria(array $tx, array $rule): bool
    {
        $desc = (string) ($tx['description_clean'] ?? '');
        if (!$this->matchesPattern($desc, (string) $rule['match_type'], (string) $rule['pattern'])) {
            return false;
        }

        $txAccountId = (int) ($tx['account_id'] ?? 0);
        if ($rule['account_id'] !== null && (int) $rule['account_id'] !== $txAccountId) {
            return false;
        }

        $txMonth = (int) substr((string) ($tx['booking_date'] ?? '2026-01-01'), 5, 2);
        if ($rule['month_mask'] !== null && $txMonth >= 1 && $txMonth <= 12) {
            $bit = 1 << ($txMonth - 1);
            if (((int) $rule['month_mask'] & $bit) === 0) {
                return false;
            }
        }

        $txAmount = DecimalMath::normalize((string) ($tx['amount_sek'] ?? '0.00'), 2);
        $txAbsAmount = DecimalMath::abs($txAmount, 2);

        if ($rule['min_amount'] !== null) {
            $minAmt = DecimalMath::normalize((string) $rule['min_amount'], 2);
            $cmpSubject = DecimalMath::compare($minAmt, '0', 2) < 0 ? $txAmount : $txAbsAmount;
            if (DecimalMath::compare($cmpSubject, $minAmt, 2) < 0) {
                return false;
            }
        }

        if ($rule['max_amount'] !== null) {
            $maxAmt = DecimalMath::normalize((string) $rule['max_amount'], 2);
            $cmpSubject = DecimalMath::compare($maxAmt, '0', 2) < 0 ? $txAmount : $txAbsAmount;
            if (DecimalMath::compare($cmpSubject, $maxAmt, 2) > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Löser parregler (PAIR_BY_AMOUNT) deterministiskt i prioritetsordning över en transaktionspool.
     * Kräver exakt 2 ömsesidigt matchande transaktioner på samma konto inom ±pair_window_days
     * med strikt skilda absolutbelopp (DecimalMath).
     *
     * @param list<array<string, mixed>> $pool
     * @param list<array<string, mixed>> $pairRules
     * @return array<int, array{rule: array<string, mixed>, category_id: int, partner_tx_id: int}>
     */
    private function resolvePairMatchesInPool(array $pool, array $pairRules): array
    {
        $assignments = [];
        $claimedIds = [];

        foreach ($pairRules as $rule) {
            $window = max(0, min(RuleService::MAX_PAIR_WINDOW_DAYS, (int) ($rule['pair_window_days'] ?? 0)));
            $targetCatId = (int) $rule['target_category_id'];
            $secondaryCatId = (int) ($rule['secondary_category_id'] ?? 0);
            if ($secondaryCatId <= 0 || $secondaryCatId === $targetCatId) {
                continue;
            }

            // Gruppera matchande, ännu ej parade transaktioner per konto
            $buckets = [];
            foreach ($pool as $tx) {
                $txId = (int) $tx['id'];
                if (isset($claimedIds[$txId])) {
                    continue;
                }
                if (!$this->matchesRuleCriteria($tx, $rule)) {
                    continue;
                }
                $acctId = (int) $tx['account_id'];
                $buckets[$acctId][] = $tx;
            }

            foreach ($buckets as $bucket) {
                if (count($bucket) < 2) {
                    continue;
                }

                $dayMap = [];
                foreach ($bucket as $row) {
                    $dayMap[(int) $row['id']] = $this->dateToDayNumber((string) ($row['booking_date'] ?? ''));
                }

                foreach ($bucket as $tx) {
                    $txId = (int) $tx['id'];
                    if (isset($claimedIds[$txId]) || $dayMap[$txId] === null) {
                        continue;
                    }
                    $dayTx = $dayMap[$txId];

                    $neighbors = [];
                    foreach ($bucket as $cand) {
                        $candId = (int) $cand['id'];
                        if (isset($claimedIds[$candId]) || $dayMap[$candId] === null) {
                            continue;
                        }
                        if (abs($dayMap[$candId] - $dayTx) <= $window) {
                            $neighbors[] = $cand;
                        }
                    }

                    if (count($neighbors) !== 2) {
                        continue;
                    }

                    $partner = ((int) $neighbors[0]['id'] === $txId) ? $neighbors[1] : $neighbors[0];
                    $partnerId = (int) $partner['id'];
                    $dayPartner = $dayMap[$partnerId];

                    // Ömsesidig kontroll: partnern får inte heller ha någon tredje granne inom ±window
                    $partnerNeighborsCount = 0;
                    foreach ($bucket as $cand) {
                        $candId = (int) $cand['id'];
                        if (isset($claimedIds[$candId]) || $dayMap[$candId] === null) {
                            continue;
                        }
                        if (abs($dayMap[$candId] - $dayPartner) <= $window) {
                            $partnerNeighborsCount++;
                        }
                    }
                    if ($partnerNeighborsCount !== 2) {
                        continue;
                    }

                    $absTx = DecimalMath::abs(DecimalMath::normalize((string) ($tx['amount_sek'] ?? '0.00'), 2), 2);
                    $absPartner = DecimalMath::abs(DecimalMath::normalize((string) ($partner['amount_sek'] ?? '0.00'), 2), 2);
                    $cmp = DecimalMath::compare($absTx, $absPartner, 2);

                    if ($cmp === 0) {
                        // Lika absolutbelopp → kan inte avgöra störst/lägst, låt falla vidare
                        continue;
                    }

                    if ($cmp > 0) {
                        $txCat = $targetCatId;
                        $partnerCat = $secondaryCatId;
                    } else {
                        $txCat = $secondaryCatId;
                        $partnerCat = $targetCatId;
                    }

                    $claimedIds[$txId] = true;
                    $claimedIds[$partnerId] = true;
                    $assignments[$txId] = [
                        'rule'          => $rule,
                        'category_id'   => $txCat,
                        'partner_tx_id' => $partnerId,
                    ];
                    $assignments[$partnerId] = [
                        'rule'          => $rule,
                        'category_id'   => $partnerCat,
                        'partner_tx_id' => $txId,
                    ];
                }
            }
        }

        return $assignments;
    }

    private function dateToDayNumber(string $isoDate): ?int
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $isoDate, $m) !== 1) {
            return null;
        }
        try {
            $dt = new \DateTimeImmutable($m[0] . ' 00:00:00', new \DateTimeZone('UTC'));
            return intdiv((int) $dt->format('U'), 86400);
        } catch (\Throwable) {
            return null;
        }
    }

    private function shiftIsoDate(string $isoDate, int $days): string
    {
        $dt = new \DateTimeImmutable($isoDate . ' 00:00:00', new \DateTimeZone('UTC'));
        $mod = $days >= 0 ? "+{$days} days" : "{$days} days";
        return $dt->modify($mod)->format('Y-m-d');
    }

    /**
     * Hämtar kompatibla peer-transaktioner för parregler under runForTransactions().
     *
     * @param list<array<string, mixed>> $transactions
     * @param array<int, true> $candidateIdSet
     * @return list<array<string, mixed>>
     */
    private function loadPairPeerPoolForRun(
        int $familyId,
        array $transactions,
        array $candidateIdSet,
        int $maxWindow
    ): array {
        $accountIds = [];
        $minDate = null;
        $maxDate = null;

        foreach ($transactions as $tx) {
            $accountIds[(int) $tx['account_id']] = true;
            $d = substr((string) ($tx['booking_date'] ?? ''), 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1) {
                if ($minDate === null || $d < $minDate) {
                    $minDate = $d;
                }
                if ($maxDate === null || $d > $maxDate) {
                    $maxDate = $d;
                }
            }
        }

        if ($accountIds === [] || $minDate === null || $maxDate === null) {
            return $transactions;
        }

        $extFrom = $this->shiftIsoDate($minDate, -$maxWindow);
        $extTo = $this->shiftIsoDate($maxDate, $maxWindow);
        $acctList = array_keys($accountIds);
        $ph = implode(',', array_fill(0, count($acctList), '?'));

        $sql = "SELECT bt.id, bt.account_id, bt.booking_date, bt.description_clean, bt.amount_sek,
                       bt.categorization_source, bt.review_status
                FROM bank_transactions bt
                WHERE bt.family_id = ?
                  AND bt.account_id IN ({$ph})
                  AND bt.booking_date >= ?
                  AND bt.booking_date <= ?
                  AND bt.is_internal_transfer = 0
                  AND bt.categorization_source <> 'TRANSFER'
                  AND bt.is_split = 0
                  AND bt.review_status <> 'QUARANTINE'
                  AND NOT EXISTS (
                      SELECT 1 FROM transaction_splits ts
                      WHERE ts.family_id = bt.family_id AND ts.bank_transaction_id = bt.id
                  )
                ORDER BY bt.booking_date ASC, bt.id ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$familyId], $acctList, [$extFrom, $extTo]));
        $rows = $stmt->fetchAll();

        $pool = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (isset($candidateIdSet[$id])) {
                $pool[] = $row;
                continue;
            }
            $src = (string) ($row['categorization_source'] ?? 'UNASSIGNED');
            $rev = (string) ($row['review_status'] ?? 'NEEDS_REVIEW');
            // Exkludera manuellt låsta och redan godkända rader som inte ingår i körningen
            if (in_array($src, ['UNASSIGNED', 'AI_PENDING'], true) && $rev !== 'APPROVED' && $rev !== 'VERIFIED' && $rev !== 'MANUAL') {
                $pool[] = $row;
            }
        }

        return $pool;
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
    private function loadCandidateTransactions(int $familyId, ?array $transactionIds, bool $includeUnresolvedAiPending = false): array
    {
        $sourceCondition = $includeUnresolvedAiPending
            ? "(bt.categorization_source = 'UNASSIGNED'
                OR (bt.categorization_source = 'AI_PENDING'
                    AND bt.review_status = 'NEEDS_REVIEW'
                    AND NOT EXISTS (
                        SELECT 1 FROM ai_categorization_suggestions s
                        WHERE s.family_id = bt.family_id AND s.bank_transaction_id = bt.id
                    )))"
            : "bt.categorization_source = 'UNASSIGNED'";

        $sql = "SELECT bt.id, bt.account_id, bt.booking_date, bt.description_clean, bt.amount_sek,
                       a.display_name AS account_display_name
                FROM bank_transactions bt
                INNER JOIN accounts a ON a.id = bt.account_id AND a.family_id = bt.family_id
                WHERE bt.family_id = :fid
                  AND bt.is_internal_transfer = 0
                  AND bt.is_split = 0
                  AND bt.review_status <> 'QUARANTINE'
                  AND {$sourceCondition}";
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
                      AND {$sourceCondition}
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
     * Hämtar transaktioner för regelomkörning inkl. kontroll av transaction_splits och AI-förslag.
     *
     * @return list<array<string, mixed>>
     */
    private function loadReprocessCandidateTransactions(
        int $familyId,
        ?int $accountId,
        ?string $dateFrom,
        ?string $dateTo
    ): array {
        $where = ["bt.family_id = :fid", "bt.review_status <> 'QUARANTINE'"];
        $params = [':fid' => $familyId];

        if ($accountId !== null) {
            $where[] = 'bt.account_id = :aid';
            $params[':aid'] = $accountId;
        }
        if ($dateFrom !== null) {
            $where[] = 'bt.booking_date >= :dfrom';
            $params[':dfrom'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $where[] = 'bt.booking_date <= :dto';
            $params[':dto'] = $dateTo;
        }

        $whereSql = implode(' AND ', $where);
        $sql = "SELECT bt.id, bt.account_id, bt.booking_date, bt.description_clean, bt.amount_sek,
                       bt.category_id, bt.categorization_source, bt.review_status,
                       bt.is_internal_transfer, bt.is_split,
                       a.display_name AS account_display_name,
                       EXISTS (
                           SELECT 1 FROM transaction_splits ts
                           WHERE ts.family_id = bt.family_id AND ts.bank_transaction_id = bt.id
                       ) AS has_splits,
                       EXISTS (
                           SELECT 1 FROM ai_categorization_suggestions s
                           WHERE s.family_id = bt.family_id AND s.bank_transaction_id = bt.id
                       ) AS has_ai_suggestions
                FROM bank_transactions bt
                INNER JOIN accounts a ON a.id = bt.account_id AND a.family_id = bt.family_id
                WHERE {$whereSql}
                ORDER BY bt.booking_date ASC, bt.id ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveContextForFamily(int $familyId, array $options): TenantContext
    {
        if (isset($options['ctx']) && $options['ctx'] instanceof TenantContext) {
            return $options['ctx'];
        }

        $userId = 1;
        $email = 'system@minekonomi.local';
        $displayName = 'System';
        $role = TenantContext::ROLE_FAMILY_ADMIN;

        try {
            $stmt = $this->pdo->prepare(
                "SELECT fm.user_id, u.email, u.display_name, fm.role
                 FROM family_memberships fm
                 INNER JOIN users u ON u.id = fm.user_id
                 WHERE fm.family_id = :fid
                 ORDER BY CASE WHEN fm.role = 'FAMILY_ADMIN' THEN 0 ELSE 1 END, fm.id ASC
                 LIMIT 1"
            );
            $stmt->execute([':fid' => $familyId]);
            $row = $stmt->fetch();
            if (is_array($row)) {
                $userId = (int) $row['user_id'];
                $email = (string) ($row['email'] ?? $email);
                $displayName = (string) ($row['display_name'] ?? $displayName);
                $role = (string) ($row['role'] ?? $role);
            }
        } catch (\Throwable) {
            try {
                $uRow = $this->pdo->query('SELECT id, email FROM users ORDER BY id ASC LIMIT 1')->fetch();
                if (is_array($uRow)) {
                    $userId = (int) $uRow['id'];
                    $email = (string) ($uRow['email'] ?? $email);
                }
            } catch (\Throwable) {
                // Använd standardfallback för isolerade tester
            }
        }

        return new TenantContext(
            userId: $userId,
            email: $email,
            displayName: $displayName,
            isSystemAdmin: false,
            activeFamilyId: $familyId,
            activeFamilyName: null,
            familyRole: $role,
            idleTimeoutMinutes: 120,
            csrfToken: ''
        );
    }

    private function parseOptionalDate(mixed $val, string $label): ?string
    {
        if ($val === null) {
            return null;
        }
        $str = trim((string) $val);
        if ($str === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str) !== 1) {
            throw new InvalidArgumentException(sprintf('Ogiltigt %s (förväntar ÅÅÅÅ-MM-DD).', $label));
        }
        return $str;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function normalizeRuleRow(array $r): array
    {
        $r['rule_mode'] = (string) ($r['rule_mode'] ?? 'SINGLE');
        $r['secondary_category_id'] = isset($r['secondary_category_id']) && $r['secondary_category_id'] !== null
            ? (int) $r['secondary_category_id']
            : null;
        $r['pair_window_days'] = (int) ($r['pair_window_days'] ?? 0);
        return $r;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadActiveRules(int $familyId): array
    {
        $hasPair = $this->hasPairColumns();
        $selectCols = $hasPair
            ? 'r.id, r.priority, r.match_type, r.pattern, r.rule_mode, r.account_id, r.min_amount, r.max_amount,
               r.month_mask, r.target_category_id, r.secondary_category_id, r.pair_window_days, r.always_review'
            : 'r.id, r.priority, r.match_type, r.pattern, r.account_id, r.min_amount, r.max_amount,
               r.month_mask, r.target_category_id, r.always_review';
        $pairJoin = $hasPair
            ? ' LEFT JOIN categories c2 ON c2.id = r.secondary_category_id AND c2.family_id = r.family_id'
            : '';
        $pairWhere = $hasPair
            ? ' AND (r.secondary_category_id IS NULL OR c2.is_active = 1)'
            : '';
        $stmt = $this->pdo->prepare(
            "SELECT {$selectCols}
             FROM categorization_rules r
             INNER JOIN categories c ON c.id = r.target_category_id AND c.family_id = r.family_id
             {$pairJoin}
             WHERE r.family_id = :fid
               AND r.is_active = 1
               AND c.is_active = 1
               {$pairWhere}
             ORDER BY CASE WHEN r.account_id IS NOT NULL THEN 0 ELSE 1 END, r.priority ASC, r.id ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        return array_map(fn (array $r): array => $this->normalizeRuleRow($r), $stmt->fetchAll());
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
             ORDER BY g.sort_order ASC, g.name ASC, c.sort_order ASC, c.name ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        return $stmt->fetchAll();
    }

    /**
     * Hämtar dynamiska, familjespecifika och PII-tvättade exempel för examples_json (max 30 st):
     *   Prioritet 1: Direkta handlarträffar (exakt merchant_key eller första ord/prefix >= 4 tecken)
     *   Prioritet 2: Beloppsspann för always_review-leverantörer samt 1–2 nyligen godkända exempel
     *                per aktiv utgiftskategori.
     *
     * @param list<array<string, mixed>> $batchCandidates
     * @param list<array<string, mixed>> $alwaysReviewPatterns
     * @return list<array<string, mixed>>
     */
    private function loadAnonymizedExamples(
        int $familyId,
        array $batchCandidates = [],
        array $alwaysReviewPatterns = []
    ): array {
        $stmt = $this->pdo->prepare(
            "SELECT bt.description_clean, bt.amount_sek, bt.booking_date,
                    bt.categorization_source, bt.review_status,
                    c.id AS category_id, c.name AS category_name, g.flow_type
             FROM bank_transactions bt
             INNER JOIN categories c ON c.id = bt.category_id AND c.family_id = bt.family_id
             INNER JOIN category_groups g ON g.id = c.category_group_id AND g.family_id = bt.family_id
             WHERE bt.family_id = :fid
               AND bt.review_status IN ('APPROVED', 'VERIFIED', 'MANUAL')
               AND bt.is_internal_transfer = 0
               AND bt.is_split = 0
               AND bt.category_id IS NOT NULL
               AND c.is_active = 1
               AND g.is_active = 1
             ORDER BY CASE
                        WHEN bt.categorization_source = 'MANUAL' OR bt.review_status IN ('VERIFIED', 'MANUAL') THEN 0
                        ELSE 1
                      END,
                      bt.booking_date DESC,
                      bt.id DESC
             LIMIT 600"
        );
        $stmt->execute([':fid' => $familyId]);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            return [];
        }

        // Aggregera historik per (merchant_key, category_id)
        $aggregated = [];
        foreach ($rows as $r) {
            $desc = (string) ($r['description_clean'] ?? '');
            $mKey = self::buildMerchantKey($desc);
            $catId = (int) $r['category_id'];
            $aggKey = $mKey . '|' . $catId;

            $amtNorm = DecimalMath::normalize((string) ($r['amount_sek'] ?? '0.00'), 2);
            $absAmt = DecimalMath::abs($amtNorm, 2);
            $bookingDate = (string) ($r['booking_date'] ?? '');

            if (!isset($aggregated[$aggKey])) {
                $parts = preg_split('/\s+/u', $mKey) ?: [];
                $firstWord = (string) ($parts[0] ?? '');
                $isAmbiguous = $alwaysReviewPatterns !== []
                    && $this->findFirstMatchingRule($r, $alwaysReviewPatterns) !== null;

                $aggregated[$aggKey] = [
                    'agg_key'       => $aggKey,
                    'merchant_key'  => $mKey,
                    'first_word'    => mb_strlen($firstWord, 'UTF-8') >= 4 ? $firstWord : '',
                    'description'   => $desc,
                    'amount_sek'    => $amtNorm,
                    'min_abs_sek'   => $absAmt,
                    'max_abs_sek'   => $absAmt,
                    'category_id'   => $catId,
                    'category_name' => (string) $r['category_name'],
                    'flow_type'     => (string) ($r['flow_type'] ?? 'EXPENSE'),
                    'times_chosen'  => 1,
                    'latest_date'   => $bookingDate,
                    'is_ambiguous'  => $isAmbiguous,
                ];
            } else {
                $aggregated[$aggKey]['times_chosen']++;
                if (DecimalMath::compare($absAmt, $aggregated[$aggKey]['min_abs_sek'], 2) < 0) {
                    $aggregated[$aggKey]['min_abs_sek'] = $absAmt;
                }
                if (DecimalMath::compare($absAmt, $aggregated[$aggKey]['max_abs_sek'], 2) > 0) {
                    $aggregated[$aggKey]['max_abs_sek'] = $absAmt;
                }
                if ($bookingDate > $aggregated[$aggKey]['latest_date']) {
                    $aggregated[$aggKey]['latest_date'] = $bookingDate;
                    $aggregated[$aggKey]['description'] = $desc;
                    $aggregated[$aggKey]['amount_sek'] = $amtNorm;
                }
            }
        }

        // Samla handlarsignaturer & första ord (>= 4 tecken) från aktuell AI-batch
        $batchExactKeys = [];
        $batchFirstWords = [];
        foreach ($batchCandidates as $cand) {
            $mKey = (string) ($cand['_merchant_key'] ?? self::buildMerchantKey((string) ($cand['description_clean'] ?? '')));
            if ($mKey === '') {
                continue;
            }
            $batchExactKeys[$mKey] = true;
            $parts = preg_split('/\s+/u', $mKey) ?: [];
            $fw = (string) ($parts[0] ?? '');
            if (mb_strlen($fw, 'UTF-8') >= 4) {
                $batchFirstWords[$fw] = true;
            }
        }

        $formatExample = static function (array $item): array {
            $ex = [
                'description'   => PiiScrubber::scrubString((string) $item['description']),
                'amount_sek'    => (string) $item['amount_sek'],
                'category_id'   => (int) $item['category_id'],
                'category_name' => PiiScrubber::scrubString((string) $item['category_name']),
                'times_chosen'  => (int) $item['times_chosen'],
            ];
            if ((int) $item['times_chosen'] > 1 && DecimalMath::compare($item['min_abs_sek'], $item['max_abs_sek'], 2) !== 0) {
                $ex['amount_range_sek'] = $item['min_abs_sek'] . '-' . $item['max_abs_sek'];
            }
            return $ex;
        };

        $selected = [];
        $selectedKeys = [];

        // Prioritet 1: Direkta handlarträffar (exakt match före prefix/första ord >= 4 tecken)
        $directMatches = [];
        foreach ($aggregated as $item) {
            $mKey = $item['merchant_key'];
            $fw = $item['first_word'];
            $matchRank = 0;
            if ($mKey !== '' && isset($batchExactKeys[$mKey])) {
                $matchRank = 2; // exakt
            } elseif ($fw !== '' && isset($batchFirstWords[$fw])) {
                $matchRank = 1; // prefix / första ord
            } else {
                foreach (array_keys($batchFirstWords) as $bFw) {
                    if ($mKey !== '' && str_starts_with($mKey, $bFw)) {
                        $matchRank = 1;
                        break;
                    }
                }
            }
            if ($matchRank > 0) {
                $item['_match_rank'] = $matchRank;
                $directMatches[] = $item;
            }
        }

        usort($directMatches, static function (array $a, array $b): int {
            if ($a['_match_rank'] !== $b['_match_rank']) {
                return $b['_match_rank'] <=> $a['_match_rank'];
            }
            if ($a['times_chosen'] !== $b['times_chosen']) {
                return $b['times_chosen'] <=> $a['times_chosen'];
            }
            return strcmp((string) $b['latest_date'], (string) $a['latest_date']);
        });

        foreach ($directMatches as $item) {
            if (count($selected) >= self::MAX_DIRECT_MERCHANT_EXAMPLES) {
                break;
            }
            $selected[] = $formatExample($item);
            $selectedKeys[$item['agg_key']] = true;
        }

        // Prioritet 2a: Typiska beloppsspann för tvetydiga leverantörer (always_review = 1)
        $ambiguousAdded = 0;
        foreach ($aggregated as $item) {
            if (count($selected) >= self::MAX_AI_EXAMPLES || $ambiguousAdded >= self::MAX_AMBIGUOUS_RANGE_EXAMPLES) {
                break;
            }
            if (!$item['is_ambiguous'] || isset($selectedKeys[$item['agg_key']])) {
                continue;
            }
            $selected[] = $formatExample($item);
            $selectedKeys[$item['agg_key']] = true;
            $ambiguousAdded++;
        }

        // Prioritet 2b: Bredd per aktiv utgiftskategori (round-robin: 1 per kategori först, sedan 2:a per kategori)
        $expenseByCat = [];
        $otherByCat = [];
        foreach ($aggregated as $item) {
            if (isset($selectedKeys[$item['agg_key']])) {
                continue;
            }
            $cid = (int) $item['category_id'];
            if (strtoupper((string) $item['flow_type']) === 'EXPENSE') {
                $expenseByCat[$cid][] = $item;
            } else {
                $otherByCat[$cid][] = $item;
            }
        }

        foreach ([$expenseByCat, $otherByCat] as $poolByCat) {
            for ($round = 0; $round < 2 && count($selected) < self::MAX_AI_EXAMPLES; $round++) {
                foreach ($poolByCat as $items) {
                    if (count($selected) >= self::MAX_AI_EXAMPLES) {
                        break;
                    }
                    if (!isset($items[$round])) {
                        continue;
                    }
                    $it = $items[$round];
                    if (isset($selectedKeys[$it['agg_key']])) {
                        continue;
                    }
                    $selected[] = $formatExample($it);
                    $selectedKeys[$it['agg_key']] = true;
                }
            }
        }

        return $selected;
    }
}
