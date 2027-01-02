<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Investments;

use DateTimeImmutable;
use InvalidArgumentException;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use PDO;
use RuntimeException;

/**
 * Portföljmotor för familjens inkluderade investeringskonton (Zero AI Math / DecimalMath).
 * Konsoliderar innehav över parent_asset_id, jämför mot OMXSPI och levererar drill-down per värdepapper.
 */
final class PortfolioOverviewService
{
    public const VALID_PERIODS = ['1D', '1V', '1W', '1M', '3M', '6M', 'YTD', '1Y', '3Y', 'ALL', 'CUSTOM'];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Normaliserar och validerar valt tidsspann för graf och kontomatris.
     *
     * @return array{period: string, from_date: ?string, to_date: ?string, label: string}
     */
    public static function resolvePeriodRange(
        string $period = 'ALL',
        ?string $fromDate = null,
        ?string $toDate = null,
        ?string $anchorDate = null
    ): array {
        $p = strtoupper(trim($period));
        if ($p === '1W') {
            $p = '1V';
        }
        if (!in_array($p, self::VALID_PERIODS, true)) {
            $p = 'ALL';
        }

        if ($p === 'ALL') {
            return [
                'period'    => 'ALL',
                'from_date' => null,
                'to_date'   => null,
                'label'     => 'Totalt',
            ];
        }

        if ($p === 'CUSTOM') {
            $f = $fromDate !== null ? trim($fromDate) : '';
            $t = $toDate !== null ? trim($toDate) : '';
            if (!self::isValidIsoDate($f) || !self::isValidIsoDate($t)) {
                throw new InvalidArgumentException('Ange giltiga datum (ÅÅÅÅ-MM-DD) för eget intervall.');
            }
            if ($f > $t) {
                throw new InvalidArgumentException('Från-datum får inte vara senare än till-datum.');
            }
            return [
                'period'    => 'CUSTOM',
                'from_date' => $f,
                'to_date'   => $t,
                'label'     => $f . ' – ' . $t,
            ];
        }

        $anchor = ($anchorDate !== null && self::isValidIsoDate($anchorDate))
            ? new DateTimeImmutable($anchorDate)
            : new DateTimeImmutable('today');
        $to = $anchor->format('Y-m-d');
        [$from, $label] = match ($p) {
            '1D'  => [$anchor->modify('-1 day')->format('Y-m-d'), '1D'],
            '1V'  => [$anchor->modify('-7 days')->format('Y-m-d'), '1V'],
            '1M'  => [$anchor->modify('-1 month')->format('Y-m-d'), '1M'],
            '3M'  => [$anchor->modify('-3 months')->format('Y-m-d'), '3M'],
            '6M'  => [$anchor->modify('-6 months')->format('Y-m-d'), '6M'],
            'YTD' => [$anchor->format('Y') . '-01-01', 'YTD'],
            '1Y'  => [$anchor->modify('-1 year')->format('Y-m-d'), '1Å'],
            '3Y'  => [$anchor->modify('-3 years')->format('Y-m-d'), '3Å'],
            default => [$anchor->format('Y') . '-01-01', 'YTD'],
        };

        return [
            'period'    => $p,
            'from_date' => $from,
            'to_date'   => $to,
            'label'     => $label,
        ];
    }

