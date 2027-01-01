<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Accounts;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Enda centrala sanningen för kontosynlighet, ägarskap och läsfullmakter (Fas 2.2, v2.2.0).
 *
 * Säkerhetsregler:
 * - Ett PENSION-konto måste alltid ha owner_user_id satt till en aktiv medlem i samma family_id.
 * - Ett PENSION-konto är strikt privat som standard: även FAMILY_ADMIN saknar insyn utan aktiv
 *   READ_ONLY-rad i account_access_grants.
 * - Endast owner_user_id får ändra, uppdatera saldo, importera till eller ge/återkalla fullmakt
 *   för ett PENSION-konto.
 * - Övriga 6 kontoklasser förblir synliga för hela familjen.
 */
final class AccountVisibilityService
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

    public function hasOwnerColumn(): bool
    {
        return CorporateActionEngine::hasColumn($this->db(), 'accounts', 'owner_user_id');
    }

    public function hasGrantsTable(): bool
    {
        return CorporateActionEngine::hasTable($this->db(), 'account_access_grants');
    }

    public static function normalizePensionMode(?string $raw): string
    {
        $mode = strtolower(trim((string) ($raw ?? 'exclude')));
        return match ($mode) {
            'include', 'all', '1', 'true' => 'include',
            'only', 'pension_only'        => 'only',
            default                       => 'exclude',
        };
    }

    /**
     * Returnerar konto-ID:n som `$userId` har rätt att se inom `$familyId`.
     * `$pensionMode`: 'exclude' | 'include' | 'only'.
     * Vid `$userId === null` (t.ex. delade cron-jobb) returneras aldrig några PENSION-konton.
     *
     * @return list<int>
     */
    public function getVisibleAccountIds(int $familyId, ?int $userId, string $pensionMode = 'include', bool $includeArchived = true): array
    {
        $mode = self::normalizePensionMode($pensionMode);
        $activeSql = $includeArchived ? '' : ' AND a.is_active = 1';

        if (!$this->hasOwnerColumn()) {
            if ($mode === 'only') {
                return [];
            }
            $stmt = $this->db()->prepare("SELECT a.id FROM accounts a WHERE a.family_id = :fid{$activeSql} AND a.account_category <> 'PENSION'");
            $stmt->execute([':fid' => $familyId]);
            return array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll() ?: []);
        }

        if ($mode === 'exclude') {
            $stmt = $this->db()->prepare(
                "SELECT a.id FROM accounts a
                 WHERE a.family_id = :fid{$activeSql} AND a.account_category <> 'PENSION'"
            );
            $stmt->execute([':fid' => $familyId]);
            return array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll() ?: []);
        }

        $safeUid = ($userId !== null && $userId > 0) ? $userId : 0;
        if ($mode === 'only' && $safeUid <= 0) {
            return [];
        }

        $hasGrants = $this->hasGrantsTable();
        if ($safeUid <= 0) {
            // Utan användarkontext: fail-closed för PENSION
            if ($mode === 'only') {
                return [];
            }
            $stmt = $this->db()->prepare(
                "SELECT a.id FROM accounts a
                 WHERE a.family_id = :fid{$activeSql} AND a.account_category <> 'PENSION'"
            );
            $stmt->execute([':fid' => $familyId]);
            return array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll() ?: []);
        }

        $pensionVisibilitySql = $hasGrants
            ? "(a.owner_user_id = :uid1 OR EXISTS (
                    SELECT 1 FROM account_access_grants g
                    WHERE g.family_id = :fid2 AND g.account_id = a.id AND g.granted_to_user_id = :uid2
               ))"
            : 'a.owner_user_id = :uid1';

        if ($mode === 'only') {
            $sql = "SELECT a.id FROM accounts a
                    WHERE a.family_id = :fid{$activeSql}
                      AND a.account_category = 'PENSION'
                      AND {$pensionVisibilitySql}";
        } else {
            $sql = "SELECT a.id FROM accounts a
                    WHERE a.family_id = :fid{$activeSql}
                      AND (a.account_category <> 'PENSION' OR {$pensionVisibilitySql})";
        }

        $params = [':fid' => $familyId, ':uid1' => $safeUid];
        if ($hasGrants) {
            $params[':fid2'] = $familyId;
            $params[':uid2'] = $safeUid;
        }

        $stmt = $this->db()->prepare($sql);
        $stmt->execute($params);
        return array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll() ?: []);
    }

    /**
     * Returnerar alla PENSION-konton i familjen som `$userId` INTE har behörighet att se.
     *
     * @return list<int>
     */
    public function getHiddenPensionAccountIds(int $familyId, ?int $userId): array
    {
        if (!$this->hasOwnerColumn()) {
            return [];
        }
        $stmt = $this->db()->prepare(
            "SELECT id FROM accounts WHERE family_id = :fid AND account_category = 'PENSION'"
        );
        $stmt->execute([':fid' => $familyId]);
        $allPension = array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll() ?: []);
        if ($allPension === []) {
            return [];
        }

        $visiblePension = $this->getVisibleAccountIds($familyId, $userId, 'only', true);
        $visibleSet = array_flip($visiblePension);
        $hidden = [];
        foreach ($allPension as $aid) {
            if (!isset($visibleSet[$aid])) {
                $hidden[] = $aid;
            }
        }
        return $hidden;
    }

    public function canViewAccount(int $familyId, ?int $userId, int $accountId): bool
    {
        if ($accountId <= 0) {
            return false;
        }
        $select = $this->hasOwnerColumn() ? 'account_category, owner_user_id' : 'account_category, NULL AS owner_user_id';
        $stmt = $this->db()->prepare("SELECT {$select} FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1");
        $stmt->execute([':aid' => $accountId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return false;
        }
        if (strtoupper((string) $row['account_category']) !== 'PENSION') {
            return true;
        }
        if ($userId === null || $userId <= 0) {
            return false;
        }
        $ownerId = $row['owner_user_id'] !== null ? (int) $row['owner_user_id'] : 0;
        if ($ownerId === $userId) {
            return true;
        }
        if (!$this->hasGrantsTable()) {
            return false;
        }
        $gStmt = $this->db()->prepare(
            'SELECT 1 FROM account_access_grants
             WHERE family_id = :fid AND account_id = :aid AND granted_to_user_id = :uid
             LIMIT 1'
        );
        $gStmt->execute([':fid' => $familyId, ':aid' => $accountId, ':uid' => $userId]);
        return $gStmt->fetchColumn() !== false;
    }

    /**
     * Avgör om användaren får redigera / ta saldosnapshot / importera till ett konto.
     * För PENSION: ENBART owner_user_id === $userId (även FAMILY_ADMIN blockeras utan ägarskap!).
     * För övriga kontoklasser: enbart FAMILY_ADMIN.
     */
    public function canManageAccount(int $familyId, int $userId, string $role, int $accountId): bool
    {
        if ($accountId <= 0 || $userId <= 0) {
            return false;
        }
        $select = $this->hasOwnerColumn() ? 'account_category, owner_user_id' : 'account_category, NULL AS owner_user_id';
        $stmt = $this->db()->prepare("SELECT {$select} FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1");
        $stmt->execute([':aid' => $accountId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return false;
        }
        if (strtoupper((string) $row['account_category']) === 'PENSION') {
            $ownerId = $row['owner_user_id'] !== null ? (int) $row['owner_user_id'] : 0;
            return $ownerId > 0 && $ownerId === $userId;
        }
        return strtoupper(trim($role)) === 'FAMILY_ADMIN';
    }

    public function isAccountHiddenPrivatePension(int $familyId, ?int $userId, int $accountId): bool
    {
        if ($accountId <= 0 || !$this->hasOwnerColumn()) {
            return false;
        }
        $stmt = $this->db()->prepare(
            "SELECT account_category FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1"
        );
        $stmt->execute([':aid' => $accountId, ':fid' => $familyId]);
        $cat = $stmt->fetchColumn();
        if ($cat === false || strtoupper((string) $cat) !== 'PENSION') {
            return false;
        }
        return !$this->canViewAccount($familyId, $userId, $accountId);
    }

    /**
     * Returnerar alla family_asset_id som UTESLUTANDE existerar i dolda privata pensionskonton
     * för `$userId` (eller i ALLA pensionskonton när `$userId === null`, t.ex. delade cron-jobb).
     *
     * Delade WATCHLIST-tillgångar och tillgångar med aktivitet i synliga konton döljs aldrig.
     *
     * @return list<int>
     */
    public function getHiddenPrivatePensionAssetIds(int $familyId, ?int $userId): array
    {
        $hiddenPensionAccIds = $this->getHiddenPensionAccountIds($familyId, $userId);
        if ($hiddenPensionAccIds === []) {
            return [];
        }
        if (
            !CorporateActionEngine::hasTable($this->db(), 'family_assets')
            || !CorporateActionEngine::hasTable($this->db(), 'investment_transactions')
        ) {
            return [];
        }

        $hasPosSnaps = CorporateActionEngine::hasTable($this->db(), 'position_snapshots');
        $hasStatus = CorporateActionEngine::hasColumn($this->db(), 'family_assets', 'status');
        $hasUnder = CorporateActionEngine::hasColumn($this->db(), 'family_assets', 'underlying_asset_id');

        $hiddenSet = array_flip($hiddenPensionAccIds);

        $cols = 'id, parent_asset_id';
        $cols .= $hasStatus ? ', status' : ', NULL AS status';
        $cols .= $hasUnder ? ', underlying_asset_id' : ', NULL AS underlying_asset_id';
        $aStmt = $this->db()->prepare("SELECT {$cols} FROM family_assets WHERE family_id = :fid");
        $aStmt->execute([':fid' => $familyId]);
        $assets = [];
        foreach ($aStmt->fetchAll() ?: [] as $r) {
            $assets[(int) $r['id']] = $r;
        }
        if ($assets === []) {
            return [];
        }

        $rootMap = [];
        foreach ($assets as $aid => $a) {
            $cursor = $aid;
            $visited = [];
            while (isset($assets[$cursor]) && $assets[$cursor]['parent_asset_id'] !== null && !isset($visited[$cursor])) {
                $visited[$cursor] = true;
                $pid = (int) $assets[$cursor]['parent_asset_id'];
                if (!isset($assets[$pid])) {
                    break;
                }
                $cursor = $pid;
            }
            $rootMap[$aid] = $cursor;
        }

        $rootsWithHiddenActivity = [];
        $rootsWithVisibleActivity = [];

        $txStmt = $this->db()->prepare(
            'SELECT DISTINCT account_id, family_asset_id
             FROM investment_transactions
             WHERE family_id = :fid AND family_asset_id IS NOT NULL'
        );
        $txStmt->execute([':fid' => $familyId]);
        foreach ($txStmt->fetchAll() ?: [] as $r) {
            $accId = (int) $r['account_id'];
            $rid = $rootMap[(int) $r['family_asset_id']] ?? (int) $r['family_asset_id'];
            if (isset($hiddenSet[$accId])) {
                $rootsWithHiddenActivity[$rid] = true;
            } else {
                $rootsWithVisibleActivity[$rid] = true;
            }
        }

        if ($hasPosSnaps) {
            $psStmt = $this->db()->prepare(
                'SELECT DISTINCT account_id, family_asset_id
                 FROM position_snapshots
                 WHERE family_id = :fid AND family_asset_id IS NOT NULL'
            );
            $psStmt->execute([':fid' => $familyId]);
            foreach ($psStmt->fetchAll() ?: [] as $r) {
                $accId = (int) $r['account_id'];
                $rid = $rootMap[(int) $r['family_asset_id']] ?? (int) $r['family_asset_id'];
                if (isset($hiddenSet[$accId])) {
                    $rootsWithHiddenActivity[$rid] = true;
                } else {
                    $rootsWithVisibleActivity[$rid] = true;
                }
            }
        }

        // Om ett synligt certifikat pekar på en underliggande tillgång ska den inte döljas
        if ($hasUnder) {
            foreach ($assets as $aid => $a) {
                $uId = $a['underlying_asset_id'] !== null ? (int) $a['underlying_asset_id'] : 0;
                $rid = $rootMap[$aid] ?? $aid;
                if ($uId > 0 && isset($rootsWithVisibleActivity[$rid])) {
                    $uRoot = $rootMap[$uId] ?? $uId;
                    $rootsWithVisibleActivity[$uRoot] = true;
                }
            }
        }

        $hiddenRoots = [];
        foreach (array_keys($rootsWithHiddenActivity) as $rid) {
            if (isset($rootsWithVisibleActivity[$rid])) {
                continue;
            }
            $status = strtoupper((string) ($assets[$rid]['status'] ?? ''));
            if ($status === 'WATCHLIST') {
                continue;
            }
            $hiddenRoots[$rid] = true;
        }

        if ($hiddenRoots === []) {
            return [];
        }

        $hiddenIds = [];
        foreach ($assets as $aid => $a) {
            $rid = $rootMap[$aid] ?? $aid;
            if (isset($hiddenRoots[$rid])) {
                $hiddenIds[] = $aid;
            }
        }
        return $hiddenIds;
    }

    public function canViewAsset(int $familyId, ?int $userId, int $assetId): bool
    {
        if ($assetId <= 0) {
            return false;
        }
        $hiddenIds = $this->getHiddenPrivatePensionAssetIds($familyId, $userId);
        return !in_array($assetId, $hiddenIds, true);
    }

    /**
     * Hämtar alla family_asset_id som har aktivitet i givna konto-ID:n (inkl. hela parent_asset_id-trädet).
     *
     * @param list<int> $accountIds
     * @return list<int>
     */
    public function getAssetIdsWithActivityInAccounts(int $familyId, array $accountIds): array
    {
        if ($accountIds === [] || !CorporateActionEngine::hasTable($this->db(), 'investment_transactions')) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($accountIds), '?'));
        $params = array_merge([$familyId], array_values($accountIds));
        $ids = [];

        $txStmt = $this->db()->prepare(
            "SELECT DISTINCT family_asset_id FROM investment_transactions
             WHERE family_id = ? AND account_id IN ({$ph}) AND family_asset_id IS NOT NULL"
        );
        $txStmt->execute($params);
        foreach ($txStmt->fetchAll() ?: [] as $r) {
            $ids[(int) $r['family_asset_id']] = true;
        }

        if (CorporateActionEngine::hasTable($this->db(), 'position_snapshots')) {
            $psStmt = $this->db()->prepare(
                "SELECT DISTINCT family_asset_id FROM position_snapshots
                 WHERE family_id = ? AND account_id IN ({$ph}) AND family_asset_id IS NOT NULL"
            );
            $psStmt->execute($params);
            foreach ($psStmt->fetchAll() ?: [] as $r) {
                $ids[(int) $r['family_asset_id']] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Verifierar att `$userId` är en aktiv medlem i `$familyId` och returnerar användarraden.
     *
     * @return array{user_id: int, display_name: string, email: string, role: string}
     */
    public function assertActiveFamilyMember(int $familyId, int $userId): array
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Ogiltigt användar-ID för familjemedlem.');
        }

        $stmt = $this->db()->prepare(
            'SELECT u.id AS user_id, u.display_name, u.email, fm.role
             FROM family_memberships fm
             INNER JOIN users u ON u.id = fm.user_id
             WHERE fm.family_id = :fid AND fm.user_id = :uid
               AND fm.is_active = 1 AND u.is_active = 1
             LIMIT 1'
        );
        $stmt->execute([':fid' => $familyId, ':uid' => $userId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new InvalidArgumentException('Vald ägare/mottagare måste vara en aktiv medlem i samma familj.');
        }

        return [
            'user_id'      => (int) $row['user_id'],
            'display_name' => (string) ($row['display_name'] ?: $row['email']),
            'email'        => (string) $row['email'],
            'role'         => (string) $row['role'],
        ];
    }

    /**
     * @return list<array{id: int, display_name: string, email: string, role: string}>
     */
    public function listActiveFamilyMembers(int $familyId): array
    {
        if (!CorporateActionEngine::hasTable($this->db(), 'family_memberships')
            || !CorporateActionEngine::hasTable($this->db(), 'users')) {
            return [];
        }

        $stmt = $this->db()->prepare(
            'SELECT u.id, u.display_name, u.email, fm.role
             FROM family_memberships fm
             INNER JOIN users u ON u.id = fm.user_id
             WHERE fm.family_id = :fid AND fm.is_active = 1 AND u.is_active = 1
             ORDER BY u.display_name ASC, u.id ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        return array_map(static fn (array $r): array => [
            'id'           => (int) $r['id'],
            'display_name' => trim((string) ($r['display_name'] ?: $r['email'])),
            'email'        => (string) $r['email'],
            'role'         => (string) $r['role'],
        ], $stmt->fetchAll() ?: []);
    }

    /**
     * Returnerar komplett fullmaktsöversikt för `/pension` (Flik 2: Fullmakter & Delning).
     *
     * @return array<string, mixed>
     */
    public function getPensionAccessSummary(int $familyId, int $userId): array
    {
        $allMembers = $this->listActiveFamilyMembers($familyId);
        $eligibleMembers = array_values(array_filter(
            $allMembers,
            static fn (array $m): bool => $m['id'] !== $userId
        ));

        if (!$this->hasOwnerColumn()) {
            return [
                'own_accounts'     => [],
                'granted_to_me'    => [],
                'eligible_members' => $eligibleMembers,
                'schema_ready'     => false,
            ];
        }

        // Egna PENSION-konton
        $ownStmt = $this->db()->prepare(
            "SELECT id, institution, display_name, account_number_masked, currency, is_active, created_at
             FROM accounts
             WHERE family_id = :fid AND account_category = 'PENSION' AND owner_user_id = :uid AND is_active = 1
             ORDER BY display_name ASC"
        );
        $ownStmt->execute([':fid' => $familyId, ':uid' => $userId]);
        $ownRows = $ownStmt->fetchAll() ?: [];

        $grantsByAcct = [];
        if ($ownRows !== [] && $this->hasGrantsTable()) {
            $ownIds = array_map(static fn (array $r): int => (int) $r['id'], $ownRows);
            $ph = implode(',', array_fill(0, count($ownIds), '?'));
            $gStmt = $this->db()->prepare(
                "SELECT g.account_id, g.granted_to_user_id, g.access_level, g.created_at,
                        u.display_name, u.email
                 FROM account_access_grants g
                 INNER JOIN users u ON u.id = g.granted_to_user_id
                 WHERE g.family_id = ? AND g.account_id IN ({$ph})
                 ORDER BY u.display_name ASC"
            );
            $gStmt->execute(array_merge([$familyId], $ownIds));
            foreach ($gStmt->fetchAll() ?: [] as $gr) {
                $grantsByAcct[(int) $gr['account_id']][] = [
                    'granted_to_user_id' => (int) $gr['granted_to_user_id'],
                    'display_name'       => trim((string) ($gr['display_name'] ?: $gr['email'])),
                    'email'              => (string) $gr['email'],
                    'access_level'       => (string) $gr['access_level'],
                    'created_at'         => (string) $gr['created_at'],
                ];
            }
        }

        $ownAccounts = array_map(static fn (array $r): array => [
            'id'                    => (int) $r['id'],
            'institution'           => (string) $r['institution'],
            'display_name'          => (string) $r['display_name'],
            'account_number_masked' => $r['account_number_masked'] !== null ? (string) $r['account_number_masked'] : null,
            'currency'              => (string) $r['currency'],
            'grants'                => $grantsByAcct[(int) $r['id']] ?? [],
        ], $ownRows);

        // Andras PENSION-konton som användaren har READ_ONLY-fullmakt till
        $grantedToMe = [];
        if ($this->hasGrantsTable()) {
            $gmStmt = $this->db()->prepare(
                "SELECT a.id, a.institution, a.display_name, a.account_number_masked, a.currency,
                        a.owner_user_id, u.display_name AS owner_name, u.email AS owner_email,
                        g.access_level, g.created_at AS granted_at
                 FROM account_access_grants g
                 INNER JOIN accounts a ON a.id = g.account_id AND a.family_id = g.family_id
                 INNER JOIN users u ON u.id = a.owner_user_id
                 WHERE g.family_id = :fid AND g.granted_to_user_id = :uid
                   AND a.account_category = 'PENSION' AND a.is_active = 1
                 ORDER BY u.display_name ASC, a.display_name ASC"
            );
            $gmStmt->execute([':fid' => $familyId, ':uid' => $userId]);
            foreach ($gmStmt->fetchAll() ?: [] as $gr) {
                $grantedToMe[] = [
                    'id'                    => (int) $gr['id'],
                    'institution'           => (string) $gr['institution'],
                    'display_name'          => (string) $gr['display_name'],
                    'account_number_masked' => $gr['account_number_masked'] !== null ? (string) $gr['account_number_masked'] : null,
                    'currency'              => (string) $gr['currency'],
                    'owner_user_id'         => (int) $gr['owner_user_id'],
                    'owner_name'            => trim((string) ($gr['owner_name'] ?: $gr['owner_email'])),
                    'access_level'          => (string) $gr['access_level'],
                    'granted_at'            => (string) $gr['granted_at'],
                ];
            }
        }

        return [
            'own_accounts'     => $ownAccounts,
            'granted_to_me'    => $grantedToMe,
            'eligible_members' => $eligibleMembers,
            'schema_ready'     => true,
        ];
    }

    /**
     * Ger läsfullmakt (READ_ONLY) till ett eget PENSION-konto. Endast owner_user_id tillåts.
     *
     * @return array<string, mixed>
     */
    public function grantAccess(
        int $familyId,
        int $ownerUserId,
        int $accountId,
        int $targetUserId,
        string $actorRole = 'FAMILY_MEMBER'
    ): array {
        $this->assertOwnsPensionAccount($familyId, $ownerUserId, $accountId);
        if ($targetUserId === $ownerUserId) {
            throw new InvalidArgumentException('Du kan inte ge fullmakt till dig själv.');
        }
        $target = $this->assertActiveFamilyMember($familyId, $targetUserId);

        $chk = $this->db()->prepare(
            'SELECT id FROM account_access_grants
             WHERE family_id = :fid AND account_id = :aid AND granted_to_user_id = :tuid
             LIMIT 1'
        );
        $chk->execute([':fid' => $familyId, ':aid' => $accountId, ':tuid' => $targetUserId]);
        if ($chk->fetchColumn() === false) {
            $this->db()->prepare(
                "INSERT INTO account_access_grants
                    (family_id, account_id, granted_to_user_id, granted_by_user_id, access_level, created_at)
                 VALUES
                    (:fid, :aid, :tuid, :buid, 'READ_ONLY', :cat)"
            )->execute([
                ':fid'  => $familyId,
                ':aid'  => $accountId,
                ':tuid' => $targetUserId,
                ':buid' => $ownerUserId,
                ':cat'  => date('Y-m-d H:i:s'),
            ]);

            $this->safeAuditLog($familyId, $ownerUserId, $actorRole, 'PENSION_ACCESS_GRANTED', $accountId, [
                'granted_to_user_id' => $targetUserId,
                'access_level'       => 'READ_ONLY',
            ]);
        }

        return [
            'account_id'         => $accountId,
            'granted_to_user_id' => $targetUserId,
            'granted_to_name'    => $target['display_name'],
            'access_level'       => 'READ_ONLY',
        ];
    }

    /**
     * Återkallar läsfullmakt från ett eget PENSION-konto. Endast owner_user_id tillåts.
     *
     * @return array<string, mixed>
     */
    public function revokeAccess(
        int $familyId,
        int $ownerUserId,
        int $accountId,
        int $targetUserId,
        string $actorRole = 'FAMILY_MEMBER'
    ): array {
        $this->assertOwnsPensionAccount($familyId, $ownerUserId, $accountId);
        if ($targetUserId <= 0) {
            throw new InvalidArgumentException('Ogiltigt mottagar-ID.');
        }

        $stmt = $this->db()->prepare(
            'DELETE FROM account_access_grants
             WHERE family_id = :fid AND account_id = :aid AND granted_to_user_id = :tuid'
        );
        $stmt->execute([':fid' => $familyId, ':aid' => $accountId, ':tuid' => $targetUserId]);
        $removed = $stmt->rowCount();

        if ($removed > 0) {
            $this->safeAuditLog($familyId, $ownerUserId, $actorRole, 'PENSION_ACCESS_REVOKED', $accountId, [
                'revoked_from_user_id' => $targetUserId,
            ]);
        }

        return [
            'account_id'           => $accountId,
            'revoked_from_user_id' => $targetUserId,
            'removed_count'        => $removed,
        ];
    }

    /**
     * Ger eller återkallar läsfullmakt för ALLA egna aktiva PENSION-konton.
     *
     * @return array<string, mixed>
     */
    public function bulkSetAccessForAllOwnPension(
        int $familyId,
        int $ownerUserId,
        int $targetUserId,
        bool $grant,
        string $actorRole = 'FAMILY_MEMBER'
    ): array {
        if ($targetUserId === $ownerUserId) {
            throw new InvalidArgumentException('Du kan inte ändra fullmakt för dig själv.');
        }
        $this->assertActiveFamilyMember($familyId, $targetUserId);

        $stmt = $this->db()->prepare(
            "SELECT id FROM accounts
             WHERE family_id = :fid AND account_category = 'PENSION' AND owner_user_id = :uid AND is_active = 1"
        );
        $stmt->execute([':fid' => $familyId, ':uid' => $ownerUserId]);
        $ownIds = array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll() ?: []);

        $affected = 0;
        foreach ($ownIds as $aid) {
            if ($grant) {
                $this->grantAccess($familyId, $ownerUserId, $aid, $targetUserId, $actorRole);
            } else {
                $this->revokeAccess($familyId, $ownerUserId, $aid, $targetUserId, $actorRole);
            }
            $affected++;
        }

        return [
            'scope'          => 'ALL_OWN_PENSION',
            'action'         => $grant ? 'grant' : 'revoke',
            'target_user_id' => $targetUserId,
            'affected_count' => $affected,
        ];
    }

    private function assertOwnsPensionAccount(int $familyId, int $ownerUserId, int $accountId): void
    {
        if ($accountId <= 0) {
            throw new InvalidArgumentException('Ogiltigt pensionskonto-ID.');
        }
        if (!$this->hasOwnerColumn() || !$this->hasGrantsTable()) {
            throw new RuntimeException('Databasschemat saknar stöd för pensionsfullmakter. Kör Fas 2.2-migreringen.', 500);
        }

        $stmt = $this->db()->prepare(
            'SELECT id, account_category, owner_user_id FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1'
        );
        $stmt->execute([':aid' => $accountId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('Åtkomst nekad. Pensionskontot hittades inte eller ägs inte av dig.', 403);
        }
        if (strtoupper((string) $row['account_category']) !== 'PENSION') {
            throw new InvalidArgumentException('Fullmakter kan endast hanteras för privata pensionskonton (PENSION).');
        }
        $actualOwner = $row['owner_user_id'] !== null ? (int) $row['owner_user_id'] : 0;
        if ($actualOwner !== $ownerUserId) {
            throw new RuntimeException('Åtkomst nekad. Endast kontots ägare får hantera fullmakter.', 403);
        }
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function safeAuditLog(int $familyId, int $userId, string $role, string $action, int $accountId, array $meta): void
    {
        if (!CorporateActionEngine::hasTable($this->db(), 'audit_logs')) {
            return;
        }
        try {
            Auth::auditLog($familyId, $userId, $role, $action, 'account', (string) $accountId, $meta);
        } catch (Throwable) {
            // Audit-logg får aldrig bryta transaktioner i minimala testmiljöer
        }
    }
}
