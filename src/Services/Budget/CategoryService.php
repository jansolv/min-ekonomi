<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Budget;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;

/**
 * Hanterar familjens tvånivå-kategorihierarki (category_groups + categories)
 * samt svensk standardmall med 13 huvudkategorier och 43 underkategorier (FR-3.1).
 */
final class CategoryService
{
    public const VALID_FLOW_TYPES = [
        'INCOME',
        'EXPENSE',
        'SAVING',
        'INTERNAL_TRANSFER',
        'REIMBURSABLE',
        'DEBT_AMORTIZATION',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Hämtar hela kategoriträdet för en familj (huvudkategorier med nästlade underkategorier).
     *
     * @return list<array<string, mixed>>
     */
    public function listTree(int $familyId, bool $includeInactive = true): array
    {
        $gSql = 'SELECT id, name, flow_type, color_hex, sort_order, is_active
                 FROM category_groups
                 WHERE family_id = :fid';
        if (!$includeInactive) {
            $gSql .= ' AND (is_active = 1 OR EXISTS (
                SELECT 1 FROM categories c
                WHERE c.family_id = category_groups.family_id
                  AND c.category_group_id = category_groups.id
                  AND c.is_active = 1
            ))';
        }
        $gSql .= ' ORDER BY sort_order ASC, name ASC';

        $gStmt = $this->pdo->prepare($gSql);
        $gStmt->execute([':fid' => $familyId]);
        $groups = $gStmt->fetchAll();

        $cSql = 'SELECT id, category_group_id, name, sort_order, is_active
                 FROM categories
                 WHERE family_id = :fid';
        if (!$includeInactive) {
            $cSql .= ' AND is_active = 1';
        }
        $cSql .= ' ORDER BY sort_order ASC, name ASC';

        $cStmt = $this->pdo->prepare($cSql);
        $cStmt->execute([':fid' => $familyId]);
        $categories = $cStmt->fetchAll();

        $usageMap = $this->loadCategoryUsageMap($familyId);
        $groupCatCounts = $this->loadGroupCategoryCounts($familyId);

        $byGroup = [];
        foreach ($categories as $cat) {
            $cid = (int) $cat['id'];
            $gid = (int) $cat['category_group_id'];
            $u = $usageMap[$cid] ?? ['transactions' => 0, 'splits' => 0, 'rules' => 0, 'budget_lines' => 0];
            $usageTotal = $u['transactions'] + $u['splits'] + $u['rules'] + $u['budget_lines'];
            $byGroup[$gid][] = [
                'id'                => $cid,
                'category_group_id' => $gid,
                'name'              => (string) $cat['name'],
                'sort_order'        => (int) $cat['sort_order'],
                'is_active'         => (int) $cat['is_active'] === 1,
                'usage'             => $u,
                'can_delete'        => $usageTotal === 0,
            ];
        }

        $tree = [];
        foreach ($groups as $g) {
            $gid = (int) $g['id'];
            $totalCatCount = $groupCatCounts[$gid] ?? 0;
            $tree[] = [
                'id'                     => $gid,
                'name'                   => (string) $g['name'],
                'flow_type'              => (string) $g['flow_type'],
                'color_hex'              => (string) $g['color_hex'],
                'sort_order'             => (int) $g['sort_order'],
                'is_active'              => (int) $g['is_active'] === 1,
                'total_categories_count' => $totalCatCount,
                'can_delete'             => $totalCatCount === 0,
                'categories'             => $byGroup[$gid] ?? [],
            ];
        }

        return $tree;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createGroup(TenantContext $ctx, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $name = trim((string) ($input['name'] ?? ''));
        $flowType = strtoupper(trim((string) ($input['flow_type'] ?? 'EXPENSE')));
        $colorHex = $this->normalizeColor((string) ($input['color_hex'] ?? '#0F766E'));
        $sortOrder = max(0, min(65000, (int) ($input['sort_order'] ?? $this->nextGroupSortOrder($familyId))));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Huvudkategorinamn måste vara 2–100 tecken.');
        }
        if (!in_array($flowType, self::VALID_FLOW_TYPES, true)) {
            throw new InvalidArgumentException('Ogiltig flödestyp (flow_type).');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO category_groups (family_id, name, flow_type, color_hex, sort_order, is_active)
             VALUES (:fid, :name, :flow, :color, :sort, 1)'
        );
        $stmt->execute([
            ':fid'   => $familyId,
            ':name'  => $name,
            ':flow'  => $flowType,
            ':color' => $colorHex,
            ':sort'  => $sortOrder,
        ]);

