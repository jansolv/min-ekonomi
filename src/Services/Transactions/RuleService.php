<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Transactions;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;

/**
 * Hanterar familjens prioriterade kategoriseringsregler (statiska & kontextuella).
 */
final class RuleService
{
    public const VALID_MATCH_TYPES = ['CONTAINS', 'STARTS_WITH', 'EXACT', 'REGEX'];
    public const VALID_RULE_MODES = ['SINGLE', 'PAIR_BY_AMOUNT'];
    public const MAX_PAIR_WINDOW_DAYS = 14;

    private PDO $pdo;
    private ?bool $pairColumnsSupported = null;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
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
     * @param string|null $accountFilter null/'' = alla regler, 'global'/'none' = endast account_id IS NULL, eller numeriskt konto-ID
     * @return list<array<string, mixed>>
     */
    public function listRules(int $familyId, string $search = '', bool $onlyActive = false, ?string $accountFilter = null): array
    {
        $hasPair = $this->hasPairColumns();

        if ($hasPair) {
            $sql = 'SELECT r.id, r.priority, r.match_type, r.pattern, r.rule_mode, r.account_id,
                           r.min_amount, r.max_amount, r.month_mask, r.target_category_id,
                           r.secondary_category_id, r.pair_window_days,
                           r.always_review, r.is_active, r.hit_count, r.created_at,
                           c.name AS category_name, g.name AS group_name, g.flow_type,
                           c2.name AS secondary_category_name, g2.name AS secondary_group_name,
                           a.display_name AS account_display_name, a.account_number_masked
                    FROM categorization_rules r
                    INNER JOIN categories c ON c.id = r.target_category_id AND c.family_id = r.family_id
                    INNER JOIN category_groups g ON g.id = c.category_group_id AND g.family_id = r.family_id
                    LEFT JOIN categories c2 ON c2.id = r.secondary_category_id AND c2.family_id = r.family_id
                    LEFT JOIN category_groups g2 ON g2.id = c2.category_group_id AND g2.family_id = r.family_id
                    LEFT JOIN accounts a ON a.id = r.account_id AND a.family_id = r.family_id
                    WHERE r.family_id = :fid';
        } else {
            $sql = 'SELECT r.id, r.priority, r.match_type, r.pattern, r.account_id,
                           r.min_amount, r.max_amount, r.month_mask, r.target_category_id,
                           r.always_review, r.is_active, r.hit_count, r.created_at,
                           c.name AS category_name, g.name AS group_name, g.flow_type,
                           a.display_name AS account_display_name, a.account_number_masked
                    FROM categorization_rules r
                    INNER JOIN categories c ON c.id = r.target_category_id AND c.family_id = r.family_id
                    INNER JOIN category_groups g ON g.id = c.category_group_id AND g.family_id = r.family_id
                    LEFT JOIN accounts a ON a.id = r.account_id AND a.family_id = r.family_id
                    WHERE r.family_id = :fid';
        }
        $params = [':fid' => $familyId];

        if ($onlyActive) {
            $sql .= ' AND r.is_active = 1';
        }
        $normalizedAccountFilter = $accountFilter !== null ? strtolower(trim($accountFilter)) : '';
        if ($normalizedAccountFilter === 'global' || $normalizedAccountFilter === 'none') {
            $sql .= ' AND r.account_id IS NULL';
        } elseif ($normalizedAccountFilter !== '' && ctype_digit($normalizedAccountFilter) && (int) $normalizedAccountFilter > 0) {
            $sql .= ' AND r.account_id = :filter_aid';
            $params[':filter_aid'] = (int) $normalizedAccountFilter;
        }
        if (trim($search) !== '') {
            $q = '%' . trim($search) . '%';
            if ($hasPair) {
                $sql .= ' AND (r.pattern LIKE :q1 OR c.name LIKE :q2 OR g.name LIKE :q3 OR c2.name LIKE :q4 OR g2.name LIKE :q5 OR a.display_name LIKE :q6)';
                $params[':q1'] = $q;
                $params[':q2'] = $q;
                $params[':q3'] = $q;
                $params[':q4'] = $q;
                $params[':q5'] = $q;
                $params[':q6'] = $q;
            } else {
                $sql .= ' AND (r.pattern LIKE :q1 OR c.name LIKE :q2 OR g.name LIKE :q3 OR a.display_name LIKE :q4)';
                $params[':q1'] = $q;
                $params[':q2'] = $q;
                $params[':q3'] = $q;
                $params[':q4'] = $q;
            }
        }

        $sql .= ' ORDER BY CASE WHEN r.account_id IS NOT NULL THEN 0 ELSE 1 END, r.priority ASC, r.id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map(static function (array $r): array {
            $ruleMode = (string) ($r['rule_mode'] ?? 'SINGLE');
            $secondaryCatId = isset($r['secondary_category_id']) && $r['secondary_category_id'] !== null
                ? (int) $r['secondary_category_id']
                : null;
            return [
                'id'                      => (int) $r['id'],
                'priority'                => (int) $r['priority'],
                'match_type'              => (string) $r['match_type'],
                'pattern'                 => (string) $r['pattern'],
                'rule_mode'               => $ruleMode,
                'account_id'              => $r['account_id'] !== null ? (int) $r['account_id'] : null,
                'account_display_name'    => $r['account_display_name'] !== null ? (string) $r['account_display_name'] : null,
                'account_number_masked'   => $r['account_number_masked'] !== null ? (string) $r['account_number_masked'] : null,
                'min_amount'              => $r['min_amount'] !== null ? DecimalMath::normalize((string) $r['min_amount'], 2) : null,
                'max_amount'              => $r['max_amount'] !== null ? DecimalMath::normalize((string) $r['max_amount'], 2) : null,
                'month_mask'              => $r['month_mask'] !== null ? (int) $r['month_mask'] : null,
                'target_category_id'      => (int) $r['target_category_id'],
                'category_name'           => (string) $r['category_name'],
                'group_name'              => (string) $r['group_name'],
                'flow_type'               => (string) $r['flow_type'],
                'secondary_category_id'   => $secondaryCatId,
                'secondary_category_name' => isset($r['secondary_category_name']) && $r['secondary_category_name'] !== null ? (string) $r['secondary_category_name'] : null,
                'secondary_group_name'    => isset($r['secondary_group_name']) && $r['secondary_group_name'] !== null ? (string) $r['secondary_group_name'] : null,
                'pair_window_days'        => (int) ($r['pair_window_days'] ?? 0),
                'always_review'           => (int) $r['always_review'] === 1,
                'is_active'               => (int) $r['is_active'] === 1,
                'hit_count'               => (int) $r['hit_count'],
                'is_contextual'           => $ruleMode === 'PAIR_BY_AMOUNT'
                    || $r['account_id'] !== null
                    || $r['min_amount'] !== null
                    || $r['max_amount'] !== null
                    || $r['month_mask'] !== null,
            ];
        }, $stmt->fetchAll());
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createRule(TenantContext $ctx, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $validated = $this->validateRuleInput($familyId, $input);

        if ($this->hasPairColumns()) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO categorization_rules (
                    family_id, priority, match_type, pattern, rule_mode, account_id,
                    min_amount, max_amount, month_mask, target_category_id,
                    secondary_category_id, pair_window_days,
                    always_review, is_active
                 ) VALUES (
                    :fid, :prio, :mtype, :pat, :rmode, :aid,
                    :min_amt, :max_amt, :mmask, :cat_id,
                    :sec_cat_id, :pwin,
                    :always, :active
                 )'
            );
            $stmt->execute([
                ':fid'        => $familyId,
                ':prio'       => $validated['priority'],
                ':mtype'      => $validated['match_type'],
                ':pat'        => $validated['pattern'],
                ':rmode'      => $validated['rule_mode'],
                ':aid'        => $validated['account_id'],
                ':min_amt'    => $validated['min_amount'],
                ':max_amt'    => $validated['max_amount'],
                ':mmask'      => $validated['month_mask'],
                ':cat_id'     => $validated['target_category_id'],
                ':sec_cat_id' => $validated['secondary_category_id'],
                ':pwin'       => $validated['pair_window_days'],
                ':always'     => $validated['always_review'],
                ':active'     => $validated['is_active'],
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'INSERT INTO categorization_rules (
                    family_id, priority, match_type, pattern, account_id,
                    min_amount, max_amount, month_mask, target_category_id,
                    always_review, is_active
                 ) VALUES (
                    :fid, :prio, :mtype, :pat, :aid,
                    :min_amt, :max_amt, :mmask, :cat_id,
                    :always, :active
                 )'
            );
            $stmt->execute([
                ':fid'     => $familyId,
                ':prio'    => $validated['priority'],
                ':mtype'   => $validated['match_type'],
                ':pat'     => $validated['pattern'],
                ':aid'     => $validated['account_id'],
                ':min_amt' => $validated['min_amount'],
                ':max_amt' => $validated['max_amount'],
                ':mmask'   => $validated['month_mask'],
                ':cat_id'  => $validated['target_category_id'],
                ':always'  => $validated['always_review'],
                ':active'  => $validated['is_active'],
            ]);
        }

        $ruleId = (int) $this->pdo->lastInsertId();

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORIZATION_RULE_CREATED',
            'categorization_rule',
            (string) $ruleId,
            [
                'pattern'               => $validated['pattern'],
                'rule_mode'             => $validated['rule_mode'],
                'account_id'            => $validated['account_id'],
                'target_category_id'    => $validated['target_category_id'],
                'secondary_category_id' => $validated['secondary_category_id'],
                'pair_window_days'      => $validated['pair_window_days'],
            ]
        );

        return $this->getRuleById($familyId, $ruleId);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateRule(TenantContext $ctx, int $ruleId, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $existing = $this->getRuleById($familyId, $ruleId);

        $merged = array_merge([
            'priority'              => $existing['priority'],
            'match_type'            => $existing['match_type'],
            'pattern'               => $existing['pattern'],
            'rule_mode'             => $existing['rule_mode'],
            'account_id'            => $existing['account_id'],
            'min_amount'            => $existing['min_amount'],
            'max_amount'            => $existing['max_amount'],
            'month_mask'            => $existing['month_mask'],
            'target_category_id'    => $existing['target_category_id'],
            'secondary_category_id' => $existing['secondary_category_id'],
            'pair_window_days'      => $existing['pair_window_days'],
            'always_review'         => $existing['always_review'],
            'is_active'             => $existing['is_active'],
        ], $input);

        $validated = $this->validateRuleInput($familyId, $merged);

        if ($this->hasPairColumns()) {
            $this->pdo->prepare(
                'UPDATE categorization_rules
                 SET priority = :prio,
                     match_type = :mtype,
                     pattern = :pat,
                     rule_mode = :rmode,
                     account_id = :aid,
                     min_amount = :min_amt,
                     max_amount = :max_amt,
                     month_mask = :mmask,
                     target_category_id = :cat_id,
                     secondary_category_id = :sec_cat_id,
                     pair_window_days = :pwin,
                     always_review = :always,
                     is_active = :active
                 WHERE id = :id AND family_id = :fid'
            )->execute([
                ':prio'       => $validated['priority'],
                ':mtype'      => $validated['match_type'],
                ':pat'        => $validated['pattern'],
                ':rmode'      => $validated['rule_mode'],
                ':aid'        => $validated['account_id'],
                ':min_amt'    => $validated['min_amount'],
                ':max_amt'    => $validated['max_amount'],
                ':mmask'      => $validated['month_mask'],
                ':cat_id'     => $validated['target_category_id'],
                ':sec_cat_id' => $validated['secondary_category_id'],
                ':pwin'       => $validated['pair_window_days'],
                ':always'     => $validated['always_review'],
                ':active'     => $validated['is_active'],
                ':id'         => $ruleId,
                ':fid'        => $familyId,
            ]);
        } else {
            $this->pdo->prepare(
                'UPDATE categorization_rules
                 SET priority = :prio,
                     match_type = :mtype,
                     pattern = :pat,
                     account_id = :aid,
                     min_amount = :min_amt,
                     max_amount = :max_amt,
                     month_mask = :mmask,
                     target_category_id = :cat_id,
                     always_review = :always,
                     is_active = :active
                 WHERE id = :id AND family_id = :fid'
            )->execute([
                ':prio'    => $validated['priority'],
                ':mtype'   => $validated['match_type'],
                ':pat'     => $validated['pattern'],
                ':aid'     => $validated['account_id'],
                ':min_amt' => $validated['min_amount'],
                ':max_amt' => $validated['max_amount'],
                ':mmask'   => $validated['month_mask'],
                ':cat_id'  => $validated['target_category_id'],
                ':always'  => $validated['always_review'],
                ':active'  => $validated['is_active'],
                ':id'      => $ruleId,
                ':fid'     => $familyId,
            ]);
        }

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORIZATION_RULE_UPDATED',
            'categorization_rule',
            (string) $ruleId,
            [
                'pattern'               => $validated['pattern'],
                'rule_mode'             => $validated['rule_mode'],
                'account_id'            => $validated['account_id'],
                'secondary_category_id' => $validated['secondary_category_id'],
                'pair_window_days'      => $validated['pair_window_days'],
            ]
        );

        return $this->getRuleById($familyId, $ruleId);
    }

    public function deleteRule(TenantContext $ctx, int $ruleId): void
    {
        $familyId = $ctx->requireFamilyId();
        $stmt = $this->pdo->prepare(
            'DELETE FROM categorization_rules WHERE id = :id AND family_id = :fid'
        );
        $stmt->execute([':id' => $ruleId, ':fid' => $familyId]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('Regeln hittades inte i din familj.');
        }

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORIZATION_RULE_DELETED',
            'categorization_rule',
            (string) $ruleId
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getRuleById(int $familyId, int $ruleId): array
    {
        foreach ($this->listRules($familyId) as $r) {
            if ((int) $r['id'] === $ruleId) {
                return $r;
            }
        }
        throw new RuntimeException('Kategoriseringsregeln hittades inte i din familj.');
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validateRuleInput(int $familyId, array $input): array
    {
        $priority = max(1, min(65000, (int) ($input['priority'] ?? 100)));
        $matchType = strtoupper(trim((string) ($input['match_type'] ?? 'CONTAINS')));
        if (!in_array($matchType, self::VALID_MATCH_TYPES, true)) {
            throw new InvalidArgumentException('Ogiltig matchningstyp (CONTAINS, STARTS_WITH, EXACT, REGEX).');
        }

        $pattern = trim((string) ($input['pattern'] ?? ''));
        if ($pattern === '' || mb_strlen($pattern) > 191) {
            throw new InvalidArgumentException('Mönster/nyckelord måste vara 1–191 tecken.');
        }

        $ruleMode = strtoupper(trim((string) ($input['rule_mode'] ?? 'SINGLE')));
        if (!in_array($ruleMode, self::VALID_RULE_MODES, true)) {
            throw new InvalidArgumentException('Ogiltig regeltyp (SINGLE eller PAIR_BY_AMOUNT).');
        }

        $targetCategoryId = (int) ($input['target_category_id'] ?? 0);
        $catStmt = $this->pdo->prepare('SELECT id, is_active FROM categories WHERE id = :cid AND family_id = :fid LIMIT 1');
        $catStmt->execute([':cid' => $targetCategoryId, ':fid' => $familyId]);
        $catRow = $catStmt->fetch();
        if (!is_array($catRow)) {
            throw new InvalidArgumentException('Ogiltig målkategori för din familj.');
        }
        if ((int) ($catRow['is_active'] ?? 1) !== 1) {
            throw new InvalidArgumentException('Kan inte koppla en mappningsregel till en inaktiv kategori. Välj en aktiv kategori.');
        }

        $secondaryCategoryId = null;
        $pairWindowDays = 0;
        if ($ruleMode === 'PAIR_BY_AMOUNT') {
            if (!$this->hasPairColumns()) {
                throw new InvalidArgumentException('Parregler kräver att databasmigreringen för categorization_rules har körts.');
            }

            $secondaryCategoryId = (int) ($input['secondary_category_id'] ?? 0);
            if ($secondaryCategoryId <= 0) {
                throw new InvalidArgumentException('Välj en kategori för det lägre beloppet vid parregel.');
            }
            $secStmt = $this->pdo->prepare('SELECT id, is_active FROM categories WHERE id = :cid AND family_id = :fid LIMIT 1');
            $secStmt->execute([':cid' => $secondaryCategoryId, ':fid' => $familyId]);
            $secRow = $secStmt->fetch();
            if (!is_array($secRow)) {
                throw new InvalidArgumentException('Ogiltig sekundär kategori (för lägre beloppet) för din familj.');
            }
            if ((int) ($secRow['is_active'] ?? 1) !== 1) {
                throw new InvalidArgumentException('Kan inte koppla en mappningsregel till en inaktiv sekundär kategori. Välj en aktiv kategori.');
            }
            if ($secondaryCategoryId === $targetCategoryId) {
                throw new InvalidArgumentException('Kategori för största och lägre beloppet måste vara olika.');
            }

            $rawWindow = $input['pair_window_days'] ?? 0;
            if ($rawWindow === '' || $rawWindow === null) {
                $pairWindowDays = 0;
            } elseif (is_int($rawWindow) || (is_string($rawWindow) && preg_match('/^-?\d+$/', trim($rawWindow)) === 1)) {
                $pairWindowDays = (int) $rawWindow;
            } else {
                throw new InvalidArgumentException('Tidsfönster (dagar) måste vara ett heltal mellan 0 och ' . self::MAX_PAIR_WINDOW_DAYS . '.');
            }
            if ($pairWindowDays < 0 || $pairWindowDays > self::MAX_PAIR_WINDOW_DAYS) {
                throw new InvalidArgumentException('Tidsfönster (dagar) måste vara mellan 0 och ' . self::MAX_PAIR_WINDOW_DAYS . '.');
            }
        }

        $accountId = null;
        if (isset($input['account_id']) && $input['account_id'] !== '' && $input['account_id'] !== null) {
            $aid = (int) $input['account_id'];
            if ($aid > 0) {
                $accStmt = $this->pdo->prepare('SELECT id FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1');
                $accStmt->execute([':aid' => $aid, ':fid' => $familyId]);
                if ($accStmt->fetch() === false) {
                    throw new InvalidArgumentException('Valt konto tillhör inte din familj.');
                }
                $accountId = $aid;
            }
        }

        $minAmount = null;
        if (isset($input['min_amount']) && trim((string) $input['min_amount']) !== '') {
            $minAmount = DecimalMath::normalize((string) $input['min_amount'], 2);
        }

        $maxAmount = null;
        if (isset($input['max_amount']) && trim((string) $input['max_amount']) !== '') {
            $maxAmount = DecimalMath::normalize((string) $input['max_amount'], 2);
        }

        if ($minAmount !== null && $maxAmount !== null && DecimalMath::compare($minAmount, $maxAmount, 2) > 0) {
            throw new InvalidArgumentException('Min-belopp får inte vara större än max-belopp.');
        }

        $monthMask = null;
        if (isset($input['month_mask']) && $input['month_mask'] !== '' && $input['month_mask'] !== null) {
            $mask = (int) $input['month_mask'];
            if ($mask >= 1 && $mask <= 4095) {
                $monthMask = $mask;
            }
        }

        return [
            'priority'              => $priority,
            'match_type'            => $matchType,
            'pattern'               => $pattern,
            'rule_mode'             => $ruleMode,
            'account_id'            => $accountId,
            'min_amount'            => $minAmount,
            'max_amount'            => $maxAmount,
            'month_mask'            => $monthMask,
            'target_category_id'    => $targetCategoryId,
            'secondary_category_id' => $secondaryCategoryId,
            'pair_window_days'      => $pairWindowDays,
            'always_review'         => !empty($input['always_review']) ? 1 : 0,
            'is_active'             => array_key_exists('is_active', $input) ? (!empty($input['is_active']) ? 1 : 0) : 1,
        ];
    }
}
