<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Transactions;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use PDO;
use RuntimeException;

/**
 * Hanterar listning, sök/filter, granskningskö (Steg 4 Human-in-the-loop),
 * extraordinära poster och regelgenerering från transaktioner.
 */
final class TransactionService
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Enda sanningskällan för "Okategoriserade transaktioner" (delas mellan TransactionService och DashboardAnalyticsService).
     * Exkluderar interna överföringar, karantänrader, arkiverade konton och fullt splittade transaktioner.
     */
    public static function buildUncategorizedConditionSql(string $txAlias = 'bt', string $accAlias = 'a'): string
    {
        return "({$txAlias}.category_id IS NULL
            AND {$txAlias}.is_internal_transfer = 0
            AND {$txAlias}.review_status <> 'QUARANTINE'
            AND NOT ({$txAlias}.is_split = 1 AND EXISTS (
                SELECT 1 FROM transaction_splits ts_uncat
                WHERE ts_uncat.family_id = {$txAlias}.family_id
                  AND ts_uncat.bank_transaction_id = {$txAlias}.id
            ))
            AND {$accAlias}.is_active = 1)";
    }

    /**
     * Listar familjens transaktioner med flikar, filter, splittar, AI-förslag och flikräknare.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function listTransactions(int $familyId, array $filters = [], ?int $userId = null, ?string $userRole = null): array
    {
        $visibility = new AccountVisibilityService($this->pdo);
        $visibleAccountIds = $visibility->getVisibleAccountIds($familyId, $userId, 'include', true);
        $visibleSet = array_flip($visibleAccountIds);

        $tab = strtolower(trim((string) ($filters['tab'] ?? 'all')));
        $search = trim((string) ($filters['q'] ?? ''));
        $accountId = isset($filters['account_id']) && ctype_digit((string) $filters['account_id'])
            ? (int) $filters['account_id']
            : null;
        $categoryId = isset($filters['category_id']) && ctype_digit((string) $filters['category_id'])
            ? (int) $filters['category_id']
            : null;
        $groupId = null;
        if (isset($filters['category_group_id']) && ctype_digit((string) $filters['category_group_id'])) {
            $groupId = (int) $filters['category_group_id'];
        } elseif (isset($filters['group_id']) && ctype_digit((string) $filters['group_id'])) {
            $groupId = (int) $filters['group_id'];
        }
        $dateFrom = $this->parseOptionalDate($filters['date_from'] ?? null);
        $dateTo = $this->parseOptionalDate($filters['date_to'] ?? null);
        if ($dateFrom === null && $dateTo === null && isset($filters['year']) && ctype_digit((string) $filters['year'])) {
            $yr = (int) $filters['year'];
            if ($yr >= 2000 && $yr <= 2100) {
                if (isset($filters['month']) && ctype_digit((string) $filters['month'])) {
                    $mo = (int) $filters['month'];
                    if ($mo >= 1 && $mo <= 12) {
                        $dateFrom = sprintf('%04d-%02d-01', $yr, $mo);
                        $dateTo = sprintf('%04d-%02d-%02d', $yr, $mo, (int) date('t', mktime(0, 0, 0, $mo, 1, $yr)));
                    }
                } else {
                    $dateFrom = sprintf('%04d-01-01', $yr);
                    $dateTo = sprintf('%04d-12-31', $yr);
                }
            }
        }
        $needsReviewParam = isset($filters['needs_review']) && in_array(strtolower((string) $filters['needs_review']), ['1', 'true', 'yes'], true);
        if ($needsReviewParam) {
            $tab = 'review';
        }
        $excludeExtraordinary = array_key_exists('include_extraordinary', $filters)
            && in_array(strtolower((string) $filters['include_extraordinary']), ['0', 'false', 'no'], true);
        $source = strtoupper(trim((string) ($filters['source'] ?? '')));
        $uncategorizedOnly = isset($filters['uncategorized'])
            && in_array(strtolower(trim((string) $filters['uncategorized'])), ['1', 'true', 'yes'], true);

        $minAmount = $this->parseOptionalAmount($filters['min_amount'] ?? null);
        $maxAmount = $this->parseOptionalAmount($filters['max_amount'] ?? null);
        $absAmount = isset($filters['abs_amount']) && in_array(strtolower(trim((string) $filters['abs_amount'])), ['1', 'true', 'yes', 'on'], true);
        if ($absAmount) {
            if ($minAmount !== null) {
                $minAmount = DecimalMath::abs($minAmount, 2);
            }
            if ($maxAmount !== null) {
                $maxAmount = DecimalMath::abs($maxAmount, 2);
            }
        }
        if ($minAmount !== null && $maxAmount !== null && DecimalMath::compare($minAmount, $maxAmount, 2) > 0) {
            [$minAmount, $maxAmount] = [$maxAmount, $minAmount];
        }

        $rawSortBy = strtolower(trim((string) ($filters['sort_by'] ?? 'date')));
        $rawSortDir = strtolower(trim((string) ($filters['sort_dir'] ?? 'desc')));
        $sortDir = $rawSortDir === 'asc' ? 'asc' : 'desc';
        $sqlDir = $sortDir === 'asc' ? 'ASC' : 'DESC';

        $bankSortMap = [
            'date'        => "bt.booking_date {$sqlDir}, bt.id {$sqlDir}",
            'description' => "LOWER(bt.description_clean) {$sqlDir}, bt.booking_date DESC, bt.id DESC",
            'account'     => "LOWER(a.display_name) {$sqlDir}, bt.booking_date DESC, bt.id DESC",
            'category'    => "LOWER(COALESCE(c.name, CASE WHEN bt.is_split = 1 THEN 'Splittad' ELSE '' END)) {$sqlDir}, bt.booking_date DESC, bt.id DESC",
            'amount'      => "(bt.amount_sek + 0) {$sqlDir}, bt.booking_date DESC, bt.id {$sqlDir}",
            'status'      => "bt.review_status {$sqlDir}, bt.categorization_source {$sqlDir}, bt.booking_date DESC, bt.id DESC",
        ];
        $sortBy = array_key_exists($rawSortBy, $bankSortMap) ? $rawSortBy : 'date';
        $orderBySql = $bankSortMap[$sortBy];

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPageRaw = $filters['per_page'] ?? $filters['limit'] ?? 50;
        $perPage = max(1, min(200, (int) $perPageRaw));
        $offset = ($page - 1) * $perPage;

        $counts = $this->loadTabCounts($familyId, $visibleAccountIds);

        $selectedAccount = null;
        if ($accountId !== null && $accountId > 0) {
            if ($visibility->isAccountHiddenPrivatePension($familyId, $userId, $accountId)) {
                throw new RuntimeException('Åtkomst nekad till detta privata pensionskonto.', 403);
            }
            $accStmt = $this->pdo->prepare(
                'SELECT id, account_category, display_name, account_number_masked, institution
                 FROM accounts
                 WHERE id = :aid AND family_id = :fid
                 LIMIT 1'
            );
            $accStmt->execute([':aid' => $accountId, ':fid' => $familyId]);
            $accRow = $accStmt->fetch();
            if (is_array($accRow)) {
                $selectedAccount = [
                    'id'                    => (int) $accRow['id'],
                    'account_category'      => (string) $accRow['account_category'],
                    'display_name'          => (string) $accRow['display_name'],
                    'account_number_masked' => $accRow['account_number_masked'] !== null ? (string) $accRow['account_number_masked'] : null,
                    'institution'           => (string) $accRow['institution'],
                ];
                if (in_array(strtoupper($selectedAccount['account_category']), ['INVESTMENT', 'PENSION'], true)) {
                    $canManageSelected = ($userId !== null && $userRole !== null)
                        && $visibility->canManageAccount($familyId, $userId, $userRole, (int) $selectedAccount['id']);
                    return $this->listInvestmentTransactionsForAccount(
                        $familyId,
                        $selectedAccount,
                        $search,
                        $dateFrom,
                        $dateTo,
                        $page,
                        $perPage,
                        $counts,
                        $minAmount,
                        $maxAmount,
                        $absAmount,
                        $rawSortBy,
                        $sortDir,
                        $canManageSelected
                    );
                }
            }
        }

        if ($visibleAccountIds === []) {
            return [
                'mode'             => 'BANK',
                'selected_account' => $selectedAccount,
                'transactions'     => [],
                'counts'           => $counts,
                'sort_by'          => $sortBy,
                'sort_dir'         => $sortDir,
                'pagination'       => [
                    'total'    => 0,
                    'page'     => $page,
                    'per_page' => $perPage,
                    'pages'    => 1,
                ],
            ];
        }

        $where = ["bt.family_id = :fid", "bt.review_status <> 'QUARANTINE'"];
        $params = [':fid' => $familyId];
        $visPh = [];
        foreach (array_values($visibleAccountIds) as $vi => $vid) {
            $pk = ':vis_aid_' . $vi;
            $visPh[] = $pk;
            $params[$pk] = $vid;
        }
        $where[] = 'bt.account_id IN (' . implode(',', $visPh) . ')';

        if ($tab === 'review') {
            $where[] = "bt.review_status = 'NEEDS_REVIEW'";
            $where[] = 'bt.is_internal_transfer = 0';
        } elseif ($tab === 'extraordinary') {
            $where[] = '(bt.is_extraordinary = 1 OR EXISTS (
                SELECT 1 FROM transaction_splits ts2
                WHERE ts2.family_id = bt.family_id AND ts2.bank_transaction_id = bt.id AND ts2.is_extraordinary = 1
            ))';
        } elseif ($tab === 'transfers') {
            $where[] = 'bt.is_internal_transfer = 1';
        }

        if ($search !== '') {
            $where[] = '(bt.description_clean LIKE :q1 OR COALESCE(c.name, \'\') LIKE :q2 OR COALESCE(bt.extraordinary_note, \'\') LIKE :q3)';
            $q = '%' . $search . '%';
            $params[':q1'] = $q;
            $params[':q2'] = $q;
            $params[':q3'] = $q;
        }

        if ($accountId !== null && $accountId > 0) {
            $where[] = 'bt.account_id = :aid';
            $params[':aid'] = $accountId;
        }

        if ($categoryId !== null && $categoryId > 0) {
            $where[] = '(bt.category_id = :cid1 OR EXISTS (
                SELECT 1 FROM transaction_splits ts3
                WHERE ts3.family_id = bt.family_id AND ts3.bank_transaction_id = bt.id AND ts3.category_id = :cid2
            ))';
            $params[':cid1'] = $categoryId;
            $params[':cid2'] = $categoryId;
        } elseif ($groupId !== null && $groupId > 0) {
            $where[] = '(c.category_group_id = :gid1 OR EXISTS (
                SELECT 1 FROM transaction_splits ts4
                INNER JOIN categories c4 ON c4.id = ts4.category_id AND c4.family_id = ts4.family_id
                WHERE ts4.family_id = bt.family_id AND ts4.bank_transaction_id = bt.id AND c4.category_group_id = :gid2
            ))';
            $params[':gid1'] = $groupId;
            $params[':gid2'] = $groupId;
        }

        if ($dateFrom !== null) {
            $where[] = 'bt.booking_date >= :dfrom';
            $params[':dfrom'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $where[] = 'bt.booking_date <= :dto';
            $params[':dto'] = $dateTo;
        }

        if ($uncategorizedOnly || $source === 'UNASSIGNED') {
            $where[] = self::buildUncategorizedConditionSql('bt', 'a');
        } elseif (in_array($source, ['AUTO_RULE', 'AI_PENDING', 'AI_AUTO', 'MANUAL', 'TRANSFER'], true)) {
            $where[] = 'bt.categorization_source = :src';
            $params[':src'] = $source;
        }

        if ($excludeExtraordinary) {
            $where[] = 'bt.is_extraordinary = 0';
        }

        if ($minAmount !== null) {
            $where[] = $absAmount
                ? 'ABS(bt.amount_sek) >= (:min_amt + 0)'
                : '(bt.amount_sek + 0) >= (:min_amt + 0)';
            $params[':min_amt'] = $minAmount;
        }
        if ($maxAmount !== null) {
            $where[] = $absAmount
                ? 'ABS(bt.amount_sek) <= (:max_amt + 0)'
                : '(bt.amount_sek + 0) <= (:max_amt + 0)';
            $params[':max_amt'] = $maxAmount;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM bank_transactions bt
             INNER JOIN accounts a ON a.id = bt.account_id AND a.family_id = bt.family_id
             LEFT JOIN categories c ON c.id = bt.category_id AND c.family_id = bt.family_id
             WHERE {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT bt.id, bt.account_id, bt.import_batch_id, bt.booking_date, bt.value_date,
                       bt.description_clean, bt.amount_sek, bt.running_balance_sek,
                       bt.category_id, bt.categorization_source, bt.is_extraordinary,
                       bt.extraordinary_note, bt.is_internal_transfer, bt.is_split, bt.review_status,
                       a.display_name AS account_display_name, a.account_number_masked, a.account_category,
                       c.name AS category_name, c.is_active AS category_is_active, g.id AS group_id, g.name AS group_name, g.flow_type, g.color_hex
                FROM bank_transactions bt
                INNER JOIN accounts a ON a.id = bt.account_id AND a.family_id = bt.family_id
                LEFT JOIN categories c ON c.id = bt.category_id AND c.family_id = bt.family_id
                LEFT JOIN category_groups g ON g.id = c.category_group_id AND g.family_id = bt.family_id
                WHERE {$whereSql}
                ORDER BY {$orderBySql}
                LIMIT {$perPage} OFFSET {$offset}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $txIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $splitsByTx = $this->loadSplitsMap($familyId, $txIds);
        $suggestionsByTx = $this->loadSuggestionsMap($familyId, $txIds);

        // Hämta mönster som har always_review = 1 för att kunna märka tvetydiga poster
        $ambiguousPatterns = $this->loadAmbiguousPatterns($familyId);

        $items = array_map(function (array $r) use ($splitsByTx, $suggestionsByTx, $ambiguousPatterns): array {
            $id = (int) $r['id'];
            $desc = (string) $r['description_clean'];
            $isAmbiguous = false;
            if ((string) $r['categorization_source'] === 'AI_PENDING') {
                $lowerDesc = mb_strtolower($desc, 'UTF-8');
                foreach ($ambiguousPatterns as $pat) {
                    if ($pat !== '' && str_contains($lowerDesc, $pat)) {
                        $isAmbiguous = true;
                        break;
                    }
                }
            }

            return [
                'id'                    => $id,
                'account_id'            => (int) $r['account_id'],
                'account_display_name'  => (string) $r['account_display_name'],
                'account_number_masked' => $r['account_number_masked'] !== null ? (string) $r['account_number_masked'] : null,
                'account_category'      => (string) $r['account_category'],
                'import_batch_id'       => $r['import_batch_id'] !== null ? (int) $r['import_batch_id'] : null,
                'booking_date'          => (string) $r['booking_date'],
                'value_date'            => $r['value_date'] !== null ? (string) $r['value_date'] : null,
                'description_clean'     => $desc,
                'amount_sek'            => DecimalMath::normalize((string) $r['amount_sek'], 2),
                'running_balance_sek'   => $r['running_balance_sek'] !== null ? DecimalMath::normalize((string) $r['running_balance_sek'], 2) : null,
                'category_id'           => $r['category_id'] !== null ? (int) $r['category_id'] : null,
                'category_name'         => $r['category_name'] !== null ? (string) $r['category_name'] : null,
                'category_is_active'    => $r['category_is_active'] !== null ? ((int) $r['category_is_active'] === 1) : null,
                'group_id'              => $r['group_id'] !== null ? (int) $r['group_id'] : null,
                'group_name'            => $r['group_name'] !== null ? (string) $r['group_name'] : null,
                'flow_type'             => $r['flow_type'] !== null ? (string) $r['flow_type'] : null,
                'color_hex'             => $r['color_hex'] !== null ? (string) $r['color_hex'] : null,
                'categorization_source' => (string) $r['categorization_source'],
                'is_extraordinary'      => (int) $r['is_extraordinary'] === 1,
                'extraordinary_note'    => $r['extraordinary_note'] !== null ? (string) $r['extraordinary_note'] : null,
                'is_internal_transfer'  => (int) $r['is_internal_transfer'] === 1,
                'is_split'              => (int) $r['is_split'] === 1,
                'review_status'         => (string) $r['review_status'],
                'is_ambiguous'          => $isAmbiguous,
                'splits'                => $splitsByTx[$id] ?? [],
                'ai_suggestion'         => $suggestionsByTx[$id] ?? null,
            ];
        }, $rows);

        return [
            'mode'             => 'BANK',
            'selected_account' => $selectedAccount,
            'transactions'     => $items,
            'counts'           => $counts,
            'sort_by'          => $sortBy,
            'sort_dir'         => $sortDir,
            'pagination'       => [
                'total'    => $total,
                'page'     => $page,
                'per_page' => $perPage,
                'pages'    => (int) max(1, ceil($total / $perPage)),
            ],
        ];
    }

    /**
     * Hämtar skrivskyddade värdepapperstransaktioner när användaren filtrerar på ett INVESTMENT-konto i /transactions.
     * Räknas aldrig in i månadsbudgetens utfall eller granskningskö.
     *
     * @param array<string, mixed> $account
     * @param array<string, int> $counts
     * @return array<string, mixed>
     */
    private function listInvestmentTransactionsForAccount(
        int $familyId,
        array $account,
        string $search,
        ?string $dateFrom,
        ?string $dateTo,
        int $page,
        int $perPage,
        array $counts,
        ?string $minAmount = null,
        ?string $maxAmount = null,
        bool $absAmount = false,
        string $rawSortBy = 'date',
        string $sortDir = 'desc',
        bool $canManageAccount = false
    ): array {
        $sqlDir = $sortDir === 'asc' ? 'ASC' : 'DESC';
        $invSortMap = [
            'date'        => "it.transaction_date {$sqlDir}, it.id {$sqlDir}",
            'description' => "LOWER(COALESCE(fa.name, it.broker_type_raw)) {$sqlDir}, it.transaction_date DESC, it.id DESC",
            'status'      => "LOWER(it.broker_type_raw) {$sqlDir}, it.transaction_date DESC, it.id DESC",
            'quantity'    => "(it.quantity + 0) {$sqlDir}, it.transaction_date DESC, it.id DESC",
            'price'       => "(COALESCE(it.price_native, 0) + 0) {$sqlDir}, it.transaction_date DESC, it.id DESC",
            'amount'      => "(it.amount_sek + 0) {$sqlDir}, it.transaction_date DESC, it.id {$sqlDir}",
        ];
        $sortBy = array_key_exists($rawSortBy, $invSortMap) ? $rawSortBy : 'date';
        $orderBySql = $invSortMap[$sortBy];

        $offset = ($page - 1) * $perPage;
        $where = ['it.family_id = :fid', 'it.account_id = :aid', 'it.is_quarantined = 0'];
        $params = [
            ':fid' => $familyId,
            ':aid' => (int) $account['id'],
        ];

        if ($search !== '') {
            $where[] = '(COALESCE(fa.name, \'\') LIKE :q1 OR COALESCE(fa.isin, \'\') LIKE :q2 OR it.broker_type_raw LIKE :q3 OR it.canonical_behavior_code LIKE :q4)';
            $q = '%' . $search . '%';
            $params[':q1'] = $q;
            $params[':q2'] = $q;
            $params[':q3'] = $q;
            $params[':q4'] = $q;
        }
        if ($dateFrom !== null) {
            $where[] = 'it.transaction_date >= :dfrom';
            $params[':dfrom'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $where[] = 'it.transaction_date <= :dto';
            $params[':dto'] = $dateTo;
        }
        if ($minAmount !== null) {
            $where[] = $absAmount
                ? 'ABS(it.amount_sek) >= (:min_amt + 0)'
                : '(it.amount_sek + 0) >= (:min_amt + 0)';
            $params[':min_amt'] = $minAmount;
        }
        if ($maxAmount !== null) {
            $where[] = $absAmount
                ? 'ABS(it.amount_sek) <= (:max_amt + 0)'
                : '(it.amount_sek + 0) <= (:max_amt + 0)';
            $params[':max_amt'] = $maxAmount;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM investment_transactions it
             LEFT JOIN family_assets fa ON fa.id = it.family_asset_id AND fa.family_id = it.family_id
             WHERE {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $hasManualCb = CorporateActionEngine::hasColumn($this->pdo, 'investment_transactions', 'manual_cost_basis_sek');
        $manualCbCol = $hasManualCb ? 'it.manual_cost_basis_sek' : 'NULL AS manual_cost_basis_sek';

        $sql = "SELECT it.id, it.account_id, it.import_batch_id, it.family_asset_id,
                       it.transaction_date, it.settlement_date, it.broker_type_raw,
                       it.canonical_behavior_code, it.quantity, it.price_native,
                       it.amount_native, it.amount_sek, {$manualCbCol}, it.fee_sek, it.tax_sek,
                       it.fx_rate, it.currency,
                       fa.name AS asset_name, fa.isin AS asset_isin
                FROM investment_transactions it
                LEFT JOIN family_assets fa ON fa.id = it.family_asset_id AND fa.family_id = it.family_id
                WHERE {$whereSql}
                ORDER BY {$orderBySql}
                LIMIT {$perPage} OFFSET {$offset}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $needsInKindMeta = false;
        foreach ($rows as $rCheck) {
            if (
                $rCheck['family_asset_id'] !== null
                && DecimalMath::compare((string) ($rCheck['quantity'] ?? '0'), CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                && DecimalMath::compare(DecimalMath::abs((string) ($rCheck['amount_sek'] ?? '0'), 2), '0', 2) === 0
            ) {
                $needsInKindMeta = true;
                break;
            }
        }
        $txRunState = [];
        if ($needsInKindMeta) {
            $calc = (new CorporateActionEngine($this->pdo))->recalculateForFamily($familyId, false);
            $txRunState = is_array($calc['tx_running_state'] ?? null) ? $calc['tx_running_state'] : [];
        }

        $items = array_map(static function (array $r) use ($account, $txRunState, $canManageAccount): array {
            $txId = (int) $r['id'];
            $run = $txRunState[$txId] ?? [];
            $isInKind = !empty($run['is_external_in_kind_deposit']);
            $manualCb = isset($run['manual_cost_basis_sek']) && $run['manual_cost_basis_sek'] !== null
                ? (string) $run['manual_cost_basis_sek']
                : ($r['manual_cost_basis_sek'] !== null ? DecimalMath::normalize((string) $r['manual_cost_basis_sek'], 2) : null);

            $assetName = $r['asset_name'] !== null && trim((string) $r['asset_name']) !== ''
                ? (string) $r['asset_name']
                : null;
            $brokerType = (string) $r['broker_type_raw'];
            $desc = $assetName !== null ? $assetName : $brokerType;

            return [
                'id'                          => $txId,
                'is_investment'               => true,
                'read_only'                   => true,
                'account_id'                  => (int) $r['account_id'],
                'account_display_name'        => (string) $account['display_name'],
                'account_number_masked'       => $account['account_number_masked'],
                'account_category'            => (string) ($account['account_category'] ?? 'INVESTMENT'),
                'import_batch_id'             => $r['import_batch_id'] !== null ? (int) $r['import_batch_id'] : null,
                'family_asset_id'             => $r['family_asset_id'] !== null ? (int) $r['family_asset_id'] : null,
                'instrument_name'             => $assetName,
                'asset_isin'                  => $r['asset_isin'] !== null ? (string) $r['asset_isin'] : null,
                'booking_date'                => (string) $r['transaction_date'],
                'value_date'                  => $r['settlement_date'] !== null ? (string) $r['settlement_date'] : null,
                'description_clean'           => $desc,
                'broker_type_raw'             => $brokerType,
                'canonical_behavior_code'     => (string) $r['canonical_behavior_code'],
                'quantity'                    => DecimalMath::normalize((string) ($r['quantity'] ?? '0'), 6),
                'price_native'                => $r['price_native'] !== null ? DecimalMath::normalize((string) $r['price_native'], 2) : null,
                'currency'                    => (string) ($r['currency'] ?? 'SEK'),
                'amount_sek'                  => DecimalMath::normalize((string) ($r['amount_sek'] ?? '0'), 2),
                'fee_sek'                     => DecimalMath::normalize((string) ($r['fee_sek'] ?? '0'), 2),
                'tax_sek'                     => DecimalMath::normalize((string) ($r['tax_sek'] ?? '0'), 2),
                'is_external_in_kind_deposit' => $isInKind,
                'can_edit_cost_basis'         => $isInKind && $canManageAccount,
                'manual_cost_basis_sek'       => $manualCb,
                'effective_cost_basis_sek'    => $isInKind ? ($run['effective_cost_basis_sek'] ?? null) : null,
                'effective_unit_cost_sek'     => $isInKind ? ($run['effective_unit_cost_sek'] ?? null) : null,
                'cost_basis_source'           => $isInKind ? ($run['cost_basis_source'] ?? null) : null,
            ];
        }, $rows);

        return [
            'mode'             => 'INVESTMENT',
            'selected_account' => $account,
            'transactions'     => $items,
            'counts'           => $counts,
            'sort_by'          => $sortBy,
            'sort_dir'         => $sortDir,
            'pagination'       => [
                'total'    => $total,
                'page'     => $page,
                'per_page' => $perPage,
                'pages'    => (int) max(1, ceil($total / $perPage)),
            ],
        ];
    }

    /**
     * Steg 4 Human-in-the-loop: 1-klicksgodkännande, batchgodkännande eller manuell kategorisering.
     *
     * @param list<int> $transactionIds
     * @return array<string, mixed>
     */
    public function reviewTransactions(
        TenantContext $ctx,
        array $transactionIds,
        string $action,
        ?int $categoryId = null
    ): array {
        $familyId = $ctx->requireFamilyId();
        $ids = array_values(array_unique(array_filter(array_map('intval', $transactionIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            throw new InvalidArgumentException('Inga transaktioner valdes för granskning.');
        }

        $actionUpper = strtoupper(trim($action));
        if (!in_array($actionUpper, ['VERIFIED', 'APPROVE', 'MANUAL'], true)) {
            throw new InvalidArgumentException('Ogiltig granskningsåtgärd.');
        }

        if ($categoryId !== null) {
            $catCheck = $this->pdo->prepare('SELECT id, is_active FROM categories WHERE id = :cid AND family_id = :fid LIMIT 1');
            $catCheck->execute([':cid' => $categoryId, ':fid' => $familyId]);
            $catRow = $catCheck->fetch();
            if (!is_array($catRow)) {
                throw new InvalidArgumentException('Ogiltig kategori för din familj.');
            }
            if ((int) ($catRow['is_active'] ?? 1) !== 1) {
                throw new InvalidArgumentException('Kan inte kategorisera transaktioner med en inaktiv kategori. Välj en aktiv kategori.');
            }
        }

        $ph = implode(',', array_fill(0, count($ids), '?'));
        $updated = 0;

        Database::transaction(function (PDO $db) use ($familyId, $ctx, $ids, $ph, $actionUpper, $categoryId, &$updated): void {
            if ($actionUpper === 'MANUAL' || $categoryId !== null) {
                if ($categoryId === null) {
                    throw new InvalidArgumentException('category_id krävs vid manuell kategorisering.');
                }
                $stmt = $db->prepare(
                    "UPDATE bank_transactions
                     SET category_id = ?,
                         categorization_source = 'MANUAL',
                         review_status = 'APPROVED'
                     WHERE family_id = ? AND is_split = 0 AND id IN ({$ph})"
                );
                $stmt->execute(array_merge([$categoryId, $familyId], $ids));
                $updated = $stmt->rowCount();

                // Uppdatera ev. väntande AI-förslag till ACCEPTED eller OVERRIDDEN
                $db->prepare(
                    "UPDATE ai_categorization_suggestions
                     SET status = CASE WHEN suggested_category_id = ? THEN 'ACCEPTED' ELSE 'OVERRIDDEN' END,
                         decided_by_user_id = ?,
                         decided_at = CURRENT_TIMESTAMP
                     WHERE family_id = ? AND status = 'PENDING' AND bank_transaction_id IN ({$ph})"
                )->execute(array_merge([$categoryId, $ctx->userId, $familyId], $ids));
            } else {
                // VERIFIED / APPROVE: blockera godkännande av förslag mot inaktiv kategori
                $inactiveCheck = $db->prepare(
                    "SELECT COUNT(*)
                     FROM bank_transactions bt
                     INNER JOIN categories c ON c.id = bt.category_id AND c.family_id = bt.family_id
                     WHERE bt.family_id = ?
                       AND bt.review_status = 'NEEDS_REVIEW'
                       AND bt.category_id IS NOT NULL
                       AND c.is_active = 0
                       AND bt.id IN ({$ph})"
                );
                $inactiveCheck->execute(array_merge([$familyId], $ids));
                if ((int) $inactiveCheck->fetchColumn() > 0) {
                    throw new InvalidArgumentException('Kan inte godkänna förslag mot en inaktiv kategori. Välj en aktiv kategori istället.');
                }

                // VERIFIED / APPROVE: godkänn befintlig (AI-)kategori
                $stmt = $db->prepare(
                    "UPDATE bank_transactions
                     SET review_status = 'APPROVED'
                     WHERE family_id = ? AND category_id IS NOT NULL AND id IN ({$ph})"
                );
                $stmt->execute(array_merge([$familyId], $ids));
                $updated = $stmt->rowCount();

                $db->prepare(
                    "UPDATE ai_categorization_suggestions
                     SET status = 'ACCEPTED',
                         decided_by_user_id = ?,
                         decided_at = CURRENT_TIMESTAMP
                     WHERE family_id = ? AND status = 'PENDING' AND bank_transaction_id IN ({$ph})"
                )->execute(array_merge([$ctx->userId, $familyId], $ids));
            }
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'TRANSACTIONS_REVIEWED',
            'bank_transaction',
            null,
            ['action' => $actionUpper, 'count' => $updated, 'category_id' => $categoryId]
        );

        return [
            'updated_count' => $updated,
            'action'        => $actionUpper,
            'category_id'   => $categoryId,
        ];
    }

    /**
     * Uppdaterar fält på en enskild transaktion (extraordinär-flagga, anteckning, kategori).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateTransaction(TenantContext $ctx, int $transactionId, array $input): array
    {
        $familyId = $ctx->requireFamilyId();

        $stmt = $this->pdo->prepare(
            'SELECT id, account_id, category_id, is_extraordinary, extraordinary_note, is_split, review_status
             FROM bank_transactions
             WHERE id = :id AND family_id = :fid
             LIMIT 1'
        );
        $stmt->execute([':id' => $transactionId, ':fid' => $familyId]);
        $existing = $stmt->fetch();
        if (!is_array($existing)) {
            throw new RuntimeException('Transaktionen hittades inte i din familj.');
        }

        $visibility = new AccountVisibilityService($this->pdo);
        $txAccId = (int) ($existing['account_id'] ?? 0);
        if (!$visibility->canViewAccount($familyId, $ctx->userId, $txAccId)) {
            throw new RuntimeException('Åtkomst nekad till denna transaktion.', 403);
        }
        $txAccStmt = $this->pdo->prepare('SELECT account_category FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1');
        $txAccStmt->execute([':aid' => $txAccId, ':fid' => $familyId]);
        if (strtoupper((string) $txAccStmt->fetchColumn()) === 'PENSION' && !$visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $txAccId)) {
            throw new RuntimeException('Åtkomst nekad. Kontot delas med läsfullmakt (READ_ONLY).', 403);
        }

        $sets = [];
        $params = [':id' => $transactionId, ':fid' => $familyId];

        if (array_key_exists('is_extraordinary', $input)) {
            $isExtra = !empty($input['is_extraordinary']) ? 1 : 0;
            $sets[] = 'is_extraordinary = :is_extra';
            $params[':is_extra'] = $isExtra;
            if ($isExtra === 0 && !array_key_exists('extraordinary_note', $input)) {
                $sets[] = 'extraordinary_note = NULL';
            }
        }

        if (array_key_exists('extraordinary_note', $input)) {
            $note = $input['extraordinary_note'] !== null && trim((string) $input['extraordinary_note']) !== ''
                ? mb_substr(trim((string) $input['extraordinary_note']), 0, 255)
                : null;
            $sets[] = 'extraordinary_note = :enote';
            $params[':enote'] = $note;
        }

        if (array_key_exists('category_id', $input) && (int) $existing['is_split'] === 0) {
            $cid = $input['category_id'] !== null && $input['category_id'] !== '' ? (int) $input['category_id'] : null;
            $existingCid = $existing['category_id'] !== null ? (int) $existing['category_id'] : null;
            if ($cid !== null && $cid !== $existingCid) {
                $catCheck = $this->pdo->prepare('SELECT id, is_active FROM categories WHERE id = :cid AND family_id = :fid LIMIT 1');
                $catCheck->execute([':cid' => $cid, ':fid' => $familyId]);
                $catRow = $catCheck->fetch();
                if (!is_array($catRow)) {
                    throw new InvalidArgumentException('Ogiltig kategori.');
                }
                if ((int) ($catRow['is_active'] ?? 1) !== 1) {
                    throw new InvalidArgumentException('Kan inte kategorisera transaktioner med en inaktiv kategori. Välj en aktiv kategori.');
                }
                $sets[] = 'category_id = :cid';
                $sets[] = "categorization_source = 'MANUAL'";
                $sets[] = "review_status = 'APPROVED'";
                $params[':cid'] = $cid;
            }
        }

        if ($sets !== []) {
            $sql = 'UPDATE bank_transactions SET ' . implode(', ', $sets) . ' WHERE id = :id AND family_id = :fid';
            $this->pdo->prepare($sql)->execute($params);

            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                'TRANSACTION_UPDATED',
                'bank_transaction',
                (string) $transactionId,
                array_intersect_key($input, array_flip(['is_extraordinary', 'category_id']))
            );
        }

        $res = $this->pdo->prepare(
            'SELECT id, category_id, is_extraordinary, extraordinary_note, categorization_source, review_status
             FROM bank_transactions WHERE id = :id AND family_id = :fid LIMIT 1'
        );
        $res->execute([':id' => $transactionId, ':fid' => $familyId]);
        $updated = $res->fetch() ?: [];

        return [
            'id'                    => (int) ($updated['id'] ?? $transactionId),
            'category_id'           => isset($updated['category_id']) && $updated['category_id'] !== null ? (int) $updated['category_id'] : null,
            'is_extraordinary'      => (int) ($updated['is_extraordinary'] ?? 0) === 1,
            'extraordinary_note'    => $updated['extraordinary_note'] ?? null,
            'categorization_source' => (string) ($updated['categorization_source'] ?? ''),
            'review_status'         => (string) ($updated['review_status'] ?? ''),
        ];
    }

    /**
     * @param ?list<int> $visibleAccountIds
     * @return array{all: int, review: int, extraordinary: int, transfers: int}
     */
    private function loadTabCounts(int $familyId, ?array $visibleAccountIds = null): array
    {
        if ($visibleAccountIds === []) {
            return ['all' => 0, 'review' => 0, 'extraordinary' => 0, 'transfers' => 0];
        }
        $accFilter = '';
        $params = [':fid' => $familyId];
        if (is_array($visibleAccountIds)) {
            $ph = [];
            foreach (array_values($visibleAccountIds) as $vi => $vid) {
                $pk = ':cnt_aid_' . $vi;
                $ph[] = $pk;
                $params[$pk] = $vid;
            }
            $accFilter = ' AND account_id IN (' . implode(',', $ph) . ')';
        }
        $stmt = $this->pdo->prepare(
            "SELECT
                COUNT(*) AS total_all,
                SUM(CASE WHEN review_status = 'NEEDS_REVIEW' AND is_internal_transfer = 0 THEN 1 ELSE 0 END) AS total_review,
                SUM(CASE WHEN is_extraordinary = 1 OR EXISTS (
                    SELECT 1 FROM transaction_splits ts
                    WHERE ts.family_id = bank_transactions.family_id
                      AND ts.bank_transaction_id = bank_transactions.id
                      AND ts.is_extraordinary = 1
                ) THEN 1 ELSE 0 END) AS total_extra,
                SUM(CASE WHEN is_internal_transfer = 1 THEN 1 ELSE 0 END) AS total_transfers
             FROM bank_transactions
             WHERE family_id = :fid AND review_status <> 'QUARANTINE'{$accFilter}"
        );
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];

        return [
            'all'           => (int) ($row['total_all'] ?? 0),
            'review'        => (int) ($row['total_review'] ?? 0),
            'extraordinary' => (int) ($row['total_extra'] ?? 0),
            'transfers'     => (int) ($row['total_transfers'] ?? 0),
        ];
    }

    /**
     * @param list<int> $txIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function loadSplitsMap(int $familyId, array $txIds): array
    {
        if ($txIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($txIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT ts.id, ts.bank_transaction_id, ts.category_id, ts.amount_sek,
                    ts.is_extraordinary, ts.extraordinary_note, ts.note,
                    c.name AS category_name, c.is_active AS category_is_active, g.name AS group_name, g.flow_type
             FROM transaction_splits ts
             INNER JOIN categories c ON c.id = ts.category_id AND c.family_id = ts.family_id
             INNER JOIN category_groups g ON g.id = c.category_group_id AND g.family_id = ts.family_id
             WHERE ts.family_id = ? AND ts.bank_transaction_id IN ({$ph})
             ORDER BY ts.id ASC"
        );
        $stmt->execute(array_merge([$familyId], $txIds));

        $map = [];
        foreach ($stmt->fetchAll() as $r) {
            $txId = (int) $r['bank_transaction_id'];
            $map[$txId][] = [
                'id'                 => (int) $r['id'],
                'category_id'        => (int) $r['category_id'],
                'category_name'      => (string) $r['category_name'],
                'category_is_active' => (int) ($r['category_is_active'] ?? 1) === 1,
                'group_name'         => (string) $r['group_name'],
                'flow_type'          => (string) $r['flow_type'],
                'amount_sek'         => DecimalMath::normalize((string) $r['amount_sek'], 2),
                'is_extraordinary'   => (int) $r['is_extraordinary'] === 1,
                'extraordinary_note' => $r['extraordinary_note'] !== null ? (string) $r['extraordinary_note'] : null,
                'note'               => $r['note'] !== null ? (string) $r['note'] : null,
            ];
        }
        return $map;
    }

    /**
     * @param list<int> $txIds
     * @return array<int, array<string, mixed>>
     */
    private function loadSuggestionsMap(int $familyId, array $txIds): array
    {
        if ($txIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($txIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.bank_transaction_id, s.suggested_category_id, s.confidence_pct,
                    s.reason, s.model_name, s.status, c.name AS category_name
             FROM ai_categorization_suggestions s
             INNER JOIN categories c ON c.id = s.suggested_category_id AND c.family_id = s.family_id
             WHERE s.family_id = ? AND s.bank_transaction_id IN ({$ph})
             ORDER BY s.id DESC"
        );
        $stmt->execute(array_merge([$familyId], $txIds));

        $map = [];
        foreach ($stmt->fetchAll() as $r) {
            $txId = (int) $r['bank_transaction_id'];
            if (!isset($map[$txId])) {
                $map[$txId] = [
                    'id'                    => (int) $r['id'],
                    'suggested_category_id' => (int) $r['suggested_category_id'],
                    'category_name'         => (string) $r['category_name'],
                    'confidence_pct'        => (int) $r['confidence_pct'],
                    'reason'                => $r['reason'] !== null ? (string) $r['reason'] : null,
                    'model_name'            => $r['model_name'] !== null ? (string) $r['model_name'] : null,
                    'status'                => (string) $r['status'],
                ];
            }
        }
        return $map;
    }

    /**
     * @return list<string>
     */
    private function loadAmbiguousPatterns(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT pattern FROM categorization_rules WHERE family_id = :fid AND is_active = 1 AND always_review = 1'
        );
        $stmt->execute([':fid' => $familyId]);
        return array_map(
            static fn (array $r): string => mb_strtolower(trim((string) $r['pattern']), 'UTF-8'),
            $stmt->fetchAll()
        );
    }

    private function parseOptionalDate(mixed $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $str = trim((string) $val);
        if ($str === '') {
            return null;
        }
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $str) === 1 ? $str : null;
    }

    private function parseOptionalAmount(mixed $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $str = trim((string) $val);
        if ($str === '') {
            return null;
        }
        $str = str_replace(["\u{2212}", "\u{2013}"], '-', $str);
        $str = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $str) ?? $str;
        $str = preg_replace('/(?:kr|sek)$/iu', '', $str) ?? $str;
        if ($str === '' || $str === '-' || $str === '+') {
            return null;
        }
        if (str_contains($str, ',') && str_contains($str, '.')) {
            $str = str_replace('.', '', $str);
            $str = str_replace(',', '.', $str);
        } elseif (str_contains($str, ',')) {
            $str = str_replace(',', '.', $str);
        }
        if (preg_match('/^[+-]?\d+(?:\.\d+)?$/', $str) !== 1) {
            return null;
        }
        try {
            return DecimalMath::normalize($str, 2);
        } catch (\Throwable) {
            return null;
        }
    }
}