        $id = (int) $this->pdo->lastInsertId();

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORY_GROUP_CREATED',
            'category_group',
            (string) $id,
            ['name' => $name, 'flow_type' => $flowType]
        );

        return [
            'id'         => $id,
            'name'       => $name,
            'flow_type'  => $flowType,
            'color_hex'  => $colorHex,
            'sort_order' => $sortOrder,
            'is_active'  => true,
            'categories' => [],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateGroup(TenantContext $ctx, int $groupId, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $stmt = $this->pdo->prepare('SELECT * FROM category_groups WHERE id = :id AND family_id = :fid LIMIT 1');
        $stmt->execute([':id' => $groupId, ':fid' => $familyId]);
        $existing = $stmt->fetch();

        if (!is_array($existing)) {
            throw new RuntimeException('Huvudkategorin hittades inte.');
        }

        $name = array_key_exists('name', $input) ? trim((string) $input['name']) : (string) $existing['name'];
        $flowType = array_key_exists('flow_type', $input)
            ? strtoupper(trim((string) $input['flow_type']))
            : (string) $existing['flow_type'];
        $colorHex = array_key_exists('color_hex', $input)
            ? $this->normalizeColor((string) $input['color_hex'])
            : (string) $existing['color_hex'];
        $sortOrder = array_key_exists('sort_order', $input)
            ? max(0, min(65000, (int) $input['sort_order']))
            : (int) $existing['sort_order'];
        $isActive = array_key_exists('is_active', $input)
            ? ((bool) $input['is_active'] ? 1 : 0)
            : (int) $existing['is_active'];

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Huvudkategorinamn måste vara 2–100 tecken.');
        }
        if (!in_array($flowType, self::VALID_FLOW_TYPES, true)) {
            throw new InvalidArgumentException('Ogiltig flödestyp (flow_type).');
        }

        $this->pdo->prepare(
            'UPDATE category_groups
             SET name = :name, flow_type = :flow, color_hex = :color, sort_order = :sort, is_active = :active
             WHERE id = :id AND family_id = :fid'
        )->execute([
            ':name'   => $name,
            ':flow'   => $flowType,
            ':color'  => $colorHex,
            ':sort'   => $sortOrder,
            ':active' => $isActive,
            ':id'     => $groupId,
            ':fid'    => $familyId,
        ]);

        return [
            'id'         => $groupId,
            'name'       => $name,
            'flow_type'  => $flowType,
            'color_hex'  => $colorHex,
            'sort_order' => $sortOrder,
            'is_active'  => $isActive === 1,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createCategory(TenantContext $ctx, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $groupId = (int) ($input['category_group_id'] ?? 0);
        $name = trim((string) ($input['name'] ?? ''));

        if ($groupId <= 0) {
            throw new InvalidArgumentException('Välj en huvudkategori.');
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Underkategorinamn måste vara 2–100 tecken.');
        }

        $this->assertGroupBelongsToFamily($familyId, $groupId);
        $sortOrder = max(0, min(65000, (int) ($input['sort_order'] ?? $this->nextCategorySortOrder($familyId, $groupId))));

        $stmt = $this->pdo->prepare(
            'INSERT INTO categories (family_id, category_group_id, name, sort_order, is_active)
             VALUES (:fid, :gid, :name, :sort, 1)'
        );
        $stmt->execute([
            ':fid'  => $familyId,
            ':gid'  => $groupId,
            ':name' => $name,
            ':sort' => $sortOrder,
        ]);

        $id = (int) $this->pdo->lastInsertId();

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORY_CREATED',
            'category',
            (string) $id,
            ['category_group_id' => $groupId, 'name' => $name]
        );

        return [
            'id'                => $id,
            'category_group_id' => $groupId,
            'name'              => $name,
            'sort_order'        => $sortOrder,
            'is_active'         => true,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateCategory(TenantContext $ctx, int $categoryId, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $stmt = $this->pdo->prepare('SELECT * FROM categories WHERE id = :id AND family_id = :fid LIMIT 1');
        $stmt->execute([':id' => $categoryId, ':fid' => $familyId]);
        $existing = $stmt->fetch();

        if (!is_array($existing)) {
            throw new RuntimeException('Underkategorin hittades inte.');
        }

        $groupId = array_key_exists('category_group_id', $input)
            ? (int) $input['category_group_id']
            : (int) $existing['category_group_id'];
        $this->assertGroupBelongsToFamily($familyId, $groupId);

        $name = array_key_exists('name', $input) ? trim((string) $input['name']) : (string) $existing['name'];
        $sortOrder = array_key_exists('sort_order', $input)
            ? max(0, min(65000, (int) $input['sort_order']))
            : (int) $existing['sort_order'];
        $isActive = array_key_exists('is_active', $input)
            ? ((bool) $input['is_active'] ? 1 : 0)
            : (int) $existing['is_active'];

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Underkategorinamn måste vara 2–100 tecken.');
        }

        // Spärr: blockera inaktivering om mappningsregler pekar på kategorin
        if ($isActive === 0 && (int) $existing['is_active'] === 1) {
            $rulePatterns = $this->loadRulesReferencingCategory($familyId, $categoryId);
            if ($rulePatterns !== []) {
                $count = count($rulePatterns);
                $examples = array_map(static fn (string $p): string => "'" . $p . "'", array_slice($rulePatterns, 0, 3));
                $exampleSuffix = $count > 3 ? ', …' : '';
                $word = $count === 1 ? 'mappningsregel' : 'mappningsregler';
                throw new RuntimeException(
                    sprintf(
                        'Kan inte inaktivera kategorin eftersom %d %s fortfarande pekar på den (t.ex. %s%s). Ändra eller ta bort reglerna först.',
                        $count,
                        $word,
                        implode(', ', $examples),
                        $exampleSuffix
                    ),
                    409
                );
            }
        }

        $this->pdo->prepare(
            'UPDATE categories
             SET category_group_id = :gid, name = :name, sort_order = :sort, is_active = :active
             WHERE id = :id AND family_id = :fid'
        )->execute([
            ':gid'    => $groupId,
            ':name'   => $name,
            ':sort'   => $sortOrder,
            ':active' => $isActive,
            ':id'     => $categoryId,
            ':fid'    => $familyId,
        ]);

        return [
            'id'                => $categoryId,
            'category_group_id' => $groupId,
            'name'              => $name,
            'sort_order'        => $sortOrder,
            'is_active'         => $isActive === 1,
        ];
    }

    /**
     * Sparar ny anpassad ordning (sort_order = 1, 2, 3, ...) för huvudkategorier eller
     * underkategorier inom en angiven huvudkategori. Strikt TenantGuard- och gruppvalidering.
     *
     * @param list<int|string> $orderedIds
     * @return array{type: string, group_id: int|null, ordered_ids: list<int>, groups: list<array<string, mixed>>}
     */
    public function reorder(TenantContext $ctx, string $type, array $orderedIds, ?int $groupId = null): array
    {
        $familyId = $ctx->requireFamilyId();
        $normalizedType = strtolower(trim($type));

        if (!in_array($normalizedType, ['groups', 'categories'], true)) {
            throw new InvalidArgumentException('Ogiltig sorteringstyp (ange groups eller categories).');
        }

        $cleanIds = [];
        $seen = [];
        foreach ($orderedIds as $rawId) {
            if (!is_int($rawId) && !ctype_digit((string) $rawId)) {
                throw new InvalidArgumentException('ordered_ids får endast innehålla positiva heltal.');
            }
            $id = (int) $rawId;
            if ($id <= 0) {
                throw new InvalidArgumentException('ordered_ids får endast innehålla positiva heltal.');
            }
            if (isset($seen[$id])) {
                throw new InvalidArgumentException('ordered_ids får inte innehålla dubbletter.');
            }
            $seen[$id] = true;
            $cleanIds[] = $id;
        }

        if ($cleanIds === []) {
            throw new InvalidArgumentException('ordered_ids får inte vara tom.');
        }

        if ($normalizedType === 'categories' && ($groupId === null || $groupId <= 0)) {
            throw new InvalidArgumentException('Ange giltigt group_id vid sortering av underkategorier.');
        }

        $finalOrder = Database::transaction(function (PDO $tx) use ($familyId, $normalizedType, $cleanIds, $groupId): array {
            if ($normalizedType === 'groups') {
                $stmt = $tx->prepare(
                    'SELECT id FROM category_groups WHERE family_id = :fid ORDER BY sort_order ASC, name ASC, id ASC'
                );
                $stmt->execute([':fid' => $familyId]);
                $existingIds = array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll());
                $existingMap = array_fill_keys($existingIds, true);

                foreach ($cleanIds as $id) {
                    if (!isset($existingMap[$id])) {
                        throw new RuntimeException('En eller flera huvudkategorier tillhör inte din familj eller saknas.', 403);
                    }
                }

                $ordered = $cleanIds;
                foreach ($existingIds as $eid) {
                    if (!isset($existingMap[$eid])) {
                        continue;
                    }
                    if (!in_array($eid, $cleanIds, true)) {
                        $ordered[] = $eid;
                    }
                }

                $upd = $tx->prepare('UPDATE category_groups SET sort_order = :sort WHERE id = :id AND family_id = :fid');
                $pos = 1;
                foreach ($ordered as $gid) {
                    $upd->execute([':sort' => $pos, ':id' => $gid, ':fid' => $familyId]);
                    $pos++;
                }

                return $ordered;
            }

            // categories inom specifik huvudkategori
            $grpCheck = $tx->prepare('SELECT id FROM category_groups WHERE id = :gid AND family_id = :fid LIMIT 1');
            $grpCheck->execute([':gid' => $groupId, ':fid' => $familyId]);
            if ($grpCheck->fetch() === false) {
                throw new RuntimeException('Huvudkategorin tillhör inte din familj eller saknas.', 403);
            }

            $stmt = $tx->prepare(
                'SELECT id FROM categories WHERE family_id = :fid AND category_group_id = :gid ORDER BY sort_order ASC, name ASC, id ASC'
            );
            $stmt->execute([':fid' => $familyId, ':gid' => $groupId]);
            $existingIds = array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll());
            $existingMap = array_fill_keys($existingIds, true);

            foreach ($cleanIds as $id) {
                if (!isset($existingMap[$id])) {
                    throw new RuntimeException('En eller flera underkategorier tillhör inte vald huvudkategori eller din familj.', 403);
                }
            }

            $ordered = $cleanIds;
            foreach ($existingIds as $eid) {
                if (!in_array($eid, $cleanIds, true)) {
                    $ordered[] = $eid;
                }
            }

            $upd = $tx->prepare(
                'UPDATE categories SET sort_order = :sort WHERE id = :id AND family_id = :fid AND category_group_id = :gid'
            );
            $pos = 1;
            foreach ($ordered as $cid) {
                $upd->execute([':sort' => $pos, ':id' => $cid, ':fid' => $familyId, ':gid' => $groupId]);
                $pos++;
            }

            return $ordered;
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORIES_REORDERED',
            $normalizedType === 'groups' ? 'category_group' : 'category',
            $groupId !== null ? (string) $groupId : null,
            ['type' => $normalizedType, 'group_id' => $groupId, 'count' => count($finalOrder)]
        );

        return [
            'type'        => $normalizedType,
            'group_id'    => $normalizedType === 'categories' ? $groupId : null,
            'ordered_ids' => $finalOrder,
            'groups'      => $this->listTree($familyId, true),
        ];
    }

    /**
     * Raderar en oanvänd underkategori permanent (inkl. 0.00-budgetrader och AI-förslag).
     * Blockerar radering med HTTP 409-kod om transaktioner, splittar, regler eller nollskild budget finns.
     *
     * @return array{entity: string, id: int, name: string}
     */
    public function deleteCategory(TenantContext $ctx, int $categoryId): array
    {
        $familyId = $ctx->requireFamilyId();
        $stmt = $this->pdo->prepare('SELECT id, name FROM categories WHERE id = :id AND family_id = :fid LIMIT 1');
        $stmt->execute([':id' => $categoryId, ':fid' => $familyId]);
        $cat = $stmt->fetch();

        if (!is_array($cat)) {
            throw new RuntimeException('Underkategorin hittades inte.', 404);
        }

        $catName = (string) $cat['name'];
        $usage = $this->countCategoryUsage($this->pdo, $familyId, $categoryId);
        if (($usage['transactions'] + $usage['splits'] + $usage['rules'] + $usage['budget_lines']) > 0) {
            throw new RuntimeException($this->formatUsageBlockMessage($catName, $usage), 409);
        }

        Database::transaction(function (PDO $tx) use ($familyId, $categoryId): void {
            $this->purgeUnusedCategoryAndRefs($tx, $familyId, $categoryId);
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORY_DELETED',
            'category',
            (string) $categoryId,
            ['name' => $catName]
        );

        return [
            'entity' => 'category',
            'id'     => $categoryId,
            'name'   => $catName,
        ];
    }

    /**
     * Raderar en tom huvudkategori permanent. Blockerar med kod 409 om underkategorier finns kvar.
     *
     * @return array{entity: string, id: int, name: string}
     */
    public function deleteGroup(TenantContext $ctx, int $groupId): array
    {
        $familyId = $ctx->requireFamilyId();
        $stmt = $this->pdo->prepare('SELECT id, name FROM category_groups WHERE id = :id AND family_id = :fid LIMIT 1');
        $stmt->execute([':id' => $groupId, ':fid' => $familyId]);
        $grp = $stmt->fetch();

        if (!is_array($grp)) {
            throw new RuntimeException('Huvudkategorin hittades inte.', 404);
        }

        $grpName = (string) $grp['name'];
        $cntStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM categories WHERE family_id = :fid AND category_group_id = :gid'
        );
        $cntStmt->execute([':fid' => $familyId, ':gid' => $groupId]);
        if ((int) $cntStmt->fetchColumn() > 0) {
            throw new RuntimeException('Ta bort eller flytta alla underkategorier i gruppen innan huvudkategorin raderas.', 409);
        }

        Database::transaction(static function (PDO $tx) use ($familyId, $groupId): void {
            $tx->prepare('DELETE FROM category_groups WHERE id = :id AND family_id = :fid')
                ->execute([':id' => $groupId, ':fid' => $familyId]);
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORY_GROUP_DELETED',
            'category_group',
            (string) $groupId,
            ['name' => $grpName]
        );

        return [
            'entity' => 'group',
            'id'     => $groupId,
            'name'   => $grpName,
        ];
    }

    /**
     * Rullar tillbaka oanvända delar av den svenska standardmallen (13/43) utan att röra
     * kategorier som har transaktioner, splittar, regler eller aktiva budgetbelopp.
     *
     * @return array{
     *   deleted_categories_count: int,
     *   deleted_groups_count: int,
     *   kept_in_use_count: int,
     *   kept_category_names: list<string>
     * }
     */
    public function rollbackStandardTemplate(TenantContext $ctx): array
    {
        $familyId = $ctx->requireFamilyId();
        $template = self::swedishDefaultTemplate();

        $templateGroupNames = [];
        $templateCatNames = [];
        foreach ($template as $groupDef) {
            $templateGroupNames[mb_strtolower(trim($groupDef['name']), 'UTF-8')] = true;
            foreach ($groupDef['categories'] as $catName) {
                $templateCatNames[mb_strtolower(trim($catName), 'UTF-8')] = true;
            }
        }

        $stats = Database::transaction(function (PDO $tx) use ($familyId, $templateGroupNames, $templateCatNames): array {
            $deletedCategories = 0;
            $deletedGroups = 0;
            $keptInUse = 0;
            $keptNames = [];

            $usageMap = $this->loadCategoryUsageMap($familyId, $tx);

            $catStmt = $tx->prepare('SELECT id, name FROM categories WHERE family_id = :fid ORDER BY id ASC');
            $catStmt->execute([':fid' => $familyId]);
            foreach ($catStmt->fetchAll() as $row) {
                $cid = (int) $row['id'];
                $name = (string) $row['name'];
                $norm = mb_strtolower(trim($name), 'UTF-8');
                if (!isset($templateCatNames[$norm])) {
                    continue;
                }

                $u = $usageMap[$cid] ?? ['transactions' => 0, 'splits' => 0, 'rules' => 0, 'budget_lines' => 0];
                if (($u['transactions'] + $u['splits'] + $u['rules'] + $u['budget_lines']) > 0) {
                    $keptInUse++;
                    $keptNames[] = $name;
                    continue;
                }

                $this->purgeUnusedCategoryAndRefs($tx, $familyId, $cid);
                $deletedCategories++;
            }

            $cntStmt = $tx->prepare(
                'SELECT COUNT(*) FROM categories WHERE family_id = :fid AND category_group_id = :gid'
            );
            $delGrpStmt = $tx->prepare(
                'DELETE FROM category_groups WHERE id = :id AND family_id = :fid'
            );

            $grpStmt = $tx->prepare('SELECT id, name FROM category_groups WHERE family_id = :fid ORDER BY id ASC');
            $grpStmt->execute([':fid' => $familyId]);
            foreach ($grpStmt->fetchAll() as $gRow) {
                $gid = (int) $gRow['id'];
                $gNorm = mb_strtolower(trim((string) $gRow['name']), 'UTF-8');
                if (!isset($templateGroupNames[$gNorm])) {
                    continue;
                }

                $cntStmt->execute([':fid' => $familyId, ':gid' => $gid]);
                if ((int) $cntStmt->fetchColumn() === 0) {
                    $delGrpStmt->execute([':id' => $gid, ':fid' => $familyId]);
                    $deletedGroups += $delGrpStmt->rowCount();
                }
            }

            return [
                'deleted_categories_count' => $deletedCategories,
                'deleted_groups_count'     => $deletedGroups,
                'kept_in_use_count'        => $keptInUse,
                'kept_category_names'      => $keptNames,
            ];
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORY_TEMPLATE_ROLLED_BACK',
            'category_group',
            null,
            $stats
        );

        return $stats;
    }

    /**
     * Laddar idempotent den svenska standardmallen (13 huvudkategorier och 43 underkategorier).
     *
     * @return array{groups_created: int, categories_created: int}
     */
    public function seedSwedishDefaultTemplate(TenantContext $ctx): array
    {
        $familyId = $ctx->requireFamilyId();
        $template = self::swedishDefaultTemplate();

        $stats = Database::transaction(static function (PDO $tx) use ($familyId, $template): array {
            $groupsCreated = 0;
            $categoriesCreated = 0;

            $findGroup = $tx->prepare('SELECT id FROM category_groups WHERE family_id = :fid AND name = :name LIMIT 1');
            $insertGroup = $tx->prepare(
                'INSERT INTO category_groups (family_id, name, flow_type, color_hex, sort_order, is_active)
                 VALUES (:fid, :name, :flow, :color, :sort, 1)'
            );
            $findCat = $tx->prepare(
                'SELECT id FROM categories WHERE family_id = :fid AND category_group_id = :gid AND name = :name LIMIT 1'
            );
            $insertCat = $tx->prepare(
                'INSERT INTO categories (family_id, category_group_id, name, sort_order, is_active)
                 VALUES (:fid, :gid, :name, :sort, 1)'
            );

            $groupOrder = 10;
            foreach ($template as $groupDef) {
                $findGroup->execute([':fid' => $familyId, ':name' => $groupDef['name']]);
                $gRow = $findGroup->fetch();

                if (is_array($gRow)) {
                    $groupId = (int) $gRow['id'];
                } else {
                    $insertGroup->execute([
                        ':fid'   => $familyId,
                        ':name'  => $groupDef['name'],
                        ':flow'  => $groupDef['flow_type'],
                        ':color' => $groupDef['color_hex'],
                        ':sort'  => $groupOrder,
                    ]);
                    $groupId = (int) $tx->lastInsertId();
                    $groupsCreated++;
                }

                $catOrder = 10;
                foreach ($groupDef['categories'] as $catName) {
                    $findCat->execute([':fid' => $familyId, ':gid' => $groupId, ':name' => $catName]);
                    if ($findCat->fetch() === false) {
                        $insertCat->execute([
                            ':fid'  => $familyId,
                            ':gid'  => $groupId,
                            ':name' => $catName,
                            ':sort' => $catOrder,
                        ]);
                        $categoriesCreated++;
                    }
                    $catOrder += 10;
                }

                $groupOrder += 10;
            }

            return [
                'groups_created'     => $groupsCreated,
                'categories_created' => $categoriesCreated,
            ];
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'CATEGORY_TEMPLATE_SEEDED',
            'category_group',
            null,
            $stats
        );

        return $stats;
    }

    /**
     * Svensk standardmall: 13 huvudkategorier och 43 underkategorier (alla 6 flow_types representerade).
     *
     * @return list<array{name: string, flow_type: string, color_hex: string, categories: list<string>}>
     */
    public static function swedishDefaultTemplate(): array
    {
        return [
            [
                'name'       => 'Intäkter',
                'flow_type'  => 'INCOME',
                'color_hex'  => '#059669',
                'categories' => ['Lön', 'Barnbidrag', 'Utdelning & Ränta', 'Övriga inkomster'],
            ],
            [
                'name'       => 'Boende & Hus',
                'flow_type'  => 'EXPENSE',
                'color_hex'  => '#0F766E',
                'categories' => ['Hus - ränta', 'Hus - el', 'Hus - vatten & sopor', 'Hus - försäkring', 'Hus - underhåll'],
            ],
            [
                'name'       => 'Fritidshus (Nfj)',
                'flow_type'  => 'EXPENSE',
                'color_hex'  => '#2563EB',
                'categories' => ['Nfj - ränta', 'Nfj - el', 'Nfj - vatten & sopor', 'Nfj - underhåll'],
            ],
            [
                'name'       => 'Mat & Hushåll',
                'flow_type'  => 'EXPENSE',
                'color_hex'  => '#D97706',
                'categories' => ['Dagligvaror', 'Restaurang & Café', 'Hushåll & Apotek'],
            ],
            [
                'name'       => 'Transport & Bil',
                'flow_type'  => 'EXPENSE',
                'color_hex'  => '#475569',
                'categories' => ['Drivmedel & Laddning', 'Bilförsäkring & Skatt', 'Bilservice & Däck', 'Kollektivtrafik & Parkering'],
            ],
            [
                'name'       => 'Barn & Familj',
                'flow_type'  => 'EXPENSE',
                'color_hex'  => '#7C3AED',
                'categories' => ['Förskola & Fritids', 'Barnaktiviteter', 'Barnkläder & Utrustning'],
            ],
            [
                'name'       => 'Hälsa & Kläder',
                'flow_type'  => 'EXPENSE',
                'color_hex'  => '#E11D48',
                'categories' => ['Sjukvård & Tandvård', 'Träning & Friskvård', 'Kläder & Skor', 'Frisör & Personvård'],
            ],
            [
                'name'       => 'Media & Kommunikation',
                'flow_type'  => 'EXPENSE',
                'color_hex'  => '#2563EB',
                'categories' => ['Bredband & Mobil', 'Streaming & Tidningar', 'Programvara & Bankavgifter'],
            ],
            [
                'name'       => 'Fritid & Resor',
                'flow_type'  => 'EXPENSE',
                'color_hex'  => '#D97706',
                'categories' => ['Resor & Semester', 'Nöje & Kultur', 'Presenter & Övrigt'],
            ],
            [
                'name'       => 'Sparande & Investeringar',
                'flow_type'  => 'SAVING',
                'color_hex'  => '#059669',
                'categories' => ['Månadssparande Avanza', 'Buffertsparande', 'Målsparande'],
            ],
            [
                'name'       => 'Amortering',
                'flow_type'  => 'DEBT_AMORTIZATION',
                'color_hex'  => '#475569',
                'categories' => ['Amortering huslån', 'Amortering fritidshus', 'CSN-amortering'],
            ],
            [
                'name'       => 'Tjänsteutgifter',
                'flow_type'  => 'REIMBURSABLE',
                'color_hex'  => '#7C3AED',
                'categories' => ['Tjänsteresor & Utlägg', 'Utlägg anhöriga'],
            ],
            [
                'name'       => 'Interna överföringar',
                'flow_type'  => 'INTERNAL_TRANSFER',
                'color_hex'  => '#475569',
                'categories' => ['Överföring egna konton', 'Kreditkortsbetalning'],
            ],
        ];
    }

    /**
     * Härleder lämplig flow_type från svenskt huvudkategorinamn (används bl.a. vid Excel Seed).
     */
    public static function inferFlowType(string $groupName): string
    {
        $lower = mb_strtolower(trim($groupName), 'UTF-8');

        if (preg_match('/intäkt|inkomst|lön/u', $lower) === 1) {
            return 'INCOME';
        }
        if (preg_match('/sparande|investering/u', $lower) === 1) {
            return 'SAVING';
        }
        if (preg_match('/överföring|transfer/u', $lower) === 1) {
            return 'INTERNAL_TRANSFER';
        }
        if (preg_match('/tjänsteutg|utlägg|fordr/u', $lower) === 1) {
            return 'REIMBURSABLE';
        }
        if (preg_match('/amorter/u', $lower) === 1) {
            return 'DEBT_AMORTIZATION';
        }

        return 'EXPENSE';
    }

    private function assertGroupBelongsToFamily(int $familyId, int $groupId): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM category_groups WHERE id = :id AND family_id = :fid LIMIT 1');
        $stmt->execute([':id' => $groupId, ':fid' => $familyId]);
        if ($stmt->fetch() === false) {
            throw new RuntimeException('Huvudkategorin tillhör inte din familj.');
        }
    }

    private function nextGroupSortOrder(int $familyId): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM category_groups WHERE family_id = :fid');
        $stmt->execute([':fid' => $familyId]);
        return ((int) $stmt->fetchColumn()) + 1;
    }

    private function nextCategorySortOrder(int $familyId, int $groupId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(MAX(sort_order), 0) FROM categories WHERE family_id = :fid AND category_group_id = :gid'
        );
        $stmt->execute([':fid' => $familyId, ':gid' => $groupId]);
        return ((int) $stmt->fetchColumn()) + 1;
    }

    private function normalizeColor(string $hex): string
    {
        $trimmed = strtoupper(trim($hex));
        if (preg_match('/^#[0-9A-F]{6}$/', $trimmed) === 1) {
            return $trimmed;
        }
        return '#0F766E';
    }

    /**
     * Hämtar antal kopplingar per underkategori (transaktioner, splittar, regler, budgetbelopp != 0).
     *
     * @return array<int, array{transactions: int, splits: int, rules: int, budget_lines: int}>
     */
    private function loadCategoryUsageMap(int $familyId, ?PDO $db = null): array
    {
        $conn = $db ?? $this->pdo;
        $map = [];

        $queries = [
            'transactions' => 'SELECT category_id AS cid, COUNT(*) AS cnt FROM bank_transactions WHERE family_id = :fid AND category_id IS NOT NULL GROUP BY category_id',
            'splits'       => 'SELECT category_id AS cid, COUNT(*) AS cnt FROM transaction_splits WHERE family_id = :fid GROUP BY category_id',
            'rules'        => 'SELECT target_category_id AS cid, COUNT(*) AS cnt FROM categorization_rules WHERE family_id = :fid GROUP BY target_category_id',
            'budget_lines' => 'SELECT category_id AS cid, COUNT(*) AS cnt FROM budget_lines WHERE family_id = :fid AND (amount_sek + 0) <> 0 GROUP BY category_id',
        ];

        foreach ($queries as $field => $sql) {
            try {
                $stmt = $conn->prepare($sql);
                $stmt->execute([':fid' => $familyId]);
                foreach ($stmt->fetchAll() as $r) {
                    $cid = (int) $r['cid'];
                    if (!isset($map[$cid])) {
                        $map[$cid] = ['transactions' => 0, 'splits' => 0, 'rules' => 0, 'budget_lines' => 0];
                    }
                    $map[$cid][$field] = (int) $r['cnt'];
                }
            } catch (\Throwable) {
                // Om någon tabell saknas i minimalt testschema fortsätt säkert
            }
        }

        // Inkludera även sekundära målkategorier för parregler (om kolumnen finns)
        try {
            $secStmt = $conn->prepare(
                'SELECT secondary_category_id AS cid, COUNT(*) AS cnt
                 FROM categorization_rules
                 WHERE family_id = :fid AND secondary_category_id IS NOT NULL
                 GROUP BY secondary_category_id'
            );
            $secStmt->execute([':fid' => $familyId]);
            foreach ($secStmt->fetchAll() as $r) {
                $cid = (int) $r['cid'];
                if (!isset($map[$cid])) {
                    $map[$cid] = ['transactions' => 0, 'splits' => 0, 'rules' => 0, 'budget_lines' => 0];
                }
                $map[$cid]['rules'] += (int) $r['cnt'];
            }
        } catch (\Throwable) {
            // Minimala scheman utan secondary_category_id ignoreras säkert
        }

        return $map;
    }

    /**
     * Hämtar mönster för alla mappningsregler (både primära och sekundära) som pekar på en kategori.
     *
     * @return list<string>
     */
    private function loadRulesReferencingCategory(int $familyId, int $categoryId): array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT pattern FROM categorization_rules
                 WHERE family_id = :fid
                   AND (target_category_id = :cid1 OR secondary_category_id = :cid2)
                 ORDER BY priority ASC, id ASC'
            );
            $stmt->execute([':fid' => $familyId, ':cid1' => $categoryId, ':cid2' => $categoryId]);
            return array_values(array_filter(
                array_map(static fn (array $r): string => trim((string) ($r['pattern'] ?? '')), $stmt->fetchAll()),
                static fn (string $p): bool => $p !== ''
            ));
        } catch (\Throwable) {
            try {
                $stmt = $this->pdo->prepare(
                    'SELECT pattern FROM categorization_rules
                     WHERE family_id = :fid AND target_category_id = :cid
                     ORDER BY priority ASC, id ASC'
                );
                $stmt->execute([':fid' => $familyId, ':cid' => $categoryId]);
                return array_values(array_filter(
                    array_map(static fn (array $r): string => trim((string) ($r['pattern'] ?? '')), $stmt->fetchAll()),
                    static fn (string $p): bool => $p !== ''
                ));
            } catch (\Throwable) {
                return [];
            }
        }
    }

    /**
     * @return array<int, int>
     */
    private function loadGroupCategoryCounts(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT category_group_id, COUNT(*) AS cnt FROM categories WHERE family_id = :fid GROUP BY category_group_id'
        );
        $stmt->execute([':fid' => $familyId]);
        $map = [];
        foreach ($stmt->fetchAll() as $r) {
            $map[(int) $r['category_group_id']] = (int) $r['cnt'];
        }
        return $map;
    }

    /**
     * @return array{transactions: int, splits: int, rules: int, budget_lines: int}
     */
    private function countCategoryUsage(PDO $db, int $familyId, int $categoryId): array
    {
        $count = static function (string $sql) use ($db, $familyId, $categoryId): int {
            try {
                $st = $db->prepare($sql);
                $st->execute([':fid' => $familyId, ':cid' => $categoryId]);
                return (int) $st->fetchColumn();
            } catch (\Throwable) {
                return 0;
            }
        };

        return [
            'transactions' => $count('SELECT COUNT(*) FROM bank_transactions WHERE family_id = :fid AND category_id = :cid'),
            'splits'       => $count('SELECT COUNT(*) FROM transaction_splits WHERE family_id = :fid AND category_id = :cid'),
            'rules'        => $count('SELECT COUNT(*) FROM categorization_rules WHERE family_id = :fid AND target_category_id = :cid'),
            'budget_lines' => $count('SELECT COUNT(*) FROM budget_lines WHERE family_id = :fid AND category_id = :cid AND (amount_sek + 0) <> 0'),
        ];
    }

    /**
     * @param array{transactions: int, splits: int, rules: int, budget_lines: int} $usage
     */
    private function formatUsageBlockMessage(string $catName, array $usage): string
    {
        $parts = [];
        if ($usage['transactions'] > 0) {
            $parts[] = $usage['transactions'] . ' transaktion' . ($usage['transactions'] === 1 ? '' : 'er');
        }
        if ($usage['splits'] > 0) {
            $parts[] = $usage['splits'] . ' splitt' . ($usage['splits'] === 1 ? '' : 'ar');
        }
        if ($usage['rules'] > 0) {
            $parts[] = $usage['rules'] . ' regel' . ($usage['rules'] === 1 ? '' : 'r');
        }
        if ($usage['budget_lines'] > 0) {
            $parts[] = $usage['budget_lines'] . ' aktiva budgetbelopp';
        }

        return sprintf(
            'Kategorin "%s" kan inte raderas eftersom den har %s. Inaktivera den istället.',
            $catName,
            implode(', ', $parts)
        );
    }

    private function purgeUnusedCategoryAndRefs(PDO $tx, int $familyId, int $categoryId): void
    {
        try {
            $tx->prepare(
                'DELETE FROM budget_lines WHERE family_id = :fid AND category_id = :cid AND (amount_sek + 0) = 0'
            )->execute([':fid' => $familyId, ':cid' => $categoryId]);
        } catch (\Throwable) {
            // Ignorera om tabellen saknas
        }

        try {
            $tx->prepare(
                'DELETE FROM ai_categorization_suggestions WHERE family_id = :fid AND suggested_category_id = :cid'
            )->execute([':fid' => $familyId, ':cid' => $categoryId]);
        } catch (\Throwable) {
            // Ignorera om tabellen saknas
        }

        $tx->prepare('DELETE FROM categories WHERE id = :id AND family_id = :fid')
            ->execute([':id' => $categoryId, ':fid' => $familyId]);
    }
}
