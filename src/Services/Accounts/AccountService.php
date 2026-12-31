<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Accounts;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Kontoregister, kryptering av kontonummer samt saldosnapshots och avstämningspunkter
 * för samtliga 6 kontoklasser (FR-2.1 – FR-2.4).
 */
final class AccountService
{
    public const RECONCILIATION_MAX_AGE_DAYS = 45;

    public const VALID_CATEGORIES = [
        'LIQUID_BANK',
        'CREDIT_CARD',
        'INVESTMENT',
        'PENSION',
        'RECEIVABLE',
        'LIABILITY',
        'MANUAL_ASSET',
    ];

    private PDO $pdo;
    private ?CryptoService $crypto;
    private AccountVisibilityService $visibility;

    public function __construct(?PDO $pdo = null, ?CryptoService $crypto = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->crypto = $crypto;
        $this->visibility = new AccountVisibilityService($this->pdo);
    }

    /**
     * Listar familjens synliga konton (aldrig dekrypterade kontonummer, enbart maskat suffix)
     * inklusive ägarskap/fullmaktsstatus för PENSION-konton, senaste snapshot och aktuellt saldo.
     *
     * @return list<array<string, mixed>>
     */
    public function listAccounts(
        int $familyId,
        bool $includeArchived = true,
        ?int $userId = null,
        string $pensionMode = 'include'
    ): array {
        $hasOwner = $this->visibility->hasOwnerColumn();
        $visibleIds = $this->visibility->getVisibleAccountIds($familyId, $userId, $pensionMode, $includeArchived);
        if ($visibleIds === []) {
            return [];
        }

        $ownerSelect = $hasOwner
            ? 'a.owner_user_id, u.display_name AS owner_display_name, u.email AS owner_email,'
            : 'NULL AS owner_user_id, NULL AS owner_display_name, NULL AS owner_email,';
        $ownerJoin = $hasOwner ? 'LEFT JOIN users u ON u.id = a.owner_user_id' : '';

        $ph = implode(',', array_fill(0, count($visibleIds), '?'));
        $sql = "SELECT a.id, a.family_id, a.account_category, {$ownerSelect} a.institution, a.display_name,
                       a.account_number_masked, (a.account_number_enc IS NOT NULL) AS has_account_number,
                       a.currency, a.opening_balance_sek, a.opening_balance_date,
                       a.credit_limit_sek, a.interest_rate_pct, a.include_in_net_worth,
                       a.is_active, a.archived_at, a.created_at, a.updated_at,
                       (SELECT s.balance_sek FROM account_balance_snapshots s
                        WHERE s.family_id = a.family_id AND s.account_id = a.id
                        ORDER BY s.snapshot_date DESC, s.id DESC LIMIT 1) AS latest_snapshot_sek,
                       (SELECT s.snapshot_date FROM account_balance_snapshots s
                        WHERE s.family_id = a.family_id AND s.account_id = a.id
                        ORDER BY s.snapshot_date DESC, s.id DESC LIMIT 1) AS latest_snapshot_date,
                       (SELECT s.source FROM account_balance_snapshots s
                        WHERE s.family_id = a.family_id AND s.account_id = a.id
                        ORDER BY s.snapshot_date DESC, s.id DESC LIMIT 1) AS latest_snapshot_source,
                       (SELECT rc.checkpoint_date FROM reconciliation_checkpoints rc
                        WHERE rc.family_id = a.family_id AND rc.account_id = a.id
                        ORDER BY rc.checkpoint_date DESC, rc.id DESC LIMIT 1) AS latest_checkpoint_date,
                       (SELECT rc.status FROM reconciliation_checkpoints rc
                        WHERE rc.family_id = a.family_id AND rc.account_id = a.id
                        ORDER BY rc.checkpoint_date DESC, rc.id DESC LIMIT 1) AS latest_checkpoint_status,
                       (SELECT rc.difference_sek FROM reconciliation_checkpoints rc
                        WHERE rc.family_id = a.family_id AND rc.account_id = a.id
                        ORDER BY rc.checkpoint_date DESC, rc.id DESC LIMIT 1) AS latest_checkpoint_diff_sek
                FROM accounts a
                {$ownerJoin}
                WHERE a.family_id = ? AND a.id IN ({$ph})";

        if (!$includeArchived) {
            $sql .= ' AND a.is_active = 1';
        }

        $sql .= " ORDER BY a.is_active DESC, CASE a.account_category WHEN 'LIQUID_BANK' THEN 1 WHEN 'CREDIT_CARD' THEN 2 WHEN 'INVESTMENT' THEN 3 WHEN 'PENSION' THEN 4 WHEN 'RECEIVABLE' THEN 5 WHEN 'LIABILITY' THEN 6 WHEN 'MANUAL_ASSET' THEN 7 ELSE 9 END, a.display_name ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$familyId], $visibleIds));
        $rows = $stmt->fetchAll();

        $txSums = $this->loadTransactionSumsByAccount($familyId);
        $usedAccountIds = $this->loadNonEmptyAccountIdSet($familyId);

        // För INVESTMENT- och PENSION-konton med importerade transaktioner/positioner överskuggas manuella saldosnapshots av portföljvärdet
        $portfolioByAccount = [];
        $hasPortfolioAccount = false;
        foreach ($rows as $row) {
            $cat = (string) $row['account_category'];
            if ($cat === 'INVESTMENT' || $cat === 'PENSION') {
                $hasPortfolioAccount = true;
                break;
            }
        }
        if ($hasPortfolioAccount) {
            try {
                $overview = (new PortfolioOverviewService($this->pdo))->getOverview($familyId, null, false, null, $userId, 'include');
                foreach ($overview['accounts_matrix'] ?? [] as $mat) {
                    $portfolioByAccount[(int) $mat['id']] = $mat;
                }
            } catch (Throwable) {
                // Ignorera i minimalt testschema utan investeringstabeller
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $accountId = (int) $row['id'];
            $cat = (string) $row['account_category'];
            $ownerUserId = $row['owner_user_id'] !== null ? (int) $row['owner_user_id'] : null;
            $ownerName = $row['owner_display_name'] !== null && trim((string) $row['owner_display_name']) !== ''
                ? trim((string) $row['owner_display_name'])
                : ($row['owner_email'] !== null ? (string) $row['owner_email'] : null);
            $isPension = ($cat === 'PENSION');
            $isOwner = $isPension && $userId !== null && $ownerUserId !== null && $ownerUserId === $userId;
            $isSharedViaGrant = $isPension && $userId !== null && $ownerUserId !== null && $ownerUserId !== $userId;
            $openingSek = DecimalMath::normalize((string) $row['opening_balance_sek'], 2);

            if (isset($portfolioByAccount[$accountId]) && !empty($portfolioByAccount[$accountId]['has_imported_data'])) {
                $currentBalance = DecimalMath::normalize((string) $portfolioByAccount[$accountId]['total_value_sek'], 2);
                $balanceDate = $portfolioByAccount[$accountId]['last_activity_date'] ?? ($row['latest_snapshot_date'] !== null ? (string) $row['latest_snapshot_date'] : null);
                $balanceSource = 'PORTFOLIO';
            } elseif ($row['latest_snapshot_sek'] !== null) {
                $currentBalance = DecimalMath::normalize((string) $row['latest_snapshot_sek'], 2);
                $balanceDate = (string) $row['latest_snapshot_date'];
                $balanceSource = (string) $row['latest_snapshot_source'];
            } else {
                $txSum = $txSums[$accountId] ?? '0.00';
                $currentBalance = DecimalMath::add($openingSek, $txSum, 2);
                $balanceDate = $row['opening_balance_date'] !== null ? (string) $row['opening_balance_date'] : null;
                $balanceSource = $txSum !== '0.00' ? 'CALCULATED' : 'OPENING';
            }

            $rec = self::evaluateReconciliationStatus(
                (int) $row['is_active'] === 1,
                $row['latest_checkpoint_status'] !== null ? (string) $row['latest_checkpoint_status'] : null,
                $row['latest_checkpoint_date'] !== null ? (string) $row['latest_checkpoint_date'] : null,
                $row['latest_checkpoint_diff_sek'] !== null ? DecimalMath::normalize((string) $row['latest_checkpoint_diff_sek'], 2) : null,
                $balanceDate
            );

            $result[] = [
                'id'                         => $accountId,
                'account_category'           => $cat,
                'owner_user_id'              => $ownerUserId,
                'owner_name'                 => $ownerName,
                'is_owner'                   => $isOwner,
                'is_shared_via_grant'        => $isSharedViaGrant,
                'institution'                => (string) $row['institution'],
                'display_name'               => (string) $row['display_name'],
                'account_number_masked'      => $row['account_number_masked'] !== null ? (string) $row['account_number_masked'] : null,
                'has_account_number'         => (int) $row['has_account_number'] === 1,
                'currency'                   => (string) $row['currency'],
                'opening_balance_sek'        => $openingSek,
                'opening_balance_date'       => $row['opening_balance_date'] !== null ? (string) $row['opening_balance_date'] : null,
                'current_balance_sek'        => $currentBalance,
                'balance_as_of_date'         => $balanceDate,
                'balance_source'             => $balanceSource,
                'credit_limit_sek'           => $row['credit_limit_sek'] !== null ? DecimalMath::normalize((string) $row['credit_limit_sek'], 2) : null,
                'interest_rate_pct'          => $row['interest_rate_pct'] !== null ? DecimalMath::normalize((string) $row['interest_rate_pct'], 3) : null,
                'include_in_net_worth'       => (int) $row['include_in_net_worth'] === 1,
                'is_active'                  => (int) $row['is_active'] === 1,
                'archived_at'                => $row['archived_at'] !== null ? (string) $row['archived_at'] : null,
                'latest_checkpoint_date'     => $row['latest_checkpoint_date'] !== null ? (string) $row['latest_checkpoint_date'] : null,
                'latest_checkpoint_status'   => $row['latest_checkpoint_status'] !== null ? (string) $row['latest_checkpoint_status'] : null,
                'latest_checkpoint_diff_sek' => $row['latest_checkpoint_diff_sek'] !== null ? DecimalMath::normalize((string) $row['latest_checkpoint_diff_sek'], 2) : null,
                'reconciliation_status'      => $rec['reconciliation_status'],
                'needs_reconciliation'       => $rec['needs_reconciliation'],
                'reconciliation_reason'      => $rec['reconciliation_reason'],
                'can_delete'                 => !isset($usedAccountIds[$accountId]),
            ];
        }

        return $result;
    }

    /**
     * Enda sanningskällan för om ett konto behöver stämmas av (delas mellan AccountService & DashboardAnalyticsService).
     *
     * @return array{reconciliation_status: 'OK'|'NEEDS_CHECK'|'DISCREPANCY', needs_reconciliation: bool, reconciliation_reason: ?string}
     */
    public static function evaluateReconciliationStatus(
        bool $isActive,
        ?string $checkpointStatus,
        ?string $checkpointDate,
        ?string $checkpointDiffSek,
        ?string $balanceAsOfDate,
        ?string $today = null
    ): array {
        if (!$isActive) {
            return [
                'reconciliation_status' => 'OK',
                'needs_reconciliation'  => false,
                'reconciliation_reason' => null,
            ];
        }

        if ($checkpointStatus === 'DISCREPANCY') {
            $diffNorm = DecimalMath::normalize($checkpointDiffSek ?? '0.00', 2);
            $diffNum = (float) $diffNorm;
            $absFormatted = number_format(abs($diffNum), 2, ',', "\u{00A0}");
            $sign = $diffNum < 0 ? "\u{2212}" : ($diffNum > 0 ? '+' : '');
            $diffText = "{$sign}{$absFormatted} kr";
            $dateSuffix = ($checkpointDate !== null && $checkpointDate !== '') ? " ({$checkpointDate})" : '';
            return [
                'reconciliation_status' => 'DISCREPANCY',
                'needs_reconciliation'  => true,
                'reconciliation_reason' => "Avvikelse på {$diffText}{$dateSuffix}",
            ];
        }

        if ($checkpointStatus === 'MATCHED') {
            return [
                'reconciliation_status' => 'OK',
                'needs_reconciliation'  => false,
                'reconciliation_reason' => null,
            ];
        }

        $todayDate = ($today !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) === 1) ? $today : date('Y-m-d');
        $cutoff = date('Y-m-d', strtotime($todayDate . ' -' . self::RECONCILIATION_MAX_AGE_DAYS . ' days'));

        if ($balanceAsOfDate !== null && $balanceAsOfDate !== '' && $balanceAsOfDate >= $cutoff) {
            return [
                'reconciliation_status' => 'OK',
                'needs_reconciliation'  => false,
                'reconciliation_reason' => null,
            ];
        }

        if ($balanceAsOfDate !== null && $balanceAsOfDate !== '') {
            $tsToday = strtotime($todayDate);
            $tsAsOf = strtotime($balanceAsOfDate);
            $days = ($tsToday !== false && $tsAsOf !== false) ? max(self::RECONCILIATION_MAX_AGE_DAYS + 1, (int) floor(($tsToday - $tsAsOf) / 86400)) : (self::RECONCILIATION_MAX_AGE_DAYS + 1);
            return [
                'reconciliation_status' => 'NEEDS_CHECK',
                'needs_reconciliation'  => true,
                'reconciliation_reason' => sprintf('Ej avstämt på %d dagar (> %d dagar sedan %s)', $days, self::RECONCILIATION_MAX_AGE_DAYS, $balanceAsOfDate),
            ];
        }

        return [
            'reconciliation_status' => 'NEEDS_CHECK',
            'needs_reconciliation'  => true,
            'reconciliation_reason' => 'Saknar saldosnapshot och avstämning',
        ];
    }