    private static function isValidIsoDate(string $date): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return false;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $dt instanceof DateTimeImmutable && $dt->format('Y-m-d') === $date;
    }

    /**
     * Returnerar kontomatris, KPI:er, innehavstabell (med Parent_Asset_ID-hopslagning) och avkastningsserie mot OMXSPI.
     *
     * @param ?list<int> $explicitAccountIds
     * @return array<string, mixed>
     */
    public function getOverview(
        int $familyId,
        ?int $accountId = null,
        bool $includeExited = false,
        ?string $statusFilter = null,
        ?int $userId = null,
        string $pensionMode = 'exclude',
        ?array $explicitAccountIds = null,
        string $period = 'ALL',
        ?string $fromDate = null,
        ?string $toDate = null,
        ?string $compareDate = null,
        ?string $valueDate = null
    ): array {
        $cleanCompare = $compareDate !== null && trim($compareDate) !== '' ? trim($compareDate) : null;
        $cleanValue = $valueDate !== null && trim($valueDate) !== '' ? trim($valueDate) : null;
        if ($cleanCompare !== null && !self::isValidIsoDate($cleanCompare)) {
            throw new InvalidArgumentException('Ange giltigt jämförelsedatum (ÅÅÅÅ-MM-DD).');
        }
        if ($cleanValue !== null && !self::isValidIsoDate($cleanValue)) {
            throw new InvalidArgumentException('Ange giltigt värdedatum (ÅÅÅÅ-MM-DD).');
        }
        if ($cleanCompare !== null && $cleanValue !== null && $cleanCompare > $cleanValue) {
            throw new InvalidArgumentException('Jämförelsedatum får inte vara senare än värdedatum.');
        }

        $visibility = new AccountVisibilityService($this->pdo);
        $normalizedPensionMode = AccountVisibilityService::normalizePensionMode($pensionMode);

        // Om ett specifikt konto begärts: verifiera att det inte är ett dolt privat pensionskonto
        if ($accountId !== null && $accountId > 0 && $visibility->isAccountHiddenPrivatePension($familyId, $userId, $accountId)) {
            throw new RuntimeException('Åtkomst nekad till detta privata pensionskonto.', 403);
        }

        $accounts = $this->loadInvestmentAccounts($familyId, $userId, $normalizedPensionMode, $explicitAccountIds);
        $allowedAccSet = [];
        foreach ($accounts as $acc) {
            $allowedAccSet[(int) $acc['id']] = true;
        }
        $allowedAccIds = array_keys($allowedAccSet);

        $historyBounds = $this->loadHistoryBounds($familyId, $accountId, $normalizedPensionMode, $allowedAccIds);
        $minHistoryDate = $historyBounds['min_history_date'];
        $maxHistoryDate = $historyBounds['max_history_date'];
        $latestAvailableDate = $historyBounds['latest_available_date'];

        $todayStr = date('Y-m-d');
        $anchorForPresets = ($cleanValue !== null)
            ? $cleanValue
            : ($maxHistoryDate !== '' && $maxHistoryDate <= $todayStr ? $maxHistoryDate : $todayStr);
        $periodInfo = self::resolvePeriodRange($period, $fromDate, $toDate, $anchorForPresets);

        $effectiveValueDate = $cleanValue ?? ($periodInfo['to_date'] ?? $maxHistoryDate);
        if ($cleanCompare !== null || $cleanValue !== null) {
            $rangeToDate = $effectiveValueDate;
            $rangeFromDate = $cleanCompare ?? ($periodInfo['from_date'] ?? $minHistoryDate);
            if ($rangeFromDate > $rangeToDate) {
                throw new InvalidArgumentException('Jämförelsedatum får inte vara senare än värdedatum.');
            }
            $effectiveCompareDate = $rangeFromDate;
            $periodInfo['from_date'] = $rangeFromDate;
            $periodInfo['to_date'] = $rangeToDate;
            if ($periodInfo['period'] === 'ALL') {
                $periodInfo['label'] = $rangeFromDate . ' – ' . $rangeToDate;
            }
        } else {
            $rangeFromDate = $periodInfo['from_date'];
            $rangeToDate = $periodInfo['to_date'];
            $effectiveCompareDate = $periodInfo['from_date'] ?? $minHistoryDate;
        }

        $recalcDate = ($cleanValue !== null && $cleanValue < $todayStr) ? $cleanValue : null;
        $engine = new CorporateActionEngine($this->pdo);
        $calc = $engine->recalculateForFamily($familyId, false, $recalcDate);

        $assets = $this->loadFamilyAssets($familyId);
        $rootMap = $this->buildRootMap($assets);
        $childrenByRoot = $this->buildChildrenMap($assets, $rootMap);
        $linkedCertsByUnderlying = $this->buildLinkedCertsMap($assets);

        // Filtrera bort dolda privata pensionstillgångar (och i exclude/only-läge beroende på aktivitet)
        $hiddenAssetIds = array_flip($visibility->getHiddenPrivatePensionAssetIds($familyId, $userId));
        $visibleModeAssetRoots = null;
        if ($normalizedPensionMode === 'only') {
            $onlyIds = $visibility->getAssetIdsWithActivityInAccounts($familyId, array_keys($allowedAccSet));
            $visibleModeAssetRoots = [];
            foreach ($onlyIds as $oid) {
                $visibleModeAssetRoots[$rootMap[$oid] ?? $oid] = true;
            }
        } elseif ($normalizedPensionMode === 'exclude' && $visibility->hasOwnerColumn()) {
            $allPensionIds = $this->loadAllPensionAccountIds($familyId);
            if ($allPensionIds !== []) {
                $pensionOnlyRoots = array_flip($visibility->getAssetIdsWithActivityInAccounts($familyId, $allPensionIds));
                $nonPensionRoots = array_flip($visibility->getAssetIdsWithActivityInAccounts($familyId, array_keys($allowedAccSet)));
                foreach (array_keys($pensionOnlyRoots) as $pidAsset) {
                    $pRoot = $rootMap[$pidAsset] ?? $pidAsset;
                    if (!isset($nonPensionRoots[$pidAsset]) && !isset($nonPensionRoots[$pRoot])) {
                        $status = strtoupper((string) ($assets[$pRoot]['status'] ?? ''));
                        if ($status !== 'WATCHLIST') {
                            $hiddenAssetIds[$pidAsset] = true;
                            $hiddenAssetIds[$pRoot] = true;
                        }
                    }
                }
            }
        }

        $latestPrices = $this->loadLatestGlobalPrices();
        $latestFx = $this->loadLatestFxRates();
        $snapRows = $this->loadLatestPositionSnapshots($familyId);
        $latestBalSnaps = $this->loadLatestAccountBalanceSnapshots($familyId);
        $lastTxDates = $this->loadLastActivityDates($familyId);
        $latestCheckpoints = $this->loadLatestReconciliationCheckpoints($familyId);

        // Slå samman (account_id, root_asset_id) från transaktionsmotorn med eventuella rena snapshot-innehav
        // Strikt begränsat till tillåtna/synliga konton enligt $pensionMode & fullmakt
        $combinedByAccRoot = [];
        foreach ($calc['positions_by_account_asset'] as $key => $st) {
            $stAid = (int) $st['account_id'];
            if (!isset($allowedAccSet[$stAid])) {
                continue;
            }
            $combinedByAccRoot[$key] = [
                'account_id'       => $stAid,
                'root_asset_id'    => (int) $st['root_asset_id'],
                'quantity'         => (string) $st['quantity'],
                'cost_basis_sek'   => DecimalMath::round((string) $st['cost_basis_sek'], 2),
                'avg_cost_sek'     => (string) $st['avg_cost_sek'],
                'realized_pnl_sek' => (string) $st['realized_pnl_sek'],
                'dividends_sek'    => (string) $st['dividends_sek'],
                'fees_sek'         => (string) $st['fees_sek'],
                'taxes_sek'        => (string) $st['taxes_sek'],
                'from_snapshot'    => false,
            ];
        }

        $snapAccountIds = [];
        $snapByAccRoot = [];
        foreach ($snapRows as $sr) {
            $aid = (int) $sr['account_id'];
            if (!isset($allowedAccSet[$aid])) {
                continue;
            }
            $snapAccountIds[$aid] = true;
            $fidAsset = (int) $sr['family_asset_id'];
            $rid = $rootMap[$fidAsset] ?? $fidAsset;
            $key = $aid . ':' . $rid;
            $snapByAccRoot[$key] = $sr;

            if (!isset($combinedByAccRoot[$key])) {
                $qty = DecimalMath::normalize((string) $sr['quantity'], 6);
                $gav = DecimalMath::normalize((string) $sr['avg_cost_sek'], 6);
                $cost = DecimalMath::mul($qty, $gav, 2);
                $combinedByAccRoot[$key] = [
                    'account_id'       => $aid,
                    'root_asset_id'    => $rid,
                    'quantity'         => $qty,
                    'cost_basis_sek'   => $cost,
                    'avg_cost_sek'     => $gav,
                    'realized_pnl_sek' => '0.00',
                    'dividends_sek'    => '0.00',
                    'fees_sek'         => '0.00',
                    'taxes_sek'        => '0.00',
                    'from_snapshot'    => true,
                ];
            }
        }

        // Beräkna marknadsvärde per (account_id, root_asset_id)
        // Prioritetsregel: om kontot har importerade investment_transactions eller position_snapshots
        // överskuggar importerad portföljdata alltid äldre manuella account_balance_snapshots / opening_balance_sek.
        $accStats = [];
        foreach ($accounts as $acc) {
            $aid = (int) $acc['id'];
            $sum = $calc['account_summaries'][$aid] ?? [];
            $hasTx = ((int) ($sum['tx_count'] ?? 0)) > 0;
            $hasPosSnap = isset($snapAccountIds[$aid]);
            $hasImportedData = $hasTx || $hasPosSnap;

            if ($hasImportedData) {
                $cashSek = $hasTx ? (string) ($sum['cash_balance_sek'] ?? '0.00') : '0.00';
                $valuationSource = $hasTx ? 'IMPORTED_TRANSACTIONS' : 'IMPORTED_POSITIONS';
                $lastActivity = $lastTxDates[$aid] ?? null;
            } elseif (isset($latestBalSnaps[$aid])) {
                $cashSek = DecimalMath::normalize((string) $latestBalSnaps[$aid]['balance_sek'], 2);
                $valuationSource = 'MANUAL_SNAPSHOT';
                $lastActivity = $lastTxDates[$aid] ?? (string) $latestBalSnaps[$aid]['snapshot_date'];
            } else {
                $cashSek = DecimalMath::normalize((string) ($acc['opening_balance_sek'] ?? '0.00'), 2);
                $valuationSource = 'OPENING_BALANCE';
                $lastActivity = $lastTxDates[$aid] ?? ($acc['opening_balance_date'] !== null ? (string) $acc['opening_balance_date'] : null);
            }

            $cat = strtoupper((string) ($acc['account_category'] ?? 'INVESTMENT'));
            $ownerUid = isset($acc['owner_user_id']) && $acc['owner_user_id'] !== null ? (int) $acc['owner_user_id'] : null;
            $ownerName = isset($acc['owner_display_name']) && $acc['owner_display_name'] !== null && trim((string) $acc['owner_display_name']) !== ''
                ? trim((string) $acc['owner_display_name'])
                : ($acc['owner_email'] ?? null);

            $cp = $latestCheckpoints[$aid] ?? null;
            if (is_array($cp)) {
                $cpStat = strtoupper((string) ($cp['status'] ?? ''));
                $cpDate = (string) ($cp['checkpoint_date'] ?? '');
                $cpDiff = DecimalMath::normalize((string) ($cp['difference_sek'] ?? '0'), 2);
                if ($cpStat === 'MATCHED') {
                    $isReconciled = true;
                    $reconStatus = 'OK';
                    $reconNote = "Kontrollpunkt {$cpDate}: 0 kr diff";
                } else {
                    $isReconciled = false;
                    $reconStatus = 'DISCREPANCY';
                    $reconNote = "Avvikelse {$cpDiff} kr ({$cpDate})";
                }
            } else {
                $isReconciled = false;
                $reconStatus = 'WARNING';
                $reconNote = 'Ingen avstämningspunkt registrerad ännu';
            }

            $accStats[$aid] = [
                'id'                    => $aid,
                'account_category'      => $cat,
                'owner_user_id'         => $ownerUid,
                'owner_name'            => $ownerName !== null ? (string) $ownerName : null,
                'is_owner'              => $cat === 'PENSION' && $userId !== null && $ownerUid !== null && $ownerUid === $userId,
                'is_shared_via_grant'   => $cat === 'PENSION' && $userId !== null && $ownerUid !== null && $ownerUid !== $userId,
                'institution'           => (string) ($acc['institution'] ?? ''),
                'display_name'          => (string) $acc['display_name'],
                'account_number_masked' => (string) ($acc['account_number_masked'] ?? ''),
                'deposited_sek'         => DecimalMath::normalize((string) ($sum['deposited_sek'] ?? '0.00'), 2),
                'withdrawn_sek'         => DecimalMath::normalize((string) ($sum['withdrawn_sek'] ?? '0.00'), 2),
                'transferred_sek'       => DecimalMath::normalize((string) ($sum['transferred_sek'] ?? '0.00'), 2),
                'realized_sek'          => DecimalMath::normalize((string) ($sum['realized_pnl_sek'] ?? '0.00'), 2),
                'realized_pnl_sek'      => DecimalMath::normalize((string) ($sum['realized_pnl_sek'] ?? '0.00'), 2),
                'dividends_sek'         => DecimalMath::normalize((string) ($sum['dividends_sek'] ?? '0.00'), 2),
                'tax_fees_sek'          => DecimalMath::normalize((string) ($sum['tax_fees_sek'] ?? '0.00'), 2),
                'interest_sek'          => DecimalMath::normalize((string) ($sum['interest_sek'] ?? '0.00'), 2),
                'other_sek'             => DecimalMath::normalize((string) ($sum['other_sek'] ?? '0.00'), 2),
                'market_value_sek'      => '0.00',
                'cost_basis_sek'        => '0.00',
                'invested_sek'          => '0.00',
                'cash_balance_sek'      => $cashSek,
                'unrealized_pnl_sek'    => '0.00',
                'unrealized_pnl_pct'    => '0.00',
                'total_value_sek'       => '0.00',
                'holdings_count'        => 0,
                'has_imported_data'     => $hasImportedData,
                'valuation_source'      => $valuationSource,
                'last_activity_date'    => $lastActivity,
                'is_reconciled'         => $isReconciled,
                'reconciled_status'     => $reconStatus,
                'reconciled_note'       => $reconNote,
            ];
        }

        $rootAgg = [];
        foreach ($combinedByAccRoot as $key => $row) {
            $aid = (int) $row['account_id'];
            $rid = (int) $row['root_asset_id'];
            if (!isset($assets[$rid])) {
                continue;
            }
            $asset = $assets[$rid];
            $qty = (string) $row['quantity'];
            $cost = (string) $row['cost_basis_sek'];

            $pricing = $this->resolveMarketValuation(
                $asset,
                $qty,
                $cost,
                $latestPrices,
                $latestFx,
                $snapByAccRoot[$key] ?? null
            );

            if (isset($accStats[$aid])) {
                $accStats[$aid]['market_value_sek'] = DecimalMath::add($accStats[$aid]['market_value_sek'], $pricing['market_value_sek'], 2);
                $accStats[$aid]['cost_basis_sek'] = DecimalMath::add($accStats[$aid]['cost_basis_sek'], $cost, 2);
                if (DecimalMath::compare($qty, '0', 6) > 0) {
                    $accStats[$aid]['holdings_count']++;
                }
            }

            if ($accountId !== null && $accountId > 0 && $aid !== $accountId) {
                continue;
            }

            if (!isset($rootAgg[$rid])) {
                $rootAgg[$rid] = $this->buildBaseHoldingRow(
                    $rid,
                    $asset,
                    $pricing,
                    $assets,
                    $childrenByRoot,
                    $linkedCertsByUnderlying,
                    $latestPrices
                );
            }

            $rootAgg[$rid]['quantity'] = DecimalMath::add($rootAgg[$rid]['quantity'], $qty, 6);
            $rootAgg[$rid]['cost_basis_sek'] = DecimalMath::add($rootAgg[$rid]['cost_basis_sek'], $cost, 2);
            $rootAgg[$rid]['market_value_sek'] = DecimalMath::add($rootAgg[$rid]['market_value_sek'], $pricing['market_value_sek'], 2);
            $rootAgg[$rid]['realized_pnl_sek'] = DecimalMath::add($rootAgg[$rid]['realized_pnl_sek'], (string) $row['realized_pnl_sek'], 2);
            $rootAgg[$rid]['dividends_sek'] = DecimalMath::add($rootAgg[$rid]['dividends_sek'], (string) $row['dividends_sek'], 2);
            $rootAgg[$rid]['fees_sek'] = DecimalMath::add($rootAgg[$rid]['fees_sek'], (string) $row['fees_sek'], 2);
            $rootAgg[$rid]['taxes_sek'] = DecimalMath::add($rootAgg[$rid]['taxes_sek'], (string) $row['taxes_sek'], 2);
            $rootAgg[$rid]['account_ids'][] = $aid;
        }

        // Lägg till rotposter utan transaktioner (WATCHLIST, INDIRECT_HOLDING, DELISTED_FROZEN, EXITED)
        // Exkludera privata pensionstillgångar och respektera pensionMode='only'
        foreach ($assets as $rid => $asset) {
            if (isset($rootAgg[$rid]) || isset($hiddenAssetIds[$rid])) {
                continue;
            }
            if ($visibleModeAssetRoots !== null && !isset($visibleModeAssetRoots[$rid])) {
                continue;
            }
            if ($asset['parent_asset_id'] !== null || strtoupper((string) $asset['asset_type']) === 'CORPORATE_ACTION_SUB') {
                continue;
            }
            $pricing = $this->resolveMarketValuation($asset, '0.000000', '0.00', $latestPrices, $latestFx, null);
            $rootAgg[$rid] = $this->buildBaseHoldingRow(
                $rid,
                $asset,
                $pricing,
                $assets,
                $childrenByRoot,
                $linkedCertsByUnderlying,
                $latestPrices
            );
        }

        // Slutför kontomatrisens KPI:er & periodbaserad utveckling
        $totalCash = '0.00';
        $totalRealized = '0.00';
        $totalDividends = '0.00';
        $scopedDeposited = '0.00';
        $scopedWithdrawn = '0.00';
        $scopedTaxFees = '0.00';
        $scopedInterest = '0.00';
        $scopedOther = '0.00';
        $scopedPeriodReturn = '0.00';
        $scopedHasPeriodHist = false;
        $scopedAllReconciled = true;
        $scopedAccCount = 0;
        $accountsMatrix = [];
        $accountsMatrixTotals = [
            'deposited_sek'    => '0.00',
            'withdrawn_sek'    => '0.00',
            'transferred_sek'  => '0.00',
            'realized_sek'     => '0.00',
            'dividends_sek'    => '0.00',
            'tax_fees_sek'     => '0.00',
            'interest_sek'     => '0.00',
            'other_sek'        => '0.00',
            'invested_sek'     => '0.00',
            'cash_balance_sek' => '0.00',
            'market_value_sek' => '0.00',
            'total_value_sek'  => '0.00',
            'all_reconciled'   => true,
            'account_count'    => 0,
        ];

        $cashTimelineByAccount = is_array($calc['account_cash_timeline'] ?? null) ? $calc['account_cash_timeline'] : [];
        $extCfTimelineByAccount = is_array($calc['account_ext_cf_timeline'] ?? null) ? $calc['account_ext_cf_timeline'] : [];
        $intCfTimelineByAccount = is_array($calc['account_int_cf_timeline'] ?? null) ? $calc['account_int_cf_timeline'] : [];
        $secTransferEventsByAccount = is_array($calc['account_sec_transfer_events'] ?? null) ? $calc['account_sec_transfer_events'] : [];
        $txAccountIds = [];
        foreach (array_keys($accStats) as $aidKey) {
            $aidInt = (int) $aidKey;
            if (
                !empty($cashTimelineByAccount[$aidInt])
                || !empty($extCfTimelineByAccount[$aidInt])
                || !empty($intCfTimelineByAccount[$aidInt])
                || !empty($secTransferEventsByAccount[$aidInt])
            ) {
                $txAccountIds[$aidInt] = true;
            }
        }
        $accountPeriodReturns = [];
        if ($accStats !== []) {
            $accountPeriodReturns = $this->computeAccountPeriodReturns(
                $familyId,
                array_keys($accStats),
                $rangeFromDate,
                $rangeToDate,
                $periodInfo['period'] === 'ALL' && $cleanCompare === null && $cleanValue === null ? 'Totalt' : $periodInfo['label'],
                $cashTimelineByAccount,
                $extCfTimelineByAccount,
                $intCfTimelineByAccount,
                $secTransferEventsByAccount,
                $assets
            );
        }

        foreach ($accStats as $aid => $st) {
            $st['invested_sek'] = $st['cost_basis_sek'];
            $st['unrealized_pnl_sek'] = DecimalMath::sub($st['market_value_sek'], $st['cost_basis_sek'], 2);
            $pct = DecimalMath::percent($st['unrealized_pnl_sek'], $st['cost_basis_sek'], 2);
            $st['unrealized_pnl_pct'] = $pct ?? '0.00';
            $st['total_value_sek'] = DecimalMath::add($st['market_value_sek'], $st['cash_balance_sek'], 2);
            $accStats[$aid]['total_value_sek'] = $st['total_value_sek'];

            $pr = $accountPeriodReturns[$aid] ?? null;
            if ($pr !== null && !empty($pr['period_has_history'])) {
                $st['period_return_sek'] = $pr['period_return_sek'];
                $st['period_return_pct'] = $pr['period_return_pct'];
                $st['period_label'] = $pr['period_label'];
                $st['period_has_history'] = true;
            } elseif ($periodInfo['period'] === 'ALL' && $cleanCompare === null && $cleanValue === null) {
                $st['period_return_sek'] = $st['unrealized_pnl_sek'];
                $st['period_return_pct'] = $st['unrealized_pnl_pct'];
                $st['period_label'] = 'Totalt';
                $st['period_has_history'] = (bool) $st['has_imported_data'];
            } else {
                $st['period_return_sek'] = '0.00';
                $st['period_return_pct'] = '0.00';
                $st['period_label'] = $periodInfo['label'];
                $st['period_has_history'] = false;
            }

            $accountsMatrix[] = $st;

            $accountsMatrixTotals['deposited_sek'] = DecimalMath::add($accountsMatrixTotals['deposited_sek'], $st['deposited_sek'], 2);
            $accountsMatrixTotals['withdrawn_sek'] = DecimalMath::add($accountsMatrixTotals['withdrawn_sek'], $st['withdrawn_sek'], 2);
            $accountsMatrixTotals['transferred_sek'] = DecimalMath::add($accountsMatrixTotals['transferred_sek'], $st['transferred_sek'], 2);
            $accountsMatrixTotals['realized_sek'] = DecimalMath::add($accountsMatrixTotals['realized_sek'], $st['realized_sek'], 2);
            $accountsMatrixTotals['dividends_sek'] = DecimalMath::add($accountsMatrixTotals['dividends_sek'], $st['dividends_sek'], 2);
            $accountsMatrixTotals['tax_fees_sek'] = DecimalMath::add($accountsMatrixTotals['tax_fees_sek'], $st['tax_fees_sek'], 2);
            $accountsMatrixTotals['interest_sek'] = DecimalMath::add($accountsMatrixTotals['interest_sek'], $st['interest_sek'], 2);
            $accountsMatrixTotals['other_sek'] = DecimalMath::add($accountsMatrixTotals['other_sek'], $st['other_sek'], 2);
            $accountsMatrixTotals['invested_sek'] = DecimalMath::add($accountsMatrixTotals['invested_sek'], $st['invested_sek'], 2);
            $accountsMatrixTotals['cash_balance_sek'] = DecimalMath::add($accountsMatrixTotals['cash_balance_sek'], $st['cash_balance_sek'], 2);
            $accountsMatrixTotals['market_value_sek'] = DecimalMath::add($accountsMatrixTotals['market_value_sek'], $st['market_value_sek'], 2);
            $accountsMatrixTotals['total_value_sek'] = DecimalMath::add($accountsMatrixTotals['total_value_sek'], $st['total_value_sek'], 2);
            $accountsMatrixTotals['account_count']++;
            if (empty($st['is_reconciled'])) {
                $accountsMatrixTotals['all_reconciled'] = false;
            }

            if ($accountId === null || $accountId <= 0 || $aid === $accountId) {
                $totalCash = DecimalMath::add($totalCash, $st['cash_balance_sek'], 2);
                $totalRealized = DecimalMath::add($totalRealized, $st['realized_pnl_sek'], 2);
                $totalDividends = DecimalMath::add($totalDividends, $st['dividends_sek'], 2);
                $scopedDeposited = DecimalMath::add($scopedDeposited, $st['deposited_sek'], 2);
                $scopedWithdrawn = DecimalMath::add($scopedWithdrawn, $st['withdrawn_sek'], 2);
                $scopedTaxFees = DecimalMath::add($scopedTaxFees, $st['tax_fees_sek'], 2);
                $scopedInterest = DecimalMath::add($scopedInterest, $st['interest_sek'], 2);
                $scopedOther = DecimalMath::add($scopedOther, $st['other_sek'], 2);
                $scopedAccCount++;
                if (empty($st['is_reconciled'])) {
                    $scopedAllReconciled = false;
                }
                if (!empty($st['period_has_history'])) {
                    $scopedHasPeriodHist = true;
                    $scopedPeriodReturn = DecimalMath::add($scopedPeriodReturn, $st['period_return_sek'], 2);
                }
            }
        }
        if ($accountsMatrixTotals['account_count'] === 0) {
            $accountsMatrixTotals['all_reconciled'] = false;
        }
        if ($scopedAccCount === 0) {
            $scopedAllReconciled = false;
        }

        // Beräkna totalt marknadsvärde & anskaffningsvärde (exkludera DELISTED_FROZEN och dubbelräknade INDIRECT_HOLDING)
        $totalMarket = '0.00';
        $totalCost = '0.00';
        $hasStatusCol = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status');
        foreach ($rootAgg as &$hRef) {
            $dbStatus = strtoupper((string) ($assets[$hRef['id']]['status'] ?? 'ACTIVE'));
            $hasPos = DecimalMath::compare($hRef['quantity'], CorporateActionEngine::DUST_THRESHOLD, 6) > 0;
            if ($hasStatusCol) {
                if ($dbStatus === 'DELISTED_FROZEN') {
                    $hRef['status'] = 'DELISTED_FROZEN';
                    $hRef['market_value_sek'] = '0.00';
                } elseif ($hasPos) {
                    $hRef['status'] = 'ACTIVE';
                } elseif (in_array($dbStatus, ['WATCHLIST', 'INDIRECT_HOLDING', 'EXITED'], true)) {
                    $hRef['status'] = $dbStatus;
                } else {
                    $hRef['status'] = 'EXITED';
                }
            } else {
                $hRef['status'] = $hasPos ? 'ACTIVE' : 'EXITED';
            }

            if ($hRef['status'] === 'ACTIVE') {
                $totalMarket = DecimalMath::add($totalMarket, $hRef['market_value_sek'], 2);
                $totalCost = DecimalMath::add($totalCost, $hRef['cost_basis_sek'], 2);
            }
        }
        unset($hRef);

        $statusCounts = [
            'ACTIVE'           => 0,
            'WATCHLIST'        => 0,
            'INDIRECT_HOLDING' => 0,
            'EXITED'           => 0,
            'DELISTED_FROZEN'  => 0,
            'ALL'              => count($rootAgg),
        ];
        foreach ($rootAgg as $hItem) {
            $stKey = (string) $hItem['status'];
            if (isset($statusCounts[$stKey])) {
                $statusCounts[$stKey]++;
            }
        }

        $normalizedFilter = $statusFilter !== null ? strtoupper(trim($statusFilter)) : '';
        if (!in_array($normalizedFilter, ['ACTIVE', 'WATCHLIST', 'INDIRECT_HOLDING', 'EXITED', 'DELISTED_FROZEN', 'ALL'], true)) {
            $normalizedFilter = '';
        }

        $holdings = [];
        foreach ($rootAgg as $h) {
            $st = (string) $h['status'];
            if ($normalizedFilter !== '') {
                if ($normalizedFilter !== 'ALL' && $st !== $normalizedFilter) {
                    continue;
                }
            } elseif (!$includeExited && $st !== 'ACTIVE') {
                continue;
            }

            $isActive = $st === 'ACTIVE';
            $h['avg_cost_sek'] = ($isActive && DecimalMath::compare($h['quantity'], CorporateActionEngine::DUST_THRESHOLD, 6) > 0)
                ? DecimalMath::div($h['cost_basis_sek'], $h['quantity'], 2)
                : '0.00';
            $h['unrealized_pnl_sek'] = $isActive
                ? DecimalMath::sub($h['market_value_sek'], $h['cost_basis_sek'], 2)
                : '0.00';
            $h['unrealized_pnl_pct'] = ($isActive && DecimalMath::compare($h['cost_basis_sek'], '0', 2) > 0)
                ? (DecimalMath::percent($h['unrealized_pnl_sek'], $h['cost_basis_sek'], 2) ?? '0.00')
                : '0.00';
            $h['weight_pct'] = ($isActive && DecimalMath::compare($totalMarket, '0', 2) > 0)
                ? (DecimalMath::percent($h['market_value_sek'], $totalMarket, 1) ?? '0.0')
                : '0.0';
            $h['account_ids'] = array_values(array_unique($h['account_ids']));

            $holdings[] = $h;
        }

        $statusRank = [
            'ACTIVE'           => 0,
            'INDIRECT_HOLDING' => 1,
            'WATCHLIST'        => 2,
            'EXITED'           => 3,
            'DELISTED_FROZEN'  => 4,
        ];
        usort($holdings, static function (array $a, array $b) use ($statusRank): int {
            if ($a['status'] !== $b['status']) {
                return ($statusRank[$a['status']] ?? 9) <=> ($statusRank[$b['status']] ?? 9);
            }
            $cmpVal = DecimalMath::compare($b['market_value_sek'], $a['market_value_sek'], 2);
            return $cmpVal !== 0 ? $cmpVal : strcasecmp((string) $a['name'], (string) $b['name']);
        });

        $totalUnrealized = DecimalMath::sub($totalMarket, $totalCost, 2);
        $totalUnrealizedPct = DecimalMath::percent($totalUnrealized, $totalCost, 2) ?? '0.00';
        $totalPortfolioValue = DecimalMath::add($totalMarket, $totalCash, 2);
        $realizedPlusDividends = DecimalMath::add($totalRealized, $totalDividends, 2);

        // Berika varje post med senaste värderingsintervall (reports) & 52V-spann (daily_prices)
        if ($holdings !== []) {
            $assetIds = array_map(static fn (array $h): int => (int) $h['id'], $holdings);
            $globalIds = [];
            foreach ($holdings as $hItem) {
                if (!empty($hItem['global_asset_id'])) {
                    $globalIds[] = (int) $hItem['global_asset_id'];
                }
            }
            $globalIds = array_values(array_unique($globalIds));

            $latestValMap = $this->loadLatestValuationsByAsset($familyId, $assetIds);
            $range52wMap = $this->loadRange52wByGlobalAsset($globalIds);
            $comparePrices = $this->loadGlobalPricesAsOf($effectiveCompareDate);
            $compareFx = $this->loadFxRatesAsOf($effectiveCompareDate);

            foreach ($holdings as &$hEnrich) {
                $aid = (int) $hEnrich['id'];
                $gid = !empty($hEnrich['global_asset_id']) ? (int) $hEnrich['global_asset_id'] : null;
                $isActiveHolding = ((string) ($hEnrich['status'] ?? '')) === 'ACTIVE';
                $isFrozenHolding = ((string) ($hEnrich['status'] ?? '')) === 'DELISTED_FROZEN';
                $assetCcy = strtoupper(trim((string) ($hEnrich['currency'] ?? 'SEK')));
                $priceCcy = strtoupper(trim((string) ($hEnrich['price_currency'] ?? $assetCcy)));
                $fxRateToSek = $assetCcy === 'SEK'
                    ? '1.000000'
                    : DecimalMath::normalize((string) ($hEnrich['fx_rate_to_sek'] ?? ($latestFx[$assetCcy] ?? '1.000000')), 6);
                if (DecimalMath::compare($fxRateToSek, '0', 6) <= 0) {
                    $fxRateToSek = '1.000000';
                }
                $priceFx = $priceCcy === 'SEK'
                    ? '1.000000'
                    : DecimalMath::normalize((string) ($hEnrich['fx_rate_to_sek'] ?? ($latestFx[$priceCcy] ?? $fxRateToSek)), 6);
                if (DecimalMath::compare($priceFx, '0', 6) <= 0) {
                    $priceFx = $fxRateToSek;
                }

                $avgCostSek = DecimalMath::normalize((string) ($hEnrich['avg_cost_sek'] ?? '0.00'), 2);
                $gavNative = '0.00';
                if ($isActiveHolding && DecimalMath::compare($avgCostSek, '0', 2) > 0) {
                    $gavNative = $assetCcy === 'SEK'
                        ? $avgCostSek
                        : DecimalMath::div($avgCostSek, $priceFx, 2);
                }

                $jmfChangePct = null;
                $jmfChangeSek = null;
                if (!$isFrozenHolding && $gid !== null && isset($comparePrices[$gid]) && $hEnrich['current_price_sek'] !== null) {
                    $cmpRow = $comparePrices[$gid];
                    $cmpClose = DecimalMath::normalize((string) $cmpRow['close_price'], 6);
                    $cmpCcy = strtoupper(trim((string) ($cmpRow['currency'] ?? $assetCcy)));
                    $cmpFx = $cmpCcy === 'SEK' ? '1.000000' : ($compareFx[$cmpCcy] ?? ($latestFx[$cmpCcy] ?? '1.000000'));
                    $cmpPriceSek = DecimalMath::mul($cmpClose, $cmpFx, 6);
                    $curPriceSek = DecimalMath::normalize((string) $hEnrich['current_price_sek'], 6);
                    if (DecimalMath::compare($cmpPriceSek, '0', 6) > 0) {
                        $diffPerShare = DecimalMath::sub($curPriceSek, $cmpPriceSek, 6);
                        $jmfChangePct = DecimalMath::percent($diffPerShare, $cmpPriceSek, 2);
                        if ($isActiveHolding && DecimalMath::compare((string) $hEnrich['quantity'], CorporateActionEngine::DUST_THRESHOLD, 6) > 0) {
                            $jmfChangeSek = DecimalMath::mul($diffPerShare, (string) $hEnrich['quantity'], 2);
                        }
                    }
                }

                $hEnrich['price_native'] = $hEnrich['current_price_native'];
                $hEnrich['fx_rate_to_sek'] = $priceFx;
                $hEnrich['gav_native'] = $gavNative;
                $hEnrich['gav_sek'] = $avgCostSek;
                $hEnrich['portfolio_weight_pct'] = $hEnrich['weight_pct'];
                $hEnrich['unrealized_sek'] = $hEnrich['unrealized_pnl_sek'];
                $hEnrich['unrealized_pct'] = $hEnrich['unrealized_pnl_pct'];
                $hEnrich['realized_sek'] = $hEnrich['realized_pnl_sek'];
                $hEnrich['jmf_change_pct'] = $jmfChangePct;
                $hEnrich['jmf_change_sek'] = $jmfChangeSek;

                $rawVal = $latestValMap[$aid] ?? null;
                if ($rawVal !== null) {
                    $rawVal['zone'] = self::deriveValuationZone(
                        $hEnrich['current_price_native'] !== null ? (string) $hEnrich['current_price_native'] : null,
                        (string) $rawVal['neg_min'],
                        (string) $rawVal['neg_max'],
                        (string) $rawVal['neutral_max'],
                        (string) $rawVal['pos_max']
                    );
                }
                $hEnrich['latest_valuation'] = $rawVal;

                $r52 = ($gid !== null && isset($range52wMap[$gid])) ? $range52wMap[$gid] : null;
                if ($r52 !== null) {
                    $curPrice = $hEnrich['current_price_native'] !== null ? (string) $hEnrich['current_price_native'] : null;
                    $posPct = null;
                    if ($curPrice !== null) {
                        $span = DecimalMath::sub((string) $r52['high'], (string) $r52['low'], 6);
                        if (DecimalMath::compare($span, '0', 6) > 0) {
                            $diff = DecimalMath::sub($curPrice, (string) $r52['low'], 6);
                            $rawPct = (float) DecimalMath::mul(DecimalMath::div($diff, $span, 6), '100', 2);
                            $posPct = round(max(0.0, min(100.0, $rawPct)), 1);
                        }
                    }
                    $r52['position_pct'] = $posPct;
                }
                $hEnrich['range_52w'] = $r52;
            }
            unset($hEnrich);
        }

        $perfSeries = $this->loadPerformanceSeries(
            $familyId,
            $accountId,
            $normalizedPensionMode,
            $allowedAccIds,
            $rangeFromDate,
            $rangeToDate,
            $cashTimelineByAccount,
            $extCfTimelineByAccount,
            $intCfTimelineByAccount,
            $secTransferEventsByAccount,
            $assets
        );

        $investedSharePct = DecimalMath::percent($totalMarket, $totalPortfolioValue, 1) ?? '0.0';
        $cashSharePct = DecimalMath::percent($totalCash, $totalPortfolioValue, 1) ?? '0.0';

        // Förändringar sedan JMF-datum (compare_date)
        $cmpBase = $this->resolveComparisonSnapshot(
            $familyId,
            $accountId,
            $normalizedPensionMode,
            $allowedAccIds,
            $effectiveCompareDate,
            $cashTimelineByAccount,
            $txAccountIds
        );
        $portValDeltaSek = null;
        $portValDeltaPct = null;
        $holdingsValDeltaSek = null;
        $holdingsValDeltaPct = null;
        $cashDeltaSek = null;
        $cashDeltaPct = null;

        if ($cmpBase !== null) {
            $cmpMarket = $cmpBase['market_value_sek'];
            $cmpCash = $cmpBase['cash_balance_sek'];
            $cmpTotal = $cmpBase['total_value_sek'];
            $portValDeltaSek = DecimalMath::sub($totalPortfolioValue, $cmpTotal, 2);
            $portValDeltaPct = DecimalMath::compare($cmpTotal, '0', 2) > 0
                ? DecimalMath::percent($portValDeltaSek, $cmpTotal, 1)
                : null;
            $holdingsValDeltaSek = DecimalMath::sub($totalMarket, $cmpMarket, 2);
            $holdingsValDeltaPct = DecimalMath::compare($cmpMarket, '0', 2) > 0
                ? DecimalMath::percent($holdingsValDeltaSek, $cmpMarket, 1)
                : null;
            $cashDeltaSek = DecimalMath::sub($totalCash, $cmpCash, 2);
            $absCmpCash = DecimalMath::abs($cmpCash, 2);
            $cashDeltaPct = DecimalMath::compare($absCmpCash, '0', 2) > 0
                ? DecimalMath::percent($cashDeltaSek, $absCmpCash, 1)
                : null;
        }

        // Ackumulerad totalavkastning & periodavkastning / benchmark alpha
        $totalReturnAccumSek = DecimalMath::add($totalUnrealized, $totalRealized, 2);
        $totalReturnAccumSek = DecimalMath::add($totalReturnAccumSek, $totalDividends, 2);
        $totalReturnAccumSek = DecimalMath::add($totalReturnAccumSek, $scopedTaxFees, 2);
        $totalReturnAccumSek = DecimalMath::add($totalReturnAccumSek, $scopedInterest, 2);
        $totalReturnAccumSek = DecimalMath::add($totalReturnAccumSek, $scopedOther, 2);

        $fullPctArr = $perfSeries['full_series']['portfolio_pct'] ?? [];
        $scopedNetCapital = DecimalMath::add($scopedDeposited, $scopedWithdrawn, 2);
        $accumDenom = DecimalMath::compare($scopedNetCapital, '0', 2) > 0 ? $scopedNetCapital : $totalCost;
        if (is_array($fullPctArr) && count($fullPctArr) >= 2) {
            $totalReturnAccumPct = DecimalMath::normalize((string) $fullPctArr[count($fullPctArr) - 1], 2);
        } else {
            $totalReturnAccumPct = DecimalMath::percent($totalReturnAccumSek, $accumDenom, 2) ?? '0.00';
        }

        $scopeIdsForPeriod = ($accountId !== null && $accountId > 0) ? [$accountId] : $allowedAccIds;
        $scopeHasTxHistory = false;
        foreach ($scopeIdsForPeriod as $sAid) {
            if (isset($txAccountIds[(int) $sAid])) {
                $scopeHasTxHistory = true;
                break;
            }
        }

        if ($cmpBase !== null && $effectiveValueDate >= $maxHistoryDate && $scopeHasTxHistory) {
            $cmpByAcc = is_array($cmpBase['by_account'] ?? null) ? $cmpBase['by_account'] : [];
            $periodWindows = [];
            $periodStartByAcc = [];
            $periodEndByAcc = [];

            foreach ($scopeIdsForPeriod as $sAidRaw) {
                $sAid = (int) $sAidRaw;
                if (isset($cmpByAcc[$sAid])) {
                    $vStartAcc = (string) $cmpByAcc[$sAid]['total_value_sek'];
                    $dt0Acc = (string) $cmpByAcc[$sAid]['date'];
                } elseif (isset($txAccountIds[$sAid])) {
                    $vStartAcc = '0.00';
                    $dt0Acc = $effectiveCompareDate;
                } else {
                    // Manuellt-/positionssnapshotskonto utan transaktions- eller prestationshistorik
                    continue;
                }
                $periodStartByAcc[$sAid] = $vStartAcc;
                $periodEndByAcc[$sAid] = (string) ($accStats[$sAid]['total_value_sek'] ?? '0.00');
                $periodWindows[$sAid] = ['from' => $dt0Acc, 'to' => $recalcDate];
            }

            if ($periodWindows !== []) {
                $cfByAcc = $this->sumNetCashFlowsInWindows(
                    $periodWindows,
                    $extCfTimelineByAccount,
                    $intCfTimelineByAccount,
                    $secTransferEventsByAccount,
                    $assets
                );
                $periodReturnSek = '0.00';
                foreach ($periodWindows as $sAid => $_win) {
                    $deltaVal = DecimalMath::sub($periodEndByAcc[$sAid], $periodStartByAcc[$sAid], 2);
                    $accPeriodRet = DecimalMath::sub($deltaVal, $cfByAcc[$sAid] ?? '0.00', 2);
                    $periodReturnSek = DecimalMath::add($periodReturnSek, $accPeriodRet, 2);
                }
            } else {
                $periodReturnSek = $scopedHasPeriodHist
                    ? $scopedPeriodReturn
                    : (($periodInfo['period'] === 'ALL' && $cleanCompare === null && $cleanValue === null) ? $totalReturnAccumSek : '0.00');
            }
        } else {
            $periodReturnSek = $scopedHasPeriodHist
                ? $scopedPeriodReturn
                : (($periodInfo['period'] === 'ALL' && $cleanCompare === null && $cleanValue === null) ? $totalReturnAccumSek : '0.00');
        }
        $periodPortPct = $perfSeries['portfolio_return_pct'];
        $periodOmxPct = $perfSeries['omxspi_return_pct'];
        $alphaVsOmx = ($periodPortPct !== null && $periodOmxPct !== null)
            ? DecimalMath::sub($periodPortPct, $periodOmxPct, 2)
            : null;

        $presetAnchor = new DateTimeImmutable($effectiveValueDate);
        $clampPresetDate = static function (string $dt) use ($minHistoryDate, $effectiveValueDate): string {
            return $dt < $minHistoryDate ? $minHistoryDate : ($dt > $effectiveValueDate ? $effectiveValueDate : $dt);
        };
        $timelinePresets = [
            ['id' => '1D',  'label' => '1D',   'compare_date' => $clampPresetDate($presetAnchor->modify('-1 day')->format('Y-m-d'))],
            ['id' => '1V',  'label' => '1V',   'compare_date' => $clampPresetDate($presetAnchor->modify('-7 days')->format('Y-m-d'))],
            ['id' => '1M',  'label' => '1M',   'compare_date' => $clampPresetDate($presetAnchor->modify('-1 month')->format('Y-m-d'))],
            ['id' => 'YTD', 'label' => 'YTD',  'compare_date' => $clampPresetDate($presetAnchor->format('Y') . '-01-01')],
            ['id' => '1Y',  'label' => '1Å',   'compare_date' => $clampPresetDate($presetAnchor->modify('-1 year')->format('Y-m-d'))],
            ['id' => 'ALL', 'label' => 'Allt', 'compare_date' => $minHistoryDate],
        ];

        $allocation = $this->buildAllocationBreakdown($rootAgg, $totalMarket, $totalCash);
        $valueCreation = $this->buildValueCreationSummary(
            $totalRealized,
            $totalUnrealized,
            $totalDividends,
            $scopedInterest,
            $scopedOther,
            $scopedTaxFees
        );
        $yearlyVcRaw = is_array($calc['account_yearly_value_creation'] ?? null)
            ? $calc['account_yearly_value_creation']
            : [];
        $valueCreationByYear = $this->buildValueCreationByYear(
            $yearlyVcRaw,
            array_keys($accStats),
            $accountId,
            $totalUnrealized,
            $effectiveValueDate
        );

        return [
            'kpis' => [
                'total_market_value_sek'      => $totalMarket,
                'total_portfolio_value_sek'   => $totalPortfolioValue,
                'total_cost_basis_sek'        => $totalCost,
                'unrealized_pnl_sek'          => $totalUnrealized,
                'unrealized_pnl_pct'          => $totalUnrealizedPct,
                'realized_pnl_sek'            => $totalRealized,
                'dividends_sek'               => $totalDividends,
                'realized_plus_dividends_sek' => $realizedPlusDividends,
                'cash_balance_sek'            => $totalCash,
                'active_holdings_count'       => $statusCounts['ACTIVE'],
                'invested_share_pct'          => $investedSharePct,
                'cash_share_pct'              => $cashSharePct,
                'all_reconciled'              => $scopedAllReconciled,
                'portfolio_value_delta_sek'   => $portValDeltaSek,
                'portfolio_value_delta_pct'   => $portValDeltaPct,
                'holdings_value_delta_sek'    => $holdingsValDeltaSek,
                'holdings_value_delta_pct'    => $holdingsValDeltaPct,
                'cash_delta_sek'              => $cashDeltaSek,
                'cash_delta_pct'              => $cashDeltaPct,
                'total_return_accum_sek'      => $totalReturnAccumSek,
                'total_return_accum_pct'      => $totalReturnAccumPct,
                'period_return_sek'           => $periodReturnSek,
                'period_return_pct'           => $periodPortPct,
                'period_omxspi_return_pct'    => $periodOmxPct,
                'alpha_vs_omxspi_pct_pts'     => $alphaVsOmx,
            ],
            'pension_mode'           => $normalizedPensionMode,
            'period_info'            => $periodInfo,
            'timeline_meta'          => [
                'compare_date'          => $effectiveCompareDate,
                'value_date'            => $effectiveValueDate,
                'min_history_date'      => $minHistoryDate,
                'max_history_date'      => $maxHistoryDate,
                'latest_available_date' => $latestAvailableDate,
                'presets'               => $timelinePresets,
            ],
            'status_counts'          => $statusCounts,
            'accounts_matrix'        => $accountsMatrix,
            'accounts_matrix_totals' => $accountsMatrixTotals,
            'holdings'               => $holdings,
            'allocation'             => $allocation,
            'value_creation'         => $valueCreation,
            'value_creation_by_year' => $valueCreationByYear,
            'performance_series'     => $perfSeries,
            'recent_news'            => $this->loadRecentNews($familyId, 6, array_keys($hiddenAssetIds)),
        ];
    }

    /**
     * Hämtar senaste analyserade värderingsintervall per familjetillgång (SQLite- & MySQL-portabel).
     *
     * @param list<int> $assetIds
     * @return array<int, array<string, mixed>>
     */
    private function loadLatestValuationsByAsset(int $familyId, array $assetIds): array
    {
        if ($assetIds === [] || !CorporateActionEngine::hasTable($this->pdo, 'reports')) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($assetIds), '?'));
        $sql = "SELECT family_asset_id, report_year, report_quarter, valuation_currency,
                       neg_min, neg_max, neutral_min, neutral_max, pos_min, pos_max
                FROM reports
                WHERE family_id = ?
                  AND family_asset_id IN ({$ph})
                  AND neg_min IS NOT NULL
                  AND pos_max IS NOT NULL
                ORDER BY report_year DESC,
                         CASE report_quarter WHEN 'Q4' THEN 4 WHEN 'Q3' THEN 3 WHEN 'Q2' THEN 2 ELSE 1 END DESC,
                         id DESC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$familyId], array_values($assetIds)));
        $map = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $aid = (int) $r['family_asset_id'];
            if (isset($map[$aid])) {
                continue;
            }
            $negMin = DecimalMath::normalize((string) $r['neg_min'], 4);
            $posMax = DecimalMath::normalize((string) $r['pos_max'], 4);
            if (DecimalMath::compare($posMax, $negMin, 4) <= 0) {
                continue;
            }
            $negMax = $r['neg_max'] !== null ? DecimalMath::normalize((string) $r['neg_max'], 4) : $negMin;
            $neuMin = $r['neutral_min'] !== null ? DecimalMath::normalize((string) $r['neutral_min'], 4) : $negMax;
            $neuMax = $r['neutral_max'] !== null ? DecimalMath::normalize((string) $r['neutral_max'], 4) : $neuMin;
            $posMin = $r['pos_min'] !== null ? DecimalMath::normalize((string) $r['pos_min'], 4) : $neuMax;

            $map[$aid] = [
                'period_label'       => trim(((string) $r['report_quarter']) . ' ' . ((int) $r['report_year'])),
                'report_year'        => (int) $r['report_year'],
                'report_quarter'     => (string) $r['report_quarter'],
                'valuation_currency' => strtoupper(trim((string) ($r['valuation_currency'] ?: 'SEK'))),
                'neg_min'            => $negMin,
                'neg_max'            => $negMax,
                'neutral_min'        => $neuMin,
                'neutral_max'        => $neuMax,
                'pos_min'            => $posMin,
                'pos_max'            => $posMax,
                'zone'               => null,
            ];
        }
        return $map;
    }

    /**
     * Beräknar 52-veckorsspann (365 dagar) i batch för globala tillgångar (SQLite- & MySQL-portabel).
     *
     * @param list<int> $globalIds
     * @return array<int, array{low: string, high: string, position_pct: ?float}>
     */
    private function loadRange52wByGlobalAsset(array $globalIds): array
    {
        if ($globalIds === [] || !CorporateActionEngine::hasTable($this->pdo, 'daily_prices')) {
            return [];
        }
        $cutoff = date('Y-m-d', strtotime('-365 days'));
        $ph = implode(',', array_fill(0, count($globalIds), '?'));
        $sql = "SELECT global_asset_id, MIN(close_price) AS low_price, MAX(close_price) AS high_price
                FROM daily_prices
                WHERE global_asset_id IN ({$ph})
                  AND price_date >= ?
                  AND (close_price + 0) > 0
                GROUP BY global_asset_id";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge(array_values($globalIds), [$cutoff]));
        $map = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $gid = (int) $r['global_asset_id'];
            $low = DecimalMath::normalize((string) $r['low_price'], 4);
            $high = DecimalMath::normalize((string) $r['high_price'], 4);
            if (DecimalMath::compare($low, '0', 4) > 0 && DecimalMath::compare($high, '0', 4) > 0) {
                $map[$gid] = [
                    'low'          => $low,
                    'high'         => $high,
                    'position_pct' => null,
                ];
            }
        }
        return $map;
    }

    public static function deriveValuationZone(
        ?string $currentPrice,
        string $negMin,
        string $negMax,
        string $neuMax,
        string $posMax
    ): ?string {
        if ($currentPrice === null || trim($currentPrice) === '' || DecimalMath::compare($currentPrice, '0', 4) <= 0) {
            return null;
        }
        if (DecimalMath::compare($currentPrice, $negMin, 4) < 0) {
            return 'Negativ (under spann)';
        }
        if (DecimalMath::compare($currentPrice, $negMax, 4) < 0) {
            return 'Negativ';
        }
        if (DecimalMath::compare($currentPrice, $neuMax, 4) < 0) {
            return 'Neutral';
        }
        if (DecimalMath::compare($currentPrice, $posMax, 4) <= 0) {
            return 'Positiv';
        }
        return 'Positiv (över spann)';
    }

    /**
     * Hämtar de senaste 6 bolags- och makronyheterna för nyhetsremsan i /investments.
     * Exkluderar nyheter kopplade uteslutande till dolda privata pensionsinnehav.
     *
     * @param list<int> $hiddenAssetIds
     * @return list<array<string, mixed>>
     */
    private function loadRecentNews(int $familyId, int $limit = 6, array $hiddenAssetIds = []): array
    {
        if (
            !CorporateActionEngine::hasTable($this->pdo, 'asset_news')
            || !CorporateActionEngine::hasTable($this->pdo, 'asset_news_links')
        ) {
            return [];
        }

        $safeLimit = max(1, min(20, $limit));
        $hiddenSet = array_flip($hiddenAssetIds);
        $stmt = $this->pdo->prepare(
            "SELECT id, source_url, headline, news_summary, overall_sentiment, published_at
             FROM asset_news
             WHERE family_id = :fid
             ORDER BY published_at DESC, id DESC
             LIMIT " . ($safeLimit * 3)
        );
        $stmt->execute([':fid' => $familyId]);
        $rows = $stmt->fetchAll() ?: [];
        if ($rows === []) {
            return [];
        }

        $nIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $ph = implode(',', array_fill(0, count($nIds), '?'));
        $lStmt = $this->pdo->prepare(
            "SELECT l.news_id, l.family_asset_id, fa.name AS asset_name, fa.ticker AS asset_ticker, l.matched_entity_or_term
             FROM asset_news_links l
             LEFT JOIN family_assets fa ON fa.id = l.family_asset_id AND fa.family_id = l.family_id
             WHERE l.family_id = ? AND l.news_id IN ({$ph})
             ORDER BY l.id ASC"
        );
        $lStmt->execute(array_merge([$familyId], $nIds));
        $linksByNews = [];
        $hasHiddenOnly = [];
        foreach ($lStmt->fetchAll() ?: [] as $lr) {
            $nid = (int) $lr['news_id'];
            $faid = $lr['family_asset_id'] !== null ? (int) $lr['family_asset_id'] : null;
            if ($faid !== null && isset($hiddenSet[$faid])) {
                if (!isset($hasHiddenOnly[$nid])) {
                    $hasHiddenOnly[$nid] = true;
                }
                continue;
            }
            $hasHiddenOnly[$nid] = false;
            $linksByNews[$nid][] = [
                'family_asset_id'        => $faid,
                'asset_name'             => $lr['asset_name'] !== null ? (string) $lr['asset_name'] : null,
                'asset_ticker'           => $lr['asset_ticker'] !== null ? (string) $lr['asset_ticker'] : null,
                'matched_entity_or_term' => $lr['matched_entity_or_term'] !== null ? (string) $lr['matched_entity_or_term'] : null,
            ];
        }

        $out = [];
        foreach ($rows as $r) {
            $nid = (int) $r['id'];
            if (!empty($hasHiddenOnly[$nid]) && empty($linksByNews[$nid])) {
                continue;
            }
            $out[] = [
                'id'                => $nid,
                'source_url'        => (string) $r['source_url'],
                'headline'          => (string) $r['headline'],
                'news_summary'      => (string) $r['news_summary'],
                'overall_sentiment' => (string) ($r['overall_sentiment'] ?? 'NEUTRAL'),
                'published_at'      => (string) $r['published_at'],
                'links'             => $linksByNews[$nid] ?? [],
            ];
            if (count($out) >= $safeLimit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Returnerar fullständig detaljvy för ett enskilt värdepapper inkl. hopslagen parent_asset_id-historik.
     *
     * @return array<string, mixed>
     */
    public function getAssetDetail(int $familyId, int $assetId, ?int $userId = null, ?string $userRole = null): array
    {
        return (new AssetDetailService($this->pdo))->getAssetDetail($familyId, $assetId, $userId, $userRole);
    }

    /**
     * @param array<string, mixed> $asset
     * @param array<string, mixed> $pricing
     * @param array<int, array<string, mixed>> $allAssets
     * @param array<int, list<array<string, mixed>>> $childrenByRoot
     * @param array<int, list<array<string, mixed>>> $linkedCertsByUnderlying
     * @param array<int, array<string, mixed>> $latestPrices
     * @return array<string, mixed>
     */
    private function buildBaseHoldingRow(
        int $rid,
        array $asset,
        array $pricing,
        array $allAssets,
        array $childrenByRoot,
        array $linkedCertsByUnderlying,
        array $latestPrices
    ): array {
        $gid = $asset['global_asset_id'] !== null ? (int) $asset['global_asset_id'] : null;
        $dp = ($gid !== null && isset($latestPrices[$gid])) ? $latestPrices[$gid] : null;
        $assetType = strtoupper((string) $asset['asset_type']);
        $expDir = null;
        if ($assetType === 'CERTIFICATE') {
            $rawDir = strtoupper(trim((string) ($asset['exposure_direction'] ?? '')));
            $expDir = in_array($rawDir, ['LONG', 'INVERSE'], true)
                ? $rawDir
                : CorporateActionEngine::detectCertificateDirection((string) $asset['name']);
        }

        $uId = $asset['underlying_asset_id'] !== null ? (int) $asset['underlying_asset_id'] : 0;
        $underlying = null;
        if ($uId > 0 && isset($allAssets[$uId])) {
            $ua = $allAssets[$uId];
            $underlying = [
                'id'       => $uId,
                'name'     => (string) $ua['name'],
                'ticker'   => $ua['ticker'] !== null ? (string) $ua['ticker'] : null,
                'currency' => (string) $ua['currency'],
                'status'   => (string) ($ua['status'] ?? 'ACTIVE'),
            ];
        }

        return [
            'id'                   => $rid,
            'global_asset_id'      => $gid,
            'isin'                 => $asset['isin'] !== null ? (string) $asset['isin'] : null,
            'ticker'               => $asset['ticker'] !== null ? (string) $asset['ticker'] : null,
            'name'                 => (string) $asset['name'],
            'asset_type'           => $assetType,
            'sector_id'            => $asset['sector_id'] !== null ? (int) $asset['sector_id'] : null,
            'sector_name'          => (string) ($asset['sector_name'] ?? 'Övrigt'),
            'currency'             => (string) $asset['currency'],
            'market_mic'           => $asset['market_mic'] !== null ? (string) $asset['market_mic'] : null,
            'country'              => $asset['country'] !== null ? (string) $asset['country'] : null,
            'price_symbol'         => $asset['price_symbol'] !== null ? (string) $asset['price_symbol'] : null,
            'status'               => (string) ($asset['status'] ?? 'ACTIVE'),
            'underlying_asset_id'  => $uId > 0 ? $uId : null,
            'exposure_direction'   => $expDir,
            'underlying_asset'     => $underlying,
            'linked_certificates'  => $linkedCertsByUnderlying[$rid] ?? [],
            'quantity'             => '0.000000',
            'cost_basis_sek'       => '0.00',
            'avg_cost_sek'         => '0.000000',
            'current_price_native' => $pricing['price_native'],
            'price_native'         => $pricing['price_native'],
            'current_price_sek'    => $pricing['price_sek'],
            'price_currency'       => $pricing['price_currency'] ?? (string) $asset['currency'],
            'fx_rate_to_sek'       => $pricing['fx_rate'] ?? '1.000000',
            'price_date'           => $pricing['price_date'],
            'price_source'         => $pricing['price_source'],
            'rsi_14'               => $dp['rsi_14'] ?? null,
            'change_1v_pct'        => $dp['change_1v_pct'] ?? null,
            'change_1m_pct'        => $dp['change_1m_pct'] ?? null,
            'market_value_sek'     => '0.00',
            'unrealized_pnl_sek'   => '0.00',
            'unrealized_pnl_pct'   => '0.00',
            'realized_pnl_sek'     => '0.00',
            'dividends_sek'        => '0.00',
            'fees_sek'             => '0.00',
            'taxes_sek'            => '0.00',
            'merged_child_count'   => count($childrenByRoot[$rid] ?? []),
            'merged_children'      => $childrenByRoot[$rid] ?? [],
            'account_ids'          => [],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     * @return array<int, list<array<string, mixed>>>
     */
    private function buildLinkedCertsMap(array $assets): array
    {
        $map = [];
        foreach ($assets as $cid => $a) {
            $uId = $a['underlying_asset_id'] !== null ? (int) $a['underlying_asset_id'] : 0;
            if ($uId <= 0) {
                continue;
            }
            $rawDir = strtoupper(trim((string) ($a['exposure_direction'] ?? '')));
            $dir = in_array($rawDir, ['LONG', 'INVERSE'], true)
                ? $rawDir
                : CorporateActionEngine::detectCertificateDirection((string) $a['name']);
            $map[$uId][] = [
                'id'                 => $cid,
                'name'               => (string) $a['name'],
                'ticker'             => $a['ticker'] !== null ? (string) $a['ticker'] : null,
                'status'             => (string) ($a['status'] ?? 'ACTIVE'),
                'exposure_direction' => $dir,
            ];
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $asset
     * @param array<int, array{close_price: string, currency: string, price_date: string, source: string}> $latestPrices
     * @param array<string, string> $latestFx
     * @param array<string, mixed>|null $snapRow
     * @return array{market_value_sek: string, price_native: ?string, price_sek: ?string, price_date: ?string, price_source: ?string, fx_rate: string, price_currency: string}
     */
    private function resolveMarketValuation(
        array $asset,
        string $qty,
        string $costBasisSek,
        array $latestPrices,
        array $latestFx,
        ?array $snapRow
    ): array {
        $status = strtoupper((string) ($asset['status'] ?? 'ACTIVE'));
        $assetCcy = strtoupper((string) ($asset['currency'] ?? 'SEK'));
        if ($status === 'DELISTED_FROZEN') {
            return [
                'market_value_sek' => '0.00',
                'price_native'     => null,
                'price_sek'        => null,
                'price_date'       => null,
                'price_source'     => 'DELISTED_FROZEN',
                'fx_rate'          => '1.000000',
                'price_currency'   => $assetCcy,
            ];
        }

        $globalId = $asset['global_asset_id'] !== null ? (int) $asset['global_asset_id'] : null;
        $isActive = $status !== 'INDIRECT_HOLDING' && DecimalMath::compare($qty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0;

        $dailyPrice = ($globalId !== null && isset($latestPrices[$globalId]) && DecimalMath::compare((string) $latestPrices[$globalId]['close_price'], '0', 6) > 0)
            ? $latestPrices[$globalId]
            : null;
        $snapDate = is_array($snapRow) ? (string) ($snapRow['snapshot_date'] ?? '') : '';

        // 1. Positiv marknadskurs i daily_prices om ingen position_snapshots finns eller datum >= snapshot_date
        if ($dailyPrice !== null && ($snapDate === '' || (string) $dailyPrice['price_date'] >= $snapDate)) {
            $pCcy = strtoupper((string) $dailyPrice['currency']);
            $fx = $pCcy === 'SEK' ? '1.000000' : ($latestFx[$pCcy] ?? ($latestFx[$assetCcy] ?? '1.000000'));
            $priceSek = DecimalMath::mul((string) $dailyPrice['close_price'], $fx, 2);
            $mkt = $isActive ? DecimalMath::mul(DecimalMath::mul($qty, (string) $dailyPrice['close_price'], 6), $fx, 2) : '0.00';

            return [
                'market_value_sek' => $mkt,
                'price_native'     => DecimalMath::round((string) $dailyPrice['close_price'], 2),
                'price_sek'        => $priceSek,
                'price_date'       => $dailyPrice['price_date'],
                'price_source'     => $dailyPrice['source'],
                'fx_rate'          => DecimalMath::normalize($fx, 6),
                'price_currency'   => $pCcy,
            ];
        }

        // 2. Senaste position_snapshots där marknadsvärde > 0 eller market_price_native > 0
        if (is_array($snapRow)) {
            $snapMkt = DecimalMath::normalize((string) ($snapRow['market_value_sek'] ?? '0'), 2);
            $snapQty = DecimalMath::normalize((string) ($snapRow['quantity'] ?? '0'), 6);
            $priceNative = DecimalMath::normalize((string) ($snapRow['market_price_native'] ?? '0'), 6);
            $fx = $assetCcy === 'SEK'
                ? '1.000000'
                : DecimalMath::normalize((string) ($snapRow['fx_rate'] ?? ($latestFx[$assetCcy] ?? '1.000000')), 6);
            if (DecimalMath::compare($fx, '0', 6) <= 0) {
                $fx = $assetCcy === 'SEK' ? '1.000000' : ($latestFx[$assetCcy] ?? '1.000000');
            }

            if (DecimalMath::compare($snapMkt, '0', 2) > 0) {
                $unitPriceSek = DecimalMath::compare($snapQty, '0', 6) > 0
                    ? DecimalMath::div($snapMkt, $snapQty, 6)
                    : '0.000000';
                $priceSek = DecimalMath::compare($unitPriceSek, '0', 6) > 0 ? DecimalMath::round($unitPriceSek, 2) : null;
                $mkt = '0.00';
                if ($isActive) {
                    $mkt = DecimalMath::compare($snapQty, $qty, 6) === 0
                        ? $snapMkt
                        : DecimalMath::mul($qty, $unitPriceSek, 2);
                }

                $resolvedNative = $priceSek;
                if ($assetCcy !== 'SEK') {
                    if (DecimalMath::compare($priceNative, '0', 6) > 0) {
                        $resolvedNative = DecimalMath::round($priceNative, 2);
                    } elseif ($priceSek !== null && DecimalMath::compare($fx, '0', 6) > 0) {
                        $resolvedNative = DecimalMath::div($unitPriceSek, $fx, 2);
                    }
                }

                return [
                    'market_value_sek' => $mkt,
                    'price_native'     => $resolvedNative,
                    'price_sek'        => $priceSek,
                    'price_date'       => $snapDate !== '' ? $snapDate : null,
                    'price_source'     => 'AVANZA_POSITION',
                    'fx_rate'          => DecimalMath::normalize($fx, 6),
                    'price_currency'   => $assetCcy,
                ];
            }

            if (DecimalMath::compare($priceNative, '0', 6) > 0) {
                $priceSek = DecimalMath::mul($priceNative, $fx, 2);
                $mkt = $isActive ? DecimalMath::mul(DecimalMath::mul($qty, $priceNative, 6), $fx, 2) : '0.00';
                return [
                    'market_value_sek' => $mkt,
                    'price_native'     => DecimalMath::round($priceNative, 2),
                    'price_sek'        => $priceSek,
                    'price_date'       => $snapDate !== '' ? $snapDate : null,
                    'price_source'     => 'AVANZA_SNAPSHOT',
                    'fx_rate'          => DecimalMath::normalize($fx, 6),
                    'price_currency'   => $assetCcy,
                ];
            }
        }

        // 3. Äldre positiv kurs i daily_prices om snapshot saknade värde
        if ($dailyPrice !== null) {
            $pCcy = strtoupper((string) $dailyPrice['currency']);
            $fx = $pCcy === 'SEK' ? '1.000000' : ($latestFx[$pCcy] ?? ($latestFx[$assetCcy] ?? '1.000000'));
            $priceSek = DecimalMath::mul((string) $dailyPrice['close_price'], $fx, 2);
            $mkt = $isActive ? DecimalMath::mul(DecimalMath::mul($qty, (string) $dailyPrice['close_price'], 6), $fx, 2) : '0.00';

            return [
                'market_value_sek' => $mkt,
                'price_native'     => DecimalMath::round((string) $dailyPrice['close_price'], 2),
                'price_sek'        => $priceSek,
                'price_date'       => $dailyPrice['price_date'],
                'price_source'     => $dailyPrice['source'],
                'fx_rate'          => DecimalMath::normalize($fx, 6),
                'price_currency'   => $pCcy,
            ];
        }

        // 4. Fallback till anskaffningsvärde (t.ex. liten fondrest utan kurs/marknadsvärde)
        $fallbackFx = $assetCcy === 'SEK' ? '1.000000' : ($latestFx[$assetCcy] ?? '1.000000');
        return [
            'market_value_sek' => $isActive ? $costBasisSek : '0.00',
            'price_native'     => null,
            'price_sek'        => null,
            'price_date'       => null,
            'price_source'     => null,
            'fx_rate'          => DecimalMath::normalize($fallbackFx, 6),
            'price_currency'   => $assetCcy,
        ];
    }

    /**
     * @param ?list<int> $explicitAccountIds
     * @return list<array<string, mixed>>
     */
    private function loadInvestmentAccounts(
        int $familyId,
        ?int $userId = null,
        string $pensionMode = 'exclude',
        ?array $explicitAccountIds = null
    ): array {
        $visibility = new AccountVisibilityService($this->pdo);
        $visibleIds = $visibility->getVisibleAccountIds($familyId, $userId, $pensionMode, false);
        if ($explicitAccountIds !== null) {
            $explicitSet = array_flip(array_map('intval', $explicitAccountIds));
            $visibleIds = array_values(array_filter($visibleIds, static fn (int $id): bool => isset($explicitSet[$id])));
        }
        if ($visibleIds === []) {
            return [];
        }

        $hasOwner = $visibility->hasOwnerColumn();
        $ownerSelect = $hasOwner
            ? ', a.owner_user_id, u.display_name AS owner_display_name, u.email AS owner_email'
            : ', NULL AS owner_user_id, NULL AS owner_display_name, NULL AS owner_email';
        $ownerJoin = $hasOwner ? 'LEFT JOIN users u ON u.id = a.owner_user_id' : '';
        $ph = implode(',', array_fill(0, count($visibleIds), '?'));

        $stmt = $this->pdo->prepare(
            "SELECT a.id, a.account_category, a.display_name, a.account_number_masked,
                    a.institution, a.opening_balance_sek, a.opening_balance_date{$ownerSelect}
             FROM accounts a
             {$ownerJoin}
             WHERE a.family_id = ? AND a.account_category IN ('INVESTMENT', 'PENSION') AND a.is_active = 1
               AND a.id IN ({$ph})
             ORDER BY a.display_name ASC"
        );
        $stmt->execute(array_merge([$familyId], $visibleIds));
        return $stmt->fetchAll();
    }

    /**
     * @return list<int>
     */
    private function loadAllPensionAccountIds(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM accounts WHERE family_id = :fid AND account_category = 'PENSION'"
        );
        $stmt->execute([':fid' => $familyId]);
        return array_map(static fn (array $r): int => (int) $r['id'], $stmt->fetchAll() ?: []);
    }

    /**
     * Hämtar senaste manuella/generella saldosnapshot per konto för fallback innan Avanza-import finns.
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadLatestAccountBalanceSnapshots(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT account_id, snapshot_date, balance_sek, source
             FROM account_balance_snapshots
             WHERE family_id = :fid
             ORDER BY snapshot_date DESC, id DESC'
        );
        $stmt->execute([':fid' => $familyId]);

        $map = [];
        foreach ($stmt->fetchAll() as $r) {
            $aid = (int) $r['account_id'];
            if (!isset($map[$aid])) {
                $map[$aid] = $r;
            }
        }
        return $map;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadFamilyAssets(int $familyId): array
    {
        $hasStatus = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status');
        $hasUnder = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'underlying_asset_id');
        $hasDir = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'exposure_direction');
        $hasSector = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'sector_id');
        $hasSectorsTable = $hasSector && CorporateActionEngine::hasTable($this->pdo, 'sectors');
        $hasMic = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'market_mic');
        $hasCountry = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'country');
        $hasPriceSym = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'price_symbol');

        $cols = 'fa.id, fa.global_asset_id, fa.parent_asset_id, fa.isin, fa.ticker, fa.name, fa.asset_type, fa.currency, fa.is_active';
        $cols .= $hasStatus ? ', fa.status' : ', NULL AS status';
        $cols .= $hasUnder ? ', fa.underlying_asset_id' : ', NULL AS underlying_asset_id';
        $cols .= $hasDir ? ', fa.exposure_direction' : ', NULL AS exposure_direction';
        $cols .= $hasSector ? ', fa.sector_id' : ', NULL AS sector_id';
        $cols .= $hasSectorsTable ? ", COALESCE(s.name, 'Övrigt') AS sector_name" : ", 'Övrigt' AS sector_name";
        $cols .= $hasMic ? ', fa.market_mic' : ', NULL AS market_mic';
        $cols .= $hasCountry ? ', fa.country' : ', NULL AS country';
        $cols .= $hasPriceSym ? ', fa.price_symbol' : ', NULL AS price_symbol';
        $join = $hasSectorsTable ? ' LEFT JOIN sectors s ON s.id = fa.sector_id' : '';

        $stmt = $this->pdo->prepare("SELECT {$cols} FROM family_assets fa{$join} WHERE fa.family_id = :fid ORDER BY fa.id ASC");
        $stmt->execute([':fid' => $familyId]);
        $map = [];
        foreach ($stmt->fetchAll() as $r) {
            if ($r['status'] === null || $r['status'] === '') {
                $r['status'] = ((int) ($r['is_active'] ?? 1)) === 1 ? 'ACTIVE' : 'EXITED';
            }
            $map[(int) $r['id']] = $r;
        }
        return $map;
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     * @return array<int, int>
     */
    private function buildRootMap(array $assets): array
    {
        $rootMap = [];
        foreach ($assets as $aid => $asset) {
            $cursor = $aid;
            $visited = [];
            while (isset($assets[$cursor]) && $assets[$cursor]['parent_asset_id'] !== null) {
                if (isset($visited[$cursor])) {
                    break;
                }
                $visited[$cursor] = true;
                $pid = (int) $assets[$cursor]['parent_asset_id'];
                if (!isset($assets[$pid])) {
                    break;
                }
                $cursor = $pid;
            }
            $rootMap[$aid] = $cursor;
        }
        return $rootMap;
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     * @param array<int, int> $rootMap
     * @return array<int, list<array<string, mixed>>>
     */
    private function buildChildrenMap(array $assets, array $rootMap): array
    {
        $children = [];
        foreach ($assets as $aid => $asset) {
            $rootId = $rootMap[$aid] ?? $aid;
            if ($rootId !== $aid) {
                $children[$rootId][] = [
                    'id'   => $aid,
                    'isin' => $asset['isin'] !== null ? (string) $asset['isin'] : null,
                    'name' => (string) $asset['name'],
                ];
            }
        }
        return $children;
    }

    /**
     * @return array<int, array{close_price: string, currency: string, price_date: string, source: string}>
     */
    private function loadLatestGlobalPrices(): array
    {
        $hasRsi = CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'rsi_14');
        $has1v = CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'change_1v_pct');
        $has1m = CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'change_1m_pct');

        $extraCols = ($hasRsi ? ', dp.rsi_14' : ', NULL AS rsi_14')
            . ($has1v ? ', dp.change_1v_pct' : ', NULL AS change_1v_pct')
            . ($has1m ? ', dp.change_1m_pct' : ', NULL AS change_1m_pct');

        $rows = $this->pdo->query(
            "SELECT dp.global_asset_id, dp.close_price, dp.currency, dp.price_date, dp.source{$extraCols}
             FROM daily_prices dp
             INNER JOIN (
                 SELECT global_asset_id, MAX(price_date) AS max_date
                 FROM daily_prices
                 WHERE (close_price + 0) > 0
                 GROUP BY global_asset_id
             ) latest ON latest.global_asset_id = dp.global_asset_id AND latest.max_date = dp.price_date
             WHERE (dp.close_price + 0) > 0
             ORDER BY dp.id DESC"
        )->fetchAll();

        $map = [];
        foreach ($rows as $r) {
            $gid = (int) $r['global_asset_id'];
            $price = DecimalMath::normalize((string) $r['close_price'], 6);
            if (!isset($map[$gid]) && DecimalMath::compare($price, '0', 6) > 0) {
                $map[$gid] = [
                    'close_price'   => $price,
                    'currency'      => (string) $r['currency'],
                    'price_date'    => (string) $r['price_date'],
                    'source'        => (string) $r['source'],
                    'rsi_14'        => $r['rsi_14'] !== null ? DecimalMath::normalize((string) $r['rsi_14'], 2) : null,
                    'change_1v_pct' => $r['change_1v_pct'] !== null ? DecimalMath::normalize((string) $r['change_1v_pct'], 2) : null,
                    'change_1m_pct' => $r['change_1m_pct'] !== null ? DecimalMath::normalize((string) $r['change_1m_pct'], 2) : null,
                ];
            }
        }
        return $map;
    }

    /**
     * Hämtar senaste positiva kurs per globalt värdepapper t.o.m. angivet datum (0 N+1, 1 :param).
     *
     * @return array<int, array{close_price: string, currency: string, price_date: string}>
     */
    private function loadGlobalPricesAsOf(string $asOfDate): array
    {
        if (!CorporateActionEngine::hasTable($this->pdo, 'daily_prices')) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT dp.global_asset_id, dp.close_price, dp.currency, dp.price_date
             FROM daily_prices dp
             INNER JOIN (
                 SELECT global_asset_id, MAX(price_date) AS max_date
                 FROM daily_prices
                 WHERE (close_price + 0) > 0
                   AND price_date <= :as_of
                 GROUP BY global_asset_id
             ) latest ON latest.global_asset_id = dp.global_asset_id AND latest.max_date = dp.price_date
             WHERE (dp.close_price + 0) > 0
             ORDER BY dp.id DESC"
        );
        $stmt->execute([':as_of' => $asOfDate]);
        $map = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $gid = (int) $r['global_asset_id'];
            $price = DecimalMath::normalize((string) $r['close_price'], 6);
            if (!isset($map[$gid]) && DecimalMath::compare($price, '0', 6) > 0) {
                $map[$gid] = [
                    'close_price' => $price,
                    'currency'    => strtoupper((string) ($r['currency'] ?? 'SEK')),
                    'price_date'  => (string) $r['price_date'],
                ];
            }
        }
        return $map;
    }

    /**
     * Hämtar senaste FX-kurser mot SEK t.o.m. angivet datum (1 :param).
     *
     * @return array<string, string>
     */
    private function loadFxRatesAsOf(string $asOfDate): array
    {
        if (!CorporateActionEngine::hasTable($this->pdo, 'fx_rates')) {
            return ['SEK' => '1.000000'];
        }
        $stmt = $this->pdo->prepare(
            "SELECT fr.base_currency, fr.rate
             FROM fx_rates fr
             INNER JOIN (
                 SELECT base_currency, MAX(rate_date) AS max_date
                 FROM fx_rates
                 WHERE quote_currency = 'SEK'
                   AND rate_date <= :as_of
                 GROUP BY base_currency
             ) latest ON latest.base_currency = fr.base_currency AND latest.max_date = fr.rate_date
             WHERE fr.quote_currency = 'SEK'"
        );
        $stmt->execute([':as_of' => $asOfDate]);
        $map = ['SEK' => '1.000000'];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $map[strtoupper((string) $r['base_currency'])] = DecimalMath::normalize((string) $r['rate'], 6);
        }
        return $map;
    }

    /**
     * Bygger Okalen-kompatibel portföljallokering (topp 7 + Övriga innehav + valfri Kassa & Likviditet).
     *
     * @param array<int, array<string, mixed>> $rootAgg
     * @return array<string, mixed>
     */
    private function buildAllocationBreakdown(array $rootAgg, string $totalMarketSek, string $totalCashSek): array
    {
        $activeSlices = [];
        foreach ($rootAgg as $h) {
            if (($h['status'] ?? '') !== 'ACTIVE') {
                continue;
            }
            $val = DecimalMath::normalize((string) ($h['market_value_sek'] ?? '0.00'), 2);
            if (DecimalMath::compare($val, '0', 2) <= 0) {
                continue;
            }
            $ticker = trim((string) ($h['ticker'] ?? ''));
            $name = trim((string) ($h['name'] ?? ''));
            $activeSlices[] = [
                'family_asset_id' => (int) $h['id'],
                'label'           => $name,
                'ticker'          => $ticker !== '' ? $ticker : mb_substr($name, 0, 10, 'UTF-8'),
                'value_sek'       => $val,
                'is_cash'         => false,
            ];
        }

        usort($activeSlices, static function (array $a, array $b): int {
            $cmp = DecimalMath::compare((string) $b['value_sek'], (string) $a['value_sek'], 2);
            return $cmp !== 0 ? $cmp : strcasecmp((string) $a['label'], (string) $b['label']);
        });

        $grouped = $activeSlices;
        if (count($activeSlices) > 8) {
            $grouped = array_slice($activeSlices, 0, 7);
            $tailSum = '0.00';
            foreach (array_slice($activeSlices, 7) as $tItem) {
                $tailSum = DecimalMath::add($tailSum, (string) $tItem['value_sek'], 2);
            }
            if (DecimalMath::compare($tailSum, '0', 2) > 0) {
                $grouped[] = [
                    'family_asset_id' => null,
                    'label'           => 'Övriga innehav',
                    'ticker'          => 'Övriga',
                    'value_sek'       => $tailSum,
                    'is_cash'         => false,
                ];
            }
        }

        $portSum = DecimalMath::normalize($totalMarketSek, 2);
        $positiveCash = DecimalMath::compare($totalCashSek, '0', 2) > 0
            ? DecimalMath::normalize($totalCashSek, 2)
            : '0.00';
        $totalWithCash = DecimalMath::add($portSum, $positiveCash, 2);

        $holdingsOnly = [];
        foreach ($grouped as $sl) {
            $pct = DecimalMath::percent((string) $sl['value_sek'], $portSum, 1) ?? '0.0';
            $holdingsOnly[] = [
                'family_asset_id' => $sl['family_asset_id'],
                'label'           => $sl['label'],
                'ticker'          => $sl['ticker'],
                'value_sek'       => $sl['value_sek'],
                'weight_pct'      => $pct,
                'is_cash'         => false,
            ];
        }

        $withCash = [];
        foreach ($grouped as $sl) {
            $pct = DecimalMath::percent((string) $sl['value_sek'], $totalWithCash, 1) ?? '0.0';
            $withCash[] = [
                'family_asset_id' => $sl['family_asset_id'],
                'label'           => $sl['label'],
                'ticker'          => $sl['ticker'],
                'value_sek'       => $sl['value_sek'],
                'weight_pct'      => $pct,
                'is_cash'         => false,
            ];
        }
        if (DecimalMath::compare($positiveCash, '0', 2) > 0) {
            $cashPct = DecimalMath::percent($positiveCash, $totalWithCash, 1) ?? '0.0';
            $withCash[] = [
                'family_asset_id' => null,
                'label'           => 'Kassa & Likviditet',
                'ticker'          => 'Kassa',
                'value_sek'       => $positiveCash,
                'weight_pct'      => $cashPct,
                'is_cash'         => true,
            ];
        }

        return [
            'total_portfolio_value_sek' => $totalWithCash,
            'portfolio_value_sek'       => $portSum,
            'cash_total_sek'            => $positiveCash,
            'with_cash'                 => $withCash,
            'holdings_only'             => $holdingsOnly,
        ];
    }

    /**
     * Bygger sammanfattning av totalt värdeskapande (5 komponenter, deterministisk bcmath-summa).
     *
     * @return array<string, mixed>
     */
    private function buildValueCreationSummary(
        string $realizedSek,
        string $unrealizedSek,
        string $dividendsSek,
        string $interestSek,
        string $otherSek,
        string $taxCostsSek
    ): array {
        $realized = DecimalMath::normalize($realizedSek, 2);
        $unrealized = DecimalMath::normalize($unrealizedSek, 2);
        $dividends = DecimalMath::normalize($dividendsSek, 2);
        $interestOther = DecimalMath::add($interestSek, $otherSek, 2);
        $taxCosts = DecimalMath::normalize($taxCostsSek, 2);

        $total = DecimalMath::add($realized, $unrealized, 2);
        $total = DecimalMath::add($total, $dividends, 2);
        $total = DecimalMath::add($total, $interestOther, 2);
        $total = DecimalMath::add($total, $taxCosts, 2);

        return [
            'items' => [
                [
                    'key'         => 'realized',
                    'label'       => 'Realiserat resultat',
                    'short_label' => 'Realiserat',
                    'value_sek'   => $realized,
                ],
                [
                    'key'         => 'unrealized',
                    'label'       => 'Orealiserat resultat',
                    'short_label' => 'Orealiserat',
                    'value_sek'   => $unrealized,
                ],
                [
                    'key'         => 'dividends',
                    'label'       => 'Utdelning',
                    'short_label' => 'Utdelning',
                    'value_sek'   => $dividends,
                ],
                [
                    'key'         => 'interest_other',
                    'label'       => 'Ränta & Övrigt',
                    'short_label' => 'Ränta & Övrigt',
                    'value_sek'   => $interestOther,
                ],
                [
                    'key'         => 'tax_costs',
                    'label'       => 'Skatt & Kostnader',
                    'short_label' => 'Skatt & Kostn.',
                    'value_sek'   => $taxCosts,
                ],
            ],
            'realized_sek'       => $realized,
            'unrealized_sek'     => $unrealized,
            'dividends_sek'      => $dividends,
            'interest_other_sek' => $interestOther,
            'tax_costs_sek'      => $taxCosts,
            'total_sek'          => $total,
        ];
    }

    /**
     * Aggregerar årsvis värdeskapande från CorporateActionEngine över synliga konton i aktuellt filter.
     *
     * @param array<int, array<string, array<string, string>>> $yearlyByAccount
     * @param list<int> $visibleAccountIds
     * @return array<string, mixed>
     */
    private function buildValueCreationByYear(
        array $yearlyByAccount,
        array $visibleAccountIds,
        ?int $scopedAccountId,
        string $totalUnrealizedSek,
        string $effectiveValueDate
    ): array {
        $yearMap = [];
        $ensureYear = static function (string $yr) use (&$yearMap): void {
            if (!isset($yearMap[$yr])) {
                $yearMap[$yr] = [
                    'realized'       => '0.00',
                    'unrealized'     => '0.00',
                    'dividends'      => '0.00',
                    'interest_other' => '0.00',
                    'tax_costs'      => '0.00',
                ];
            }
        };

        foreach ($visibleAccountIds as $aid) {
            if ($scopedAccountId !== null && $scopedAccountId > 0 && $aid !== $scopedAccountId) {
                continue;
            }
            $accYears = $yearlyByAccount[$aid] ?? [];
            if (!is_array($accYears)) {
                continue;
            }
            foreach ($accYears as $yr => $vals) {
                $yrStr = (string) $yr;
                if (preg_match('/^\d{4}$/', $yrStr) !== 1) {
                    continue;
                }
                $ensureYear($yrStr);
                $yearMap[$yrStr]['realized'] = DecimalMath::add($yearMap[$yrStr]['realized'], (string) ($vals['realized'] ?? '0.00'), 2);
                $yearMap[$yrStr]['dividends'] = DecimalMath::add($yearMap[$yrStr]['dividends'], (string) ($vals['dividends'] ?? '0.00'), 2);
                $yearMap[$yrStr]['interest_other'] = DecimalMath::add($yearMap[$yrStr]['interest_other'], (string) ($vals['interest_other'] ?? '0.00'), 2);
                $yearMap[$yrStr]['tax_costs'] = DecimalMath::add($yearMap[$yrStr]['tax_costs'], (string) ($vals['tax_costs'] ?? '0.00'), 2);
            }
        }

        $valYear = substr($effectiveValueDate, 0, 4);
        if (preg_match('/^\d{4}$/', $valYear) !== 1) {
            $valYear = date('Y');
        }
        $unrealizedNorm = DecimalMath::normalize($totalUnrealizedSek, 2);
        if ($yearMap !== [] || DecimalMath::compare($unrealizedNorm, '0', 2) !== 0) {
            $ensureYear($valYear);
            $yearMap[$valYear]['unrealized'] = $unrealizedNorm;
        }

        ksort($yearMap, SORT_STRING);

        $years = [];
        $realizedArr = [];
        $unrealizedArr = [];
        $dividendsArr = [];
        $interestOtherArr = [];
        $taxCostsArr = [];
        $sumReal = '0.00';
        $sumUnreal = '0.00';
        $sumDiv = '0.00';
        $sumIntOther = '0.00';
        $sumTax = '0.00';

        foreach ($yearMap as $yr => $vals) {
            $years[] = (string) $yr;
            $realizedArr[] = (float) $vals['realized'];
            $unrealizedArr[] = (float) $vals['unrealized'];
            $dividendsArr[] = (float) $vals['dividends'];
            $interestOtherArr[] = (float) $vals['interest_other'];
            $taxCostsArr[] = (float) $vals['tax_costs'];
            $sumReal = DecimalMath::add($sumReal, $vals['realized'], 2);
            $sumUnreal = DecimalMath::add($sumUnreal, $vals['unrealized'], 2);
            $sumDiv = DecimalMath::add($sumDiv, $vals['dividends'], 2);
            $sumIntOther = DecimalMath::add($sumIntOther, $vals['interest_other'], 2);
            $sumTax = DecimalMath::add($sumTax, $vals['tax_costs'], 2);
        }

        return [
            'years'          => $years,
            'realized'       => $realizedArr,
            'unrealized'     => $unrealizedArr,
            'dividends'      => $dividendsArr,
            'interest_other' => $interestOtherArr,
            'tax_costs'      => $taxCostsArr,
            'totals'         => [
                'realized_sek'       => $sumReal,
                'unrealized_sek'     => $sumUnreal,
                'dividends_sek'      => $sumDiv,
                'interest_other_sek' => $sumIntOther,
                'tax_costs_sek'      => $sumTax,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function loadLatestFxRates(): array
    {
        $rows = $this->pdo->query(
            "SELECT fr.base_currency, fr.rate
             FROM fx_rates fr
             INNER JOIN (
                 SELECT base_currency, MAX(rate_date) AS max_date
                 FROM fx_rates
                 WHERE quote_currency = 'SEK'
                 GROUP BY base_currency
             ) latest ON latest.base_currency = fr.base_currency AND latest.max_date = fr.rate_date
             WHERE fr.quote_currency = 'SEK'"
        )->fetchAll();

        $map = ['SEK' => '1.000000'];
        foreach ($rows as $r) {
            $map[strtoupper((string) $r['base_currency'])] = DecimalMath::normalize((string) $r['rate'], 6);
        }
        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadLatestPositionSnapshots(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ps.account_id, ps.family_asset_id, ps.snapshot_date, ps.quantity,
                    ps.avg_cost_sek, ps.market_price_native, ps.fx_rate, ps.market_value_sek
             FROM position_snapshots ps
             WHERE ps.family_id = :fid
               AND ps.snapshot_date = (
                   SELECT MAX(ps2.snapshot_date)
                   FROM position_snapshots ps2
                   WHERE ps2.family_id = ps.family_id AND ps2.account_id = ps.account_id
               )'
        );
        $stmt->execute([':fid' => $familyId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, string>
     */
    private function loadLastActivityDates(int $familyId): array
    {
        $map = [];
        $txStmt = $this->pdo->prepare(
            'SELECT account_id, MAX(transaction_date) AS max_dt
             FROM investment_transactions
             WHERE family_id = :fid
             GROUP BY account_id'
        );
        $txStmt->execute([':fid' => $familyId]);
        foreach ($txStmt->fetchAll() as $r) {
            if (!empty($r['max_dt'])) {
                $map[(int) $r['account_id']] = (string) $r['max_dt'];
            }
        }

        $snapStmt = $this->pdo->prepare(
            'SELECT account_id, MAX(snapshot_date) AS max_dt
             FROM position_snapshots
             WHERE family_id = :fid
             GROUP BY account_id'
        );
        $snapStmt->execute([':fid' => $familyId]);
        foreach ($snapStmt->fetchAll() as $r) {
            $aid = (int) $r['account_id'];
            $dt = (string) ($r['max_dt'] ?? '');
            if ($dt !== '' && (!isset($map[$aid]) || $dt > $map[$aid])) {
                $map[$aid] = $dt;
            }
        }

        return $map;
    }

    /**
     * Beräknar kassaflödesjusterad periodutveckling per konto på totalt kontovärde (värdepapper + likvid)
     * mellan periodens första och sista tillgängliga snapshot (DecimalMath).
     * För konton med transaktionshistorik summeras nettokassaflödet deterministiskt från
     * investment_transactions i halvt öppet intervall (t0, t1], aldrig från snapshot.net_deposits_sek.
     * Procenttalet speglar kontots kedjelänkade twr_index så kortet och grafen alltid stämmer överens
     * även när alla innehav sålts till likvid.
     *
     * @param list<int> $accountIds
     * @param array<int, array<string, string>> $cashTimelineByAccount
     * @param array<int, array<string, string>> $extCfTimelineByAccount
     * @param array<int, array<string, string>> $intCfTimelineByAccount
     * @param array<int, array<string, list<array<string, mixed>>>> $secTransferEventsByAccount
     * @param array<int, array<string, mixed>> $assets
     * @return array<int, array{period_return_sek: string, period_return_pct: string, period_label: string, period_has_history: bool}>
     */
    private function computeAccountPeriodReturns(
        int $familyId,
        array $accountIds,
        ?string $fromDate,
        ?string $toDate,
        string $periodLabel,
        array $cashTimelineByAccount = [],
        array $extCfTimelineByAccount = [],
        array $intCfTimelineByAccount = [],
        array $secTransferEventsByAccount = [],
        array $assets = []
    ): array {
        $out = [];
        foreach ($accountIds as $aid) {
            $out[(int) $aid] = [
                'period_return_sek'  => '0.00',
                'period_return_pct'  => '0.00',
                'period_label'       => $periodLabel,
                'period_has_history' => false,
            ];
        }

        if ($accountIds === [] || !CorporateActionEngine::hasTable($this->pdo, 'investment_performance_snapshots')) {
            return $out;
        }

        $ids = array_values(array_unique(array_map('intval', $accountIds)));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $where = ["family_id = ?", "account_id IN ({$ph})"];
        $params = array_merge([$familyId], $ids);

        if ($fromDate !== null) {
            $where[] = 'snapshot_date >= ?';
            $params[] = $fromDate;
        }
        if ($toDate !== null) {
            $where[] = 'snapshot_date <= ?';
            $params[] = $toDate;
        }

        $sql = 'SELECT account_id, snapshot_date, total_market_value_sek, total_cost_basis_sek,
                       net_deposits_sek, realized_pnl_sek, unrealized_pnl_sek,
                       dividends_sek, fees_sek, taxes_sek, twr_index
                FROM investment_performance_snapshots
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY account_id ASC, snapshot_date ASC, id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $byAccount = [];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $byAccount[(int) $row['account_id']][] = $row;
        }

        // Om ett konto har färre än 2 punkter i intervallet eller saknar punkt exakt på fromDate (t.ex. helg),
        // försök hitta närmaste föregående snapshot före fromDate som baspunkt t0 (i linje med resolveComparisonSnapshot)
        if ($fromDate !== null) {
            $priorStmt = $this->pdo->prepare(
                'SELECT account_id, snapshot_date, total_market_value_sek, total_cost_basis_sek,
                        net_deposits_sek, realized_pnl_sek, unrealized_pnl_sek,
                        dividends_sek, fees_sek, taxes_sek, twr_index
                 FROM investment_performance_snapshots
                 WHERE family_id = :fid AND account_id = :aid AND snapshot_date < :dfrom
                 ORDER BY snapshot_date DESC, id DESC
                 LIMIT 1'
            );
            foreach ($ids as $aid) {
                $rows = $byAccount[$aid] ?? [];
                if (count($rows) >= 1 && (count($rows) < 2 || (string) ($rows[0]['snapshot_date'] ?? '') > $fromDate)) {
                    $priorStmt->execute([':fid' => $familyId, ':aid' => $aid, ':dfrom' => $fromDate]);
                    $prior = $priorStmt->fetch();
                    if (is_array($prior)) {
                        array_unshift($byAccount[$aid], $prior);
                    }
                }
            }
        }

        // Förberäkna deterministiska nettokassaflöden för alla konton med transaktionshistorik i (dt0, dt1]
        $txWindows = [];
        foreach ($ids as $aid) {
            $rows = $byAccount[$aid] ?? [];
            if (count($rows) < 2) {
                continue;
            }
            $hasTxHistory = !empty($cashTimelineByAccount[$aid])
                || !empty($extCfTimelineByAccount[$aid])
                || !empty($intCfTimelineByAccount[$aid])
                || !empty($secTransferEventsByAccount[$aid]);
            if ($hasTxHistory) {
                $txWindows[$aid] = [
                    'from' => (string) ($rows[0]['snapshot_date'] ?? ''),
                    'to'   => (string) ($rows[count($rows) - 1]['snapshot_date'] ?? ''),
                ];
            }
        }
        $txCashFlowsByAcc = $txWindows !== []
            ? $this->sumNetCashFlowsInWindows(
                $txWindows,
                $extCfTimelineByAccount,
                $intCfTimelineByAccount,
                $secTransferEventsByAccount,
                $assets
            )
            : [];

        foreach ($ids as $aid) {
            $rows = $byAccount[$aid] ?? [];
            if (count($rows) < 2) {
                continue;
            }

            $s0 = $rows[0];
            $s1 = $rows[count($rows) - 1];

            $m0 = DecimalMath::normalize((string) ($s0['total_market_value_sek'] ?? '0'), 2);
            $m1 = DecimalMath::normalize((string) ($s1['total_market_value_sek'] ?? '0'), 2);
            $c0 = DecimalMath::normalize((string) ($s0['total_cost_basis_sek'] ?? '0'), 2);
            $c1 = DecimalMath::normalize((string) ($s1['total_cost_basis_sek'] ?? '0'), 2);
            $d0 = DecimalMath::normalize((string) ($s0['net_deposits_sek'] ?? '0'), 2);
            $d1 = DecimalMath::normalize((string) ($s1['net_deposits_sek'] ?? '0'), 2);
            $u0 = DecimalMath::normalize((string) ($s0['unrealized_pnl_sek'] ?? '0'), 2);
            $u1 = DecimalMath::normalize((string) ($s1['unrealized_pnl_sek'] ?? '0'), 2);
            $r0 = DecimalMath::normalize((string) ($s0['realized_pnl_sek'] ?? '0'), 2);
            $r1 = DecimalMath::normalize((string) ($s1['realized_pnl_sek'] ?? '0'), 2);
            $div0 = DecimalMath::normalize((string) ($s0['dividends_sek'] ?? '0'), 2);
            $div1 = DecimalMath::normalize((string) ($s1['dividends_sek'] ?? '0'), 2);
            $f0 = DecimalMath::normalize((string) ($s0['fees_sek'] ?? '0'), 2);
            $f1 = DecimalMath::normalize((string) ($s1['fees_sek'] ?? '0'), 2);
            $t0 = DecimalMath::normalize((string) ($s0['taxes_sek'] ?? '0'), 2);
            $t1 = DecimalMath::normalize((string) ($s1['taxes_sek'] ?? '0'), 2);

            $dt0 = (string) ($s0['snapshot_date'] ?? '');
            $dt1 = (string) ($s1['snapshot_date'] ?? '');
            $cashTimeline = $cashTimelineByAccount[$aid] ?? [];
            $hasCashHistory = $cashTimeline !== [];
            $hasTxHistory = isset($txWindows[$aid]);

            $deltaDep = $hasTxHistory
                ? ($txCashFlowsByAcc[$aid] ?? '0.00')
                : DecimalMath::sub($d1, $d0, 2);
            $posDep = DecimalMath::compare($deltaDep, '0', 2) > 0 ? $deltaDep : '0.00';

            $cash0 = '0.00';
            $cash1 = '0.00';
            if ($hasCashHistory || $hasTxHistory) {
                $cash0 = $this->resolveCashOnTimeline($cashTimeline, $dt0);
                $cash1 = $this->resolveCashOnTimeline($cashTimeline, $dt1);
                $v0 = DecimalMath::add($m0, $cash0, 2);
                $v1 = DecimalMath::add($m1, $cash1, 2);
                // Totalt kontovärde (värdepapper + likvid) justerat för transaktionsbaserat nettokassaflöde i (t0, t1]
                $deltaReturn = DecimalMath::sub(DecimalMath::sub($v1, $v0, 2), $deltaDep, 2);
            } elseif (DecimalMath::compare($c0, '0', 2) > 0 || DecimalMath::compare($c1, '0', 2) > 0) {
                // Fallback för syntetiska snapshots utan transaktionskassa: totalavkastning ur snapshot-kolumner
                $deltaReturn = DecimalMath::sub($u1, $u0, 2);
                $deltaReturn = DecimalMath::add($deltaReturn, DecimalMath::sub($r1, $r0, 2), 2);
                $deltaReturn = DecimalMath::add($deltaReturn, DecimalMath::sub($div1, $div0, 2), 2);
                $deltaReturn = DecimalMath::sub($deltaReturn, DecimalMath::sub($f1, $f0, 2), 2);
                $deltaReturn = DecimalMath::sub($deltaReturn, DecimalMath::sub($t1, $t0, 2), 2);
            } else {
                $deltaReturn = DecimalMath::sub(DecimalMath::sub($m1, $m0, 2), $deltaDep, 2);
            }

            // Primärt: använd exakt samma kedjelänkade TWR-% som grafen
            $twr0 = ($s0['twr_index'] !== null && $s0['twr_index'] !== '')
                ? DecimalMath::normalize((string) $s0['twr_index'], 6)
                : '0.000000';
            $twr1 = ($s1['twr_index'] !== null && $s1['twr_index'] !== '')
                ? DecimalMath::normalize((string) $s1['twr_index'], 6)
                : '0.000000';

            if (DecimalMath::compare($twr0, '0', 6) > 0 && DecimalMath::compare($twr1, '0', 6) > 0) {
                $ratio = DecimalMath::div($twr1, $twr0, 8);
                $pct = DecimalMath::mul(DecimalMath::sub($ratio, '1.00000000', 8), '100', 2);
            } else {
                $posCash0 = DecimalMath::compare($cash0, '0', 2) > 0 ? $cash0 : '0.00';
                $v0Start = DecimalMath::add($m0, $posCash0, 2);
                $deltaCost = DecimalMath::sub($c1, $c0, 2);
                $posCost = DecimalMath::compare($deltaCost, '0', 2) > 0 ? $deltaCost : '0.00';
                $capitalIn = ($hasCashHistory || $hasTxHistory) ? $posDep : (DecimalMath::compare($posCost, '0', 2) > 0 ? $posCost : $posDep);

                if (DecimalMath::compare($v0Start, '0', 2) > 0) {
                    $halfIn = DecimalMath::div($capitalIn, '2', 2);
                    $baseCap = DecimalMath::add($v0Start, $halfIn, 2);
                } elseif (DecimalMath::compare($capitalIn, '0', 2) > 0) {
                    $baseCap = $capitalIn;
                } else {
                    $baseCap = '0.00';
                }

                $pct = DecimalMath::compare($baseCap, '0', 2) > 0
                    ? (DecimalMath::percent($deltaReturn, $baseCap, 2) ?? '0.00')
                    : '0.00';
            }

            $out[$aid] = [
                'period_return_sek'  => $deltaReturn,
                'period_return_pct'  => $pct,
                'period_label'       => $periodLabel,
                'period_has_history' => true,
            ];
        }

        return $out;
    }

    /**
     * Summerar externa insättningar/uttag, interna överföringar och värdepappersflyttar
     * per konto i strikt halvt öppet datumintervall (from, to] med DecimalMath (bcmath).
     *
     * @param array<int, array{from: string, to: ?string}> $windowByAccount
     * @param array<int, array<string, string>> $extCfTimelineByAccount
     * @param array<int, array<string, string>> $intCfTimelineByAccount
     * @param array<int, array<string, list<array<string, mixed>>>> $secTransferEventsByAccount
     * @param array<int, array<string, mixed>> $assets
     * @return array<int, string>
     */
    private function sumNetCashFlowsInWindows(
        array $windowByAccount,
        array $extCfTimelineByAccount,
        array $intCfTimelineByAccount,
        array $secTransferEventsByAccount,
        array $assets
    ): array {
        $result = [];
        $neededGlobalIds = [];
        $hasSecTransfers = false;
        $maxSecDate = '';

        foreach ($windowByAccount as $aid => $win) {
            $from = (string) $win['from'];
            $to = $win['to'];
            $sum = '0.00';

            foreach ($extCfTimelineByAccount[$aid] ?? [] as $fDt => $fAmt) {
                $dtStr = (string) $fDt;
                if ($dtStr > $from && ($to === null || $dtStr <= $to)) {
                    $sum = DecimalMath::add($sum, (string) $fAmt, 2);
                }
            }
            foreach ($intCfTimelineByAccount[$aid] ?? [] as $fDt => $fAmt) {
                $dtStr = (string) $fDt;
                if ($dtStr > $from && ($to === null || $dtStr <= $to)) {
                    $sum = DecimalMath::add($sum, (string) $fAmt, 2);
                }
            }
            foreach ($secTransferEventsByAccount[$aid] ?? [] as $fDt => $evList) {
                $dtStr = (string) $fDt;
                if ($dtStr > $from && ($to === null || $dtStr <= $to)) {
                    $hasSecTransfers = true;
                    if ($dtStr > $maxSecDate) {
                        $maxSecDate = $dtStr;
                    }
                    foreach ($evList as $ev) {
                        $rid = (int) ($ev['root_asset_id'] ?? 0);
                        $gid = isset($assets[$rid]['global_asset_id']) && $assets[$rid]['global_asset_id'] !== null
                            ? (int) $assets[$rid]['global_asset_id']
                            : 0;
                        if ($gid > 0) {
                            $neededGlobalIds[$gid] = $gid;
                        }
                    }
                }
            }

            $result[(int) $aid] = $sum;
        }

        if ($hasSecTransfers) {
            $tfPrices = $neededGlobalIds !== [] ? $this->loadPriceHistoryForGlobals(array_values($neededGlobalIds), $maxSecDate) : [];
            $tfFx = $neededGlobalIds !== [] ? $this->loadFxHistoryUpTo($maxSecDate) : [];

            foreach ($windowByAccount as $aid => $win) {
                $from = (string) $win['from'];
                $to = $win['to'];
                foreach ($secTransferEventsByAccount[$aid] ?? [] as $fDt => $evList) {
                    $dtStr = (string) $fDt;
                    if ($dtStr > $from && ($to === null || $dtStr <= $to)) {
                        $evVal = $this->resolveSecTransferEventsValue($evList, $dtStr, $assets, $tfPrices, $tfFx);
                        $result[(int) $aid] = DecimalMath::add($result[(int) $aid], $evVal, 2);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Värderar värdepappersflytt-händelser på datum $dt enligt samma prioritetshierarki som TWR-serien:
     * manual_cost_basis_sek -> in_kind_value_sek -> daily_prices * fx -> tx_price_native * fx -> cost_delta.
     *
     * @param list<array<string, mixed>> $events
     * @param array<int, array<string, mixed>> $assets
     * @param array<int, list<array{price_date: string, close_price: string, currency: string}>> $tfPrices
     * @param array<string, list<array{rate_date: string, rate: string}>> $tfFx
     */
    private function resolveSecTransferEventsValue(
        array $events,
        string $dt,
        array $assets,
        array $tfPrices,
        array $tfFx
    ): string {
        $sum = '0.00';
        foreach ($events as $ev) {
            $rid = (int) ($ev['root_asset_id'] ?? 0);
            $asset = $assets[$rid] ?? null;
            $status = strtoupper((string) ($asset['status'] ?? 'ACTIVE'));
            if ($status === 'DELISTED_FROZEN' || $status === 'INDIRECT_HOLDING') {
                continue;
            }
            if (array_key_exists('manual_cost_basis_sek', $ev) && $ev['manual_cost_basis_sek'] !== null) {
                $sum = DecimalMath::add($sum, (string) $ev['manual_cost_basis_sek'], 2);
                continue;
            }
            if (!empty($ev['is_in_kind_deposit']) && isset($ev['in_kind_value_sek']) && $ev['in_kind_value_sek'] !== null) {
                $sum = DecimalMath::add($sum, (string) $ev['in_kind_value_sek'], 2);
                continue;
            }
            $qtyDelta = (string) ($ev['qty_delta'] ?? '0.000000');
            $gid = isset($asset['global_asset_id']) && $asset['global_asset_id'] !== null ? (int) $asset['global_asset_id'] : 0;
            $assetCcy = strtoupper(trim((string) ($asset['currency'] ?? 'SEK'))) ?: 'SEK';
            $txFx = (string) ($ev['tx_fx_rate'] ?? '1.000000');
            $txPx = (string) ($ev['tx_price_native'] ?? '0.000000');
            $unitSek = null;

            if ($gid > 0 && isset($tfPrices[$gid])) {
                $bestPx = null;
                foreach ($tfPrices[$gid] as $pr) {
                    if ($pr['price_date'] <= $dt) {
                        $bestPx = $pr;
                    } else {
                        break;
                    }
                }
                if ($bestPx === null) {
                    $bestPx = $tfPrices[$gid][0];
                }
                $pCcy = strtoupper(trim((string) $bestPx['currency'])) ?: $assetCcy;
                $fx = '1.000000';
                if ($pCcy !== 'SEK') {
                    if (isset($tfFx[$pCcy])) {
                        $bestFx = null;
                        foreach ($tfFx[$pCcy] as $fxRow) {
                            if ($fxRow['rate_date'] <= $dt) {
                                $bestFx = $fxRow['rate'];
                            } else {
                                break;
                            }
                        }
                        $fx = $bestFx ?? $tfFx[$pCcy][0]['rate'];
                    } elseif (DecimalMath::compare($txFx, '0', 6) > 0 && DecimalMath::compare($txFx, '1.000000', 6) !== 0) {
                        $fx = $txFx;
                    }
                }
                $unitSek = DecimalMath::mul($bestPx['close_price'], $fx, 6);
            } elseif (DecimalMath::compare($txPx, '0', 6) > 0) {
                $fx = ($assetCcy === 'SEK' || DecimalMath::compare($txFx, '0', 6) <= 0) ? '1.000000' : $txFx;
                $unitSek = DecimalMath::mul($txPx, $fx, 6);
            }

            if ($unitSek !== null) {
                $sum = DecimalMath::add($sum, DecimalMath::mul($qtyDelta, $unitSek, 2), 2);
            } else {
                $sum = DecimalMath::add($sum, (string) ($ev['cost_delta'] ?? '0.00'), 2);
            }
        }
        return $sum;
    }

    /**
     * @param array<string, string> $timeline
     */
    private function resolveCashOnTimeline(array $timeline, string $targetDate): string
    {
        $last = '0.00';
        foreach ($timeline as $dt => $bal) {
            if ($dt <= $targetDate) {
                $last = $bal;
            }
        }
        return $last;
    }

    /**
     * Hämtar senaste avstämningskontrollpunkt per konto för familjen.
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadLatestReconciliationCheckpoints(int $familyId): array
    {
        if (!CorporateActionEngine::hasTable($this->pdo, 'reconciliation_checkpoints')) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT account_id, checkpoint_date, difference_sek, status
             FROM reconciliation_checkpoints
             WHERE family_id = :fid
             ORDER BY checkpoint_date DESC, id DESC'
        );
        $stmt->execute([':fid' => $familyId]);
        $map = [];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $aid = (int) $row['account_id'];
            if (!isset($map[$aid])) {
                $map[$aid] = $row;
            }
        }
        return $map;
    }

    /**
     * Beräknar tidigaste och senaste tillgängliga historikdatum för tidslinje-slidern.
     *
     * @param list<int> $allowedAccountIds
     * @return array{min_history_date: string, max_history_date: string, latest_available_date: string}
     */
    private function loadHistoryBounds(
        int $familyId,
        ?int $accountId,
        string $pensionMode,
        array $allowedAccountIds
    ): array {
        $today = date('Y-m-d');
        $minDt = null;
        $maxDt = null;

        if (CorporateActionEngine::hasTable($this->pdo, 'investment_performance_snapshots')) {
            if ($accountId !== null && $accountId > 0) {
                $stmt = $this->pdo->prepare(
                    'SELECT MIN(snapshot_date) AS min_dt, MAX(snapshot_date) AS max_dt
                     FROM investment_performance_snapshots
                     WHERE family_id = :fid AND account_id = :aid'
                );
                $stmt->execute([':fid' => $familyId, ':aid' => $accountId]);
                $row = $stmt->fetch();
                $minDt = !empty($row['min_dt']) ? (string) $row['min_dt'] : null;
                $maxDt = !empty($row['max_dt']) ? (string) $row['max_dt'] : null;
            } elseif ($pensionMode === 'exclude') {
                $stmt = $this->pdo->prepare(
                    'SELECT MIN(snapshot_date) AS min_dt, MAX(snapshot_date) AS max_dt
                     FROM investment_performance_snapshots
                     WHERE family_id = :fid AND account_id IS NULL'
                );
                $stmt->execute([':fid' => $familyId]);
                $row = $stmt->fetch();
                $minDt = !empty($row['min_dt']) ? (string) $row['min_dt'] : null;
                $maxDt = !empty($row['max_dt']) ? (string) $row['max_dt'] : null;
            } elseif ($allowedAccountIds !== []) {
                $ids = array_values(array_unique(array_map('intval', $allowedAccountIds)));
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $this->pdo->prepare(
                    "SELECT MIN(snapshot_date) AS min_dt, MAX(snapshot_date) AS max_dt
                     FROM investment_performance_snapshots
                     WHERE family_id = ? AND account_id IN ({$ph})"
                );
                $stmt->execute(array_merge([$familyId], $ids));
                $row = $stmt->fetch();
                $minDt = !empty($row['min_dt']) ? (string) $row['min_dt'] : null;
                $maxDt = !empty($row['max_dt']) ? (string) $row['max_dt'] : null;
            }
        }

        if ($minDt === null && CorporateActionEngine::hasTable($this->pdo, 'investment_transactions')) {
            $txStmt = $this->pdo->prepare(
                'SELECT MIN(transaction_date) AS min_dt, MAX(transaction_date) AS max_dt
                 FROM investment_transactions
                 WHERE family_id = :fid AND is_quarantined = 0'
            );
            $txStmt->execute([':fid' => $familyId]);
            $txRow = $txStmt->fetch();
            $minDt = !empty($txRow['min_dt']) ? (string) $txRow['min_dt'] : null;
            $maxDt = !empty($txRow['max_dt']) ? (string) $txRow['max_dt'] : null;
        }

        $safeMax = ($maxDt !== null && self::isValidIsoDate($maxDt)) ? $maxDt : $today;
        $safeMin = ($minDt !== null && self::isValidIsoDate($minDt)) ? $minDt : $safeMax;
        if ($safeMin > $safeMax) {
            $safeMin = $safeMax;
        }

        return [
            'min_history_date'      => $safeMin,
            'max_history_date'      => $safeMax,
            'latest_available_date' => $safeMax,
        ];
    }

    /**
     * Hämtar baslinjevärden (marknadsvärde, kassa, totalt) på eller före jämförelsedatum.
     *
     * @param list<int> $allowedAccountIds
     * @param array<int, array<string, string>> $cashTimelineByAccount
     * @param array<int, bool> $txAccountIds
     * @return array{
     *   date: string,
     *   market_value_sek: string,
     *   cash_balance_sek: string,
     *   total_value_sek: string,
     *   by_account: array<int, array{date: string, market_value_sek: string, cash_balance_sek: string, total_value_sek: string}>
     * }|null
     */
    private function resolveComparisonSnapshot(
        int $familyId,
        ?int $accountId,
        string $pensionMode,
        array $allowedAccountIds,
        string $compareDate,
        array $cashTimelineByAccount,
        array $txAccountIds = []
    ): ?array {
        if (!CorporateActionEngine::hasTable($this->pdo, 'investment_performance_snapshots')) {
            return null;
        }

        $scopeIds = ($accountId !== null && $accountId > 0)
            ? [$accountId]
            : array_values(array_unique(array_map('intval', $allowedAccountIds)));

        if ($scopeIds === []) {
            return null;
        }

        $marketSek = '0.00';
        $cashSek = '0.00';
        $foundDate = null;
        $anyFound = false;
        $byAccount = [];

        $priorStmt = $this->pdo->prepare(
            'SELECT snapshot_date, total_market_value_sek
             FROM investment_performance_snapshots
             WHERE family_id = :fid AND account_id = :aid AND snapshot_date <= :dt
             ORDER BY snapshot_date DESC, id DESC
             LIMIT 1'
        );
        $firstStmt = $this->pdo->prepare(
            'SELECT snapshot_date, total_market_value_sek
             FROM investment_performance_snapshots
             WHERE family_id = :fid AND account_id = :aid
             ORDER BY snapshot_date ASC, id ASC
             LIMIT 1'
        );

        $priorRowsByAcc = [];
        $anyPriorFound = false;
        foreach ($scopeIds as $aid) {
            $priorStmt->execute([':fid' => $familyId, ':aid' => $aid, ':dt' => $compareDate]);
            $row = $priorStmt->fetch();
            if (is_array($row)) {
                $priorRowsByAcc[$aid] = $row;
                $anyPriorFound = true;
            }
        }

        foreach ($scopeIds as $aid) {
            $row = $priorRowsByAcc[$aid] ?? null;
            if (!is_array($row)) {
                // Falla bara tillbaka till första snapshot om compareDate ligger före ALLA kontosnapshots i urvalet,
                // eller för konton utan transaktionshistorik. Nya transaktionskonton öppnade efter compareDate
                // hade värdet 0,00 kr på compareDate (annars dubbelräknas interna överföringar vid start).
                if (!$anyPriorFound || !isset($txAccountIds[$aid])) {
                    $firstStmt->execute([':fid' => $familyId, ':aid' => $aid]);
                    $fallbackRow = $firstStmt->fetch();
                    if (is_array($fallbackRow)) {
                        $row = $fallbackRow;
                    }
                }
            }
            if (is_array($row)) {
                $anyFound = true;
                $rowDt = (string) ($row['snapshot_date'] ?? $compareDate);
                if ($foundDate === null || $rowDt > $foundDate) {
                    $foundDate = $rowDt;
                }
                $accMv = DecimalMath::normalize((string) ($row['total_market_value_sek'] ?? '0'), 2);
                $cashTimeline = $cashTimelineByAccount[$aid] ?? [];
                $accCash = $cashTimeline !== [] ? $this->resolveCashOnTimeline($cashTimeline, $rowDt) : '0.00';
                $marketSek = DecimalMath::add($marketSek, $accMv, 2);
                $cashSek = DecimalMath::add($cashSek, $accCash, 2);
                $byAccount[$aid] = [
                    'date'             => $rowDt,
                    'market_value_sek' => $accMv,
                    'cash_balance_sek' => $accCash,
                    'total_value_sek'  => DecimalMath::add($accMv, $accCash, 2),
                ];
            }
        }

        if (!$anyFound) {
            // Fallback till familjetotal-rad (account_id IS NULL) om kontospecifika snapshots saknas
            if ($accountId === null && $pensionMode === 'exclude') {
                $totPrior = $this->pdo->prepare(
                    'SELECT snapshot_date, total_market_value_sek
                     FROM investment_performance_snapshots
                     WHERE family_id = :fid AND account_id IS NULL AND snapshot_date <= :dt
                     ORDER BY snapshot_date DESC, id DESC
                     LIMIT 1'
                );
                $totPrior->execute([':fid' => $familyId, ':dt' => $compareDate]);
                $row = $totPrior->fetch();
                if (!is_array($row)) {
                    $totFirst = $this->pdo->prepare(
                        'SELECT snapshot_date, total_market_value_sek
                         FROM investment_performance_snapshots
                         WHERE family_id = :fid AND account_id IS NULL
                         ORDER BY snapshot_date ASC, id ASC
                         LIMIT 1'
                    );
                    $totFirst->execute([':fid' => $familyId]);
                    $row = $totFirst->fetch();
                }
                if (is_array($row)) {
                    $rowDt = (string) ($row['snapshot_date'] ?? $compareDate);
                    $marketSek = DecimalMath::normalize((string) ($row['total_market_value_sek'] ?? '0'), 2);
                    foreach ($scopeIds as $aid) {
                        $cashTimeline = $cashTimelineByAccount[$aid] ?? [];
                        if ($cashTimeline !== []) {
                            $cashSek = DecimalMath::add($cashSek, $this->resolveCashOnTimeline($cashTimeline, $rowDt), 2);
                        }
                    }
                    $foundDate = $rowDt;
                    $anyFound = true;
                }
            }
        }

        if (!$anyFound) {
            return null;
        }

        return [
            'date'             => $foundDate ?? $compareDate,
            'market_value_sek' => $marketSek,
            'cash_balance_sek' => $cashSek,
            'total_value_sek'  => DecimalMath::add($marketSek, $cashSek, 2),
            'by_account'       => $byAccount,
        ];
    }

    /**
     * Bygger portföljens avkastningshistorik omindexerad till exakt 0,00 % (samt bakåtkompatibelt Index = 100.00)
     * på första visade datum (t0) inom det valda tidsintervallet, jämförd mot OMXSPI.
     *
     * @param list<int> $allowedAccountIds
     * @param array<int, array<string, string>> $cashTimelineByAccount
     * @param array<int, array<string, string>> $extCfTimelineByAccount
     * @param array<int, array<string, string>> $intCfTimelineByAccount
     * @param array<int, array<string, list<array<string, mixed>>>> $secTransferEventsByAccount
     * @param array<int, array<string, mixed>> $assets
     * @return array{
     *   labels: list<string>,
     *   portfolio_pct: list<float>,
     *   omxspi_pct: list<float>,
     *   portfolio_index: list<float>,
     *   omxspi_index: list<float>,
     *   portfolio_return_pct: ?string,
     *   omxspi_return_pct: ?string,
     *   start_date: ?string,
     *   end_date: ?string
     * }
     */
    private function loadPerformanceSeries(
        int $familyId,
        ?int $accountId = null,
        string $pensionMode = 'exclude',
        array $allowedAccountIds = [],
        ?string $fromDate = null,
        ?string $toDate = null,
        array $cashTimelineByAccount = [],
        array $extCfTimelineByAccount = [],
        array $intCfTimelineByAccount = [],
        array $secTransferEventsByAccount = [],
        array $assets = []
    ): array {
        $empty = [
            'labels'               => [],
            'portfolio_pct'        => [],
            'omxspi_pct'           => [],
            'portfolio_index'      => [],
            'omxspi_index'         => [],
            'portfolio_return_pct' => null,
            'omxspi_return_pct'    => null,
            'start_date'           => null,
            'end_date'             => null,
            'full_series'          => [
                'labels'        => [],
                'portfolio_pct' => [],
                'omxspi_pct'    => [],
                'start_date'    => null,
                'end_date'      => null,
            ],
        ];

        if (!CorporateActionEngine::hasTable($this->pdo, 'investment_performance_snapshots')) {
            return $empty;
        }

        $allSnaps = $this->fetchPerformanceSnapshotRows(
            $familyId,
            $accountId,
            $pensionMode,
            $allowedAccountIds,
            $cashTimelineByAccount,
            $extCfTimelineByAccount,
            $intCfTimelineByAccount,
            $secTransferEventsByAccount,
            $assets
        );
        if ($allSnaps === []) {
            return $empty;
        }

        // Hämta OMXSPI-kurser för hela perioden
        $omxByDate = [];
        if (CorporateActionEngine::hasTable($this->pdo, 'daily_prices') && CorporateActionEngine::hasTable($this->pdo, 'global_assets')) {
            $omxRows = $this->pdo->query(
                "SELECT dp.price_date, dp.close_price
                 FROM daily_prices dp
                 INNER JOIN global_assets ga ON ga.id = dp.global_asset_id
                 WHERE (ga.ticker = 'OMXSPI' OR ga.isin = 'SE0000744195')
                   AND (dp.close_price + 0) > 0
                 ORDER BY dp.price_date ASC"
            )->fetchAll() ?: [];

            foreach ($omxRows as $r) {
                $omxByDate[(string) $r['price_date']] = DecimalMath::normalize((string) $r['close_price'], 6);
            }
        }

        // Fullständig serie (omindexerad till 0,0 % vid första historiska datapunkt)
        $fullRebased = $this->rebaseSnapshotRows($allSnaps, $omxByDate);

        // Filtrera till valt intervall [fromDate .. toDate]
        $snaps = [];
        foreach ($allSnaps as $row) {
            $dt = (string) $row['snapshot_date'];
            if ($fromDate !== null && $dt < $fromDate) {
                continue;
            }
            if ($toDate !== null && $dt > $toDate) {
                continue;
            }
            $snaps[] = $row;
        }

        // Om intervallet gav färre än 2 punkter (t.ex. 1D/1V över helg), ankra mot närmaste punkt före fromDate
        if ($fromDate !== null && count($snaps) < 2) {
            $prior = null;
            foreach ($allSnaps as $row) {
                $dt = (string) $row['snapshot_date'];
                if ($dt < $fromDate) {
                    $prior = $row;
                } else {
                    break;
                }
            }
            if ($prior !== null) {
                array_unshift($snaps, $prior);
            }
        }

        if ($snaps === []) {
            $empty['full_series'] = [
                'labels'        => $fullRebased['labels'],
                'portfolio_pct' => $fullRebased['portfolio_pct'],
                'omxspi_pct'    => $fullRebased['omxspi_pct'],
                'start_date'    => $fullRebased['start_date'],
                'end_date'      => $fullRebased['end_date'],
            ];
            return $empty;
        }

        $rebased = $this->rebaseSnapshotRows($snaps, $omxByDate);
        $rebased['full_series'] = [
            'labels'        => $fullRebased['labels'],
            'portfolio_pct' => $fullRebased['portfolio_pct'],
            'omxspi_pct'    => $fullRebased['omxspi_pct'],
            'start_date'    => $fullRebased['start_date'],
            'end_date'      => $fullRebased['end_date'],
        ];

        return $rebased;
    }

    /**
     * @param list<int> $allowedAccountIds
     * @param array<int, array<string, string>> $cashTimelineByAccount
     * @param array<int, array<string, string>> $extCfTimelineByAccount
     * @param array<int, array<string, string>> $intCfTimelineByAccount
     * @param array<int, array<string, list<array<string, mixed>>>> $secTransferEventsByAccount
     * @param array<int, array<string, mixed>> $assets
     * @return list<array<string, mixed>>
     */
    private function fetchPerformanceSnapshotRows(
        int $familyId,
        ?int $accountId,
        string $pensionMode,
        array $allowedAccountIds,
        array $cashTimelineByAccount = [],
        array $extCfTimelineByAccount = [],
        array $intCfTimelineByAccount = [],
        array $secTransferEventsByAccount = [],
        array $assets = []
    ): array {
        if ($accountId !== null && $accountId > 0) {
            $stmt = $this->pdo->prepare(
                'SELECT snapshot_date, twr_index, total_market_value_sek, total_cost_basis_sek
                 FROM investment_performance_snapshots
                 WHERE family_id = :fid AND account_id = :aid
                 ORDER BY snapshot_date ASC, id ASC'
            );
            $stmt->execute([':fid' => $familyId, ':aid' => $accountId]);
            return $stmt->fetchAll() ?: [];
        }

        if ($pensionMode === 'exclude') {
            $stmt = $this->pdo->prepare(
                'SELECT snapshot_date, twr_index, total_market_value_sek, total_cost_basis_sek
                 FROM investment_performance_snapshots
                 WHERE family_id = :fid AND account_id IS NULL
                 ORDER BY snapshot_date ASC, id ASC'
            );
            $stmt->execute([':fid' => $familyId]);
            return $stmt->fetchAll() ?: [];
        }

        // pensionMode = 'include' eller 'only': bygg äkta kedjelänkad TWR-serie över synliga konton
        // (aldrig NULL AS twr_index -> mkt/cst-fallback som ger vertikala hopp vid köp/sälj!)
        $snaps = [];
        if ($allowedAccountIds !== []) {
            $ids = array_values(array_unique(array_map('intval', $allowedAccountIds)));
            if (count($ids) === 1) {
                $stmt = $this->pdo->prepare(
                    'SELECT snapshot_date, twr_index, total_market_value_sek, total_cost_basis_sek
                     FROM investment_performance_snapshots
                     WHERE family_id = :fid AND account_id = :aid
                     ORDER BY snapshot_date ASC, id ASC'
                );
                $stmt->execute([':fid' => $familyId, ':aid' => $ids[0]]);
                $snaps = $stmt->fetchAll() ?: [];
            } else {
                $snaps = $this->buildMultiAccountTwrSeries(
                    $familyId,
                    $ids,
                    $cashTimelineByAccount,
                    $extCfTimelineByAccount,
                    $intCfTimelineByAccount,
                    $secTransferEventsByAccount,
                    $assets
                );
            }
        }

        if ($snaps === [] && $pensionMode === 'include') {
            $stmt = $this->pdo->prepare(
                'SELECT snapshot_date, twr_index, total_market_value_sek, total_cost_basis_sek
                 FROM investment_performance_snapshots
                 WHERE family_id = :fid AND account_id IS NULL
                 ORDER BY snapshot_date ASC, id ASC'
            );
            $stmt->execute([':fid' => $familyId]);
            $snaps = $stmt->fetchAll() ?: [];
        }

        return $snaps;
    }

    /**
     * Aggregerar flera konton (t.ex. Endast pension eller Inkl. pension) till en äkta
     * kassaflödesjusterad kedjelänkad TWR-serie.
     * Interna överföringar mellan konton INOM urvalet tar exakt ut varandra (0,00 kr),
     * medan överföringar från/till konton UTANFÖR urvalet (t.ex. ISK -> Pension) justeras i CF_t.
     *
     * @param list<int> $accountIds
     * @param array<int, array<string, string>> $cashTimelineByAccount
     * @param array<int, array<string, string>> $extCfTimelineByAccount
     * @param array<int, array<string, string>> $intCfTimelineByAccount
     * @param array<int, array<string, list<array<string, mixed>>>> $secTransferEventsByAccount
     * @param array<int, array<string, mixed>> $assets
     * @return list<array<string, mixed>>
     */
    private function buildMultiAccountTwrSeries(
        int $familyId,
        array $accountIds,
        array $cashTimelineByAccount,
        array $extCfTimelineByAccount,
        array $intCfTimelineByAccount,
        array $secTransferEventsByAccount,
        array $assets
    ): array {
        $ph = implode(',', array_fill(0, count($accountIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT account_id, snapshot_date, total_market_value_sek, total_cost_basis_sek, net_deposits_sek, twr_index
             FROM investment_performance_snapshots
             WHERE family_id = ? AND account_id IN ({$ph})
             ORDER BY snapshot_date ASC, id ASC"
        );
        $stmt->execute(array_merge([$familyId], $accountIds));
        $rows = $stmt->fetchAll() ?: [];
        if ($rows === []) {
            return [];
        }

        $byAccDate = [];
        $allDatesMap = [];
        $accountsWithSnaps = [];
        foreach ($rows as $r) {
            $aid = (int) $r['account_id'];
            $dt = (string) $r['snapshot_date'];
            $accountsWithSnaps[$aid] = true;
            $allDatesMap[$dt] = true;
            $byAccDate[$aid][$dt] = [
                'mv'   => DecimalMath::normalize((string) ($r['total_market_value_sek'] ?? '0'), 2),
                'cst'  => DecimalMath::normalize((string) ($r['total_cost_basis_sek'] ?? '0'), 2),
                'dep'  => DecimalMath::normalize((string) ($r['net_deposits_sek'] ?? '0'), 2),
                'twr'  => $r['twr_index'] !== null ? DecimalMath::normalize((string) $r['twr_index'], 6) : null,
            ];
        }

        // Om endast ett konto i urvalet faktiskt har snapshots, använd dess förberäknade TWR rakt av
        if (count($accountsWithSnaps) === 1) {
            $onlyAid = (int) array_key_first($accountsWithSnaps);
            $out = [];
            foreach ($byAccDate[$onlyAid] as $dt => $info) {
                $out[] = [
                    'snapshot_date'          => $dt,
                    'twr_index'              => $info['twr'] ?? '100.000000',
                    'total_market_value_sek' => $info['mv'],
                    'total_cost_basis_sek'   => $info['cst'],
                ];
            }
            return $out;
        }

        $dates = array_keys($allDatesMap);
        sort($dates, SORT_STRING);
        $activeIds = array_keys($accountsWithSnaps);
        $maxDate = $dates[count($dates) - 1];

        // Samla värdepappersflytt-händelser (bara om några faktiskt finns i urvalet)
        $neededGlobalIds = [];
        $hasSecTransfers = false;
        foreach ($activeIds as $aid) {
            foreach ($secTransferEventsByAccount[$aid] ?? [] as $evList) {
                foreach ($evList as $ev) {
                    $hasSecTransfers = true;
                    $rid = (int) ($ev['root_asset_id'] ?? 0);
                    $gid = isset($assets[$rid]['global_asset_id']) && $assets[$rid]['global_asset_id'] !== null
                        ? (int) $assets[$rid]['global_asset_id']
                        : 0;
                    if ($gid > 0) {
                        $neededGlobalIds[$gid] = $gid;
                    }
                }
            }
        }
        $tfPrices = [];
        $tfFx = [];
        if ($hasSecTransfers && $neededGlobalIds !== []) {
            $tfPrices = $this->loadPriceHistoryForGlobals(array_values($neededGlobalIds), $maxDate);
            $tfFx = $this->loadFxHistoryUpTo($maxDate);
        }

        $resolveSecTransferCf = function (array $events, string $dt) use ($assets, $tfPrices, $tfFx): string {
            return $this->resolveSecTransferEventsValue($events, $dt, $assets, $tfPrices, $tfFx);
        };

        $lastSnapByAcc = [];
        $hasTxTimeline = [];
        foreach ($activeIds as $aid) {
            $hasTxTimeline[$aid] = !empty($cashTimelineByAccount[$aid])
                || !empty($extCfTimelineByAccount[$aid])
                || !empty($intCfTimelineByAccount[$aid]);
        }

        $out = [];
        $hasPrev = false;
        $prevDate = '';
        $prevMv = '0.00';
        $prevCash = '0.00';
        $twr = '100.000000';

        foreach ($dates as $dt) {
            $mvToday = '0.00';
            $cstToday = '0.00';
            $cashToday = '0.00';
            $cfToday = '0.00';

            foreach ($activeIds as $aid) {
                $prevDep = isset($lastSnapByAcc[$aid]) ? (string) $lastSnapByAcc[$aid]['dep'] : '0.00';
                if (isset($byAccDate[$aid][$dt])) {
                    $lastSnapByAcc[$aid] = $byAccDate[$aid][$dt];
                }
                if (!isset($lastSnapByAcc[$aid])) {
                    continue;
                }
                $cur = $lastSnapByAcc[$aid];
                $mvToday = DecimalMath::add($mvToday, $cur['mv'], 2);
                $cstToday = DecimalMath::add($cstToday, $cur['cst'], 2);

                if ($hasTxTimeline[$aid]) {
                    $cashToday = DecimalMath::add(
                        $cashToday,
                        $this->resolveCashOnTimeline($cashTimelineByAccount[$aid] ?? [], $dt),
                        2
                    );
                    if ($hasPrev) {
                        foreach ($extCfTimelineByAccount[$aid] ?? [] as $fDt => $fAmt) {
                            if ($fDt > $prevDate && $fDt <= $dt) {
                                $cfToday = DecimalMath::add($cfToday, $fAmt, 2);
                            }
                        }
                        foreach ($intCfTimelineByAccount[$aid] ?? [] as $fDt => $fAmt) {
                            if ($fDt > $prevDate && $fDt <= $dt) {
                                $cfToday = DecimalMath::add($cfToday, $fAmt, 2);
                            }
                        }
                        foreach ($secTransferEventsByAccount[$aid] ?? [] as $fDt => $evList) {
                            if ($fDt > $prevDate && $fDt <= $dt) {
                                $cfToday = DecimalMath::add($cfToday, $resolveSecTransferCf($evList, $fDt), 2);
                            }
                        }
                    }
                } elseif ($hasPrev) {
                    $deltaDep = DecimalMath::sub($cur['dep'], $prevDep, 2);
                    $cfToday = DecimalMath::add($cfToday, $deltaDep, 2);
                }
            }

            if (!$hasPrev) {
                $hasPrev = true;
                $twr = '100.000000';
            } elseif (DecimalMath::compare($mvToday, '0', 2) <= 0 && DecimalMath::compare($prevMv, '0', 2) <= 0) {
                // Behåll föregående twr oförändrat när alla konton saknar innehav
            } else {
                $twr = CorporateActionEngine::computeChainedTwrStep(
                    $twr,
                    $prevMv,
                    $prevCash,
                    $mvToday,
                    $cashToday,
                    $cfToday
                );
            }

            $out[] = [
                'snapshot_date'          => $dt,
                'twr_index'              => $twr,
                'total_market_value_sek' => $mvToday,
                'total_cost_basis_sek'   => $cstToday,
            ];

            $prevDate = $dt;
            $prevMv = $mvToday;
            $prevCash = $cashToday;
        }

        return $out;
    }

    /**
     * @param list<int> $globalIds
     * @return array<int, list<array{price_date: string, close_price: string, currency: string}>>
     */
    private function loadPriceHistoryForGlobals(array $globalIds, string $endDate): array
    {
        if ($globalIds === [] || !CorporateActionEngine::hasTable($this->pdo, 'daily_prices')) {
            return [];
        }
        $out = [];
        foreach (array_chunk($globalIds, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT global_asset_id, price_date, close_price, currency
                 FROM daily_prices
                 WHERE global_asset_id IN ({$ph})
                   AND price_date <= ?
                   AND (close_price + 0) > 0
                 ORDER BY global_asset_id ASC, price_date ASC, id ASC"
            );
            $stmt->execute(array_merge($chunk, [$endDate]));
            foreach ($stmt->fetchAll() ?: [] as $r) {
                $gid = (int) $r['global_asset_id'];
                $out[$gid][] = [
                    'price_date'  => (string) $r['price_date'],
                    'close_price' => DecimalMath::normalize((string) $r['close_price'], 6),
                    'currency'    => strtoupper(trim((string) ($r['currency'] ?? 'SEK'))) ?: 'SEK',
                ];
            }
        }
        return $out;
    }

    /**
     * @return array<string, list<array{rate_date: string, rate: string}>>
     */
    private function loadFxHistoryUpTo(string $endDate): array
    {
        if (!CorporateActionEngine::hasTable($this->pdo, 'fx_rates')) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT base_currency, rate_date, rate
             FROM fx_rates
             WHERE quote_currency = 'SEK'
               AND rate_date <= :dto
               AND (rate + 0) > 0
             ORDER BY base_currency ASC, rate_date ASC, id ASC"
        );
        $stmt->execute([':dto' => $endDate]);
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $ccy = strtoupper(trim((string) $r['base_currency']));
            if ($ccy === '' || $ccy === 'SEK') {
                continue;
            }
            $out[$ccy][] = [
                'rate_date' => (string) $r['rate_date'],
                'rate'      => DecimalMath::normalize((string) $r['rate'], 6),
            ];
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $snaps
     * @param array<string, string> $omxByDate
     * @return array<string, mixed>
     */
    private function rebaseSnapshotRows(array $snaps, array $omxByDate): array
    {
        $labels = [];
        $portfolioPct = [];
        $omxPct = [];
        $portfolioIndex = [];
        $omxIndex = [];
        $portBase = null;
        $omxBase = null;
        $lastPortPct = null;
        $lastOmxPct = null;

        foreach ($snaps as $s) {
            $dt = (string) $s['snapshot_date'];
            $labels[] = $dt;

            $rawPort = '0.000000';
            if ($s['twr_index'] !== null && $s['twr_index'] !== '') {
                $rawPort = DecimalMath::normalize((string) $s['twr_index'], 6);
            } else {
                $mkt = DecimalMath::normalize((string) ($s['total_market_value_sek'] ?? '0'), 6);
                $cst = DecimalMath::normalize((string) ($s['total_cost_basis_sek'] ?? '0'), 6);
                if (DecimalMath::compare($cst, '0', 6) > 0 && DecimalMath::compare($mkt, '0', 6) > 0) {
                    $rawPort = DecimalMath::mul(DecimalMath::div($mkt, $cst, 8), '100', 6);
                } elseif (DecimalMath::compare($mkt, '0', 6) > 0) {
                    $rawPort = $mkt;
                }
            }
            if (DecimalMath::compare($rawPort, '0', 6) <= 0) {
                $mktFallback = DecimalMath::normalize((string) ($s['total_market_value_sek'] ?? '0'), 6);
                if (DecimalMath::compare($mktFallback, '0', 6) > 0) {
                    $rawPort = $mktFallback;
                }
            }

            if (DecimalMath::compare($rawPort, '0', 6) > 0) {
                if ($portBase === null) {
                    $portBase = $rawPort;
                }
                $portRatio = DecimalMath::div($rawPort, $portBase, 8);
                $portPctStr = DecimalMath::mul(DecimalMath::sub($portRatio, '1.00000000', 8), '100', 2);
                $lastPortPct = $portPctStr;
                $portfolioPct[] = (float) $portPctStr;
                $portfolioIndex[] = (float) DecimalMath::add('100.00', $portPctStr, 2);
            } else {
                $portfolioPct[] = 0.0;
                $portfolioIndex[] = 100.0;
            }

            $omxClose = $omxByDate[$dt] ?? $this->findNearestPriorClose($omxByDate, $dt);
            if ($omxClose !== null && DecimalMath::compare($omxClose, '0', 6) > 0) {
                if ($omxBase === null) {
                    $omxBase = $omxClose;
                }
                $omxRatio = DecimalMath::div($omxClose, $omxBase, 8);
                $omxPctStr = DecimalMath::mul(DecimalMath::sub($omxRatio, '1.00000000', 8), '100', 2);
                $lastOmxPct = $omxPctStr;
                $omxPct[] = (float) $omxPctStr;
                $omxIndex[] = (float) DecimalMath::add('100.00', $omxPctStr, 2);
            } else {
                $omxPct[] = 0.0;
                $omxIndex[] = 100.0;
            }
        }

        $portReturnPct = (count($labels) >= 2 && $lastPortPct !== null) ? $lastPortPct : null;
        $omxReturnPct = (count($labels) >= 2 && $lastOmxPct !== null) ? $lastOmxPct : null;

        return [
            'labels'               => $labels,
            'portfolio_pct'        => $portfolioPct,
            'omxspi_pct'           => $omxPct,
            'portfolio_index'      => $portfolioIndex,
            'omxspi_index'         => $omxIndex,
            'portfolio_return_pct' => $portReturnPct,
            'omxspi_return_pct'    => $omxReturnPct,
            'start_date'           => $labels[0] ?? null,
            'end_date'             => $labels !== [] ? $labels[count($labels) - 1] : null,
        ];
    }

    /**
     * @param array<string, string> $priceByDate
     */
    private function findNearestPriorClose(array $priceByDate, string $targetDate): ?string
    {
        $best = null;
        foreach ($priceByDate as $dt => $price) {
            if ($dt <= $targetDate) {
                $best = $price;
            }
        }
        return $best;
    }
}
