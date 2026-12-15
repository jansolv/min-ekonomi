<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Investments;

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use PDO;
use RuntimeException;

/**
 * Portföljmotor för familjens inkluderade investeringskonton (Zero AI Math / DecimalMath).
 * Konsoliderar innehav över parent_asset_id, jämför mot OMXSPI och levererar drill-down per värdepapper.
 */
final class PortfolioOverviewService
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Returnerar kontomatris, KPI:er, innehavstabell (med Parent_Asset_ID-hopslagning) och avkastningsserie mot OMXSPI.
     *
     * @return array<string, mixed>
     */
    public function getOverview(int $familyId, ?int $accountId = null, bool $includeExited = false): array
    {
        $engine = new CorporateActionEngine($this->pdo);
        $calc = $engine->recalculateForFamily($familyId, false);

        $accounts = $this->loadInvestmentAccounts($familyId);
        $assets = $this->loadFamilyAssets($familyId);
        $rootMap = $this->buildRootMap($assets);
        $childrenByRoot = $this->buildChildrenMap($assets, $rootMap);

        $latestPrices = $this->loadLatestGlobalPrices();
        $latestFx = $this->loadLatestFxRates();
        $snapRows = $this->loadLatestPositionSnapshots($familyId);
        $latestBalSnaps = $this->loadLatestAccountBalanceSnapshots($familyId);
        $lastTxDates = $this->loadLastActivityDates($familyId);

        // Slå samman (account_id, root_asset_id) från transaktionsmotorn med eventuella rena snapshot-innehav
        $combinedByAccRoot = [];
        foreach ($calc['positions_by_account_asset'] as $key => $st) {
            $combinedByAccRoot[$key] = [
                'account_id'       => (int) $st['account_id'],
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

            $accStats[$aid] = [
                'id'                    => $aid,
                'display_name'          => (string) $acc['display_name'],
                'account_number_masked' => (string) ($acc['account_number_masked'] ?? ''),
                'market_value_sek'      => '0.00',
                'cost_basis_sek'        => '0.00',
                'cash_balance_sek'      => $cashSek,
                'realized_pnl_sek'      => (string) ($sum['realized_pnl_sek'] ?? '0.00'),
                'dividends_sek'         => (string) ($sum['dividends_sek'] ?? '0.00'),
                'unrealized_pnl_sek'    => '0.00',
                'unrealized_pnl_pct'    => '0.00',
                'total_value_sek'       => '0.00',
                'holdings_count'        => 0,
                'has_imported_data'     => $hasImportedData,
                'valuation_source'      => $valuationSource,
                'last_activity_date'    => $lastActivity,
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
                $rootAgg[$rid] = [
                    'id'                  => $rid,
                    'global_asset_id'     => $asset['global_asset_id'] !== null ? (int) $asset['global_asset_id'] : null,
                    'isin'                => $asset['isin'] !== null ? (string) $asset['isin'] : null,
                    'ticker'              => $asset['ticker'] !== null ? (string) $asset['ticker'] : null,
                    'name'                => (string) $asset['name'],
                    'asset_type'          => (string) $asset['asset_type'],
                    'currency'            => (string) $asset['currency'],
                    'quantity'            => '0.000000',
                    'cost_basis_sek'      => '0.00',
                    'avg_cost_sek'        => '0.000000',
                    'current_price_native'=> $pricing['price_native'],
                    'current_price_sek'   => $pricing['price_sek'],
                    'price_date'          => $pricing['price_date'],
                    'price_source'        => $pricing['price_source'],
                    'market_value_sek'    => '0.00',
                    'unrealized_pnl_sek'  => '0.00',
                    'unrealized_pnl_pct'  => '0.00',
                    'realized_pnl_sek'    => '0.00',
                    'dividends_sek'       => '0.00',
                    'fees_sek'            => '0.00',
                    'taxes_sek'           => '0.00',
                    'merged_child_count'  => count($childrenByRoot[$rid] ?? []),
                    'merged_children'     => $childrenByRoot[$rid] ?? [],
                    'account_ids'         => [],
                ];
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

        // Slutför kontomatrisens KPI:er
        $totalCash = '0.00';
        $totalRealized = '0.00';
        $totalDividends = '0.00';
        $accountsMatrix = [];

        foreach ($accStats as $aid => $st) {
            $st['unrealized_pnl_sek'] = DecimalMath::sub($st['market_value_sek'], $st['cost_basis_sek'], 2);
            $pct = DecimalMath::percent($st['unrealized_pnl_sek'], $st['cost_basis_sek'], 2);
            $st['unrealized_pnl_pct'] = $pct ?? '0.00';
            $st['total_value_sek'] = DecimalMath::add($st['market_value_sek'], $st['cash_balance_sek'], 2);
            $accountsMatrix[] = $st;

            if ($accountId === null || $accountId <= 0 || $aid === $accountId) {
                $totalCash = DecimalMath::add($totalCash, $st['cash_balance_sek'], 2);
                $totalRealized = DecimalMath::add($totalRealized, $st['realized_pnl_sek'], 2);
                $totalDividends = DecimalMath::add($totalDividends, $st['dividends_sek'], 2);
            }
        }

        // Beräkna totalt marknadsvärde & anskaffningsvärde för portföljen
        $totalMarket = '0.00';
        $totalCost = '0.00';
        foreach ($rootAgg as $h) {
            $totalMarket = DecimalMath::add($totalMarket, $h['market_value_sek'], 2);
            $totalCost = DecimalMath::add($totalCost, $h['cost_basis_sek'], 2);
        }

        $holdings = [];
        foreach ($rootAgg as $h) {
            $isActive = DecimalMath::compare($h['quantity'], '0', 6) > 0;
            $h['status'] = $isActive ? 'ACTIVE' : 'EXITED';

            if (!$includeExited && !$isActive) {
                continue;
            }

            $h['avg_cost_sek'] = $isActive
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

        usort($holdings, static function (array $a, array $b): int {
            if ($a['status'] !== $b['status']) {
                return $a['status'] === 'ACTIVE' ? -1 : 1;
            }
            return DecimalMath::compare($b['market_value_sek'], $a['market_value_sek'], 2);
        });

        $totalUnrealized = DecimalMath::sub($totalMarket, $totalCost, 2);
        $totalUnrealizedPct = DecimalMath::percent($totalUnrealized, $totalCost, 2) ?? '0.00';
        $totalPortfolioValue = DecimalMath::add($totalMarket, $totalCash, 2);
        $realizedPlusDividends = DecimalMath::add($totalRealized, $totalDividends, 2);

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
                'active_holdings_count'       => count(array_filter($holdings, static fn (array $h): bool => $h['status'] === 'ACTIVE')),
            ],
            'accounts_matrix'    => $accountsMatrix,
            'holdings'           => $holdings,
            'performance_series' => $this->loadPerformanceSeries($familyId, $accountId),
        ];
    }

    /**
     * Returnerar fullständig detaljvy för ett enskilt värdepapper inkl. hopslagen parent_asset_id-historik.
     *
     * @return array<string, mixed>
     */
    public function getAssetDetail(int $familyId, int $assetId): array
    {
        $assets = $this->loadFamilyAssets($familyId);
        if (!isset($assets[$assetId])) {
            throw new RuntimeException('Värdepapperet hittades inte i din familj.');
        }

        $rootMap = $this->buildRootMap($assets);
        $rootId = $rootMap[$assetId] ?? $assetId;
        $rootAsset = $assets[$rootId];
        $childrenByRoot = $this->buildChildrenMap($assets, $rootMap);

        $treeAssetIds = [$rootId];
        foreach ($childrenByRoot[$rootId] ?? [] as $child) {
            $treeAssetIds[] = (int) $child['id'];
        }

        $engine = new CorporateActionEngine($this->pdo);
        $calc = $engine->recalculateForFamily($familyId, false);

        $latestPrices = $this->loadLatestGlobalPrices();
        $latestFx = $this->loadLatestFxRates();
        $snapRows = $this->loadLatestPositionSnapshots($familyId);
        $snapByAccRoot = [];
        foreach ($snapRows as $sr) {
            $rid = $rootMap[(int) $sr['family_asset_id']] ?? (int) $sr['family_asset_id'];
            $snapByAccRoot[(int) $sr['account_id'] . ':' . $rid] = $sr;
        }

        $accounts = [];
        foreach ($this->loadInvestmentAccounts($familyId) as $acc) {
            $accounts[(int) $acc['id']] = $acc;
        }

        $perAccount = [];
        $totalQty = '0.000000';
        $totalCost = '0.00';
        $totalMarket = '0.00';
        $totalRealized = '0.00';
        $totalDividends = '0.00';
        $totalFees = '0.00';
        $totalTaxes = '0.00';
        $latestValuation = ['price_native' => null, 'price_sek' => null, 'price_date' => null, 'price_source' => null];

        foreach ($calc['positions_by_account_asset'] as $key => $st) {
            if ((int) $st['root_asset_id'] !== $rootId) {
                continue;
            }
            $aid = (int) $st['account_id'];
            $qty = (string) $st['quantity'];
            $cost = DecimalMath::round((string) $st['cost_basis_sek'], 2);

            $val = $this->resolveMarketValuation(
                $rootAsset,
                $qty,
                $cost,
                $latestPrices,
                $latestFx,
                $snapByAccRoot[$key] ?? null
            );
            $latestValuation = $val;

            $unreal = DecimalMath::compare($qty, '0', 6) > 0
                ? DecimalMath::sub($val['market_value_sek'], $cost, 2)
                : '0.00';

            $perAccount[] = [
                'account_id'            => $aid,
                'display_name'          => (string) ($accounts[$aid]['display_name'] ?? 'Konto'),
                'account_number_masked' => (string) ($accounts[$aid]['account_number_masked'] ?? ''),
                'quantity'              => $qty,
                'avg_cost_sek'          => DecimalMath::round((string) $st['avg_cost_sek'], 2),
                'cost_basis_sek'        => $cost,
                'market_value_sek'      => $val['market_value_sek'],
                'unrealized_pnl_sek'    => $unreal,
                'realized_pnl_sek'      => (string) $st['realized_pnl_sek'],
                'dividends_sek'         => (string) $st['dividends_sek'],
            ];

            $totalQty = DecimalMath::add($totalQty, $qty, 6);
            $totalCost = DecimalMath::add($totalCost, $cost, 2);
            $totalMarket = DecimalMath::add($totalMarket, $val['market_value_sek'], 2);
            $totalRealized = DecimalMath::add($totalRealized, (string) $st['realized_pnl_sek'], 2);
            $totalDividends = DecimalMath::add($totalDividends, (string) $st['dividends_sek'], 2);
            $totalFees = DecimalMath::add($totalFees, (string) $st['fees_sek'], 2);
            $totalTaxes = DecimalMath::add($totalTaxes, (string) $st['taxes_sek'], 2);
        }

        // Komplettera med rena position_snapshots-innehav för konton utan transaktionshistorik
        foreach ($snapByAccRoot as $key => $sr) {
            if (isset($calc['positions_by_account_asset'][$key])) {
                continue;
            }
            $aid = (int) $sr['account_id'];
            $srRoot = $rootMap[(int) $sr['family_asset_id']] ?? (int) $sr['family_asset_id'];
            if ($srRoot !== $rootId) {
                continue;
            }
            $qty = DecimalMath::normalize((string) $sr['quantity'], 6);
            $gav = DecimalMath::normalize((string) $sr['avg_cost_sek'], 6);
            $cost = DecimalMath::mul($qty, $gav, 2);

            $val = $this->resolveMarketValuation(
                $rootAsset,
                $qty,
                $cost,
                $latestPrices,
                $latestFx,
                $sr
            );
            $latestValuation = $val;

            $unreal = DecimalMath::compare($qty, '0', 6) > 0
                ? DecimalMath::sub($val['market_value_sek'], $cost, 2)
                : '0.00';

            $perAccount[] = [
                'account_id'            => $aid,
                'display_name'          => (string) ($accounts[$aid]['display_name'] ?? 'Konto'),
                'account_number_masked' => (string) ($accounts[$aid]['account_number_masked'] ?? ''),
                'quantity'              => $qty,
                'avg_cost_sek'          => DecimalMath::round($gav, 2),
                'cost_basis_sek'        => $cost,
                'market_value_sek'      => $val['market_value_sek'],
                'unrealized_pnl_sek'    => $unreal,
                'realized_pnl_sek'      => '0.00',
                'dividends_sek'         => '0.00',
            ];

            $totalQty = DecimalMath::add($totalQty, $qty, 6);
            $totalCost = DecimalMath::add($totalCost, $cost, 2);
            $totalMarket = DecimalMath::add($totalMarket, $val['market_value_sek'], 2);
        }

        $isActive = DecimalMath::compare($totalQty, '0', 6) > 0;
        $avgCostSek = $isActive ? DecimalMath::div($totalCost, $totalQty, 2) : '0.00';
        $totalUnreal = $isActive ? DecimalMath::sub($totalMarket, $totalCost, 2) : '0.00';
        $totalUnrealPct = ($isActive && DecimalMath::compare($totalCost, '0', 2) > 0)
            ? (DecimalMath::percent($totalUnreal, $totalCost, 2) ?? '0.00')
            : '0.00';

        // Ladda samtliga transaktioner för rot + historiska underposter
        $ph = implode(',', array_fill(0, count($treeAssetIds), '?'));
        $txStmt = $this->pdo->prepare(
            "SELECT it.id, it.account_id, it.family_asset_id, it.transaction_date, it.settlement_date,
                    it.broker_type_raw, it.canonical_behavior_code, it.quantity, it.price_native,
                    it.amount_native, it.amount_sek, it.fee_sek, it.tax_sek, it.fx_rate, it.currency,
                    a.display_name AS account_display_name, a.account_number_masked,
                    fa.isin AS asset_isin, fa.name AS asset_name
             FROM investment_transactions it
             INNER JOIN accounts a ON a.id = it.account_id AND a.family_id = it.family_id
             LEFT JOIN family_assets fa ON fa.id = it.family_asset_id AND fa.family_id = it.family_id
             WHERE it.family_id = ? AND it.is_quarantined = 0 AND it.family_asset_id IN ({$ph})
             ORDER BY it.transaction_date DESC, it.id DESC"
        );
        $txStmt->execute(array_merge([$familyId], $treeAssetIds));

        $transactions = array_map(static function (array $r) use ($calc): array {
            $txId = (int) $r['id'];
            $run = $calc['tx_running_state'][$txId] ?? [];
            return [
                'id'                      => $txId,
                'account_id'              => (int) $r['account_id'],
                'account_display_name'    => (string) $r['account_display_name'],
                'account_number_masked'   => (string) ($r['account_number_masked'] ?? ''),
                'family_asset_id'         => (int) $r['family_asset_id'],
                'asset_isin'              => $r['asset_isin'] !== null ? (string) $r['asset_isin'] : null,
                'asset_name'              => $r['asset_name'] !== null ? (string) $r['asset_name'] : null,
                'transaction_date'        => (string) $r['transaction_date'],
                'broker_type_raw'         => (string) $r['broker_type_raw'],
                'canonical_behavior_code' => (string) $r['canonical_behavior_code'],
                'quantity'                => DecimalMath::normalize((string) $r['quantity'], 6),
                'price_native'            => $r['price_native'] !== null ? DecimalMath::normalize((string) $r['price_native'], 2) : null,
                'amount_sek'              => DecimalMath::normalize((string) $r['amount_sek'], 2),
                'fee_sek'                 => DecimalMath::normalize((string) $r['fee_sek'], 2),
                'tax_sek'                 => DecimalMath::normalize((string) $r['tax_sek'], 2),
                'fx_rate'                 => DecimalMath::normalize((string) $r['fx_rate'], 4),
                'currency'                => (string) $r['currency'],
                'quantity_after'          => $run['quantity_after'] ?? '0.000000',
                'avg_cost_sek_after'      => isset($run['avg_cost_sek_after']) ? DecimalMath::round((string) $run['avg_cost_sek_after'], 2) : '0.00',
                'realized_pnl_sek'        => $run['realized_pnl_sek'] ?? '0.00',
            ];
        }, $txStmt->fetchAll());

        $priceHistory = [];
        if ($rootAsset['global_asset_id'] !== null) {
            $pStmt = $this->pdo->prepare(
                'SELECT price_date, close_price, currency, source
                 FROM daily_prices
                 WHERE global_asset_id = :gid
                 ORDER BY price_date ASC
                 LIMIT 180'
            );
            $pStmt->execute([':gid' => (int) $rootAsset['global_asset_id']]);
            $priceHistory = array_map(static fn (array $p): array => [
                'date'        => (string) $p['price_date'],
                'close_price' => DecimalMath::normalize((string) $p['close_price'], 2),
                'currency'    => (string) $p['currency'],
                'source'      => (string) $p['source'],
            ], $pStmt->fetchAll());
        }

        return [
            'asset' => [
                'id'              => $rootId,
                'requested_id'    => $assetId,
                'global_asset_id' => $rootAsset['global_asset_id'] !== null ? (int) $rootAsset['global_asset_id'] : null,
                'isin'            => $rootAsset['isin'] !== null ? (string) $rootAsset['isin'] : null,
                'ticker'          => $rootAsset['ticker'] !== null ? (string) $rootAsset['ticker'] : null,
                'name'            => (string) $rootAsset['name'],
                'asset_type'      => (string) $rootAsset['asset_type'],
                'currency'        => (string) $rootAsset['currency'],
                'status'          => $isActive ? 'ACTIVE' : 'EXITED',
                'merged_children' => $childrenByRoot[$rootId] ?? [],
            ],
            'summary' => [
                'quantity'             => $totalQty,
                'avg_cost_sek'         => $avgCostSek,
                'cost_basis_sek'       => $totalCost,
                'current_price_native' => $latestValuation['price_native'],
                'current_price_sek'    => $latestValuation['price_sek'],
                'price_date'           => $latestValuation['price_date'],
                'price_source'         => $latestValuation['price_source'],
                'market_value_sek'     => $totalMarket,
                'unrealized_pnl_sek'   => $totalUnreal,
                'unrealized_pnl_pct'   => $totalUnrealPct,
                'realized_pnl_sek'     => $totalRealized,
                'dividends_sek'        => $totalDividends,
                'fees_sek'             => $totalFees,
                'taxes_sek'            => $totalTaxes,
            ],
            'per_account'   => $perAccount,
            'price_history' => $priceHistory,
            'transactions'  => $transactions,
        ];
    }

    /**
     * @param array<string, mixed> $asset
     * @param array<int, array{close_price: string, currency: string, price_date: string, source: string}> $latestPrices
     * @param array<string, string> $latestFx
     * @param array<string, mixed>|null $snapRow
     * @return array{market_value_sek: string, price_native: ?string, price_sek: ?string, price_date: ?string, price_source: ?string}
     */
    private function resolveMarketValuation(
        array $asset,
        string $qty,
        string $costBasisSek,
        array $latestPrices,
        array $latestFx,
        ?array $snapRow
    ): array {
        $globalId = $asset['global_asset_id'] !== null ? (int) $asset['global_asset_id'] : null;
        $assetCcy = strtoupper((string) ($asset['currency'] ?? 'SEK'));
        $isActive = DecimalMath::compare($qty, '0', 6) > 0;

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
            ];
        }

        // 2. Senaste position_snapshots där marknadsvärde > 0 eller market_price_native > 0
        if (is_array($snapRow)) {
            $snapMkt = DecimalMath::normalize((string) ($snapRow['market_value_sek'] ?? '0'), 2);
            $snapQty = DecimalMath::normalize((string) ($snapRow['quantity'] ?? '0'), 6);
            $priceNative = DecimalMath::normalize((string) ($snapRow['market_price_native'] ?? '0'), 6);
            $fx = DecimalMath::normalize((string) ($snapRow['fx_rate'] ?? '1.000000'), 6);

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

                return [
                    'market_value_sek' => $mkt,
                    'price_native'     => $priceSek,
                    'price_sek'        => $priceSek,
                    'price_date'       => $snapDate !== '' ? $snapDate : null,
                    'price_source'     => 'AVANZA_POSITION',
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
            ];
        }

        // 4. Fallback till anskaffningsvärde (t.ex. liten fondrest utan kurs/marknadsvärde)
        return [
            'market_value_sek' => $isActive ? $costBasisSek : '0.00',
            'price_native'     => null,
            'price_sek'        => null,
            'price_date'       => null,
            'price_source'     => null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadInvestmentAccounts(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, display_name, account_number_masked, institution, opening_balance_sek, opening_balance_date
             FROM accounts
             WHERE family_id = :fid AND account_category = 'INVESTMENT' AND is_active = 1
             ORDER BY display_name ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        return $stmt->fetchAll();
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
        $stmt = $this->pdo->prepare(
            'SELECT id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, is_active
             FROM family_assets
             WHERE family_id = :fid
             ORDER BY id ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        $map = [];
        foreach ($stmt->fetchAll() as $r) {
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
        $rows = $this->pdo->query(
            'SELECT dp.global_asset_id, dp.close_price, dp.currency, dp.price_date, dp.source
             FROM daily_prices dp
             INNER JOIN (
                 SELECT global_asset_id, MAX(price_date) AS max_date
                 FROM daily_prices
                 WHERE (close_price + 0) > 0
                 GROUP BY global_asset_id
             ) latest ON latest.global_asset_id = dp.global_asset_id AND latest.max_date = dp.price_date
             WHERE (dp.close_price + 0) > 0
             ORDER BY dp.id DESC'
        )->fetchAll();

        $map = [];
        foreach ($rows as $r) {
            $gid = (int) $r['global_asset_id'];
            $price = DecimalMath::normalize((string) $r['close_price'], 6);
            if (!isset($map[$gid]) && DecimalMath::compare($price, '0', 6) > 0) {
                $map[$gid] = [
                    'close_price' => $price,
                    'currency'    => (string) $r['currency'],
                    'price_date'  => (string) $r['price_date'],
                    'source'      => (string) $r['source'],
                ];
            }
        }
        return $map;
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
     * Bygger portföljens avkastningshistorik (index = 100) jämförd mot OMXSPI.
     *
     * @return array{labels: list<string>, portfolio_index: list<float>, omxspi_index: list<float>}
     */
    private function loadPerformanceSeries(int $familyId, ?int $accountId): array
    {
        if ($accountId !== null && $accountId > 0) {
            $stmt = $this->pdo->prepare(
                'SELECT snapshot_date, twr_index
                 FROM investment_performance_snapshots
                 WHERE family_id = :fid AND account_id = :aid
                 ORDER BY snapshot_date ASC
                 LIMIT 90'
            );
            $stmt->execute([':fid' => $familyId, ':aid' => $accountId]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT snapshot_date, twr_index
                 FROM investment_performance_snapshots
                 WHERE family_id = :fid AND account_id IS NULL
                 ORDER BY snapshot_date ASC
                 LIMIT 90'
            );
            $stmt->execute([':fid' => $familyId]);
        }

        $snaps = $stmt->fetchAll();
        if ($snaps === []) {
            return ['labels' => [], 'portfolio_index' => [], 'omxspi_index' => []];
        }

        // Hämta OMXSPI-kurser för samma period (normaliserat till bas 100)
        $omxRows = $this->pdo->query(
            "SELECT dp.price_date, dp.close_price
             FROM daily_prices dp
             INNER JOIN global_assets ga ON ga.id = dp.global_asset_id
             WHERE ga.ticker = 'OMXSPI' OR ga.isin = 'SE0000744195'
             ORDER BY dp.price_date ASC"
        )->fetchAll();

        $omxByDate = [];
        foreach ($omxRows as $r) {
            $omxByDate[(string) $r['price_date']] = DecimalMath::normalize((string) $r['close_price'], 6);
        }

        $labels = [];
        $portfolioIndex = [];
        $omxIndex = [];
        $omxBase = null;

        foreach ($snaps as $s) {
            $dt = (string) $s['snapshot_date'];
            $labels[] = $dt;
            $portfolioIndex[] = (float) DecimalMath::round((string) $s['twr_index'], 2);

            $omxClose = $omxByDate[$dt] ?? $this->findNearestPriorClose($omxByDate, $dt);
            if ($omxClose !== null && DecimalMath::compare($omxClose, '0', 6) > 0) {
                if ($omxBase === null) {
                    $omxBase = $omxClose;
                }
                $idxVal = DecimalMath::mul(DecimalMath::div($omxClose, $omxBase, 6), '100', 2);
                $omxIndex[] = (float) $idxVal;
            } else {
                $omxIndex[] = 100.0;
            }
        }

        return [
            'labels'          => $labels,
            'portfolio_index' => $portfolioIndex,
            'omxspi_index'    => $omxIndex,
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
