<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Budget;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;

/**
 * Deterministisk Budget- och Helårsprognosmotor (Zero AI Math — 100 % PHP bcmath).
 *
 * - Effektiv månadsbudget: För månad m (1–12) väljs högsta budget_versions.version_no
 *   där effective_from_month <= m.
 * - Helårsprognos = Utfall YTD + SUM(Budget för återstående månader).
 * - Stöd för extraordinära poster (exclude / include / only) och jämförelse mot v1.
 */
final class BudgetAndForecastEngine
{
    public const EXTRAORDINARY_EXCLUDE = 'exclude';
    public const EXTRAORDINARY_INCLUDE = 'include';
    public const EXTRAORDINARY_ONLY = 'only';

    private ?PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    /**
     * Hämtar komplett budgetmatris, revideringshistorik, utfall YTD och deterministisk helårsprognos.
     *
     * @return array<string, mixed>
     */
    public function getBudgetOverview(
        int $familyId,
        int $year,
        string $extraordinaryMode = self::EXTRAORDINARY_EXCLUDE,
        ?int $asOfMonth = null
    ): array {
        $pdo = $this->pdo ?? Database::connection();
        $this->assertValidYear($year);
        $mode = $this->normalizeExtraordinaryMode($extraordinaryMode);
        $ytdMonth = $this->resolveYtdMonth($year, $asOfMonth);

        $catService = new CategoryService($pdo);
        $tree = $catService->listTree($familyId, false);

        // Ladda tillgängliga budgetår (enbart år som faktiskt har minst en budget_version)
        $yrStmt = $pdo->prepare(
            'SELECT DISTINCT budget_year FROM budget_versions WHERE family_id = :fid ORDER BY budget_year DESC'
        );
        $yrStmt->execute([':fid' => $familyId]);
        $availableBudgetYears = array_map(static fn (array $r): int => (int) $r['budget_year'], $yrStmt->fetchAll());
        $availableYears = $availableBudgetYears;
        if (!in_array($year, $availableYears, true)) {
            $availableYears[] = $year;
            rsort($availableYears);
        }

        // Ladda samtliga budgetversioner för valt år
        $vStmt = $pdo->prepare(
            'SELECT id, budget_year, version_no, effective_from_month, label, note, created_at
             FROM budget_versions
             WHERE family_id = :fid AND budget_year = :yr
             ORDER BY version_no ASC'
        );
        $vStmt->execute([':fid' => $familyId, ':yr' => $year]);
        $versions = array_map(static fn (array $r): array => [
            'id'                   => (int) $r['id'],
            'budget_year'          => (int) $r['budget_year'],
            'version_no'           => (int) $r['version_no'],
            'effective_from_month' => (int) $r['effective_from_month'],
            'label'                => (string) $r['label'],
            'note'                 => $r['note'] !== null ? (string) $r['note'] : null,
            'created_at'           => (string) $r['created_at'],
        ], $vStmt->fetchAll());

        // Ladda samtliga budgetrader för årets versioner
        $linesByVersion = [];
        if ($versions !== []) {
            $versionIds = array_map(static fn (array $v): int => $v['id'], $versions);
            $placeholders = implode(',', array_fill(0, count($versionIds), '?'));
            $lStmt = $pdo->prepare(
                "SELECT budget_version_id, category_id, month_no, amount_sek
                 FROM budget_lines
                 WHERE family_id = ? AND budget_version_id IN ({$placeholders})"
            );
            $lStmt->execute(array_merge([$familyId], $versionIds));
            foreach ($lStmt->fetchAll() as $row) {
                $vid = (int) $row['budget_version_id'];
                $cid = (int) $row['category_id'];
                $m = (int) $row['month_no'];
                $linesByVersion[$vid][$cid][$m] = DecimalMath::normalize((string) $row['amount_sek'], 2);
            }
        }

        // Ladda utfall (bank_transactions + transaction_splits, exkl. interna överföringar & karantän)
        $actualsByCategoryMonth = $this->loadActualsByCategoryMonth($pdo, $familyId, $year, $mode);

        $computed = self::computeMatrixAndForecast(
            $tree,
            $versions,
            $linesByVersion,
            $actualsByCategoryMonth,
            $ytdMonth
        );

        return array_merge([
            'budget_year'            => $year,
            'available_years'        => $availableYears,
            'available_budget_years' => $availableBudgetYears,
            'extraordinary_mode'     => $mode,
            'ytd_month'              => $ytdMonth,
            'has_budget'             => $versions !== [],
        ], $computed);
    }

