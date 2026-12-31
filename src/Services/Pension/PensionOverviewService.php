<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Pension;

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Services\Accounts\AccountService;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Deterministisk översiktsmotor för den dedikerade "Endast pension"-vyn (`/pension`, Fas 2.2).
 * 100 % PHP bcmath (`DecimalMath`, Zero AI Math) — strikt filtrerad via AccountVisibilityService.
 *
 * Hanterar både:
 * - Värdepappersbaserade pensionskonton (Avanza m.fl. med transaktioner/positioner)
 * - Saldobaserade pensionskonton (MinPension, Alecta, AMF m.fl. via account_balance_snapshots)
 * med prioritetsregel mot dubbelräkning.
 */
final class PensionOverviewService
{
    private PDO $pdo;
    private AccountVisibilityService $visibility;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->visibility = new AccountVisibilityService($this->pdo);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOverview(
        int $familyId,
        int $userId,
        ?int $ownerUserId = null,
        ?int $accountId = null
    ): array {
        $accountService = new AccountService($this->pdo);
        $allVisiblePension = $accountService->listAccounts($familyId, false, $userId, 'only');

        // Verifiera explicit konto-ID mot synliga pensionskonton (fail-closed)
        if ($accountId !== null && $accountId > 0) {
            $foundRequested = false;
            foreach ($allVisiblePension as $acc) {
                if ((int) $acc['id'] === $accountId) {
                    $foundRequested = true;
                    break;
                }
            }
            if (!$foundRequested) {
                throw new RuntimeException('Åtkomst nekad till detta pensionskonto.', 403);
            }
        }

        // Bygg ägarfilter-lista över alla synliga ägare
        $ownerMap = [];
        $ownAccountCount = 0;
        $grantedAccountCount = 0;
        foreach ($allVisiblePension as $acc) {
            $oId = isset($acc['owner_user_id']) && $acc['owner_user_id'] !== null ? (int) $acc['owner_user_id'] : 0;
            $oName = (string) ($acc['owner_name'] ?? 'Medlem');
            $isSelf = $oId === $userId;
            if ($isSelf) {
                $ownAccountCount++;
            } else {
                $grantedAccountCount++;
            }
            if ($oId > 0) {
                if (!isset($ownerMap[$oId])) {
                    $ownerMap[$oId] = [
                        'user_id'       => $oId,
                        'display_name'  => $oName,
                        'is_self'       => $isSelf,
                        'account_count' => 0,
                    ];
                }
                $ownerMap[$oId]['account_count']++;
            }
        }
        $owners = array_values($ownerMap);
        usort($owners, static function (array $a, array $b): int {
            if ($a['is_self'] !== $b['is_self']) {
                return $a['is_self'] ? -1 : 1;
            }
            return strcasecmp((string) $a['display_name'], (string) $b['display_name']);
        });

        // Filtrera konton på owner_user_id och/eller account_id
        $filteredAccounts = [];
        foreach ($allVisiblePension as $acc) {
            $oId = isset($acc['owner_user_id']) && $acc['owner_user_id'] !== null ? (int) $acc['owner_user_id'] : 0;
            if ($ownerUserId !== null && $ownerUserId > 0 && $oId !== $ownerUserId) {
                continue;
            }
            if ($accountId !== null && $accountId > 0 && (int) $acc['id'] !== $accountId) {
                continue;
            }
            $filteredAccounts[] = $acc;
        }

        $filteredIds = array_map(static fn (array $a): int => (int) $a['id'], $filteredAccounts);

        // Hämta värdepappersdata endast för filtrerade synliga pensionskonton
        $portfolioByAcc = [];
        $holdings = [];
        if ($filteredIds !== []) {
            try {
                $po = (new PortfolioOverviewService($this->pdo))->getOverview(
                    $familyId,
                    $accountId,
                    false,
                    'ACTIVE',
                    $userId,
                    'only',
                    $filteredIds
                );
                foreach ($po['accounts_matrix'] ?? [] as $m) {
                    $portfolioByAcc[(int) $m['id']] = $m;
                }
                $holdings = is_array($po['holdings'] ?? null) ? $po['holdings'] : [];
            } catch (Throwable) {
                $portfolioByAcc = [];
                $holdings = [];
            }
        }

        $totalPension = '0.00';
        $securitiesMarket = '0.00';
        $securitiesMarketWithCost = '0.00';
        $securitiesCost = '0.00';
        $balancePension = '0.00';
        $cashSek = '0.00';
        $accountsOut = [];
        $allocationByAccount = [];

        // Hämta ev. sparade pensionsplaner (pension_account_plans)
        $plansByAccId = [];
        if ($filteredIds !== [] && CorporateActionEngine::hasTable($this->pdo, 'pension_account_plans')) {
            try {
                $phPlans = implode(',', array_fill(0, count($filteredIds), '?'));
                $plStmt = $this->pdo->prepare(
                    "SELECT account_id, pension_category, pension_subtype, expected_annual_return_pct,
                            payout_start_month, payout_duration_type, payout_duration_years,
                            divisor_override, fixed_monthly_payout_sek
                     FROM pension_account_plans
                     WHERE family_id = ? AND account_id IN ({$phPlans})"
                );
                $plStmt->execute(array_merge([$familyId], $filteredIds));
                foreach ($plStmt->fetchAll() ?: [] as $pl) {
                    $plansByAccId[(int) $pl['account_id']] = $pl;
                }
            } catch (Throwable) {
                $plansByAccId = [];
            }
        }

        $ownerStatusByAccId = [];
        $accountModeById = [];
        foreach ($filteredAccounts as $acc) {
            $aid = (int) $acc['id'];
            $isOwner = !empty($acc['is_owner']);
            $ownerStatusByAccId[$aid] = $isOwner;
            $pMat = $portfolioByAcc[$aid] ?? null;
            $hasImported = is_array($pMat) && !empty($pMat['has_imported_data']);
            $accountModeById[$aid] = $hasImported ? 'SECURITIES' : 'BALANCE';
            $plan = $plansByAccId[$aid] ?? null;

            if ($hasImported) {
                $mkt = DecimalMath::normalize((string) ($pMat['market_value_sek'] ?? '0.00'), 2);
                $cst = DecimalMath::normalize((string) ($pMat['cost_basis_sek'] ?? '0.00'), 2);
                $cash = DecimalMath::normalize((string) ($pMat['cash_balance_sek'] ?? '0.00'), 2);
                $totalVal = DecimalMath::normalize((string) ($pMat['total_value_sek'] ?? DecimalMath::add($mkt, $cash, 2)), 2);
                $hasCostBasis = DecimalMath::compare($cst, '0', 2) > 0;
                $unreal = $hasCostBasis ? DecimalMath::sub($mkt, $cst, 2) : null;
                $unrealPct = $hasCostBasis ? (DecimalMath::percent($unreal, $cst, 2) ?? '0.00') : null;
                $holdingsCount = (int) ($pMat['holdings_count'] ?? 0);
                $lastUpdated = $pMat['last_activity_date'] ?? $acc['balance_as_of_date'];
                $valSource = (string) ($pMat['valuation_source'] ?? 'IMPORTED_TRANSACTIONS');

                $securitiesMarket = DecimalMath::add($securitiesMarket, $mkt, 2);
                if ($hasCostBasis) {
                    $securitiesMarketWithCost = DecimalMath::add($securitiesMarketWithCost, $mkt, 2);
                    $securitiesCost = DecimalMath::add($securitiesCost, $cst, 2);
                }
                $cashSek = DecimalMath::add($cashSek, $cash, 2);
            } else {
                $mkt = '0.00';
                $cst = '0.00';
                $cash = '0.00';
                $totalVal = DecimalMath::normalize((string) ($acc['current_balance_sek'] ?? '0.00'), 2);
                $unreal = null;
                $unrealPct = null;
                $holdingsCount = 0;
                $lastUpdated = $acc['balance_as_of_date'];
                $valSource = (string) ($acc['balance_source'] ?? 'OPENING');

                $balancePension = DecimalMath::add($balancePension, $totalVal, 2);
            }

            $totalPension = DecimalMath::add($totalPension, $totalVal, 2);

            $accountsOut[] = [
                'id'                         => $aid,
                'display_name'               => (string) $acc['display_name'],
                'institution'                => (string) $acc['institution'],
                'account_number_masked'      => $acc['account_number_masked'],
                'owner_user_id'              => $acc['owner_user_id'],
                'owner_name'                 => $acc['owner_name'],
                'is_owner'                   => $isOwner,
                'is_shared_via_grant'        => !empty($acc['is_shared_via_grant']),
                'is_securities_account'      => $hasImported,
                'total_value_sek'            => $totalVal,
                'market_value_sek'           => $mkt,
                'cost_basis_sek'             => $cst,
                'cash_balance_sek'           => $cash,
                'unrealized_pnl_sek'         => $unreal,
                'unrealized_pnl_pct'         => $unrealPct,
                'holdings_count'             => $holdingsCount,
                'last_updated_date'          => $lastUpdated,
                'valuation_source'           => $valSource,
                'include_in_net_worth'       => !empty($acc['include_in_net_worth']),
                'has_plan'                   => is_array($plan),
                'pension_category'           => is_array($plan) ? (string) $plan['pension_category'] : 'OCCUPATIONAL',
                'pension_subtype'            => is_array($plan) ? (string) $plan['pension_subtype'] : ($hasImported ? 'FUND' : 'TRADITIONAL'),
                'expected_annual_return_pct' => is_array($plan) ? DecimalMath::normalize((string) $plan['expected_annual_return_pct'], 2) : '2.10',
                'payout_start_month'         => is_array($plan) && $plan['payout_start_month'] !== null ? (string) $plan['payout_start_month'] : null,
                'payout_duration_type'       => is_array($plan) ? (string) $plan['payout_duration_type'] : 'LIFETIME',
                'payout_duration_years'      => is_array($plan) && $plan['payout_duration_years'] !== null ? (int) $plan['payout_duration_years'] : null,
                'divisor_override'           => is_array($plan) && $plan['divisor_override'] !== null ? DecimalMath::normalize((string) $plan['divisor_override'], 2) : null,
                'fixed_monthly_payout_sek'   => is_array($plan) && $plan['fixed_monthly_payout_sek'] !== null ? DecimalMath::normalize((string) $plan['fixed_monthly_payout_sek'], 2) : null,
            ];

            if (DecimalMath::compare($totalVal, '0', 2) > 0) {
                $allocationByAccount[] = [
                    'account_id' => $aid,
                    'label'      => (string) $acc['display_name'],
                    'value_sek'  => (float) $totalVal,
                    'value_str'  => $totalVal,
                ];
            }
        }

        // Fördelning per tillgångsslag (deterministiskt bcmath)
        $assetClassTotals = [
            'Aktier'               => '0.00',
            'Fonder'               => '0.00',
            'ETF/Certifikat'       => '0.00',
            'Likvid'               => $cashSek,
            'Saldobaserad pension' => $balancePension,
        ];
        foreach ($holdings as $h) {
            $t = strtoupper((string) ($h['asset_type'] ?? 'STOCK'));
            $mv = DecimalMath::normalize((string) ($h['market_value_sek'] ?? '0.00'), 2);
            if ($t === 'FUND') {
                $assetClassTotals['Fonder'] = DecimalMath::add($assetClassTotals['Fonder'], $mv, 2);
            } elseif ($t === 'ETF' || $t === 'CERTIFICATE' || $t === 'BOND') {
                $assetClassTotals['ETF/Certifikat'] = DecimalMath::add($assetClassTotals['ETF/Certifikat'], $mv, 2);
            } else {
                $assetClassTotals['Aktier'] = DecimalMath::add($assetClassTotals['Aktier'], $mv, 2);
            }
        }
        $allocationByAssetClass = [];
        foreach ($assetClassTotals as $label => $valStr) {
            if (DecimalMath::compare($valStr, '0', 2) > 0) {
                $allocationByAssetClass[] = [
                    'label'     => $label,
                    'value_sek' => (float) $valStr,
                    'value_str' => $valStr,
                ];
            }
        }

        // Berika varje innehav med can_edit_isin (ägare till minst ett konto där fonden ligger)
        foreach ($holdings as &$hRef) {
            $canEditIsin = false;
            $hAccIds = is_array($hRef['account_ids'] ?? null) ? $hRef['account_ids'] : [];
            foreach ($hAccIds as $hAid) {
                if (!empty($ownerStatusByAccId[(int) $hAid])) {
                    $canEditIsin = true;
                    break;
                }
            }
            $hRef['can_edit_isin'] = $canEditIsin;
        }
        unset($hRef);

        // Historikserie över pensionskapitalet (account_balance_snapshots + per-konto investment_performance_snapshots + historisk kassa)
        $historySeries = $this->buildHistorySeries($familyId, $filteredAccounts, $accountModeById, $totalPension);

        $secUnreal = DecimalMath::compare($securitiesCost, '0', 2) > 0
            ? DecimalMath::sub($securitiesMarketWithCost, $securitiesCost, 2)
            : '0.00';
        $secUnrealPct = DecimalMath::compare($securitiesCost, '0', 2) > 0
            ? (DecimalMath::percent($secUnreal, $securitiesCost, 2) ?? '0.00')
            : '0.00';

        return [
            'filters' => [
                'owner_user_id' => $ownerUserId,
                'account_id'    => $accountId,
            ],
            'owners' => $owners,
            'kpis' => [
                'total_pension_sek'          => $totalPension,
                'securities_pension_sek'     => $securitiesMarket,
                'securities_cost_basis_sek'  => $securitiesCost,
                'securities_unrealized_sek'  => $secUnreal,
                'securities_unrealized_pct'  => $secUnrealPct,
                'balance_pension_sek'        => $balancePension,
                'cash_sek'                   => $cashSek,
                'own_account_count'          => $ownAccountCount,
                'granted_account_count'      => $grantedAccountCount,
                'total_account_count'        => count($allVisiblePension),
                'filtered_account_count'     => count($accountsOut),
            ],
            'accounts'                  => $accountsOut,
            'holdings'                  => $holdings,
            'allocation_by_account'     => $allocationByAccount,
            'allocation_by_asset_class' => $allocationByAssetClass,
            'history_series'            => $historySeries,
        ];
    }

