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

        $byGroup = [];
        foreach ($categories as $cat) {
            $gid = (int) $cat['category_group_id'];
            $byGroup[$gid][] = [
                'id'                => (int) $cat['id'],
                'category_group_id' => $gid,
                'name'              => (string) $cat['name'],
                'sort_order'        => (int) $cat['sort_order'],
                'is_active'         => (int) $cat['is_active'] === 1,
            ];
        }

        $tree = [];
        foreach ($groups as $g) {
            $gid = (int) $g['id'];
            $tree[] = [
                'id'         => $gid,
                'name'       => (string) $g['name'],
                'flow_type'  => (string) $g['flow_type'],
                'color_hex'  => (string) $g['color_hex'],
                'sort_order' => (int) $g['sort_order'],
                'is_active'  => (int) $g['is_active'] === 1,
                'categories' => $byGroup[$gid] ?? [],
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
        return ((int) $stmt->fetchColumn()) + 10;
    }

    private function nextCategorySortOrder(int $familyId, int $groupId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(MAX(sort_order), 0) FROM categories WHERE family_id = :fid AND category_group_id = :gid'
        );
        $stmt->execute([':fid' => $familyId, ':gid' => $groupId]);
        return ((int) $stmt->fetchColumn()) + 10;
    }

    private function normalizeColor(string $hex): string
    {
        $trimmed = strtoupper(trim($hex));
        if (preg_match('/^#[0-9A-F]{6}$/', $trimmed) === 1) {
            return $trimmed;
        }
        return '#0F766E';
    }
}