    /**
     * Ren deterministisk kalkylkärna (0 DB-beroenden, 100 % bcmath) — lätt att enhetstesta i CLI.
     *
     * @param list<array<string, mixed>> $categoryTree
     * @param list<array<string, mixed>> $versions Sorterad stigande på version_no
     * @param array<int, array<int, array<int, string>>> $linesByVersion [version_id][category_id][month_no] => amount
     * @param array<int, array<int, string>> $actualsByCategoryMonth [category_id][month_no] => signed_amount_sek
     * @return array<string, mixed>
     */
    public static function computeMatrixAndForecast(
        array $categoryTree,
        array $versions,
        array $linesByVersion,
        array $actualsByCategoryMonth,
        int $ytdMonth
    ): array {
        $ytdMonth = max(0, min(12, $ytdMonth));

        // 1. Bestäm effektiv budgetversion för varje månad m ∈ {1..12}
        $effectiveVersionByMonth = [];
        $v1Id = null;
        $latestVersion = null;

        foreach ($versions as $v) {
            if ((int) $v['version_no'] === 1) {
                $v1Id = (int) $v['id'];
            }
            $latestVersion = $v;
        }

        for ($m = 1; $m <= 12; $m++) {
            $chosen = null;
            foreach ($versions as $v) {
                if ((int) $v['effective_from_month'] <= $m) {
                    if ($chosen === null || (int) $v['version_no'] > (int) $chosen['version_no']) {
                        $chosen = $v;
                    }
                }
            }
            $effectiveVersionByMonth[$m] = $chosen !== null ? [
                'id'                   => (int) $chosen['id'],
                'version_no'           => (int) $chosen['version_no'],
                'effective_from_month' => (int) $chosen['effective_from_month'],
                'label'                => (string) $chosen['label'],
            ] : null;
        }

        // Summeringsackumulatorer per flow_type
        $flowBuckets = ['INCOME', 'EXPENSE', 'SAVING', 'DEBT_AMORTIZATION', 'REIMBURSABLE', 'INTERNAL_TRANSFER'];
        $summaryMonthlyBudget = [];
        $summaryMonthlyBudgetV1 = [];
        $summaryActualYtd = [];
        $summaryBudgetYtd = [];
        $summaryAnnualBudget = [];
        $summaryAnnualBudgetV1 = [];
        $summaryForecast = [];

        foreach ($flowBuckets as $ft) {
            $summaryMonthlyBudget[$ft] = array_fill(1, 12, '0.00');
            $summaryMonthlyBudgetV1[$ft] = array_fill(1, 12, '0.00');
            $summaryActualYtd[$ft] = '0.00';
            $summaryBudgetYtd[$ft] = '0.00';
            $summaryAnnualBudget[$ft] = '0.00';
            $summaryAnnualBudgetV1[$ft] = '0.00';
            $summaryForecast[$ft] = '0.00';
        }

        $resultGroups = [];

        foreach ($categoryTree as $group) {
            $flowType = (string) $group['flow_type'];
            $groupMonths = array_fill(1, 12, '0.00');
            $groupMonthsV1 = array_fill(1, 12, '0.00');
            $groupActualYtd = '0.00';
            $groupBudgetYtd = '0.00';
            $groupAnnualBudget = '0.00';
            $groupAnnualBudgetV1 = '0.00';
            $groupForecast = '0.00';
            $resultCats = [];

            foreach ($group['categories'] as $cat) {
                $cid = (int) $cat['id'];
                $monthsEff = [];
                $monthsV1 = [];
                $monthsActual = [];

                $annualBudget = '0.00';
                $annualBudgetV1 = '0.00';
                $budgetYtd = '0.00';
                $remainingBudget = '0.00';
                $actualYtd = '0.00';

                for ($m = 1; $m <= 12; $m++) {
                    $effVer = $effectiveVersionByMonth[$m];
                    $effAmt = ($effVer !== null && isset($linesByVersion[$effVer['id']][$cid][$m]))
                        ? DecimalMath::normalize($linesByVersion[$effVer['id']][$cid][$m], 2)
                        : '0.00';

                    $v1Amt = ($v1Id !== null && isset($linesByVersion[$v1Id][$cid][$m]))
                        ? DecimalMath::normalize($linesByVersion[$v1Id][$cid][$m], 2)
                        : '0.00';

                    $rawSignedActual = $actualsByCategoryMonth[$cid][$m] ?? '0.00';
                    // Konvertera utfall till positiv magnitud i kategoriens naturliga riktning
                    // (Inkomst är positiv, Utgift/Sparande/Amortering har negativt tecken i banktransaktioner)
                    $actualMagnitude = $flowType === 'INCOME'
                        ? DecimalMath::normalize($rawSignedActual, 2)
                        : DecimalMath::negate($rawSignedActual, 2);

                    $monthsEff[$m] = $effAmt;
                    $monthsV1[$m] = $v1Amt;
                    $monthsActual[$m] = $actualMagnitude;

                    $annualBudget = DecimalMath::add($annualBudget, $effAmt, 2);
                    $annualBudgetV1 = DecimalMath::add($annualBudgetV1, $v1Amt, 2);

                    if ($m <= $ytdMonth) {
                        $budgetYtd = DecimalMath::add($budgetYtd, $effAmt, 2);
                        $actualYtd = DecimalMath::add($actualYtd, $actualMagnitude, 2);
                    } else {
                        $remainingBudget = DecimalMath::add($remainingBudget, $effAmt, 2);
                    }

                    $groupMonths[$m] = DecimalMath::add($groupMonths[$m], $effAmt, 2);
                    $groupMonthsV1[$m] = DecimalMath::add($groupMonthsV1[$m], $v1Amt, 2);
                }

                // Deterministisk helårsprognos (FR-3.4): Utfall YTD + SUM(Budget återstående månader)
                $forecast = DecimalMath::add($actualYtd, $remainingBudget, 2);
                $monthlyAvg = DecimalMath::div($annualBudget, '12', 2);

                // Avvikelse i gynnsam riktning (+ = gynnsam, − = ogynnsam)
                $varianceYtdSek = $flowType === 'INCOME'
                    ? DecimalMath::sub($actualYtd, $budgetYtd, 2)
                    : DecimalMath::sub($budgetYtd, $actualYtd, 2);
                $varianceYtdPct = DecimalMath::percent($varianceYtdSek, $budgetYtd, 1);

                $forecastDiffVsBudget = $flowType === 'INCOME'
                    ? DecimalMath::sub($forecast, $annualBudget, 2)
                    : DecimalMath::sub($annualBudget, $forecast, 2);
                $forecastDiffPct = DecimalMath::percent($forecastDiffVsBudget, $annualBudget, 1);

                $revisionDeltaSek = DecimalMath::sub($annualBudget, $annualBudgetV1, 2);

                $groupActualYtd = DecimalMath::add($groupActualYtd, $actualYtd, 2);
                $groupBudgetYtd = DecimalMath::add($groupBudgetYtd, $budgetYtd, 2);
                $groupAnnualBudget = DecimalMath::add($groupAnnualBudget, $annualBudget, 2);
                $groupAnnualBudgetV1 = DecimalMath::add($groupAnnualBudgetV1, $annualBudgetV1, 2);
                $groupForecast = DecimalMath::add($groupForecast, $forecast, 2);

                $resultCats[] = [
                    'id'                       => $cid,
                    'category_group_id'        => (int) $group['id'],
                    'name'                     => (string) $cat['name'],
                    'months'                   => $monthsEff,
                    'months_v1'                => $monthsV1,
                    'months_actual'            => $monthsActual,
                    'annual_budget_sek'        => $annualBudget,
                    'annual_budget_v1_sek'     => $annualBudgetV1,
                    'revision_delta_sek'       => $revisionDeltaSek,
                    'monthly_avg_sek'          => $monthlyAvg,
                    'budget_ytd_sek'           => $budgetYtd,
                    'actual_ytd_sek'           => $actualYtd,
                    'full_year_forecast_sek'   => $forecast,
                    'variance_ytd_sek'         => $varianceYtdSek,
                    'variance_ytd_pct'         => $varianceYtdPct,
                    'forecast_variance_sek'    => $forecastDiffVsBudget,
                    'forecast_variance_pct'    => $forecastDiffPct,
                ];
            }

            if (isset($summaryMonthlyBudget[$flowType])) {
                for ($m = 1; $m <= 12; $m++) {
                    $summaryMonthlyBudget[$flowType][$m] = DecimalMath::add($summaryMonthlyBudget[$flowType][$m], $groupMonths[$m], 2);
                    $summaryMonthlyBudgetV1[$flowType][$m] = DecimalMath::add($summaryMonthlyBudgetV1[$flowType][$m], $groupMonthsV1[$m], 2);
                }
                $summaryActualYtd[$flowType] = DecimalMath::add($summaryActualYtd[$flowType], $groupActualYtd, 2);
                $summaryBudgetYtd[$flowType] = DecimalMath::add($summaryBudgetYtd[$flowType], $groupBudgetYtd, 2);
                $summaryAnnualBudget[$flowType] = DecimalMath::add($summaryAnnualBudget[$flowType], $groupAnnualBudget, 2);
                $summaryAnnualBudgetV1[$flowType] = DecimalMath::add($summaryAnnualBudgetV1[$flowType], $groupAnnualBudgetV1, 2);
                $summaryForecast[$flowType] = DecimalMath::add($summaryForecast[$flowType], $groupForecast, 2);
            }

            $groupVarYtd = $flowType === 'INCOME'
                ? DecimalMath::sub($groupActualYtd, $groupBudgetYtd, 2)
                : DecimalMath::sub($groupBudgetYtd, $groupActualYtd, 2);

            $resultGroups[] = [
                'id'                     => (int) $group['id'],
                'name'                   => (string) $group['name'],
                'flow_type'              => $flowType,
                'color_hex'              => (string) $group['color_hex'],
                'months'                 => $groupMonths,
                'months_v1'              => $groupMonthsV1,
                'annual_budget_sek'      => $groupAnnualBudget,
                'annual_budget_v1_sek'   => $groupAnnualBudgetV1,
                'revision_delta_sek'     => DecimalMath::sub($groupAnnualBudget, $groupAnnualBudgetV1, 2),
                'monthly_avg_sek'        => DecimalMath::div($groupAnnualBudget, '12', 2),
                'budget_ytd_sek'         => $groupBudgetYtd,
                'actual_ytd_sek'         => $groupActualYtd,
                'full_year_forecast_sek' => $groupForecast,
                'variance_ytd_sek'       => $groupVarYtd,
                'variance_ytd_pct'       => DecimalMath::percent($groupVarYtd, $groupBudgetYtd, 1),
                'categories'             => $resultCats,
            ];
        }

        // Beräkna totala summeringsrader (Intäkter, Utgifter, Resultat, Sparande, Sparkvot %)
        $netMonthlyBudget = [];
        $netMonthlyBudgetV1 = [];
        $savingsRateMonthly = [];

        for ($m = 1; $m <= 12; $m++) {
            $incM = $summaryMonthlyBudget['INCOME'][$m];
            $expM = DecimalMath::add($summaryMonthlyBudget['EXPENSE'][$m], $summaryMonthlyBudget['DEBT_AMORTIZATION'][$m], 2);
            $savM = $summaryMonthlyBudget['SAVING'][$m];
            $netMonthlyBudget[$m] = DecimalMath::sub($incM, $expM, 2);

            $incV1 = $summaryMonthlyBudgetV1['INCOME'][$m];
            $expV1 = DecimalMath::add($summaryMonthlyBudgetV1['EXPENSE'][$m], $summaryMonthlyBudgetV1['DEBT_AMORTIZATION'][$m], 2);
            $netMonthlyBudgetV1[$m] = DecimalMath::sub($incV1, $expV1, 2);

            $savingsRateMonthly[$m] = DecimalMath::percent($savM, $incM, 1);
        }

        $totalIncomeAnnual = $summaryAnnualBudget['INCOME'];
        $totalExpenseAnnual = DecimalMath::add($summaryAnnualBudget['EXPENSE'], $summaryAnnualBudget['DEBT_AMORTIZATION'], 2);
        $totalSavingAnnual = $summaryAnnualBudget['SAVING'];
        $netResultAnnual = DecimalMath::sub($totalIncomeAnnual, $totalExpenseAnnual, 2);

        $totalIncomeV1 = $summaryAnnualBudgetV1['INCOME'];
        $totalExpenseV1 = DecimalMath::add($summaryAnnualBudgetV1['EXPENSE'], $summaryAnnualBudgetV1['DEBT_AMORTIZATION'], 2);
        $netResultV1 = DecimalMath::sub($totalIncomeV1, $totalExpenseV1, 2);

        $totalIncomeForecast = $summaryForecast['INCOME'];
        $totalExpenseForecast = DecimalMath::add($summaryForecast['EXPENSE'], $summaryForecast['DEBT_AMORTIZATION'], 2);
        $totalSavingForecast = $summaryForecast['SAVING'];
        $netResultForecast = DecimalMath::sub($totalIncomeForecast, $totalExpenseForecast, 2);

        $totalIncomeYtd = $summaryActualYtd['INCOME'];
        $totalExpenseYtd = DecimalMath::add($summaryActualYtd['EXPENSE'], $summaryActualYtd['DEBT_AMORTIZATION'], 2);
        $totalSavingYtd = $summaryActualYtd['SAVING'];
        $netResultYtd = DecimalMath::sub($totalIncomeYtd, $totalExpenseYtd, 2);

        $savingsRateBudgetPct = DecimalMath::percent($totalSavingAnnual, $totalIncomeAnnual, 1);
        $savingsRateForecastPct = DecimalMath::percent($totalSavingForecast, $totalIncomeForecast, 1);

        // Hitta aktiv revideringsgräns (månad där högsta versionen träder i kraft om version_no > 1 och effective_from_month > 1)
        $activeRevisionSplitMonth = ($latestVersion !== null && (int) $latestVersion['version_no'] > 1 && (int) $latestVersion['effective_from_month'] > 1)
            ? (int) $latestVersion['effective_from_month']
            : null;

        return [
            'versions'                    => $versions,
            'latest_version'              => $latestVersion,
            'active_revision_split_month' => $activeRevisionSplitMonth,
            'effective_version_by_month'  => $effectiveVersionByMonth,
            'groups'                      => $resultGroups,
            'summary'                     => [
                'income' => [
                    'months'                 => $summaryMonthlyBudget['INCOME'],
                    'months_v1'              => $summaryMonthlyBudgetV1['INCOME'],
                    'annual_budget_sek'      => $totalIncomeAnnual,
                    'annual_budget_v1_sek'   => $totalIncomeV1,
                    'monthly_avg_sek'        => DecimalMath::div($totalIncomeAnnual, '12', 2),
                    'actual_ytd_sek'         => $totalIncomeYtd,
                    'full_year_forecast_sek' => $totalIncomeForecast,
                ],
                'expense' => [
                    'months'                 => self::addMonthArrays($summaryMonthlyBudget['EXPENSE'], $summaryMonthlyBudget['DEBT_AMORTIZATION']),
                    'months_v1'              => self::addMonthArrays($summaryMonthlyBudgetV1['EXPENSE'], $summaryMonthlyBudgetV1['DEBT_AMORTIZATION']),
                    'annual_budget_sek'      => $totalExpenseAnnual,
                    'annual_budget_v1_sek'   => $totalExpenseV1,
                    'monthly_avg_sek'        => DecimalMath::div($totalExpenseAnnual, '12', 2),
                    'actual_ytd_sek'         => $totalExpenseYtd,
                    'full_year_forecast_sek' => $totalExpenseForecast,
                ],
                'net_result' => [
                    'months'                 => $netMonthlyBudget,
                    'months_v1'              => $netMonthlyBudgetV1,
                    'annual_budget_sek'      => $netResultAnnual,
                    'annual_budget_v1_sek'   => $netResultV1,
                    'monthly_avg_sek'        => DecimalMath::div($netResultAnnual, '12', 2),
                    'actual_ytd_sek'         => $netResultYtd,
                    'full_year_forecast_sek' => $netResultForecast,
                ],
                'saving' => [
                    'months'                 => $summaryMonthlyBudget['SAVING'],
                    'months_v1'              => $summaryMonthlyBudgetV1['SAVING'],
                    'annual_budget_sek'      => $totalSavingAnnual,
                    'annual_budget_v1_sek'   => $summaryAnnualBudgetV1['SAVING'],
                    'monthly_avg_sek'        => DecimalMath::div($totalSavingAnnual, '12', 2),
                    'actual_ytd_sek'         => $totalSavingYtd,
                    'full_year_forecast_sek' => $totalSavingForecast,
                ],
                'savings_rate_pct' => [
                    'months'             => $savingsRateMonthly,
                    'annual_budget_pct'  => $savingsRateBudgetPct,
                    'forecast_pct'       => $savingsRateForecastPct,
                ],
            ],
        ];
    }

