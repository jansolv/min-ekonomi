<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Investments;

use DateTimeImmutable;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Reports\FinancialGlossaryLoader;
use MinEkonomi\Services\Reports\ReportIngestionService;
use PDO;
use RuntimeException;

/**
 * Deterministisk värdepappersdetaljmotor för /investments/asset/{id} (Zero AI Math / DecimalMath).
 * Levererar: 5-stegs status, certifikat <-> underliggande koppling, indikatorer (1D/1V/1M/YTD/RSI(14)/52V),
 * MA50/MA200-serier, köp-/säljmarkörer, switcher_assets, per-konto-fördelning och transaktionshistorik.
 */
final class AssetDetailService
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * @return array<string, mixed>
     */
    public function getAssetDetail(int $familyId, int $assetId, ?int $userId = null, ?string $userRole = null): array
    {
        $assets = $this->loadFamilyAssets($familyId);
        if (!isset($assets[$assetId])) {
            throw new RuntimeException('Värdepapperet hittades inte i din familj.', 404);
        }

        $rootMap = $this->buildRootMap($assets);
        $rootId = $rootMap[$assetId] ?? $assetId;
        $visibility = new AccountVisibilityService($this->pdo);
        if (!$visibility->canViewAsset($familyId, $userId, $rootId)) {
            throw new RuntimeException('Åtkomst nekad till detta värdepapper.', 403);
        }
        $hiddenAssetIds = array_flip($visibility->getHiddenPrivatePensionAssetIds($familyId, $userId));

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
        foreach ($this->loadInvestmentAccounts($familyId, $userId) as $acc) {
            $accounts[(int) $acc['id']] = $acc;
        }

        $rootStatus = strtoupper((string) ($rootAsset['status'] ?? (((int) $rootAsset['is_active'] === 1) ? 'ACTIVE' : 'EXITED')));
        $isFrozen = $rootStatus === 'DELISTED_FROZEN';
        $isIndirect = $rootStatus === 'INDIRECT_HOLDING';

        $perAccount = [];
        $totalQty = '0.000000';
        $totalCost = '0.00';
        $totalMarket = '0.00';
        $totalRealized = '0.00';
        $totalDividends = '0.00';
        $totalFees = '0.00';
        $totalTaxes = '0.00';
        $latestValuation = ['price_native' => null, 'price_sek' => null, 'price_date' => null, 'price_source' => null];

        // För-resolva pris även för WATCHLIST / INDIRECT_HOLDING (0 innehav)
        $latestValuation = $this->resolveMarketValuation(
            $rootAsset,
            '0.000000',
            '0.00',
            $latestPrices,
            $latestFx,
            null
        );

        foreach ($calc['positions_by_account_asset'] as $key => $st) {
            if ((int) $st['root_asset_id'] !== $rootId) {
                continue;
            }
            $aid = (int) $st['account_id'];
            if (!isset($accounts[$aid])) {
                continue;
            }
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

            $unreal = (!$isFrozen && !$isIndirect && DecimalMath::compare($qty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0)
                ? DecimalMath::sub($val['market_value_sek'], $cost, 2)
                : '0.00';

            $accMeta = $accounts[$aid];
            $accCat = strtoupper((string) ($accMeta['account_category'] ?? 'INVESTMENT'));
            $accOwnerId = isset($accMeta['owner_user_id']) && $accMeta['owner_user_id'] !== null ? (int) $accMeta['owner_user_id'] : null;
            $accOwnerName = isset($accMeta['owner_display_name']) && $accMeta['owner_display_name'] !== null && trim((string) $accMeta['owner_display_name']) !== ''
                ? trim((string) $accMeta['owner_display_name'])
                : ($accMeta['owner_email'] ?? null);

            $perAccount[] = [
                'account_id'            => $aid,
                'account_category'      => $accCat,
                'owner_user_id'         => $accOwnerId,
                'owner_name'            => $accOwnerName !== null ? (string) $accOwnerName : null,
                'is_shared_via_grant'   => $accCat === 'PENSION' && $userId !== null && $accOwnerId !== null && $accOwnerId !== $userId,
                'display_name'          => (string) ($accMeta['display_name'] ?? 'Konto'),
                'account_number_masked' => (string) ($accMeta['account_number_masked'] ?? ''),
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

        foreach ($snapByAccRoot as $key => $sr) {
            if (isset($calc['positions_by_account_asset'][$key])) {
                continue;
            }
            $aid = (int) $sr['account_id'];
            if (!isset($accounts[$aid])) {
                continue;
            }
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

            $unreal = (!$isFrozen && !$isIndirect && DecimalMath::compare($qty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0)
                ? DecimalMath::sub($val['market_value_sek'], $cost, 2)
                : '0.00';

            $accMeta = $accounts[$aid];
            $accCat = strtoupper((string) ($accMeta['account_category'] ?? 'INVESTMENT'));
            $accOwnerId = isset($accMeta['owner_user_id']) && $accMeta['owner_user_id'] !== null ? (int) $accMeta['owner_user_id'] : null;
            $accOwnerName = isset($accMeta['owner_display_name']) && $accMeta['owner_display_name'] !== null && trim((string) $accMeta['owner_display_name']) !== ''
                ? trim((string) $accMeta['owner_display_name'])
                : ($accMeta['owner_email'] ?? null);

            $perAccount[] = [
                'account_id'            => $aid,
                'account_category'      => $accCat,
                'owner_user_id'         => $accOwnerId,
                'owner_name'            => $accOwnerName !== null ? (string) $accOwnerName : null,
                'is_shared_via_grant'   => $accCat === 'PENSION' && $userId !== null && $accOwnerId !== null && $accOwnerId !== $userId,
                'display_name'          => (string) ($accMeta['display_name'] ?? 'Konto'),
                'account_number_masked' => (string) ($accMeta['account_number_masked'] ?? ''),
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

        if ($isFrozen) {
            $totalMarket = '0.00';
        }

        $hasPos = DecimalMath::compare($totalQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0;
        $avgCostSek = $hasPos ? DecimalMath::div($totalCost, $totalQty, 2) : '0.00';
        $totalUnreal = (!$isFrozen && !$isIndirect && $hasPos) ? DecimalMath::sub($totalMarket, $totalCost, 2) : '0.00';
        $totalUnrealPct = (!$isFrozen && !$isIndirect && $hasPos && DecimalMath::compare($totalCost, '0', 2) > 0)
            ? (DecimalMath::percent($totalUnreal, $totalCost, 2) ?? '0.00')
            : '0.00';

        // Ladda samtliga transaktioner för rot + historiska underposter (enbart synliga konton)
        $visibleAccIds = array_keys($accounts);
        if ($visibleAccIds === []) {
            $txRows = [];
        } else {
            $ph = implode(',', array_fill(0, count($treeAssetIds), '?'));
            $accPh = implode(',', array_fill(0, count($visibleAccIds), '?'));
            $hasManualCb = CorporateActionEngine::hasColumn($this->pdo, 'investment_transactions', 'manual_cost_basis_sek');
            $manualCbCol = $hasManualCb ? 'it.manual_cost_basis_sek' : 'NULL AS manual_cost_basis_sek';
            $txStmt = $this->pdo->prepare(
                "SELECT it.id, it.account_id, it.family_asset_id, it.transaction_date, it.settlement_date,
                        it.broker_type_raw, it.canonical_behavior_code, it.quantity, it.price_native,
                        it.amount_native, it.amount_sek, {$manualCbCol}, it.fee_sek, it.tax_sek, it.fx_rate, it.currency,
                        a.display_name AS account_display_name, a.account_number_masked, a.account_category,
                        fa.isin AS asset_isin, fa.name AS asset_name
                 FROM investment_transactions it
                 INNER JOIN accounts a ON a.id = it.account_id AND a.family_id = it.family_id
                 LEFT JOIN family_assets fa ON fa.id = it.family_asset_id AND fa.family_id = it.family_id
                 WHERE it.family_id = ? AND it.is_quarantined = 0
                   AND it.family_asset_id IN ({$ph})
                   AND it.account_id IN ({$accPh})
                 ORDER BY it.transaction_date DESC, it.id DESC"
            );
            $txStmt->execute(array_merge([$familyId], $treeAssetIds, $visibleAccIds));
            $txRows = $txStmt->fetchAll();
        }
        $canEditByAcc = [];
        if ($userId !== null && $userRole !== null) {
            foreach ($visibleAccIds as $vAid) {
                $canEditByAcc[$vAid] = $visibility->canManageAccount($familyId, $userId, $userRole, $vAid);
            }
        }
        $transactions = array_map(static function (array $r) use ($calc, $canEditByAcc): array {
            $txId = (int) $r['id'];
            $aid = (int) $r['account_id'];
            $run = $calc['tx_running_state'][$txId] ?? [];
            $isInKind = !empty($run['is_external_in_kind_deposit']);
            $manualCb = isset($run['manual_cost_basis_sek']) && $run['manual_cost_basis_sek'] !== null
                ? (string) $run['manual_cost_basis_sek']
                : ($r['manual_cost_basis_sek'] !== null ? DecimalMath::normalize((string) $r['manual_cost_basis_sek'], 2) : null);
            return [
                'id'                          => $txId,
                'account_id'                  => $aid,
                'account_display_name'        => (string) $r['account_display_name'],
                'account_number_masked'       => (string) ($r['account_number_masked'] ?? ''),
                'family_asset_id'             => (int) $r['family_asset_id'],
                'asset_isin'                  => $r['asset_isin'] !== null ? (string) $r['asset_isin'] : null,
                'asset_name'                  => $r['asset_name'] !== null ? (string) $r['asset_name'] : null,
                'transaction_date'            => (string) $r['transaction_date'],
                'broker_type_raw'             => (string) $r['broker_type_raw'],
                'canonical_behavior_code'     => (string) $r['canonical_behavior_code'],
                'quantity'                    => DecimalMath::normalize((string) $r['quantity'], 6),
                'price_native'                => $r['price_native'] !== null ? DecimalMath::normalize((string) $r['price_native'], 2) : null,
                'amount_sek'                  => DecimalMath::normalize((string) $r['amount_sek'], 2),
                'fee_sek'                     => DecimalMath::normalize((string) $r['fee_sek'], 2),
                'tax_sek'                     => DecimalMath::normalize((string) $r['tax_sek'], 2),
                'fx_rate'                     => DecimalMath::normalize((string) $r['fx_rate'], 4),
                'currency'                    => (string) $r['currency'],
                'quantity_after'              => $run['quantity_after'] ?? '0.000000',
                'avg_cost_sek_after'          => isset($run['avg_cost_sek_after']) ? DecimalMath::round((string) $run['avg_cost_sek_after'], 2) : '0.00',
                'realized_pnl_sek'            => $run['realized_pnl_sek'] ?? '0.00',
                'is_external_in_kind_deposit' => $isInKind,
                'can_edit_cost_basis'         => $isInKind && !empty($canEditByAcc[$aid]),
                'manual_cost_basis_sek'       => $manualCb,
                'effective_cost_basis_sek'    => $isInKind ? ($run['effective_cost_basis_sek'] ?? null) : null,
                'effective_unit_cost_sek'     => $isInKind ? ($run['effective_unit_cost_sek'] ?? null) : null,
                'cost_basis_source'           => $isInKind ? ($run['cost_basis_source'] ?? null) : null,
            ];
        }, $txRows);

        // Köp-/säljmarkörer för kursgrafen
        $tradeMarkers = [];
        foreach (array_reverse($transactions) as $t) {
            $code = strtoupper((string) $t['canonical_behavior_code']);
            if ($code !== 'BUY' && $code !== 'SELL') {
                continue;
            }
            $tradeMarkers[] = [
                'date'         => $t['transaction_date'],
                'type'         => $code,
                'quantity'     => $t['quantity'],
                'price_native' => $t['price_native'],
                'amount_sek'   => $t['amount_sek'],
                'currency'     => $t['currency'],
            ];
        }

        // Kurshistorik + MA50/MA200 + indikatorer (1D, 1V, 1M, YTD, RSI(14), 52V)
        $priceSeriesData = $this->loadPriceHistoryAndIndicators($rootAsset['global_asset_id'] !== null ? (int) $rootAsset['global_asset_id'] : null);

        // Certifikat <-> Underliggande bolag (aldrig via parent_asset_id)
        $assetType = strtoupper((string) $rootAsset['asset_type']);
        $exposureDirection = null;
        if ($assetType === 'CERTIFICATE') {
            $rawDir = strtoupper(trim((string) ($rootAsset['exposure_direction'] ?? '')));
            $exposureDirection = in_array($rawDir, ['LONG', 'INVERSE'], true)
                ? $rawDir
                : CorporateActionEngine::detectCertificateDirection((string) $rootAsset['name']);
        }

        $underlyingAsset = null;
        $uId = $rootAsset['underlying_asset_id'] !== null ? (int) $rootAsset['underlying_asset_id'] : 0;
        if ($uId > 0 && isset($assets[$uId])) {
            $ua = $assets[$uId];
            $underlyingAsset = [
                'id'       => $uId,
                'name'     => (string) $ua['name'],
                'ticker'   => $ua['ticker'] !== null ? (string) $ua['ticker'] : null,
                'isin'     => $ua['isin'] !== null ? (string) $ua['isin'] : null,
                'currency' => (string) $ua['currency'],
                'status'   => (string) $ua['status'],
            ];
        }

        $linkedCertificates = [];
        foreach ($assets as $cid => $cand) {
            if (isset($hiddenAssetIds[$cid])) {
                continue;
            }
            if ($cand['underlying_asset_id'] === null || (int) $cand['underlying_asset_id'] !== $rootId) {
                continue;
            }
            $cDirRaw = strtoupper(trim((string) ($cand['exposure_direction'] ?? '')));
            $cDir = in_array($cDirRaw, ['LONG', 'INVERSE'], true)
                ? $cDirRaw
                : CorporateActionEngine::detectCertificateDirection((string) $cand['name']);
            $cQty = '0.000000';
            $cMkt = '0.00';
            foreach ($calc['positions_by_account_asset'] as $cKey => $cSt) {
                if ((int) $cSt['root_asset_id'] === $cid && isset($accounts[(int) $cSt['account_id']])) {
                    $cQty = DecimalMath::add($cQty, (string) $cSt['quantity'], 6);
                    $cVal = $this->resolveMarketValuation(
                        $cand,
                        (string) $cSt['quantity'],
                        DecimalMath::round((string) $cSt['cost_basis_sek'], 2),
                        $latestPrices,
                        $latestFx,
                        $snapByAccRoot[$cKey] ?? null
                    );
                    $cMkt = DecimalMath::add($cMkt, $cVal['market_value_sek'], 2);
                }
            }
            $linkedCertificates[] = [
                'id'                 => $cid,
                'name'               => (string) $cand['name'],
                'ticker'             => $cand['ticker'] !== null ? (string) $cand['ticker'] : null,
                'currency'           => (string) $cand['currency'],
                'status'             => (string) $cand['status'],
                'exposure_direction' => $cDir,
                'quantity'           => $cQty,
                'market_value_sek'   => $cMkt,
            ];
        }

        // Switcher assets för snabbnavigering i toppen
        $switcherAssets = [];
        $statusRank = [
            'ACTIVE'           => 0,
            'INDIRECT_HOLDING' => 1,
            'WATCHLIST'        => 2,
            'EXITED'           => 3,
            'DELISTED_FROZEN'  => 4,
        ];
        foreach ($assets as $sid => $sa) {
            if (isset($hiddenAssetIds[$sid])) {
                continue;
            }
            if ($sa['parent_asset_id'] !== null || strtoupper((string) $sa['asset_type']) === 'CORPORATE_ACTION_SUB') {
                continue;
            }
            $switcherAssets[] = [
                'id'          => $sid,
                'name'        => (string) $sa['name'],
                'ticker'      => $sa['ticker'] !== null ? (string) $sa['ticker'] : null,
                'isin'        => $sa['isin'] !== null ? (string) $sa['isin'] : null,
                'currency'    => (string) $sa['currency'],
                'asset_type'  => (string) $sa['asset_type'],
                'status'      => (string) $sa['status'],
                'sector_name' => (string) ($sa['sector_name'] ?? 'Övrigt'),
            ];
        }
        usort($switcherAssets, static function (array $a, array $b) use ($statusRank): int {
            $ra = $statusRank[$a['status']] ?? 9;
            $rb = $statusRank[$b['status']] ?? 9;
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return strcasecmp((string) $a['name'], (string) $b['name']);
        });

        $searchProfile = null;
        if (!empty($rootAsset['search_profile_json']) && is_string($rootAsset['search_profile_json'])) {
            $decodedSp = json_decode($rootAsset['search_profile_json'], true);
            if (is_array($decodedSp)) {
                $searchProfile = $decodedSp;
            }
        }

        $effectiveStatus = $rootStatus;
        if (!CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status')) {
            $effectiveStatus = $hasPos ? 'ACTIVE' : 'EXITED';
        }

        // Kvartalsrapporter, värderingsband & finansiell ordlista (Fas 2.1b)
        $currentPriceNative = $latestValuation['price_native'];
        $reportBundle = $this->loadReportsAndValuationBands(
            $familyId,
            $rootId,
            $currentPriceNative !== null ? (string) $currentPriceNative : null,
            (string) $rootAsset['currency']
        );

        return [
            'asset' => [
                'id'                        => $rootId,
                'requested_id'              => $assetId,
                'global_asset_id'           => $rootAsset['global_asset_id'] !== null ? (int) $rootAsset['global_asset_id'] : null,
                'isin'                      => $rootAsset['isin'] !== null ? (string) $rootAsset['isin'] : null,
                'ticker'                    => $rootAsset['ticker'] !== null ? (string) $rootAsset['ticker'] : null,
                'name'                      => (string) $rootAsset['name'],
                'asset_type'                => (string) $rootAsset['asset_type'],
                'sector_id'                 => $rootAsset['sector_id'] !== null ? (int) $rootAsset['sector_id'] : null,
                'sector_name'               => (string) ($rootAsset['sector_name'] ?? 'Övrigt'),
                'currency'                  => (string) $rootAsset['currency'],
                'market_mic'                => $rootAsset['market_mic'] !== null ? (string) $rootAsset['market_mic'] : null,
                'country'                   => $rootAsset['country'] !== null ? (string) $rootAsset['country'] : null,
                'price_symbol'              => $rootAsset['price_symbol'] !== null ? (string) $rootAsset['price_symbol'] : null,
                'status'                    => $effectiveStatus,
                'underlying_asset_id'       => $uId > 0 ? $uId : null,
                'exposure_direction'        => $exposureDirection,
                'underlying_asset'          => $underlyingAsset,
                'linked_certificates'       => $linkedCertificates,
                'merged_children'           => $childrenByRoot[$rootId] ?? [],
                'search_profile'            => $searchProfile,
                'search_profile_updated_at' => $rootAsset['search_profile_updated_at'] ?? null,
                'tx_count'                  => count($transactions),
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
                'indicators'           => $priceSeriesData['indicators'],
            ],
            'per_account'     => $perAccount,
            'price_history'   => $priceSeriesData['price_history'],
            'ma50_series'     => $priceSeriesData['ma50_series'],
            'ma200_series'    => $priceSeriesData['ma200_series'],
            'trade_markers'   => $tradeMarkers,
            'switcher_assets'    => $switcherAssets,
            'transactions'       => $transactions,
            'reports'              => $reportBundle['reports'],
            'latest_valuation'     => $reportBundle['latest_valuation'],
            'valuation_bands'      => $reportBundle['valuation_bands'],
            'financial_glossary'   => FinancialGlossaryLoader::load(),
            'news'                 => $this->loadAssetNews($familyId, $rootId),
            'latest_analysis_card' => $this->loadLatestAnalysisCard($familyId, $rootId),
        ];
    }

    /**
     * Hämtar de senaste 15 nyheterna kopplade till denna tillgång (strikt tenant-isolerat).
     *
     * @return list<array<string, mixed>>
     */
    private function loadAssetNews(int $familyId, int $rootAssetId): array
    {
        if (
            !CorporateActionEngine::hasTable($this->pdo, 'asset_news')
            || !CorporateActionEngine::hasTable($this->pdo, 'asset_news_links')
        ) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            'SELECT n.id, n.source_url, n.headline, n.news_summary, n.impact_analysis,
                    n.overall_sentiment, n.published_at,
                    l.matched_entity_or_term, l.asset_impact_sentiment, l.asset_impact_note
             FROM asset_news n
             INNER JOIN asset_news_links l ON l.news_id = n.id AND l.family_id = n.family_id
             WHERE n.family_id = :fid AND l.family_asset_id = :aid
             ORDER BY n.published_at DESC, n.id DESC
             LIMIT 15'
        );
        $stmt->execute([':fid' => $familyId, ':aid' => $rootAssetId]);
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $out[] = [
                'id'                     => (int) $r['id'],
                'source_url'             => (string) $r['source_url'],
                'headline'               => (string) $r['headline'],
                'news_summary'           => (string) $r['news_summary'],
                'impact_analysis'        => $r['impact_analysis'] !== null ? (string) $r['impact_analysis'] : null,
                'overall_sentiment'      => (string) ($r['overall_sentiment'] ?? 'NEUTRAL'),
                'asset_impact_sentiment' => (string) ($r['asset_impact_sentiment'] ?? $r['overall_sentiment'] ?? 'NEUTRAL'),
                'asset_impact_note'      => $r['asset_impact_note'] !== null ? (string) $r['asset_impact_note'] : null,
                'matched_entity_or_term' => $r['matched_entity_or_term'] !== null ? (string) $r['matched_entity_or_term'] : null,
                'published_at'           => (string) $r['published_at'],
            ];
        }
        return $out;
    }

    /**
     * Returnerar det nyaste analyskortet för bolaget — prioriterar automatiskt
     * nyare ON_DEMAND-analys framför äldre WEEKLY_NEWSLETTER-utgåva.
     *
     * @return ?array<string, mixed>
     */
    private function loadLatestAnalysisCard(int $familyId, int $rootAssetId): ?array
    {
        $bestCard = null;
        $bestTs = '';

        if (CorporateActionEngine::hasTable($this->pdo, 'asset_analyses')) {
            $stmt = $this->pdo->prepare(
                'SELECT id, analysis_date, source, card_json, created_at
                 FROM asset_analyses
                 WHERE family_id = :fid AND family_asset_id = :aid
                 ORDER BY analysis_date DESC, id DESC
                 LIMIT 5'
            );
            $stmt->execute([':fid' => $familyId, ':aid' => $rootAssetId]);
            foreach ($stmt->fetchAll() ?: [] as $row) {
                $decoded = is_string($row['card_json'] ?? null) ? json_decode($row['card_json'], true) : null;
                if (!is_array($decoded)) {
                    continue;
                }
                $ts = (string) ($row['analysis_date'] ?: $row['created_at']);
                if ($bestCard === null || strcmp($ts, $bestTs) > 0 || (strcmp($ts, $bestTs) === 0 && strtoupper((string) $row['source']) === 'ON_DEMAND')) {
                    $bestTs = $ts;
                    $bestCard = [
                        'id'               => (int) $row['id'],
                        'analysis_date'    => $ts,
                        'source'           => strtoupper((string) $row['source']),
                        'year_week'        => (string) ($decoded['year_week'] ?? ''),
                        'sentiment'        => (string) ($decoded['sentiment'] ?? 'NEUTRAL'),
                        'signal_strength'  => $decoded['signal_strength'] ?? null,
                        'signal_direction' => $decoded['signal_direction'] ?? null,
                        'signal_label'     => (string) ($decoded['signal_label'] ?? 'Neutral'),
                        'signal_arrow'     => (string) ($decoded['signal_arrow'] ?? '→'),
                        'summary'          => (string) ($decoded['conclusion'] ?? $decoded['summary'] ?? ''),
                        'quiet_week'       => !empty($decoded['quiet_week_carry_forward']),
                        'raw_card'         => $decoded,
                    ];
                }
            }
        }

        if (CorporateActionEngine::hasTable($this->pdo, 'weekly_newsletters')) {
            $nStmt = $this->pdo->prepare(
                'SELECT id, year_week, newsletter_date, asset_cards_json, created_at
                 FROM weekly_newsletters
                 WHERE family_id = :fid AND asset_cards_json IS NOT NULL
                 ORDER BY newsletter_date DESC, id DESC
                 LIMIT 5'
            );
            $nStmt->execute([':fid' => $familyId]);
            foreach ($nStmt->fetchAll() ?: [] as $nr) {
                $decoded = json_decode((string) $nr['asset_cards_json'], true);
                $cards = is_array($decoded) && isset($decoded['cards']) && is_array($decoded['cards']) ? $decoded['cards'] : [];
                foreach ($cards as $c) {
                    if (!is_array($c) || (int) ($c['asset_id'] ?? 0) !== $rootAssetId) {
                        continue;
                    }
                    $ts = (string) ($nr['newsletter_date'] . ' 08:00:00');
                    if ($bestCard === null || strcmp($ts, $bestTs) > 0) {
                        $bestTs = $ts;
                        $bestCard = [
                            'id'               => (int) $nr['id'],
                            'analysis_date'    => $ts,
                            'source'           => 'WEEKLY_NEWSLETTER',
                            'year_week'        => (string) $nr['year_week'],
                            'sentiment'        => (string) ($c['sentiment'] ?? 'NEUTRAL'),
                            'signal_strength'  => $c['signal_strength'] ?? null,
                            'signal_direction' => $c['signal_direction'] ?? null,
                            'signal_label'     => (string) ($c['signal_label'] ?? 'Neutral'),
                            'signal_arrow'     => (string) ($c['signal_arrow'] ?? '→'),
                            'summary'          => (string) ($c['conclusion'] ?? $c['summary'] ?? ''),
                            'quiet_week'       => !empty($c['quiet_week_carry_forward']),
                            'raw_card'         => $c,
                        ];
                    }
                }
            }
        }

        return $bestCard;
    }

    /**
     * Hämtar samtliga kvartalsrapporter, bifogade filer och stegvisa värderingsband
     * för en tillgång (strikt avgränsat till sessionens family_id).
     *
     * @return array{
     *   reports: list<array<string, mixed>>,
     *   latest_valuation: ?array<string, mixed>,
     *   valuation_bands: list<array<string, mixed>>
     * }
     */
    private function loadReportsAndValuationBands(
        int $familyId,
        int $rootAssetId,
        ?string $currentPriceNative,
        string $defaultCurrency
    ): array {
        if (!CorporateActionEngine::hasTable($this->pdo, 'reports')) {
            return [
                'reports'          => [],
                'latest_valuation' => null,
                'valuation_bands'  => [],
            ];
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, family_asset_id, report_year, report_quarter, ai_analysis_json,
                    valuation_currency, neg_min, neg_max, neutral_min, neutral_max,
                    pos_min, pos_max, generated_analysis_pdf_path, created_at, updated_at
             FROM reports
             WHERE family_id = :fid AND family_asset_id = :aid
             ORDER BY report_year DESC, report_quarter DESC, id DESC'
        );
        $stmt->execute([':fid' => $familyId, ':aid' => $rootAssetId]);
        $reportRows = $stmt->fetchAll();

        if ($reportRows === []) {
            return [
                'reports'          => [],
                'latest_valuation' => null,
                'valuation_bands'  => [],
            ];
        }

        $filesByReport = [];
        if (CorporateActionEngine::hasTable($this->pdo, 'report_files')) {
            $rIds = array_map(static fn (array $r): int => (int) $r['id'], $reportRows);
            $ph = implode(',', array_fill(0, count($rIds), '?'));
            $fStmt = $this->pdo->prepare(
                "SELECT id, report_id, original_file_name, mime_type, file_sha256,
                        LENGTH(COALESCE(extracted_markdown_text, '')) AS extracted_chars, created_at
                 FROM report_files
                 WHERE family_id = ? AND report_id IN ({$ph})
                 ORDER BY id ASC"
            );
            $fStmt->execute(array_merge([$familyId], $rIds));
            foreach ($fStmt->fetchAll() as $fr) {
                $rid = (int) $fr['report_id'];
                $fid = (int) $fr['id'];
                $filesByReport[$rid][] = [
                    'id'                 => $fid,
                    'original_file_name' => (string) $fr['original_file_name'],
                    'mime_type'          => (string) ($fr['mime_type'] ?? 'application/octet-stream'),
                    'file_sha256'        => (string) ($fr['file_sha256'] ?? ''),
                    'extracted_chars'    => (int) ($fr['extracted_chars'] ?? 0),
                    'created_at'         => (string) ($fr['created_at'] ?? ''),
                    'download_url'       => '/api/reports/download.php?report_file_id=' . $fid,
                ];
            }
        }

        $reports = [];
        $latestVal = null;
        $valuationBands = [];

        foreach ($reportRows as $row) {
            $rid = (int) $row['id'];
            $year = (int) $row['report_year'];
            $quarter = strtoupper(trim((string) $row['report_quarter']));
            $rawJson = is_string($row['ai_analysis_json']) ? trim($row['ai_analysis_json']) : '';
            $isAnalyzed = ReportIngestionService::isReportRowAnalyzed(['ai_analysis_json' => $rawJson]);

            $decoded = null;
            $isEasyRead = false;
            $easyReadAt = null;
            if ($rawJson !== '') {
                $tmp = json_decode($rawJson, true);
                if (!is_array($tmp)) {
                    $tmp = json_decode(ReportIngestionService::sanitizeRawJsonString($rawJson), true);
                }
                if (is_array($tmp)) {
                    $decoded = $tmp;
                    $erVal = $tmp['_meta']['easyread_rewritten_at'] ?? null;
                    if (is_string($erVal) && trim($erVal) !== '') {
                        $isEasyRead = true;
                        $easyReadAt = trim($erVal);
                    }
                }
            }

            $valCcy = strtoupper(trim((string) ($row['valuation_currency'] ?: $defaultCurrency ?: 'SEK')));
            $negMin = $row['neg_min'] !== null ? DecimalMath::normalize((string) $row['neg_min'], 4) : null;
            $negMax = $row['neg_max'] !== null ? DecimalMath::normalize((string) $row['neg_max'], 4) : null;
            $neuMin = $row['neutral_min'] !== null ? DecimalMath::normalize((string) $row['neutral_min'], 4) : null;
            $neuMax = $row['neutral_max'] !== null ? DecimalMath::normalize((string) $row['neutral_max'], 4) : null;
            $posMin = $row['pos_min'] !== null ? DecimalMath::normalize((string) $row['pos_min'], 4) : null;
            $posMax = $row['pos_max'] !== null ? DecimalMath::normalize((string) $row['pos_max'], 4) : null;

            $hasBands = $isAnalyzed && $negMin !== null && $negMax !== null && $neuMin !== null && $neuMax !== null && $posMin !== null && $posMax !== null
                && DecimalMath::compare($posMax, '0', 4) > 0;

            $overallSignal = null;
            if ($hasBands && $currentPriceNative !== null && DecimalMath::compare($currentPriceNative, '0', 4) > 0) {
                $overallSignal = ReportIngestionService::deriveOverallSignal($currentPriceNative, $negMax, $neuMax);
            }

            $pdfRel = trim((string) ($row['generated_analysis_pdf_path'] ?? ''));
            $hasPdf = false;
            if ($pdfRel !== '' && !str_contains($pdfRel, '..')) {
                $absPdf = Config::storagePath(ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $pdfRel), DIRECTORY_SEPARATOR));
                $hasPdf = is_file($absPdf) && (int) @filesize($absPdf) > 200;
            }

            $entry = [
                'id'                    => $rid,
                'family_asset_id'       => $rootAssetId,
                'year'                  => $year,
                'quarter'               => $quarter,
                'period_label'          => "{$quarter} {$year}",
                'is_analyzed'           => $isAnalyzed,
                'is_easyread'           => $isEasyRead,
                'easyread_rewritten_at' => $easyReadAt,
                'valuation_currency'    => $valCcy,
                'neg_min'               => $negMin,
                'neg_max'               => $negMax,
                'neutral_min'           => $neuMin,
                'neutral_max'           => $neuMax,
                'pos_min'               => $posMin,
                'pos_max'               => $posMax,
                'overall_signal'        => $overallSignal,
                'has_pdf'               => $hasPdf,
                'pdf_url'               => $isAnalyzed ? ('/api/reports/download-pdf.php?report_id=' . $rid) : null,
                'ai_analysis_json'      => $isAnalyzed ? $decoded : null,
                'files'                 => $filesByReport[$rid] ?? [],
                'created_at'            => (string) ($row['created_at'] ?? ''),
                'updated_at'            => (string) ($row['updated_at'] ?? ''),
            ];
            $reports[] = $entry;

            if ($hasBands) {
                $qEndMonth = match ($quarter) {
                    'Q1' => '03-31',
                    'Q2' => '06-30',
                    'Q3' => '09-30',
                    default => '12-31',
                };
                $effectiveDate = substr((string) ($row['updated_at'] ?? $row['created_at'] ?? ''), 0, 10);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveDate)) {
                    $effectiveDate = "{$year}-{$qEndMonth}";
                }

                $bandObj = [
                    'report_id'          => $rid,
                    'year'               => $year,
                    'quarter'            => $quarter,
                    'period_label'       => "{$quarter} {$year}",
                    'effective_date'     => $effectiveDate,
                    'quarter_end_date'   => "{$year}-{$qEndMonth}",
                    'valuation_currency' => $valCcy,
                    'neg_min'            => $negMin,
                    'neg_max'            => $negMax,
                    'neutral_min'        => $neuMin,
                    'neutral_max'        => $neuMax,
                    'pos_min'            => $posMin,
                    'pos_max'            => $posMax,
                    'overall_signal'     => $overallSignal,
                ];
                $valuationBands[] = $bandObj;
                if ($latestVal === null) {
                    $latestVal = $bandObj;
                }
            }
        }

        // Sortera värderingsband kronologiskt för kursgrafen (äldst -> nyast)
        usort($valuationBands, static function (array $a, array $b): int {
            if ($a['year'] !== $b['year']) {
                return $a['year'] <=> $b['year'];
            }
            return strcmp((string) $a['quarter'], (string) $b['quarter']);
        });

        return [
            'reports'          => $reports,
            'latest_valuation' => $latestVal,
            'valuation_bands'  => $valuationBands,
        ];
    }

    /**
     * @return array{
     *   price_history: list<array<string, mixed>>,
     *   ma50_series: list<array{date: string, value: float}>,
     *   ma200_series: list<array{date: string, value: float}>,
     *   indicators: array<string, mixed>
     * }
     */
    private function loadPriceHistoryAndIndicators(?int $globalAssetId): array
    {
        $emptyIndicators = [
            'change_1d_pct'  => null,
            'change_1v_pct'  => null,
            'change_1m_pct'  => null,
            'change_ytd_pct' => null,
            'rsi_14'         => null,
            'range_52w'      => null,
        ];
        if ($globalAssetId === null || $globalAssetId <= 0) {
            return [
                'price_history' => [],
                'ma50_series'   => [],
                'ma200_series'  => [],
                'indicators'    => $emptyIndicators,
            ];
        }

        $hasRsi = CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'rsi_14');
        $has1v = CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'change_1v_pct');
        $has1m = CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'change_1m_pct');

        $cols = 'price_date, close_price, currency, source';
        if ($hasRsi) {
            $cols .= ', rsi_14';
        }
        if ($has1v) {
            $cols .= ', change_1v_pct';
        }
        if ($has1m) {
            $cols .= ', change_1m_pct';
        }

        $stmt = $this->pdo->prepare(
            "SELECT {$cols}
             FROM daily_prices
             WHERE global_asset_id = :gid AND (close_price + 0) > 0
             ORDER BY price_date ASC"
        );
        $stmt->execute([':gid' => $globalAssetId]);
        $allRows = $stmt->fetchAll();

        if ($allRows === []) {
            return [
                'price_history' => [],
                'ma50_series'   => [],
                'ma200_series'  => [],
                'indicators'    => $emptyIndicators,
            ];
        }

        $ma50Full = $this->computeSmaSeries($allRows, 50);
        $ma200Full = $this->computeSmaSeries($allRows, 200);

        $slice = array_slice($allRows, -400);
        $minDisplayDate = (string) $slice[0]['price_date'];

        $priceHistory = [];
        foreach ($slice as $p) {
            $priceHistory[] = [
                'date'          => (string) $p['price_date'],
                'close_price'   => DecimalMath::normalize((string) $p['close_price'], 2),
                'currency'      => (string) $p['currency'],
                'source'        => (string) $p['source'],
                'rsi_14'        => ($hasRsi && $p['rsi_14'] !== null) ? DecimalMath::normalize((string) $p['rsi_14'], 2) : null,
                'change_1v_pct' => ($has1v && $p['change_1v_pct'] !== null) ? DecimalMath::normalize((string) $p['change_1v_pct'], 2) : null,
                'change_1m_pct' => ($has1m && $p['change_1m_pct'] !== null) ? DecimalMath::normalize((string) $p['change_1m_pct'], 2) : null,
            ];
        }

        $ma50Series = array_values(array_filter($ma50Full, static fn (array $pt): bool => $pt['date'] >= $minDisplayDate));
        $ma200Series = array_values(array_filter($ma200Full, static fn (array $pt): bool => $pt['date'] >= $minDisplayDate));

        $lastIdx = count($allRows) - 1;
        $latest = $allRows[$lastIdx];
        $latestDate = (string) $latest['price_date'];
        $latestClose = DecimalMath::normalize((string) $latest['close_price'], 6);

        // 1D
        $chg1d = null;
        if ($lastIdx >= 1) {
            $prevClose = DecimalMath::normalize((string) $allRows[$lastIdx - 1]['close_price'], 6);
            if (DecimalMath::compare($prevClose, '0', 6) > 0) {
                $chg1d = DecimalMath::percent(DecimalMath::sub($latestClose, $prevClose, 6), $prevClose, 2);
            }
        }

        // 1V & 1M (lagrad kolumn med on-the-fly fallback i DecimalMath)
        $chg1v = ($has1v && $latest['change_1v_pct'] !== null)
            ? DecimalMath::normalize((string) $latest['change_1v_pct'], 2)
            : $this->computeLookbackPct($allRows, $lastIdx, 7);
        $chg1m = ($has1m && $latest['change_1m_pct'] !== null)
            ? DecimalMath::normalize((string) $latest['change_1m_pct'], 2)
            : $this->computeLookbackPct($allRows, $lastIdx, 30);

        // YTD (senaste kursdag föregående år, annars första kursdag innevarande år)
        $chgYtd = null;
        $curYear = substr($latestDate, 0, 4);
        $prevYearLastClose = null;
        $thisYearFirstClose = null;
        foreach ($allRows as $r) {
            $dt = (string) $r['price_date'];
            $yr = substr($dt, 0, 4);
            $cp = DecimalMath::normalize((string) $r['close_price'], 6);
            if ($yr < $curYear) {
                $prevYearLastClose = $cp;
            } elseif ($yr === $curYear && $thisYearFirstClose === null) {
                $thisYearFirstClose = $cp;
            }
        }
        $ytdRef = $prevYearLastClose ?? $thisYearFirstClose;
        if ($ytdRef !== null && DecimalMath::compare($ytdRef, '0', 6) > 0 && count($allRows) >= 2) {
            $chgYtd = DecimalMath::percent(DecimalMath::sub($latestClose, $ytdRef, 6), $ytdRef, 2);
        }

        // RSI(14)
        $rsi14 = ($hasRsi && $latest['rsi_14'] !== null)
            ? DecimalMath::normalize((string) $latest['rsi_14'], 2)
            : null;

        // 52V-spann (senaste 365 kalenderdagar)
        $range52w = null;
        try {
            $cutoff = (new DateTimeImmutable($latestDate))->modify('-365 days')->format('Y-m-d');
            $low = null;
            $high = null;
            $cnt52 = 0;
            foreach ($allRows as $r) {
                if ((string) $r['price_date'] < $cutoff) {
                    continue;
                }
                $cp = DecimalMath::normalize((string) $r['close_price'], 6);
                if (DecimalMath::compare($cp, '0', 6) <= 0) {
                    continue;
                }
                $cnt52++;
                if ($low === null || DecimalMath::compare($cp, $low, 6) < 0) {
                    $low = $cp;
                }
                if ($high === null || DecimalMath::compare($cp, $high, 6) > 0) {
                    $high = $cp;
                }
            }
            if ($cnt52 >= 2 && $low !== null && $high !== null) {
                $span = DecimalMath::sub($high, $low, 6);
                $posPct = DecimalMath::compare($span, '0', 6) > 0
                    ? (DecimalMath::percent(DecimalMath::sub($latestClose, $low, 6), $span, 1) ?? '50.0')
                    : '50.0';
                if (DecimalMath::compare($posPct, '0', 1) < 0) {
                    $posPct = '0.0';
                } elseif (DecimalMath::compare($posPct, '100', 1) > 0) {
                    $posPct = '100.0';
                }
                $range52w = [
                    'low'          => DecimalMath::round($low, 2),
                    'high'         => DecimalMath::round($high, 2),
                    'position_pct' => $posPct,
                ];
            }
        } catch (\Throwable) {
            $range52w = null;
        }

        return [
            'price_history' => $priceHistory,
            'ma50_series'   => $ma50Series,
            'ma200_series'  => $ma200Series,
            'indicators'    => [
                'change_1d_pct'  => $chg1d,
                'change_1v_pct'  => $chg1v,
                'change_1m_pct'  => $chg1m,
                'change_ytd_pct' => $chgYtd,
                'rsi_14'         => $rsi14,
                'range_52w'      => $range52w,
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{date: string, value: float}>
     */
    private function computeSmaSeries(array $rows, int $period): array
    {
        $n = count($rows);
        if ($n < $period) {
            return [];
        }
        $closes = array_map(static fn (array $r): string => DecimalMath::normalize((string) $r['close_price'], 6), $rows);
        $sum = '0.000000';
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $sum = DecimalMath::add($sum, $closes[$i], 6);
            if ($i >= $period) {
                $sum = DecimalMath::sub($sum, $closes[$i - $period], 6);
            }
            if ($i >= $period - 1) {
                $avg = DecimalMath::div($sum, (string) $period, 2);
                $out[] = [
                    'date'  => (string) $rows[$i]['price_date'],
                    'value' => (float) $avg,
                ];
            }
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function computeLookbackPct(array $rows, int $currentIndex, int $daysBack): ?string
    {
        if ($currentIndex <= 0) {
            return null;
        }
        try {
            $targetDate = (new DateTimeImmutable((string) $rows[$currentIndex]['price_date']))
                ->modify("-{$daysBack} days")
                ->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
        $ref = null;
        for ($j = $currentIndex - 1; $j >= 0; $j--) {
            if ((string) $rows[$j]['price_date'] <= $targetDate) {
                $ref = DecimalMath::normalize((string) $rows[$j]['close_price'], 6);
                break;
            }
        }
        if ($ref === null || DecimalMath::compare($ref, '0', 6) <= 0) {
            return null;
        }
        $curr = DecimalMath::normalize((string) $rows[$currentIndex]['close_price'], 6);
        return DecimalMath::percent(DecimalMath::sub($curr, $ref, 6), $ref, 2);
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
        $hasSp = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'search_profile_json');
        $hasSpu = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'search_profile_updated_at');

        $cols = 'fa.id, fa.global_asset_id, fa.parent_asset_id, fa.isin, fa.ticker, fa.name, fa.asset_type, fa.currency, fa.is_active';
        $cols .= $hasStatus ? ', fa.status' : ', NULL AS status';
        $cols .= $hasUnder ? ', fa.underlying_asset_id' : ', NULL AS underlying_asset_id';
        $cols .= $hasDir ? ', fa.exposure_direction' : ', NULL AS exposure_direction';
        $cols .= $hasSector ? ', fa.sector_id' : ', NULL AS sector_id';
        $cols .= $hasSectorsTable ? ", COALESCE(s.name, 'Övrigt') AS sector_name" : ", 'Övrigt' AS sector_name";
        $cols .= $hasMic ? ', fa.market_mic' : ', NULL AS market_mic';
        $cols .= $hasCountry ? ', fa.country' : ', NULL AS country';
        $cols .= $hasPriceSym ? ', fa.price_symbol' : ', NULL AS price_symbol';
        $cols .= $hasSp ? ', fa.search_profile_json' : ', NULL AS search_profile_json';
        $cols .= $hasSpu ? ', fa.search_profile_updated_at' : ', NULL AS search_profile_updated_at';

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
                    'id'         => $aid,
                    'isin'       => $asset['isin'] !== null ? (string) $asset['isin'] : null,
                    'name'       => (string) $asset['name'],
                    'asset_type' => (string) $asset['asset_type'],
                ];
            }
        }
        return $children;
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
        $status = strtoupper((string) ($asset['status'] ?? 'ACTIVE'));
        // DELISTED_FROZEN: tvinga alltid 0.00 SEK (aldrig kostnadsbas-fallback)
        if ($status === 'DELISTED_FROZEN') {
            return [
                'market_value_sek' => '0.00',
                'price_native'     => null,
                'price_sek'        => null,
                'price_date'       => null,
                'price_source'     => 'DELISTED_FROZEN',
            ];
        }

        $globalId = $asset['global_asset_id'] !== null ? (int) $asset['global_asset_id'] : null;
        $assetCcy = strtoupper((string) ($asset['currency'] ?? 'SEK'));
        $isActive = $status !== 'INDIRECT_HOLDING' && DecimalMath::compare($qty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0;

        $dailyPrice = ($globalId !== null && isset($latestPrices[$globalId]) && DecimalMath::compare((string) $latestPrices[$globalId]['close_price'], '0', 6) > 0)
            ? $latestPrices[$globalId]
            : null;
        $snapDate = is_array($snapRow) ? (string) ($snapRow['snapshot_date'] ?? '') : '';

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
    private function loadInvestmentAccounts(int $familyId, ?int $userId = null): array
    {
        $visibility = new AccountVisibilityService($this->pdo);
        $visibleIds = $visibility->getVisibleAccountIds($familyId, $userId, 'include', false);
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
            "SELECT a.id, a.account_category, a.display_name, a.account_number_masked{$ownerSelect}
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
}
