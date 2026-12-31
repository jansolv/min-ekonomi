<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Investments;

use DateInterval;
use DateTimeImmutable;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use PDO;
use Throwable;

/**
 * Deterministisk historisk backfill-motor för investment_performance_snapshots (0 AI, 100 % DecimalMath/bcmath).
 *
 * Återskapar dagliga snapshots per konto samt familjetotal (account_id IS NULL, exkl. PENSION)
 * utifrån investment_transactions, daily_prices och fx_rates med helgsäkra framåt-pekare
 * och kassaflödesjusterat dagligt TWR-index (inga falska spikar vid insättningar/uttag).
 */
final class SnapshotBackfillService
{
    public const VALID_RANGES = ['3M', '1Y', '3Y', '5Y'];
    public const MAX_BACKFILL_DAYS = 1850; // ~5 år

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Normaliserar intervallparameter till '3M', '1Y' eller '3Y'.
     */
    public static function normalizeRange(?string $range): string
    {
        $r = strtoupper(trim((string) ($range ?? '1Y')));
        return match ($r) {
            '3M', '3MO', '90D'       => '3M',
            '3Y', '3YR', '3Å', '3ÅR' => '3Y',
            '5Y', '5YR', '5Å', '5ÅR' => '5Y',
            default                  => '1Y',
        };
    }

    /**
     * Återskapar dagliga poster i investment_performance_snapshots för angiven familj.
     *
     * @return array<string, mixed>
     */
    public function backfillForFamily(
        int $familyId,
        ?string $fromDate = null,
        ?string $toDate = null,
        string $range = '1Y'
    ): array {
        $normRange = self::normalizeRange($range);
        $endDate = ($toDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($toDate)) === 1)
            ? trim($toDate)
            : date('Y-m-d');

        $accounts = $this->loadAccounts($familyId);
        $accountCategories = [];
        foreach ($accounts as $aid => $acc) {
            $accountCategories[$aid] = (string) $acc['account_category'];
        }

        $assets = $this->loadFamilyAssets($familyId);
        $rootMap = [];
        foreach ($assets as $aid => $asset) {
            $rootMap[$aid] = $this->resolveRootAssetId($aid, $assets);
        }

        $transactions = $this->loadTransactions($familyId, $endDate);
        if ($accounts === [] || $transactions === []) {
            return [
                'family_id'           => $familyId,
                'range'               => $normRange,
                'from_date'           => $fromDate,
                'to_date'             => $endDate,
                'days_processed'      => 0,
                'snapshots_inserted'  => 0,
                'snapshots_updated'   => 0,
                'duplicates_removed'  => 0,
                'accounts_count'      => count($accounts),
                'transactions_count'  => count($transactions),
                'final_twr_index'     => '100.000000',
            ];
        }

        $firstTxDate = (string) $transactions[0]['transaction_date'];
        $startDate = $this->resolveStartDate($fromDate, $endDate, $firstTxDate, $normRange);
        if ($startDate > $endDate) {
            $startDate = $endDate;
        }

        // Ladda all relevant marknads- och FX-historik i minnet (0 N+1-frågor i dagloopen)
        $globalIds = [];
        foreach ($assets as $asset) {
            if ($asset['global_asset_id'] !== null) {
                $gid = (int) $asset['global_asset_id'];
                if ($gid > 0) {
                    $globalIds[$gid] = $gid;
                }
            }
        }
        $pricesByGlobal = $this->loadDailyPrices(array_values($globalIds), $endDate);
        $fxByCurrency = $this->loadFxRates($endDate);
        $posSnapsByAccRoot = $this->loadPositionSnapshots($familyId, $rootMap, $endDate);

        // Pre-scanna transaktioner för sömlösa kursankare & bakåtjusterad split-detektion (0 extra SQL-frågor)
        $tradeAnchorsByKey = $this->buildTradePriceAnchors($transactions, $assets, $rootMap);
        $preSplitEventsByGlobal = $this->detectBackwardAdjustedSplits($transactions, $assets, $rootMap, $pricesByGlobal);
        $this->enrichSwapAnchors(
            $tradeAnchorsByKey,
            $transactions,
            $assets,
            $rootMap,
            $pricesByGlobal,
            $fxByCurrency,
            $preSplitEventsByGlobal
        );

        // Förgruppera transaktioner per (konto, datum) samt bygg 8-dec transaktionsprispunkter för ±45d in-kind fallback
        $sameDayTxsByAccDate = [];
        $tradePointsByRoot = [];
        foreach ($transactions as $preTx) {
            $preAid = (int) $preTx['account_id'];
            $preDate = (string) ($preTx['transaction_date'] ?? '');
            $sameDayTxsByAccDate[$preAid . '|' . $preDate][] = $preTx;

            $preCode = strtoupper(trim((string) ($preTx['canonical_behavior_code'] ?? '')));
            if (!in_array($preCode, ['BUY', 'TRADE_BUY', 'SELL', 'TRADE_SELL'], true)) {
                continue;
            }
            $preRawAssetId = $preTx['family_asset_id'] !== null ? (int) $preTx['family_asset_id'] : null;
            if ($preRawAssetId === null || $preRawAssetId <= 0) {
                continue;
            }
            $preRootId = $rootMap[$preRawAssetId] ?? $preRawAssetId;
            $preMeta = $assets[$preRawAssetId] ?? null;
            $preIsChild = ($preRawAssetId !== $preRootId);
            $preIsSub = (strtoupper((string) ($preMeta['asset_type'] ?? '')) === 'CORPORATE_ACTION_SUB')
                || ($preIsChild && (
                    CorporateActionEngine::isCorporateActionSubName((string) ($preMeta['name'] ?? ''))
                    || CorporateActionEngine::isCorporateActionSubName((string) ($preTx['broker_type_raw'] ?? ''))
                    || CorporateActionEngine::isCorporateActionSubIsin((string) ($preMeta['isin'] ?? ''))
                ));
            if ($preIsSub) {
                continue;
            }
            $preAbsQty = DecimalMath::abs(DecimalMath::normalize((string) ($preTx['quantity'] ?? '0'), 6), 6);
            $preAbsAmt = DecimalMath::abs(DecimalMath::normalize((string) ($preTx['amount_sek'] ?? '0'), 2), 2);
            if (DecimalMath::compare($preAbsQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0 && DecimalMath::compare($preAbsAmt, '0', 2) > 0) {
                $tradePointsByRoot[$preRootId][] = [
                    'date'     => $preDate,
                    'unit_sek' => DecimalMath::div($preAbsAmt, $preAbsQty, 8),
                ];
            }
        }
        $inKindContext = [
            'same_day_txs'  => $sameDayTxsByAccDate,
            'trade_points'  => $tradePointsByRoot,
            'prices'        => $pricesByGlobal,
            'fx'            => $fxByCurrency,
            'pre_splits'    => $preSplitEventsByGlobal,
        ];

        // Framåt-pekare för O(N+D) helgsäker uppslagning
        $priceIdx = [];
        $priceCur = [];
        $fxIdx = [];
        $fxCur = [];
        $snapIdx = [];
        $snapCur = [];

        // Rekonstruera exakt kronologiskt tillstånd (samma regler som CorporateActionEngine)
        $accountSummaries = [];
        foreach ($accounts as $aid => $_) {
            $accountSummaries[$aid] = [
                'cash_balance_sek' => '0.00',
                'net_deposits_sek' => '0.00',
                'realized_pnl_sek' => '0.00',
                'dividends_sek'    => '0.00',
                'fees_sek'         => '0.00',
                'taxes_sek'        => '0.00',
            ];
        }

        /** @var array<string, array<string, string|int>> $accAssetState */
        $accAssetState = [];
        /** @var array<string, array<int, string>> $subQtyByKey */
        $subQtyByKey = [];
        /** @var array<string, array<int, string>> $subCostByKey */
        $subCostByKey = [];
        /** @var array<string, string> $exercisedSubCostPool */
        $exercisedSubCostPool = [];
        /** @var array<string, list<array{from_root_id: int, cost_sek: string}>> $pendingSwapCostByAccDate */
        $pendingSwapCostByAccDate = [];
        /** @var array<string, string> $lastTxFxByCurrency */
        $lastTxFxByCurrency = [];

        // Gruppera transaktioner efter datum för snabb uppspelning
        $txByDate = [];
        $txBeforeStart = [];
        foreach ($transactions as $tx) {
            $txDt = (string) $tx['transaction_date'];
            if ($txDt < $startDate) {
                $txBeforeStart[] = $tx;
            } else {
                $txByDate[$txDt][] = $tx;
            }
        }

        // Spela upp allt före $startDate så ingående saldo, antal och anskaffningsvärde stämmer exakt på dag 0
        foreach ($txBeforeStart as $tx) {
            $dummyExtCf = [];
            $dummyIntCf = [];
            $dummySecTransfers = [];
            $this->applyTransaction(
                $tx,
                $assets,
                $rootMap,
                $accountSummaries,
                $accAssetState,
                $subQtyByKey,
                $subCostByKey,
                $exercisedSubCostPool,
                $pendingSwapCostByAccDate,
                $dummyExtCf,
                $dummyIntCf,
                $dummySecTransfers,
                $lastTxFxByCurrency,
                $inKindContext
            );
        }

        // TWR-spårning per konto och för familjetotalen (exkl. PENSION)
        $twrState = [];
        foreach ($accounts as $aid => $_) {
            $twrState[(string) $aid] = [
                'has_prev'  => false,
                'prev_mv'   => '0.00',
                'prev_cash' => '0.00',
                'twr'       => '100.000000',
            ];
        }
        $twrState['ALL'] = [
            'has_prev'  => false,
            'prev_mv'   => '0.00',
            'prev_cash' => '0.00',
            'twr'       => '100.000000',
        ];

        $rowsToPersist = [];
        $daysProcessed = 0;

        $cursor = new DateTimeImmutable($startDate);
        $endObj = new DateTimeImmutable($endDate);
        $oneDay = new DateInterval('P1D');

        while ($cursor <= $endObj) {
            $date = $cursor->format('Y-m-d');
            $daysProcessed++;

            $dayExtCfByAcc = [];
            $dayIntCfByAcc = [];
            $daySecTransfersByAcc = [];

            if (isset($txByDate[$date])) {
                foreach ($txByDate[$date] as $tx) {
                    $this->applyTransaction(
                        $tx,
                        $assets,
                        $rootMap,
                        $accountSummaries,
                        $accAssetState,
                        $subQtyByKey,
                        $subCostByKey,
                        $exercisedSubCostPool,
                        $pendingSwapCostByAccDate,
                        $dayExtCfByAcc,
                        $dayIntCfByAcc,
                        $daySecTransfersByAcc,
                        $lastTxFxByCurrency,
                        $inKindContext
                    );
                }
            }

            // Advance helgsäkra framåt-pekare för datum $date
            $this->advanceMarketCursors($date, $pricesByGlobal, $priceIdx, $priceCur);
            $this->advanceFxCursors($date, $fxByCurrency, $fxIdx, $fxCur);
            $this->advanceSnapshotCursors($date, $posSnapsByAccRoot, $snapIdx, $snapCur);

            // Värdera eventuella värdepappersflyttar utan kassaben till dagens effektiva marknadsvärde (CF_t)
            foreach ($daySecTransfersByAcc as $tfAid => $events) {
                foreach ($events as $ev) {
                    $evRid = (int) $ev['root_asset_id'];
                    $evAsset = $assets[$evRid] ?? null;
                    $evStatus = strtoupper((string) ($evAsset['status'] ?? 'ACTIVE'));
                    if ($evStatus === 'DELISTED_FROZEN' || $evStatus === 'INDIRECT_HOLDING') {
                        continue;
                    }
                    $evStateKey = $tfAid . ':' . $evRid;
                    $evSt = $accAssetState[$evStateKey] ?? [];
                    $qtyDelta = (string) $ev['qty_delta'];
                    // Prioritet 1: manuellt anskaffningsvärde, Prioritet 2: förberäknat AUTO in-kind värde
                    if (array_key_exists('manual_cost_basis_sek', $ev) && $ev['manual_cost_basis_sek'] !== null) {
                        $evValue = (string) $ev['manual_cost_basis_sek'];
                    } elseif (!empty($ev['is_in_kind_deposit']) && isset($ev['in_kind_value_sek']) && $ev['in_kind_value_sek'] !== null && DecimalMath::compare((string) $ev['in_kind_value_sek'], '0', 2) > 0) {
                        $evValue = (string) $ev['in_kind_value_sek'];
                    } else {
                        $unitSek = $this->resolveEffectiveUnitPriceSek(
                            $evAsset,
                            $evStateKey,
                            $evSt,
                            $pricesByGlobal,
                            $priceCur,
                            $fxByCurrency,
                            $fxCur,
                            $snapCur,
                            $lastTxFxByCurrency,
                            (string) ($ev['tx_price_native'] ?? '0.000000'),
                            (string) ($ev['tx_fx_rate'] ?? '1.000000'),
                            $date,
                            $startDate,
                            $tradeAnchorsByKey[$evStateKey] ?? [],
                            $preSplitEventsByGlobal
                        );
                        $evValue = $unitSek !== null
                            ? DecimalMath::mul($qtyDelta, $unitSek, 2)
                            : (string) ($ev['cost_delta'] ?? '0.00');
                    }
                    if (DecimalMath::compare($evValue, '0', 2) !== 0) {
                        if (!empty($ev['is_internal'])) {
                            $dayIntCfByAcc[$tfAid] = DecimalMath::add($dayIntCfByAcc[$tfAid] ?? '0.00', $evValue, 2);
                        } else {
                            $dayExtCfByAcc[$tfAid] = DecimalMath::add($dayExtCfByAcc[$tfAid] ?? '0.00', $evValue, 2);
                        }
                    }
                }
            }

            // Beräkna marknadsvärde och anskaffningsvärde per konto för datum $date
            $accountMarket = [];
            $accountCost = [];

            foreach ($accAssetState as $stateKey => $st) {
                $aid = (int) $st['account_id'];
                if (!isset($accountSummaries[$aid])) {
                    continue;
                }
                $rid = (int) $st['root_asset_id'];
                $qty = (string) $st['quantity'];
                $cost = DecimalMath::round((string) $st['cost_basis_sek'], 2);

                $accountCost[$aid] = DecimalMath::add($accountCost[$aid] ?? '0.00', $cost, 2);

                if (DecimalMath::compare($qty, CorporateActionEngine::DUST_THRESHOLD, 6) <= 0) {
                    continue;
                }

                $asset = $assets[$rid] ?? null;
                $assetStatus = strtoupper((string) ($asset['status'] ?? 'ACTIVE'));
                if ($assetStatus === 'DELISTED_FROZEN' || $assetStatus === 'INDIRECT_HOLDING') {
                    // DELISTED_FROZEN tvingas alltid till 0.00 SEK; INDIRECT_HOLDING räknas via sitt certifikat
                    continue;
                }

                $unitSek = $this->resolveEffectiveUnitPriceSek(
                    $asset,
                    $stateKey,
                    $st,
                    $pricesByGlobal,
                    $priceCur,
                    $fxByCurrency,
                    $fxCur,
                    $snapCur,
                    $lastTxFxByCurrency,
                    '0.000000',
                    '1.000000',
                    $date,
                    $startDate,
                    $tradeAnchorsByKey[$stateKey] ?? [],
                    $preSplitEventsByGlobal
                );
                $marketVal = $unitSek !== null ? DecimalMath::mul($qty, $unitSek, 2) : $cost;
                $accountMarket[$aid] = DecimalMath::add($accountMarket[$aid] ?? '0.00', $marketVal, 2);
            }

            // Inkludera väntande teckningskapital (Teckning likvid -> leverans) så det inte ger falskt dyk/hopp
            $pendingSubKeys = array_unique(array_merge(array_keys($subCostByKey), array_keys($exercisedSubCostPool)));
            foreach ($pendingSubKeys as $pKey) {
                $parts = explode(':', (string) $pKey, 2);
                if (count($parts) !== 2 || !ctype_digit($parts[0])) {
                    continue;
                }
                $pAid = (int) $parts[0];
                if (!isset($accountSummaries[$pAid])) {
                    continue;
                }
                $pendingVal = DecimalMath::normalize((string) ($exercisedSubCostPool[$pKey] ?? '0.000000'), 2);
                if (!empty($subCostByKey[$pKey]) && is_array($subCostByKey[$pKey])) {
                    foreach ($subCostByKey[$pKey] as $sc) {
                        if (DecimalMath::compare((string) $sc, '0', 6) > 0) {
                            $pendingVal = DecimalMath::add($pendingVal, DecimalMath::round((string) $sc, 2), 2);
                        }
                    }
                }
                if (DecimalMath::compare($pendingVal, '0', 2) > 0) {
                    $accountMarket[$pAid] = DecimalMath::add($accountMarket[$pAid] ?? '0.00', $pendingVal, 2);
                    $accountCost[$pAid] = DecimalMath::add($accountCost[$pAid] ?? '0.00', $pendingVal, 2);
                }
            }

            $totalMarket = '0.00';
            $totalCost = '0.00';
            $totalCash = '0.00';
            $totalDeposits = '0.00';
            $totalRealized = '0.00';
            $totalDividends = '0.00';
            $totalFees = '0.00';
            $totalTaxes = '0.00';
            $totalExtCf = '0.00';

            foreach ($accountSummaries as $aid => $sum) {
                $mkt = $accountMarket[$aid] ?? '0.00';
                $cst = $accountCost[$aid] ?? '0.00';
                $cash = (string) $sum['cash_balance_sek'];
                $unrealized = DecimalMath::sub($mkt, $cst, 2);

                // Per konto ingår både externa insättningar/uttag och interna överföringar i kassaflödet
                $accCf = DecimalMath::add($dayExtCfByAcc[$aid] ?? '0.00', $dayIntCfByAcc[$aid] ?? '0.00', 2);
                $accTwr = $this->stepTwr($twrState[(string) $aid], $mkt, $cash, $accCf);

                $rowsToPersist[] = [
                    'account_id'             => $aid,
                    'snapshot_date'          => $date,
                    'total_market_value_sek' => $mkt,
                    'total_cost_basis_sek'   => $cst,
                    'net_deposits_sek'       => (string) $sum['net_deposits_sek'],
                    'realized_pnl_sek'       => (string) $sum['realized_pnl_sek'],
                    'unrealized_pnl_sek'     => $unrealized,
                    'dividends_sek'          => (string) $sum['dividends_sek'],
                    'fees_sek'               => (string) $sum['fees_sek'],
                    'taxes_sek'              => (string) $sum['taxes_sek'],
                    'twr_index'              => $accTwr,
                ];

                // Familjeövergripande snapshot (account_id IS NULL) exkluderar alltid PENSION.
                // Interna överföringar mellan två icke-pensionskonton tar exakt ut varandra (0 kr),
                // medan överföringar mellan ISK och PENSION/externt konto justeras exakt i CF_t.
                if (($accountCategories[$aid] ?? 'INVESTMENT') !== 'PENSION') {
                    $totalMarket = DecimalMath::add($totalMarket, $mkt, 2);
                    $totalCost = DecimalMath::add($totalCost, $cst, 2);
                    $totalCash = DecimalMath::add($totalCash, $cash, 2);
                    $totalDeposits = DecimalMath::add($totalDeposits, (string) $sum['net_deposits_sek'], 2);
                    $totalRealized = DecimalMath::add($totalRealized, (string) $sum['realized_pnl_sek'], 2);
                    $totalDividends = DecimalMath::add($totalDividends, (string) $sum['dividends_sek'], 2);
                    $totalFees = DecimalMath::add($totalFees, (string) $sum['fees_sek'], 2);
                    $totalTaxes = DecimalMath::add($totalTaxes, (string) $sum['taxes_sek'], 2);
                    $totalExtCf = DecimalMath::add($totalExtCf, $accCf, 2);
                }
            }

            $totalUnrealized = DecimalMath::sub($totalMarket, $totalCost, 2);
            $familyTwr = $this->stepTwr($twrState['ALL'], $totalMarket, $totalCash, $totalExtCf);

            $rowsToPersist[] = [
                'account_id'             => null,
                'snapshot_date'          => $date,
                'total_market_value_sek' => $totalMarket,
                'total_cost_basis_sek'   => $totalCost,
                'net_deposits_sek'       => $totalDeposits,
                'realized_pnl_sek'       => $totalRealized,
                'unrealized_pnl_sek'     => $totalUnrealized,
                'dividends_sek'          => $totalDividends,
                'fees_sek'               => $totalFees,
                'taxes_sek'              => $totalTaxes,
                'twr_index'              => $familyTwr,
            ];

            $cursor = $cursor->add($oneDay);
        }

        $stats = $this->persistSnapshotsIdempotently($familyId, $startDate, $endDate, $rowsToPersist);

        return [
            'family_id'           => $familyId,
            'range'               => $normRange,
            'from_date'           => $startDate,
            'to_date'             => $endDate,
            'days_processed'      => $daysProcessed,
            'snapshots_inserted'  => $stats['inserted'],
            'snapshots_updated'   => $stats['updated'],
            'duplicates_removed'  => $stats['duplicates_removed'],
            'accounts_count'      => count($accounts),
            'transactions_count'  => count($transactions),
            'final_twr_index'     => (string) $twrState['ALL']['twr'],
        ];
    }

