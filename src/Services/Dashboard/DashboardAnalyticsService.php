<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Dashboard;

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Services\Accounts\AccountService;
use MinEkonomi\Services\Budget\BudgetAndForecastEngine;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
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
        if (!in_array($budgetVersion, ['current', 'initial'], true)) {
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

        // 1. Budget & utfall från befintlig motor (100 % bcmath)
        $budgetEngine = new BudgetAndForecastEngine($this->pdo);
        $budgetData = $budgetEngine->getBudgetOverview($familyId, $year, $extraMode, $ytdMonth);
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

        // 5. Månadsvis kassaflöde & ackumulerad prognoslinje
        $monthlyCashflow = [];
        $cumActFc = '0.00';
        $cumBud = '0.00';
        for ($m = 1; $m <= 12; $m++) {
            $ib = $monthlyIncomeBudget[$m];
            $ia = $monthlyIncomeActual[$m];
            $eb = $monthlyExpenseBudget[$m];
            $ea = $monthlyExpenseActual[$m];
            $netBud = DecimalMath::sub($ib, $eb, 2);
            $netAct = DecimalMath::sub($ia, $ea, 2);
            $cumBud = DecimalMath::add($cumBud, $netBud, 2);
            $cumActFc = DecimalMath::add($cumActFc, ($m <= $ytdMonth ? $netAct : $netBud), 2);

            $monthlyCashflow[] = [
                'month'               => $m,
                'label'               => self::MONTH_LABELS_SV[$m],
                'is_actual'           => $m <= $ytdMonth,
                'income_actual'       => $ia,
                'expense_actual'      => $ea,
                'income_budget'       => $ib,
                'expense_budget'      => $eb,
                'net_actual'          => $netAct,
                'net_budget'          => $netBud,
                'cum_actual_forecast' => $cumActFc,
                'cum_budget'          => $cumBud,
            ];
        }

        // 6. Likviditets- & nettoförmögenhetskurva (12 månader)
        $netWorthSeries = $this->buildNetWorthSeries($familyId, $year, $ytdMonth, $accounts, $balanceData['totals'], $includeRealEstate, $includePension);

        // 7. Åtgärdskort
        $actionItems = $this->loadActionItems($familyId, $balanceData['unreconciled_count']);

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
                'ytd_month'             => $ytdMonth,
                'include_extraordinary' => $includeExtraordinary,
                'include_real_estate'   => $includeRealEstate,
                'include_pension'       => $includePension,
                'budget_version'        => $budgetVersion,
                'available_years'       => $budgetData['available_years'] ?? [$year],
                'has_budget'            => !empty($budgetData['has_budget']),
                'latest_version'        => $budgetData['latest_version'] ?? null,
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
                'monthly_cashflow' => $monthlyCashflow,
                'net_worth_series' => $netWorthSeries,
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

        $cutoff = date('Y-m-d', strtotime('-45 days'));

        foreach ($accounts as $acc) {
            $cat = (string) ($acc['account_category'] ?? 'LIQUID_BANK');
            if (!isset($buckets[$cat])) {
                continue;
            }
            $bal = DecimalMath::normalize((string) ($acc['current_balance_sek'] ?? '0.00'), 2);
            $asOf = $acc['balance_as_of_date'] !== null ? (string) $acc['balance_as_of_date'] : null;
            $cpStatus = $acc['latest_checkpoint_status'] !== null ? (string) $acc['latest_checkpoint_status'] : null;

            if ($cpStatus === 'DISCREPANCY') {
                $recStatus = 'DISCREPANCY';
                $unreconciled++;
            } elseif ($cpStatus === 'MATCHED' || ($asOf !== null && $asOf >= $cutoff)) {
                $recStatus = 'OK';
            } else {
                $recStatus = 'NEEDS_CHECK';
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
     * @param list<array<string, mixed>> $accounts
     * @param array<string, string> $currentTotals
     * @return array{labels: list<string>, liquidity: list<float>, investments: list<float>, real_estate_debt: list<float>, net_worth: list<float>}
     */
    private function buildNetWorthSeries(
        int $familyId,
        int $year,
        int $ytdMonth,
        array $accounts,
        array $currentTotals,
        bool $includeRealEstate,
        bool $includePension = false
    ): array {
        $labels = [];
        $liquidity = [];
        $investments = [];
        $pensionSeries = [];
        $realEstateDebt = [];
        $netWorth = [];

        $accountMeta = [];
        $liquidAccountIds = [];
        $invPortfolioAccountIds = [];
        $pensionPortfolioAccountIds = [];

        foreach ($accounts as $acc) {
            if (empty($acc['include_in_net_worth'])) {
                continue;
            }
            $aid = (int) $acc['id'];
            $cat = (string) $acc['account_category'];
            $src = (string) ($acc['balance_source'] ?? 'OPENING');
            $accountMeta[$aid] = [
                'category'             => $cat,
                'current'              => DecimalMath::normalize((string) ($acc['current_balance_sek'] ?? '0.00'), 2),
                'source'               => $src,
                'opening_balance_sek'  => DecimalMath::normalize((string) ($acc['opening_balance_sek'] ?? '0.00'), 2),
                'opening_balance_date' => isset($acc['opening_balance_date']) && $acc['opening_balance_date'] !== null && $acc['opening_balance_date'] !== ''
                    ? (string) $acc['opening_balance_date']
                    : null,
            ];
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
                // Respektera prioritetsregeln mot dubbelräkning: ignorera manuella snapshots på INVESTMENT-/PENSION-konton med PORTFOLIO-data
                if (in_array($accountMeta[$aid]['category'], ['INVESTMENT', 'PENSION'], true) && $accountMeta[$aid]['source'] === 'PORTFOLIO') {
                    continue;
                }
                $snapsByAccount[$aid][] = [
                    'date'    => (string) $r['snapshot_date'],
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
                    $bankTxByAccount[$aid][] = [
                        'date'   => (string) $tr['booking_date'],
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
            } catch (Throwable) {
                $cashTimeline = [];
            }
        }

        // Ladda historiska portföljsnapshots (stödjer produktionskolumnen total_market_value_sek samt äldre testschema)
        $yearEnd = sprintf('%04d-12-31', $year);
        $invPerfSeries = [];
        $invPerfByAccount = [];
        $penPerfByAccount = [];

        if (CorporateActionEngine::hasTable($this->pdo, 'investment_performance_snapshots')) {
            $valueCol = CorporateActionEngine::hasColumn($this->pdo, 'investment_performance_snapshots', 'total_market_value_sek')
                ? 'total_market_value_sek'
                : 'total_value_sek';

            // 1. Familjetotal (account_id IS NULL, exkl. PENSION)
            try {
                $pStmt = $this->pdo->prepare(
                    "SELECT snapshot_date, {$valueCol} AS market_value_sek
                     FROM investment_performance_snapshots
                     WHERE family_id = :fid AND account_id IS NULL AND snapshot_date <= :end_dt
                     ORDER BY snapshot_date ASC, id ASC"
                );
                $pStmt->execute([':fid' => $familyId, ':end_dt' => $yearEnd]);
                foreach ($pStmt->fetchAll() ?: [] as $r) {
                    $invPerfSeries[] = [
                        'date'  => (string) $r['snapshot_date'],
                        'value' => DecimalMath::normalize((string) $r['market_value_sek'], 2),
                    ];
                }
            } catch (Throwable) {
                $invPerfSeries = [];
            }

            // 2. Per-konto portföljsnapshots (fallback för INVESTMENT & primärkälla för PENSION med PORTFOLIO)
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
                    $paStmt->execute(array_merge([$familyId], $perAccIds, [$yearEnd]));
                    $invSet = array_flip($invPortfolioAccountIds);
                    foreach ($paStmt->fetchAll() ?: [] as $r) {
                        $aid = (int) $r['account_id'];
                        $entry = [
                            'date'  => (string) $r['snapshot_date'],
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

        $maxMonth = max(1, $ytdMonth > 0 ? $ytdMonth : 12);
        $currentCalendarYear = (int) date('Y');

        for ($m = 1; $m <= $maxMonth; $m++) {
            $monthEnd = sprintf('%04d-%02d-%02d', $year, $m, (int) date('t', mktime(0, 0, 0, $m, 1, $year)));
            $labels[] = self::MONTH_LABELS_SV[$m];

            if ($m === $ytdMonth && $year >= $currentCalendarYear) {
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

                // Investeringar (PORTFOLIO): (1) familjetotal <= månadsslut (forward-fill), (2) summa per INVESTMENT-konto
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

                // Inkludera oinvesterad likvid (Avanza-kassa) per månadsslut för samtliga INVESTMENT PORTFOLIO-konton
                $invCash = '0.00';
                foreach ($invPortfolioAccountIds as $iaid) {
                    $invCash = DecimalMath::add(
                        $invCash,
                        $this->resolveCashOnDate($cashTimeline[$iaid] ?? [], $monthEnd),
                        2
                    );
                }

                // $invFromSnaps innehåller endast icke-PORTFOLIO investeringskonton (PORTFOLIO filtreras bort ovan)
                $inv = DecimalMath::add(DecimalMath::add($invSec, $invCash, 2), $invFromSnaps, 2);

                $nw = DecimalMath::add(DecimalMath::add($liq, $inv, 2), $rec, 2);
                if ($includePension) {
                    $nw = DecimalMath::add($nw, $pen, 2);
                }
                if ($includeRealEstate) {
                    $nw = DecimalMath::add($nw, $re, 2);
                }
            }

            $liquidity[] = (float) $liq;
            $investments[] = (float) $inv;
            $pensionSeries[] = (float) ($includePension ? $pen : '0.00');
            $realEstateDebt[] = (float) $re;
            $netWorth[] = (float) $nw;
        }

        return [
            'labels'           => $labels,
            'liquidity'        => $liquidity,
            'investments'      => $investments,
            'pension'          => $pensionSeries,
            'real_estate_debt' => $realEstateDebt,
            'net_worth'        => $netWorth,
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
            // 1. Forward-fill från $prevSnap om inget framtida ankare finns eller inga mellantransaktioner finns
            if ($prevSnap !== null) {
                if ($nextSnap === null) {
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
    private function loadActionItems(int $familyId, int $unreconciledAccounts): array
    {
        $uncategorized = 0;
        $needsReview = 0;
        $quarantine = 0;
        $pendingStaging = 0;

        try {
            $s = $this->pdo->prepare(
                "SELECT COUNT(*) FROM bank_transactions
                 WHERE family_id = :fid AND category_id IS NULL
                   AND is_internal_transfer = 0 AND review_status <> 'QUARANTINE'"
            );
            $s->execute([':fid' => $familyId]);
            $uncategorized = (int) $s->fetchColumn();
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
                'href'  => '/transactions?tab=review&needs_review=1',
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
                'href'  => '/admin',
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
