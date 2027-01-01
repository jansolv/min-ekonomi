<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Investments;

use DateTimeImmutable;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Delad global marknadsdatasynk (0 vendor/-beroenden, enbart inbyggd curl + DecimalMath).
 * Uppdaterar fx_rates, daily_prices och global_assets en gång per ISIN/ticker och dag.
 */
final class PriceSyncService
{
    public const SYNC_CURRENCIES = ['USD', 'EUR', 'NOK', 'DKK', 'GBP', 'CAD'];
    public const VALID_HISTORY_RANGES = ['3mo', '1y', '3y', '5y'];

    private PDO $pdo;

    /** @var callable(string): ?string */
    private $httpGet;

    private bool $usesDefaultHttp;

    /**
     * @param callable(string): ?string|null $httpGet
     */
    public function __construct(?PDO $pdo = null, ?callable $httpGet = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->usesDefaultHttp = ($httpGet === null);
        $this->httpGet = $httpGet ?? [$this, 'defaultCurlGet'];
    }

    /**
     * Normaliserar historikintervall till en av VALID_HISTORY_RANGES ('3mo', '1y', '3y').
     */
    public static function normalizeHistoryRange(?string $range): string
    {
        $r = strtolower(trim((string) ($range ?? '1y')));
        return match ($r) {
            '3m', '3mo', '90d', 'three_months'        => '3mo',
            '3y', '3yr', '3år', '3ar', 'three_years'  => '3y',
            '5y', '5yr', '5år', '5ar', 'five_years'   => '5y',
            default                                   => '1y',
        };
    }

    /**
     * Synkar valutakurser mot SEK och senaste stängningskurs/NAV för aktiva global_assets (inkl. OMXSPI).
     * Vid normal daglig synk (`$activeOnly = true`) inkluderas enbart jämförelseindex (`OMXSPI`/`BENCHMARK`/`INDEX`)
     * samt globala tillgångar kopplade till `ACTIVE`, `WATCHLIST` eller `INDIRECT_HOLDING` hos aktiva familjer.
     *
     * @return array<string, mixed>
     */
    public function syncAll(bool $force = false, ?string $targetDate = null, string $historyRange = '1y', bool $activeOnly = true): array
    {
        $normalizedRange = self::normalizeHistoryRange($historyRange);
        $date = ($targetDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($targetDate)) === 1)
            ? trim($targetDate)
            : date('Y-m-d');

        $fxUpdated = 0;
        $fxFallback = 0;
        $fxFailed = 0;

        $targetCurrencies = $this->resolveTargetCurrencies();
        foreach ($targetCurrencies as $ccy) {
            if (!$force && $this->hasFxRateForDate($ccy, $date)) {
                continue;
            }

            $fetched = $this->fetchYahooFxToSek($ccy);
            if ($fetched !== null) {
                $this->upsertFxRate($ccy, $date, $fetched, 'YAHOO_FX');
                $fxUpdated++;
                continue;
            }

            $fallback = $this->findFallbackFxRate($ccy);
            if ($fallback !== null) {
                $this->upsertFxRate($ccy, $date, $fallback, 'FALLBACK_PREVIOUS');
                $fxFallback++;
            } else {
                $fxFailed++;
            }
        }

        $sheetMap = $this->loadGoogleSheetPriceMap();
        $priceSymbolsByGlobal = $this->loadFamilyPriceSymbolsByGlobalId();

        $assets = $this->loadSyncTargetAssets($activeOnly);

        $assetsSynced = 0;
        $assetsFallback = 0;
        $assetsFailed = 0;
        $assetsUnmapped = 0;
        $details = [];

        foreach ($assets as $asset) {
            $gid = (int) $asset['id'];
            if (!$force && $this->hasNonFallbackPriceForDate($gid, $date)) {
                continue;
            }

            $isin = $asset['isin'] !== null ? strtoupper(trim((string) $asset['isin'])) : '';
            $ticker = $asset['ticker'] !== null ? strtoupper(trim((string) $asset['ticker'])) : '';
            $yahooSym = $asset['yahoo_symbol'] !== null ? trim((string) $asset['yahoo_symbol']) : '';
            $ftSym = $asset['ft_symbol'] !== null ? trim((string) $asset['ft_symbol']) : '';
            $familySym = $priceSymbolsByGlobal[$gid] ?? '';
            $defaultCcy = strtoupper(trim((string) ($asset['currency'] ?? 'SEK'))) ?: 'SEK';

            // Tillgångar som helt saknar externa identifierare (t.ex. pensionsfonder från minPension utan ISIN):
            // gör inga externa HTTP-anrop, rör inte befintlig snapshot-kurs och räkna separat som ej mappade.
            if ($isin === '' && $ticker === '' && $yahooSym === '' && $ftSym === '' && $familySym === '') {
                $assetsUnmapped++;
                $details[] = [
                    'global_asset_id' => $gid,
                    'name'            => (string) $asset['name'],
                    'status'          => 'UNMAPPED',
                    'reason'          => 'NO_SYMBOL_OR_ISIN',
                ];
                continue;
            }

            $quote = null;

            $assetType = strtoupper(trim((string) ($asset['asset_type'] ?? 'STOCK')));
            $rawSym = $familySym !== '' ? $familySym : $yahooSym;

            // 0. Avanza-certifikat (AVANZA:<orderbookId>) eller Avanza-fond (AVANZA_FUND:<orderbookId>)
            $avanzaId = self::extractAvanzaOrderbookId($rawSym);
            $avanzaFundId = self::extractAvanzaFundOrderbookId($rawSym);
            if ($avanzaId !== null) {
                $quote = $this->fetchAvanzaCertificateQuote($avanzaId, $defaultCcy);
            } elseif ($avanzaFundId !== null) {
                $quote = $this->fetchAvanzaFundQuote($avanzaFundId, $defaultCcy);
            }

            // 1. Google Sheets CSV (om konfigurerad i config/.env.php)
            if ($quote === null && $isin !== '' && isset($sheetMap[$isin])) {
                $quote = $sheetMap[$isin];
            } elseif ($quote === null && $ticker !== '' && isset($sheetMap[$ticker])) {
                $quote = $sheetMap[$ticker];
            }

            // 2. Yahoo Finance (direkt symbol, familjesymbol eller ISIN-uppslag — primärt för aktier/ETF/index)
            if ($quote === null && $this->isYahooEnabled() && $assetType !== 'FUND') {
                $convertedFamily = $familySym !== '' ? self::convertSymbolToYahoo($familySym, $assetType, $ticker) : null;
                $resolvedSymbol = $yahooSym !== ''
                    ? self::convertSymbolToYahoo($yahooSym, $assetType, $ticker)
                    : ($convertedFamily ?? $this->resolveYahooSymbol($isin, $ticker));
                if ($resolvedSymbol !== null && $resolvedSymbol !== '') {
                    if ($yahooSym === '' && $avanzaId === null && $avanzaFundId === null) {
                        $this->cacheResolvedPriceSymbol($gid, $resolvedSymbol);
                    }
                    $quote = $this->fetchYahooChartQuote($resolvedSymbol, $defaultCcy);
                }
            }

            // 3. Fonder (FUND): Yahoo Search/Chart -> Avanza Fond-API -> FT NAV (sista fallback)
            if ($quote === null && $assetType === 'FUND') {
                // 3a. Yahoo (befintlig symbol eller ISIN -> Yahoo Search med MUTUALFUND-prioritering)
                if ($this->isYahooEnabled()) {
                    $candidates = [];
                    $directFam = ($familySym !== '' && $avanzaId === null && $avanzaFundId === null)
                        ? self::convertSymbolToYahoo($familySym, $assetType, $ticker)
                        : null;
                    $directGa = ($yahooSym !== '' && self::extractAvanzaOrderbookId($yahooSym) === null && self::extractAvanzaFundOrderbookId($yahooSym) === null)
                        ? self::convertSymbolToYahoo($yahooSym, $assetType, $ticker)
                        : null;
                    foreach ([$directFam, $directGa] as $ds) {
                        if ($ds !== null && $ds !== '' && !in_array($ds, $candidates, true)) {
                            $candidates[] = $ds;
                        }
                    }
                    if ($candidates === [] && $isin !== '') {
                        $candidates = $this->resolveYahooFundCandidates($isin, $defaultCcy);
                    }
                    foreach ($candidates as $candSym) {
                        $qCand = $this->fetchYahooChartQuote($candSym, $defaultCcy);
                        if ($qCand !== null && DecimalMath::compare((string) $qCand['price'], '0', 6) > 0) {
                            $quote = $qCand;
                            if ($familySym === '' || $yahooSym === '') {
                                $this->cacheResolvedPriceSymbol($gid, $candSym);
                            }
                            if ($yahooSym === '') {
                                $yahooSym = $candSym;
                            }
                            if ($familySym === '') {
                                $familySym = $candSym;
                            }
                            break;
                        }
                    }
                }

                // 3b. Avanza Fond-API (fallback för svenska tjänstepensionsfonder med ISIN)
                if ($quote === null && $isin !== '') {
                    $foundAvanzaFundId = $this->resolveAvanzaFundOrderbookId($isin);
                    if ($foundAvanzaFundId !== null) {
                        $qAvz = $this->fetchAvanzaFundQuote($foundAvanzaFundId, $defaultCcy);
                        if ($qAvz !== null && DecimalMath::compare((string) $qAvz['price'], '0', 6) > 0) {
                            $quote = $qAvz;
                            $cachedSym = 'AVANZA_FUND:' . $foundAvanzaFundId;
                            if ($familySym === '' || $yahooSym === '') {
                                $this->cacheResolvedPriceSymbol($gid, $cachedSym);
                            }
                            if ($familySym === '') {
                                $familySym = $cachedSym;
                            }
                        }
                    }
                }
            }

            // 4. Financial Times tearsheet (primär för icke-FUND med ft_symbol, sista externa fallback för FUND)
            if ($quote === null && $this->isFtEnabled() && ($ftSym !== '' || $isin !== '')) {
                $targetFt = $ftSym !== '' ? $ftSym : ($isin . ':' . $defaultCcy);
                $quote = $this->fetchFtNavQuote($targetFt, $defaultCcy);
                if ($quote === null && $assetType === 'FUND' && $ftSym === '' && $isin !== '' && $defaultCcy !== 'SEK') {
                    $quote = $this->fetchFtNavQuote($isin . ':SEK', 'SEK');
                }
            }

            if ($quote !== null && DecimalMath::compare((string) $quote['price'], '0', 6) > 0) {
                $priceDate = $quote['date'] ?? $date;
                $this->upsertDailyPrice($gid, $priceDate, $quote['price'], $quote['currency'], $quote['source']);
                if ($priceDate !== $date) {
                    $this->upsertDailyPrice($gid, $date, $quote['price'], $quote['currency'], $quote['source']);
                }

                // Auto-backfill minst 1 års historik om kurshistoriken är tunn (< 200 dagar) så YTD/RSI har riktiga dagskurser
                // (hoppa över för FT_NAV eftersom Yahoo & Avanza redan provats utan historikträff i samma anrop)
                $backfillInserted = 0;
                if ($quote['source'] !== 'FT_NAV' && ($this->countPriceDays($gid) < 200 || $normalizedRange !== '1y')) {
                    $backfillInserted = $this->backfillHistoryForAsset(
                        $gid,
                        $familySym !== '' ? $familySym : ($yahooSym !== '' ? $yahooSym : null),
                        $defaultCcy,
                        $normalizedRange,
                        true
                    );
                }
                if ($backfillInserted === 0) {
                    $this->recalculateIndicatorsForAsset($gid, $priceDate);
                }

                $assetsSynced++;
                $details[] = [
                    'global_asset_id' => $gid,
                    'name'            => (string) $asset['name'],
                    'status'          => 'SYNCED',
                    'source'          => $quote['source'],
                    'price'           => $quote['price'],
                    'currency'        => $quote['currency'],
                ];
                continue;
            }

            // 4. Fallback till senaste kända giltiga daily_prices (> 0) eller Avanza/minPension position_snapshots
            $fallbackQuote = $this->findFallbackAssetPrice($gid);
            if ($fallbackQuote !== null && DecimalMath::compare((string) $fallbackQuote['price'], '0', 6) > 0) {
                $this->upsertDailyPrice($gid, $date, $fallbackQuote['price'], $fallbackQuote['currency'], 'FALLBACK_LAST_KNOWN');
                $this->recalculateIndicatorsForAsset($gid, $date);
                $assetsFallback++;
                $details[] = [
                    'global_asset_id' => $gid,
                    'name'            => (string) $asset['name'],
                    'status'          => 'FALLBACK',
                    'source'          => 'FALLBACK_LAST_KNOWN',
                    'price'           => $fallbackQuote['price'],
                    'currency'        => $fallbackQuote['currency'],
                ];
            } else {
                $assetsFailed++;
                $details[] = [
                    'global_asset_id' => $gid,
                    'name'            => (string) $asset['name'],
                    'status'          => 'NO_PRICE',
                ];
            }
        }