    /**
     * Kassaflödesjusterad daglig TWR-beräkning (delegerar till CorporateActionEngine::computeChainedTwrStep
     * så att backfill och daglig kurssynk alltid använder exakt samma formel och bevarar twr för avslutade konton).
     *
     * @param array{has_prev: bool, prev_mv: string, prev_cash: string, twr: string} $state
     */
    private function stepTwr(array &$state, string $marketValue, string $cashBalance, string $explicitCf): string
    {
        if (!$state['has_prev']) {
            $state['has_prev'] = true;
            $state['prev_mv'] = $marketValue;
            $state['prev_cash'] = $cashBalance;
            $state['twr'] = '100.000000';
            return '100.000000';
        }

        if (DecimalMath::compare($marketValue, '0', 2) <= 0 && DecimalMath::compare($state['prev_mv'], '0', 2) <= 0) {
            $state['prev_mv'] = $marketValue;
            $state['prev_cash'] = $cashBalance;
            return $state['twr'];
        }

        $state['twr'] = CorporateActionEngine::computeChainedTwrStep(
            $state['twr'],
            $state['prev_mv'],
            $state['prev_cash'],
            $marketValue,
            $cashBalance,
            $explicitCf
        );
        $state['prev_mv'] = $marketValue;
        $state['prev_cash'] = $cashBalance;

        return $state['twr'];
    }

