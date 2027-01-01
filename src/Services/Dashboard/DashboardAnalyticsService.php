<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Dashboard;

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Services\Accounts\AccountService;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Budget\BudgetAndForecastEngine;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use MinEkonomi\Services\Transactions\TransactionService;
use PDO;
use Throwable;

/**
 * Deterministisk aggregeringstjänst för PC-Dashboard (Fas 1.5, v1.0.0).
 * 100 % PHP bcmath (`DecimalMath`, Zero AI Math) — 0 AI-tokens.
 *
 * Återanvänder BudgetAndForecastEngine, AccountService och PortfolioOverviewService
 * så inga beräkningar dupliceras och prioritetsregeln mot dubbelräkning på INVESTMENT-konton alltid gäller.
 */
final class DashboardAnalyticsService
{
    public const MONTH_LABELS_SV = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Maj', 6 => 'Jun',
        7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Dec',
    ];

    public const ACCOUNT_CLASS_LABELS = [
        'LIQUID_BANK'  => 'Bankkonton & Likviditet',
        'CREDIT_CARD'  => 'Kreditkort',
        'INVESTMENT'   => 'Investeringar',
        'PENSION'      => 'Pensionssparande',
        'RECEIVABLE'   => 'Fordringar & Utlägg',
        'LIABILITY'    => 'Bolån & Skulder',
        'MANUAL_ASSET' => 'Manuella tillgångar',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getOverview(int $familyId, array $params = [], ?int $userId = null): array
    {
        $currentYear = (int) date('Y');
        $currentMonth = (int) date('n');

        $year = isset($params['year']) && is_numeric($params['year'])
            ? max(2000, min(2100, (int) $params['year']))
            : $currentYear;

        $periodMode = strtoupper(trim((string) ($params['period_mode'] ?? 'YTD')));
        if (!in_array($periodMode, ['YTD', 'MONTH', 'FULL_YEAR'], true)) {
            $periodMode = 'YTD';
        }

        $defaultMonth = ($year === $currentYear) ? $currentMonth : 12;
        $month = isset($params['month']) && is_numeric($params['month'])
            ? max(1, min(12, (int) $params['month']))
            : $defaultMonth;

        $includeExtraordinary = self::parseBool($params['include_extraordinary'] ?? false);
        $includeRealEstate = array_key_exists('include_real_estate', $params)
            ? self::parseBool($params['include_real_estate'])
            : true;
        $includePension = self::parseBool($params['include_pension'] ?? false);

        $budgetVersion = strtolower(trim((string) ($params['budget_version'] ?? 'current')));
        if ($budgetVersion !== 'current' && $budgetVersion !== 'initial' && preg_match('/^v[1-9][0-9]*$/', $budgetVersion) !== 1) {
            $budgetVersion = 'current';
        }

        // Bestäm YTD-gräns och valda periodmånader
        $ytdMonth = ($year === $currentYear)
            ? $currentMonth
            : (($year < $currentYear) ? 12 : 0);
        if ($periodMode === 'MONTH' && isset($params['as_of_month']) && is_numeric($params['as_of_month'])) {
            $ytdMonth = max(0, min(12, (int) $params['as_of_month']));
        } elseif (isset($params['as_of_month']) && is_numeric($params['as_of_month'])) {
            $ytdMonth = max(0, min(12, (int) $params['as_of_month']));
        }

        $periodMonths = match ($periodMode) {
            'MONTH'     => [$month],
            'FULL_YEAR' => range(1, 12),
            default     => $ytdMonth > 0 ? range(1, $ytdMonth) : [],
        };

        $extraMode = $includeExtraordinary
            ? BudgetAndForecastEngine::EXTRAORDINARY_INCLUDE
            : BudgetAndForecastEngine::EXTRAORDINARY_EXCLUDE;

        $currentYm = date('Y-m');
        $defaultEndMonth = $this->shiftYearMonth($currentYm, 6);
        $endMonth = $this->resolveEndMonth($params);
        $months23 = $this->buildMonthSequence($endMonth, 23);
        $months12 = array_slice($months23, 11);
        $crossesYear = $months12[0]['year'] !== $months12[11]['year'];
        $rangeLabel = sprintf(
            '%s %d – %s %d',
            self::MONTH_LABELS_SV[$months12[0]['month']],
            $months12[0]['year'],
            self::MONTH_LABELS_SV[$months12[11]['month']],
            $months12[11]['year']
        );
        $availableMonths = $this->resolveAvailableMonthsRange($familyId, $endMonth, $currentYm);
        $liveYm = (isset($params['as_of_month']) && is_numeric($params['as_of_month']) && $ytdMonth > 0)
            ? sprintf('%04d-%02d', $year, $ytdMonth)
            : $currentYm;

        // 1. Budget & utfall från befintlig motor (100 % bcmath) — strikt per valt år
        $budgetEngine = new BudgetAndForecastEngine($this->pdo);
        $budgetData = $budgetEngine->getBudgetOverview($familyId, $year, $extraMode, $ytdMonth);

        $availableBudgetVersions = [];
        $versionNos = [];
        foreach (is_array($budgetData['versions'] ?? null) ? $budgetData['versions'] : [] as $bv) {
            $vNo = (int) ($bv['version_no'] ?? 0);
            if ($vNo <= 0) {
                continue;
            }
            $versionNos[] = $vNo;
            $availableBudgetVersions[] = [
                'version_no'           => $vNo,
                'effective_from_month' => (int) ($bv['effective_from_month'] ?? 1),
                'label'                => (string) ($bv['label'] ?? ('v' . $vNo)),
            ];
        }
        $hasRevisions = count($availableBudgetVersions) > 1;
        $latestVersionNo = $versionNos !== [] ? max($versionNos) : 0;

        if (!$hasRevisions) {
            $budgetVersion = 'current';
        } elseif ($budgetVersion === 'v1') {
            $budgetVersion = 'initial';
        } elseif (preg_match('/^v([1-9][0-9]*)$/', $budgetVersion, $vm) === 1) {
            $reqVno = (int) $vm[1];
            if (!in_array($reqVno, $versionNos, true) || $reqVno === $latestVersionNo) {
                $budgetVersion = 'current';
            } else {
                // Mellanliggande version (1 < vN < latest): räkna om budgetöversikten t.o.m. version N
                $budgetData = $budgetEngine->getBudgetOverview($familyId, $year, $extraMode, $ytdMonth, null, $reqVno);
            }
        }

        $groupsRaw = is_array($budgetData['groups'] ?? null) ? $budgetData['groups'] : [];

        // 2. Aggregera Budget vs. Utfall & Helårsprognos per huvudkategori (Nivå 1) & underkategori (Nivå 2)
        $budgetGroups = [];
        $periodTotals = [
            'INCOME'            => ['budget' => '0.00', 'actual' => '0.00'],
            'EXPENSE'           => ['budget' => '0.00', 'actual' => '0.00'],
            'SAVING'            => ['budget' => '0.00', 'actual' => '0.00'],
            'DEBT_AMORTIZATION' => ['budget' => '0.00', 'actual' => '0.00'],
            'REIMBURSABLE'      => ['budget' => '0.00', 'actual' => '0.00'],
            'INTERNAL_TRANSFER' => ['budget' => '0.00', 'actual' => '0.00'],
        ];
        $forecastTotals = [
            'INCOME'            => ['budget' => '0.00', 'forecast' => '0.00'],
            'EXPENSE'           => ['budget' => '0.00', 'forecast' => '0.00'],
            'SAVING'            => ['budget' => '0.00', 'forecast' => '0.00'],
            'DEBT_AMORTIZATION' => ['budget' => '0.00', 'forecast' => '0.00'],
        ];

        $monthlyIncomeBudget = array_fill(1, 12, '0.00');
        $monthlyIncomeActual = array_fill(1, 12, '0.00');
        $monthlyExpenseBudget = array_fill(1, 12, '0.00');
        $monthlyExpenseActual = array_fill(1, 12, '0.00');

        foreach ($groupsRaw as $g) {
            $flowType = (string) ($g['flow_type'] ?? 'EXPENSE');
            $gBudgetPeriod = '0.00';
            $gActualPeriod = '0.00';
            $gBudgetFull = '0.00';
            $gForecastFull = '0.00';
            $subcats = [];

            foreach ($g['categories'] ?? [] as $c) {
                $monthsBud = ($budgetVersion === 'initial')
                    ? ($c['months_v1'] ?? [])
                    : ($c['months'] ?? []);
                $monthsAct = $c['months_actual'] ?? [];

                $cBudgetPeriod = '0.00';
                $cActualPeriod = '0.00';
                $cBudgetFull = '0.00';
                $cActualYtd = '0.00';
                $cRemainingBudget = '0.00';

                for ($m = 1; $m <= 12; $m++) {
                    $mb = DecimalMath::normalize((string) ($monthsBud[$m] ?? '0.00'), 2);
                    $ma = DecimalMath::normalize((string) ($monthsAct[$m] ?? '0.00'), 2);
                    $cBudgetFull = DecimalMath::add($cBudgetFull, $mb, 2);

                    if (in_array($m, $periodMonths, true)) {
                        $cBudgetPeriod = DecimalMath::add($cBudgetPeriod, $mb, 2);
                        $cActualPeriod = DecimalMath::add($cActualPeriod, $ma, 2);
                    }
                    if ($m <= $ytdMonth) {
                        $cActualYtd = DecimalMath::add($cActualYtd, $ma, 2);
                    } else {
                        $cRemainingBudget = DecimalMath::add($cRemainingBudget, $mb, 2);
                    }

                    if ($flowType === 'INCOME') {
                        $monthlyIncomeBudget[$m] = DecimalMath::add($monthlyIncomeBudget[$m], $mb, 2);
                        $monthlyIncomeActual[$m] = DecimalMath::add($monthlyIncomeActual[$m], $ma, 2);
                    } elseif ($flowType === 'EXPENSE' || $flowType === 'DEBT_AMORTIZATION') {
                        $monthlyExpenseBudget[$m] = DecimalMath::add($monthlyExpenseBudget[$m], $mb, 2);
                        $monthlyExpenseActual[$m] = DecimalMath::add($monthlyExpenseActual[$m], $ma, 2);
                    }
                }

                $cForecastFull = DecimalMath::add($cActualYtd, $cRemainingBudget, 2);
                $cVariance = ($flowType === 'INCOME')
                    ? DecimalMath::sub($cActualPeriod, $cBudgetPeriod, 2)
                    : DecimalMath::sub($cBudgetPeriod, $cActualPeriod, 2);
                $cVariancePct = DecimalMath::percent($cVariance, $cBudgetPeriod, 1);
                $cUtilPct = DecimalMath::percent($cActualPeriod, $cBudgetPeriod, 1);

                $subcats[] = [
                    'category_id'        => (int) $c['id'],
                    'group_id'           => (int) $g['id'],
                    'name'               => (string) $c['name'],
                    'role'               => $flowType,
                    'is_active'          => (bool) ($c['is_active'] ?? true),
                    'budget_period'      => $cBudgetPeriod,
                    'actual_period'      => $cActualPeriod,
                    'variance_kr'        => $cVariance,
                    'variance_pct'       => $cVariancePct,
                    'utilization_pct'    => $cUtilPct,
                    'forecast_full_year' => $cForecastFull,
                    'budget_full_year'   => $cBudgetFull,
                    'status_tone'        => self::resolveStatusTone($flowType, $cActualPeriod, $cBudgetPeriod),
                ];

                $gBudgetPeriod = DecimalMath::add($gBudgetPeriod, $cBudgetPeriod, 2);
                $gActualPeriod = DecimalMath::add($gActualPeriod, $cActualPeriod, 2);
                $gBudgetFull = DecimalMath::add($gBudgetFull, $cBudgetFull, 2);
                $gForecastFull = DecimalMath::add($gForecastFull, $cForecastFull, 2);
            }

            if (isset($periodTotals[$flowType])) {
                $periodTotals[$flowType]['budget'] = DecimalMath::add($periodTotals[$flowType]['budget'], $gBudgetPeriod, 2);
                $periodTotals[$flowType]['actual'] = DecimalMath::add($periodTotals[$flowType]['actual'], $gActualPeriod, 2);
            }
            if (isset($forecastTotals[$flowType])) {
                $forecastTotals[$flowType]['budget'] = DecimalMath::add($forecastTotals[$flowType]['budget'], $gBudgetFull, 2);
                $forecastTotals[$flowType]['forecast'] = DecimalMath::add($forecastTotals[$flowType]['forecast'], $gForecastFull, 2);
            }

            // Exkludera INTERNAL_TRANSFER från Budget vs. Utfall-listan
            if ($flowType === 'INTERNAL_TRANSFER') {
                continue;
            }

            $gVariance = ($flowType === 'INCOME')
                ? DecimalMath::sub($gActualPeriod, $gBudgetPeriod, 2)
                : DecimalMath::sub($gBudgetPeriod, $gActualPeriod, 2);
            $gVariancePct = DecimalMath::percent($gVariance, $gBudgetPeriod, 1);
            $gUtilPct = DecimalMath::percent($gActualPeriod, $gBudgetPeriod, 1);

            $budgetGroups[] = [
                'group_id'           => (int) $g['id'],
                'name'               => (string) $g['name'],
                'role'               => $flowType,
                'color_hex'          => (string) ($g['color_hex'] ?? '#0F766E'),
                'budget_period'      => $gBudgetPeriod,
                'actual_period'      => $gActualPeriod,
                'variance_kr'        => $gVariance,
                'variance_pct'       => $gVariancePct,
                'utilization_pct'    => $gUtilPct,
                'forecast_full_year' => $gForecastFull,
                'budget_full_year'   => $gBudgetFull,
                'status_tone'        => self::resolveStatusTone($flowType, $gActualPeriod, $gBudgetPeriod),
                'subcategories'      => $subcats,
            ];
        }

        // 3. Konton & Balansräkning (respekterar prioritetsregeln mot dubbelräkning & privat pensionssynlighet)
        $accountService = new AccountService($this->pdo);
        $accounts = $accountService->listAccounts($familyId, false, $userId, $includePension ? 'include' : 'exclude');
        $balanceData = $this->buildAccountsSummary($accounts, $includeRealEstate, $includePension);

        // 4. 5 KPI-kort (100 % bcmath)
        $incActual = $periodTotals['INCOME']['actual'];
        $incBudget = $periodTotals['INCOME']['budget'];
        $incVar = DecimalMath::sub($incActual, $incBudget, 2);
        $incVarPct = DecimalMath::percent($incVar, $incBudget, 1);

        $expActual = DecimalMath::add($periodTotals['EXPENSE']['actual'], $periodTotals['DEBT_AMORTIZATION']['actual'], 2);
        $expBudget = DecimalMath::add($periodTotals['EXPENSE']['budget'], $periodTotals['DEBT_AMORTIZATION']['budget'], 2);
        $expVar = DecimalMath::sub($expBudget, $expActual, 2);
        $expVarPct = DecimalMath::percent($expVar, $expBudget, 1);

        $fcIncome = $forecastTotals['INCOME']['forecast'];
        $fcExpense = DecimalMath::add($forecastTotals['EXPENSE']['forecast'], $forecastTotals['DEBT_AMORTIZATION']['forecast'], 2);
        $fcNet = DecimalMath::sub($fcIncome, $fcExpense, 2);

        $budIncomeFull = $forecastTotals['INCOME']['budget'];
        $budExpenseFull = DecimalMath::add($forecastTotals['EXPENSE']['budget'], $forecastTotals['DEBT_AMORTIZATION']['budget'], 2);
        $budNetFull = DecimalMath::sub($budIncomeFull, $budExpenseFull, 2);
        $fcVar = DecimalMath::sub($fcNet, $budNetFull, 2);
        $fcVarPct = DecimalMath::percent($fcVar, DecimalMath::abs($budNetFull, 2), 1);

        $savingActual = $periodTotals['SAVING']['actual'];
        $savingBudget = $periodTotals['SAVING']['budget'];
        $netResultActual = DecimalMath::sub($incActual, $expActual, 2);
        $netResultBudget = DecimalMath::sub($incBudget, $expBudget, 2);

        // Sparkvot (%) = (Nettoresultat + SAVING) / Inkomster
        $savingsTotalActual = DecimalMath::add($netResultActual, $savingActual, 2);
        $savingsTotalBudget = DecimalMath::add($netResultBudget, $savingBudget, 2);
        $savingsRateActual = DecimalMath::percent($savingsTotalActual, $incActual, 1);
        $savingsRateBudget = DecimalMath::percent($savingsTotalBudget, $incBudget, 1);
        $savingsRateDiff = ($savingsRateActual !== null && $savingsRateBudget !== null)
            ? DecimalMath::sub($savingsRateActual, $savingsRateBudget, 1)
            : null;

        // 5. Kassaflöde över 23 månader → 12 månaders visningsfönster + Rullande 12-månaders genomsnitt (R12)
        $cashflowResult = $this->buildCashflowSeries(
            $familyId,
            $months23,
            $crossesYear,
            $budgetEngine,
            $year,
            $budgetData,
            $extraMode,
            $budgetVersion,
            $liveYm,
            $currentYear,
            $currentMonth
        );
        $monthlyCashflow = $cashflowResult['monthly'];

        // 6. Likviditets- & nettoförmögenhetskurva över 23 månader → 12 månader + R12 (inkl. budgetprognos för framtida månader)
        $netWorthSeries = $this->buildNetWorthSeries(
            $familyId,
            $months23,
            $crossesYear,
            $liveYm,
            $accounts,
            $balanceData['totals'],
            $includeRealEstate,
            $includePension,
            $cashflowResult['budget_by_ym'],
            $rangeLabel
        );

        // 7. Åtgärdskort
        $actionItems = $this->loadActionItems($familyId, $balanceData['unreconciled_count'], $userId);

        // 8. Portföljsammanfattning (exkluderar alltid privata pensionskonton från delad KPI)
        $portfolioSummary = null;
        try {
            $po = (new PortfolioOverviewService($this->pdo))->getOverview($familyId, null, false, null, $userId, 'exclude');
            $portfolioSummary = $po['kpis'] ?? null;
        } catch (Throwable) {
            $portfolioSummary = null;
        }

        return [
            'filters' => [
                'year'                  => $year,
                'period_mode'           => $periodMode,
                'month'                 => $month,
                'end_month'             => $endMonth,
                'ytd_month'             => $ytdMonth,
                'include_extraordinary' => $includeExtraordinary,
                'include_real_estate'   => $includeRealEstate,
                'include_pension'       => $includePension,
                'budget_version'            => $budgetVersion,
                'available_budget_versions' => $availableBudgetVersions,
                'has_revisions'             => $hasRevisions,
                'available_years'           => $budgetData['available_years'] ?? [$year],
                'has_budget'                => !empty($budgetData['has_budget']),
                'latest_version'            => $budgetData['latest_version'] ?? null,
                'date_from'             => $periodMonths !== [] ? sprintf('%04d-%02d-01', $year, min($periodMonths)) : sprintf('%04d-01-01', $year),
                'date_to'               => $periodMonths !== []
                    ? sprintf('%04d-%02d-%02d', $year, max($periodMonths), (int) date('t', mktime(0, 0, 0, max($periodMonths), 1, $year)))
                    : sprintf('%04d-12-31', $year),
            ],
            'kpis' => [
                'income' => [
                    'actual_sek'   => $incActual,
                    'budget_sek'   => $incBudget,
                    'variance_sek' => $incVar,
                    'variance_pct' => $incVarPct,
                    'favorable'    => DecimalMath::compare($incVar, '0', 2) >= 0,
                ],
                'expenses' => [
                    'actual_sek'              => $expActual,
                    'budget_sek'              => $expBudget,
                    'variance_sek'            => $expVar,
                    'variance_pct'            => $expVarPct,
                    'favorable'               => DecimalMath::compare($expVar, '0', 2) >= 0,
                    'reimbursable_actual_sek' => $periodTotals['REIMBURSABLE']['actual'],
                ],
                'full_year_forecast' => [
                    'forecast_net_sek'     => $fcNet,
                    'budget_net_sek'       => $budNetFull,
                    'variance_sek'         => $fcVar,
                    'variance_pct'         => $fcVarPct,
                    'favorable'            => DecimalMath::compare($fcVar, '0', 2) >= 0,
                    'forecast_income_sek'  => $fcIncome,
                    'forecast_expense_sek' => $fcExpense,
                ],
                'savings_rate' => [
                    'actual_pct'            => $savingsRateActual,
                    'budget_pct'            => $savingsRateBudget,
                    'diff_pct'              => $savingsRateDiff,
                    'saving_actual_sek'     => $savingActual,
                    'net_result_period_sek' => $netResultActual,
                    'favorable'             => $savingsRateDiff === null ? true : DecimalMath::compare($savingsRateDiff, '0', 1) >= 0,
                ],
                'net_worth' => [
                    'net_worth_sek'            => $balanceData['totals']['net_worth_sek'],
                    'available_liquidity_sek'  => $balanceData['totals']['available_liquidity_sek'],
                    'investments_sek'          => $balanceData['totals']['investments_sek'],
                    'pension_sek'              => $balanceData['totals']['pension_sek'],
                    'receivables_sek'          => $balanceData['totals']['receivables_sek'],
                    'real_estate_and_debt_sek' => $balanceData['totals']['real_estate_and_debt_sek'],
                    'include_real_estate'      => $includeRealEstate,
                    'include_pension'          => $includePension,
                ],
            ],
            'budget_groups'     => $budgetGroups,
            'charts'            => [
                'window' => [
                    'start_month'       => $months12[0]['ym'],
                    'end_month'         => $months12[11]['ym'],
                    'default_end_month' => $defaultEndMonth,
                    'current_month'     => $currentYm,
                    'crosses_year'      => $crossesYear,
                    'range_label'       => $rangeLabel,
                    'period_label'      => $rangeLabel,
                    'forecast_count'    => $cashflowResult['forecast_count'],
                    'available_months'  => $availableMonths,
                ],
                'period_label'            => $rangeLabel,
                'cashflow_forecast_count' => $cashflowResult['forecast_count'],
                'monthly_cashflow'        => $monthlyCashflow,
                'cashflow_r12'            => $cashflowResult['r12'],
                'net_worth_series'        => $netWorthSeries,
            ],
            'accounts_by_class' => $balanceData['classes'],
            'action_items'      => $actionItems,
            'portfolio_summary' => $portfolioSummary,
            'as_of_date'        => date('Y-m-d'),
        ];
    }

    /**
     * @param list<array<string, mixed>> $accounts
     * @return array{
     *   classes: list<array<string, mixed>>,
     *   totals: array<string, string>,
     *   unreconciled_count: int
     * }
     */
    private function buildAccountsSummary(array $accounts, bool $includeRealEstate, bool $includePension = false): array
    {
        $buckets = [];
        foreach (self::ACCOUNT_CLASS_LABELS as $code => $label) {
            if ($code === 'PENSION' && !$includePension) {
                continue;
            }
            $buckets[$code] = [
                'class_code'   => $code,
                'label'        => $label,
                'subtotal_sek' => '0.00',
                'accounts'     => [],
            ];
        }

        $liquid = '0.00';
        $creditCard = '0.00';
        $investments = '0.00';
        $pension = '0.00';
        $receivables = '0.00';
        $liabilities = '0.00';
        $manualAssets = '0.00';
        $unreconciled = 0;

        foreach ($accounts as $acc) {
            $cat = (string) ($acc['account_category'] ?? 'LIQUID_BANK');
            if (!isset($buckets[$cat])) {
                continue;
            }
            $bal = DecimalMath::normalize((string) ($acc['current_balance_sek'] ?? '0.00'), 2);
            $asOf = $acc['balance_as_of_date'] !== null ? (string) $acc['balance_as_of_date'] : null;
            $cpStatus = $acc['latest_checkpoint_status'] !== null ? (string) $acc['latest_checkpoint_status'] : null;
            $cpDate = isset($acc['latest_checkpoint_date']) && $acc['latest_checkpoint_date'] !== null ? (string) $acc['latest_checkpoint_date'] : null;
            $cpDiff = isset($acc['latest_checkpoint_diff_sek']) && $acc['latest_checkpoint_diff_sek'] !== null ? (string) $acc['latest_checkpoint_diff_sek'] : null;

            if (array_key_exists('needs_reconciliation', $acc) && isset($acc['reconciliation_status'])) {
                $recStatus = (string) $acc['reconciliation_status'];
                $needsRec = (bool) $acc['needs_reconciliation'];
                $recReason = isset($acc['reconciliation_reason']) && $acc['reconciliation_reason'] !== null
                    ? (string) $acc['reconciliation_reason']
                    : null;
            } else {
                $eval = AccountService::evaluateReconciliationStatus(
                    array_key_exists('is_active', $acc) ? (bool) $acc['is_active'] : true,
                    $cpStatus,
                    $cpDate,
                    $cpDiff,
                    $asOf
                );
                $recStatus = $eval['reconciliation_status'];
                $needsRec = $eval['needs_reconciliation'];
                $recReason = $eval['reconciliation_reason'];
            }
            if ($needsRec) {
                $unreconciled++;
            }

            $includeNw = !empty($acc['include_in_net_worth']);
            $buckets[$cat]['subtotal_sek'] = DecimalMath::add($buckets[$cat]['subtotal_sek'], $bal, 2);
            $buckets[$cat]['accounts'][] = [
                'id'                    => (int) $acc['id'],
                'display_name'          => (string) $acc['display_name'],
                'institution'           => (string) $acc['institution'],
                'account_number_masked' => $acc['account_number_masked'] !== null ? (string) $acc['account_number_masked'] : null,
                'owner_user_id'         => $acc['owner_user_id'] ?? null,
                'owner_name'            => $acc['owner_name'] ?? null,
                'is_owner'              => !empty($acc['is_owner']),
                'is_shared_via_grant'   => !empty($acc['is_shared_via_grant']),
                'current_balance_sek'   => $bal,
                'balance_as_of_date'    => $asOf,
                'balance_source'        => (string) ($acc['balance_source'] ?? 'OPENING'),
                'reconciliation_status' => $recStatus,
                'needs_reconciliation'  => $needsRec,
                'reconciliation_reason' => $recReason,
                'include_in_net_worth'  => $includeNw,
            ];

            if (!$includeNw) {
                continue;
            }

            match ($cat) {
                'LIQUID_BANK'  => $liquid = DecimalMath::add($liquid, $bal, 2),
                'CREDIT_CARD'  => $creditCard = DecimalMath::add($creditCard, $bal, 2),
                'INVESTMENT'   => $investments = DecimalMath::add($investments, $bal, 2),
                'PENSION'      => $pension = DecimalMath::add($pension, $bal, 2),
                'RECEIVABLE'   => $receivables = DecimalMath::add($receivables, $bal, 2),
                'LIABILITY'    => $liabilities = DecimalMath::add($liabilities, $bal, 2),
                'MANUAL_ASSET' => $manualAssets = DecimalMath::add($manualAssets, $bal, 2),
                default        => null,
            };
        }

        // Kreditkort & skulder kan vara lagrade som negativa eller positiva belopp i äldre tester:
        // Konvention i Min Ekonomi: CREDIT_CARD och LIABILITY lagras normalt med minustecken (−).
        $availableLiquidity = DecimalMath::add($liquid, $creditCard, 2);
        $realEstateAndDebt = DecimalMath::add($manualAssets, $liabilities, 2);

        $netWorth = DecimalMath::add($availableLiquidity, $investments, 2);
        $netWorth = DecimalMath::add($netWorth, $receivables, 2);
        if ($includePension) {
            $netWorth = DecimalMath::add($netWorth, $pension, 2);
        }
        if ($includeRealEstate) {
            $netWorth = DecimalMath::add($netWorth, $realEstateAndDebt, 2);
        }

        return [
            'classes'            => array_values($buckets),
            'unreconciled_count' => $unreconciled,
            'totals'             => [
                'liquid_bank_sek'          => $liquid,
                'credit_card_sek'          => $creditCard,
                'available_liquidity_sek'  => $availableLiquidity,
                'investments_sek'          => $investments,
                'pension_sek'              => $includePension ? $pension : '0.00',
                'receivables_sek'          => $receivables,
                'liabilities_sek'          => $liabilities,
                'manual_assets_sek'        => $manualAssets,
                'real_estate_and_debt_sek' => $realEstateAndDebt,
                'net_worth_sek'            => $netWorth,
            ],
        ];
    }

    /**
     * Validerar och returnerar slutmånad (YYYY-MM), default innevarande månad + 6
     * (dvs. 12-månadersfönster från innevarande månad −5 till +6).
     *
     * @param array<string, mixed> $params
     */
    private function resolveEndMonth(array $params): string
    {
        $raw = trim((string) ($params['end_month'] ?? ''));
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $raw, $m) === 1) {
            $yr = (int) $m[1];
            if ($yr >= 2000 && $yr <= 2100) {
                return $raw;
            }
        }
        return $this->shiftYearMonth(date('Y-m'), 6);
    }

    private function shiftYearMonth(string $ym, int $deltaMonths): string
    {
        $y = (int) substr($ym, 0, 4);
        $m = (int) substr($ym, 5, 2);
        $total = $y * 12 + ($m - 1) + $deltaMonths;
        $ny = intdiv($total, 12);
        $nm = ($total % 12) + 1;
        return sprintf('%04d-%02d', $ny, $nm);
    }

    /**
     * Bygger en kronologisk sekvens av $count månader som slutar på $endMonth.
     *
     * @return list<array{year: int, month: int, ym: string, month_end: string}>
     */
    private function buildMonthSequence(string $endMonth, int $count): array
    {
        [$endYear, $endM] = array_map('intval', explode('-', $endMonth));
        $totalEnd = $endYear * 12 + ($endM - 1);
        $list = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $idx = $totalEnd - $i;
            $y = intdiv($idx, 12);
            $m = ($idx % 12) + 1;
            $days = (int) date('t', mktime(0, 0, 0, $m, 1, $y));
            $list[] = [
                'year'      => $y,
                'month'     => $m,
                'ym'        => sprintf('%04d-%02d', $y, $m),
                'month_end' => sprintf('%04d-%02d-%02d', $y, $m, $days),
            ];
        }
        return $list;
    }

    private function formatMonthAxisLabel(int $year, int $month, bool $withShortYear): string
    {
        $base = self::MONTH_LABELS_SV[$month] ?? (string) $month;
        if (!$withShortYear) {
            return $base;
        }
        return sprintf('%s %02d', $base, $year % 100);
    }

    private function nextYearMonth(string $ym): string
    {
        $y = (int) substr($ym, 0, 4);
        $m = (int) substr($ym, 5, 2);
        $m++;
        if ($m > 12) {
            $m = 1;
            $y++;
        }
        return sprintf('%04d-%02d', $y, $m);
    }

    /**
     * Returnerar min/max YYYY-MM med data för familjen (för rimliga gränser i månadsväljaren).
     *
     * @return array{min: string, max: string}
     */
    private function resolveAvailableMonthsRange(int $familyId, string $endMonth, string $currentYm): array
    {
        $minYm = $currentYm;
        $maxYm = $currentYm;
        if ($endMonth < $minYm) {
            $minYm = $endMonth;
        }
        if ($endMonth > $maxYm) {
            $maxYm = $endMonth;
        }

        $dateQueries = [
            ['bank_transactions', 'booking_date', "AND review_status <> 'QUARANTINE'"],
            ['account_balance_snapshots', 'snapshot_date', ''],
            ['investment_performance_snapshots', 'snapshot_date', ''],
            ['investment_transactions', 'transaction_date', 'AND is_quarantined = 0'],
        ];
        foreach ($dateQueries as [$table, $col, $extraWhere]) {
            if (!CorporateActionEngine::hasTable($this->pdo, $table)) {
                continue;
            }
            try {
                $stmt = $this->pdo->prepare(
                    "SELECT MIN({$col}) AS min_dt, MAX({$col}) AS max_dt
                     FROM {$table}
                     WHERE family_id = :fid {$extraWhere}"
                );
                $stmt->execute([':fid' => $familyId]);
                $row = $stmt->fetch();
                if (is_array($row)) {
                    $minDt = isset($row['min_dt']) && $row['min_dt'] !== null ? substr((string) $row['min_dt'], 0, 7) : '';
                    $maxDt = isset($row['max_dt']) && $row['max_dt'] !== null ? substr((string) $row['max_dt'], 0, 7) : '';
                    if (preg_match('/^\d{4}-\d{2}$/', $minDt) === 1 && $minDt < $minYm) {
                        $minYm = $minDt;
                    }
                    if (preg_match('/^\d{4}-\d{2}$/', $maxDt) === 1 && $maxDt > $maxYm) {
                        $maxYm = $maxDt;
                    }
                }
            } catch (Throwable) {
            }
        }

        if (CorporateActionEngine::hasTable($this->pdo, 'budget_versions')) {
            try {
                $bStmt = $this->pdo->prepare(
                    'SELECT MIN(budget_year) AS min_yr, MAX(budget_year) AS max_yr
                     FROM budget_versions
                     WHERE family_id = :fid'
                );
                $bStmt->execute([':fid' => $familyId]);
                $bRow = $bStmt->fetch();
                if (is_array($bRow)) {
                    if (isset($bRow['min_yr']) && $bRow['min_yr'] !== null) {
                        $bMin = sprintf('%04d-01', (int) $bRow['min_yr']);
                        if ($bMin < $minYm) {
                            $minYm = $bMin;
                        }
                    }
                    if (isset($bRow['max_yr']) && $bRow['max_yr'] !== null) {
                        $bMax = sprintf('%04d-12', (int) $bRow['max_yr']);
                        if ($bMax > $maxYm) {
                            $maxYm = $bMax;
                        }
                    }
                }
            } catch (Throwable) {
            }
        }

        // Fallback: garantera minst 12 månaders väljbara steg bakåt samt standardprognos (+6 mån) framåt
        $fallbackMin = $this->buildMonthSequence($currentYm, 12)[0]['ym'];
        if ($minYm > $fallbackMin) {
            $minYm = $fallbackMin;
        }
        $defaultEndYm = $this->shiftYearMonth($currentYm, 6);
        if ($maxYm < $defaultEndYm) {
            $maxYm = $defaultEndYm;
        }

        return ['min' => $minYm, 'max' => $maxYm];
    }

    /**
     * Bygger 12-månaders kassaflödesseria + äkta R12-snitt från 23 månaders underlag (100 % DecimalMath).
     * Returnerar även månadsvis budgetuppdelning (INCOME, EXPENSE, SAVING, DEBT_AMORTIZATION) för
     * deterministisk framtidsprojicering i Likviditet & Nettoförmögenhet.
     *
     * @param list<array{year: int, month: int, ym: string, month_end: string}> $months23
     * @param array<string, mixed> $primaryBudgetData
     * @return array{
     *   monthly: list<array<string, mixed>>,
     *   r12: list<array<string, mixed>>,
     *   forecast_count: int,
     *   budget_by_ym: array<string, array{income: string, expense: string, saving: string, debt_amortization: string}>
     * }
     */
    private function buildCashflowSeries(
        int $familyId,
        array $months23,
        bool $crossesYear,
        BudgetAndForecastEngine $budgetEngine,
        int $primaryYear,
        array $primaryBudgetData,
        string $extraMode,
        string $budgetVersion,
        string $liveYm,
        int $currentCalendarYear,
        int $currentCalendarMonth
    ): array {
        $yearsNeeded = [];
        foreach ($months23 as $mi) {
            $yearsNeeded[$mi['year']] = true;
        }
        // Inkludera även mellanliggande kalenderår mellan liveYm och fönstrets slutmånad för framtida prognosbrygga
        $liveYear = (int) substr($liveYm, 0, 4);
        $lastYear = $months23 !== [] ? $months23[count($months23) - 1]['year'] : $liveYear;
        if ($lastYear >= $liveYear) {
            for ($bridgeYr = $liveYear; $bridgeYr <= $lastYear; $bridgeYr++) {
                $yearsNeeded[$bridgeYr] = true;
            }
        }
        ksort($yearsNeeded);

        $budgetByYear = [];
        foreach (array_keys($yearsNeeded) as $calYear) {
            if ($calYear === $primaryYear) {
                $budgetByYear[$calYear] = $primaryBudgetData;
                continue;
            }
            $calYtd = ($calYear === $currentCalendarYear)
                ? $currentCalendarMonth
                : (($calYear < $currentCalendarYear) ? 12 : 0);
            try {
                $budgetByYear[$calYear] = $budgetEngine->getBudgetOverview($familyId, $calYear, $extraMode, $calYtd);
            } catch (Throwable) {
                $budgetByYear[$calYear] = ['groups' => []];
            }
        }

        // Aggregera månatlig inkomst & utgift per YYYY-MM samt separat 4-flödes budgetuppdelning för prognos
        $aggByYm = [];
        $budgetBreakdownByYm = [];
        foreach ($yearsNeeded as $calYear => $_) {
            $groups = is_array($budgetByYear[$calYear]['groups'] ?? null) ? $budgetByYear[$calYear]['groups'] : [];
            $incBud = array_fill(1, 12, '0.00');
            $incAct = array_fill(1, 12, '0.00');
            $expBud = array_fill(1, 12, '0.00');
            $expAct = array_fill(1, 12, '0.00');
            $pureExpBud = array_fill(1, 12, '0.00');
            $savBud = array_fill(1, 12, '0.00');
            $amortBud = array_fill(1, 12, '0.00');

            foreach ($groups as $g) {
                $flowType = (string) ($g['flow_type'] ?? 'EXPENSE');
                foreach ($g['categories'] ?? [] as $c) {
                    $mBudArr = ($calYear === $primaryYear && $budgetVersion === 'initial') ? ($c['months_v1'] ?? []) : ($c['months'] ?? []);
                    $mActArr = $c['months_actual'] ?? [];
                    for ($m = 1; $m <= 12; $m++) {
                        $mb = DecimalMath::normalize((string) ($mBudArr[$m] ?? '0.00'), 2);
                        $ma = DecimalMath::normalize((string) ($mActArr[$m] ?? '0.00'), 2);
                        if ($flowType === 'INCOME') {
                            $incBud[$m] = DecimalMath::add($incBud[$m], $mb, 2);
                            $incAct[$m] = DecimalMath::add($incAct[$m], $ma, 2);
                        } elseif ($flowType === 'EXPENSE') {
                            $expBud[$m] = DecimalMath::add($expBud[$m], $mb, 2);
                            $expAct[$m] = DecimalMath::add($expAct[$m], $ma, 2);
                            $pureExpBud[$m] = DecimalMath::add($pureExpBud[$m], $mb, 2);
                        } elseif ($flowType === 'DEBT_AMORTIZATION') {
                            $expBud[$m] = DecimalMath::add($expBud[$m], $mb, 2);
                            $expAct[$m] = DecimalMath::add($expAct[$m], $ma, 2);
                            $amortBud[$m] = DecimalMath::add($amortBud[$m], $mb, 2);
                        } elseif ($flowType === 'SAVING') {
                            $savBud[$m] = DecimalMath::add($savBud[$m], $mb, 2);
                        }
                    }
                }
            }

            for ($m = 1; $m <= 12; $m++) {
                $ymKey = sprintf('%04d-%02d', $calYear, $m);
                $aggByYm[$ymKey] = [
                    'income_budget'  => $incBud[$m],
                    'income_actual'  => $incAct[$m],
                    'expense_budget' => $expBud[$m],
                    'expense_actual' => $expAct[$m],
                ];
                $budgetBreakdownByYm[$ymKey] = [
                    'income'            => $incBud[$m],
                    'expense'           => $pureExpBud[$m],
                    'saving'            => $savBud[$m],
                    'debt_amortization' => $amortBud[$m],
                ];
            }
        }

        // Hitta tidigaste kassaflödesmånad för korrekt R12-nämnare (< 12 månader om historik saknas)
        $earliestCfYm = null;
        if (CorporateActionEngine::hasTable($this->pdo, 'bank_transactions')) {
            try {
                $eStmt = $this->pdo->prepare(
                    "SELECT MIN(booking_date) FROM bank_transactions
                     WHERE family_id = :fid AND review_status <> 'QUARANTINE' AND is_internal_transfer = 0"
                );
                $eStmt->execute([':fid' => $familyId]);
                $minDt = $eStmt->fetchColumn();
                if (is_string($minDt) && strlen($minDt) >= 7) {
                    $candidate = substr($minDt, 0, 7);
                    if (preg_match('/^\d{4}-\d{2}$/', $candidate) === 1) {
                        $earliestCfYm = $candidate;
                    }
                }
            } catch (Throwable) {
            }
        }

        // Bygg 23 månaders basarray
        $rows23 = [];
        foreach ($months23 as $mi) {
            $ym = $mi['ym'];
            $a = $aggByYm[$ym] ?? [
                'income_budget'  => '0.00',
                'income_actual'  => '0.00',
                'expense_budget' => '0.00',
                'expense_actual' => '0.00',
            ];
            $isActual = $ym <= $liveYm;
            $netBud = DecimalMath::sub($a['income_budget'], $a['expense_budget'], 2);
            $netAct = DecimalMath::sub($a['income_actual'], $a['expense_actual'], 2);
            $hasAnyNonZero = (
                DecimalMath::compare($a['income_actual'], '0.00', 2) !== 0
                || DecimalMath::compare($a['expense_actual'], '0.00', 2) !== 0
                || DecimalMath::compare($a['income_budget'], '0.00', 2) !== 0
                || DecimalMath::compare($a['expense_budget'], '0.00', 2) !== 0
            );
            if ($hasAnyNonZero && ($earliestCfYm === null || $ym < $earliestCfYm)) {
                $earliestCfYm = $ym;
            }

            $rows23[] = [
                'year'           => $mi['year'],
                'month'          => $mi['month'],
                'ym'             => $ym,
                'label'          => $this->formatMonthAxisLabel($mi['year'], $mi['month'], $crossesYear),
                'is_actual'      => $isActual,
                'income_actual'  => $a['income_actual'],
                'expense_actual' => $a['expense_actual'],
                'income_budget'  => $a['income_budget'],
                'expense_budget' => $a['expense_budget'],
                'net_actual'     => $netAct,
                'net_budget'     => $netBud,
                'eff_income'     => $isActual ? $a['income_actual'] : $a['income_budget'],
                'eff_expense'    => $isActual ? $a['expense_actual'] : $a['expense_budget'],
                'eff_net'        => $isActual ? $netAct : $netBud,
            ];
        }

        // Slutliga 12 månader: monthly + ackumulerat + äkta R12-snitt
        $monthly = [];
        $r12 = [];
        $cumActFc = '0.00';
        $cumBud = '0.00';
        $forecastCount = 0;

        for ($i = 0; $i < 12; $i++) {
            $endIdx = 11 + $i;
            $row = $rows23[$endIdx];
            $isForecast = !$row['is_actual'];
            if ($isForecast) {
                $forecastCount++;
            }
            $cumBud = DecimalMath::add($cumBud, $row['net_budget'], 2);
            $cumActFc = DecimalMath::add($cumActFc, $row['eff_net'], 2);

            $monthly[] = [
                'year'                => $row['year'],
                'month'               => $row['month'],
                'ym'                  => $row['ym'],
                'label'               => $row['label'],
                'is_actual'           => $row['is_actual'],
                'is_current_month'    => ($row['ym'] === $liveYm),
                'is_forecast'         => $isForecast,
                'income_actual'       => DecimalMath::normalize($row['income_actual'], 2),
                'expense_actual'      => DecimalMath::normalize($row['expense_actual'], 2),
                'income_budget'       => DecimalMath::normalize($row['income_budget'], 2),
                'expense_budget'      => DecimalMath::normalize($row['expense_budget'], 2),
                'net_actual'          => $row['net_actual'],
                'net_budget'          => $row['net_budget'],
                'cum_actual_forecast' => $cumActFc,
                'cum_budget'          => $cumBud,
            ];

            $sumInc = '0.00';
            $sumExp = '0.00';
            $sumNet = '0.00';
            $sumIncBud = '0.00';
            $sumExpBud = '0.00';
            $sumNetBud = '0.00';
            $cnt = 0;

            for ($k = $endIdx - 11; $k <= $endIdx; $k++) {
                $r23 = $rows23[$k];
                if ($earliestCfYm !== null && $r23['ym'] < $earliestCfYm) {
                    continue;
                }
                if ($earliestCfYm === null) {
                    continue;
                }
                $sumInc = DecimalMath::add($sumInc, $r23['eff_income'], 2);
                $sumExp = DecimalMath::add($sumExp, $r23['eff_expense'], 2);
                $sumNet = DecimalMath::add($sumNet, $r23['eff_net'], 2);
                $sumIncBud = DecimalMath::add($sumIncBud, $r23['income_budget'], 2);
                $sumExpBud = DecimalMath::add($sumExpBud, $r23['expense_budget'], 2);
                $sumNetBud = DecimalMath::add($sumNetBud, $r23['net_budget'], 2);
                $cnt++;
            }

            if ($cnt > 0) {
                $divStr = (string) $cnt;
                $avgInc = DecimalMath::div($sumInc, $divStr, 2);
                $avgExp = DecimalMath::div($sumExp, $divStr, 2);
                $avgNet = DecimalMath::div($sumNet, $divStr, 2);
                $avgIncBud = DecimalMath::div($sumIncBud, $divStr, 2);
                $avgExpBud = DecimalMath::div($sumExpBud, $divStr, 2);
                $avgNetBud = DecimalMath::div($sumNetBud, $divStr, 2);
            } else {
                $avgInc = '0.00';
                $avgExp = '0.00';
                $avgNet = '0.00';
                $avgIncBud = '0.00';
                $avgExpBud = '0.00';
                $avgNetBud = '0.00';
            }

            $r12[] = [
                'year'             => $row['year'],
                'month'            => $row['month'],
                'ym'               => $row['ym'],
                'label'            => $row['label'],
                'is_actual'        => $row['is_actual'],
                'is_forecast'      => $isForecast,
                'income'           => $avgInc,
                'expense'          => $avgExp,
                'net_result'       => $avgNet,
                'income_budget'    => $avgIncBud,
                'expense_budget'   => $avgExpBud,
                'net_budget'       => $avgNetBud,
                'r12_months_count' => $cnt > 0 ? $cnt : 1,
            ];
        }

        return [
            'monthly'        => $monthly,
            'r12'            => $r12,
            'forecast_count' => $forecastCount,
            'budget_by_ym'   => $budgetBreakdownByYm,
        ];
    }

    /**
     * @param list<array{year: int, month: int, ym: string, month_end: string}> $months23
     * @param list<array<string, mixed>> $accounts
     * @param array<string, string> $currentTotals
     * @param array<string, array{income: string, expense: string, saving: string, debt_amortization: string}> $budgetByYm
     * @return array<string, mixed>
     */
    private function buildNetWorthSeries(
        int $familyId,
        array $months23,
        bool $crossesYear,
        string $liveYm,
        array $accounts,
        array $currentTotals,
        bool $includeRealEstate,
        bool $includePension = false,
        array $budgetByYm = [],
        string $periodLabel = ''
    ): array {
        $labels = [];
        $monthKeys = [];
        $liquidity = [];
        $investments = [];
        $pensionSeries = [];
        $realEstateDebt = [];
        $netWorth = [];
        $isForecastArr = [];

        $accountMeta = [];
        $liquidAccountIds = [];
        $invPortfolioAccountIds = [];
        $pensionPortfolioAccountIds = [];
        $earliestNwYm = null;
        $trackYm = static function (?string $dateOrYm) use (&$earliestNwYm): void {
            if ($dateOrYm === null || strlen($dateOrYm) < 7) {
                return;
            }
            $ym = substr($dateOrYm, 0, 7);
            if (preg_match('/^\d{4}-\d{2}$/', $ym) === 1 && ($earliestNwYm === null || $ym < $earliestNwYm)) {
                $earliestNwYm = $ym;
            }
        };

        foreach ($accounts as $acc) {
            if (empty($acc['include_in_net_worth'])) {
                continue;
            }
            $aid = (int) $acc['id'];
            $cat = (string) $acc['account_category'];
            $src = (string) ($acc['balance_source'] ?? 'OPENING');
            $openDate = isset($acc['opening_balance_date']) && $acc['opening_balance_date'] !== null && $acc['opening_balance_date'] !== ''
                ? (string) $acc['opening_balance_date']
                : null;
            $accountMeta[$aid] = [
                'category'             => $cat,
                'current'              => DecimalMath::normalize((string) ($acc['current_balance_sek'] ?? '0.00'), 2),
                'source'               => $src,
                'opening_balance_sek'  => DecimalMath::normalize((string) ($acc['opening_balance_sek'] ?? '0.00'), 2),
                'opening_balance_date' => $openDate,
            ];
            if ($openDate !== null) {
                $trackYm($openDate);
            }
            if ($cat === 'LIQUID_BANK' || $cat === 'CREDIT_CARD') {
                $liquidAccountIds[] = $aid;
            } elseif ($cat === 'INVESTMENT' && $src === 'PORTFOLIO') {
                $invPortfolioAccountIds[] = $aid;
            } elseif ($cat === 'PENSION' && $src === 'PORTFOLIO') {
                $pensionPortfolioAccountIds[] = $aid;
            }
        }

        // Ladda samtliga saldosnapshots (inkl. ev. framtida ankar-snapshot för bakåtrekonstruktion av bankkonton)
        $snapsByAccount = [];
        try {
            $stmt = $this->pdo->prepare(
                'SELECT account_id, snapshot_date, balance_sek
                 FROM account_balance_snapshots
                 WHERE family_id = :fid
                 ORDER BY snapshot_date ASC, id ASC'
            );
            $stmt->execute([':fid' => $familyId]);
            foreach ($stmt->fetchAll() ?: [] as $r) {
                $aid = (int) $r['account_id'];
                if (!isset($accountMeta[$aid])) {
                    continue;
                }
                if (in_array($accountMeta[$aid]['category'], ['INVESTMENT', 'PENSION'], true) && $accountMeta[$aid]['source'] === 'PORTFOLIO') {
                    continue;
                }
                $snDt = (string) $r['snapshot_date'];
                $trackYm($snDt);
                $snapsByAccount[$aid][] = [
                    'date'    => $snDt,
                    'balance' => DecimalMath::normalize((string) $r['balance_sek'], 2),
                ];
            }
        } catch (Throwable) {
            $snapsByAccount = [];
        }

        // Ladda banktransaktioner för aktiva LIQUID_BANK/CREDIT_CARD-konton (exkl. QUARANTINE) för snapshot-ankrad bakåtrekonstruktion
        $bankTxByAccount = [];
        if ($liquidAccountIds !== [] && CorporateActionEngine::hasTable($this->pdo, 'bank_transactions')) {
            try {
                $phLiq = implode(',', array_fill(0, count($liquidAccountIds), '?'));
                $txStmt = $this->pdo->prepare(
                    "SELECT account_id, booking_date, amount_sek
                     FROM bank_transactions
                     WHERE family_id = ? AND account_id IN ({$phLiq})
                       AND review_status <> 'QUARANTINE'
                     ORDER BY booking_date ASC, intra_day_seq ASC, id ASC"
                );
                $txStmt->execute(array_merge([$familyId], $liquidAccountIds));
                foreach ($txStmt->fetchAll() ?: [] as $tr) {
                    $aid = (int) $tr['account_id'];
                    $txDt = (string) $tr['booking_date'];
                    $trackYm($txDt);
                    $bankTxByAccount[$aid][] = [
                        'date'   => $txDt,
                        'amount' => DecimalMath::normalize((string) ($tr['amount_sek'] ?? '0.00'), 2),
                    ];
                }
            } catch (Throwable) {
                $bankTxByAccount = [];
            }
        }

        // Ladda historisk oinvesterad kassa per investerings-/pensionskonto (Avanza-kassa) via CorporateActionEngine
        $cashTimeline = [];
        if (
            ($invPortfolioAccountIds !== [] || ($includePension && $pensionPortfolioAccountIds !== []))
            && CorporateActionEngine::hasTable($this->pdo, 'investment_transactions')
        ) {
            try {
                $calc = (new CorporateActionEngine($this->pdo))->recalculateForFamily($familyId, false);
                $cashTimeline = is_array($calc['account_cash_timeline'] ?? null) ? $calc['account_cash_timeline'] : [];
                foreach ($cashTimeline as $tl) {
                    if (is_array($tl)) {
                        foreach (array_keys($tl) as $dtKey) {
                            $trackYm((string) $dtKey);
                        }
                    }
                }
            } catch (Throwable) {
                $cashTimeline = [];
            }
        }

        // Ladda historiska portföljsnapshots upp t.o.m. fönstrets sista dag
        $windowEndDate = $months23[count($months23) - 1]['month_end'];
        $invPerfSeries = [];
        $invPerfByAccount = [];
        $penPerfByAccount = [];

        if (CorporateActionEngine::hasTable($this->pdo, 'investment_performance_snapshots')) {
            $valueCol = CorporateActionEngine::hasColumn($this->pdo, 'investment_performance_snapshots', 'total_market_value_sek')
                ? 'total_market_value_sek'
                : 'total_value_sek';

            try {
                $pStmt = $this->pdo->prepare(
                    "SELECT snapshot_date, {$valueCol} AS market_value_sek
                     FROM investment_performance_snapshots
                     WHERE family_id = :fid AND account_id IS NULL AND snapshot_date <= :end_dt
                     ORDER BY snapshot_date ASC, id ASC"
                );
                $pStmt->execute([':fid' => $familyId, ':end_dt' => $windowEndDate]);
                foreach ($pStmt->fetchAll() ?: [] as $r) {
                    $dt = (string) $r['snapshot_date'];
                    $trackYm($dt);
                    $invPerfSeries[] = [
                        'date'  => $dt,
                        'value' => DecimalMath::normalize((string) $r['market_value_sek'], 2),
                    ];
                }
            } catch (Throwable) {
                $invPerfSeries = [];
            }

            $perAccIds = array_values(array_unique(array_merge(
                $invPortfolioAccountIds,
                $includePension ? $pensionPortfolioAccountIds : []
            )));
            if ($perAccIds !== []) {
                try {
                    $phAcc = implode(',', array_fill(0, count($perAccIds), '?'));
                    $paStmt = $this->pdo->prepare(
                        "SELECT account_id, snapshot_date, {$valueCol} AS market_value_sek
                         FROM investment_performance_snapshots
                         WHERE family_id = ? AND account_id IN ({$phAcc}) AND snapshot_date <= ?
                         ORDER BY snapshot_date ASC, id ASC"
                    );
                    $paStmt->execute(array_merge([$familyId], $perAccIds, [$windowEndDate]));
                    $invSet = array_flip($invPortfolioAccountIds);
                    foreach ($paStmt->fetchAll() ?: [] as $r) {
                        $aid = (int) $r['account_id'];
                        $dt = (string) $r['snapshot_date'];
                        $trackYm($dt);
                        $entry = [
                            'date'  => $dt,
                            'value' => DecimalMath::normalize((string) $r['market_value_sek'], 2),
                        ];
                        if (isset($invSet[$aid])) {
                            $invPerfByAccount[$aid][] = $entry;
                        } else {
                            $penPerfByAccount[$aid][] = $entry;
                        }
                    }
                } catch (Throwable) {
                    $invPerfByAccount = [];
                    $penPerfByAccount = [];
                }
            }
        }

        // Förberäkna deterministisk budgetbaserad månadsprognos för alla framtida månader (> $liveYm).
        // Om det valda 12-månadersfönstret börjar i framtiden bryggas mellanliggande månader automatiskt.
        $projectedByYm = [];
        $lastYm23 = $months23 !== [] ? $months23[count($months23) - 1]['ym'] : $liveYm;
        if ($lastYm23 > $liveYm) {
            $pLiq = DecimalMath::normalize((string) ($currentTotals['available_liquidity_sek'] ?? '0.00'), 2);
            $pInv = DecimalMath::normalize((string) ($currentTotals['investments_sek'] ?? '0.00'), 2);
            $pPen = $includePension
                ? DecimalMath::normalize((string) ($currentTotals['pension_sek'] ?? '0.00'), 2)
                : '0.00';
            $pRe = DecimalMath::normalize((string) ($currentTotals['real_estate_and_debt_sek'] ?? '0.00'), 2);
            $pNw = DecimalMath::normalize((string) ($currentTotals['net_worth_sek'] ?? '0.00'), 2);

            $stepYm = $this->nextYearMonth($liveYm);
            while ($stepYm <= $lastYm23) {
                $b = $budgetByYm[$stepYm] ?? [
                    'income'            => '0.00',
                    'expense'           => '0.00',
                    'saving'            => '0.00',
                    'debt_amortization' => '0.00',
                ];
                $bInc = DecimalMath::normalize((string) ($b['income'] ?? '0.00'), 2);
                $bExp = DecimalMath::normalize((string) ($b['expense'] ?? '0.00'), 2);
                $bSav = DecimalMath::normalize((string) ($b['saving'] ?? '0.00'), 2);
                $bAmort = DecimalMath::normalize((string) ($b['debt_amortization'] ?? '0.00'), 2);

                $pLiq = DecimalMath::sub(
                    DecimalMath::sub(
                        DecimalMath::sub(
                            DecimalMath::add($pLiq, $bInc, 2),
                            $bExp,
                            2
                        ),
                        $bSav,
                        2
                    ),
                    $bAmort,
                    2
                );
                $pInv = DecimalMath::add($pInv, $bSav, 2);
                $pRe = DecimalMath::add($pRe, $bAmort, 2);
                $pNw = DecimalMath::sub(DecimalMath::add($pNw, $bInc, 2), $bExp, 2);

                $projectedByYm[$stepYm] = [
                    'liquidity'        => $pLiq,
                    'investments'      => $pInv,
                    'pension'          => $pPen,
                    'real_estate_debt' => $pRe,
                    'net_worth'        => $pNw,
                ];
                $stepYm = $this->nextYearMonth($stepYm);
            }
        }

        // Beräkna samtliga 23 månadsslutsvärden med DecimalMath
        $pts23 = [];
        foreach ($months23 as $mi) {
            $monthEnd = $mi['month_end'];
            $ym = $mi['ym'];

            if ($ym > $liveYm) {
                $proj = $projectedByYm[$ym] ?? [
                    'liquidity'        => $currentTotals['available_liquidity_sek'],
                    'investments'      => $currentTotals['investments_sek'],
                    'pension'          => $includePension ? ($currentTotals['pension_sek'] ?? '0.00') : '0.00',
                    'real_estate_debt' => $currentTotals['real_estate_and_debt_sek'],
                    'net_worth'        => $currentTotals['net_worth_sek'],
                ];
                $pts23[] = [
                    'year'             => $mi['year'],
                    'month'            => $mi['month'],
                    'ym'               => $ym,
                    'is_forecast'      => true,
                    'liquidity'        => $proj['liquidity'],
                    'investments'      => $proj['investments'],
                    'pension'          => $includePension ? $proj['pension'] : '0.00',
                    'real_estate_debt' => $proj['real_estate_debt'],
                    'net_worth'        => $proj['net_worth'],
                ];
                continue;
            }

            if ($ym === $liveYm) {
                $liq = $currentTotals['available_liquidity_sek'];
                $inv = $currentTotals['investments_sek'];
                $pen = $currentTotals['pension_sek'] ?? '0.00';
                $rec = $currentTotals['receivables_sek'];
                $re = $currentTotals['real_estate_and_debt_sek'];
                $nw = $currentTotals['net_worth_sek'];
            } else {
                $liq = '0.00';
                $invFromSnaps = '0.00';
                $pen = '0.00';
                $rec = '0.00';
                $re = '0.00';

                foreach ($accountMeta as $aid => $meta) {
                    $cat = $meta['category'];
                    if ($cat === 'PENSION' && $meta['source'] === 'PORTFOLIO') {
                        if ($includePension) {
                            $pSec = $this->latestValueUpToDate($penPerfByAccount[$aid] ?? [], $monthEnd) ?? '0.00';
                            $pCash = $this->resolveCashOnDate($cashTimeline[$aid] ?? [], $monthEnd);
                            $pen = DecimalMath::add($pen, DecimalMath::add($pSec, $pCash, 2), 2);
                        }
                        continue;
                    }

                    $balAtEnd = $this->resolveAccountBalanceAtDate(
                        $meta,
                        $snapsByAccount[$aid] ?? [],
                        $bankTxByAccount[$aid] ?? [],
                        $monthEnd
                    );

                    if ($balAtEnd === null) {
                        continue;
                    }
                    match ($cat) {
                        'LIQUID_BANK', 'CREDIT_CARD' => $liq = DecimalMath::add($liq, $balAtEnd, 2),
                        'INVESTMENT'                 => $invFromSnaps = DecimalMath::add($invFromSnaps, $balAtEnd, 2),
                        'PENSION'                    => $pen = DecimalMath::add($pen, $balAtEnd, 2),
                        'RECEIVABLE'                 => $rec = DecimalMath::add($rec, $balAtEnd, 2),
                        'LIABILITY', 'MANUAL_ASSET'  => $re = DecimalMath::add($re, $balAtEnd, 2),
                        default                      => null,
                    };
                }

                $invSec = $this->latestValueUpToDate($invPerfSeries, $monthEnd);
                if ($invSec === null && $invPerfByAccount !== []) {
                    $sumAccInv = '0.00';
                    $hasAnyAccInv = false;
                    foreach ($invPerfByAccount as $series) {
                        $val = $this->latestValueUpToDate($series, $monthEnd);
                        if ($val !== null) {
                            $sumAccInv = DecimalMath::add($sumAccInv, $val, 2);
                            $hasAnyAccInv = true;
                        }
                    }
                    if ($hasAnyAccInv) {
                        $invSec = $sumAccInv;
                    }
                }
                if ($invSec === null) {
                    $invSec = '0.00';
                }

                $invCash = '0.00';
                foreach ($invPortfolioAccountIds as $iaid) {
                    $invCash = DecimalMath::add(
                        $invCash,
                        $this->resolveCashOnDate($cashTimeline[$iaid] ?? [], $monthEnd),
                        2
                    );
                }

                $inv = DecimalMath::add(DecimalMath::add($invSec, $invCash, 2), $invFromSnaps, 2);

                $nw = DecimalMath::add(DecimalMath::add($liq, $inv, 2), $rec, 2);
                if ($includePension) {
                    $nw = DecimalMath::add($nw, $pen, 2);
                }
                if ($includeRealEstate) {
                    $nw = DecimalMath::add($nw, $re, 2);
                }
            }

            $pts23[] = [
                'year'             => $mi['year'],
                'month'            => $mi['month'],
                'ym'               => $ym,
                'is_forecast'      => false,
                'liquidity'        => $liq,
                'investments'      => $inv,
                'pension'          => $includePension ? $pen : '0.00',
                'real_estate_debt' => $re,
                'net_worth'        => $nw,
            ];
        }

        // Skapa 12-månaders visningsserier + äkta R12-snitt
        $r12Liq = [];
        $r12Inv = [];
        $r12Pen = [];
        $r12Re = [];
        $r12Nw = [];
        $r12Counts = [];
        $forecastCount = 0;

        for ($i = 0; $i < 12; $i++) {
            $endIdx = 11 + $i;
            $pt = $pts23[$endIdx];
            $isFc = !empty($pt['is_forecast']);
            if ($isFc) {
                $forecastCount++;
            }
            $labels[] = $this->formatMonthAxisLabel($pt['year'], $pt['month'], $crossesYear);
            $monthKeys[] = $pt['ym'];
            $isForecastArr[] = $isFc;
            $liquidity[] = (float) $pt['liquidity'];
            $investments[] = (float) $pt['investments'];
            $pensionSeries[] = (float) $pt['pension'];
            $realEstateDebt[] = (float) $pt['real_estate_debt'];
            $netWorth[] = (float) $pt['net_worth'];

            $sumLiq = '0.00';
            $sumInv = '0.00';
            $sumPen = '0.00';
            $sumRe = '0.00';
            $sumNw = '0.00';
            $cnt = 0;

            for ($k = $endIdx - 11; $k <= $endIdx; $k++) {
                $p23 = $pts23[$k];
                if ($earliestNwYm !== null && $p23['ym'] < $earliestNwYm) {
                    continue;
                }
                if (
                    $earliestNwYm === null
                    && DecimalMath::compare($p23['liquidity'], '0.00', 2) === 0
                    && DecimalMath::compare($p23['investments'], '0.00', 2) === 0
                    && DecimalMath::compare($p23['net_worth'], '0.00', 2) === 0
                ) {
                    continue;
                }
                $sumLiq = DecimalMath::add($sumLiq, $p23['liquidity'], 2);
                $sumInv = DecimalMath::add($sumInv, $p23['investments'], 2);
                $sumPen = DecimalMath::add($sumPen, $p23['pension'], 2);
                $sumRe = DecimalMath::add($sumRe, $p23['real_estate_debt'], 2);
                $sumNw = DecimalMath::add($sumNw, $p23['net_worth'], 2);
                $cnt++;
            }

            if ($cnt > 0) {
                $divStr = (string) $cnt;
                $r12Liq[] = (float) DecimalMath::div($sumLiq, $divStr, 2);
                $r12Inv[] = (float) DecimalMath::div($sumInv, $divStr, 2);
                $r12Pen[] = (float) DecimalMath::div($sumPen, $divStr, 2);
                $r12Re[] = (float) DecimalMath::div($sumRe, $divStr, 2);
                $r12Nw[] = (float) DecimalMath::div($sumNw, $divStr, 2);
                $r12Counts[] = $cnt;
            } else {
                $r12Liq[] = 0.0;
                $r12Inv[] = 0.0;
                $r12Pen[] = 0.0;
                $r12Re[] = 0.0;
                $r12Nw[] = 0.0;
                $r12Counts[] = 1;
            }
        }

        return [
            'labels'           => $labels,
            'months'           => $monthKeys,
            'is_forecast'      => $isForecastArr,
            'forecast_count'   => $forecastCount,
            'period_label'     => $periodLabel,
            'liquidity'        => $liquidity,
            'investments'      => $investments,
            'pension'          => $pensionSeries,
            'real_estate_debt' => $realEstateDebt,
            'net_worth'        => $netWorth,
            'rolling_12m_avg'  => [
                'liquidity'        => $r12Liq,
                'investments'      => $r12Inv,
                'pension'          => $r12Pen,
                'real_estate_debt' => $r12Re,
                'net_worth'        => $r12Nw,
                'r12_months_count' => $r12Counts,
            ],
        ];
    }

    /**
     * Hämtar senaste värdet med date <= $targetDate (deterministisk forward-fill över månad/år).
     *
     * @param list<array{date: string, value: string}> $series
     */
    private function latestValueUpToDate(array $series, string $targetDate): ?string
    {
        $best = null;
        foreach ($series as $pt) {
            if ($pt['date'] <= $targetDate) {
                $best = $pt['value'];
            } else {
                break;
            }
        }
        return $best;
    }

    /**
     * Hämtar senaste kontantsaldot (Avanza-kassa) med datum <= $targetDate ur account_cash_timeline.
     *
     * @param array<string, string> $timeline
     */
    private function resolveCashOnDate(array $timeline, string $targetDate): string
    {
        if ($timeline === []) {
            return '0.00';
        }
        $bestDate = null;
        $bestVal = '0.00';
        foreach ($timeline as $date => $bal) {
            $d = (string) $date;
            if ($d <= $targetDate && ($bestDate === null || $d > $bestDate)) {
                $bestDate = $d;
                $bestVal = DecimalMath::normalize((string) $bal, 2);
            }
        }
        return $bestVal;
    }

    /**
     * Beräknar ett kontos saldo per $monthEnd deterministiskt, strikt ankrat mot account_balance_snapshots:
     *
     * Bank & kreditkort (LIQUID_BANK / CREDIT_CARD):
     * 1) Om $prevSnap (<= $monthEnd) finns och det saknas framtida ankar-snapshot ELLER inga
     *    banktransaktioner ligger i ($prevSnap, $nextSnap]: returnera $prevSnap (exakt forward-fill).
     * 2) Om $nextSnap (> $monthEnd) finns: bakåtrekonstruera från $nextSnap:
     *    saldo(M) = snapshot_saldo - SUM(bank_transactions.amount_sek WHERE M < booking_date <= snapshot_date).
     *    (Transaktioner efter snapshot_date inkluderas aldrig; QUARANTINE-rader filtreras bort före anrop.)
     * 3) Om inga snapshots alls finns: opening_balance_sek + SUM(amount_sek WHERE booking_date <= M),
     *    samma källa som AccountService::listAccounts().
     *
     * Övriga kontoklasser:
     * 1) Senaste snapshot <= $monthEnd (forward-fill)
     * 2) Tidigaste snapshot > $monthEnd (om opening_balance_date saknas eller <= $monthEnd)
     * 3) opening_balance_sek om skilt från 0 och giltigt per $monthEnd
     *
     * @param array{category: string, current: string, source: string, opening_balance_sek: string, opening_balance_date: ?string} $meta
     * @param list<array{date: string, balance: string}> $snaps
     * @param list<array{date: string, amount: string}> $txs
     */
    private function resolveAccountBalanceAtDate(array $meta, array $snaps, array $txs, string $monthEnd): ?string
    {
        $prevSnap = null;
        $nextSnap = null;
        foreach ($snaps as $sn) {
            if ($sn['date'] <= $monthEnd) {
                $prevSnap = $sn;
            } elseif ($nextSnap === null) {
                $nextSnap = $sn;
                break;
            }
        }

        $cat = $meta['category'];
        if ($cat === 'LIQUID_BANK' || $cat === 'CREDIT_CARD') {
            // 1. Exakt snapshot på månadsslutet vinner alltid, samt forward-fill om inget framtida ankare/mellantransaktioner finns
            if ($prevSnap !== null) {
                if ($prevSnap['date'] === $monthEnd || $nextSnap === null) {
                    return $prevSnap['balance'];
                }
                $hasTxBetweenSnaps = false;
                foreach ($txs as $tx) {
                    if ($tx['date'] > $prevSnap['date'] && $tx['date'] <= $nextSnap['date']) {
                        $hasTxBetweenSnaps = true;
                        break;
                    }
                }
                if (!$hasTxBetweenSnaps) {
                    return $prevSnap['balance'];
                }
            }

            // 2. Ankrad bakåtrekonstruktion från tidigaste snapshot > $monthEnd
            if ($nextSnap !== null) {
                $anchorDate = $nextSnap['date'];
                $betweenSum = '0.00';
                $hasTxUpToAnchor = false;
                foreach ($txs as $tx) {
                    if ($tx['date'] <= $anchorDate) {
                        $hasTxUpToAnchor = true;
                        if ($tx['date'] > $monthEnd) {
                            $betweenSum = DecimalMath::add($betweenSum, $tx['amount'], 2);
                        }
                    } else {
                        break;
                    }
                }
                if (
                    $hasTxUpToAnchor
                    || ($txs === [] && ($meta['opening_balance_date'] === null || $meta['opening_balance_date'] <= $monthEnd))
                ) {
                    return DecimalMath::sub($nextSnap['balance'], $betweenSum, 2);
                }
            }

            // 3. Inga snapshots alls: opening_balance_sek + ackumulerade transaktioner <= $monthEnd
            if ($prevSnap === null && $nextSnap === null) {
                $hasTxUpToEnd = false;
                $txSumUpToEnd = '0.00';
                foreach ($txs as $tx) {
                    if ($tx['date'] <= $monthEnd) {
                        $hasTxUpToEnd = true;
                        $txSumUpToEnd = DecimalMath::add($txSumUpToEnd, $tx['amount'], 2);
                    } else {
                        break;
                    }
                }
                if ($hasTxUpToEnd || ($meta['opening_balance_date'] !== null && $meta['opening_balance_date'] <= $monthEnd)) {
                    return DecimalMath::add($meta['opening_balance_sek'], $txSumUpToEnd, 2);
                }
            }

            return $prevSnap !== null ? $prevSnap['balance'] : null;
        }

        // Övriga kontoklasser: forward-fill från tidigare snapshot, annars framtida ankar-snapshot, annars öppningssaldo
        if ($prevSnap !== null) {
            return $prevSnap['balance'];
        }
        if (
            $nextSnap !== null
            && ($meta['opening_balance_date'] === null || $meta['opening_balance_date'] <= $monthEnd)
        ) {
            return $nextSnap['balance'];
        }
        if (
            DecimalMath::compare($meta['opening_balance_sek'], '0.00', 2) !== 0
            && ($meta['opening_balance_date'] === null || $meta['opening_balance_date'] <= $monthEnd)
        ) {
            return $meta['opening_balance_sek'];
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadActionItems(int $familyId, int $unreconciledAccounts, ?int $userId = null): array
    {
        $uncategorized = 0;
        $needsReview = 0;
        $quarantine = 0;
        $pendingStaging = 0;

        try {
            $visibleIds = (new AccountVisibilityService($this->pdo))->getVisibleAccountIds($familyId, $userId, 'include', false);
            if ($visibleIds !== []) {
                $uncatSql = TransactionService::buildUncategorizedConditionSql('bt', 'a');
                $params = [':fid' => $familyId];
                $visPh = [];
                foreach (array_values($visibleIds) as $vi => $vid) {
                    $pk = ':vis_u_' . $vi;
                    $visPh[] = $pk;
                    $params[$pk] = $vid;
                }
                $s = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM bank_transactions bt
                     INNER JOIN accounts a ON a.id = bt.account_id AND a.family_id = bt.family_id
                     WHERE bt.family_id = :fid
                       AND bt.account_id IN (" . implode(',', $visPh) . ")
                       AND {$uncatSql}"
                );
                $s->execute($params);
                $uncategorized = (int) $s->fetchColumn();
            }
        } catch (Throwable) {
        }

        try {
            $s = $this->pdo->prepare(
                "SELECT COUNT(*) FROM bank_transactions
                 WHERE family_id = :fid AND review_status = 'NEEDS_REVIEW'
                   AND is_internal_transfer = 0"
            );
            $s->execute([':fid' => $familyId]);
            $needsReview = (int) $s->fetchColumn();
        } catch (Throwable) {
        }

        try {
            $s = $this->pdo->prepare(
                "SELECT COUNT(*) FROM import_staging_rows
                 WHERE family_id = :fid AND status = 'QUARANTINE'"
            );
            $s->execute([':fid' => $familyId]);
            $quarantine = (int) $s->fetchColumn();
        } catch (Throwable) {
        }

        try {
            $s = $this->pdo->prepare(
                "SELECT COUNT(*) FROM import_staging_sessions
                 WHERE family_id = :fid AND status = 'AWAITING_CONFIRMATION'
                   AND expires_at >= CURRENT_TIMESTAMP"
            );
            $s->execute([':fid' => $familyId]);
            $pendingStaging = (int) $s->fetchColumn();
        } catch (Throwable) {
        }

        return [
            [
                'key'   => 'uncategorized',
                'label' => 'Okategoriserade transaktioner',
                'count' => $uncategorized,
                'tone'  => $uncategorized > 0 ? 'amber' : 'emerald',
                'href'  => '/transactions?tab=all&source=UNASSIGNED',
            ],
            [
                'key'   => 'needs_review',
                'label' => 'Att granska / tvetydiga poster',
                'count' => $needsReview,
                'tone'  => $needsReview > 0 ? 'amber' : 'emerald',
                'href'  => '/transactions?tab=review&needs_review=1',
            ],
            [
                'key'   => 'quarantine',
                'label' => 'Karantänrader vid import',
                'count' => $quarantine,
                'tone'  => $quarantine > 0 ? 'rose' : 'emerald',
                'href'  => '/import',
            ],
            [
                'key'   => 'pending_staging',
                'label' => 'Väntande importbekräftelser',
                'count' => $pendingStaging,
                'tone'  => $pendingStaging > 0 ? 'amber' : 'emerald',
                'href'  => '/import',
            ],
            [
                'key'   => 'unreconciled_accounts',
                'label' => 'Konton att stämma av',
                'count' => $unreconciledAccounts,
                'tone'  => $unreconciledAccounts > 0 ? 'amber' : 'emerald',
                'href'  => '/admin?tab=accounts&reconcile=1',
            ],
        ];
    }

    private static function resolveStatusTone(string $flowType, string $actual, string $budget): string
    {
        $util = DecimalMath::percent($actual, $budget, 1);
        if ($util === null) {
            return DecimalMath::compare($actual, '0', 2) === 0 ? 'favorable' : 'warning';
        }
        if ($flowType === 'INCOME') {
            if (DecimalMath::compare($util, '100', 1) >= 0) {
                return 'favorable';
            }
            if (DecimalMath::compare($util, '90', 1) >= 0) {
                return 'warning';
            }
            return 'unfavorable';
        }
        if ($flowType === 'SAVING') {
            if (DecimalMath::compare($util, '100', 1) >= 0) {
                return 'favorable';
            }
            if (DecimalMath::compare($util, '80', 1) >= 0) {
                return 'warning';
            }
            return 'unfavorable';
        }
        if (DecimalMath::compare($util, '100', 1) > 0) {
            return 'unfavorable';
        }
        if (DecimalMath::compare($util, '90', 1) >= 0) {
            return 'warning';
        }
        return 'favorable';
    }

    private static function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $str = strtolower(trim((string) $value));
        return in_array($str, ['1', 'true', 'yes', 'on'], true);
    }
}