    /**
     * Skapar ett nytt familjekonto och krypterar eventuellt kontonummer via CryptoService.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createAccount(TenantContext $ctx, array $input): array
    {
        $familyId = $ctx->requireFamilyId();

        $category = strtoupper(trim((string) ($input['account_category'] ?? '')));
        if (!in_array($category, self::VALID_CATEGORIES, true)) {
            throw new InvalidArgumentException('Ogiltig kontoklass.');
        }

        // RBAC & ägarskap: PENSION kan skapas av både FAMILY_MEMBER (enbart åt sig själv) och FAMILY_ADMIN
        $ownerUserId = null;
        if ($category === 'PENSION') {
            if (!$this->visibility->hasOwnerColumn()) {
                throw new RuntimeException('Databasschemat saknar stöd för pensionskonton (owner_user_id). Kör Fas 2.2-migreringen.', 500);
            }
            $requestedOwnerRaw = $input['owner_user_id'] ?? null;
            $hasExplicitOwner = array_key_exists('owner_user_id', $input) && $requestedOwnerRaw !== null && $requestedOwnerRaw !== '';
            if ($ctx->isFamilyAdmin()) {
                if ($hasExplicitOwner) {
                    if (!is_numeric($requestedOwnerRaw) || (int) $requestedOwnerRaw <= 0) {
                        throw new InvalidArgumentException('Ett pensionskonto måste ha en giltig ägare (familjemedlem).');
                    }
                    $ownerUserId = (int) $requestedOwnerRaw;
                } else {
                    $ownerUserId = $ctx->userId;
                }
            } else {
                if ($hasExplicitOwner && (int) $requestedOwnerRaw !== $ctx->userId) {
                    throw new RuntimeException('Som familjemedlem kan du endast skapa pensionskonton åt dig själv.', 403);
                }
                $ownerUserId = $ctx->userId;
            }
            $this->visibility->assertActiveFamilyMember($familyId, $ownerUserId);
        } elseif (!$ctx->isFamilyAdmin()) {
            throw new RuntimeException('Endast Familjeadministratör kan skapa delade familjekonton.', 403);
        }

        $institution = trim((string) ($input['institution'] ?? ''));
        $displayName = trim((string) ($input['display_name'] ?? ''));
        if (mb_strlen($institution) < 2 || mb_strlen($institution) > 80) {
            throw new InvalidArgumentException('Bank/institut måste vara 2–80 tecken.');
        }
        if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 120) {
            throw new InvalidArgumentException('Visningsnamn måste vara 2–120 tecken.');
        }

        $currency = strtoupper(trim((string) ($input['currency'] ?? 'SEK')));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException('Ogiltig valutakod (ange t.ex. SEK).');
        }

        $openingBalance = DecimalMath::normalize($input['opening_balance_sek'] ?? '0', 2);
        $openingDate = $this->parseOptionalDate($input['opening_balance_date'] ?? null);
        $creditLimit = $this->parseOptionalDecimal($input['credit_limit_sek'] ?? null, 2);
        $interestRate = $this->parseOptionalDecimal($input['interest_rate_pct'] ?? null, 3);
        $includeInNetWorth = array_key_exists('include_in_net_worth', $input)
            ? ((bool) $input['include_in_net_worth'] ? 1 : 0)
            : 1;

        $enc = null;
        $bidx = null;
        $masked = null;
        $rawAccountNumber = trim((string) ($input['account_number'] ?? ''));

        if ($rawAccountNumber !== '') {
            [$enc, $bidx, $masked] = $this->encryptAccountFields($familyId, $institution, $rawAccountNumber);
        }

        if ($this->visibility->hasOwnerColumn()) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO accounts (
                    family_id, account_category, owner_user_id, institution, display_name,
                    account_number_enc, account_number_bidx, account_number_masked,
                    currency, opening_balance_sek, opening_balance_date,
                    credit_limit_sek, interest_rate_pct, include_in_net_worth, is_active
                 ) VALUES (
                    :fid, :cat, :owner_uid, :inst, :name,
                    :enc, :bidx, :masked,
                    :curr, :open_bal, :open_date,
                    :credit_limit, :interest_rate, :net_worth, 1
                 )'
            );
            $stmt->execute([
                ':fid'           => $familyId,
                ':cat'           => $category,
                ':owner_uid'     => $ownerUserId,
                ':inst'          => $institution,
                ':name'          => $displayName,
                ':enc'           => $enc,
                ':bidx'          => $bidx,
                ':masked'        => $masked,
                ':curr'          => $currency,
                ':open_bal'      => $openingBalance,
                ':open_date'     => $openingDate,
                ':credit_limit'  => $creditLimit,
                ':interest_rate' => $interestRate,
                ':net_worth'     => $includeInNetWorth,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'INSERT INTO accounts (
                    family_id, account_category, institution, display_name,
                    account_number_enc, account_number_bidx, account_number_masked,
                    currency, opening_balance_sek, opening_balance_date,
                    credit_limit_sek, interest_rate_pct, include_in_net_worth, is_active
                 ) VALUES (
                    :fid, :cat, :inst, :name,
                    :enc, :bidx, :masked,
                    :curr, :open_bal, :open_date,
                    :credit_limit, :interest_rate, :net_worth, 1
                 )'
            );
            $stmt->execute([
                ':fid'           => $familyId,
                ':cat'           => $category,
                ':inst'          => $institution,
                ':name'          => $displayName,
                ':enc'           => $enc,
                ':bidx'          => $bidx,
                ':masked'        => $masked,
                ':curr'          => $currency,
                ':open_bal'      => $openingBalance,
                ':open_date'     => $openingDate,
                ':credit_limit'  => $creditLimit,
                ':interest_rate' => $interestRate,
                ':net_worth'     => $includeInNetWorth,
            ]);
        }

        $accountId = (int) $this->pdo->lastInsertId();

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'ACCOUNT_CREATED',
            'account',
            (string) $accountId,
            [
                'account_category'      => $category,
                'owner_user_id'         => $ownerUserId,
                'institution'           => $institution,
                'display_name'          => $displayName,
                'account_number_masked' => $masked,
            ]
        );

        // Om FAMILY_ADMIN skapade ett pensionskonto åt en annan familjemedlem returneras minimal metadata (utan att exponera saldo framgent)
        if ($category === 'PENSION' && $ownerUserId !== $ctx->userId) {
            return [
                'id'                    => $accountId,
                'account_category'      => 'PENSION',
                'owner_user_id'         => $ownerUserId,
                'institution'           => $institution,
                'display_name'          => $displayName,
                'account_number_masked' => $masked,
                'is_owner'              => false,
                'is_shared_via_grant'   => false,
                'private_to_owner'      => true,
            ];
        }

        return $this->getAccountById($familyId, $accountId, $ctx->userId);
    }

    /**
     * Uppdaterar ett befintligt familjekonto eller arkiverar/återaktiverar det.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateAccount(TenantContext $ctx, int $accountId, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $existing = $this->findRawAccount($familyId, $accountId);

        if (!$this->visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $accountId)) {
            throw new RuntimeException('Åtkomst nekad. Du har inte behörighet att ändra detta konto.', 403);
        }

        $category = array_key_exists('account_category', $input)
            ? strtoupper(trim((string) $input['account_category']))
            : (string) $existing['account_category'];
        if (!in_array($category, self::VALID_CATEGORIES, true)) {
            throw new InvalidArgumentException('Ogiltig kontoklass.');
        }
        if ((string) $existing['account_category'] === 'PENSION' && $category !== 'PENSION') {
            throw new InvalidArgumentException('Ett pensionskonto kan inte ändras till en annan kontoklass.');
        }
        if ((string) $existing['account_category'] !== 'PENSION' && $category === 'PENSION' && !$ctx->isFamilyAdmin()) {
            throw new RuntimeException('Endast Familjeadministratör kan omklassificera ett befintligt familjekonto.', 403);
        }

        $ownerUserId = array_key_exists('owner_user_id', $existing) && $existing['owner_user_id'] !== null
            ? (int) $existing['owner_user_id']
            : null;
        if ($category === 'PENSION') {
            if ($ownerUserId === null || $ownerUserId <= 0) {
                $ownerUserId = $ctx->userId;
            }
            $this->visibility->assertActiveFamilyMember($familyId, $ownerUserId);
        }

        $institution = array_key_exists('institution', $input)
            ? trim((string) $input['institution'])
            : (string) $existing['institution'];
        $displayName = array_key_exists('display_name', $input)
            ? trim((string) $input['display_name'])
            : (string) $existing['display_name'];

        if (mb_strlen($institution) < 2 || mb_strlen($institution) > 80) {
            throw new InvalidArgumentException('Bank/institut måste vara 2–80 tecken.');
        }
        if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 120) {
            throw new InvalidArgumentException('Visningsnamn måste vara 2–120 tecken.');
        }

        $openingBalance = array_key_exists('opening_balance_sek', $input)
            ? DecimalMath::normalize($input['opening_balance_sek'], 2)
            : DecimalMath::normalize((string) $existing['opening_balance_sek'], 2);

        $openingDate = array_key_exists('opening_balance_date', $input)
            ? $this->parseOptionalDate($input['opening_balance_date'])
            : ($existing['opening_balance_date'] !== null ? (string) $existing['opening_balance_date'] : null);

        $creditLimit = array_key_exists('credit_limit_sek', $input)
            ? $this->parseOptionalDecimal($input['credit_limit_sek'], 2)
            : ($existing['credit_limit_sek'] !== null ? DecimalMath::normalize((string) $existing['credit_limit_sek'], 2) : null);

        $interestRate = array_key_exists('interest_rate_pct', $input)
            ? $this->parseOptionalDecimal($input['interest_rate_pct'], 3)
            : ($existing['interest_rate_pct'] !== null ? DecimalMath::normalize((string) $existing['interest_rate_pct'], 3) : null);

        $includeInNetWorth = array_key_exists('include_in_net_worth', $input)
            ? ((bool) $input['include_in_net_worth'] ? 1 : 0)
            : (int) $existing['include_in_net_worth'];

        $isActive = array_key_exists('is_active', $input)
            ? ((bool) $input['is_active'] ? 1 : 0)
            : (int) $existing['is_active'];

        $archivedAt = $existing['archived_at'];
        if ($isActive === 0 && (int) $existing['is_active'] === 1) {
            $archivedAt = date('Y-m-d H:i:s');
        } elseif ($isActive === 1) {
            $archivedAt = null;
        }

        $enc = $existing['account_number_enc'];
        $bidx = $existing['account_number_bidx'];
        $masked = $existing['account_number_masked'];

        $rawAccountNumber = trim((string) ($input['account_number'] ?? ''));
        if ($rawAccountNumber !== '') {
            [$enc, $bidx, $masked] = $this->encryptAccountFields($familyId, $institution, $rawAccountNumber);
        } elseif ($institution !== (string) $existing['institution'] && is_string($enc) && $enc !== '') {
            // Om banknamnet ändrades, räkna om Blind Index med det nya banknamnet
            $crypto = $this->cryptoService();
            $plain = $crypto->decryptAccountNumber($familyId, $enc);
            $bidx = $crypto->computeBlindIndex($familyId, $institution, $plain);
        }

        if ($this->visibility->hasOwnerColumn()) {
            $stmt = $this->pdo->prepare(
                'UPDATE accounts
                 SET account_category = :cat,
                     owner_user_id = :owner_uid,
                     institution = :inst,
                     display_name = :name,
                     account_number_enc = :enc,
                     account_number_bidx = :bidx,
                     account_number_masked = :masked,
                     opening_balance_sek = :open_bal,
                     opening_balance_date = :open_date,
                     credit_limit_sek = :credit_limit,
                     interest_rate_pct = :interest_rate,
                     include_in_net_worth = :net_worth,
                     is_active = :active,
                     archived_at = :archived_at
                 WHERE id = :id AND family_id = :fid'
            );
            $stmt->execute([
                ':cat'           => $category,
                ':owner_uid'     => $category === 'PENSION' ? $ownerUserId : null,
                ':inst'          => $institution,
                ':name'          => $displayName,
                ':enc'           => $enc,
                ':bidx'          => $bidx,
                ':masked'        => $masked,
                ':open_bal'      => $openingBalance,
                ':open_date'     => $openingDate,
                ':credit_limit'  => $creditLimit,
                ':interest_rate' => $interestRate,
                ':net_worth'     => $includeInNetWorth,
                ':active'        => $isActive,
                ':archived_at'   => $archivedAt,
                ':id'            => $accountId,
                ':fid'           => $familyId,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE accounts
                 SET account_category = :cat,
                     institution = :inst,
                     display_name = :name,
                     account_number_enc = :enc,
                     account_number_bidx = :bidx,
                     account_number_masked = :masked,
                     opening_balance_sek = :open_bal,
                     opening_balance_date = :open_date,
                     credit_limit_sek = :credit_limit,
                     interest_rate_pct = :interest_rate,
                     include_in_net_worth = :net_worth,
                     is_active = :active,
                     archived_at = :archived_at
                 WHERE id = :id AND family_id = :fid'
            );
            $stmt->execute([
                ':cat'           => $category,
                ':inst'          => $institution,
                ':name'          => $displayName,
                ':enc'           => $enc,
                ':bidx'          => $bidx,
                ':masked'        => $masked,
                ':open_bal'      => $openingBalance,
                ':open_date'     => $openingDate,
                ':credit_limit'  => $creditLimit,
                ':interest_rate' => $interestRate,
                ':net_worth'     => $includeInNetWorth,
                ':active'        => $isActive,
                ':archived_at'   => $archivedAt,
                ':id'            => $accountId,
                ':fid'           => $familyId,
            ]);
        }

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'ACCOUNT_UPDATED',
            'account',
            (string) $accountId,
            [
                'display_name'          => $displayName,
                'is_active'             => $isActive === 1,
                'account_number_masked' => $masked,
            ]
        );

        return $this->getAccountById($familyId, $accountId, $ctx->userId);
    }

    /**
     * Hämtar historik över saldosnapshots och kontrollpunkter för ett verifierat familjekonto.
     *
     * @return array{account: array<string, mixed>, snapshots: list<array<string, mixed>>, checkpoints: list<array<string, mixed>>}
     */
    public function getSnapshotsAndCheckpoints(int $familyId, int $accountId, ?int $userId = null): array
    {
        if (!$this->visibility->canViewAccount($familyId, $userId, $accountId)) {
            throw new RuntimeException('Åtkomst nekad till detta konto.', 403);
        }
        $account = $this->getAccountById($familyId, $accountId, $userId);

        $sStmt = $this->pdo->prepare(
            'SELECT id, snapshot_date, balance_sek, source, note, created_at
             FROM account_balance_snapshots
             WHERE family_id = :fid AND account_id = :aid
             ORDER BY snapshot_date DESC, id DESC
             LIMIT 50'
        );
        $sStmt->execute([':fid' => $familyId, ':aid' => $accountId]);
        $snapshots = array_map(static fn (array $r): array => [
            'id'            => (int) $r['id'],
            'snapshot_date' => (string) $r['snapshot_date'],
            'balance_sek'   => DecimalMath::normalize((string) $r['balance_sek'], 2),
            'source'        => (string) $r['source'],
            'note'          => $r['note'] !== null ? (string) $r['note'] : null,
            'created_at'    => (string) $r['created_at'],
        ], $sStmt->fetchAll());

        $cStmt = $this->pdo->prepare(
            'SELECT id, checkpoint_date, expected_balance_sek, actual_balance_sek, difference_sek, status, note, created_at
             FROM reconciliation_checkpoints
             WHERE family_id = :fid AND account_id = :aid
             ORDER BY checkpoint_date DESC, id DESC
             LIMIT 50'
        );
        $cStmt->execute([':fid' => $familyId, ':aid' => $accountId]);
        $checkpoints = array_map(static fn (array $r): array => [
            'id'                   => (int) $r['id'],
            'checkpoint_date'      => (string) $r['checkpoint_date'],
            'expected_balance_sek' => DecimalMath::normalize((string) $r['expected_balance_sek'], 2),
            'actual_balance_sek'   => DecimalMath::normalize((string) $r['actual_balance_sek'], 2),
            'difference_sek'       => DecimalMath::normalize((string) $r['difference_sek'], 2),
            'status'               => (string) $r['status'],
            'note'                 => $r['note'] !== null ? (string) $r['note'] : null,
            'created_at'           => (string) $r['created_at'],
        ], $cStmt->fetchAll());

        return [
            'account'     => $account,
            'snapshots'   => $snapshots,
            'checkpoints' => $checkpoints,
        ];
    }