    /**
     * @param array<string, mixed> $tx
     * @param array<int, array<string, mixed>> $assets
     * @param array<int, int> $rootMap
     * @param array<int, array<string, string>> $accountSummaries
     * @param array<string, array<string, string|int>> $accAssetState
     * @param array<string, array<int, string>> $subQtyByKey
     * @param array<string, array<int, string>> $subCostByKey
     * @param array<string, string> $exercisedSubCostPool
     * @param array<string, list<array{from_root_id: int, cost_sek: string}>> $pendingSwapCostByAccDate
     * @param array<int, string> $dayExtCfByAcc
     * @param array<int, string> $dayIntCfByAcc
     * @param array<int, list<array<string, mixed>>> $daySecTransfersByAcc
     * @param array<string, string> $lastTxFxByCurrency
     */
    private function applyTransaction(
        array $tx,
        array $assets,
        array $rootMap,
        array &$accountSummaries,
        array &$accAssetState,
        array &$subQtyByKey,
        array &$subCostByKey,
        array &$exercisedSubCostPool,
        array &$pendingSwapCostByAccDate,
        array &$dayExtCfByAcc,
        array &$dayIntCfByAcc,
        array &$daySecTransfersByAcc = [],
        array &$lastTxFxByCurrency = [],
        array $inKindContext = []
    ): void {
        $accountId = (int) $tx['account_id'];
        if (!isset($accountSummaries[$accountId])) {
            return;
        }

        $rawAssetId = $tx['family_asset_id'] !== null ? (int) $tx['family_asset_id'] : null;
        $rootAssetId = ($rawAssetId !== null && isset($rootMap[$rawAssetId])) ? $rootMap[$rawAssetId] : $rawAssetId;
        $code = strtoupper(trim((string) ($tx['canonical_behavior_code'] ?? '')));
        $rawTypeLower = mb_strtolower(trim((string) ($tx['broker_type_raw'] ?? '')), 'UTF-8');

        if ($code === 'SUBSCRIPTION' && str_contains($rawTypeLower, 'teckning likvid')) {
            $code = 'SUBSCRIPTION_PAYMENT_CASH';
        }

        $qty = DecimalMath::normalize((string) ($tx['quantity'] ?? '0'), 6);
        $amtSek = DecimalMath::normalize((string) ($tx['amount_sek'] ?? '0'), 2);
        $feeSek = DecimalMath::normalize((string) ($tx['fee_sek'] ?? '0'), 2);
        $taxSek = DecimalMath::normalize((string) ($tx['tax_sek'] ?? '0'), 2);
        $priceNative = $tx['price_native'] !== null ? DecimalMath::normalize((string) $tx['price_native'], 6) : '0.000000';
        $fxRate = DecimalMath::normalize((string) ($tx['fx_rate'] ?? '1.000000'), 6);
        if (DecimalMath::compare($fxRate, '0', 6) <= 0) {
            $fxRate = '1.000000';
        }

        $rawAssetMeta = ($rawAssetId !== null && isset($assets[$rawAssetId])) ? $assets[$rawAssetId] : null;
        $rawAssetType = strtoupper((string) ($rawAssetMeta['asset_type'] ?? ''));
        $rawAssetName = (string) ($rawAssetMeta['name'] ?? '');
        $rawAssetIsin = (string) ($rawAssetMeta['isin'] ?? '');
        $isChildAsset = ($rawAssetId !== null && $rootAssetId !== null && $rawAssetId !== $rootAssetId);
        $isSubAsset = ($rawAssetType === 'CORPORATE_ACTION_SUB')
            || ($isChildAsset && (
                CorporateActionEngine::isCorporateActionSubName($rawAssetName)
                || CorporateActionEngine::isCorporateActionSubName((string) ($tx['broker_type_raw'] ?? ''))
                || CorporateActionEngine::isCorporateActionSubIsin($rawAssetIsin)
            ));
        $isWarrantTo = CorporateActionEngine::isWarrantToName($rawAssetName);

        $absQty = DecimalMath::abs($qty, 6);
        $absAmt = DecimalMath::abs($amtSek, 2);
        $absFee = DecimalMath::abs($feeSek, 2);
        $absTax = DecimalMath::abs($taxSek, 2);
        $txCcyUp = strtoupper(trim((string) ($tx['currency'] ?? ($rawAssetMeta['currency'] ?? 'SEK'))));
        $isRealTrade = in_array($code, ['BUY', 'TRADE_BUY', 'SELL', 'TRADE_SELL'], true);

        $key = null;
        if ($rootAssetId !== null && $rootAssetId > 0) {
            $key = $accountId . ':' . $rootAssetId;
            if (!isset($accAssetState[$key])) {
                $accAssetState[$key] = [
                    'account_id'           => $accountId,
                    'root_asset_id'        => $rootAssetId,
                    'quantity'             => '0.000000',
                    'cost_basis_sek'       => '0.000000',
                    'avg_cost_sek'         => '0.000000',
                    'last_tx_price_native' => '0.000000',
                    'last_tx_price_sek'    => '0.000000',
                    'last_tx_fx_rate'      => '1.000000',
                    'realized_pnl_sek'     => '0.00',
                    'dividends_sek'        => '0.00',
                    'fees_sek'             => '0.00',
                    'taxes_sek'            => '0.00',
                ];
            }
            // Uppdatera senaste transaktionskurs & FX enbart på faktiska köp-/säljaffärer
            // (aldrig på utdelningar, skatter, avgifter eller SECURITY_QTY_ADJUST)
            if ($isRealTrade && !$isSubAsset) {
                $unitSekFromTrade = '0.000000';
                if (DecimalMath::compare($absQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0 && DecimalMath::compare($absAmt, '0', 2) > 0) {
                    $unitSekFromTrade = DecimalMath::div($absAmt, $absQty, 6);
                    $accAssetState[$key]['last_tx_price_sek'] = $unitSekFromTrade;
                }
                if (DecimalMath::compare($priceNative, '0', 6) > 0) {
                    $accAssetState[$key]['last_tx_price_native'] = $priceNative;
                }
                $effectiveFx = $fxRate;
                if (
                    $txCcyUp !== ''
                    && $txCcyUp !== 'SEK'
                    && DecimalMath::compare($fxRate, '1.000000', 6) === 0
                    && DecimalMath::compare($unitSekFromTrade, '0', 6) > 0
                    && DecimalMath::compare($priceNative, '0', 6) > 0
                ) {
                    $impliedFx = DecimalMath::div($unitSekFromTrade, $priceNative, 6);
                    $impliedF = (float) $impliedFx;
                    if ($impliedF > 1.5 || ($impliedF > 0.0 && $impliedF < 0.7)) {
                        $effectiveFx = $impliedFx;
                    }
                }
                if ($txCcyUp !== '' && $txCcyUp !== 'SEK' && DecimalMath::compare($effectiveFx, '1.000000', 6) !== 0 && DecimalMath::compare($effectiveFx, '0', 6) > 0) {
                    $lastTxFxByCurrency[$txCcyUp] = $effectiveFx;
                }
                if (DecimalMath::compare($effectiveFx, '0', 6) > 0 && ($txCcyUp === 'SEK' || DecimalMath::compare($effectiveFx, '1.000000', 6) !== 0)) {
                    $accAssetState[$key]['last_tx_fx_rate'] = $effectiveFx;
                }
            }
        }

        $adjustSubQty = static function (array &$bucket, string $k, int $aid, string $delta): void {
            $cur = (string) ($bucket[$k][$aid] ?? '0.000000');
            $next = DecimalMath::add($cur, $delta, 6);
            if (DecimalMath::compare($next, '0', 6) < 0) {
                $next = '0.000000';
            }
            $bucket[$k][$aid] = $next;
        };

        $flushSubCostToMother = static function (array &$st, string $k) use (&$exercisedSubCostPool, &$subCostByKey): void {
            $added = '0.000000';
            $pooled = (string) ($exercisedSubCostPool[$k] ?? '0.000000');
            if (DecimalMath::compare($pooled, '0', 6) > 0) {
                $added = DecimalMath::add($added, $pooled, 6);
                $exercisedSubCostPool[$k] = '0.000000';
            }
            if (!empty($subCostByKey[$k])) {
                foreach (array_keys($subCostByKey[$k]) as $sid) {
                    $sidInt = (int) $sid;
                    $sc = (string) ($subCostByKey[$k][$sidInt] ?? '0.000000');
                    if (DecimalMath::compare($sc, '0', 6) > 0) {
                        $added = DecimalMath::add($added, $sc, 6);
                    }
                    $subCostByKey[$k][$sidInt] = '0.000000';
                }
            }
            if (DecimalMath::compare($added, '0', 6) > 0) {
                $st['cost_basis_sek'] = DecimalMath::add((string) $st['cost_basis_sek'], $added, 6);
                $st['avg_cost_sek'] = DecimalMath::compare((string) $st['quantity'], CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                    ? DecimalMath::div((string) $st['cost_basis_sek'], (string) $st['quantity'], 6)
                    : '0.000000';
            }
        };

        $prevQtyForEv = ($key !== null && isset($accAssetState[$key])) ? (string) $accAssetState[$key]['quantity'] : '0.000000';
        $prevCostForEv = ($key !== null && isset($accAssetState[$key])) ? (string) $accAssetState[$key]['cost_basis_sek'] : '0.000000';

        $txDateForInKind = (string) ($tx['transaction_date'] ?? '');
        $sameDayTxs = $inKindContext['same_day_txs'][$accountId . '|' . $txDateForInKind] ?? [];
        $isInKindDeposit = ($rootAssetId !== null && $key !== null)
            && CorporateActionEngine::isExternalInKindDeposit($tx, $sameDayTxs, $isSubAsset);
        $manualCostBasisSek = (
            array_key_exists('manual_cost_basis_sek', $tx)
            && $tx['manual_cost_basis_sek'] !== null
            && trim((string) $tx['manual_cost_basis_sek']) !== ''
        ) ? DecimalMath::normalize((string) $tx['manual_cost_basis_sek'], 2) : null;
        $inKindValRes = null;
        if ($isInKindDeposit && $rootAssetId !== null) {
            $inKindValRes = CorporateActionEngine::resolveExternalInKindValuation(
                $tx,
                $rootAssetId,
                $assets,
                $inKindContext['prices'] ?? [],
                $inKindContext['fx'] ?? [],
                $inKindContext['trade_points'] ?? [],
                $inKindContext['pre_splits'] ?? []
            );
            if (
                DecimalMath::compare($inKindValRes['unit_sek'], '0', 6) > 0
                && DecimalMath::compare((string) ($accAssetState[$key]['last_tx_price_sek'] ?? '0'), '0', 6) <= 0
            ) {
                $accAssetState[$key]['last_tx_price_sek'] = $inKindValRes['unit_sek'];
            }
        }

        switch ($code) {
            case 'IGNORE_INFO_ROW':
                break;

            case 'SUBSCRIPTION_PAYMENT_CASH':
            case 'COST_ADJUST_ONLY':
                if ($key !== null && DecimalMath::compare($absAmt, '0', 2) > 0) {
                    if ($isSubAsset && $rawAssetId !== null) {
                        $subCostByKey[$key][$rawAssetId] = DecimalMath::add(
                            (string) ($subCostByKey[$key][$rawAssetId] ?? '0.000000'),
                            $absAmt,
                            6
                        );
                    } else {
                        $newCost = DecimalMath::add((string) $accAssetState[$key]['cost_basis_sek'], $absAmt, 6);
                        $curQty = (string) $accAssetState[$key]['quantity'];
                        $accAssetState[$key]['cost_basis_sek'] = $newCost;
                        $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($curQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                            ? DecimalMath::div($newCost, $curQty, 6)
                            : '0.000000';
                    }
                    $accAssetState[$key]['fees_sek'] = DecimalMath::add((string) $accAssetState[$key]['fees_sek'], $absFee, 2);
                }
                $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                $accountSummaries[$accountId]['fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['fees_sek'], $absFee, 2);
                break;

            case 'RIGHTS_ALLOTMENT':
                if ($key !== null && $isSubAsset && $rawAssetId !== null && DecimalMath::compare($qty, '0', 6) > 0) {
                    $adjustSubQty($subQtyByKey, $key, $rawAssetId, $absQty);
                }
                break;

            case 'STOCK_DIVIDEND_IN_KIND':
                if ($key !== null && !$isSubAsset && DecimalMath::compare($absQty, '0', 6) > 0) {
                    $newQty = DecimalMath::add((string) $accAssetState[$key]['quantity'], $absQty, 6);
                    $accAssetState[$key]['quantity'] = $newQty;
                    $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                        ? DecimalMath::div((string) $accAssetState[$key]['cost_basis_sek'], $newQty, 6)
                        : '0.000000';
                }
                break;

            case 'BUY':
            case 'TRADE_BUY':
            case 'SUBSCRIPTION':
            case 'SUBSCRIPTION_DELIVERY_IN':
            case 'RIGHTS_ISSUE':
            case 'RIGHTS_EXERCISE_OUT':
            case 'SECURITY_TRANSFER':
            case 'SECURITY_TRANSFER_IN':
            case 'SECURITY_TRANSFER_OUT':
            case 'SECURITY_CONVERSION':
            case 'SPINOFF':
                if ($key !== null && $isSubAsset && $rawAssetId !== null) {
                    $costAdd = DecimalMath::compare($absAmt, '0', 2) > 0 ? $absAmt : '0.000000';
                    if (DecimalMath::compare($qty, '0', 6) >= 0) {
                        $adjustSubQty($subQtyByKey, $key, $rawAssetId, $absQty);
                        if (DecimalMath::compare($costAdd, '0', 6) > 0) {
                            $subCostByKey[$key][$rawAssetId] = DecimalMath::add(
                                (string) ($subCostByKey[$key][$rawAssetId] ?? '0.000000'),
                                $costAdd,
                                6
                            );
                        }
                    } else {
                        $adjustSubQty($subQtyByKey, $key, $rawAssetId, DecimalMath::negate($absQty, 6));
                        $movedCost = (string) ($subCostByKey[$key][$rawAssetId] ?? '0.000000');
                        if (DecimalMath::compare($movedCost, '0', 6) > 0) {
                            $exercisedSubCostPool[$key] = DecimalMath::add(
                                (string) ($exercisedSubCostPool[$key] ?? '0.000000'),
                                $movedCost,
                                6
                            );
                            $subCostByKey[$key][$rawAssetId] = '0.000000';
                        }
                    }
                    if (!in_array($code, ['SECURITY_TRANSFER', 'SECURITY_TRANSFER_IN', 'SECURITY_TRANSFER_OUT', 'SECURITY_CONVERSION', 'SPINOFF'], true)) {
                        $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                    }
                    $accountSummaries[$accountId]['fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['fees_sek'], $absFee, 2);
                    break;
                }

                if ($isWarrantTo && $isChildAsset) {
                    break;
                }

                if ($key !== null && DecimalMath::compare($absQty, '0', 6) > 0) {
                    if ($isInKindDeposit && $inKindValRes !== null) {
                        $costAdd = DecimalMath::normalize($inKindValRes['value_sek'], 6);
                        $accountSummaries[$accountId]['net_deposits_sek'] = DecimalMath::add($accountSummaries[$accountId]['net_deposits_sek'], $inKindValRes['value_sek'], 2);
                    } else {
                        $costAdd = DecimalMath::compare($absAmt, '0', 2) > 0
                            ? $absAmt
                            : (in_array($code, ['BUY', 'TRADE_BUY'], true)
                                ? DecimalMath::add(
                                    DecimalMath::mul(DecimalMath::mul($absQty, $priceNative, 6), $fxRate, 6),
                                    $absFee,
                                    6
                                )
                                : '0.000000');
                    }

                    if (DecimalMath::compare($qty, '0', 6) >= 0) {
                        $newQty = DecimalMath::add((string) $accAssetState[$key]['quantity'], $absQty, 6);
                        $newCost = DecimalMath::add((string) $accAssetState[$key]['cost_basis_sek'], $costAdd, 6);
                        $accAssetState[$key]['quantity'] = $newQty;
                        $accAssetState[$key]['cost_basis_sek'] = $newCost;
                        $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                            ? DecimalMath::div($newCost, $newQty, 6)
                            : '0.000000';

                        if (in_array($code, ['SUBSCRIPTION', 'SUBSCRIPTION_DELIVERY_IN', 'RIGHTS_ISSUE', 'RIGHTS_EXERCISE_OUT', 'SECURITY_CONVERSION', 'SECURITY_TRANSFER', 'SECURITY_TRANSFER_IN'], true)) {
                            $flushSubCostToMother($accAssetState[$key], $key);
                        }
                    } else {
                        $curQty = (string) $accAssetState[$key]['quantity'];
                        if (DecimalMath::compare($curQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0) {
                            $ratio = DecimalMath::div(
                                DecimalMath::compare($absQty, $curQty, 6) > 0 ? $curQty : $absQty,
                                $curQty,
                                6
                            );
                            $costRemoved = DecimalMath::mul((string) $accAssetState[$key]['cost_basis_sek'], $ratio, 6);
                            $newQty = DecimalMath::sub($curQty, $absQty, 6);
                            if (DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) <= 0) {
                                $newQty = '0.000000';
                                $newCost = '0.000000';
                            } else {
                                $newCost = DecimalMath::sub((string) $accAssetState[$key]['cost_basis_sek'], $costRemoved, 6);
                            }
                        } else {
                            $newQty = '0.000000';
                            $newCost = '0.000000';
                        }
                        $accAssetState[$key]['quantity'] = $newQty;
                        $accAssetState[$key]['cost_basis_sek'] = $newCost;
                        $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                            ? DecimalMath::div($newCost, $newQty, 6)
                            : '0.000000';
                    }
                    $accAssetState[$key]['fees_sek'] = DecimalMath::add((string) $accAssetState[$key]['fees_sek'], $absFee, 2);
                } elseif ($key !== null && in_array($code, ['SUBSCRIPTION', 'RIGHTS_ISSUE'], true) && DecimalMath::compare($absAmt, '0', 2) > 0) {
                    $newCost = DecimalMath::add((string) $accAssetState[$key]['cost_basis_sek'], $absAmt, 6);
                    $curQty = (string) $accAssetState[$key]['quantity'];
                    $accAssetState[$key]['cost_basis_sek'] = $newCost;
                    $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($curQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                        ? DecimalMath::div($newCost, $curQty, 6)
                        : '0.000000';
                    $accAssetState[$key]['fees_sek'] = DecimalMath::add((string) $accAssetState[$key]['fees_sek'], $absFee, 2);
                }
                if (!in_array($code, ['SECURITY_TRANSFER', 'SECURITY_TRANSFER_IN', 'SECURITY_TRANSFER_OUT', 'SECURITY_CONVERSION', 'SPINOFF'], true)) {
                    $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                }
                $accountSummaries[$accountId]['fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['fees_sek'], $absFee, 2);
                break;

            case 'SELL':
            case 'TRADE_SELL':
            case 'REDEMPTION':
            case 'REDEMPTION_EXPIRATION':
            case 'FUND_SWITCH':
                if ($key !== null && $isSubAsset && $rawAssetId !== null) {
                    $curSubQty = (string) ($subQtyByKey[$key][$rawAssetId] ?? '0.000000');
                    $curSubCost = (string) ($subCostByKey[$key][$rawAssetId] ?? '0.000000');
                    $costRemoved = '0.000000';
                    if (DecimalMath::compare($curSubCost, '0', 6) > 0) {
                        if (DecimalMath::compare($curSubQty, '0', 6) > 0 && DecimalMath::compare($absQty, $curSubQty, 6) < 0) {
                            $costRemoved = DecimalMath::mul(DecimalMath::div($curSubCost, $curSubQty, 6), $absQty, 6);
                        } else {
                            $costRemoved = $curSubCost;
                        }
                        if (DecimalMath::compare($costRemoved, $curSubCost, 6) > 0) {
                            $costRemoved = $curSubCost;
                        }
                        $nextSubCost = DecimalMath::sub($curSubCost, $costRemoved, 6);
                        $subCostByKey[$key][$rawAssetId] = DecimalMath::compare($nextSubCost, '0', 6) > 0 ? $nextSubCost : '0.000000';
                    }
                    $adjustSubQty($subQtyByKey, $key, $rawAssetId, DecimalMath::negate($absQty, 6));
                    $proceeds = DecimalMath::compare($amtSek, '0', 2) > 0 ? $amtSek : '0.00';
                    $txRealized = DecimalMath::sub($proceeds, $costRemoved, 2);
                    $accAssetState[$key]['realized_pnl_sek'] = DecimalMath::add((string) $accAssetState[$key]['realized_pnl_sek'], $txRealized, 2);
                    $accAssetState[$key]['fees_sek'] = DecimalMath::add((string) $accAssetState[$key]['fees_sek'], $absFee, 2);
                    $accountSummaries[$accountId]['realized_pnl_sek'] = DecimalMath::add($accountSummaries[$accountId]['realized_pnl_sek'], $txRealized, 2);
                    $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                    $accountSummaries[$accountId]['fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['fees_sek'], $absFee, 2);
                    break;
                }

                if ($key !== null && DecimalMath::compare($absQty, '0', 6) > 0) {
                    $curQty = (string) $accAssetState[$key]['quantity'];
                    $curCost = (string) $accAssetState[$key]['cost_basis_sek'];

                    if (DecimalMath::compare($qty, '0', 6) > 0 && $code === 'FUND_SWITCH') {
                        $newQty = DecimalMath::add($curQty, $absQty, 6);
                        $newCost = DecimalMath::add($curCost, $absAmt, 6);
                        $accAssetState[$key]['quantity'] = $newQty;
                        $accAssetState[$key]['cost_basis_sek'] = $newCost;
                        $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                            ? DecimalMath::div($newCost, $newQty, 6)
                            : '0.000000';
                    } else {
                        if (DecimalMath::compare($curQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0) {
                            $soldQty = DecimalMath::compare($absQty, $curQty, 6) > 0 ? $curQty : $absQty;
                            $avgCost = (string) $accAssetState[$key]['avg_cost_sek'];
                            $costRemoved = DecimalMath::compare($soldQty, $curQty, 6) === 0
                                ? $curCost
                                : DecimalMath::mul($avgCost, $soldQty, 6);
                            if (DecimalMath::compare($costRemoved, $curCost, 6) > 0) {
                                $costRemoved = $curCost;
                            }

                            $txRealized = DecimalMath::sub($absAmt, $costRemoved, 2);
                            $newQty = DecimalMath::sub($curQty, $soldQty, 6);
                            $newCost = DecimalMath::sub($curCost, $costRemoved, 6);
                            if (DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) <= 0) {
                                $newQty = '0.000000';
                                $newCost = '0.000000';
                            }

                            $accAssetState[$key]['quantity'] = $newQty;
                            $accAssetState[$key]['cost_basis_sek'] = $newCost;
                            $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                                ? DecimalMath::div($newCost, $newQty, 6)
                                : '0.000000';
                            $accAssetState[$key]['realized_pnl_sek'] = DecimalMath::add((string) $accAssetState[$key]['realized_pnl_sek'], $txRealized, 2);
                            $accountSummaries[$accountId]['realized_pnl_sek'] = DecimalMath::add($accountSummaries[$accountId]['realized_pnl_sek'], $txRealized, 2);
                        }
                        $accAssetState[$key]['fees_sek'] = DecimalMath::add((string) $accAssetState[$key]['fees_sek'], $absFee, 2);
                    }
                }
                $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                $accountSummaries[$accountId]['fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['fees_sek'], $absFee, 2);
                break;

            case 'SECURITY_QTY_ADJUST':
                $txDateStr = (string) ($tx['transaction_date'] ?? '');
                $swapPoolKey = $accountId . '|' . $txDateStr;

                if ($key !== null && $isSubAsset && $rawAssetId !== null) {
                    if (DecimalMath::compare($qty, '0', 6) >= 0) {
                        $adjustSubQty($subQtyByKey, $key, $rawAssetId, $absQty);
                    } else {
                        $adjustSubQty($subQtyByKey, $key, $rawAssetId, DecimalMath::negate($absQty, 6));
                        $movedCost = (string) ($subCostByKey[$key][$rawAssetId] ?? '0.000000');
                        if (DecimalMath::compare($movedCost, '0', 6) > 0) {
                            $exercisedSubCostPool[$key] = DecimalMath::add(
                                (string) ($exercisedSubCostPool[$key] ?? '0.000000'),
                                $movedCost,
                                6
                            );
                            $subCostByKey[$key][$rawAssetId] = '0.000000';
                        }
                    }
                    break;
                }

                if ($key !== null && DecimalMath::compare($absQty, '0', 6) > 0) {
                    $curQty = (string) $accAssetState[$key]['quantity'];
                    $curCost = (string) $accAssetState[$key]['cost_basis_sek'];

                    if (DecimalMath::compare($qty, '0', 6) < 0) {
                        $costRemoved = '0.000000';
                        if (DecimalMath::compare($curQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0) {
                            $removedQty = DecimalMath::compare($absQty, $curQty, 6) > 0 ? $curQty : $absQty;
                            $costRemoved = DecimalMath::compare($removedQty, $curQty, 6) === 0
                                ? $curCost
                                : DecimalMath::mul($curCost, DecimalMath::div($removedQty, $curQty, 6), 6);
                            if (DecimalMath::compare($costRemoved, $curCost, 6) > 0) {
                                $costRemoved = $curCost;
                            }
                            $newQty = DecimalMath::sub($curQty, $removedQty, 6);
                            $newCost = DecimalMath::sub($curCost, $costRemoved, 6);
                            if (DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) <= 0) {
                                $newQty = '0.000000';
                                $newCost = '0.000000';
                            } elseif (DecimalMath::compare($newCost, '0', 6) < 0) {
                                $newCost = '0.000000';
                            }
                        } else {
                            $newQty = '0.000000';
                            $newCost = '0.000000';
                        }

                        $accAssetState[$key]['quantity'] = $newQty;
                        $accAssetState[$key]['cost_basis_sek'] = $newCost;
                        $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                            ? DecimalMath::div($newCost, $newQty, 6)
                            : '0.000000';

                        if (DecimalMath::compare($absAmt, '0', 2) === 0 && DecimalMath::compare($costRemoved, '0', 6) > 0 && $rootAssetId !== null) {
                            $pendingSwapCostByAccDate[$swapPoolKey][] = [
                                'from_root_id'      => $rootAssetId,
                                'cost_sek'          => $costRemoved,
                                'last_tx_price_sek' => (string) ($accAssetState[$key]['last_tx_price_sek'] ?? '0.000000'),
                                'last_tx_fx_rate'   => (string) ($accAssetState[$key]['last_tx_fx_rate'] ?? '1.000000'),
                            ];
                        }
                    } else {
                        $newQty = DecimalMath::add($curQty, $absQty, 6);
                        if ($isInKindDeposit && $inKindValRes !== null) {
                            $costAdd = DecimalMath::normalize($inKindValRes['value_sek'], 6);
                            $accountSummaries[$accountId]['net_deposits_sek'] = DecimalMath::add($accountSummaries[$accountId]['net_deposits_sek'], $inKindValRes['value_sek'], 2);
                        } else {
                            $costAdd = DecimalMath::compare($absAmt, '0', 2) > 0 ? $absAmt : '0.000000';

                            if (DecimalMath::compare($absAmt, '0', 2) === 0 && !empty($pendingSwapCostByAccDate[$swapPoolKey]) && $rootAssetId !== null) {
                                $matchedIdx = null;
                                foreach ($pendingSwapCostByAccDate[$swapPoolKey] as $pIdx => $swapItem) {
                                    if ((int) $swapItem['from_root_id'] !== $rootAssetId) {
                                        $matchedIdx = $pIdx;
                                        break;
                                    }
                                }
                                if ($matchedIdx === null) {
                                    foreach ($pendingSwapCostByAccDate[$swapPoolKey] as $pIdx => $swapItem) {
                                        if ((int) $swapItem['from_root_id'] === $rootAssetId) {
                                            $matchedIdx = $pIdx;
                                            break;
                                        }
                                    }
                                }
                                if ($matchedIdx !== null) {
                                    $swapItem = $pendingSwapCostByAccDate[$swapPoolKey][$matchedIdx];
                                    $costAdd = DecimalMath::add($costAdd, (string) $swapItem['cost_sek'], 6);
                                    if (
                                        DecimalMath::compare((string) ($accAssetState[$key]['last_tx_price_sek'] ?? '0'), '0', 6) <= 0
                                        && DecimalMath::compare((string) ($swapItem['last_tx_price_sek'] ?? '0'), '0', 6) > 0
                                    ) {
                                        $accAssetState[$key]['last_tx_price_sek'] = (string) $swapItem['last_tx_price_sek'];
                                    }
                                    if (
                                        DecimalMath::compare((string) ($accAssetState[$key]['last_tx_fx_rate'] ?? '1'), '1.000000', 6) === 0
                                        && DecimalMath::compare((string) ($swapItem['last_tx_fx_rate'] ?? '1'), '1.000000', 6) !== 0
                                        && DecimalMath::compare((string) ($swapItem['last_tx_fx_rate'] ?? '1'), '0', 6) > 0
                                    ) {
                                        $accAssetState[$key]['last_tx_fx_rate'] = (string) $swapItem['last_tx_fx_rate'];
                                    }
                                    unset($pendingSwapCostByAccDate[$swapPoolKey][$matchedIdx]);
                                }
                            }
                        }

                        $newCost = DecimalMath::add($curCost, $costAdd, 6);
                        $accAssetState[$key]['quantity'] = $newQty;
                        $accAssetState[$key]['cost_basis_sek'] = $newCost;
                        $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                            ? DecimalMath::div($newCost, $newQty, 6)
                            : '0.000000';

                        $flushSubCostToMother($accAssetState[$key], $key);
                    }
                }
                if (DecimalMath::compare($absAmt, '0', 2) > 0) {
                    $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                }
                break;

            case 'SPLIT':
            case 'SPLIT_ISIN_CHANGE':
            case 'REVERSE_SPLIT':
            case 'NAME_OR_ISIN_CHANGE':
            case 'MERGER':
                if ($key !== null && $isSubAsset && $rawAssetId !== null) {
                    $adjustSubQty($subQtyByKey, $key, $rawAssetId, $qty);
                    break;
                }
                if ($key !== null && DecimalMath::compare($absQty, '0', 6) > 0) {
                    $curQty = (string) $accAssetState[$key]['quantity'];
                    if (DecimalMath::compare($qty, '0', 6) >= 0) {
                        $newQty = DecimalMath::add($curQty, $absQty, 6);
                    } else {
                        $newQty = DecimalMath::sub($curQty, $absQty, 6);
                        if (DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) <= 0) {
                            $newQty = '0.000000';
                        }
                    }
                    $curCost = (string) $accAssetState[$key]['cost_basis_sek'];
                    if (DecimalMath::compare($amtSek, '0', 2) > 0) {
                        $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                    }
                    $accAssetState[$key]['quantity'] = $newQty;
                    $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                        ? DecimalMath::div($curCost, $newQty, 6)
                        : '0.000000';
                }
                break;

            case 'DIVIDEND':
            case 'INCOME_CASH':
                // Utdelningar och rena kontantinkomster ändrar ALDRIG antal andelar
                $divVal = DecimalMath::compare($amtSek, '0', 2) > 0 ? $amtSek : $absAmt;
                if ($key !== null && DecimalMath::compare($divVal, '0', 2) > 0) {
                    $accAssetState[$key]['dividends_sek'] = DecimalMath::add((string) $accAssetState[$key]['dividends_sek'], $divVal, 2);
                }
                if (DecimalMath::compare($divVal, '0', 2) > 0) {
                    $accountSummaries[$accountId]['dividends_sek'] = DecimalMath::add($accountSummaries[$accountId]['dividends_sek'], $divVal, 2);
                }
                $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                if (DecimalMath::compare($absTax, '0', 2) > 0) {
                    if ($key !== null) {
                        $accAssetState[$key]['taxes_sek'] = DecimalMath::add((string) $accAssetState[$key]['taxes_sek'], $absTax, 2);
                    }
                    $accountSummaries[$accountId]['taxes_sek'] = DecimalMath::add($accountSummaries[$accountId]['taxes_sek'], $absTax, 2);
                }
                break;

            case 'WITHHOLDING_TAX':
            case 'FOREIGN_TAX_CHARGE':
            case 'FOREIGN_TAX_REFUND':
            case 'TAX_REFUND':
            case 'WITHHOLDING_TAX_REFUND':
            case 'PRELIMINARY_TAX':
            case 'ACCOUNT_TAX':
            case 'TAX':
            case 'FEE':
            case 'EXPENSE_OR_TAX':
                // Skatter, avgifter och utgifter ändrar ALDRIG antal andelar
                $isTaxRefund = in_array($code, ['FOREIGN_TAX_REFUND', 'TAX_REFUND', 'WITHHOLDING_TAX_REFUND'], true);
                $taxVal = DecimalMath::compare($absTax, '0', 2) > 0 ? $absTax : $absAmt;
                if ($key !== null) {
                    if ($isTaxRefund) {
                        $accAssetState[$key]['taxes_sek'] = DecimalMath::sub((string) $accAssetState[$key]['taxes_sek'], $taxVal, 2);
                    } else {
                        $accAssetState[$key]['taxes_sek'] = DecimalMath::add((string) $accAssetState[$key]['taxes_sek'], $taxVal, 2);
                    }
                }
                if ($isTaxRefund) {
                    $accountSummaries[$accountId]['taxes_sek'] = DecimalMath::sub($accountSummaries[$accountId]['taxes_sek'], $taxVal, 2);
                } else {
                    $accountSummaries[$accountId]['taxes_sek'] = DecimalMath::add($accountSummaries[$accountId]['taxes_sek'], $taxVal, 2);
                }
                $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                break;

            case 'REDEMPTION_CASH':
                if ($key !== null) {
                    $accAssetState[$key]['realized_pnl_sek'] = DecimalMath::add((string) $accAssetState[$key]['realized_pnl_sek'], $amtSek, 2);
                }
                $accountSummaries[$accountId]['realized_pnl_sek'] = DecimalMath::add($accountSummaries[$accountId]['realized_pnl_sek'], $amtSek, 2);
                $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                break;

            case 'CASH_DEPOSIT':
            case 'CASH_WITHDRAWAL':
                $accountSummaries[$accountId]['net_deposits_sek'] = DecimalMath::add($accountSummaries[$accountId]['net_deposits_sek'], $amtSek, 2);
                $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                $dayExtCfByAcc[$accountId] = DecimalMath::add($dayExtCfByAcc[$accountId] ?? '0.00', $amtSek, 2);
                break;

            case 'INTERNAL_TRANSFER':
                $accountSummaries[$accountId]['net_deposits_sek'] = DecimalMath::add($accountSummaries[$accountId]['net_deposits_sek'], $amtSek, 2);
                $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                $dayIntCfByAcc[$accountId] = DecimalMath::add($dayIntCfByAcc[$accountId] ?? '0.00', $amtSek, 2);
                if ($key !== null && DecimalMath::compare($absQty, '0', 6) > 0) {
                    $curQty = (string) $accAssetState[$key]['quantity'];
                    if (DecimalMath::compare($qty, '0', 6) > 0) {
                        $newQty = DecimalMath::add($curQty, $absQty, 6);
                    } else {
                        $newQty = DecimalMath::sub($curQty, $absQty, 6);
                        if (DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) <= 0) {
                            $newQty = '0.000000';
                        }
                    }
                    $accAssetState[$key]['quantity'] = $newQty;
                    $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, CorporateActionEngine::DUST_THRESHOLD, 6) > 0
                        ? DecimalMath::div((string) $accAssetState[$key]['cost_basis_sek'], $newQty, 6)
                        : '0.000000';
                }
                break;

            case 'LENDING_INTEREST':
                if (DecimalMath::compare($amtSek, '0', 2) > 0) {
                    if ($key !== null) {
                        $accAssetState[$key]['dividends_sek'] = DecimalMath::add((string) $accAssetState[$key]['dividends_sek'], $amtSek, 2);
                    }
                    $accountSummaries[$accountId]['dividends_sek'] = DecimalMath::add($accountSummaries[$accountId]['dividends_sek'], $amtSek, 2);
                }
                $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                if (DecimalMath::compare($absFee, '0', 2) > 0) {
                    $accountSummaries[$accountId]['fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['fees_sek'], $absFee, 2);
                }
                break;

            case 'INTEREST_INCOME':
            case 'INTEREST':
            case 'MARGIN_INTEREST':
            case 'OTHER_FEE_OR_ADJUSTMENT':
            default:
                $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                if (DecimalMath::compare($absFee, '0', 2) > 0) {
                    $accountSummaries[$accountId]['fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['fees_sek'], $absFee, 2);
                }
                break;
        }

        // Spåra värdepappersflyttar utan kassaben så att de värderas till dagens marknadsvärde i CF_t
        if (
            $key !== null
            && !$isSubAsset
            && $rootAssetId !== null
            && DecimalMath::compare($absQty, '0', 6) > 0
            && (
                $isInKindDeposit
                || CorporateActionEngine::isExternalSecurityTransferEvent($code, $rawTypeLower, $absAmt)
                || ($code === 'INTERNAL_TRANSFER' && DecimalMath::compare($absAmt, '0', 2) === 0)
            )
        ) {
            $qtyDeltaEv = DecimalMath::sub((string) $accAssetState[$key]['quantity'], $prevQtyForEv, 6);
            $costDeltaEv = DecimalMath::sub((string) $accAssetState[$key]['cost_basis_sek'], $prevCostForEv, 2);
            if (DecimalMath::compare($qtyDeltaEv, '0', 6) !== 0) {
                $daySecTransfersByAcc[$accountId][] = [
                    'root_asset_id'         => $rootAssetId,
                    'qty_delta'             => $qtyDeltaEv,
                    'tx_price_native'       => $priceNative,
                    'tx_fx_rate'            => $fxRate,
                    'cost_delta'            => $costDeltaEv,
                    'is_internal'           => ($code === 'INTERNAL_TRANSFER'),
                    'is_in_kind_deposit'    => $isInKindDeposit,
                    'manual_cost_basis_sek' => $manualCostBasisSek,
                    'in_kind_value_sek'     => $inKindValRes['value_sek'] ?? null,
                    'cost_basis_source'     => $inKindValRes['source'] ?? null,
                ];
            }
        }
    }

    /**
     * Löser effektivt pris per enhet i SEK utan 0-dipp eller tappad FX-konvertering.
     * Prioritet:
     *  1) daily_prices <= datum × FX (datum → tidigaste → transaktions-FX)
     *  2) tidigaste kända daily_prices × FX (bevarar Bilspar-stabilitet utan trappsteg)
     *  3) position_snapshots <= datum
     *  4) senaste kända transaktionskurs × FX
     *  5) null (anroparen faller tillbaka på cost_basis_sek)
     *
     * @param array<string, mixed>|null $asset
     * @param array<string, mixed> $state
     * @param array<int, list<array{price_date: string, close_price: string, currency: string}>> $pricesByGlobal
     * @param array<int, array{price_date: string, close_price: string, currency: string}> $priceCur
     * @param array<string, list<array{rate_date: string, rate: string}>> $fxByCurrency
     * @param array<string, string> $fxCur
     * @param array<string, array{snapshot_date: string, quantity: string, market_price_native: string, fx_rate: string, market_value_sek: string}> $snapCur
     * @param array<string, string> $lastTxFxByCurrency
     * @param list<array{date: string, unit_sek: string}> $tradeAnchors
     * @param array<int, list<array{split_date: string, ratio: string}>> $preSplitEventsByGlobal
     */
    private function resolveEffectiveUnitPriceSek(
        ?array $asset,
        string $stateKey,
        array $state,
        array $pricesByGlobal,
        array $priceCur,
        array $fxByCurrency,
        array $fxCur,
        array $snapCur,
        array $lastTxFxByCurrency,
        string $overrideTxPriceNative = '0.000000',
        string $overrideTxFxRate = '1.000000',
        string $currentDate = '',
        string $startDate = '',
        array $tradeAnchors = [],
        array $preSplitEventsByGlobal = []
    ): ?string {
        $globalId = is_array($asset) && $asset['global_asset_id'] !== null ? (int) $asset['global_asset_id'] : null;
        $assetCcy = strtoupper(trim((string) ($asset['currency'] ?? 'SEK'))) ?: 'SEK';

        $resolveFx = static function (string $ccy) use ($fxCur, $fxByCurrency, $state, $assetCcy, $lastTxFxByCurrency, $overrideTxFxRate): string {
            if ($ccy === 'SEK') {
                return '1.000000';
            }
            if (isset($fxCur[$ccy]) && DecimalMath::compare($fxCur[$ccy], '0', 6) > 0) {
                return $fxCur[$ccy];
            }
            if (isset($fxByCurrency[$ccy][0]['rate']) && DecimalMath::compare($fxByCurrency[$ccy][0]['rate'], '0', 6) > 0) {
                return $fxByCurrency[$ccy][0]['rate'];
            }
            if ($ccy === $assetCcy) {
                if (DecimalMath::compare($overrideTxFxRate, '0', 6) > 0 && DecimalMath::compare($overrideTxFxRate, '1.000000', 6) !== 0) {
                    return $overrideTxFxRate;
                }
                $stFx = (string) ($state['last_tx_fx_rate'] ?? '1.000000');
                if (DecimalMath::compare($stFx, '0', 6) > 0 && DecimalMath::compare($stFx, '1.000000', 6) !== 0) {
                    return $stFx;
                }
            }
            if (isset($lastTxFxByCurrency[$ccy]) && DecimalMath::compare($lastTxFxByCurrency[$ccy], '0', 6) > 0) {
                return $lastTxFxByCurrency[$ccy];
            }
            return '1.000000';
        };

        $getSplitMultiplier = static function (?int $gid, string $dt) use ($preSplitEventsByGlobal): string {
            if ($gid === null || $dt === '' || empty($preSplitEventsByGlobal[$gid])) {
                return '1.000000';
            }
            $mult = '1.000000';
            foreach ($preSplitEventsByGlobal[$gid] as $ev) {
                if ($dt < $ev['split_date']) {
                    $mult = DecimalMath::mul($mult, $ev['ratio'], 6);
                }
            }
            return $mult;
        };

        // 1) Verklig daily_prices <= currentDate (med automatisk justering för bakåtjusterade splits)
        if ($globalId !== null && isset($priceCur[$globalId])) {
            $pr = $priceCur[$globalId];
            $pCcy = strtoupper(trim((string) $pr['currency'])) ?: $assetCcy;
            $pFx = $resolveFx($pCcy);
            $splitMult = $getSplitMultiplier($globalId, $currentDate);
            return DecimalMath::mul(DecimalMath::mul((string) $pr['close_price'], $pFx, 6), $splitMult, 6);
        }

        // 2) Sömlös ankarinterpolering före första daily_prices eller när daily_prices saknas helt
        $firstDaily = ($globalId !== null && isset($pricesByGlobal[$globalId][0])) ? $pricesByGlobal[$globalId][0] : null;
        $firstDailyDate = $firstDaily !== null ? (string) $firstDaily['price_date'] : null;
        $firstDailyUnitSek = null;
        if ($firstDaily !== null) {
            $fCcy = strtoupper(trim((string) $firstDaily['currency'])) ?: $assetCcy;
            $fFx = $resolveFx($fCcy);
            if ($fCcy !== 'SEK' && !empty($fxByCurrency[$fCcy]) && $firstDailyDate !== null) {
                $matchedFx = null;
                foreach ($fxByCurrency[$fCcy] as $fxRow) {
                    if ($fxRow['rate_date'] <= $firstDailyDate && DecimalMath::compare($fxRow['rate'], '0', 6) > 0) {
                        $matchedFx = $fxRow['rate'];
                    } elseif ($fxRow['rate_date'] > $firstDailyDate) {
                        break;
                    }
                }
                if ($matchedFx !== null) {
                    $fFx = $matchedFx;
                }
            }
            $fMult = $getSplitMultiplier($globalId, $currentDate);
            $firstDailyUnitSek = DecimalMath::mul(DecimalMath::mul((string) $firstDaily['close_price'], $fFx, 6), $fMult, 6);
        }

        if ($currentDate !== '' && $tradeAnchors !== []) {
            // 2a) Saknar daily_prices helt: använd även ett enda SEK-ankare direkt (multipliceras aldrig med FX)
            if ($firstDailyDate === null) {
                $points = $tradeAnchors;
                $lastAncDate = $points[count($points) - 1]['date'];
                if (isset($snapCur[$stateKey])) {
                    $sp = $snapCur[$stateKey];
                    if ((string) $sp['snapshot_date'] > $lastAncDate) {
                        $spUnitSek = null;
                        if (DecimalMath::compare((string) $sp['market_value_sek'], '0', 2) > 0 && DecimalMath::compare((string) $sp['quantity'], '0', 6) > 0) {
                            $spUnitSek = DecimalMath::div((string) $sp['market_value_sek'], (string) $sp['quantity'], 6);
                        } elseif (DecimalMath::compare((string) $sp['market_price_native'], '0', 6) > 0) {
                            $spFx = DecimalMath::compare((string) ($sp['fx_rate'] ?? '0'), '0', 6) > 0 ? (string) $sp['fx_rate'] : $resolveFx($assetCcy);
                            $spUnitSek = DecimalMath::mul((string) $sp['market_price_native'], $spFx, 6);
                        }
                        if ($spUnitSek !== null && DecimalMath::compare($spUnitSek, '0', 6) > 0) {
                            $points[] = ['date' => (string) $sp['snapshot_date'], 'unit_sek' => $spUnitSek];
                        }
                    }
                }
                $interp = $this->interpolateAnchors($points, $currentDate);
                if ($interp !== null) {
                    return $interp;
                }
            } else {
                // 2b) daily_prices finns senare: interpolera endast om det finns affärsankare inuti (startDate, firstDailyDate)
                $hasMidAnchorBeforeFirst = false;
                foreach ($tradeAnchors as $anc) {
                    if ($anc['date'] > $startDate && $anc['date'] < $firstDailyDate) {
                        $hasMidAnchorBeforeFirst = true;
                        break;
                    }
                }
                if ($hasMidAnchorBeforeFirst) {
                    $points = [];
                    foreach ($tradeAnchors as $anc) {
                        if ($anc['date'] < $firstDailyDate) {
                            $points[] = $anc;
                        }
                    }
                    if ($firstDailyUnitSek !== null) {
                        $points[] = ['date' => $firstDailyDate, 'unit_sek' => $firstDailyUnitSek];
                    }
                    if ($points !== []) {
                        $interp = $this->interpolateAnchors($points, $currentDate);
                        if ($interp !== null) {
                            return $interp;
                        }
                    }
                }
            }
        }

        // 2c) Bilspar-bevarande regel: om inga affärer skett inne i (startDate, firstDailyDate), använd tidigaste kurs
        if ($firstDailyUnitSek !== null) {
            return $firstDailyUnitSek;
        }

        if (isset($snapCur[$stateKey])) {
            $sp = $snapCur[$stateKey];
            if (DecimalMath::compare((string) $sp['market_value_sek'], '0', 2) > 0 && DecimalMath::compare((string) $sp['quantity'], '0', 6) > 0) {
                return DecimalMath::div((string) $sp['market_value_sek'], (string) $sp['quantity'], 6);
            }
            if (DecimalMath::compare((string) $sp['market_price_native'], '0', 6) > 0) {
                $spFx = DecimalMath::compare((string) ($sp['fx_rate'] ?? '0'), '0', 6) > 0 ? (string) $sp['fx_rate'] : $resolveFx($assetCcy);
                return DecimalMath::mul((string) $sp['market_price_native'], $spFx, 6);
            }
        }

        // 4) Sista transaktionspris (prioritera färdigräknat SEK-pris så FX aldrig tappas eller dubbelmultipliceras)
        $txPriceSek = (string) ($state['last_tx_price_sek'] ?? '0.000000');
        if (DecimalMath::compare($overrideTxPriceNative, '0', 6) <= 0 && DecimalMath::compare($txPriceSek, '0', 6) > 0) {
            return $txPriceSek;
        }

        $txPrice = DecimalMath::compare($overrideTxPriceNative, '0', 6) > 0
            ? $overrideTxPriceNative
            : (string) ($state['last_tx_price_native'] ?? '0.000000');
        if (DecimalMath::compare($txPrice, '0', 6) > 0) {
            return DecimalMath::mul($txPrice, $resolveFx($assetCcy), 6);
        }

        return null;
    }

    /**
     * Bygger kronologiska transaktionspris-ankare (enhetpris i SEK) per (account_id:root_asset_id).
     *
     * @param list<array<string, mixed>> $transactions
     * @param array<int, array<string, mixed>> $assets
     * @param array<int, int> $rootMap
     * @return array<string, list<array{date: string, unit_sek: string}>>
     */
    private function buildTradePriceAnchors(array $transactions, array $assets, array $rootMap): array
    {
        $bucket = [];
        foreach ($transactions as $tx) {
            $code = strtoupper(trim((string) ($tx['canonical_behavior_code'] ?? '')));
            if (!in_array($code, ['BUY', 'TRADE_BUY', 'SELL', 'TRADE_SELL'], true)) {
                continue;
            }
            $rawAssetId = $tx['family_asset_id'] !== null ? (int) $tx['family_asset_id'] : null;
            if ($rawAssetId === null || $rawAssetId <= 0) {
                continue;
            }
            $rootId = $rootMap[$rawAssetId] ?? $rawAssetId;
            $rawMeta = $assets[$rawAssetId] ?? null;
            $rawType = strtoupper((string) ($rawMeta['asset_type'] ?? ''));
            $rawName = (string) ($rawMeta['name'] ?? '');
            $rawIsin = (string) ($rawMeta['isin'] ?? '');
            if (
                $rawType === 'CORPORATE_ACTION_SUB'
                || ($rawAssetId !== $rootId && (
                    CorporateActionEngine::isCorporateActionSubName($rawName)
                    || CorporateActionEngine::isCorporateActionSubName((string) ($tx['broker_type_raw'] ?? ''))
                    || CorporateActionEngine::isCorporateActionSubIsin($rawIsin)
                ))
            ) {
                continue;
            }
            $absQty = DecimalMath::abs(DecimalMath::normalize((string) ($tx['quantity'] ?? '0'), 6), 6);
            $absAmt = DecimalMath::abs(DecimalMath::normalize((string) ($tx['amount_sek'] ?? '0'), 2), 2);
            if (DecimalMath::compare($absQty, CorporateActionEngine::DUST_THRESHOLD, 6) <= 0 || DecimalMath::compare($absAmt, '0', 2) <= 0) {
                continue;
            }
            $dt = (string) ($tx['transaction_date'] ?? '');
            if ($dt === '') {
                continue;
            }
            $key = ((int) $tx['account_id']) . ':' . $rootId;
            $bucket[$key][$dt]['qty'] = DecimalMath::add($bucket[$key][$dt]['qty'] ?? '0.000000', $absQty, 6);
            $bucket[$key][$dt]['amt'] = DecimalMath::add($bucket[$key][$dt]['amt'] ?? '0.00', $absAmt, 2);
        }

        $anchors = [];
        foreach ($bucket as $key => $byDate) {
            ksort($byDate, SORT_STRING);
            foreach ($byDate as $dt => $sums) {
                if (DecimalMath::compare($sums['qty'], CorporateActionEngine::DUST_THRESHOLD, 6) > 0) {
                    $anchors[$key][] = [
                        'date'     => (string) $dt,
                        'unit_sek' => DecimalMath::div($sums['amt'], $sums['qty'], 6),
                    ];
                }
            }
        }
        return $anchors;
    }

    /**
     * Berikar transaktionspris-ankare över ISIN-/namnbyten (Byte / SECURITY_QTY_ADJUST med amount_sek = 0)
     * när den utgående tillgången saknar daily_prices före bytesdatumet medan den inkommande tillgången
     * har marknadskurs eller transaktionsankare. Säkerställer mjuk övergång utan vertikalt byteshopp.
     *
     * @param array<string, list<array{date: string, unit_sek: string}>> $tradeAnchorsByKey
     * @param list<array<string, mixed>> $transactions
     * @param array<int, array<string, mixed>> $assets
     * @param array<int, int> $rootMap
     * @param array<int, list<array{price_date: string, close_price: string, currency: string}>> $pricesByGlobal
     * @param array<string, list<array{rate_date: string, rate: string}>> $fxByCurrency
     * @param array<int, list<array{split_date: string, ratio: string}>> $preSplitEventsByGlobal
     */
    private function enrichSwapAnchors(
        array &$tradeAnchorsByKey,
        array $transactions,
        array $assets,
        array $rootMap,
        array $pricesByGlobal,
        array $fxByCurrency,
        array $preSplitEventsByGlobal
    ): void {
        $nearestFx = static function (string $ccy, string $date) use ($fxByCurrency): string {
            $ccyUp = strtoupper(trim($ccy)) ?: 'SEK';
            if ($ccyUp === 'SEK' || empty($fxByCurrency[$ccyUp])) {
                return '1.000000';
            }
            $matched = null;
            foreach ($fxByCurrency[$ccyUp] as $row) {
                if ($row['rate_date'] <= $date && DecimalMath::compare($row['rate'], '0', 6) > 0) {
                    $matched = $row['rate'];
                } elseif ($row['rate_date'] > $date) {
                    break;
                }
            }
            if ($matched !== null) {
                return $matched;
            }
            return DecimalMath::compare($fxByCurrency[$ccyUp][0]['rate'], '0', 6) > 0
                ? $fxByCurrency[$ccyUp][0]['rate']
                : '1.000000';
        };

        $getSplitMult = static function (?int $gid, string $dt) use ($preSplitEventsByGlobal): string {
            if ($gid === null || $dt === '' || empty($preSplitEventsByGlobal[$gid])) {
                return '1.000000';
            }
            $mult = '1.000000';
            foreach ($preSplitEventsByGlobal[$gid] as $ev) {
                if ($dt < $ev['split_date']) {
                    $mult = DecimalMath::mul($mult, $ev['ratio'], 6);
                }
            }
            return $mult;
        };

        $hasDailyBefore = static function (int $rootId, string $date) use ($assets, $pricesByGlobal): bool {
            $meta = $assets[$rootId] ?? null;
            $gid = is_array($meta) && $meta['global_asset_id'] !== null ? (int) $meta['global_asset_id'] : 0;
            if ($gid <= 0 || empty($pricesByGlobal[$gid])) {
                return false;
            }
            return (string) $pricesByGlobal[$gid][0]['price_date'] < $date;
        };

        $lookupUnitSekOnDate = static function (int $accountId, int $rootId, string $date) use ($assets, $pricesByGlobal, &$tradeAnchorsByKey, $nearestFx, $getSplitMult): ?string {
            $meta = $assets[$rootId] ?? null;
            $assetCcy = strtoupper(trim((string) ($meta['currency'] ?? 'SEK'))) ?: 'SEK';
            $gid = is_array($meta) && $meta['global_asset_id'] !== null ? (int) $meta['global_asset_id'] : 0;

            if ($gid > 0 && !empty($pricesByGlobal[$gid])) {
                $chosen = null;
                foreach ($pricesByGlobal[$gid] as $pr) {
                    if ($pr['price_date'] <= $date) {
                        $chosen = $pr;
                    } else {
                        if ($chosen === null) {
                            $chosen = $pr;
                        }
                        break;
                    }
                }
                if ($chosen !== null) {
                    $pCcy = strtoupper(trim((string) $chosen['currency'])) ?: $assetCcy;
                    $fx = $nearestFx($pCcy, $date);
                    $mult = $getSplitMult($gid, $date);
                    $unit = DecimalMath::mul(DecimalMath::mul((string) $chosen['close_price'], $fx, 6), $mult, 6);
                    if (DecimalMath::compare($unit, '0', 6) > 0) {
                        return $unit;
                    }
                }
            }

            $key = $accountId . ':' . $rootId;
            if (!empty($tradeAnchorsByKey[$key])) {
                $bestAnc = null;
                $bestDiff = PHP_INT_MAX;
                $targetTs = strtotime($date . ' 12:00:00 UTC') ?: 0;
                foreach ($tradeAnchorsByKey[$key] as $anc) {
                    $aTs = strtotime($anc['date'] . ' 12:00:00 UTC') ?: 0;
                    $diff = abs($aTs - $targetTs);
                    if ($diff < $bestDiff) {
                        $bestDiff = $diff;
                        $bestAnc = $anc;
                    }
                }
                if ($bestAnc !== null && DecimalMath::compare($bestAnc['unit_sek'], '0', 6) > 0) {
                    return $bestAnc['unit_sek'];
                }
            }

            return null;
        };

        $upsertAnchor = static function (string $key, string $date, string $unitSek) use (&$tradeAnchorsByKey): void {
            if (DecimalMath::compare($unitSek, '0', 6) <= 0) {
                return;
            }
            $list = $tradeAnchorsByKey[$key] ?? [];
            $replaced = false;
            foreach ($list as $idx => $item) {
                if ($item['date'] === $date) {
                    $list[$idx]['unit_sek'] = $unitSek;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $list[] = ['date' => $date, 'unit_sek' => $unitSek];
            }
            usort($list, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
            $tradeAnchorsByKey[$key] = $list;
        };

        $buckets = [];
        foreach ($transactions as $tx) {
            $code = strtoupper(trim((string) ($tx['canonical_behavior_code'] ?? '')));
            if ($code !== 'SECURITY_QTY_ADJUST') {
                continue;
            }
            $absAmt = DecimalMath::abs(DecimalMath::normalize((string) ($tx['amount_sek'] ?? '0'), 2), 2);
            if (DecimalMath::compare($absAmt, '0', 2) !== 0) {
                continue;
            }
            $qty = DecimalMath::normalize((string) ($tx['quantity'] ?? '0'), 6);
            $absQty = DecimalMath::abs($qty, 6);
            if (DecimalMath::compare($absQty, CorporateActionEngine::DUST_THRESHOLD, 6) <= 0) {
                continue;
            }
            $rawAssetId = $tx['family_asset_id'] !== null ? (int) $tx['family_asset_id'] : null;
            if ($rawAssetId === null || $rawAssetId <= 0) {
                continue;
            }
            $rootId = $rootMap[$rawAssetId] ?? $rawAssetId;
            $rawMeta = $assets[$rawAssetId] ?? null;
            $rawType = strtoupper((string) ($rawMeta['asset_type'] ?? ''));
            $rawName = (string) ($rawMeta['name'] ?? '');
            $rawIsin = (string) ($rawMeta['isin'] ?? '');
            if (
                $rawType === 'CORPORATE_ACTION_SUB'
                || ($rawAssetId !== $rootId && (
                    CorporateActionEngine::isCorporateActionSubName($rawName)
                    || CorporateActionEngine::isCorporateActionSubName((string) ($tx['broker_type_raw'] ?? ''))
                    || CorporateActionEngine::isCorporateActionSubIsin($rawIsin)
                ))
            ) {
                continue;
            }
            $dt = (string) ($tx['transaction_date'] ?? '');
            $aid = (int) ($tx['account_id'] ?? 0);
            if ($dt === '' || $aid <= 0) {
                continue;
            }
            $bKey = $aid . '|' . $dt;
            $side = DecimalMath::compare($qty, '0', 6) < 0 ? 'out' : 'in';
            $buckets[$bKey]['account_id'] = $aid;
            $buckets[$bKey]['date'] = $dt;
            $buckets[$bKey][$side][] = [
                'root_id' => $rootId,
                'qty'     => $absQty,
            ];
        }

        foreach ($buckets as $bucket) {
            if (empty($bucket['out']) || empty($bucket['in'])) {
                continue;
            }
            $aid = (int) $bucket['account_id'];
            $dt = (string) $bucket['date'];
            $usedIn = [];

            foreach ($bucket['out'] as $outLeg) {
                $oldRootId = (int) $outLeg['root_id'];
                $qOut = (string) $outLeg['qty'];
                foreach ($bucket['in'] as $inIdx => $inLeg) {
                    if (isset($usedIn[$inIdx])) {
                        continue;
                    }
                    $newRootId = (int) $inLeg['root_id'];
                    if ($newRootId === $oldRootId) {
                        continue;
                    }
                    $qIn = (string) $inLeg['qty'];
                    $usedIn[$inIdx] = true;

                    if (!$hasDailyBefore($oldRootId, $dt)) {
                        $newUnitSek = $lookupUnitSekOnDate($aid, $newRootId, $dt);
                        if ($newUnitSek !== null && DecimalMath::compare($qOut, CorporateActionEngine::DUST_THRESHOLD, 6) > 0) {
                            $oldEndUnitSek = DecimalMath::mul($newUnitSek, DecimalMath::div($qIn, $qOut, 8), 6);
                            $upsertAnchor($aid . ':' . $oldRootId, $dt, $oldEndUnitSek);
                        }
                    }

                    $newMeta = $assets[$newRootId] ?? null;
                    $newGid = is_array($newMeta) && $newMeta['global_asset_id'] !== null ? (int) $newMeta['global_asset_id'] : 0;
                    $newHasDailyOnOrBefore = $newGid > 0 && !empty($pricesByGlobal[$newGid]) && (string) $pricesByGlobal[$newGid][0]['price_date'] <= $dt;
                    $newKey = $aid . ':' . $newRootId;
                    $newHasAnchorOnDate = false;
                    foreach ($tradeAnchorsByKey[$newKey] ?? [] as $anc) {
                        if ($anc['date'] === $dt) {
                            $newHasAnchorOnDate = true;
                            break;
                        }
                    }
                    if (!$newHasDailyOnOrBefore && !$newHasAnchorOnDate) {
                        $oldUnitSek = $lookupUnitSekOnDate($aid, $oldRootId, $dt);
                        if ($oldUnitSek !== null && DecimalMath::compare($qIn, CorporateActionEngine::DUST_THRESHOLD, 6) > 0) {
                            $inStartUnitSek = DecimalMath::mul($oldUnitSek, DecimalMath::div($qOut, $qIn, 8), 6);
                            $upsertAnchor($newKey, $dt, $inStartUnitSek);
                        }
                    }
                    break;
                }
            }
        }
    }

    /**
     * Detekterar splits där daily_prices är bakåtjusterad (som Yahoo/Avanza) så att
     * pre-split close_price multipliceras med split-ration tills splitdatumet.
     *
     * @param list<array<string, mixed>> $transactions
     * @param array<int, array<string, mixed>> $assets
     * @param array<int, int> $rootMap
     * @param array<int, list<array{price_date: string, close_price: string, currency: string}>> $pricesByGlobal
     * @return array<int, list<array{split_date: string, ratio: string}>>
     */
    private function detectBackwardAdjustedSplits(array $transactions, array $assets, array $rootMap, array $pricesByGlobal): array
    {
        $qtyByKey = [];
        $seenSplit = [];
        $detected = [];

        foreach ($transactions as $tx) {
            $rawAssetId = $tx['family_asset_id'] !== null ? (int) $tx['family_asset_id'] : null;
            if ($rawAssetId === null || $rawAssetId <= 0) {
                continue;
            }
            $rootId = $rootMap[$rawAssetId] ?? $rawAssetId;
            $rawMeta = $assets[$rawAssetId] ?? null;
            $rawType = strtoupper((string) ($rawMeta['asset_type'] ?? ''));
            $rawName = (string) ($rawMeta['name'] ?? '');
            $rawIsin = (string) ($rawMeta['isin'] ?? '');
            if (
                $rawType === 'CORPORATE_ACTION_SUB'
                || ($rawAssetId !== $rootId && (
                    CorporateActionEngine::isCorporateActionSubName($rawName)
                    || CorporateActionEngine::isCorporateActionSubName((string) ($tx['broker_type_raw'] ?? ''))
                    || CorporateActionEngine::isCorporateActionSubIsin($rawIsin)
                ))
            ) {
                continue;
            }

            $code = strtoupper(trim((string) ($tx['canonical_behavior_code'] ?? '')));
            $rawTypeLower = mb_strtolower(trim((string) ($tx['broker_type_raw'] ?? '')), 'UTF-8');
            $qty = DecimalMath::normalize((string) ($tx['quantity'] ?? '0'), 6);
            $absQty = DecimalMath::abs($qty, 6);
            $absAmt = DecimalMath::abs(DecimalMath::normalize((string) ($tx['amount_sek'] ?? '0'), 2), 2);
            $key = ((int) $tx['account_id']) . ':' . $rootId;
            $qBefore = $qtyByKey[$key] ?? '0.000000';

            $isSplitEvent = in_array($code, ['SPLIT', 'SPLIT_ISIN_CHANGE', 'REVERSE_SPLIT'], true)
                || (
                    in_array($code, ['NAME_OR_ISIN_CHANGE', 'SECURITY_QTY_ADJUST'], true)
                    && DecimalMath::compare($absAmt, '0', 2) === 0
                    && preg_match('/(split|sammanl[aä]ggn)/iu', $rawTypeLower) === 1
                );

            if ($isSplitEvent && DecimalMath::compare($qBefore, CorporateActionEngine::DUST_THRESHOLD, 6) > 0 && DecimalMath::compare($absQty, '0', 6) > 0) {
                $qAfter = DecimalMath::compare($qty, '0', 6) >= 0
                    ? DecimalMath::add($qBefore, $absQty, 6)
                    : DecimalMath::sub($qBefore, $absQty, 6);
                if (DecimalMath::compare($qAfter, CorporateActionEngine::DUST_THRESHOLD, 6) > 0) {
                    $ratio = DecimalMath::div($qAfter, $qBefore, 6);
                    $ratioF = (float) $ratio;
                    $rootMeta = $assets[$rootId] ?? null;
                    $gid = is_array($rootMeta) && $rootMeta['global_asset_id'] !== null ? (int) $rootMeta['global_asset_id'] : 0;
                    $splitDate = (string) ($tx['transaction_date'] ?? '');
                    $dedupKey = $gid . '|' . $splitDate;

                    if (
                        $gid > 0
                        && $splitDate !== ''
                        && !isset($seenSplit[$dedupKey])
                        && abs($ratioF - 1.0) > 0.05
                        && !empty($pricesByGlobal[$gid])
                    ) {
                        $pBefore = null;
                        $pAfter = null;
                        foreach ($pricesByGlobal[$gid] as $pr) {
                            if ($pr['price_date'] < $splitDate) {
                                $pBefore = (float) $pr['close_price'];
                            } elseif ($pAfter === null) {
                                $pAfter = (float) $pr['close_price'];
                                break;
                            }
                        }
                        if ($pBefore !== null && $pAfter !== null && $pBefore > 0.0 && $pAfter > 0.0) {
                            $priceRatio = $pBefore / $pAfter;
                            // Om kursserien är slät runt splitdatum (priceRatio ≈ 1) är den bakåtjusterad
                            if (abs($priceRatio - 1.0) < abs($priceRatio - $ratioF)) {
                                $detected[$gid][] = [
                                    'split_date' => $splitDate,
                                    'ratio'      => $ratio,
                                ];
                                $seenSplit[$dedupKey] = true;
                            }
                        }
                    }
                    $qtyByKey[$key] = $qAfter;
                    continue;
                }
            }

            if (in_array($code, ['BUY', 'TRADE_BUY', 'SUBSCRIPTION', 'SUBSCRIPTION_DELIVERY_IN', 'RIGHTS_ISSUE', 'RIGHTS_EXERCISE_OUT', 'SECURITY_TRANSFER', 'SECURITY_TRANSFER_IN', 'SECURITY_TRANSFER_OUT', 'SECURITY_CONVERSION', 'SPINOFF', 'STOCK_DIVIDEND_IN_KIND', 'SECURITY_QTY_ADJUST', 'INTERNAL_TRANSFER'], true)) {
                $next = DecimalMath::add($qBefore, $qty, 6);
                $qtyByKey[$key] = DecimalMath::compare($next, CorporateActionEngine::DUST_THRESHOLD, 6) > 0 ? $next : '0.000000';
            } elseif (in_array($code, ['SELL', 'TRADE_SELL', 'REDEMPTION', 'REDEMPTION_EXPIRATION', 'FUND_SWITCH'], true)) {
                $next = DecimalMath::sub($qBefore, $absQty, 6);
                $qtyByKey[$key] = DecimalMath::compare($next, CorporateActionEngine::DUST_THRESHOLD, 6) > 0 ? $next : '0.000000';
            }
        }

        return $detected;
    }

    /**
     * Linjär interpolering mellan kronologiska kursankare (date, unit_sek) med DecimalMath.
     *
     * @param list<array{date: string, unit_sek: string}> $points
     */
    private function interpolateAnchors(array $points, string $targetDate): ?string
    {
        $n = count($points);
        if ($n === 0) {
            return null;
        }
        if ($targetDate <= $points[0]['date']) {
            return $points[0]['unit_sek'];
        }
        if ($targetDate >= $points[$n - 1]['date']) {
            return $points[$n - 1]['unit_sek'];
        }
        for ($i = 0; $i < $n - 1; $i++) {
            $d1 = $points[$i]['date'];
            $d2 = $points[$i + 1]['date'];
            if ($targetDate === $d1) {
                return $points[$i]['unit_sek'];
            }
            if ($targetDate === $d2) {
                return $points[$i + 1]['unit_sek'];
            }
            if ($targetDate > $d1 && $targetDate < $d2) {
                $t1 = strtotime($d1 . ' 12:00:00 UTC');
                $t2 = strtotime($d2 . ' 12:00:00 UTC');
                $tCur = strtotime($targetDate . ' 12:00:00 UTC');
                if ($t1 === false || $t2 === false || $tCur === false || $t2 <= $t1) {
                    return $points[$i]['unit_sek'];
                }
                $frac = DecimalMath::div((string) ($tCur - $t1), (string) ($t2 - $t1), 8);
                $diff = DecimalMath::sub($points[$i + 1]['unit_sek'], $points[$i]['unit_sek'], 6);
                return DecimalMath::add($points[$i]['unit_sek'], DecimalMath::mul($diff, $frac, 6), 6);
            }
        }
        return $points[$n - 1]['unit_sek'];
    }

    /**
     * Sparar alla genererade snapshots idempotent (UPDATE/INSERT + dubblettrensning) inuti en transaktion.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{inserted: int, updated: int, duplicates_removed: int}
     */
    private function persistSnapshotsIdempotently(int $familyId, string $startDate, string $endDate, array $rows): array
    {
        if ($rows === []) {
            return ['inserted' => 0, 'updated' => 0, 'duplicates_removed' => 0];
        }

        $preload = $this->pdo->prepare(
            'SELECT id, account_id, snapshot_date
             FROM investment_performance_snapshots
             WHERE family_id = :fid AND snapshot_date >= :dfrom AND snapshot_date <= :dto
             ORDER BY id ASC'
        );
        $preload->execute([':fid' => $familyId, ':dfrom' => $startDate, ':dto' => $endDate]);

        $existingMap = [];
        $duplicateIds = [];
        foreach ($preload->fetchAll() ?: [] as $er) {
            $accKey = $er['account_id'] === null ? 'ALL' : (string) ((int) $er['account_id']);
            $key = $accKey . '|' . (string) $er['snapshot_date'];
            if (isset($existingMap[$key])) {
                $duplicateIds[] = (int) $er['id'];
            } else {
                $existingMap[$key] = (int) $er['id'];
            }
        }

        $updateStmt = $this->pdo->prepare(
            'UPDATE investment_performance_snapshots
             SET total_market_value_sek = :mkt,
                 total_cost_basis_sek = :cst,
                 net_deposits_sek = :dep,
                 realized_pnl_sek = :rpnl,
                 unrealized_pnl_sek = :upnl,
                 dividends_sek = :div,
                 fees_sek = :fee,
                 taxes_sek = :tax,
                 twr_index = :twr
             WHERE id = :id AND family_id = :fid'
        );

        $insertStmt = $this->pdo->prepare(
            'INSERT INTO investment_performance_snapshots
                (family_id, account_id, snapshot_date, total_market_value_sek, total_cost_basis_sek,
                 net_deposits_sek, realized_pnl_sek, unrealized_pnl_sek, dividends_sek, fees_sek, taxes_sek, twr_index)
             VALUES
                (:fid, :aid, :dt, :mkt, :cst, :dep, :rpnl, :upnl, :div, :fee, :tax, :twr)'
        );

        $inserted = 0;
        $updated = 0;
        $dupRemoved = 0;
        $startedTx = false;

        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            if ($duplicateIds !== []) {
                foreach (array_chunk($duplicateIds, 200) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $delStmt = $this->pdo->prepare(
                        "DELETE FROM investment_performance_snapshots WHERE family_id = ? AND id IN ({$ph})"
                    );
                    $delStmt->execute(array_merge([$familyId], $chunk));
                    $dupRemoved += count($chunk);
                }
            }

            foreach ($rows as $r) {
                $aid = $r['account_id'] === null ? null : (int) $r['account_id'];
                $accKey = $aid === null ? 'ALL' : (string) $aid;
                $key = $accKey . '|' . (string) $r['snapshot_date'];

                if (isset($existingMap[$key])) {
                    $updateStmt->execute([
                        ':mkt'  => $r['total_market_value_sek'],
                        ':cst'  => $r['total_cost_basis_sek'],
                        ':dep'  => $r['net_deposits_sek'],
                        ':rpnl' => $r['realized_pnl_sek'],
                        ':upnl' => $r['unrealized_pnl_sek'],
                        ':div'  => $r['dividends_sek'],
                        ':fee'  => $r['fees_sek'],
                        ':tax'  => $r['taxes_sek'],
                        ':twr'  => $r['twr_index'],
                        ':id'   => $existingMap[$key],
                        ':fid'  => $familyId,
                    ]);
                    $updated++;
                } else {
                    $insertStmt->execute([
                        ':fid'  => $familyId,
                        ':aid'  => $aid,
                        ':dt'   => $r['snapshot_date'],
                        ':mkt'  => $r['total_market_value_sek'],
                        ':cst'  => $r['total_cost_basis_sek'],
                        ':dep'  => $r['net_deposits_sek'],
                        ':rpnl' => $r['realized_pnl_sek'],
                        ':upnl' => $r['unrealized_pnl_sek'],
                        ':div'  => $r['dividends_sek'],
                        ':fee'  => $r['fees_sek'],
                        ':tax'  => $r['taxes_sek'],
                        ':twr'  => $r['twr_index'],
                    ]);
                    $existingMap[$key] = (int) $this->pdo->lastInsertId();
                    $inserted++;
                }
            }

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'inserted'           => $inserted,
            'updated'            => $updated,
            'duplicates_removed' => $dupRemoved,
        ];
    }

    private function resolveStartDate(?string $fromDate, string $endDate, string $firstTxDate, string $range): string
    {
        if ($fromDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($fromDate)) === 1) {
            return trim($fromDate);
        }

        $offset = match ($range) {
            '3M'    => '-3 months',
            '3Y'    => '-3 years',
            '5Y'    => '-5 years',
            default => '-1 year',
        };
        $endObj = new DateTimeImmutable($endDate);
        $rangeStart = $endObj->modify($offset)->format('Y-m-d');
        $hardFloor = $endObj->modify('-' . self::MAX_BACKFILL_DAYS . ' days')->format('Y-m-d');

        $candidate = max($rangeStart, $hardFloor);
        // Starta tidigast vid första kända transaktion så grafen inte börjar på tomma 0-dagar
        if ($firstTxDate > $candidate) {
            $candidate = $firstTxDate;
        }

        return $candidate;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadAccounts(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, account_category FROM accounts WHERE family_id = :fid AND account_category IN ('INVESTMENT', 'PENSION') ORDER BY id ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        $map = [];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $aid = (int) $row['id'];
            $map[$aid] = [
                'id'               => $aid,
                'account_category' => strtoupper(trim((string) ($row['account_category'] ?? 'INVESTMENT'))),
            ];
        }
        return $map;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadFamilyAssets(int $familyId): array
    {
        $hasStatus = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status');
        $select = 'id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, is_active';
        $select .= $hasStatus ? ', status' : ', NULL AS status';

        $stmt = $this->pdo->prepare("SELECT {$select} FROM family_assets WHERE family_id = :fid ORDER BY id ASC");
        $stmt->execute([':fid' => $familyId]);
        $map = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            if ($r['status'] === null || $r['status'] === '') {
                $r['status'] = ((int) ($r['is_active'] ?? 1)) === 1 ? 'ACTIVE' : 'EXITED';
            }
            $map[(int) $r['id']] = $r;
        }
        return $map;
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     */
    private function resolveRootAssetId(int $assetId, array $assets): int
    {
        $cursor = $assetId;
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
        return $cursor;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadTransactions(int $familyId, string $endDate): array
    {
        $hasManualCb = CorporateActionEngine::hasColumn($this->pdo, 'investment_transactions', 'manual_cost_basis_sek');
        $manualCbSql = $hasManualCb ? ', manual_cost_basis_sek' : ', NULL AS manual_cost_basis_sek';
        $stmt = $this->pdo->prepare(
            "SELECT id, account_id, family_asset_id, transaction_date, intra_day_seq,
                    broker_type_raw, canonical_behavior_code, quantity, price_native,
                    amount_sek, fee_sek, tax_sek, fx_rate, currency{$manualCbSql}
             FROM investment_transactions
             WHERE family_id = :fid
               AND is_quarantined = 0
               AND transaction_date <= :dto
             " . CorporateActionEngine::CHRONOLOGICAL_ORDER_SQL
        );
        $stmt->execute([':fid' => $familyId, ':dto' => $endDate]);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * @param list<int> $globalIds
     * @return array<int, list<array{price_date: string, close_price: string, currency: string}>>
     */
    private function loadDailyPrices(array $globalIds, string $endDate): array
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
    private function loadFxRates(string $endDate): array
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
     * @param array<int, int> $rootMap
     * @return array<string, list<array{snapshot_date: string, quantity: string, market_price_native: string, fx_rate: string, market_value_sek: string}>>
     */
    private function loadPositionSnapshots(int $familyId, array $rootMap, string $endDate): array
    {
        if (!CorporateActionEngine::hasTable($this->pdo, 'position_snapshots')) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            'SELECT account_id, family_asset_id, snapshot_date, quantity, market_price_native, fx_rate, market_value_sek
             FROM position_snapshots
             WHERE family_id = :fid
               AND snapshot_date <= :dto
             ORDER BY snapshot_date ASC, id ASC'
        );
        $stmt->execute([':fid' => $familyId, ':dto' => $endDate]);
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $aid = (int) $r['account_id'];
            $rawId = (int) $r['family_asset_id'];
            $rid = $rootMap[$rawId] ?? $rawId;
            $key = $aid . ':' . $rid;
            $fx = DecimalMath::normalize((string) ($r['fx_rate'] ?? '1.000000'), 6);
            if (DecimalMath::compare($fx, '0', 6) <= 0) {
                $fx = '1.000000';
            }
            $out[$key][] = [
                'snapshot_date'       => (string) $r['snapshot_date'],
                'quantity'            => DecimalMath::normalize((string) ($r['quantity'] ?? '0'), 6),
                'market_price_native' => DecimalMath::normalize((string) ($r['market_price_native'] ?? '0'), 6),
                'fx_rate'             => $fx,
                'market_value_sek'    => DecimalMath::normalize((string) ($r['market_value_sek'] ?? '0'), 2),
            ];
        }
        return $out;
    }

    /**
     * @param array<int, list<array{price_date: string, close_price: string, currency: string}>> $pricesByGlobal
     * @param array<int, int> $priceIdx
     * @param array<int, array{price_date: string, close_price: string, currency: string}> $priceCur
     */
    private function advanceMarketCursors(string $date, array $pricesByGlobal, array &$priceIdx, array &$priceCur): void
    {
        foreach ($pricesByGlobal as $gid => $series) {
            $i = $priceIdx[$gid] ?? 0;
            $n = count($series);
            while ($i < $n && $series[$i]['price_date'] <= $date) {
                $priceCur[$gid] = $series[$i];
                $i++;
            }
            $priceIdx[$gid] = $i;
        }
    }

    /**
     * @param array<string, list<array{rate_date: string, rate: string}>> $fxByCurrency
     * @param array<string, int> $fxIdx
     * @param array<string, string> $fxCur
     */
    private function advanceFxCursors(string $date, array $fxByCurrency, array &$fxIdx, array &$fxCur): void
    {
        foreach ($fxByCurrency as $ccy => $series) {
            $i = $fxIdx[$ccy] ?? 0;
            $n = count($series);
            while ($i < $n && $series[$i]['rate_date'] <= $date) {
                $fxCur[$ccy] = $series[$i]['rate'];
                $i++;
            }
            $fxIdx[$ccy] = $i;
        }
    }

    /**
     * @param array<string, list<array{snapshot_date: string, quantity: string, market_price_native: string, fx_rate: string, market_value_sek: string}>> $snapsByKey
     * @param array<string, int> $snapIdx
     * @param array<string, array{snapshot_date: string, quantity: string, market_price_native: string, fx_rate: string, market_value_sek: string}> $snapCur
     */
    private function advanceSnapshotCursors(string $date, array $snapsByKey, array &$snapIdx, array &$snapCur): void
    {
        foreach ($snapsByKey as $key => $series) {
            $i = $snapIdx[$key] ?? 0;
            $n = count($series);
            while ($i < $n && $series[$i]['snapshot_date'] <= $date) {
                $snapCur[$key] = $series[$i];
                $i++;
            }
            $snapIdx[$key] = $i;
        }
    }
}
