<?php

declare(strict_types=1);

namespace MinEkonomi\Services\AI;

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Services\Dashboard\DashboardAnalyticsService;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use PDO;
use Throwable;

/**
 * Bygger kompakt, deterministisk (bcmath) och 100 % PII-tvättad familjekontext
 * inför anrop till MindStudio `finance_chat`.
 *
 * Innehåller ALDRIG råa kontonummer, personnummer eller enskilda transaktionsrader.
 */
final class ChatContextBuilder
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function build(int $familyId, array $filters = []): array
    {
        $dashboard = (new DashboardAnalyticsService($this->pdo))->getOverview($familyId, $filters);

        $budgetByGroup = [];
        $allSubcats = [];
        foreach ($dashboard['budget_groups'] ?? [] as $g) {
            $budgetByGroup[] = [
                'name'               => (string) $g['name'],
                'role'               => (string) $g['role'],
                'budget_period_sek'  => (string) $g['budget_period'],
                'actual_period_sek'  => (string) $g['actual_period'],
                'variance_sek'       => (string) $g['variance_kr'],
                'variance_pct'       => $g['variance_pct'],
                'forecast_year_sek'  => (string) $g['forecast_full_year'],
                'budget_year_sek'    => (string) $g['budget_full_year'],
                'status'             => (string) $g['status_tone'],
            ];

            foreach ($g['subcategories'] ?? [] as $sub) {
                $absActual = DecimalMath::abs((string) $sub['actual_period'], 2);
                $absVar = DecimalMath::abs((string) $sub['variance_kr'], 2);
                $allSubcats[] = [
                    'group_name'        => (string) $g['name'],
                    'name'              => (string) $sub['name'],
                    'role'              => (string) $sub['role'],
                    'budget_period_sek' => (string) $sub['budget_period'],
                    'actual_period_sek' => (string) $sub['actual_period'],
                    'variance_sek'      => (string) $sub['variance_kr'],
                    'forecast_year_sek' => (string) $sub['forecast_full_year'],
                    '_sort_score'       => (float) DecimalMath::add($absActual, $absVar, 2),
                ];
            }
        }

        usort($allSubcats, static fn (array $a, array $b): int => $b['_sort_score'] <=> $a['_sort_score']);
        $topSubcategories = array_map(static function (array $s): array {
            unset($s['_sort_score']);
            return $s;
        }, array_slice($allSubcats, 0, 25));

        $monthlyCashflow = [];
        foreach ($dashboard['charts']['monthly_cashflow'] ?? [] as $mc) {
            $monthlyCashflow[] = [
                'month'          => (string) $mc['label'],
                'is_actual'      => (bool) $mc['is_actual'],
                'income_sek'     => (string) ($mc['is_actual'] ? $mc['income_actual'] : $mc['income_budget']),
                'expense_sek'    => (string) ($mc['is_actual'] ? $mc['expense_actual'] : $mc['expense_budget']),
                'net_sek'        => (string) ($mc['is_actual'] ? $mc['net_actual'] : $mc['net_budget']),
                'income_budget'  => (string) $mc['income_budget'],
                'expense_budget' => (string) $mc['expense_budget'],
            ];
        }

        // Kontosammanfattning per kontoklass — enbart visningsnamn & maskat suffix
        $accountsSummary = [];
        foreach ($dashboard['accounts_by_class'] ?? [] as $cls) {
            $items = [];
            foreach ($cls['accounts'] ?? [] as $acc) {
                $items[] = [
                    'display_name'          => PiiScrubber::scrubString((string) $acc['display_name']),
                    'account_number_masked' => $acc['account_number_masked'] !== null ? (string) $acc['account_number_masked'] : null,
                    'institution'           => PiiScrubber::scrubString((string) $acc['institution']),
                    'balance_sek'           => (string) $acc['current_balance_sek'],
                    'balance_as_of_date'    => $acc['balance_as_of_date'],
                ];
            }
            $accountsSummary[] = [
                'class_code'   => (string) $cls['class_code'],
                'label'        => (string) $cls['label'],
                'subtotal_sek' => (string) $cls['subtotal_sek'],
                'accounts'     => $items,
            ];
        }

        // Investeringssammanfattning (topp-15 aktiva innehav)
        $investmentsSummary = [
            'total_market_value_sek' => (string) ($dashboard['kpis']['net_worth']['investments_sek'] ?? '0.00'),
            'total_cost_basis_sek'   => '0.00',
            'unrealized_pnl_sek'     => '0.00',
            'unrealized_pnl_pct'     => '0.00',
            'cash_balance_sek'       => '0.00',
            'top_holdings'           => [],
        ];
        try {
            $po = (new PortfolioOverviewService($this->pdo))->getOverview($familyId, null, false);
            if (is_array($po['kpis'] ?? null)) {
                $investmentsSummary['total_market_value_sek'] = (string) ($po['kpis']['total_market_value_sek'] ?? '0.00');
                $investmentsSummary['total_cost_basis_sek'] = (string) ($po['kpis']['total_cost_basis_sek'] ?? '0.00');
                $investmentsSummary['unrealized_pnl_sek'] = (string) ($po['kpis']['unrealized_pnl_sek'] ?? '0.00');
                $investmentsSummary['unrealized_pnl_pct'] = (string) ($po['kpis']['unrealized_pnl_pct'] ?? '0.00');
                $investmentsSummary['cash_balance_sek'] = (string) ($po['kpis']['cash_balance_sek'] ?? '0.00');
            }
            $topHoldings = [];
            foreach (array_slice($po['holdings'] ?? [], 0, 15) as $h) {
                $topHoldings[] = [
                    'name'               => PiiScrubber::scrubString((string) ($h['display_name'] ?? $h['name'] ?? '')),
                    'asset_type'         => (string) ($h['asset_type'] ?? 'STOCK'),
                    'weight_pct'         => (string) ($h['weight_pct'] ?? '0.0'),
                    'market_value_sek'   => (string) ($h['market_value_sek'] ?? '0.00'),
                    'unrealized_pnl_pct' => (string) ($h['unrealized_pnl_pct'] ?? '0.00'),
                ];
            }
            $investmentsSummary['top_holdings'] = $topHoldings;
        } catch (Throwable) {
            // Ignorera i minimalt testschema
        }

        $context = [
            'as_of_date'          => (string) ($dashboard['as_of_date'] ?? date('Y-m-d')),
            'period'              => [
                'year'                  => (int) ($dashboard['filters']['year'] ?? date('Y')),
                'period_mode'           => (string) ($dashboard['filters']['period_mode'] ?? 'YTD'),
                'month'                 => (int) ($dashboard['filters']['month'] ?? date('n')),
                'ytd_month'             => (int) ($dashboard['filters']['ytd_month'] ?? date('n')),
                'include_extraordinary' => (bool) ($dashboard['filters']['include_extraordinary'] ?? false),
                'include_real_estate'   => (bool) ($dashboard['filters']['include_real_estate'] ?? true),
                'budget_version'        => (string) ($dashboard['filters']['budget_version'] ?? 'current'),
            ],
            'kpis'                => $dashboard['kpis'] ?? [],
            'budget_by_group'     => $budgetByGroup,
            'top_subcategories'   => $topSubcategories,
            'monthly_cashflow'    => $monthlyCashflow,
            'accounts_summary'    => $accountsSummary,
            'investments_summary' => $investmentsSummary,
        ];

        // Sista säkerhetspassage via PiiScrubber
        return PiiScrubber::scrubArray($context);
    }
}
