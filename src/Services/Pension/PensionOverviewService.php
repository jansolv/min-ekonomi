<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Pension;

use DateTimeImmutable;
use InvalidArgumentException;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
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
 * Prestandaarkitektur (v2.20.9):
 * - Batchar alla konton, saldosnapshots, pensionsplaner och fondvärderingar med `IN (...)`
 *   (undviker dubbel PortfolioOverviewService-körning via AccountService::listAccounts()).
 * - Bygger historikserien för `Kapitalutveckling (SEK)` i O(D × A) med running pointers.
 * - Exponerar lättviktig `getCurrentAccountBalances()` för `PensionPayoutProjectionService`
 *   (0 historikserier, 0 frågor mot `investment_performance_snapshots`).
 */
final class PensionOverviewService
{
    public const VALID_PERIODS = ['1M', '3M', '6M', 'YTD', '1Y', '3Y', 'ALL', 'CUSTOM'];

    private const CATEGORY_LABELS = [
        'PUBLIC'       => 'Allmän pension',
        'OCCUPATIONAL' => 'Tjänstepension',
        'PRIVATE'      => 'Privat pension',
        'UNCLASSIFIED' => 'Ej kategoriserad',
    ];

    private ?PDO $injectedPdo;
    private AccountVisibilityService $visibility;

    public function __construct(?PDO $pdo = null)
    {
        $this->injectedPdo = $pdo;
        $this->visibility = new AccountVisibilityService($this->injectedPdo);
    }

    /**
     * Hämtar alltid en levande PDO-anslutning (SQLite-test-PDO behålls; MySQL via Database::ensureAlive()).
     */
    private function db(): PDO
    {
        return Database::resolveLive($this->injectedPdo);
    }

    public static function normalizePeriod(?string $raw): string
    {
        $p = strtoupper(trim((string) ($raw ?? 'ALL')));
        return match ($p) {
            '1M', '3M', '6M', 'YTD', '1Y', '3Y', 'ALL', 'CUSTOM' => $p,
            '1Å', '1AR'                                         => '1Y',
            '3Å', '3AR'                                         => '3Y',
            'ALLT'                                              => 'ALL',
            'EGET'                                              => 'CUSTOM',
            default                                             => 'ALL',
        };
    }