        return [
            'date'              => $date,
            'target_currencies' => $targetCurrencies,
            'fx_updated'        => $fxUpdated,
            'fx_fallback'       => $fxFallback,
            'fx_failed'         => $fxFailed,
            'assets_synced'     => $assetsSynced,
            'assets_fallback'   => $assetsFallback,
            'assets_failed'     => $assetsFailed,
            'assets_unmapped'   => $assetsUnmapped,
            'details'           => $details,
        ];
    }

    /**
     * Hämtar vilka global_assets som ska ingå i kurssynken.
     * När `$activeOnly = true` inkluderas enbart jämförelseindex (`OMXSPI`/`BENCHMARK`/`INDEX`)
     * samt tillgångar med minst en koppling i `family_assets` med status
     * `ACTIVE`, `WATCHLIST` eller `INDIRECT_HOLDING` hos en aktiv familj.
     *
     * @return list<array<string, mixed>>
     */
    private function loadSyncTargetAssets(bool $activeOnly = true): array
    {
        if (!$activeOnly || !CorporateActionEngine::hasTable($this->pdo, 'family_assets')) {
            return $this->pdo->query(
                'SELECT id, isin, ticker, yahoo_symbol, ft_symbol, name, asset_type, currency
                 FROM global_assets
                 WHERE is_active = 1
                 ORDER BY id ASC'
            )->fetchAll() ?: [];
        }

        $hasStatus = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status');
        $hasFamilies = CorporateActionEngine::hasTable($this->pdo, 'families');
        $hasFamilyActive = $hasFamilies && CorporateActionEngine::hasColumn($this->pdo, 'families', 'is_active');

        $joinFamily = $hasFamilyActive ? 'INNER JOIN families f ON f.id = fa.family_id' : '';
        $familyCond = $hasFamilyActive ? 'AND f.is_active = 1' : '';
        $statusCond = $hasStatus
            ? "fa.status IN ('ACTIVE', 'WATCHLIST', 'INDIRECT_HOLDING')"
            : 'fa.is_active = 1';

        $sql = "SELECT ga.id, ga.isin, ga.ticker, ga.yahoo_symbol, ga.ft_symbol, ga.name, ga.asset_type, ga.currency
                FROM global_assets ga
                WHERE ga.is_active = 1
                  AND (
                    UPPER(COALESCE(ga.asset_type, '')) IN ('BENCHMARK', 'INDEX', 'BENCHMARK_INDEX')
                    OR UPPER(COALESCE(ga.ticker, '')) = 'OMXSPI'
                    OR UPPER(COALESCE(ga.isin, '')) = 'SE0000744195'
                    OR EXISTS (
                        SELECT 1
                        FROM family_assets fa
                        {$joinFamily}
                        WHERE fa.global_asset_id = ga.id
                          {$familyCond}
                          AND {$statusCond}
                    )
                  )
                ORDER BY ga.id ASC";

        return $this->pdo->query($sql)->fetchAll() ?: [];
    }

    /**
     * Dynamisk valutalista: utgår från SYNC_CURRENCIES och lägger till alla 3-ställiga ISO-valutor (<> SEK)
     * från aktiva/bevakade/indirekta familjetillgångar och aktiva global_assets (t.ex. KRW, CHF, JPY, AUD).
     *
     * @return list<string>
     */
    public function resolveTargetCurrencies(): array
    {
        $set = [];
        foreach (self::SYNC_CURRENCIES as $c) {
            $set[$c] = true;
        }

        try {
            $hasStatus = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status');
            $sql = $hasStatus
                ? "SELECT DISTINCT UPPER(TRIM(currency)) AS ccy FROM family_assets WHERE status IN ('ACTIVE', 'WATCHLIST', 'INDIRECT_HOLDING') AND currency IS NOT NULL"
                : 'SELECT DISTINCT UPPER(TRIM(currency)) AS ccy FROM family_assets WHERE is_active = 1 AND currency IS NOT NULL';
            $stmt = $this->pdo->query($sql);
            if ($stmt !== false) {
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ccy) {
                    $code = strtoupper(trim((string) $ccy));
                    if ($code !== '' && $code !== 'SEK' && preg_match('/^[A-Z]{3}$/', $code) === 1) {
                        $set[$code] = true;
                    }
                }
            }
        } catch (Throwable) {
            // Ignorera om tabell saknas
        }

        try {
            $stmt = $this->pdo->query('SELECT DISTINCT UPPER(TRIM(currency)) AS ccy FROM global_assets WHERE is_active = 1 AND currency IS NOT NULL');
            if ($stmt !== false) {
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ccy) {
                    $code = strtoupper(trim((string) $ccy));
                    if ($code !== '' && $code !== 'SEK' && preg_match('/^[A-Z]{3}$/', $code) === 1) {
                        $set[$code] = true;
                    }
                }
            }
        } catch (Throwable) {
            // Ignorera
        }

        try {
            $stmt = $this->pdo->query('SELECT DISTINCT UPPER(TRIM(currency)) AS ccy FROM investment_transactions WHERE is_quarantined = 0 AND currency IS NOT NULL');
            if ($stmt !== false) {
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ccy) {
                    $code = strtoupper(trim((string) $ccy));
                    if ($code !== '' && $code !== 'SEK' && preg_match('/^[A-Z]{3}$/', $code) === 1) {
                        $set[$code] = true;
                    }
                }
            }
        } catch (Throwable) {
            // Ignorera om tabell saknas
        }

        $list = array_keys($set);
        sort($list, SORT_STRING);
        return $list;
    }

    public static function extractAvanzaOrderbookId(?string $symbol): ?string
    {
        if ($symbol === null || trim($symbol) === '') {
            return null;
        }
        return preg_match('/^AVANZA:(\d+)$/i', trim($symbol), $m) === 1 ? $m[1] : null;
    }

    public static function extractAvanzaFundOrderbookId(?string $symbol): ?string
    {
        if ($symbol === null || trim($symbol) === '') {
            return null;
        }
        return preg_match('/^AVANZA_FUND:(\d+)$/i', trim($symbol), $m) === 1 ? $m[1] : null;
    }

    private static function mapRangeToAvanzaPeriod(string $range): string
    {
        return match ($range) {
            '1y'    => 'one_year',
            '3y'    => 'three_years',
            '5y'    => 'five_years',
            default => 'three_months',
        };
    }

    public static function convertSymbolToYahoo(string $symbol, string $assetType = '', string $ticker = ''): ?string
    {
        $upperType = strtoupper(trim($assetType));
        $upperTicker = strtoupper(trim($ticker));
        if ($upperType === 'BENCHMARK' || $upperType === 'BENCHMARK_INDEX' || $upperTicker === 'OMXSPI') {
            return '^OMXSPI';
        }
        $s = trim($symbol);
        if ($s === '') {
            return null;
        }
        $u = strtoupper($s);
        if (in_array($u, ['^OMXSPI', 'OMXSPI', 'INDEXOMX:OMXSPI', 'INDEXNASDAQ:OMXSPI'], true)) {
            return '^OMXSPI';
        }
        if (self::extractAvanzaOrderbookId($s) !== null || self::extractAvanzaFundOrderbookId($s) !== null) {
            return null;
        }
        if (!str_contains($s, ':')) {
            return $s;
        }
        [$market, $code] = array_pad(explode(':', $s, 2), 2, '');
        $market = strtoupper(trim($market));
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        return match ($market) {
            'STO'            => $code . '.ST',
            'CPH'            => $code . '.CO',
            'AMS'            => $code . '.AS',
            'ETR', 'FRA'     => $code . '.DE',
            'KRX'            => $code . '.KS',
            'NASDAQ', 'NYSE' => $code,
            'INDEXOMX', 'INDEXNASDAQ' => strtoupper($code) === 'OMXSPI' ? '^OMXSPI' : ('^' . $code),
            default          => null,
        };
    }

    /**
     * Hämtar historiska stängningskurser (Avanza certifikat, Avanza fond-chart, Yahoo 3mo/1y/3y/5y
     * inkl. automatisk ISIN-uppslagning för FUND) och räknar om Wilder's RSI_14 + 1V/1M-indikatorer.
     */
    public function backfillHistoryForAsset(
        int $globalAssetId,
        ?string $priceSymbol = null,
        string $defaultCurrency = 'SEK',
        string $historyRange = '1y',
        bool $preserveExisting = false
    ): int {
        $range = self::normalizeHistoryRange($historyRange);
        $avanzaPeriod = self::mapRangeToAvanzaPeriod($range);

        $avanzaId = self::extractAvanzaOrderbookId($priceSymbol);
        $avanzaFundId = self::extractAvanzaFundOrderbookId($priceSymbol);
        $inserted = 0;
        $minDate = null;

        if ($avanzaId !== null) {
            $url = 'https://www.avanza.se/_api/price-chart/stock/' . rawurlencode($avanzaId) . '?timePeriod=' . $avanzaPeriod;
            $raw = ($this->httpGet)($url);
            $json = is_string($raw) ? json_decode($raw, true) : null;
            $ohlc = is_array($json['ohlc'] ?? null) ? $json['ohlc'] : [];
            foreach ($ohlc as $bar) {
                if (!is_array($bar) || !isset($bar['timestamp'], $bar['close']) || !is_numeric($bar['close']) || (float) $bar['close'] <= 0) {
                    continue;
                }
                $dt = date('Y-m-d', (int) floor(((float) $bar['timestamp']) / 1000));
                $price = DecimalMath::normalize((string) $bar['close'], 6);
                if ($this->upsertDailyPrice($globalAssetId, $dt, $price, $defaultCurrency, 'AVANZA_API', $preserveExisting)) {
                    $minDate = ($minDate === null || $dt < $minDate) ? $dt : $minDate;
                    $inserted++;
                }
            }
        } elseif ($avanzaFundId !== null) {
            $series = $this->fetchAvanzaFundSeries($avanzaFundId, $range, $defaultCurrency, $globalAssetId);
            foreach ($series['points'] as $pt) {
                if ($this->upsertDailyPrice($globalAssetId, $pt['date'], $pt['price'], $series['currency'], 'AVANZA_FUND', $preserveExisting)) {
                    $minDate = ($minDate === null || $pt['date'] < $minDate) ? $pt['date'] : $minDate;
                    $inserted++;
                }
            }
            if ($inserted > 0) {
                $this->cacheResolvedPriceSymbol($globalAssetId, 'AVANZA_FUND:' . $avanzaFundId);
            }
        } else {
            $stmt = $this->pdo->prepare('SELECT yahoo_symbol, isin, ticker, asset_type, currency FROM global_assets WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $globalAssetId]);
            $ga = $stmt->fetch() ?: [];
            $assetType = strtoupper(trim((string) ($ga['asset_type'] ?? '')));
            $isin = strtoupper(trim((string) ($ga['isin'] ?? '')));
            $ticker = strtoupper(trim((string) ($ga['ticker'] ?? '')));
            $gaYahoo = trim((string) ($ga['yahoo_symbol'] ?? ''));
            $effCcy = strtoupper(trim((string) ($ga['currency'] ?? $defaultCurrency))) ?: $defaultCurrency;

            if ($isin === '' && CorporateActionEngine::hasTable($this->pdo, 'family_assets')) {
                $faIsinStmt = $this->pdo->prepare(
                    "SELECT isin FROM family_assets WHERE global_asset_id = :gid AND isin IS NOT NULL AND TRIM(isin) <> '' LIMIT 1"
                );
                $faIsinStmt->execute([':gid' => $globalAssetId]);
                $faIsin = $faIsinStmt->fetchColumn();
                if (is_string($faIsin) && trim($faIsin) !== '') {
                    $isin = strtoupper(trim($faIsin));
                }
            }

            if ($assetType === 'FUND') {
                // Om global_assets.yahoo_symbol råkar lagra AVANZA_FUND:<id>
                $gaAvzFundId = self::extractAvanzaFundOrderbookId($gaYahoo);
                if ($gaAvzFundId !== null) {
                    $series = $this->fetchAvanzaFundSeries($gaAvzFundId, $range, $effCcy, $globalAssetId);
                    foreach ($series['points'] as $pt) {
                        if ($this->upsertDailyPrice($globalAssetId, $pt['date'], $pt['price'], $series['currency'], 'AVANZA_FUND', $preserveExisting)) {
                            $minDate = ($minDate === null || $pt['date'] < $minDate) ? $pt['date'] : $minDate;
                            $inserted++;
                        }
                    }
                } else {
                    // 1. Yahoo (explicit symbol eller automatisk ISIN -> Yahoo Search med MUTUALFUND-prioritering)
                    if ($this->isYahooEnabled()) {
                        $candidates = [];
                        $candidateSym = trim((string) ($priceSymbol ?: $gaYahoo));
                        $directSym = self::convertSymbolToYahoo($candidateSym, $assetType, $ticker);
                        if ($directSym !== null && $directSym !== '') {
                            $candidates[] = $directSym;
                        }
                        if ($isin !== '') {
                            foreach ($this->resolveYahooFundCandidates($isin, $effCcy) as $cSym) {
                                if (!in_array($cSym, $candidates, true)) {
                                    $candidates[] = $cSym;
                                }
                            }
                        }

                        foreach ($candidates as $candSym) {
                            $series = $this->fetchYahooChartSeries($candSym, $range, $effCcy);
                            if ($series['points'] === []) {
                                continue;
                            }
                            foreach ($series['points'] as $pt) {
                                if ($this->upsertDailyPrice($globalAssetId, $pt['date'], $pt['price'], $series['currency'], 'YAHOO', $preserveExisting)) {
                                    $minDate = ($minDate === null || $pt['date'] < $minDate) ? $pt['date'] : $minDate;
                                    $inserted++;
                                }
                            }
                            $this->cacheResolvedPriceSymbol($globalAssetId, $candSym);
                            break;
                        }
                    }

                    // 2. Fallback: Avanza Fond-API via ISIN om Yahoo saknar historik
                    if ($inserted === 0 && $isin !== '') {
                        $foundFundId = $this->resolveAvanzaFundOrderbookId($isin);
                        if ($foundFundId !== null) {
                            $series = $this->fetchAvanzaFundSeries($foundFundId, $range, $effCcy, $globalAssetId);
                            foreach ($series['points'] as $pt) {
                                if ($this->upsertDailyPrice($globalAssetId, $pt['date'], $pt['price'], $series['currency'], 'AVANZA_FUND', $preserveExisting)) {
                                    $minDate = ($minDate === null || $pt['date'] < $minDate) ? $pt['date'] : $minDate;
                                    $inserted++;
                                }
                            }
                            if ($inserted > 0) {
                                $this->cacheResolvedPriceSymbol($globalAssetId, 'AVANZA_FUND:' . $foundFundId);
                            }
                        }
                    }
                }
            } else {
                if (!$this->isYahooEnabled()) {
                    return 0;
                }
                $candidate = trim((string) ($priceSymbol ?: $gaYahoo));
                $ySym = self::convertSymbolToYahoo($candidate, $assetType, $ticker);
                if ($ySym === null || $ySym === '') {
                    $ySym = $this->resolveYahooSymbol($isin, $ticker);
                    if ($ySym !== null && $ySym !== '' && $gaYahoo === '') {
                        $this->cacheResolvedPriceSymbol($globalAssetId, $ySym);
                    }
                }
                if ($ySym === null || $ySym === '') {
                    return 0;
                }
                $series = $this->fetchYahooChartSeries($ySym, $range, $effCcy);
                foreach ($series['points'] as $pt) {
                    if ($this->upsertDailyPrice($globalAssetId, $pt['date'], $pt['price'], $series['currency'], 'YAHOO', $preserveExisting)) {
                        $minDate = ($minDate === null || $pt['date'] < $minDate) ? $pt['date'] : $minDate;
                        $inserted++;
                    }
                }
            }
        }

        if ($inserted > 0) {
            $this->recalculateIndicatorsForAsset($globalAssetId, $minDate);
        }

        return $inserted;
    }

    /**
     * Hämtar historiska dagliga valutakurser mot SEK från Yahoo Finance (t.ex. USDSEK=X).
     * Med preserveExisting = true skrivs aldrig befintliga riktiga kurser över.
     */
    public function backfillFxHistory(string $currency, string $historyRange = '1y', bool $preserveExisting = true): int
    {
        $ccy = strtoupper(trim($currency));
        if ($ccy === '' || $ccy === 'SEK' || preg_match('/^[A-Z]{3}$/', $ccy) !== 1) {
            return 0;
        }
        if (!$this->isYahooEnabled()) {
            return 0;
        }

        $range = self::normalizeHistoryRange($historyRange);
        $url = 'https://query1.finance.yahoo.com/v8/finance/chart/' . rawurlencode($ccy . 'SEK=X') . '?interval=1d&range=' . rawurlencode($range);
        $raw = ($this->httpGet)($url);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        $res = $json['chart']['result'][0] ?? null;
        if (!is_array($res)) {
            return 0;
        }

        $timestamps = is_array($res['timestamp'] ?? null) ? $res['timestamp'] : [];
        $closes = is_array($res['indicators']['quote'][0]['close'] ?? null) ? $res['indicators']['quote'][0]['close'] : [];
        $written = 0;

        foreach ($timestamps as $idx => $ts) {
            $c = $closes[$idx] ?? null;
            if (!is_numeric($ts) || !is_numeric($c) || (float) $c <= 0) {
                continue;
            }
            $dt = date('Y-m-d', (int) $ts);
            $rate = DecimalMath::normalize((string) $c, 6);
            if ($this->upsertFxRate($ccy, $dt, $rate, 'YAHOO_FX', $preserveExisting)) {
                $written++;
            }
        }

        return $written;
    }

    /**
     * Hämtar historiska kurser för FX, OMXSPI och familjens aktiva värdepapper utan att skriva över nyare kurser.
     *
     * @return array<string, mixed>
     */
    public function backfillMarketHistoryForFamily(int $familyId, string $historyRange = '1y', bool $preserveExisting = true): array
    {
        $range = self::normalizeHistoryRange($historyRange);
        $currencies = $this->resolveTargetCurrencies();
        $fxInserted = 0;
        $fxByCurrency = [];

        foreach ($currencies as $ccy) {
            $cnt = $this->backfillFxHistory($ccy, $range, $preserveExisting);
            $fxByCurrency[$ccy] = $cnt;
            $fxInserted += $cnt;
        }

        $omxInserted = 0;
        $omxIds = [];
        try {
            $omxStmt = $this->pdo->query(
                "SELECT id, yahoo_symbol, currency
                 FROM global_assets
                 WHERE (ticker = 'OMXSPI' OR isin = 'SE0000744195')
                 ORDER BY id ASC
                 LIMIT 1"
            );
            $omxRow = $omxStmt !== false ? $omxStmt->fetch() : false;
            if (is_array($omxRow)) {
                $omxId = (int) $omxRow['id'];
                $omxIds[$omxId] = true;
                $omxSym = trim((string) ($omxRow['yahoo_symbol'] ?? '^OMXSPI')) ?: '^OMXSPI';
                $omxInserted = $this->backfillHistoryForAsset(
                    $omxId,
                    $omxSym,
                    (string) ($omxRow['currency'] ?? 'SEK'),
                    $range,
                    $preserveExisting
                );
            }
        } catch (Throwable) {
            // Ignorera om global_assets saknas
        }

        $hasStatus = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status');
        $hasSym = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'price_symbol');
        $symCol = $hasSym ? 'fa.price_symbol' : 'NULL AS price_symbol';
        $statusFilter = $hasStatus
            ? "fa.status <> 'DELISTED_FROZEN'"
            : '(fa.is_active = 1 OR EXISTS (SELECT 1 FROM investment_transactions itx WHERE itx.family_id = fa.family_id AND itx.family_asset_id = fa.id AND itx.is_quarantined = 0))';

        $fundFilter = $hasSym
            ? "(fa.asset_type <> 'FUND' OR (ga.yahoo_symbol IS NOT NULL AND TRIM(ga.yahoo_symbol) <> '') OR (fa.price_symbol IS NOT NULL AND TRIM(fa.price_symbol) <> '') OR (ga.isin IS NOT NULL AND TRIM(ga.isin) <> '') OR (fa.isin IS NOT NULL AND TRIM(fa.isin) <> ''))"
            : "(fa.asset_type <> 'FUND' OR (ga.yahoo_symbol IS NOT NULL AND TRIM(ga.yahoo_symbol) <> '') OR (ga.isin IS NOT NULL AND TRIM(ga.isin) <> '') OR (fa.isin IS NOT NULL AND TRIM(fa.isin) <> ''))";

        $stmt = $this->pdo->prepare(
            "SELECT fa.id, fa.global_asset_id, fa.name, fa.currency, fa.asset_type, {$symCol}, ga.yahoo_symbol
             FROM family_assets fa
             LEFT JOIN global_assets ga ON ga.id = fa.global_asset_id
             WHERE fa.family_id = :fid
               AND fa.global_asset_id IS NOT NULL
               AND fa.parent_asset_id IS NULL
               AND fa.asset_type <> 'CORPORATE_ACTION_SUB'
               AND {$fundFilter}
               AND {$statusFilter}
             ORDER BY fa.id ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        $rows = $stmt->fetchAll() ?: [];

        $seenGids = $omxIds;
        $assetsProcessed = 0;
        $assetDaysInserted = 0;
        $details = [];

        foreach ($rows as $row) {
            $gid = (int) ($row['global_asset_id'] ?? 0);
            if ($gid <= 0 || isset($seenGids[$gid])) {
                continue;
            }
            $seenGids[$gid] = true;
            $sym = trim((string) ($row['price_symbol'] ?: ($row['yahoo_symbol'] ?? '')));
            $cnt = $this->backfillHistoryForAsset(
                $gid,
                $sym !== '' ? $sym : null,
                (string) ($row['currency'] ?? 'SEK'),
                $range,
                $preserveExisting
            );
            $assetsProcessed++;
            $assetDaysInserted += $cnt;
            $details[] = [
                'family_asset_id' => (int) $row['id'],
                'global_asset_id' => $gid,
                'name'            => (string) $row['name'],
                'inserted_days'   => $cnt,
            ];
        }

        $inKindWindows = $this->backfillInKindDepositDatesForFamily($familyId, $preserveExisting);

        return [
            'range'               => $range,
            'fx_currencies'       => $currencies,
            'fx_by_currency'      => $fxByCurrency,
            'fx_days_inserted'    => $fxInserted,
            'omxspi_days_inserted' => $omxInserted,
            'assets_processed'    => $assetsProcessed,
            'asset_days_inserted' => $assetDaysInserted,
            'details'             => $details,
            'in_kind_windows'     => $inKindWindows,
        ];
    }

    /**
     * Hämtar historiskt kursfönster (±$windowDays dagar runt $targetDate) från Yahoo Finance
     * med period1/period2 — t.ex. för externa värdepappersinbokningar från 2015–2022.
     */
    public function backfillHistoricalWindowForAsset(
        int $globalAssetId,
        string $targetDate,
        int $windowDays = 5,
        ?string $priceSymbol = null,
        string $defaultCurrency = 'SEK',
        bool $preserveExisting = true
    ): int {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($targetDate)) !== 1 || !$this->isYahooEnabled()) {
            return 0;
        }
        $targetTs = strtotime(trim($targetDate) . ' 12:00:00 UTC');
        if ($targetTs === false || $targetTs <= 0) {
            return 0;
        }
        $safeDays = max(1, min(30, $windowDays));
        $period1 = $targetTs - ($safeDays * 86400);
        $period2 = $targetTs + (($safeDays + 1) * 86400);

        $stmt = $this->pdo->prepare('SELECT yahoo_symbol, isin, ticker, asset_type, currency FROM global_assets WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $globalAssetId]);
        $ga = $stmt->fetch() ?: [];
        $candidate = trim((string) ($priceSymbol ?: ($ga['yahoo_symbol'] ?? '')));
        $ySym = self::convertSymbolToYahoo(
            $candidate,
            (string) ($ga['asset_type'] ?? ''),
            (string) ($ga['ticker'] ?? '')
        );
        if ($ySym === null || $ySym === '') {
            $ySym = $this->resolveYahooSymbol((string) ($ga['isin'] ?? ''), (string) ($ga['ticker'] ?? ''));
            if ($ySym !== null && $ySym !== '' && empty($ga['yahoo_symbol'])) {
                $this->pdo->prepare('UPDATE global_assets SET yahoo_symbol = :sym WHERE id = :id')
                    ->execute([':sym' => $ySym, ':id' => $globalAssetId]);
            }
        }
        if ($ySym === null || $ySym === '') {
            return 0;
        }

        $url = 'https://query1.finance.yahoo.com/v8/finance/chart/' . rawurlencode($ySym)
            . '?interval=1d&period1=' . $period1 . '&period2=' . $period2;
        $raw = ($this->httpGet)($url);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        $res = $json['chart']['result'][0] ?? null;
        if (!is_array($res)) {
            return 0;
        }

        $ccy = strtoupper(trim((string) ($res['meta']['currency'] ?? $ga['currency'] ?? $defaultCurrency))) ?: $defaultCurrency;
        $timestamps = is_array($res['timestamp'] ?? null) ? $res['timestamp'] : [];
        $closes = is_array($res['indicators']['quote'][0]['close'] ?? null) ? $res['indicators']['quote'][0]['close'] : [];
        $inserted = 0;

        foreach ($timestamps as $idx => $ts) {
            $c = $closes[$idx] ?? null;
            if (!is_numeric($ts) || !is_numeric($c) || (float) $c <= 0) {
                continue;
            }
            $dt = date('Y-m-d', (int) $ts);
            $price = DecimalMath::normalize((string) $c, 6);
            if ($this->upsertDailyPrice($globalAssetId, $dt, $price, mb_substr($ccy, 0, 3), 'YAHOO', $preserveExisting)) {
                $inserted++;
            }
        }

        return $inserted;
    }

    /**
     * Hämtar historiskt FX-fönster (±$windowDays dagar runt $targetDate) från Yahoo Finance ({CCY}SEK=X).
     */
    public function backfillFxWindow(
        string $currency,
        string $targetDate,
        int $windowDays = 5,
        bool $preserveExisting = true
    ): int {
        $ccy = strtoupper(trim($currency));
        if ($ccy === '' || $ccy === 'SEK' || preg_match('/^[A-Z]{3}$/', $ccy) !== 1) {
            return 0;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($targetDate)) !== 1 || !$this->isYahooEnabled()) {
            return 0;
        }
        $targetTs = strtotime(trim($targetDate) . ' 12:00:00 UTC');
        if ($targetTs === false || $targetTs <= 0) {
            return 0;
        }
        $safeDays = max(1, min(30, $windowDays));
        $period1 = $targetTs - ($safeDays * 86400);
        $period2 = $targetTs + (($safeDays + 1) * 86400);

        $url = 'https://query1.finance.yahoo.com/v8/finance/chart/' . rawurlencode($ccy . 'SEK=X')
            . '?interval=1d&period1=' . $period1 . '&period2=' . $period2;
        $raw = ($this->httpGet)($url);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        $res = $json['chart']['result'][0] ?? null;
        if (!is_array($res)) {
            return 0;
        }

        $timestamps = is_array($res['timestamp'] ?? null) ? $res['timestamp'] : [];
        $closes = is_array($res['indicators']['quote'][0]['close'] ?? null) ? $res['indicators']['quote'][0]['close'] : [];
        $written = 0;

        foreach ($timestamps as $idx => $ts) {
            $c = $closes[$idx] ?? null;
            if (!is_numeric($ts) || !is_numeric($c) || (float) $c <= 0) {
                continue;
            }
            $dt = date('Y-m-d', (int) $ts);
            $rate = DecimalMath::normalize((string) $c, 6);
            if ($this->upsertFxRate($ccy, $dt, $rate, 'YAHOO_FX', $preserveExisting)) {
                $written++;
            }
        }

        return $written;
    }

    /**
     * Skannar familjens externa värdepappersinsättningar utan manuellt anskaffningsvärde
     * och hämtar saknade historiska kurser/FX-fönster ([d-7d, d+5d]) via Yahoo period1/period2.
     *
     * @return array{deposits_checked: int, windows_fetched: int, prices_inserted: int, fx_inserted: int}
     */
    public function backfillInKindDepositDatesForFamily(int $familyId, bool $preserveExisting = true): array
    {
        if (
            !CorporateActionEngine::hasTable($this->pdo, 'investment_transactions')
            || !CorporateActionEngine::hasTable($this->pdo, 'family_assets')
            || !CorporateActionEngine::hasTable($this->pdo, 'daily_prices')
        ) {
            return ['deposits_checked' => 0, 'windows_fetched' => 0, 'prices_inserted' => 0, 'fx_inserted' => 0];
        }

        $hasManualCb = CorporateActionEngine::hasColumn($this->pdo, 'investment_transactions', 'manual_cost_basis_sek');
        $manualCol = $hasManualCb ? 'it.manual_cost_basis_sek' : 'NULL AS manual_cost_basis_sek';
        $hasSym = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'price_symbol');
        $symCol = $hasSym ? 'fa.price_symbol' : 'NULL AS price_symbol';

        $stmt = $this->pdo->prepare(
            "SELECT it.id, it.account_id, it.family_asset_id, it.transaction_date, it.broker_type_raw,
                    it.canonical_behavior_code, it.quantity, it.amount_sek, it.currency, {$manualCol},
                    fa.global_asset_id, fa.asset_type, fa.name AS asset_name, fa.isin AS asset_isin,
                    fa.parent_asset_id, fa.currency AS asset_currency, {$symCol}, ga.yahoo_symbol
             FROM investment_transactions it
             LEFT JOIN family_assets fa ON fa.id = it.family_asset_id AND fa.family_id = it.family_id
             LEFT JOIN global_assets ga ON ga.id = fa.global_asset_id
             WHERE it.family_id = :fid AND it.is_quarantined = 0
             ORDER BY it.transaction_date ASC, it.id ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        $allTxs = $stmt->fetchAll() ?: [];

        $sameDay = [];
        foreach ($allTxs as $r) {
            $sameDay[((int) $r['account_id']) . '|' . (string) $r['transaction_date']][] = $r;
        }

        $depositsChecked = 0;
        $windowsFetched = 0;
        $pricesInserted = 0;
        $fxInserted = 0;
        $seenAssetDates = [];
        $seenFxDates = [];

        $chkPriceStmt = $this->pdo->prepare(
            'SELECT id FROM daily_prices WHERE global_asset_id = :gid AND price_date >= :dfrom AND price_date <= :dto AND (close_price + 0) > 0 LIMIT 1'
        );
        $chkFxStmt = $this->pdo->prepare(
            "SELECT id FROM fx_rates WHERE base_currency = :ccy AND quote_currency = 'SEK' AND rate_date >= :dfrom AND rate_date <= :dto AND (rate + 0) > 0 LIMIT 1"
        );

        foreach ($allTxs as $tx) {
            $hasManual = $tx['manual_cost_basis_sek'] !== null && trim((string) $tx['manual_cost_basis_sek']) !== '';
            if ($hasManual) {
                continue;
            }
            $isSub = (strtoupper((string) ($tx['asset_type'] ?? '')) === 'CORPORATE_ACTION_SUB')
                || ($tx['parent_asset_id'] !== null && (
                    CorporateActionEngine::isCorporateActionSubName((string) ($tx['asset_name'] ?? ''))
                    || CorporateActionEngine::isCorporateActionSubName((string) ($tx['broker_type_raw'] ?? ''))
                    || CorporateActionEngine::isCorporateActionSubIsin((string) ($tx['asset_isin'] ?? ''))
                ));
            $dt = (string) ($tx['transaction_date'] ?? '');
            $pool = $sameDay[((int) $tx['account_id']) . '|' . $dt] ?? [];
            if (!CorporateActionEngine::isExternalInKindDeposit($tx, $pool, $isSub)) {
                continue;
            }
            $depositsChecked++;
            $gid = $tx['global_asset_id'] !== null ? (int) $tx['global_asset_id'] : 0;
            $ts = strtotime($dt . ' 12:00:00 UTC');
            if ($gid <= 0 || $ts === false) {
                continue;
            }
            $dFrom = date('Y-m-d', $ts - 7 * 86400);
            $dTo = date('Y-m-d', $ts + 5 * 86400);
            $ccy = strtoupper(trim((string) ($tx['asset_currency'] ?? $tx['currency'] ?? 'SEK'))) ?: 'SEK';

            $aKey = $gid . '|' . $dt;
            if (!isset($seenAssetDates[$aKey])) {
                $seenAssetDates[$aKey] = true;
                $chkPriceStmt->execute([':gid' => $gid, ':dfrom' => $dFrom, ':dto' => $dTo]);
                if ($chkPriceStmt->fetchColumn() === false) {
                    $sym = trim((string) ($tx['price_symbol'] ?: ($tx['yahoo_symbol'] ?? '')));
                    $pricesInserted += $this->backfillHistoricalWindowForAsset(
                        $gid,
                        $dt,
                        5,
                        $sym !== '' ? $sym : null,
                        $ccy,
                        $preserveExisting
                    );
                    $windowsFetched++;
                }
            }

            if ($ccy !== 'SEK' && CorporateActionEngine::hasTable($this->pdo, 'fx_rates')) {
                $fKey = $ccy . '|' . $dt;
                if (!isset($seenFxDates[$fKey])) {
                    $seenFxDates[$fKey] = true;
                    $chkFxStmt->execute([':ccy' => $ccy, ':dfrom' => $dFrom, ':dto' => $dTo]);
                    if ($chkFxStmt->fetchColumn() === false) {
                        $fxInserted += $this->backfillFxWindow($ccy, $dt, 5, $preserveExisting);
                    }
                }
            }
        }

        return [
            'deposits_checked' => $depositsChecked,
            'windows_fetched'  => $windowsFetched,
            'prices_inserted'  => $pricesInserted,
            'fx_inserted'      => $fxInserted,
        ];
    }

    /**
     * Deterministisk beräkning av Wilder's RSI(14) och helgsäker 1V (<= T-7d) / 1M (<= T-30d)
     * med DecimalMath (bcmath). Kräver minst 15 kursdagar för RSI(14).
     */
    public function recalculateIndicatorsForAsset(int $globalAssetId, ?string $minTouchedDate = null): int
    {
        if (
            !CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'rsi_14')
            || !CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'change_1v_pct')
            || !CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'change_1m_pct')
        ) {
            return 0;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, price_date, close_price
             FROM daily_prices
             WHERE global_asset_id = :gid AND (close_price + 0) > 0
             ORDER BY price_date ASC'
        );
        $stmt->execute([':gid' => $globalAssetId]);
        $series = $stmt->fetchAll();
        $count = count($series);
        if ($count === 0) {
            return 0;
        }

        $updStmt = $this->pdo->prepare(
            'UPDATE daily_prices SET rsi_14 = :rsi14, change_1v_pct = :chg1v, change_1m_pct = :chg1m WHERE id = :id'
        );

        $period = 14;
        $scale = 8;
        $sumGain = '0.00000000';
        $sumLoss = '0.00000000';
        $avgGain = null;
        $avgLoss = null;
        $updated = 0;

        $norm = [];
        foreach ($series as $row) {
            $norm[] = [
                'id'    => (int) $row['id'],
                'date'  => (string) $row['price_date'],
                'close' => DecimalMath::normalize((string) $row['close_price'], 6),
            ];
        }

        for ($i = 0; $i < $count; $i++) {
            $curr = $norm[$i];
            $rsiValue = null;

            if ($i > 0) {
                $delta = DecimalMath::sub($curr['close'], $norm[$i - 1]['close'], $scale);
                $gain = DecimalMath::compare($delta, '0', $scale) > 0 ? $delta : '0.00000000';
                $loss = DecimalMath::compare($delta, '0', $scale) < 0 ? DecimalMath::abs($delta, $scale) : '0.00000000';

                if ($i < $period) {
                    $sumGain = DecimalMath::add($sumGain, $gain, $scale);
                    $sumLoss = DecimalMath::add($sumLoss, $loss, $scale);
                } elseif ($i === $period) {
                    // 15:e kursdagen (14:e förändringen): initial Wilder SMA-seed
                    $sumGain = DecimalMath::add($sumGain, $gain, $scale);
                    $sumLoss = DecimalMath::add($sumLoss, $loss, $scale);
                    $avgGain = DecimalMath::div($sumGain, '14', $scale);
                    $avgLoss = DecimalMath::div($sumLoss, '14', $scale);
                } else {
                    $avgGain = DecimalMath::div(
                        DecimalMath::add(DecimalMath::mul((string) $avgGain, '13', $scale), $gain, $scale),
                        '14',
                        $scale
                    );
                    $avgLoss = DecimalMath::div(
                        DecimalMath::add(DecimalMath::mul((string) $avgLoss, '13', $scale), $loss, $scale),
                        '14',
                        $scale
                    );
                }

                if ($i >= $period && $avgGain !== null && $avgLoss !== null) {
                    $gZero = DecimalMath::compare($avgGain, '0', $scale) === 0;
                    $lZero = DecimalMath::compare($avgLoss, '0', $scale) === 0;
                    if ($gZero && $lZero) {
                        $rsiValue = '50.00';
                    } elseif ($lZero) {
                        $rsiValue = '100.00';
                    } elseif ($gZero) {
                        $rsiValue = '0.00';
                    } else {
                        $rs = DecimalMath::div($avgGain, $avgLoss, $scale);
                        $denom = DecimalMath::add('1', $rs, $scale);
                        $rsiRaw = DecimalMath::sub('100', DecimalMath::div('100', $denom, $scale), 2);
                        if (DecimalMath::compare($rsiRaw, '0.00', 2) < 0) {
                            $rsiRaw = '0.00';
                        } elseif (DecimalMath::compare($rsiRaw, '100.00', 2) > 0) {
                            $rsiRaw = '100.00';
                        }
                        $rsiValue = $rsiRaw;
                    }
                }
            }

            if ($minTouchedDate === null || $curr['date'] >= $minTouchedDate) {
                $chg1v = self::computeLookbackPct($norm, $i, 7);
                $chg1m = self::computeLookbackPct($norm, $i, 30);
                $updStmt->execute([
                    ':rsi14' => $rsiValue,
                    ':chg1v' => $chg1v,
                    ':chg1m' => $chg1m,
                    ':id'    => $curr['id'],
                ]);
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * @param list<array{id: int, date: string, close: string}> $series
     */
    private static function computeLookbackPct(array $series, int $currentIndex, int $daysBack): ?string
    {
        if ($currentIndex <= 0) {
            return null;
        }
        try {
            $targetDate = (new DateTimeImmutable($series[$currentIndex]['date']))
                ->modify("-{$daysBack} days")
                ->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }

        $refClose = null;
        for ($j = $currentIndex - 1; $j >= 0; $j--) {
            if ($series[$j]['date'] <= $targetDate) {
                $refClose = $series[$j]['close'];
                break;
            }
        }
        if ($refClose === null || DecimalMath::compare($refClose, '0', 6) <= 0) {
            return null;
        }

        $pct = DecimalMath::mul(
            DecimalMath::div(DecimalMath::sub($series[$currentIndex]['close'], $refClose, 8), $refClose, 8),
            '100',
            2
        );
        if (DecimalMath::compare($pct, '9999.99', 2) > 0) {
            return '9999.99';
        }
        if (DecimalMath::compare($pct, '-9999.99', 2) < 0) {
            return '-9999.99';
        }
        return $pct;
    }

    /**
     * Slår upp fondkandidater via Yahoo Finance Search API på ISIN.
     * Prioriterar MUTUALFUND, .ST-suffix och matchande valuta.
     *
     * @return list<string>
     */
    private function resolveYahooFundCandidates(string $isin, string $defaultCurrency = 'SEK'): array
    {
        $cleanIsin = strtoupper(trim($isin));
        if ($cleanIsin === '' || !$this->isYahooEnabled()) {
            return [];
        }

        $url = 'https://query1.finance.yahoo.com/v1/finance/search?q=' . rawurlencode($cleanIsin) . '&quotesCount=5&newsCount=0';
        $raw = ($this->httpGet)($url);
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $json = json_decode($raw, true);
        $quotes = is_array($json['quotes'] ?? null) ? $json['quotes'] : [];
        if ($quotes === []) {
            return [];
        }

        $targetCcy = strtoupper(trim($defaultCurrency)) ?: 'SEK';
        $scored = [];
        foreach ($quotes as $idx => $q) {
            if (!is_array($q)) {
                continue;
            }
            $sym = trim((string) ($q['symbol'] ?? ''));
            if ($sym === '') {
                continue;
            }
            $qType = strtoupper(trim((string) ($q['quoteType'] ?? '')));
            if ($qType === 'OPTION') {
                continue;
            }
            $score = 0;
            if ($qType === 'MUTUALFUND') {
                $score += 100;
            } elseif ($qType === 'ETF') {
                $score += 40;
            }
            $upperSym = strtoupper($sym);
            $exch = strtoupper(trim((string) ($q['exchange'] ?? '')));
            if (str_ends_with($upperSym, '.ST')) {
                $score += 30;
            }
            $qCcy = strtoupper(trim((string) ($q['currency'] ?? '')));
            if ($qCcy === $targetCcy || ($targetCcy === 'SEK' && (str_ends_with($upperSym, '.ST') || $exch === 'STO'))) {
                $score += 20;
            }
            if (($q['isYahooFinance'] ?? false) === true) {
                $score += 10;
            }
            $scored[] = ['symbol' => $sym, 'score' => $score, 'idx' => $idx];
        }

        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            return $a['idx'] <=> $b['idx'];
        });

        $out = [];
        foreach ($scored as $row) {
            if (!in_array($row['symbol'], $out, true)) {
                $out[] = $row['symbol'];
            }
            if (count($out) >= 3) {
                break;
            }
        }
        return $out;
    }

    /**
     * Cachar automatiskt framtagen kurssymbol i global_assets och family_assets endast om fältet är tomt.
     */
    private function cacheResolvedPriceSymbol(int $globalAssetId, string $symbol): void
    {
        $clean = trim($symbol);
        if ($globalAssetId <= 0 || $clean === '') {
            return;
        }
        try {
            $this->pdo->prepare(
                "UPDATE global_assets SET yahoo_symbol = :sym WHERE id = :gid AND (yahoo_symbol IS NULL OR TRIM(yahoo_symbol) = '')"
            )->execute([
                ':sym' => mb_substr($clean, 0, 32),
                ':gid' => $globalAssetId,
            ]);
        } catch (Throwable) {
            // Ignorera vid ev. schemaskillnad
        }
        try {
            if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'price_symbol')) {
                $this->pdo->prepare(
                    "UPDATE family_assets SET price_symbol = :sym WHERE global_asset_id = :gid AND (price_symbol IS NULL OR TRIM(price_symbol) = '')"
                )->execute([
                    ':sym' => mb_substr($clean, 0, 64),
                    ':gid' => $globalAssetId,
                ]);
            }
        } catch (Throwable) {
            // Ignorera vid ev. schemaskillnad
        }
    }

    /**
     * Hämtar historisk daglig kursserie från Yahoo Chart API (enbart kurser > 0).
     *
     * @return array{currency: string, points: list<array{date: string, price: string}>}
     */
    private function fetchYahooChartSeries(string $symbol, string $range, string $defaultCurrency): array
    {
        $url = 'https://query1.finance.yahoo.com/v8/finance/chart/' . rawurlencode($symbol) . '?interval=1d&range=' . rawurlencode($range);
        $raw = ($this->httpGet)($url);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        $res = $json['chart']['result'][0] ?? null;
        if (!is_array($res)) {
            return ['currency' => $defaultCurrency, 'points' => []];
        }

        $ccy = strtoupper(trim((string) ($res['meta']['currency'] ?? $defaultCurrency))) ?: $defaultCurrency;
        $ccy = mb_substr($ccy, 0, 3);
        $timestamps = is_array($res['timestamp'] ?? null) ? $res['timestamp'] : [];
        $closes = is_array($res['indicators']['quote'][0]['close'] ?? null) ? $res['indicators']['quote'][0]['close'] : [];

        $points = [];
        foreach ($timestamps as $idx => $ts) {
            $c = $closes[$idx] ?? null;
            if (!is_numeric($ts) || !is_numeric($c) || (float) $c <= 0) {
                continue;
            }
            $dt = date('Y-m-d', (int) $ts);
            $price = DecimalMath::normalize((string) $c, 6);
            if (DecimalMath::compare($price, '0', 6) > 0) {
                $points[] = ['date' => $dt, 'price' => $price];
            }
        }

        return ['currency' => $ccy, 'points' => $points];
    }

    /**
     * Slår upp Avanza orderbookId för en fond (FUND) via ISIN.
     */
    private function resolveAvanzaFundOrderbookId(string $isin): ?string
    {
        $cleanIsin = strtoupper(trim($isin));
        if ($cleanIsin === '') {
            return null;
        }

        $url = 'https://www.avanza.se/_api/search/global-search/global-search-template?query=' . rawurlencode($cleanIsin);
        $raw = ($this->httpGet)($url);
        if (is_string($raw) && $raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $found = $this->extractAvanzaFundIdFromSearchJson($json, $cleanIsin);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        // POST-fallback enbart vid skarp cURL-körning (aldrig i mockade CLI-tester)
        if ($this->usesDefaultHttp) {
            $postRaw = $this->defaultCurlPostJson(
                'https://www.avanza.se/_api/search/filtered-search',
                [
                    'query'        => $cleanIsin,
                    'searchFilter' => ['types' => ['FUND']],
                    'pagination'   => ['from' => 0, 'size' => 5],
                ]
            );
            if (is_string($postRaw) && $postRaw !== '') {
                $json = json_decode($postRaw, true);
                if (is_array($json)) {
                    return $this->extractAvanzaFundIdFromSearchJson($json, $cleanIsin);
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $json
     */
    private function extractAvanzaFundIdFromSearchJson(array $json, string $isin): ?string
    {
        $pool = [];
        if (is_array($json['hits'] ?? null)) {
            foreach ($json['hits'] as $h) {
                if (is_array($h)) {
                    $pool[] = $h;
                }
            }
        }
        if (is_array($json['resultGroups'] ?? null)) {
            foreach ($json['resultGroups'] as $grp) {
                if (!is_array($grp) || !is_array($grp['hits'] ?? null)) {
                    continue;
                }
                $grpType = strtoupper(trim((string) ($grp['instrumentType'] ?? $grp['type'] ?? '')));
                foreach ($grp['hits'] as $h) {
                    if (is_array($h)) {
                        if ($grpType !== '' && !isset($h['instrumentType']) && !isset($h['type'])) {
                            $h['instrumentType'] = $grpType;
                        }
                        $pool[] = $h;
                    }
                }
            }
        }

        $fallbackId = null;
        foreach ($pool as $hit) {
            $type = strtoupper(trim((string) ($hit['type'] ?? $hit['instrumentType'] ?? '')));
            if ($type !== 'FUND') {
                continue;
            }
            $rawId = $hit['orderBookId']
                ?? $hit['orderbookId']
                ?? $hit['id']
                ?? ($hit['link']['orderBookId'] ?? null)
                ?? ($hit['link']['orderbookId'] ?? null);
            $idStr = trim((string) ($rawId ?? ''));
            if ($idStr === '' || !ctype_digit($idStr)) {
                continue;
            }
            $hitIsin = strtoupper(trim((string) ($hit['isin'] ?? '')));
            if ($hitIsin !== '' && $hitIsin === $isin) {
                return $idStr;
            }
            if ($fallbackId === null) {
                $fallbackId = $idStr;
            }
        }

        return $fallbackId;
    }

    /**
     * Hämtar aktuell NAV-kurs och valuta från Avanzas fund-guide-endpoint.
     *
     * @return array{price: string, currency: string, date: ?string}|null
     */
    private function fetchAvanzaFundGuide(string $orderbookId, string $defaultCurrency): ?array
    {
        $url = 'https://www.avanza.se/_api/fund-guide/guide/' . rawurlencode($orderbookId);
        $raw = ($this->httpGet)($url);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return null;
        }
        $nav = $json['nav'] ?? ($json['quote']['last'] ?? null);
        if (!is_numeric($nav) || (float) $nav <= 0) {
            return null;
        }
        $price = DecimalMath::normalize((string) $nav, 6);
        if (DecimalMath::compare($price, '0', 6) <= 0) {
            return null;
        }
        $ccy = strtoupper(trim((string) ($json['currency'] ?? $json['listing']['currency'] ?? $defaultCurrency))) ?: $defaultCurrency;
        $navDate = null;
        $rawDate = $json['navLastUpdated'] ?? $json['navDate'] ?? null;
        if (is_string($rawDate) && preg_match('/^(\d{4}-\d{2}-\d{2})/', trim($rawDate), $dm) === 1) {
            $navDate = $dm[1];
        }
        return [
            'price'    => $price,
            'currency' => mb_substr($ccy, 0, 3),
            'date'     => $navDate,
        ];
    }

    /**
     * @return array{price: string, currency: string, source: string, date: ?string}|null
     */
    private function fetchAvanzaFundQuote(string $orderbookId, string $defaultCurrency): ?array
    {
        $guide = $this->fetchAvanzaFundGuide($orderbookId, $defaultCurrency);
        if ($guide !== null) {
            return [
                'price'    => $guide['price'],
                'currency' => $guide['currency'],
                'source'   => 'AVANZA_FUND',
                'date'     => $guide['date'] ?? date('Y-m-d'),
            ];
        }

        // Fallback: om fund-guide/guide saknar kurs, prova senaste punkt i direkt NAV-serie
        $series = $this->fetchAvanzaFundSeries($orderbookId, '3mo', $defaultCurrency, null);
        if ($series['points'] !== []) {
            $last = $series['points'][count($series['points']) - 1];
            if (DecimalMath::compare($last['price'], '0', 6) > 0) {
                return [
                    'price'    => $last['price'],
                    'currency' => $series['currency'],
                    'source'   => 'AVANZA_FUND',
                    'date'     => $last['date'],
                ];
            }
        }

        return null;
    }

    /**
     * Hämtar historisk NAV-serie från Avanzas fond-chart-endpoint.
     * Hanterar både direkta NAV-värden och kumulativ procentutveckling (ankrad mot fund-guide NAV via bcmath).
     *
     * @return array{currency: string, points: list<array{date: string, price: string}>}
     */
    private function fetchAvanzaFundSeries(
        string $orderbookId,
        string $range,
        string $defaultCurrency,
        ?int $globalAssetId = null
    ): array {
        $period = self::mapRangeToAvanzaPeriod($range);
        $url = 'https://www.avanza.se/_api/fund-guide/chart/' . rawurlencode($orderbookId) . '/' . $period;
        $raw = ($this->httpGet)($url);
        if (!is_string($raw) || $raw === '') {
            return ['currency' => $defaultCurrency, 'points' => []];
        }
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return ['currency' => $defaultCurrency, 'points' => []];
        }

        $rows = [];
        if (is_array($json['dataSerie'] ?? null)) {
            $rows = $json['dataSerie'];
        } elseif (is_array($json['ohlc'] ?? null)) {
            $rows = $json['ohlc'];
        }
        if ($rows === []) {
            return ['currency' => $defaultCurrency, 'points' => []];
        }

        $ccy = strtoupper(trim((string) ($json['currency'] ?? $defaultCurrency))) ?: $defaultCurrency;
        $ccy = mb_substr($ccy, 0, 3);

        $rawPoints = [];
        $usedYKey = false;
        $hasNonPositive = false;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $tsRaw = $row['timestamp'] ?? $row['x'] ?? null;
            if (!is_numeric($tsRaw)) {
                continue;
            }
            $tsNum = (float) $tsRaw;
            $tsSec = $tsNum > 10000000000 ? (int) floor($tsNum / 1000) : (int) floor($tsNum);
            if ($tsSec <= 0) {
                continue;
            }
            $val = null;
            if (array_key_exists('nav', $row) && is_numeric($row['nav'])) {
                $val = (string) $row['nav'];
            } elseif (array_key_exists('close', $row) && is_numeric($row['close'])) {
                $val = (string) $row['close'];
            } elseif (array_key_exists('value', $row) && is_numeric($row['value'])) {
                $val = (string) $row['value'];
            } elseif (array_key_exists('y', $row) && is_numeric($row['y'])) {
                $val = (string) $row['y'];
                $usedYKey = true;
            }
            if ($val === null) {
                continue;
            }
            $normVal = DecimalMath::normalize($val, 8);
            if (DecimalMath::compare($normVal, '0', 8) <= 0) {
                $hasNonPositive = true;
            }
            $rawPoints[] = [
                'date' => date('Y-m-d', $tsSec),
                'val'  => $normVal,
            ];
        }

        if ($rawPoints === []) {
            return ['currency' => $ccy, 'points' => []];
        }

        $firstVal = $rawPoints[0]['val'];
        $looksLikePercentage = $usedYKey && ($hasNonPositive || DecimalMath::compare(DecimalMath::abs($firstVal, 8), '0.0001', 8) < 0);

        $points = [];
        if ($looksLikePercentage) {
            $anchor = $this->fetchAvanzaFundGuide($orderbookId, $ccy);
            if ($anchor === null && $globalAssetId !== null) {
                $fb = $this->findFallbackAssetPrice($globalAssetId);
                if ($fb !== null && DecimalMath::compare($fb['price'], '0', 6) > 0) {
                    $anchor = ['price' => $fb['price'], 'currency' => $fb['currency'], 'date' => null];
                }
            }
            if ($anchor === null || DecimalMath::compare($anchor['price'], '0', 6) <= 0) {
                return ['currency' => $ccy, 'points' => []];
            }
            $ccy = $anchor['currency'] !== '' ? $anchor['currency'] : $ccy;
            $latestNav = DecimalMath::normalize($anchor['price'], 8);
            $lastPct = $rawPoints[count($rawPoints) - 1]['val'];
            $factorLast = DecimalMath::add('1', DecimalMath::div($lastPct, '100', 8), 8);
            if (DecimalMath::compare($factorLast, '0', 8) <= 0) {
                return ['currency' => $ccy, 'points' => []];
            }
            $baseNav = DecimalMath::div($latestNav, $factorLast, 8);
            foreach ($rawPoints as $rp) {
                $factorT = DecimalMath::add('1', DecimalMath::div($rp['val'], '100', 8), 8);
                if (DecimalMath::compare($factorT, '0', 8) <= 0) {
                    continue;
                }
                $navT = DecimalMath::normalize(DecimalMath::mul($baseNav, $factorT, 8), 6);
                if (DecimalMath::compare($navT, '0', 6) > 0) {
                    $points[] = ['date' => $rp['date'], 'price' => $navT];
                }
            }
        } else {
            foreach ($rawPoints as $rp) {
                if (DecimalMath::compare($rp['val'], '0', 8) <= 0) {
                    continue;
                }
                $navT = DecimalMath::normalize($rp['val'], 6);
                if (DecimalMath::compare($navT, '0', 6) > 0) {
                    $points[] = ['date' => $rp['date'], 'price' => $navT];
                }
            }
        }

        return ['currency' => $ccy, 'points' => $points];
    }

    /**
     * Hämtar live-kurs för Avanza-certifikat via publik JSON-endpoint (AVANZA:<orderbookId>).
     *
     * @return array{price: string, currency: string, source: string, date: ?string}|null
     */
    private function fetchAvanzaCertificateQuote(string $orderbookId, string $defaultCurrency): ?array
    {
        $url = 'https://www.avanza.se/_api/market-guide/certificate/' . rawurlencode($orderbookId);
        $raw = ($this->httpGet)($url);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $json = json_decode($raw, true);
        $q = is_array($json['quote'] ?? null) ? $json['quote'] : null;
        if ($q === null) {
            return null;
        }
        $val = $q['last'] ?? $q['buy'] ?? $q['previousClosingPrice'] ?? null;
        if (!is_numeric($val) || (float) $val <= 0) {
            return null;
        }
        $ccy = strtoupper(trim((string) ($json['listing']['currency'] ?? $defaultCurrency))) ?: $defaultCurrency;
        return [
            'price'    => DecimalMath::normalize((string) $val, 6),
            'currency' => mb_substr($ccy, 0, 3),
            'source'   => 'AVANZA_API',
            'date'     => date('Y-m-d'),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function loadFamilyPriceSymbolsByGlobalId(): array
    {
        if (!CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'price_symbol')) {
            return [];
        }
        $map = [];
        try {
            $hasStatus = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status');
            $orderSql = $hasStatus
                ? "ORDER BY CASE WHEN status IN ('ACTIVE', 'WATCHLIST', 'INDIRECT_HOLDING') THEN 0 ELSE 1 END ASC, id DESC"
                : 'ORDER BY is_active DESC, id DESC';
            $rows = $this->pdo->query(
                "SELECT global_asset_id, price_symbol
                 FROM family_assets
                 WHERE global_asset_id IS NOT NULL AND price_symbol IS NOT NULL AND TRIM(price_symbol) <> ''
                 {$orderSql}"
            )->fetchAll();
            foreach ($rows as $r) {
                $gid = (int) $r['global_asset_id'];
                if (!isset($map[$gid])) {
                    $map[$gid] = trim((string) $r['price_symbol']);
                }
            }
        } catch (Throwable) {
            // Ignorera
        }
        return $map;
    }

    private function countPriceDays(int $globalAssetId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM daily_prices WHERE global_asset_id = :gid AND (close_price + 0) > 0');
        $stmt->execute([':gid' => $globalAssetId]);
        return (int) $stmt->fetchColumn();
    }

    private function fetchYahooFxToSek(string $currency): ?string
    {
        if (!$this->isYahooEnabled()) {
            return null;
        }
        $symbol = rawurlencode($currency . 'SEK=X');
        $url = "https://query1.finance.yahoo.com/v8/finance/chart/{$symbol}?range=5d&interval=1d";
        $raw = ($this->httpGet)($url);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return null;
        }
        $price = $json['chart']['result'][0]['meta']['regularMarketPrice'] ?? null;
        if (!is_numeric($price) || (float) $price <= 0) {
            $closes = $json['chart']['result'][0]['indicators']['quote'][0]['close'] ?? [];
            if (is_array($closes)) {
                foreach (array_reverse($closes) as $c) {
                    if (is_numeric($c) && (float) $c > 0) {
                        $price = $c;
                        break;
                    }
                }
            }
        }
        if (!is_numeric($price) || (float) $price <= 0) {
            return null;
        }

        return DecimalMath::normalize((string) $price, 6);
    }

    private function resolveYahooSymbol(string $isin, string $ticker): ?string
    {
        $query = $isin !== '' ? $isin : $ticker;
        if ($query === '') {
            return null;
        }

        $url = 'https://query2.finance.yahoo.com/v1/finance/search?q=' . rawurlencode($query) . '&quotesCount=3&newsCount=0';
        $raw = ($this->httpGet)($url);
        if (!is_string($raw) || $raw === '') {
            return $ticker !== '' ? $ticker : null;
        }

        $json = json_decode($raw, true);
        $quotes = $json['quotes'] ?? [];
        if (is_array($quotes) && isset($quotes[0]['symbol']) && is_string($quotes[0]['symbol'])) {
            return trim($quotes[0]['symbol']);
        }

        return $ticker !== '' ? $ticker : null;
    }

    /**
     * @return array{price: string, currency: string, source: string, date: ?string}|null
     */
    private function fetchYahooChartQuote(string $symbol, string $defaultCurrency): ?array
    {
        $url = 'https://query1.finance.yahoo.com/v8/finance/chart/' . rawurlencode($symbol) . '?range=5d&interval=1d';
        $raw = ($this->httpGet)($url);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $json = json_decode($raw, true);
        $result = $json['chart']['result'][0] ?? null;
        if (!is_array($result)) {
            return null;
        }

        $meta = $result['meta'] ?? [];
        $price = $meta['regularMarketPrice'] ?? null;
        if (!is_numeric($price) || (float) $price <= 0) {
            $closes = $result['indicators']['quote'][0]['close'] ?? [];
            if (is_array($closes)) {
                foreach (array_reverse($closes) as $c) {
                    if (is_numeric($c) && (float) $c > 0) {
                        $price = $c;
                        break;
                    }
                }
            }
        }
        if (!is_numeric($price) || (float) $price <= 0) {
            return null;
        }

        $ccy = strtoupper(trim((string) ($meta['currency'] ?? $defaultCurrency))) ?: $defaultCurrency;
        $ts = isset($meta['regularMarketTime']) && is_numeric($meta['regularMarketTime'])
            ? date('Y-m-d', (int) $meta['regularMarketTime'])
            : null;

        return [
            'price'    => DecimalMath::normalize((string) $price, 6),
            'currency' => mb_substr($ccy, 0, 3),
            'source'   => 'YAHOO',
            'date'     => $ts,
        ];
    }

    /**
     * @return array{price: string, currency: string, source: string, date: ?string}|null
     */
    private function fetchFtNavQuote(string $ftSymbol, string $defaultCurrency): ?array
    {
        $url = 'https://markets.ft.com/data/funds/tearsheet/summary?s=' . rawurlencode($ftSymbol);
        $html = ($this->httpGet)($url);
        if (!is_string($html) || $html === '') {
            return null;
        }

        if (preg_match('/Price\s*\(([A-Z]{3})\).*?mod-ui-data-list__value[^>]*>\s*([0-9\s,.\x{00A0}]+)/isu', $html, $m) === 1) {
            $ccy = strtoupper(trim($m[1]));
            try {
                $price = DecimalMath::normalize($m[2], 6);
                if (DecimalMath::compare($price, '0', 6) > 0) {
                    return [
                        'price'    => $price,
                        'currency' => $ccy !== '' ? $ccy : $defaultCurrency,
                        'source'   => 'FT_NAV',
                        'date'     => null,
                    ];
                }
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @return array<string, array{price: string, currency: string, source: string, date: ?string}>
     */
    private function loadGoogleSheetPriceMap(): array
    {
        if (!Config::isLoaded()) {
            return [];
        }
        $url = trim((string) Config::get('market_data.google_sheets_csv_url', ''));
        if ($url === '') {
            return [];
        }

        $csv = ($this->httpGet)($url);
        if (!is_string($csv) || trim($csv) === '') {
            return [];
        }

        $lines = preg_split('/\r?\n/', str_replace(["\r\n", "\r"], "\n", $csv)) ?: [];
        $map = [];
        foreach ($lines as $idx => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cols = str_getcsv($line, ',', '"', '\\');
            if ($idx === 0 && isset($cols[0]) && str_contains(mb_strtolower($cols[0], 'UTF-8'), 'isin')) {
                continue;
            }
            $key = strtoupper(trim((string) ($cols[0] ?? '')));
            $rawPrice = trim((string) ($cols[1] ?? ''));
            $ccy = strtoupper(trim((string) ($cols[2] ?? 'SEK'))) ?: 'SEK';
            if ($key === '' || $rawPrice === '') {
                continue;
            }
            try {
                $price = DecimalMath::normalize($rawPrice, 6);
                if (DecimalMath::compare($price, '0', 6) > 0) {
                    $map[$key] = [
                        'price'    => $price,
                        'currency' => mb_substr($ccy, 0, 3),
                        'source'   => 'GOOGLE_SHEETS',
                        'date'     => null,
                    ];
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $map;
    }

    private function hasFxRateForDate(string $currency, string $date): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM fx_rates WHERE base_currency = :ccy AND quote_currency = 'SEK' AND rate_date = :dt LIMIT 1"
        );
        $stmt->execute([':ccy' => $currency, ':dt' => $date]);
        return $stmt->fetchColumn() !== false;
    }

    private function findFallbackFxRate(string $currency): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT rate FROM fx_rates
             WHERE base_currency = :ccy AND quote_currency = 'SEK'
             ORDER BY rate_date DESC, id DESC
             LIMIT 1"
        );
        $stmt->execute([':ccy' => $currency]);
        $val = $stmt->fetchColumn();
        if ($val !== false) {
            return DecimalMath::normalize((string) $val, 6);
        }

        if ($currency === 'USD' && Config::isLoaded()) {
            $cfgRate = Config::get('mindstudio.fallback_usd_sek_rate', null);
            if (is_numeric($cfgRate) && (float) $cfgRate > 0) {
                return DecimalMath::normalize((string) $cfgRate, 6);
            }
        }

        return null;
    }

    private function upsertFxRate(
        string $baseCurrency,
        string $date,
        string $rate,
        string $source,
        bool $preserveExisting = false
    ): bool {
        $find = $this->pdo->prepare(
            "SELECT id, rate, source FROM fx_rates WHERE base_currency = :ccy AND quote_currency = 'SEK' AND rate_date = :dt LIMIT 1"
        );
        $find->execute([':ccy' => $baseCurrency, ':dt' => $date]);
        $existing = $find->fetch();

        if (is_array($existing)) {
            $existingSource = strtoupper(trim((string) ($existing['source'] ?? '')));
            $existingRate = DecimalMath::normalize((string) ($existing['rate'] ?? '0'), 6);
            if ($preserveExisting && $existingSource !== 'FALLBACK_PREVIOUS' && DecimalMath::compare($existingRate, '0', 6) > 0) {
                return false;
            }
            $this->pdo->prepare(
                'UPDATE fx_rates SET rate = :rate, source = :src, fetched_at = CURRENT_TIMESTAMP WHERE id = :id'
            )->execute([':rate' => $rate, ':src' => $source, ':id' => (int) $existing['id']]);
            return true;
        }

        $this->pdo->prepare(
            "INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate, source)
             VALUES (:ccy, 'SEK', :dt, :rate, :src)"
        )->execute([':ccy' => $baseCurrency, ':dt' => $date, ':rate' => $rate, ':src' => $source]);
        return true;
    }

    private function hasNonFallbackPriceForDate(int $globalAssetId, string $date): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM daily_prices
             WHERE global_asset_id = :gid
               AND price_date = :dt
               AND (close_price + 0) > 0
               AND source NOT IN ('FALLBACK_LAST_KNOWN', 'AVANZA_SNAPSHOT', 'AVANZA_POSITION', 'MINPENSION_SNAPSHOT')
             LIMIT 1"
        );
        $stmt->execute([':gid' => $globalAssetId, ':dt' => $date]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array{price: string, currency: string}|null
     */
    private function findFallbackAssetPrice(int $globalAssetId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT close_price, currency
             FROM daily_prices
             WHERE global_asset_id = :gid AND (close_price + 0) > 0
             ORDER BY price_date DESC, id DESC
             LIMIT 1'
        );
        $stmt->execute([':gid' => $globalAssetId]);
        $row = $stmt->fetch();
        if (is_array($row)) {
            $price = DecimalMath::normalize((string) $row['close_price'], 6);
            if (DecimalMath::compare($price, '0', 6) > 0) {
                return [
                    'price'    => $price,
                    'currency' => (string) $row['currency'],
                ];
            }
        }

        // Sista fallback: senaste Avanza position_snapshots för tillgången (antingen market_price_native eller market_value_sek / quantity)
        $snapStmt = $this->pdo->prepare(
            'SELECT ps.quantity, ps.market_price_native, ps.market_value_sek, fa.currency
             FROM position_snapshots ps
             INNER JOIN family_assets fa ON fa.id = ps.family_asset_id
             WHERE fa.global_asset_id = :gid
               AND ((ps.market_price_native + 0) > 0 OR ((ps.market_value_sek + 0) > 0 AND (ps.quantity + 0) > 0))
             ORDER BY ps.snapshot_date DESC, ps.id DESC
             LIMIT 1'
        );
        $snapStmt->execute([':gid' => $globalAssetId]);
        $sRow = $snapStmt->fetch();
        if (is_array($sRow)) {
            $mp = DecimalMath::normalize((string) ($sRow['market_price_native'] ?? '0'), 6);
            if (DecimalMath::compare($mp, '0', 6) > 0) {
                return [
                    'price'    => $mp,
                    'currency' => (string) ($sRow['currency'] ?? 'SEK'),
                ];
            }
            $sQty = DecimalMath::normalize((string) ($sRow['quantity'] ?? '0'), 6);
            $sMkt = DecimalMath::normalize((string) ($sRow['market_value_sek'] ?? '0'), 2);
            if (DecimalMath::compare($sQty, '0', 6) > 0 && DecimalMath::compare($sMkt, '0', 2) > 0) {
                $derived = DecimalMath::normalize(DecimalMath::div($sMkt, $sQty, 4), 6);
                if (DecimalMath::compare($derived, '0', 6) > 0) {
                    return [
                        'price'    => $derived,
                        'currency' => 'SEK',
                    ];
                }
            }
        }

        return null;
    }

    private function upsertDailyPrice(
        int $globalAssetId,
        string $date,
        string $price,
        string $currency,
        string $source,
        bool $preserveExisting = false
    ): bool {
        if (DecimalMath::compare($price, '0', 6) <= 0) {
            return false;
        }

        $find = $this->pdo->prepare(
            'SELECT id, close_price, source FROM daily_prices WHERE global_asset_id = :gid AND price_date = :dt LIMIT 1'
        );
        $find->execute([':gid' => $globalAssetId, ':dt' => $date]);
        $existing = $find->fetch();

        if (is_array($existing)) {
            $existingSource = strtoupper(trim((string) ($existing['source'] ?? '')));
            $existingPrice = DecimalMath::normalize((string) ($existing['close_price'] ?? '0'), 6);
            $isFallback = in_array($existingSource, ['FALLBACK_LAST_KNOWN', 'AVANZA_SNAPSHOT', 'AVANZA_POSITION', 'MINPENSION_SNAPSHOT'], true);
            if ($preserveExisting && !$isFallback && DecimalMath::compare($existingPrice, '0', 6) > 0) {
                return false;
            }
            $this->pdo->prepare(
                'UPDATE daily_prices SET close_price = :p, currency = :ccy, source = :src, fetched_at = CURRENT_TIMESTAMP WHERE id = :id'
            )->execute([':p' => $price, ':ccy' => $currency, ':src' => $source, ':id' => (int) $existing['id']]);
            return true;
        }

        $this->pdo->prepare(
            'INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source)
             VALUES (:gid, :dt, :p, :ccy, :src)'
        )->execute([
            ':gid' => $globalAssetId,
            ':dt'  => $date,
            ':p'   => $price,
            ':ccy' => $currency,
            ':src' => $source,
        ]);
        return true;
    }

    private function isYahooEnabled(): bool
    {
        return !Config::isLoaded() || (bool) Config::get('market_data.enable_yahoo_fallback', true);
    }

    private function isFtEnabled(): bool
    {
        return !Config::isLoaded() || (bool) Config::get('market_data.enable_ft_fallback', true);
    }

    private function defaultCurlGet(string $url): ?string
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('PHP-tillägget curl krävs för PriceSyncService.');
        }

        $timeout = Config::isLoaded() ? max(3, (int) Config::get('market_data.http_timeout_seconds', 15)) : 15;
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER     => ['Accept: application/json,text/csv,text/html', 'Referer: https://www.avanza.se/'],
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($body) || $status < 200 || $status >= 400) {
            return null;
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function defaultCurlPostJson(string $url, array $payload): ?string
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('PHP-tillägget curl krävs för PriceSyncService.');
        }

        $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($jsonBody)) {
            return null;
        }

        $timeout = Config::isLoaded() ? max(3, (int) Config::get('market_data.http_timeout_seconds', 15)) : 15;
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $jsonBody,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Referer: https://www.avanza.se/',
            ],
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($body) || $status < 200 || $status >= 400) {
            return null;
        }

        return $body;
    }
}