    /**
     * Sparar en eller flera budgetceller (automatiskt mot månadens effektiva version; skapar v1 om året saknar budget).
     *
     * @param list<array{category_id: int, month_no: int, amount_sek: string|int|float}> $cells
     * @return array{saved_count: int, budget_year: int}
     */
    public function saveCells(TenantContext $ctx, int $year, array $cells, ?int $explicitVersionId = null): array
    {
        $familyId = $ctx->requireFamilyId();
        $this->assertValidYear($year);

        if ($cells === []) {
            throw new InvalidArgumentException('Inga budgetceller angavs att spara.');
        }

        $pdo = $this->pdo ?? Database::connection();

        $savedCount = Database::transaction(function (PDO $tx) use ($familyId, $ctx, $year, $cells, $explicitVersionId): int {
            $versions = $this->loadVersions($tx, $familyId, $year);
            if ($versions === []) {
                $tx->prepare(
                    "INSERT INTO budget_versions (family_id, budget_year, version_no, effective_from_month, label, created_by_user_id)
                     VALUES (:fid, :yr, 1, 1, 'Ursprunglig budget', :uid)"
                )->execute([
                    ':fid' => $familyId,
                    ':yr'  => $year,
                    ':uid' => $ctx->userId,
                ]);
                $versions = $this->loadVersions($tx, $familyId, $year);
            }

            $validVersionIds = array_map(static fn (array $v): int => (int) $v['id'], $versions);
            if ($explicitVersionId !== null && !in_array($explicitVersionId, $validVersionIds, true)) {
                throw new RuntimeException('Angiven budgetversion tillhör inte detta år eller din familj.');
            }

            // Validera att samtliga category_id tillhör familjen
            $catStmt = $tx->prepare('SELECT id FROM categories WHERE family_id = :fid');
            $catStmt->execute([':fid' => $familyId]);
            $validCatIds = [];
            foreach ($catStmt->fetchAll() as $r) {
                $validCatIds[(int) $r['id']] = true;
            }

            $isSqlite = $tx->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $upsertSql = $isSqlite
                ? 'INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek)
                   VALUES (:fid, :vid, :cid, :month, :amt)
                   ON CONFLICT(family_id, budget_version_id, category_id, month_no) DO UPDATE SET amount_sek = excluded.amount_sek'
                : 'INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek)
                   VALUES (:fid, :vid, :cid, :month, :amt)
                   ON DUPLICATE KEY UPDATE amount_sek = VALUES(amount_sek)';
            $upsert = $tx->prepare($upsertSql);

            $count = 0;
            foreach ($cells as $cell) {
                $cid = (int) ($cell['category_id'] ?? 0);
                $month = (int) ($cell['month_no'] ?? 0);
                if (!isset($validCatIds[$cid])) {
                    throw new InvalidArgumentException('Ogiltig kategori i budgetuppdatering.');
                }
                if ($month < 1 || $month > 12) {
                    throw new InvalidArgumentException('Månad måste vara mellan 1 och 12.');
                }

                $amount = DecimalMath::normalize($cell['amount_sek'] ?? '0', 2);
                if (DecimalMath::compare($amount, '0', 2) < 0) {
                    throw new InvalidArgumentException('Budgetbelopp anges som icke-negativa belopp (>= 0).');
                }

                $targetVersionId = $explicitVersionId ?? $this->resolveEffectiveVersionIdForMonth($versions, $month);
                $upsert->execute([
                    ':fid'   => $familyId,
                    ':vid'   => $targetVersionId,
                    ':cid'   => $cid,
                    ':month' => $month,
                    ':amt'   => $amount,
                ]);
                $count++;
            }

            return $count;
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'BUDGET_CELLS_SAVED',
            'budget_version',
            (string) $year,
            ['budget_year' => $year, 'saved_count' => $savedCount]
        );

        return [
            'saved_count' => $savedCount,
            'budget_year' => $year,
        ];
    }

    /**
     * Skapar en ny budgetrevidering (startmånad 1–12, t.ex. januari eller juli) och förifyller
     * månader fr.o.m. startmånaden från nuvarande effektiva värden utan att ändra tidigare månader
     * eller ursprunglig v1 (FR-3.3).
     *
     * @return array<string, mixed>
     */
    public function createRevision(
        TenantContext $ctx,
        int $year,
        int $effectiveFromMonth,
        string $label = '',
        ?string $note = null
    ): array {
        $familyId = $ctx->requireFamilyId();
        $this->assertValidYear($year);

        if ($effectiveFromMonth < 1 || $effectiveFromMonth > 12) {
            throw new InvalidArgumentException('En budgetrevidering måste gälla från månad 1 (jan) till 12 (dec).');
        }

        $pdo = $this->pdo ?? Database::connection();

        $revision = Database::transaction(function (PDO $tx) use ($familyId, $ctx, $year, $effectiveFromMonth, $label, $note): array {
            $versions = $this->loadVersions($tx, $familyId, $year);
            if ($versions === []) {
                throw new RuntimeException('Skapa eller importera en ursprunglig budget (v1) innan du gör en revidering.');
            }

            $nextVerNo = ((int) $versions[count($versions) - 1]['version_no']) + 1;
            $cleanLabel = trim($label) !== ''
                ? mb_substr(trim($label), 0, 100)
                : sprintf('Revidering v%d (fr.o.m. mån %d)', $nextVerNo, $effectiveFromMonth);
            $cleanNote = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;

            $tx->prepare(
                'INSERT INTO budget_versions (family_id, budget_year, version_no, effective_from_month, label, note, created_by_user_id)
                 VALUES (:fid, :yr, :vno, :eff, :label, :note, :uid)'
            )->execute([
                ':fid'   => $familyId,
                ':yr'    => $year,
                ':vno'   => $nextVerNo,
                ':eff'   => $effectiveFromMonth,
                ':label' => $cleanLabel,
                ':note'  => $cleanNote,
                ':uid'   => $ctx->userId,
            ]);
            $newVersionId = (int) $tx->lastInsertId();

            // Kopiera nuvarande effektiva belopp för månad effectiveFromMonth..12 till den nya versionen
            $copiedLines = 0;
            $selectEffective = $tx->prepare(
                'SELECT category_id, amount_sek FROM budget_lines
                 WHERE family_id = :fid AND budget_version_id = :vid AND month_no = :m'
            );
            $isSqlite = $tx->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $insertLineSql = $isSqlite
                ? 'INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek)
                   VALUES (:fid, :vid, :cid, :m, :amt)
                   ON CONFLICT(family_id, budget_version_id, category_id, month_no) DO UPDATE SET amount_sek = excluded.amount_sek'
                : 'INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek)
                   VALUES (:fid, :vid, :cid, :m, :amt)
                   ON DUPLICATE KEY UPDATE amount_sek = VALUES(amount_sek)';
            $insertLine = $tx->prepare($insertLineSql);

            for ($m = $effectiveFromMonth; $m <= 12; $m++) {
                $sourceVid = $this->resolveEffectiveVersionIdForMonth($versions, $m);
                $selectEffective->execute([':fid' => $familyId, ':vid' => $sourceVid, ':m' => $m]);
                foreach ($selectEffective->fetchAll() as $row) {
                    $insertLine->execute([
                        ':fid' => $familyId,
                        ':vid' => $newVersionId,
                        ':cid' => (int) $row['category_id'],
                        ':m'   => $m,
                        ':amt' => DecimalMath::normalize((string) $row['amount_sek'], 2),
                    ]);
                    $copiedLines++;
                }
            }

            return [
                'id'                   => $newVersionId,
                'budget_year'          => $year,
                'version_no'           => $nextVerNo,
                'effective_from_month' => $effectiveFromMonth,
                'label'                => $cleanLabel,
                'note'                 => $cleanNote,
                'copied_lines'         => $copiedLines,
            ];
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'BUDGET_REVISION_CREATED',
            'budget_version',
            (string) $revision['id'],
            [
                'budget_year'          => $year,
                'version_no'           => $revision['version_no'],
                'effective_from_month' => $effectiveFromMonth,
            ]
        );

        return $revision;
    }

    /**
     * Kopierar effektiv månadsbudget från valfritt källår (framåt eller bakåt i tiden, t.ex. 2026 -> 2025)
     * till en ny budget_version för målåret (v1 om året saknar budget, annars ny revidering med effective_from_month = 1).
     *
     * @return array{source_year: int, target_year: int, version_id: int, version_no: int, created_revision: bool, copied_lines: int}
     */
    public function copyFromYear(TenantContext $ctx, int $targetYear, ?int $sourceYear = null): array
    {
        $familyId = $ctx->requireFamilyId();
        $srcYear = $sourceYear ?? ($targetYear - 1);
        $this->assertValidYear($targetYear);
        $this->assertValidYear($srcYear);

        if ($srcYear === $targetYear) {
            throw new InvalidArgumentException('Källår och målår kan inte vara samma år.');
        }

        $pdo = $this->pdo ?? Database::connection();

        $result = Database::transaction(function (PDO $tx) use ($familyId, $ctx, $srcYear, $targetYear): array {
            $srcVersions = $this->loadVersions($tx, $familyId, $srcYear);
            if ($srcVersions === []) {
                throw new RuntimeException(sprintf('Ingen budget hittades för %d att kopiera ifrån.', $srcYear));
            }

            $targetVersions = $this->loadVersions($tx, $familyId, $targetYear);
            $createdRevision = $targetVersions !== [];
            $nextVerNo = $createdRevision
                ? ((int) $targetVersions[count($targetVersions) - 1]['version_no']) + 1
                : 1;
            $label = sprintf('Kopierad från %d', $srcYear);
            $note = $createdRevision
                ? sprintf('Ny revidering (v%d) kopierad från %d', $nextVerNo, $srcYear)
                : null;

            $tx->prepare(
                'INSERT INTO budget_versions (family_id, budget_year, version_no, effective_from_month, label, note, created_by_user_id)
                 VALUES (:fid, :yr, :vno, 1, :label, :note, :uid)'
            )->execute([
                ':fid'   => $familyId,
                ':yr'    => $targetYear,
                ':vno'   => $nextVerNo,
                ':label' => $label,
                ':note'  => $note,
                ':uid'   => $ctx->userId,
            ]);
            $targetVersionId = (int) $tx->lastInsertId();

            $selectMonth = $tx->prepare(
                'SELECT category_id, amount_sek FROM budget_lines
                 WHERE family_id = :fid AND budget_version_id = :vid AND month_no = :m'
            );
            $insertLine = $tx->prepare(
                'INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek)
                 VALUES (:fid, :vid, :cid, :m, :amt)'
            );

            $count = 0;
            for ($m = 1; $m <= 12; $m++) {
                $effSrcVid = $this->resolveEffectiveVersionIdForMonth($srcVersions, $m);
                $selectMonth->execute([':fid' => $familyId, ':vid' => $effSrcVid, ':m' => $m]);
                foreach ($selectMonth->fetchAll() as $row) {
                    $insertLine->execute([
                        ':fid' => $familyId,
                        ':vid' => $targetVersionId,
                        ':cid' => (int) $row['category_id'],
                        ':m'   => $m,
                        ':amt' => DecimalMath::normalize((string) $row['amount_sek'], 2),
                    ]);
                    $count++;
                }
            }

            return [
                'version_id'       => $targetVersionId,
                'version_no'       => $nextVerNo,
                'created_revision' => $createdRevision,
                'copied_lines'     => $count,
            ];
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'BUDGET_COPIED_FROM_YEAR',
            'budget_version',
            (string) $result['version_id'],
            [
                'source_year'      => $srcYear,
                'target_year'      => $targetYear,
                'version_no'       => $result['version_no'],
                'created_revision' => $result['created_revision'],
                'copied_lines'     => $result['copied_lines'],
            ]
        );

        return [
            'source_year'      => $srcYear,
            'target_year'      => $targetYear,
            'version_id'       => $result['version_id'],
            'version_no'       => $result['version_no'],
            'created_revision' => $result['created_revision'],
            'copied_lines'     => $result['copied_lines'],
        ];
    }

    /**
     * @return array<int, array<int, string>> [category_id][month_no] => signed_sum_sek
     */
    private function loadActualsByCategoryMonth(PDO $pdo, int $familyId, int $year, string $extraordinaryMode): array
    {
        $startDate = sprintf('%04d-01-01', $year);
        $endDate = sprintf('%04d-12-31', $year);

        $btExtraClause = match ($extraordinaryMode) {
            self::EXTRAORDINARY_ONLY    => 'AND bt.is_extraordinary = 1',
            self::EXTRAORDINARY_INCLUDE => '',
            default                     => 'AND bt.is_extraordinary = 0',
        };
        $splitExtraClause = match ($extraordinaryMode) {
            self::EXTRAORDINARY_ONLY    => 'AND ts.is_extraordinary = 1',
            self::EXTRAORDINARY_INCLUDE => '',
            default                     => 'AND ts.is_extraordinary = 0',
        };

        $sql = "SELECT category_id, month_no, SUM(amount_sek) AS total_sek
                FROM (
                    SELECT bt.category_id, SUBSTR(bt.booking_date, 6, 2) AS month_no, bt.amount_sek
                    FROM bank_transactions bt
                    WHERE bt.family_id = :fid1
                      AND bt.booking_date BETWEEN :start1 AND :end1
                      AND bt.is_internal_transfer = 0
                      AND bt.is_split = 0
                      AND bt.review_status <> 'QUARANTINE'
                      AND bt.category_id IS NOT NULL
                      {$btExtraClause}
                    UNION ALL
                    SELECT ts.category_id, SUBSTR(bt.booking_date, 6, 2) AS month_no, ts.amount_sek
                    FROM transaction_splits ts
                    INNER JOIN bank_transactions bt
                      ON bt.id = ts.bank_transaction_id AND bt.family_id = ts.family_id
                    WHERE ts.family_id = :fid2
                      AND bt.booking_date BETWEEN :start2 AND :end2
                      AND bt.is_internal_transfer = 0
                      AND bt.is_split = 1
                      AND bt.review_status <> 'QUARANTINE'
                      {$splitExtraClause}
                ) combined
                GROUP BY category_id, month_no";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':fid1'   => $familyId,
            ':start1' => $startDate,
            ':end1'   => $endDate,
            ':fid2'   => $familyId,
            ':start2' => $startDate,
            ':end2'   => $endDate,
        ]);

        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $cid = (int) $row['category_id'];
            $m = (int) $row['month_no'];
            $map[$cid][$m] = DecimalMath::normalize((string) $row['total_sek'], 2);
        }

        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadVersions(PDO $tx, int $familyId, int $year): array
    {
        $stmt = $tx->prepare(
            'SELECT id, version_no, effective_from_month
             FROM budget_versions
             WHERE family_id = :fid AND budget_year = :yr
             ORDER BY version_no ASC'
        );
        $stmt->execute([':fid' => $familyId, ':yr' => $year]);
        return $stmt->fetchAll();
    }

    /**
     * @param list<array<string, mixed>> $versions
     */
    private function resolveEffectiveVersionIdForMonth(array $versions, int $monthNo): int
    {
        $chosen = null;
        foreach ($versions as $v) {
            if ((int) $v['effective_from_month'] <= $monthNo) {
                if ($chosen === null || (int) $v['version_no'] > (int) $chosen['version_no']) {
                    $chosen = $v;
                }
            }
        }
        if ($chosen === null) {
            $chosen = $versions[0];
        }
        return (int) $chosen['id'];
    }

    /**
     * @param array<int, string> $a
     * @param array<int, string> $b
     * @return array<int, string>
     */
    private static function addMonthArrays(array $a, array $b): array
    {
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $out[$m] = DecimalMath::add($a[$m] ?? '0.00', $b[$m] ?? '0.00', 2);
        }
        return $out;
    }

    private function assertValidYear(int $year): void
    {
        if ($year < 2000 || $year > 2100) {
            throw new InvalidArgumentException('Ogiltigt budgetår (2000–2100).');
        }
    }

    private function normalizeExtraordinaryMode(string $mode): string
    {
        $lower = strtolower(trim($mode));
        if (in_array($lower, [self::EXTRAORDINARY_EXCLUDE, self::EXTRAORDINARY_INCLUDE, self::EXTRAORDINARY_ONLY], true)) {
            return $lower;
        }
        return self::EXTRAORDINARY_EXCLUDE;
    }

    private function resolveYtdMonth(int $year, ?int $asOfMonth): int
    {
        if ($asOfMonth !== null) {
            return max(0, min(12, $asOfMonth));
        }
        $currentYear = (int) date('Y');
        if ($year < $currentYear) {
            return 12;
        }
        if ($year > $currentYear) {
            return 0;
        }
        return (int) date('n');
    }
}
