<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Investments;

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

    private PDO $pdo;

    /** @var callable(string): ?string */
    private $httpGet;

    /**
     * @param callable(string): ?string|null $httpGet
     */
    public function __construct(?PDO $pdo = null, ?callable $httpGet = null)
    {
        $this->pdo = $pdo ?? Database::connection();
        $this->httpGet = $httpGet ?? [$this, 'defaultCurlGet'];
    }

    /**
     * Synkar valutakurser mot SEK och senaste stängningskurs/NAV för aktiva global_assets (inkl. OMXSPI).
     *
     * @return array<string, mixed>
     */
    public function syncAll(bool $force = false, ?string $targetDate = null): array
    {
        $date = ($targetDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($targetDate)) === 1)
            ? trim($targetDate)
            : date('Y-m-d');

        $fxUpdated = 0;
        $fxFallback = 0;
        $fxFailed = 0;

        foreach (self::SYNC_CURRENCIES as $ccy) {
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

        $assets = $this->pdo->query(
            'SELECT id, isin, ticker, yahoo_symbol, ft_symbol, name, asset_type, currency
             FROM global_assets
             WHERE is_active = 1
             ORDER BY id ASC'
        )->fetchAll();

        $assetsSynced = 0;
        $assetsFallback = 0;
        $assetsFailed = 0;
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
            $defaultCcy = strtoupper(trim((string) ($asset['currency'] ?? 'SEK'))) ?: 'SEK';

            $quote = null;

            $assetType = strtoupper(trim((string) ($asset['asset_type'] ?? 'STOCK')));

            // 1. Google Sheets CSV (om konfigurerad i config/.env.php)
            if ($isin !== '' && isset($sheetMap[$isin])) {
                $quote = $sheetMap[$isin];
            } elseif ($ticker !== '' && isset($sheetMap[$ticker])) {
                $quote = $sheetMap[$ticker];
            }

            // 2. Yahoo Finance (direkt symbol, annars ISIN-uppslag — primärt för aktier/ETF/index)
            if ($quote === null && $this->isYahooEnabled() && $assetType !== 'FUND') {
                $resolvedSymbol = $yahooSym !== '' ? $yahooSym : $this->resolveYahooSymbol($isin, $ticker);
                if ($resolvedSymbol !== null && $resolvedSymbol !== '') {
                    if ($yahooSym === '') {
                        $this->pdo->prepare('UPDATE global_assets SET yahoo_symbol = :sym WHERE id = :id')
                            ->execute([':sym' => $resolvedSymbol, ':id' => $gid]);
                    }
                    $quote = $this->fetchYahooChartQuote($resolvedSymbol, $defaultCcy);
                }
            }

            // 3. Financial Times tearsheet (särskilt för svenska/europeiska fonder via ISIN)
            if ($quote === null && $this->isFtEnabled() && ($ftSym !== '' || $isin !== '')) {
                $targetFt = $ftSym !== '' ? $ftSym : ($isin . ':' . $defaultCcy);
                $quote = $this->fetchFtNavQuote($targetFt, $defaultCcy);
                if ($quote === null && $assetType === 'FUND' && $ftSym === '' && $isin !== '' && $defaultCcy !== 'SEK') {
                    $quote = $this->fetchFtNavQuote($isin . ':SEK', 'SEK');
                }
            }

            // 3b. Extra Yahoo-försök för fonder om FT NAV saknas
            if ($quote === null && $assetType === 'FUND' && $this->isYahooEnabled()) {
                $resolvedSymbol = $yahooSym !== '' ? $yahooSym : $this->resolveYahooSymbol($isin, $ticker);
                if ($resolvedSymbol !== null && $resolvedSymbol !== '') {
                    $quote = $this->fetchYahooChartQuote($resolvedSymbol, $defaultCcy);
                }
            }

            if ($quote !== null && DecimalMath::compare((string) $quote['price'], '0', 6) > 0) {
                $priceDate = $quote['date'] ?? $date;
                $this->upsertDailyPrice($gid, $priceDate, $quote['price'], $quote['currency'], $quote['source']);
                if ($priceDate !== $date) {
                    $this->upsertDailyPrice($gid, $date, $quote['price'], $quote['currency'], $quote['source']);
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

            // 4. Fallback till senaste kända giltiga daily_prices (> 0) eller Avanza position_snapshots
            $fallbackQuote = $this->findFallbackAssetPrice($gid);
            if ($fallbackQuote !== null && DecimalMath::compare((string) $fallbackQuote['price'], '0', 6) > 0) {
                $this->upsertDailyPrice($gid, $date, $fallbackQuote['price'], $fallbackQuote['currency'], 'FALLBACK_LAST_KNOWN');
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
            'date'            => $date,
            'fx_updated'      => $fxUpdated,
            'fx_fallback'     => $fxFallback,
            'fx_failed'       => $fxFailed,
            'assets_synced'   => $assetsSynced,
            'assets_fallback' => $assetsFallback,
            'assets_failed'   => $assetsFailed,
            'details'         => $details,
        ];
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

    private function upsertFxRate(string $baseCurrency, string $date, string $rate, string $source): void
    {
        $find = $this->pdo->prepare(
            "SELECT id FROM fx_rates WHERE base_currency = :ccy AND quote_currency = 'SEK' AND rate_date = :dt LIMIT 1"
        );
        $find->execute([':ccy' => $baseCurrency, ':dt' => $date]);
        $existingId = $find->fetchColumn();

        if ($existingId !== false) {
            $this->pdo->prepare(
                'UPDATE fx_rates SET rate = :rate, source = :src, fetched_at = CURRENT_TIMESTAMP WHERE id = :id'
            )->execute([':rate' => $rate, ':src' => $source, ':id' => (int) $existingId]);
            return;
        }

        $this->pdo->prepare(
            "INSERT INTO fx_rates (base_currency, quote_currency, rate_date, rate, source)
             VALUES (:ccy, 'SEK', :dt, :rate, :src)"
        )->execute([':ccy' => $baseCurrency, ':dt' => $date, ':rate' => $rate, ':src' => $source]);
    }

    private function hasNonFallbackPriceForDate(int $globalAssetId, string $date): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM daily_prices
             WHERE global_asset_id = :gid
               AND price_date = :dt
               AND (close_price + 0) > 0
               AND source NOT IN ('FALLBACK_LAST_KNOWN', 'AVANZA_SNAPSHOT', 'AVANZA_POSITION')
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

    private function upsertDailyPrice(int $globalAssetId, string $date, string $price, string $currency, string $source): void
    {
        if (DecimalMath::compare($price, '0', 6) <= 0) {
            return;
        }

        $find = $this->pdo->prepare(
            'SELECT id FROM daily_prices WHERE global_asset_id = :gid AND price_date = :dt LIMIT 1'
        );
        $find->execute([':gid' => $globalAssetId, ':dt' => $date]);
        $existingId = $find->fetchColumn();

        if ($existingId !== false) {
            $this->pdo->prepare(
                'UPDATE daily_prices SET close_price = :p, currency = :ccy, source = :src, fetched_at = CURRENT_TIMESTAMP WHERE id = :id'
            )->execute([':p' => $price, ':ccy' => $currency, ':src' => $source, ':id' => (int) $existingId]);
            return;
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
            CURLOPT_USERAGENT      => 'MinEkonomi/1.0 (+https://minekonomi.local)',
            CURLOPT_HTTPHEADER     => ['Accept: application/json,text/csv,text/html'],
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