    private static function validateIsoDate(?string $raw, string $fieldLabel): ?string
    {
        if ($raw === null) {
            return null;
        }
        $d = trim($raw);
        if ($d === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) !== 1) {
            throw new InvalidArgumentException("Ogiltigt {$fieldLabel}. Ange datum i formatet YYYY-MM-DD.");
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException("Ogiltigt {$fieldLabel}: {$d}.");
        }
        return $d;
    }

    /**
     * Lättviktig, batchad hämtningsmetod för aktuella pensionssaldon per synligt konto
     * utan historikserier eller detaljerad innehavstabell (används av PensionPayoutProjectionService).
     *
     * @return array{owners: list<array<string, mixed>>, accounts: list<array<string, mixed>>}
     */
    public function getCurrentAccountBalances(
        int $familyId,
        int $userId,
        ?int $ownerUserId = null,
        bool $ownOnly = false
    ): array {
        $allVisiblePension = $this->loadVisiblePensionAccountsFast($familyId, $userId);
        if ($ownOnly) {
            $allVisiblePension = array_values(array_filter(
                $allVisiblePension,
                static fn (array $a): bool => !empty($a['is_owner']) && (int) ($a['owner_user_id'] ?? 0) === $userId
            ));
            $ownerUserId = $userId;
        }
        $meta = $this->buildOwnerListAndFilter($allVisiblePension, $userId, $ownerUserId, null);
        $owners = $meta['owners'];
        $filteredAccounts = $meta['filtered'];
        $filteredIds = array_map(static fn (array $a): int => (int) $a['id'], $filteredAccounts);

        $plansByAccId = $this->loadPensionPlansBatch($familyId, $filteredIds);
        $activity = $this->detectAccountActivity($familyId, $filteredIds);
        $txIdSet = array_flip($activity['tx_ids']);
        $posOnlyIds = array_values(array_filter(
            $activity['pos_ids'],
            static fn (int $aid): bool => !isset($txIdSet[$aid])
        ));

        // 1. Rena fond-snapshot-konton (utan investment_transactions): snabb batchad värdering
        $snapshotTotals = $posOnlyIds !== []
            ? $this->computePositionSnapshotTotalsBatch($familyId, $posOnlyIds)
            : [];

        // 2. Konton med investment_transactions (t.ex. Avanza): exakt värdering via PortfolioOverviewService
        $portfolioByAcc = [];
        if ($activity['tx_ids'] !== []) {
            try {
                $po = (new PortfolioOverviewService($this->db()))->getOverview(
                    $familyId,
                    null,
                    false,
                    'ACTIVE',
                    $userId,
                    'only',
                    $activity['tx_ids']
                );
                foreach ($po['accounts_matrix'] ?? [] as $m) {
                    $portfolioByAcc[(int) $m['id']] = $m;
                }
            } catch (Throwable) {
                $portfolioByAcc = [];
            }
        }

        $accountsOut = [];
        foreach ($filteredAccounts as $acc) {
            $aid = (int) $acc['id'];
            $isOwner = !empty($acc['is_owner']);
            $plan = $plansByAccId[$aid] ?? null;

            $hasImported = false;
            $totalVal = DecimalMath::normalize((string) ($acc['current_balance_sek'] ?? '0.00'), 2);
            if (isset($portfolioByAcc[$aid]) && !empty($portfolioByAcc[$aid]['has_imported_data'])) {
                $hasImported = true;
                $totalVal = DecimalMath::normalize((string) ($portfolioByAcc[$aid]['total_value_sek'] ?? '0.00'), 2);
            } elseif (array_key_exists($aid, $snapshotTotals)) {
                $hasImported = true;
                $totalVal = $snapshotTotals[$aid];
            }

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
                'has_plan'                   => is_array($plan),
                'pension_category'           => is_array($plan) ? (string) $plan['pension_category'] : 'OCCUPATIONAL',
                'pension_subtype'            => is_array($plan) ? (string) $plan['pension_subtype'] : ($hasImported ? 'FUND' : 'TRADITIONAL'),
                'expected_annual_return_pct' => is_array($plan) ? DecimalMath::normalize((string) $plan['expected_annual_return_pct'], 2) : '2.10',
                'payout_start_month'         => is_array($plan) && $plan['payout_start_month'] !== null ? (string) $plan['payout_start_month'] : null,
                'payout_duration_type'       => is_array($plan) ? (string) $plan['payout_duration_type'] : 'LIFETIME',
                'payout_duration_years'      => is_array($plan) && $plan['payout_duration_years'] !== null ? (int) $plan['payout_duration_years'] : null,
                'divisor_override'           => is_array($plan) && $plan['divisor_override'] !== null ? DecimalMath::normalize((string) $plan['divisor_override'], 2) : null,
                'fixed_monthly_payout_sek'   => is_array($plan) && $plan['fixed_monthly_payout_sek'] !== null ? DecimalMath::normalize((string) $plan['fixed_monthly_payout_sek'], 2) : null,
                'is_tax_free_payout'         => is_array($plan) && !empty($plan['is_tax_free_payout']),
                'contribution_mode'          => is_array($plan) && !empty($plan['contribution_mode']) ? strtoupper((string) $plan['contribution_mode']) : 'NONE',
                'contribution_monthly_sek'   => is_array($plan) && isset($plan['contribution_monthly_sek']) && $plan['contribution_monthly_sek'] !== null ? DecimalMath::normalize((string) $plan['contribution_monthly_sek'], 2) : null,
                'contribution_salary_pct'    => is_array($plan) && isset($plan['contribution_salary_pct']) && $plan['contribution_salary_pct'] !== null ? DecimalMath::normalize((string) $plan['contribution_salary_pct'], 3) : null,
                'contribution_end_month'     => is_array($plan) && isset($plan['contribution_end_month']) && $plan['contribution_end_month'] !== null && $plan['contribution_end_month'] !== '' ? (string) $plan['contribution_end_month'] : null,
                'target_monthly_pension_sek' => is_array($plan) && isset($plan['target_monthly_pension_sek']) && $plan['target_monthly_pension_sek'] !== null ? DecimalMath::normalize((string) $plan['target_monthly_pension_sek'], 2) : null,
                'payout_schedule'            => is_array($plan) ? PensionPayoutProjectionService::decodePayoutSchedule($plan['payout_schedule_json'] ?? null) : [],
                'capital_fee_pct'            => is_array($plan) && isset($plan['capital_fee_pct']) && $plan['capital_fee_pct'] !== null ? DecimalMath::normalize((string) $plan['capital_fee_pct'], 3) : '0.000',
                'fixed_annual_fee_sek'       => is_array($plan) && isset($plan['fixed_annual_fee_sek']) && $plan['fixed_annual_fee_sek'] !== null ? DecimalMath::normalize((string) $plan['fixed_annual_fee_sek'], 2) : '0.00',
                'has_repayment_protection'   => is_array($plan) && array_key_exists('has_repayment_protection', $plan) ? ((int) $plan['has_repayment_protection'] !== 0) : true,
                'forecast_rate_pct'          => is_array($plan) && isset($plan['forecast_rate_pct']) && $plan['forecast_rate_pct'] !== null && $plan['forecast_rate_pct'] !== '' ? DecimalMath::normalize((string) $plan['forecast_rate_pct'], 2) : null,
                'guaranteed_monthly_sek'     => is_array($plan) && isset($plan['guaranteed_monthly_sek']) && $plan['guaranteed_monthly_sek'] !== null && $plan['guaranteed_monthly_sek'] !== '' ? DecimalMath::normalize((string) $plan['guaranteed_monthly_sek'], 2) : null,
                'payout_events'              => is_array($plan) ? PensionPayoutProjectionService::decodePayoutEvents($plan['payout_events_json'] ?? null) : [],
            ];
        }

        return [
            'owners'   => $owners,
            'accounts' => $accountsOut,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getOverview(
        int $familyId,
        int $userId,
        ?int $ownerUserId = null,
        ?int $accountId = null,
        string $period = 'ALL',
        ?string $fromDate = null,
        ?string $toDate = null
    ): array {
        $normPeriod = self::normalizePeriod($period);
        $validFrom = self::validateIsoDate($fromDate, 'från-datum');
        $validTo = self::validateIsoDate($toDate, 'till-datum');
        if ($validFrom !== null && $validTo !== null && $validFrom > $validTo) {
            throw new InvalidArgumentException('Från-datum får inte vara efter till-datum.');
        }

        $allVisiblePension = $this->loadVisiblePensionAccountsFast($familyId, $userId);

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

        $meta = $this->buildOwnerListAndFilter($allVisiblePension, $userId, $ownerUserId, $accountId);
        $owners = $meta['owners'];
        $ownAccountCount = $meta['own_count'];
        $grantedAccountCount = $meta['granted_count'];
        $filteredAccounts = $meta['filtered'];
        $filteredIds = array_map(static fn (array $a): int => (int) $a['id'], $filteredAccounts);

        // Detektera vilka konton som faktiskt har värdepappersdata (undviker onödig portföljberäkning)
        $activity = $this->detectAccountActivity($familyId, $filteredIds);
        $secCandidateIds = array_values(array_unique(array_merge($activity['tx_ids'], $activity['pos_ids'])));

        $portfolioByAcc = [];
        $holdings = [];
        if ($secCandidateIds !== []) {
            try {
                $po = (new PortfolioOverviewService($this->db()))->getOverview(
                    $familyId,
                    $accountId,
                    false,
                    'ACTIVE',
                    $userId,
                    'only',
                    $secCandidateIds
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

        $plansByAccId = $this->loadPensionPlansBatch($familyId, $filteredIds);

        $ownerStatusByAccId = [];
        $accountModeById = [];
        $categoryTotals = [
            'PUBLIC'       => '0.00',
            'OCCUPATIONAL' => '0.00',
            'PRIVATE'      => '0.00',
            'UNCLASSIFIED' => '0.00',
        ];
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

            $planCatKey = 'UNCLASSIFIED';
            if (is_array($plan)) {
                $rawCat = strtoupper(trim((string) ($plan['pension_category'] ?? '')));
                $planCatKey = in_array($rawCat, ['PUBLIC', 'OCCUPATIONAL', 'PRIVATE'], true) ? $rawCat : 'UNCLASSIFIED';
            }
            $categoryTotals[$planCatKey] = DecimalMath::add($categoryTotals[$planCatKey], $totalVal, 2);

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
                'is_tax_free_payout'         => is_array($plan) && !empty($plan['is_tax_free_payout']),
                'contribution_mode'          => is_array($plan) && !empty($plan['contribution_mode']) ? strtoupper((string) $plan['contribution_mode']) : 'NONE',
                'contribution_monthly_sek'   => is_array($plan) && isset($plan['contribution_monthly_sek']) && $plan['contribution_monthly_sek'] !== null ? DecimalMath::normalize((string) $plan['contribution_monthly_sek'], 2) : null,
                'contribution_salary_pct'    => is_array($plan) && isset($plan['contribution_salary_pct']) && $plan['contribution_salary_pct'] !== null ? DecimalMath::normalize((string) $plan['contribution_salary_pct'], 3) : null,
                'contribution_end_month'     => is_array($plan) && isset($plan['contribution_end_month']) && $plan['contribution_end_month'] !== null && $plan['contribution_end_month'] !== '' ? (string) $plan['contribution_end_month'] : null,
                'target_monthly_pension_sek' => is_array($plan) && isset($plan['target_monthly_pension_sek']) && $plan['target_monthly_pension_sek'] !== null ? DecimalMath::normalize((string) $plan['target_monthly_pension_sek'], 2) : null,
                'payout_schedule'            => is_array($plan) ? PensionPayoutProjectionService::decodePayoutSchedule($plan['payout_schedule_json'] ?? null) : [],
                'capital_fee_pct'            => is_array($plan) && isset($plan['capital_fee_pct']) && $plan['capital_fee_pct'] !== null ? DecimalMath::normalize((string) $plan['capital_fee_pct'], 3) : '0.000',
                'fixed_annual_fee_sek'       => is_array($plan) && isset($plan['fixed_annual_fee_sek']) && $plan['fixed_annual_fee_sek'] !== null ? DecimalMath::normalize((string) $plan['fixed_annual_fee_sek'], 2) : '0.00',
                'has_repayment_protection'   => is_array($plan) && array_key_exists('has_repayment_protection', $plan) ? ((int) $plan['has_repayment_protection'] !== 0) : true,
                'forecast_rate_pct'          => is_array($plan) && isset($plan['forecast_rate_pct']) && $plan['forecast_rate_pct'] !== null && $plan['forecast_rate_pct'] !== '' ? DecimalMath::normalize((string) $plan['forecast_rate_pct'], 2) : null,
                'guaranteed_monthly_sek'     => is_array($plan) && isset($plan['guaranteed_monthly_sek']) && $plan['guaranteed_monthly_sek'] !== null && $plan['guaranteed_monthly_sek'] !== '' ? DecimalMath::normalize((string) $plan['guaranteed_monthly_sek'], 2) : null,
                'payout_events'              => is_array($plan) ? PensionPayoutProjectionService::decodePayoutEvents($plan['payout_events_json'] ?? null) : [],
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
                    'label'      => $label,
                    'amount_sek' => $valStr,
                    'value_sek'  => (float) $valStr,
                    'value_str'  => $valStr,
                    'share_pct'  => DecimalMath::compare($totalPension, '0', 2) > 0
                        ? (DecimalMath::percent($valStr, $totalPension, 2) ?? '0.00')
                        : '0.00',
                ];
            }
        }

        // Fördelning per pensionskategori (deterministiskt bcmath, matchar total_pension_sek exakt)
        $allocationByCategory = [];
        foreach (['PUBLIC', 'OCCUPATIONAL', 'PRIVATE', 'UNCLASSIFIED'] as $catKey) {
            $amtStr = $categoryTotals[$catKey] ?? '0.00';
            if (DecimalMath::compare($amtStr, '0', 2) > 0) {
                $allocationByCategory[] = [
                    'key'        => $catKey,
                    'label'      => self::CATEGORY_LABELS[$catKey],
                    'amount_sek' => $amtStr,
                    'value_sek'  => (float) $amtStr,
                    'share_pct'  => DecimalMath::compare($totalPension, '0', 2) > 0
                        ? (DecimalMath::percent($amtStr, $totalPension, 2) ?? '0.00')
                        : '0.00',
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

        // Historikserie över pensionskapitalet (O(D × A) med running pointers)
        $historySeries = $this->buildHistorySeries(
            $familyId,
            $filteredAccounts,
            $accountModeById,
            $activity['tx_ids'],
            $totalPension,
            $normPeriod,
            $validFrom,
            $validTo
        );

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
                'period'        => $normPeriod,
                'from_date'     => $historySeries['from_date'],
                'to_date'       => $historySeries['to_date'],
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
            'allocation_by_category'    => $allocationByCategory,
            'history_series'            => $historySeries,
        ];
    }

    /**
     * Batchad, snabb inläsning av synliga aktiva PENSION-konton (3 frågor max).
     * Undviker AccountService::listAccounts() som annars kör hela familjens portföljberäkning i onödan.
     *
     * @return list<array<string, mixed>>
     */
    private function loadVisiblePensionAccountsFast(int $familyId, int $userId): array
    {
        $visibleIds = $this->visibility->getVisibleAccountIds($familyId, $userId, 'only', false);
        if ($visibleIds === []) {
            return [];
        }

        $hasOwner = $this->visibility->hasOwnerColumn();
        $ownerSelect = $hasOwner
            ? 'a.owner_user_id, u.display_name AS owner_display_name, u.email AS owner_email,'
            : 'NULL AS owner_user_id, NULL AS owner_display_name, NULL AS owner_email,';
        $ownerJoin = $hasOwner ? 'LEFT JOIN users u ON u.id = a.owner_user_id' : '';
        $ph = implode(',', array_fill(0, count($visibleIds), '?'));

        $stmt = $this->db()->prepare(
            "SELECT a.id, a.family_id, a.account_category, {$ownerSelect}
                    a.institution, a.display_name, a.account_number_masked,
                    a.opening_balance_sek, a.opening_balance_date, a.include_in_net_worth
             FROM accounts a
             {$ownerJoin}
             WHERE a.family_id = ? AND a.id IN ({$ph}) AND a.is_active = 1
             ORDER BY a.display_name ASC, a.id ASC"
        );
        $stmt->execute(array_merge([$familyId], $visibleIds));
        $rows = $stmt->fetchAll() ?: [];
        if ($rows === []) {
            return [];
        }

        // Batcha senaste saldosnapshot per konto (1 fråga totalt, inga korrelerade subqueries)
        $latestSnap = [];
        try {
            $accIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $sPh = implode(',', array_fill(0, count($accIds), '?'));
            $sStmt = $this->db()->prepare(
                "SELECT account_id, snapshot_date, balance_sek, source
                 FROM account_balance_snapshots
                 WHERE family_id = ? AND account_id IN ({$sPh})
                 ORDER BY snapshot_date DESC, id DESC"
            );
            $sStmt->execute(array_merge([$familyId], $accIds));
            foreach ($sStmt->fetchAll() ?: [] as $sr) {
                $sid = (int) $sr['account_id'];
                if (!isset($latestSnap[$sid])) {
                    $latestSnap[$sid] = $sr;
                }
            }
        } catch (Throwable) {
            $latestSnap = [];
        }

        $out = [];
        foreach ($rows as $row) {
            $aid = (int) $row['id'];
            $ownerUid = $row['owner_user_id'] !== null ? (int) $row['owner_user_id'] : null;
            $ownerName = $row['owner_display_name'] !== null && trim((string) $row['owner_display_name']) !== ''
                ? trim((string) $row['owner_display_name'])
                : ($row['owner_email'] !== null ? (string) $row['owner_email'] : null);
            $snap = $latestSnap[$aid] ?? null;
            if (is_array($snap)) {
                $currentBalance = DecimalMath::normalize((string) $snap['balance_sek'], 2);
                $asOfDate = (string) $snap['snapshot_date'];
                $source = (string) ($snap['source'] ?? 'MANUAL');
            } else {
                $currentBalance = DecimalMath::normalize((string) ($row['opening_balance_sek'] ?? '0.00'), 2);
                $asOfDate = $row['opening_balance_date'] !== null ? (string) $row['opening_balance_date'] : null;
                $source = 'OPENING';
            }

            $out[] = [
                'id'                    => $aid,
                'account_category'      => (string) $row['account_category'],
                'owner_user_id'         => $ownerUid,
                'owner_name'            => $ownerName,
                'is_owner'              => $ownerUid !== null && $ownerUid === $userId,
                'is_shared_via_grant'   => $ownerUid !== null && $ownerUid !== $userId,
                'institution'           => (string) $row['institution'],
                'display_name'          => (string) $row['display_name'],
                'account_number_masked' => $row['account_number_masked'] !== null ? (string) $row['account_number_masked'] : null,
                'current_balance_sek'   => $currentBalance,
                'balance_as_of_date'    => $asOfDate,
                'balance_source'        => $source,
                'include_in_net_worth'  => (int) ($row['include_in_net_worth'] ?? 1) === 1,
            ];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $allVisiblePension
     * @return array{owners: list<array<string, mixed>>, own_count: int, granted_count: int, filtered: list<array<string, mixed>>}
     */
    private function buildOwnerListAndFilter(
        array $allVisiblePension,
        int $userId,
        ?int $ownerUserId,
        ?int $accountId
    ): array {
        $ownerMap = [];
        $ownAccountCount = 0;
        $grantedAccountCount = 0;
        $filteredAccounts = [];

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

            if ($ownerUserId !== null && $ownerUserId > 0 && $oId !== $ownerUserId) {
                continue;
            }
            if ($accountId !== null && $accountId > 0 && (int) $acc['id'] !== $accountId) {
                continue;
            }
            $filteredAccounts[] = $acc;
        }

        $owners = array_values($ownerMap);
        usort($owners, static function (array $a, array $b): int {
            if ($a['is_self'] !== $b['is_self']) {
                return $a['is_self'] ? -1 : 1;
            }
            return strcasecmp((string) $a['display_name'], (string) $b['display_name']);
        });

        return [
            'owners'        => $owners,
            'own_count'     => $ownAccountCount,
            'granted_count' => $grantedAccountCount,
            'filtered'      => $filteredAccounts,
        ];
    }

    /**
     * @param list<int> $accountIds
     * @return array<int, array<string, mixed>>
     */
    private function loadPensionPlansBatch(int $familyId, array $accountIds): array
    {
        if ($accountIds === [] || !CorporateActionEngine::hasTable($this->db(), 'pension_account_plans')) {
            return [];
        }
        $plansByAccId = [];
        try {
            $hasExtendedCols = CorporateActionEngine::hasColumn($this->db(), 'pension_account_plans', 'is_tax_free_payout');
            $hasScheduleCol = CorporateActionEngine::hasColumn($this->db(), 'pension_account_plans', 'payout_schedule_json');
            $hasCalcCols = CorporateActionEngine::hasColumn($this->db(), 'pension_account_plans', 'capital_fee_pct');
            $extraSelect = $hasExtendedCols
                ? ', is_tax_free_payout, contribution_mode, contribution_monthly_sek, contribution_salary_pct, contribution_end_month, target_monthly_pension_sek'
                : '';
            if ($hasScheduleCol) {
                $extraSelect .= ', payout_schedule_json';
            }
            if ($hasCalcCols) {
                $extraSelect .= ', capital_fee_pct, fixed_annual_fee_sek, has_repayment_protection, forecast_rate_pct, guaranteed_monthly_sek, payout_events_json';
            }
            $ph = implode(',', array_fill(0, count($accountIds), '?'));
            $stmt = $this->db()->prepare(
                "SELECT account_id, pension_category, pension_subtype, expected_annual_return_pct,
                        payout_start_month, payout_duration_type, payout_duration_years,
                        divisor_override, fixed_monthly_payout_sek{$extraSelect}
                 FROM pension_account_plans
                 WHERE family_id = ? AND account_id IN ({$ph})"
            );
            $stmt->execute(array_merge([$familyId], $accountIds));
            foreach ($stmt->fetchAll() ?: [] as $pl) {
                $plansByAccId[(int) $pl['account_id']] = $pl;
            }
        } catch (Throwable) {
            return [];
        }
        return $plansByAccId;
    }

    /**
     * Batchad kontroll av vilka pensionskonton som har rader i investment_transactions eller position_snapshots.
     *
     * @param list<int> $accountIds
     * @return array{tx_ids: list<int>, pos_ids: list<int>}
     */
    private function detectAccountActivity(int $familyId, array $accountIds): array
    {
        if ($accountIds === []) {
            return ['tx_ids' => [], 'pos_ids' => []];
        }
        $ph = implode(',', array_fill(0, count($accountIds), '?'));
        $params = array_merge([$familyId], $accountIds);
        $txIds = [];
        $posIds = [];

        if (CorporateActionEngine::hasTable($this->db(), 'investment_transactions')) {
            try {
                $stmt = $this->db()->prepare(
                    "SELECT DISTINCT account_id FROM investment_transactions
                     WHERE family_id = ? AND account_id IN ({$ph}) AND is_quarantined = 0"
                );
                $stmt->execute($params);
                foreach ($stmt->fetchAll() ?: [] as $r) {
                    $txIds[] = (int) $r['account_id'];
                }
            } catch (Throwable) {
            }
        }

        if (CorporateActionEngine::hasTable($this->db(), 'position_snapshots')) {
            try {
                $stmt = $this->db()->prepare(
                    "SELECT DISTINCT account_id FROM position_snapshots
                     WHERE family_id = ? AND account_id IN ({$ph})"
                );
                $stmt->execute($params);
                foreach ($stmt->fetchAll() ?: [] as $r) {
                    $posIds[] = (int) $r['account_id'];
                }
            } catch (Throwable) {
            }
        }

        return ['tx_ids' => $txIds, 'pos_ids' => $posIds];
    }

    /**
     * Snabb batchad värdering för rena fond-snapshot-konton (utan investment_transactions).
     * Matchar PortfolioOverviewService:s värderingsprioritet:
     *   1. senaste daily_prices (> 0) * qty * fx
     *   2. position_snapshots.market_value_sek (> 0)
     *   3. position_snapshots.market_price_native (> 0) * qty * fx
     *
     * @param list<int> $posOnlyAccountIds
     * @return array<int, string>
     */
    private function computePositionSnapshotTotalsBatch(int $familyId, array $posOnlyAccountIds): array
    {
        if ($posOnlyAccountIds === [] || !CorporateActionEngine::hasTable($this->db(), 'position_snapshots')) {
            return [];
        }

        $ph = implode(',', array_fill(0, count($posOnlyAccountIds), '?'));
        $stmt = $this->db()->prepare(
            "SELECT ps.account_id, ps.family_asset_id, ps.snapshot_date,
                    ps.quantity, ps.market_price_native, ps.fx_rate, ps.market_value_sek,
                    fa.global_asset_id, fa.currency
             FROM position_snapshots ps
             LEFT JOIN family_assets fa ON fa.id = ps.family_asset_id AND fa.family_id = ps.family_id
             WHERE ps.family_id = ? AND ps.account_id IN ({$ph})
             ORDER BY ps.snapshot_date DESC, ps.id DESC"
        );
        $stmt->execute(array_merge([$familyId], $posOnlyAccountIds));
        $rows = $stmt->fetchAll() ?: [];
        if ($rows === []) {
            return [];
        }

        $latestByKey = [];
        $gids = [];
        $currencies = [];
        foreach ($rows as $r) {
            $key = ((int) $r['account_id']) . ':' . ((int) $r['family_asset_id']);
            if (isset($latestByKey[$key])) {
                continue;
            }
            $latestByKey[$key] = $r;
            if ($r['global_asset_id'] !== null && (int) $r['global_asset_id'] > 0) {
                $gids[(int) $r['global_asset_id']] = true;
            }
            $c = strtoupper(trim((string) ($r['currency'] ?? 'SEK')));
            if ($c !== '' && $c !== 'SEK') {
                $currencies[$c] = true;
            }
        }

        // Batcha senaste daily_prices per global_asset_id
        $latestPrices = [];
        if ($gids !== [] && CorporateActionEngine::hasTable($this->db(), 'daily_prices')) {
            try {
                $gidList = array_keys($gids);
                $gPh = implode(',', array_fill(0, count($gidList), '?'));
                $dpStmt = $this->db()->prepare(
                    "SELECT global_asset_id, close_price, currency
                     FROM daily_prices
                     WHERE global_asset_id IN ({$gPh}) AND (close_price + 0) > 0
                     ORDER BY price_date DESC, id DESC"
                );
                $dpStmt->execute($gidList);
                foreach ($dpStmt->fetchAll() ?: [] as $dp) {
                    $gid = (int) $dp['global_asset_id'];
                    if (!isset($latestPrices[$gid])) {
                        $latestPrices[$gid] = $dp;
                        $pCcy = strtoupper(trim((string) ($dp['currency'] ?? 'SEK')));
                        if ($pCcy !== '' && $pCcy !== 'SEK') {
                            $currencies[$pCcy] = true;
                        }
                    }
                }
            } catch (Throwable) {
            }
        }

        // Batcha senaste fx_rates mot SEK
        $latestFx = ['SEK' => '1.000000'];
        if ($currencies !== [] && CorporateActionEngine::hasTable($this->db(), 'fx_rates')) {
            try {
                $ccyList = array_keys($currencies);
                $cPh = implode(',', array_fill(0, count($ccyList), '?'));
                $fxStmt = $this->db()->prepare(
                    "SELECT base_currency, rate
                     FROM fx_rates
                     WHERE base_currency IN ({$cPh}) AND quote_currency = 'SEK' AND (rate + 0) > 0
                     ORDER BY rate_date DESC, id DESC"
                );
                $fxStmt->execute($ccyList);
                foreach ($fxStmt->fetchAll() ?: [] as $fx) {
                    $bc = strtoupper(trim((string) $fx['base_currency']));
                    if (!isset($latestFx[$bc])) {
                        $latestFx[$bc] = DecimalMath::normalize((string) $fx['rate'], 6);
                    }
                }
            } catch (Throwable) {
            }
        }

        $totals = [];
        foreach ($latestByKey as $r) {
            $aid = (int) $r['account_id'];
            if (!isset($totals[$aid])) {
                $totals[$aid] = '0.00';
            }
            $qty = DecimalMath::normalize((string) ($r['quantity'] ?? '0'), 6);
            if (DecimalMath::compare($qty, CorporateActionEngine::DUST_THRESHOLD, 6) <= 0) {
                continue;
            }
            $gid = $r['global_asset_id'] !== null ? (int) $r['global_asset_id'] : 0;
            $assetCcy = strtoupper(trim((string) ($r['currency'] ?? 'SEK'))) ?: 'SEK';
            $valSek = '0.00';

            if ($gid > 0 && isset($latestPrices[$gid])) {
                $dp = $latestPrices[$gid];
                $pCcy = strtoupper(trim((string) ($dp['currency'] ?? $assetCcy))) ?: $assetCcy;
                $fx = $pCcy === 'SEK' ? '1.000000' : ($latestFx[$pCcy] ?? ($latestFx[$assetCcy] ?? '1.000000'));
                $valSek = DecimalMath::mul(DecimalMath::mul($qty, (string) $dp['close_price'], 6), $fx, 2);
            } else {
                $snapMkt = DecimalMath::normalize((string) ($r['market_value_sek'] ?? '0'), 2);
                if (DecimalMath::compare($snapMkt, '0', 2) > 0) {
                    $valSek = $snapMkt;
                } else {
                    $mp = DecimalMath::normalize((string) ($r['market_price_native'] ?? '0'), 6);
                    if (DecimalMath::compare($mp, '0', 6) > 0) {
                        $fx = $assetCcy === 'SEK'
                            ? '1.000000'
                            : DecimalMath::normalize((string) ($r['fx_rate'] ?? ($latestFx[$assetCcy] ?? '1.000000')), 6);
                        if (DecimalMath::compare($fx, '0', 6) <= 0) {
                            $fx = $latestFx[$assetCcy] ?? '1.000000';
                        }
                        $valSek = DecimalMath::mul(DecimalMath::mul($qty, $mp, 6), $fx, 2);
                    }
                }
            }

            $totals[$aid] = bcadd($totals[$aid], $valSek, 2);
        }

        return $totals;
    }

    /**
     * Bygger en kronologisk utvecklingsserie över de valda pensionskontona i O(D × A)
     * med running pointers (en monoton pekare per konto — aldrig linjär omskanning per datum).
     *
     * @param list<array<string, mixed>> $accounts
     * @param array<int, string> $accountModeById
     * @param list<int> $txAccountIds
     * @return array<string, mixed>
     */
    private function buildHistorySeries(
        int $familyId,
        array $accounts,
        array $accountModeById,
        array $txAccountIds,
        string $currentTotalSek = '0.00',
        string $period = 'ALL',
        ?string $fromDate = null,
        ?string $toDate = null
    ): array {
        $emptyRes = [
            'labels'             => [],
            'total_sek'          => [],
            'period'             => $period,
            'from_date'          => $fromDate,
            'to_date'            => $toDate,
            'period_change_sek'  => null,
            'period_change_pct'  => null,
            'available_min_date' => null,
            'available_max_date' => null,
        ];
        if ($accounts === []) {
            return $emptyRes;
        }

        $accIds = array_map(static fn (array $a): int => (int) $a['id'], $accounts);
        $balAccIds = [];
        $secAccIds = [];
        foreach ($accIds as $aid) {
            if (($accountModeById[$aid] ?? 'BALANCE') === 'SECURITIES') {
                $secAccIds[] = $aid;
            } else {
                $balAccIds[] = $aid;
            }
        }
        $txSet = array_flip($txAccountIds);
        $txSecAccIds = array_values(array_filter(
            $secAccIds,
            static fn (int $aid): bool => isset($txSet[$aid])
        ));

        /** @var array<int, array<string, string>> $balanceByAcc */
        $balanceByAcc = [];
        /** @var array<int, array<string, string>> $secPerfByAcc */
        $secPerfByAcc = [];
        /** @var array<int, array<string, string>> $cashTimeline */
        $cashTimeline = [];
        $allDates = [];

        // 1. Manuella/importerade saldosnapshots för saldobaserade konton
        if ($balAccIds !== []) {
            try {
                $bPh = implode(',', array_fill(0, count($balAccIds), '?'));
                $bStmt = $this->db()->prepare(
                    "SELECT account_id, snapshot_date, balance_sek
                     FROM account_balance_snapshots
                     WHERE family_id = ? AND account_id IN ({$bPh})
                     ORDER BY snapshot_date ASC, id ASC"
                );
                $bStmt->execute(array_merge([$familyId], $balAccIds));
                foreach ($bStmt->fetchAll() ?: [] as $r) {
                    $aid = (int) $r['account_id'];
                    $dt = (string) $r['snapshot_date'];
                    $balanceByAcc[$aid][$dt] = DecimalMath::normalize((string) $r['balance_sek'], 2);
                    $allDates[$dt] = true;
                }
            } catch (Throwable) {
            }
        }

        // 2. Per-konto portföljsnapshots för värdepappersbaserade konton
        if ($secAccIds !== [] && CorporateActionEngine::hasTable($this->db(), 'investment_performance_snapshots')) {
            try {
                $pPh = implode(',', array_fill(0, count($secAccIds), '?'));
                $pStmt = $this->db()->prepare(
                    "SELECT account_id, snapshot_date, total_market_value_sek
                     FROM investment_performance_snapshots
                     WHERE family_id = ? AND account_id IN ({$pPh})
                     ORDER BY snapshot_date ASC, id ASC"
                );
                $pStmt->execute(array_merge([$familyId], $secAccIds));
                foreach ($pStmt->fetchAll() ?: [] as $r) {
                    $aid = (int) $r['account_id'];
                    $dt = (string) $r['snapshot_date'];
                    $secPerfByAcc[$aid][$dt] = DecimalMath::normalize((string) $r['total_market_value_sek'], 2);
                    $allDates[$dt] = true;
                }
            } catch (Throwable) {
            }
        }

        // 3. Historisk kassa (likvid) endast om minst ett värdepapperskonto faktiskt har investment_transactions
        if ($txSecAccIds !== [] && CorporateActionEngine::hasTable($this->db(), 'investment_transactions')) {
            try {
                $calc = (new CorporateActionEngine($this->db()))->recalculateForFamily($familyId, false);
                $rawCash = is_array($calc['account_cash_timeline'] ?? null) ? $calc['account_cash_timeline'] : [];
                foreach ($txSecAccIds as $secAid) {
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

        /** @var list<array{date: string, total: string}> $fullSeries */
        $fullSeries = [];
        if ($allDates === []) {
            if (DecimalMath::compare($currentTotalNorm, '0.00', 2) <= 0) {
                return $emptyRes;
            }
            $fullSeries[] = ['date' => $today, 'total' => $currentTotalNorm];
        } else {
            $sortedDates = array_keys($allDates);
            sort($sortedDates);

            // Förbered sorterade listor + running pointers per konto (O(D × A) totalt)
            $balLists = [];
            $balIdx = [];
            $balCurr = [];
            foreach ($balAccIds as $aid) {
                $map = $balanceByAcc[$aid] ?? [];
                if ($map !== []) {
                    ksort($map);
                    $list = [];
                    foreach ($map as $d => $v) {
                        $list[] = [$d, $v];
                    }
                    $balLists[$aid] = $list;
                } else {
                    $balLists[$aid] = [];
                }
                $balIdx[$aid] = 0;
                $balCurr[$aid] = '0.00';
            }

            $secLists = [];
            $secIdx = [];
            $secCurr = [];
            $cashLists = [];
            $cashIdx = [];
            $cashCurr = [];
            foreach ($secAccIds as $aid) {
                $sMap = $secPerfByAcc[$aid] ?? [];
                if ($sMap !== []) {
                    ksort($sMap);
                    $list = [];
                    foreach ($sMap as $d => $v) {
                        $list[] = [$d, $v];
                    }
                    $secLists[$aid] = $list;
                } else {
                    $secLists[$aid] = [];
                }
                $secIdx[$aid] = 0;
                $secCurr[$aid] = '0.00';

                $cMap = $cashTimeline[$aid] ?? [];
                if ($cMap !== []) {
                    ksort($cMap);
                    $list = [];
                    foreach ($cMap as $d => $v) {
                        $list[] = [$d, $v];
                    }
                    $cashLists[$aid] = $list;
                } else {
                    $cashLists[$aid] = [];
                }
                $cashIdx[$aid] = 0;
                $cashCurr[$aid] = '0.00';
            }

            $lastComputedSum = '0.00';
            foreach ($sortedDates as $dt) {
                $sum = '0.00';
                foreach ($balAccIds as $aid) {
                    $list = $balLists[$aid];
                    $n = count($list);
                    $i = $balIdx[$aid];
                    while ($i < $n && $list[$i][0] <= $dt) {
                        $balCurr[$aid] = $list[$i][1];
                        $i++;
                    }
                    $balIdx[$aid] = $i;
                    $sum = bcadd($sum, $balCurr[$aid], 2);
                }
                foreach ($secAccIds as $aid) {
                    $sList = $secLists[$aid];
                    $sn = count($sList);
                    $si = $secIdx[$aid];
                    while ($si < $sn && $sList[$si][0] <= $dt) {
                        $secCurr[$aid] = $sList[$si][1];
                        $si++;
                    }
                    $secIdx[$aid] = $si;

                    $cList = $cashLists[$aid];
                    $cn = count($cList);
                    $ci = $cashIdx[$aid];
                    while ($ci < $cn && $cList[$ci][0] <= $dt) {
                        $cashCurr[$aid] = $cList[$ci][1];
                        $ci++;
                    }
                    $cashIdx[$aid] = $ci;

                    $sum = bcadd($sum, $secCurr[$aid], 2);
                    $sum = bcadd($sum, $cashCurr[$aid], 2);
                }
                $fullSeries[] = ['date' => $dt, 'total' => $sum];
                $lastComputedSum = $sum;
            }

            // Säkerställ att sista datapunkten matchar nuvarande summa (värdepapper + likvid + saldobaserade konton)
            if ($fullSeries !== [] && bccomp($lastComputedSum, $currentTotalNorm, 2) !== 0) {
                $lastIdx = count($fullSeries) - 1;
                if ($fullSeries[$lastIdx]['date'] === $today) {
                    $fullSeries[$lastIdx]['total'] = $currentTotalNorm;
                } elseif ($fullSeries[$lastIdx]['date'] < $today) {
                    $fullSeries[] = ['date' => $today, 'total' => $currentTotalNorm];
                }
            }
        }

        $availMin = $fullSeries[0]['date'];
        $availMax = $fullSeries[count($fullSeries) - 1]['date'];

        try {
            $anchor = new DateTimeImmutable($availMax);
        } catch (Throwable) {
            $anchor = new DateTimeImmutable($today);
        }

        [$effFrom, $effTo] = match ($period) {
            '1M'     => [$anchor->modify('-1 month')->format('Y-m-d'), $availMax],
            '3M'     => [$anchor->modify('-3 months')->format('Y-m-d'), $availMax],
            '6M'     => [$anchor->modify('-6 months')->format('Y-m-d'), $availMax],
            'YTD'    => [$anchor->format('Y') . '-01-01', $availMax],
            '1Y'     => [$anchor->modify('-1 year')->format('Y-m-d'), $availMax],
            '3Y'     => [$anchor->modify('-3 years')->format('Y-m-d'), $availMax],
            'CUSTOM' => [$fromDate ?? $availMin, $toDate ?? $availMax],
            default  => [$availMin, $availMax],
        };

        $filtered = [];
        foreach ($fullSeries as $pt) {
            if ($pt['date'] >= $effFrom && $pt['date'] <= $effTo) {
                $filtered[] = $pt;
            }
        }

        $periodChangeSek = null;
        $periodChangePct = null;
        if (count($filtered) >= 2) {
            $firstVal = $filtered[0]['total'];
            $lastVal = $filtered[count($filtered) - 1]['total'];
            $periodChangeSek = bcsub($lastVal, $firstVal, 2);
            if (bccomp($firstVal, '0.00', 2) > 0) {
                $periodChangePct = DecimalMath::percent($periodChangeSek, $firstVal, 2);
            }
        }

        // Glesa jämnt om spannet har > 180 datapunkter (bevara alltid första och sista punkten)
        if (count($filtered) > 180) {
            $sampled = [];
            $maxPoints = 180;
            $lastIndex = count($filtered) - 1;
            for ($i = 0; $i < $maxPoints; $i++) {
                $pick = (int) round(($i * $lastIndex) / ($maxPoints - 1));
                $sampled[] = $filtered[$pick];
            }
            $filtered = $sampled;
        }

        $labels = [];
        $totals = [];
        foreach ($filtered as $pt) {
            $labels[] = $pt['date'];
            $totals[] = (float) $pt['total'];
        }

        return [
            'labels'             => $labels,
            'total_sek'          => $totals,
            'period'             => $period,
            'from_date'          => $effFrom,
            'to_date'            => $effTo,
            'period_change_sek'  => $periodChangeSek,
            'period_change_pct'  => $periodChangePct,
            'available_min_date' => $availMin,
            'available_max_date' => $availMax,
        ];
    }
}