    /**
     * Bygger en kronologisk utvecklingsserie över de valda pensionskontona
     * inklusive historisk oinvesterad likvid (cash_balance_sek) på värdepappersbaserade pensionskonton.
     * Respekterar prioritetsregeln mot dubbelräkning mellan importerade värdepapper och manuella snapshots.
     *
     * @param list<array<string, mixed>> $accounts
     * @param array<int, string> $accountModeById
     * @return array{labels: list<string>, total_sek: list<float>}
     */
    private function buildHistorySeries(int $familyId, array $accounts, array $accountModeById, string $currentTotalSek = '0.00'): array
    {
        if ($accounts === []) {
            return ['labels' => [], 'total_sek' => []];
        }

        $accIds = array_map(static fn (array $a): int => (int) $a['id'], $accounts);
        $secAccIds = array_values(array_filter(
            $accIds,
            static fn (int $aid): bool => ($accountModeById[$aid] ?? 'BALANCE') === 'SECURITIES'
        ));
        $ph = implode(',', array_fill(0, count($accIds), '?'));
        $params = array_merge([$familyId], $accIds);

        /** @var array<int, array<string, string>> $balanceByAcc */
        $balanceByAcc = [];
        /** @var array<int, array<string, string>> $secPerfByAcc */
        $secPerfByAcc = [];
        /** @var array<int, array<string, string>> $cashTimeline */
        $cashTimeline = [];
        $allDates = [];

        // 1. Manuella/importerade saldosnapshots för saldobaserade konton
        try {
            $bStmt = $this->pdo->prepare(
                "SELECT account_id, snapshot_date, balance_sek
                 FROM account_balance_snapshots
                 WHERE family_id = ? AND account_id IN ({$ph})
                 ORDER BY snapshot_date ASC, id ASC"
            );
            $bStmt->execute($params);
            foreach ($bStmt->fetchAll() ?: [] as $r) {
                $aid = (int) $r['account_id'];
                if (($accountModeById[$aid] ?? 'BALANCE') === 'SECURITIES') {
                    continue;
                }
                $dt = (string) $r['snapshot_date'];
                $balanceByAcc[$aid][$dt] = DecimalMath::normalize((string) $r['balance_sek'], 2);
                $allDates[$dt] = true;
            }
        } catch (Throwable) {
        }

        // 2. Per-konto portföljsnapshots för värdepappersbaserade konton
        if ($secAccIds !== [] && CorporateActionEngine::hasTable($this->pdo, 'investment_performance_snapshots')) {
            try {
                $pStmt = $this->pdo->prepare(
                    "SELECT account_id, snapshot_date, total_market_value_sek
                     FROM investment_performance_snapshots
                     WHERE family_id = ? AND account_id IN ({$ph})
                     ORDER BY snapshot_date ASC, id ASC"
                );
                $pStmt->execute($params);
                foreach ($pStmt->fetchAll() ?: [] as $r) {
                    $aid = (int) $r['account_id'];
                    if (($accountModeById[$aid] ?? 'BALANCE') !== 'SECURITIES') {
                        continue;
                    }
                    $dt = (string) $r['snapshot_date'];
                    $secPerfByAcc[$aid][$dt] = DecimalMath::normalize((string) $r['total_market_value_sek'], 2);
                    $allDates[$dt] = true;
                }
            } catch (Throwable) {
            }
        }

        // 3. Historisk kassa (likvid) per värdepappersbaserat pensionskonto (ignorerar karantänrader)
        if ($secAccIds !== [] && CorporateActionEngine::hasTable($this->pdo, 'investment_transactions')) {
            try {
                $calc = (new CorporateActionEngine($this->pdo))->recalculateForFamily($familyId, false);
                $rawCash = is_array($calc['account_cash_timeline'] ?? null) ? $calc['account_cash_timeline'] : [];
                foreach ($secAccIds as $secAid) {
                    if (!isset($rawCash[$secAid]) || !is_array($rawCash[$secAid])) {
                        continue;
                    }
                    foreach ($rawCash[$secAid] as $dtKey => $balStr) {
                        $dt = (string) $dtKey;
                        $cashTimeline[$secAid][$dt] = DecimalMath::normalize((string) $balStr, 2);
                        $allDates[$dt] = true;
                    }
                }
            } catch (Throwable) {
            }
        }

        $today = date('Y-m-d');
        $currentTotalNorm = DecimalMath::normalize($currentTotalSek, 2);

        if ($allDates === []) {
            if (DecimalMath::compare($currentTotalNorm, '0.00', 2) > 0) {
                return [
                    'labels'    => [$today],
                    'total_sek' => [(float) $currentTotalNorm],
                ];
            }
            return ['labels' => [], 'total_sek' => []];
        }

        $sortedDates = array_keys($allDates);
        sort($sortedDates);
        // Begränsa till max 60 punkter (nyaste); resolveTimelineUpToDate() bevarar äldre snapshots/kassa via forward-fill
        if (count($sortedDates) > 60) {
            $sortedDates = array_slice($sortedDates, -60);
        }

        $labels = [];
        $totals = [];
        $lastComputedSum = '0.00';
        foreach ($sortedDates as $dt) {
            $sum = '0.00';
            foreach ($accIds as $aid) {
                if (($accountModeById[$aid] ?? 'BALANCE') === 'SECURITIES') {
                    $secVal = $this->resolveTimelineUpToDate($secPerfByAcc[$aid] ?? [], $dt);
                    $cashVal = $this->resolveTimelineUpToDate($cashTimeline[$aid] ?? [], $dt);
                    $accVal = DecimalMath::add($secVal, $cashVal, 2);
                } else {
                    $accVal = $this->resolveTimelineUpToDate($balanceByAcc[$aid] ?? [], $dt);
                }
                $sum = DecimalMath::add($sum, $accVal, 2);
            }
            $labels[] = $dt;
            $totals[] = (float) $sum;
            $lastComputedSum = $sum;
        }

        // Säkerställ att sista datapunkten matchar nuvarande summa (värdepapper + likvid + saldobaserade konton)
        if ($labels !== [] && DecimalMath::compare($lastComputedSum, $currentTotalNorm, 2) !== 0) {
            $lastIdx = count($labels) - 1;
            if ($labels[$lastIdx] === $today) {
                $totals[$lastIdx] = (float) $currentTotalNorm;
            } elseif ($labels[$lastIdx] < $today) {
                $labels[] = $today;
                $totals[] = (float) $currentTotalNorm;
                if (count($labels) > 60) {
                    $labels = array_slice($labels, -60);
                    $totals = array_slice($totals, -60);
                }
            }
        }

        return [
            'labels'    => $labels,
            'total_sek' => $totals,
        ];
    }

    /**
     * Hämtar senaste värdet med datum <= $targetDate (deterministisk forward-fill).
     *
     * @param array<string, string> $timeline
     */
    private function resolveTimelineUpToDate(array $timeline, string $targetDate): string
    {
        if ($timeline === []) {
            return '0.00';
        }
        $bestDate = null;
        $bestVal = '0.00';
        foreach ($timeline as $dt => $val) {
            $d = (string) $dt;
            if ($d <= $targetDate && ($bestDate === null || $d > $bestDate)) {
                $bestDate = $d;
                $bestVal = DecimalMath::normalize((string) $val, 2);
            }
        }
        return $bestVal;
    }
}