    /**
     * Registrerar en manuell saldosnapshot för ett konto (t.ex. bolån, fordran, manuell tillgång).
     *
     * @return array<string, mixed>
     */
    public function recordBalanceSnapshot(
        TenantContext $ctx,
        int $accountId,
        string $snapshotDate,
        string|int|float $balanceSek,
        ?string $note = null,
        string $source = 'MANUAL'
    ): array {
        $familyId = $ctx->requireFamilyId();
        $this->findRawAccount($familyId, $accountId);
        if (!$this->visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $accountId)) {
            throw new RuntimeException('Åtkomst nekad. Du har inte behörighet att uppdatera saldo för detta konto.', 403);
        }

        $date = $this->parseRequiredDate($snapshotDate);
        $balance = DecimalMath::normalize($balanceSek, 2);
        $cleanNote = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;

        $existingStmt = $this->pdo->prepare(
            'SELECT id FROM account_balance_snapshots
             WHERE family_id = :fid AND account_id = :aid AND snapshot_date = :sdate
             ORDER BY id DESC LIMIT 1'
        );
        $existingStmt->execute([
            ':fid'   => $familyId,
            ':aid'   => $accountId,
            ':sdate' => $date,
        ]);
        $existingId = $existingStmt->fetchColumn();

        if ($existingId !== false) {
            $id = (int) $existingId;
            $updated = true;
            $updateStmt = $this->pdo->prepare(
                'UPDATE account_balance_snapshots
                 SET balance_sek = :bal, source = :src, note = :note
                 WHERE id = :id AND family_id = :fid AND account_id = :aid'
            );
            $updateStmt->execute([
                ':bal'  => $balance,
                ':src'  => $source,
                ':note' => $cleanNote,
                ':id'   => $id,
                ':fid'  => $familyId,
                ':aid'  => $accountId,
            ]);
        } else {
            $updated = false;
            $stmt = $this->pdo->prepare(
                'INSERT INTO account_balance_snapshots (family_id, account_id, snapshot_date, balance_sek, source, note)
                 VALUES (:fid, :aid, :sdate, :bal, :src, :note)'
            );
            $stmt->execute([
                ':fid'   => $familyId,
                ':aid'   => $accountId,
                ':sdate' => $date,
                ':bal'   => $balance,
                ':src'   => $source,
                ':note'  => $cleanNote,
            ]);
            $id = (int) $this->pdo->lastInsertId();
        }

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            $updated ? 'ACCOUNT_SNAPSHOT_UPDATED' : 'ACCOUNT_SNAPSHOT_RECORDED',
            'account',
            (string) $accountId,
            ['snapshot_id' => $id, 'snapshot_date' => $date, 'updated_existing' => $updated]
        );

        return [
            'id'               => $id,
            'account_id'       => $accountId,
            'snapshot_date'    => $date,
            'balance_sek'      => $balance,
            'source'           => $source,
            'note'             => $cleanNote,
            'updated_existing' => $updated,
        ];
    }

    /**
     * Registrerar en manuell avstämningskontrollpunkt med deterministisk differensberäkning (bcmath).
     *
     * @return array<string, mixed>
     */
    public function recordReconciliationCheckpoint(
        TenantContext $ctx,
        int $accountId,
        string $checkpointDate,
        string|int|float $actualBalanceSek,
        string|int|float|null $expectedBalanceSek = null,
        ?string $note = null,
        bool $alsoRecordSnapshot = true
    ): array {
        $familyId = $ctx->requireFamilyId();
        if (!$this->visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $accountId)) {
            throw new RuntimeException('Åtkomst nekad. Du har inte behörighet att stämma av detta konto.', 403);
        }
        $account = $this->getAccountById($familyId, $accountId, $ctx->userId);

        $date = $this->parseRequiredDate($checkpointDate);
        $actual = DecimalMath::normalize($actualBalanceSek, 2);
        $expected = $expectedBalanceSek !== null && $expectedBalanceSek !== ''
            ? DecimalMath::normalize($expectedBalanceSek, 2)
            : DecimalMath::normalize((string) $account['current_balance_sek'], 2);

        $diff = DecimalMath::sub($actual, $expected, 2);
        $status = DecimalMath::isZero($diff, 2) ? 'MATCHED' : 'DISCREPANCY';
        $cleanNote = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO reconciliation_checkpoints (
                family_id, account_id, checkpoint_date, expected_balance_sek,
                actual_balance_sek, difference_sek, status, note, created_by_user_id
             ) VALUES (
                :fid, :aid, :cdate, :exp, :act, :diff, :status, :note, :uid
             )'
        );
        $stmt->execute([
            ':fid'    => $familyId,
            ':aid'    => $accountId,
            ':cdate'  => $date,
            ':exp'    => $expected,
            ':act'    => $actual,
            ':diff'   => $diff,
            ':status' => $status,
            ':note'   => $cleanNote,
            ':uid'    => $ctx->userId,
        ]);

        $checkpointId = (int) $this->pdo->lastInsertId();

        if ($alsoRecordSnapshot) {
            $this->recordBalanceSnapshot(
                $ctx,
                $accountId,
                $date,
                $actual,
                $cleanNote !== null ? 'Avstämning: ' . $cleanNote : 'Registrerad vid saldokontrollpunkt',
                'MANUAL'
            );
        }

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'ACCOUNT_CHECKPOINT_RECORDED',
            'account',
            (string) $accountId,
            ['checkpoint_id' => $checkpointId, 'status' => $status, 'difference_sek' => $diff]
        );

        return [
            'id'                   => $checkpointId,
            'account_id'           => $accountId,
            'checkpoint_date'      => $date,
            'expected_balance_sek' => $expected,
            'actual_balance_sek'   => $actual,
            'difference_sek'       => $diff,
            'status'               => $status,
            'note'                 => $cleanNote,
        ];
    }

    /**
     * Raderar en enskild saldosnapshot eller avstämningskontrollpunkt för ett konto.
     *
     * @return array<string, mixed>
     */
    public function deleteSnapshotOrCheckpoint(
        TenantContext $ctx,
        int $accountId,
        string $type,
        int $recordId
    ): array {
        $familyId = $ctx->requireFamilyId();
        $normalizedType = strtolower(trim($type));

        if (!in_array($normalizedType, ['snapshot', 'checkpoint'], true)) {
            throw new InvalidArgumentException('Ogiltig typ. Ange snapshot eller checkpoint.', 400);
        }
        if ($accountId <= 0 || $recordId <= 0) {
            throw new InvalidArgumentException('Ogiltigt konto- eller post-ID.', 400);
        }

        $this->findRawAccount($familyId, $accountId);
        if (!$this->visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $accountId)) {
            throw new RuntimeException('Åtkomst nekad. Du har inte behörighet att radera poster för detta konto.', 403);
        }

        if ($normalizedType === 'snapshot') {
            $findStmt = $this->pdo->prepare(
                'SELECT id, snapshot_date, balance_sek
                 FROM account_balance_snapshots
                 WHERE id = :id AND account_id = :aid AND family_id = :fid
                 LIMIT 1'
            );
            $findStmt->execute([':id' => $recordId, ':aid' => $accountId, ':fid' => $familyId]);
            $row = $findStmt->fetch();
            if (!is_array($row)) {
                throw new RuntimeException('Saldosnapshoten hittades inte på detta konto.', 404);
            }

            $delStmt = $this->pdo->prepare(
                'DELETE FROM account_balance_snapshots
                 WHERE id = :id AND account_id = :aid AND family_id = :fid'
            );
            $delStmt->execute([':id' => $recordId, ':aid' => $accountId, ':fid' => $familyId]);

            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                'ACCOUNT_SNAPSHOT_DELETED',
                'account',
                (string) $accountId,
                [
                    'snapshot_id'   => $recordId,
                    'snapshot_date' => (string) $row['snapshot_date'],
                    'balance_sek'   => (string) $row['balance_sek'],
                ]
            );
        } else {
            $findStmt = $this->pdo->prepare(
                'SELECT id, checkpoint_date, actual_balance_sek, status
                 FROM reconciliation_checkpoints
                 WHERE id = :id AND account_id = :aid AND family_id = :fid
                 LIMIT 1'
            );
            $findStmt->execute([':id' => $recordId, ':aid' => $accountId, ':fid' => $familyId]);
            $row = $findStmt->fetch();
            if (!is_array($row)) {
                throw new RuntimeException('Avstämningspunkten hittades inte på detta konto.', 404);
            }

            $delStmt = $this->pdo->prepare(
                'DELETE FROM reconciliation_checkpoints
                 WHERE id = :id AND account_id = :aid AND family_id = :fid'
            );
            $delStmt->execute([':id' => $recordId, ':aid' => $accountId, ':fid' => $familyId]);

            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                'ACCOUNT_CHECKPOINT_DELETED',
                'account',
                (string) $accountId,
                [
                    'checkpoint_id'      => $recordId,
                    'checkpoint_date'    => (string) $row['checkpoint_date'],
                    'actual_balance_sek' => (string) $row['actual_balance_sek'],
                    'status'             => (string) $row['status'],
                ]
            );
        }

        $refreshed = $this->getSnapshotsAndCheckpoints($familyId, $accountId, $ctx->userId);

        return [
            'deleted'     => [
                'type'       => $normalizedType,
                'id'         => $recordId,
                'account_id' => $accountId,
            ],
            'account'     => $refreshed['account'],
            'snapshots'   => $refreshed['snapshots'],
            'checkpoints' => $refreshed['checkpoints'],
        ];
    }

    /**
     * Krypterar kontonummer, skapar Blind Index och maskat suffix (t.ex. "****-4" eller "****-8912").
     *
     * @return array{0: string, 1: string, 2: string} [enc, bidx, masked]
     */
    public function encryptAccountFields(int $familyId, string $institution, string $rawAccountNumber): array
    {
        $crypto = $this->cryptoService();
        $enc = $crypto->encryptAccountNumber($familyId, $rawAccountNumber);
        $bidx = $crypto->computeBlindIndex($familyId, $institution, $rawAccountNumber);
        $visibleDigits = preg_match('/-\d$/', trim($rawAccountNumber)) === 1 ? 1 : 4;
        $masked = $crypto->maskAccountNumber($rawAccountNumber, $visibleDigits);

        return [$enc, $bidx, $masked];
    }

    /**
     * @return array<string, mixed>
     */
    private function getAccountById(int $familyId, int $accountId, ?int $userId = null): array
    {
        $accounts = $this->listAccounts($familyId, true, $userId, 'include');
        foreach ($accounts as $acc) {
            if ((int) $acc['id'] === $accountId) {
                return $acc;
            }
        }
        throw new RuntimeException('Kontot hittades inte i din familj.', 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function findRawAccount(int $familyId, int $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM accounts WHERE id = :id AND family_id = :fid LIMIT 1');
        $stmt->execute([':id' => $accountId, ':fid' => $familyId]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            throw new RuntimeException('Kontot hittades inte i din familj.', 404);
        }

        return $row;
    }

    /**
     * Raderar ett helt tomt familjekonto permanent (0 transaktioner, snapshots och avstämningar).
     * Användbart t.ex. för att städa bort ett felaktigt skapat konto efter batch-rollback.
     *
     * @return array{deleted: bool, account_id: int, display_name: string}
     */
    public function deleteEmptyAccount(TenantContext $ctx, int $accountId): array
    {
        $familyId = $ctx->requireFamilyId();
        $existing = $this->findRawAccount($familyId, $accountId);

        if (!$this->visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $accountId)) {
            throw new RuntimeException('Åtkomst nekad. Du har inte behörighet att radera detta konto.', 403);
        }

        $displayName = (string) $existing['display_name'];

        Database::transaction(function () use ($familyId, $accountId): void {
            $nonEmptySet = $this->loadNonEmptyAccountIdSet($familyId, $accountId);
            if (isset($nonEmptySet[$accountId])) {
                throw new RuntimeException(
                    'Kontot innehåller transaktioner eller saldosnapshots och kan inte raderas permanent. Arkivera det i stället.',
                    409
                );
            }

            if (CorporateActionEngine::hasTable($this->pdo, 'column_header_aliases')) {
                $this->pdo->prepare(
                    "DELETE FROM column_header_aliases
                     WHERE family_id = :fid AND source_profile = 'AVANZA_ACCOUNT_ALIAS' AND canonical_field = :cf"
                )->execute([':fid' => $familyId, ':cf' => 'account:' . $accountId]);
            }

            if (CorporateActionEngine::hasTable($this->pdo, 'account_import_aliases')) {
                $this->pdo->prepare(
                    'DELETE FROM account_import_aliases WHERE family_id = :fid AND account_id = :aid'
                )->execute([':fid' => $familyId, ':aid' => $accountId]);
            }

            $this->pdo->prepare(
                'DELETE FROM accounts WHERE id = :id AND family_id = :fid'
            )->execute([':id' => $accountId, ':fid' => $familyId]);
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'ACCOUNT_DELETED',
            'account',
            (string) $accountId,
            ['display_name' => $displayName]
        );

        return [
            'deleted'      => true,
            'account_id'   => $accountId,
            'display_name' => $displayName,
        ];
    }

    /**
     * Returnerar mängden konto-ID:n som har minst en rad i transaktions-, snapshot- eller avstämningstabellerna.
     *
     * @return array<int, true>
     */
    private function loadNonEmptyAccountIdSet(int $familyId, ?int $onlyAccountId = null): array
    {
        $tables = [
            'bank_transactions',
            'investment_transactions',
            'position_snapshots',
            'account_balance_snapshots',
            'reconciliation_checkpoints',
        ];
        $used = [];
        foreach ($tables as $tbl) {
            if (!CorporateActionEngine::hasTable($this->pdo, $tbl)) {
                continue;
            }
            if ($onlyAccountId !== null) {
                $stmt = $this->pdo->prepare("SELECT 1 FROM {$tbl} WHERE family_id = :fid AND account_id = :aid LIMIT 1");
                $stmt->execute([':fid' => $familyId, ':aid' => $onlyAccountId]);
                if ($stmt->fetchColumn() !== false) {
                    $used[$onlyAccountId] = true;
                    return $used;
                }
            } else {
                $stmt = $this->pdo->prepare("SELECT DISTINCT account_id FROM {$tbl} WHERE family_id = :fid");
                $stmt->execute([':fid' => $familyId]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $aid) {
                    $used[(int) $aid] = true;
                }
            }
        }
        return $used;
    }

    /**
     * @return array<int, string>
     */
    private function loadTransactionSumsByAccount(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT account_id, COALESCE(SUM(amount_sek), 0.00) AS total_sek
             FROM bank_transactions
             WHERE family_id = :fid AND review_status <> 'QUARANTINE'
             GROUP BY account_id"
        );
        $stmt->execute([':fid' => $familyId]);

        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(int) $row['account_id']] = DecimalMath::normalize((string) $row['total_sek'], 2);
        }
        return $map;
    }

    private function cryptoService(): CryptoService
    {
        if ($this->crypto === null) {
            $this->crypto = new CryptoService();
        }
        return $this->crypto;
    }

    private function parseRequiredDate(mixed $value): string
    {
        $str = trim((string) $value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str) !== 1) {
            throw new InvalidArgumentException('Datum måste anges i ISO-format (ÅÅÅÅ-MM-DD).');
        }
        return $str;
    }

    private function parseOptionalDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }
        return $this->parseRequiredDate($str);
    }

    private function parseOptionalDecimal(mixed $value, int $scale): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        return DecimalMath::normalize((string) $value, $scale);
    }
}
