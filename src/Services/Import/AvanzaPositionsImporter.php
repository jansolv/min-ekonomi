<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Deterministisk importör för Avanza positioner.csv (0 AI-tokens):
 * - Passerar samma AvanzaAccountGate (pensionsfilter) som AvanzaCsvImporter.
 * - Ignorerade konton hoppas över helt i minnet utan att lagra någon data.
 * - Upsertar position_snapshots, global_assets/family_assets, fallback daily_prices
 *   samt account_balance_snapshots och räknar om portföljen.
 */
final class AvanzaPositionsImporter
{
    private PDO $pdo;
    private CryptoService $crypto;
    private AvanzaAccountGate $gate;

    public function __construct(
        ?PDO $pdo = null,
        ?CryptoService $crypto = null,
        ?AvanzaAccountGate $gate = null
    ) {
        $this->pdo = $pdo ?? Database::connection();
        $this->crypto = $crypto ?? new CryptoService();
        $this->gate = $gate ?? new AvanzaAccountGate($this->pdo, $this->crypto);
    }

    /**
     * Importerar Avanza positioner.csv. Pausa i staging om okända konton finns.
     *
     * @return array<string, mixed>
     */
    public function importFromTempFile(
        TenantContext $ctx,
        string $tmpFilePath,
        string $originalFilename,
        ?string $snapshotDate = null,
        ?int $existingBatchId = null
    ): array {
        $familyId = $ctx->requireFamilyId();
        $resolvedDate = ($snapshotDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($snapshotDate)) === 1)
            ? trim($snapshotDate)
            : date('Y-m-d');

        $scan = $this->gate->scanCsvFile($familyId, $tmpFilePath, 'AVANZA_POSITIONS');

        if ($scan['unknown_accounts'] !== [] && $existingBatchId === null) {
            return $this->gate->createStagedBatch(
                $ctx,
                $tmpFilePath,
                $originalFilename,
                'AVANZA_POSITIONS',
                $scan,
                ['snapshot_date' => $resolvedDate]
            );
        }

        if ($scan['unknown_accounts'] !== [] && $existingBatchId !== null) {
            throw new RuntimeException('Det finns fortfarande okända konton utan beslut i filen.');
        }

        $safeFilename = mb_substr(PiiScrubber::scrubString(basename($originalFilename)), 0, 255);
        $fileHash = is_file($tmpFilePath) ? (hash_file('sha256', $tmpFilePath) ?: null) : null;
        $batchId = $existingBatchId;

        if ($batchId === null) {
            $stmt = $this->pdo->prepare(
                "INSERT INTO import_batches (
                    family_id, account_id, source_type, original_filename, file_hash_sha256,
                    status, uploaded_by_user_id
                 ) VALUES (
                    :fid, NULL, 'AVANZA_POSITIONS', :fname, :hash,
                    'STAGING', :uid
                 )"
            );
            $stmt->execute([
                ':fid'   => $familyId,
                ':fname' => $safeFilename,
                ':hash'  => $fileHash,
                ':uid'   => $ctx->userId,
            ]);
            $batchId = (int) $this->pdo->lastInsertId();
        }

        try {
            $colMap = $this->mapColumns($familyId, $scan['headers']);
            $accountColIdx = $scan['account_col_idx'];
            $knownAccounts = $scan['known_accounts'];
            $ignoredAccounts = $scan['ignored_accounts'];

            $totalRows = 0;
            $insertedNew = 0;
            $skippedIgnored = 0;
            $accountTotals = [];

            $findSnap = $this->pdo->prepare(
                'SELECT id FROM position_snapshots
                 WHERE family_id = :fid AND account_id = :aid AND family_asset_id = :faid AND snapshot_date = :dt
                 LIMIT 1'
            );
            $insertSnap = $this->pdo->prepare(
                'INSERT INTO position_snapshots (
                    family_id, account_id, family_asset_id, snapshot_date,
                    quantity, avg_cost_sek, market_price_native, fx_rate, market_value_sek, unrealized_pnl_sek, import_batch_id
                 ) VALUES (
                    :fid, :aid, :faid, :dt,
                    :qty, :gav, :price, :fx, :mkt, :unreal, :bid
                 )'
            );
            $updateSnap = $this->pdo->prepare(
                'UPDATE position_snapshots
                 SET quantity = :qty, avg_cost_sek = :gav, market_price_native = :price,
                     fx_rate = :fx, market_value_sek = :mkt, unrealized_pnl_sek = :unreal, import_batch_id = :bid
                 WHERE id = :id AND family_id = :fid'
            );

            Database::transaction(function () use (
                $scan,
                $familyId,
                $batchId,
                $resolvedDate,
                $colMap,
                $accountColIdx,
                $knownAccounts,
                $ignoredAccounts,
                &$totalRows,
                &$insertedNew,
                &$skippedIgnored,
                &$accountTotals,
                $findSnap,
                $insertSnap,
                $updateSnap
            ): void {
                foreach ($scan['data_rows'] as $row) {
                    $rawAcct = trim((string) ($row[$accountColIdx] ?? ''));
                    if ($rawAcct === '') {
                        continue;
                    }

                    $bidx = $this->crypto->buildAvanzaAccountBlindIndex($familyId, $rawAcct);

                    // Ignorerat konto -> hoppa över i minnet, 0 rader skrivs
                    if (isset($ignoredAccounts[$bidx])) {
                        $skippedIgnored++;
                        continue;
                    }

                    if (!isset($knownAccounts[$bidx])) {
                        continue;
                    }

                    $totalRows++;
                    $accountId = (int) $knownAccounts[$bidx]['account_id'];

                    $name = BankRowNormalizer::cleanDescription((string) ($row[$colMap['instrument_name']] ?? ''));
                    $isin = isset($colMap['isin']) ? strtoupper(trim((string) ($row[$colMap['isin']] ?? ''))) : '';
                    if ($isin === '-') {
                        $isin = '';
                    }
                    $rawTicker = isset($colMap['ticker']) ? trim((string) ($row[$colMap['ticker']] ?? '')) : '';
                    $rawAssetType = isset($colMap['asset_type']) ? trim((string) ($row[$colMap['asset_type']] ?? '')) : '';
                    $rawExchange = isset($colMap['exchange']) ? trim((string) ($row[$colMap['exchange']] ?? '')) : '';

                    $assetType = $this->normalizeAssetType($rawAssetType, $rawExchange);
                    $ticker = $this->normalizeTicker($rawTicker, $name, $assetType);
                    $exchange = $rawExchange !== '' && $rawExchange !== '-'
                        ? mb_substr($rawExchange, 0, 32, 'UTF-8')
                        : null;

                    $qty = $this->parseDecimal((string) ($row[$colMap['quantity']] ?? '0'), 6, '0.000000');
                    $gav = isset($colMap['avg_cost_sek'])
                        ? $this->parseDecimal((string) ($row[$colMap['avg_cost_sek']] ?? '0'), 6, '0.000000')
                        : '0.000000';
                    $priceNative = isset($colMap['market_price_native'])
                        ? $this->parseDecimal((string) ($row[$colMap['market_price_native']] ?? '0'), 6, '0.000000')
                        : '0.000000';
                    $marketValueSek = isset($colMap['market_value_sek'])
                        ? $this->parseDecimal((string) ($row[$colMap['market_value_sek']] ?? '0'), 2, '0.00')
                        : '0.00';
                    $ccy = isset($colMap['currency'])
                        ? (mb_substr(strtoupper(trim((string) ($row[$colMap['currency']] ?? 'SEK'))), 0, 3) ?: 'SEK')
                        : 'SEK';

                    if ($name === '' && $isin === '') {
                        continue;
                    }

                    $fxRate = '1.000000';
                    $dailyPriceCurrency = $ccy;
                    if (
                        DecimalMath::compare($priceNative, '0', 6) <= 0
                        && DecimalMath::compare($qty, '0', 6) > 0
                        && DecimalMath::compare($marketValueSek, '0', 2) > 0
                    ) {
                        // Avanza positioner.csv saknar egen Kurs-kolumn: härled implicerad kurs/NAV i SEK deterministiskt
                        $impliedNav = DecimalMath::div($marketValueSek, $qty, 4);
                        if (DecimalMath::compare($impliedNav, '0', 4) > 0) {
                            $priceNative = DecimalMath::normalize($impliedNav, 6);
                            $fxRate = '1.000000';
                            $dailyPriceCurrency = 'SEK';
                        }
                    } elseif ($ccy !== 'SEK' && DecimalMath::compare($qty, '0', 6) > 0 && DecimalMath::compare($priceNative, '0', 6) > 0 && DecimalMath::compare($marketValueSek, '0', 2) > 0) {
                        $nativeVal = DecimalMath::mul($qty, $priceNative, 6);
                        $impliedFx = DecimalMath::div($marketValueSek, $nativeVal, 6);
                        if (DecimalMath::compare($impliedFx, '0', 6) > 0) {
                            $fxRate = $impliedFx;
                        }
                    }

                    $costTotal = DecimalMath::mul($qty, $gav, 2);
                    $unrealized = isset($colMap['unrealized_pnl_sek']) && trim((string) ($row[$colMap['unrealized_pnl_sek']] ?? '')) !== ''
                        ? $this->parseDecimal((string) $row[$colMap['unrealized_pnl_sek']], 2, '0.00')
                        : DecimalMath::sub($marketValueSek, $costTotal, 2);

                    [$globalAssetId, $familyAssetId] = $this->resolveOrCreateAssets(
                        $familyId,
                        $isin !== '' ? $isin : null,
                        $name !== '' ? $name : $isin,
                        $ccy,
                        $assetType,
                        $ticker,
                        $exchange
                    );

                    $findSnap->execute([
                        ':fid'  => $familyId,
                        ':aid'  => $accountId,
                        ':faid' => $familyAssetId,
                        ':dt'   => $resolvedDate,
                    ]);
                    $existingId = $findSnap->fetchColumn();

                    $params = [
                        ':qty'    => $qty,
                        ':gav'    => $gav,
                        ':price'  => $priceNative,
                        ':fx'     => $fxRate,
                        ':mkt'    => $marketValueSek,
                        ':unreal' => $unrealized,
                        ':bid'    => $batchId,
                    ];

                    if ($existingId !== false) {
                        $updateSnap->execute(array_merge($params, [
                            ':id'  => (int) $existingId,
                            ':fid' => $familyId,
                        ]));
                    } else {
                        $insertSnap->execute(array_merge($params, [
                            ':fid'  => $familyId,
                            ':aid'  => $accountId,
                            ':faid' => $familyAssetId,
                            ':dt'   => $resolvedDate,
                        ]));
                    }

                    if ($globalAssetId !== null && DecimalMath::compare($priceNative, '0', 6) > 0) {
                        $this->upsertFallbackDailyPrice($globalAssetId, $resolvedDate, $priceNative, $dailyPriceCurrency);
                    }

                    $accountTotals[$accountId] = DecimalMath::add($accountTotals[$accountId] ?? '0.00', $marketValueSek, 2);
                    $insertedNew++;
                }

                // Uppdatera account_balance_snapshots för respektive importerat konto
                $balStmt = $this->pdo->prepare(
                    "INSERT INTO account_balance_snapshots (
                        family_id, account_id, snapshot_date, balance_sek, source, import_batch_id, note
                     ) VALUES (
                        :fid, :aid, :dt, :bal, 'IMPORT', :bid, 'Avanza positioner.csv'
                     )"
                );
                foreach ($accountTotals as $accId => $totalSek) {
                    $balStmt->execute([
                        ':fid' => $familyId,
                        ':aid' => (int) $accId,
                        ':dt'  => $resolvedDate,
                        ':bal' => $totalSek,
                        ':bid' => $batchId,
                    ]);
                }
            });

            $engine = new CorporateActionEngine($this->pdo);
            $engine->recalculateForFamily($familyId, true);

            $summaryPayload = [
                'gate_status'              => 'COMPLETED',
                'snapshot_date'            => $resolvedDate,
                'total_rows'               => $totalRows,
                'inserted_new'             => $insertedNew,
                'skipped_ignored_accounts' => $skippedIgnored,
                'accounts_updated'         => count($accountTotals),
            ];

            $this->pdo->prepare(
                "UPDATE import_batches
                 SET status = 'COMMITTED',
                     total_rows = :total,
                     inserted_new = :inserted,
                     skipped_duplicates = 0,
                     skipped_ignored_accounts = :ignored,
                     quarantined_rows = 0,
                     summary_json = :summary,
                     committed_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND family_id = :fid"
            )->execute([
                ':total'    => $totalRows,
                ':inserted' => $insertedNew,
                ':ignored'  => $skippedIgnored,
                ':summary'  => PiiScrubber::scrubToJson($summaryPayload),
                ':id'       => $batchId,
                ':fid'      => $familyId,
            ]);

            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                'AVANZA_POSITIONS_IMPORTED',
                'import_batch',
                (string) $batchId,
                $summaryPayload
            );

            return [
                'status'                   => 'COMMITTED',
                'batch_id'                 => $batchId,
                'source_type'              => 'AVANZA_POSITIONS',
                'filename'                 => $safeFilename,
                'snapshot_date'            => $resolvedDate,
                'total_rows'               => $totalRows,
                'inserted_new'             => $insertedNew,
                'skipped_duplicates'       => 0,
                'skipped_ignored_accounts' => $skippedIgnored,
                'quarantined_rows'         => 0,
                'accounts_updated'         => count($accountTotals),
                'source_deleted'           => true,
            ];
        } catch (Throwable $e) {
            $this->markBatchFailed($batchId, $familyId, $e->getMessage());
            throw $e;
        } finally {
            if (is_file($tmpFilePath)) {
                @unlink($tmpFilePath);
            }
        }
    }

    /**
     * @param list<string> $headers
     * @return array<string, int>
     */
    private function mapColumns(int $familyId, array $headers): array
    {
        $aliases = [
            'konto'                => 'account_number',
            'kontonummer'          => 'account_number',
            'namn'                 => 'instrument_name',
            'värdepapper'          => 'instrument_name',
            'kortnamn'             => 'ticker',
            'ticker'               => 'ticker',
            'isin'                 => 'isin',
            'typ'                  => 'asset_type',
            'värdepapperstyp'      => 'asset_type',
            'marknad'              => 'exchange',
            'antal'                => 'quantity',
            'volym'                => 'quantity',
            'gav'                  => 'avg_cost_sek',
            'gav (sek)'            => 'avg_cost_sek',
            'senaste kurs'         => 'market_price_native',
            'kurs'                 => 'market_price_native',
            'marknadsvärde'        => 'market_value_sek',
            'valuta'               => 'currency',
            'avkastning'           => 'unrealized_pnl_sek',
            'avkastning kr'        => 'unrealized_pnl_sek',
            'orealiserat resultat' => 'unrealized_pnl_sek',
        ];

        try {
            $stmt = $this->pdo->prepare(
                "SELECT source_header, canonical_field
                 FROM column_header_aliases
                 WHERE is_active = 1 AND source_profile = 'AVANZA_POSITIONS'
                   AND (family_id IS NULL OR family_id = :fid)"
            );
            $stmt->execute([':fid' => $familyId]);
            foreach ($stmt->fetchAll() as $r) {
                $norm = BankRowNormalizer::normalizeHeader((string) $r['source_header']);
                if ($norm !== '') {
                    $aliases[$norm] = (string) $r['canonical_field'];
                }
            }
        } catch (\Throwable) {
            // Standardalias
        }

        $map = [];
        foreach ($headers as $idx => $h) {
            $norm = BankRowNormalizer::normalizeHeader((string) $h);
            if ($norm !== '' && isset($aliases[$norm])) {
                $canonical = $aliases[$norm];
                if (!isset($map[$canonical]) || $norm === 'gav (sek)') {
                    $map[$canonical] = (int) $idx;
                }
            }
        }

        if (!isset($map['instrument_name'], $map['quantity'])) {
            throw new RuntimeException('Avanza positionsfil saknar obligatoriska kolumner (Namn, Antal/Volym).');
        }

        return $map;
    }

    /**
     * @return array{0: ?int, 1: int}
     */
    private function resolveOrCreateAssets(
        int $familyId,
        ?string $isin,
        string $name,
        string $currency,
        string $assetType = 'STOCK',
        ?string $ticker = null,
        ?string $exchange = null
    ): array {
        $cleanName = mb_substr(trim($name), 0, 160, 'UTF-8');
        $cleanCcy = mb_substr(strtoupper(trim($currency)), 0, 3) ?: 'SEK';

        $globalAssetId = null;
        if ($isin !== null) {
            $gStmt = $this->pdo->prepare('SELECT id, ticker, asset_type, exchange FROM global_assets WHERE isin = :isin LIMIT 1');
            $gStmt->execute([':isin' => $isin]);
            $gRow = $gStmt->fetch();
            if (is_array($gRow)) {
                $globalAssetId = (int) $gRow['id'];
                if (
                    (string) $gRow['asset_type'] !== $assetType
                    || ($ticker !== null && (string) ($gRow['ticker'] ?? '') !== $ticker)
                    || ($exchange !== null && (string) ($gRow['exchange'] ?? '') !== $exchange)
                ) {
                    $this->pdo->prepare(
                        'UPDATE global_assets
                         SET asset_type = :atype,
                             ticker = COALESCE(:ticker, ticker),
                             exchange = COALESCE(:exch, exchange)
                         WHERE id = :id'
                    )->execute([
                        ':atype'  => $assetType,
                        ':ticker' => $ticker,
                        ':exch'   => $exchange,
                        ':id'     => $globalAssetId,
                    ]);
                }
            } else {
                $this->pdo->prepare(
                    'INSERT INTO global_assets (isin, ticker, name, asset_type, currency, exchange, is_active)
                     VALUES (:isin, :ticker, :name, :atype, :ccy, :exch, 1)'
                )->execute([
                    ':isin'   => $isin,
                    ':ticker' => $ticker,
                    ':name'   => $cleanName,
                    ':atype'  => $assetType,
                    ':ccy'    => $cleanCcy,
                    ':exch'   => $exchange,
                ]);
                $globalAssetId = (int) $this->pdo->lastInsertId();
            }

            $fStmt = $this->pdo->prepare(
                'SELECT id, ticker, asset_type FROM family_assets WHERE family_id = :fid AND isin = :isin ORDER BY id DESC LIMIT 1'
            );
            $fStmt->execute([':fid' => $familyId, ':isin' => $isin]);
            $fRow = $fStmt->fetch();
            if (is_array($fRow)) {
                $fidAsset = (int) $fRow['id'];
                if ((string) $fRow['asset_type'] !== $assetType || ($ticker !== null && (string) ($fRow['ticker'] ?? '') !== $ticker)) {
                    $this->pdo->prepare(
                        'UPDATE family_assets
                         SET asset_type = :atype,
                             ticker = COALESCE(:ticker, ticker)
                         WHERE id = :id AND family_id = :fid'
                    )->execute([
                        ':atype'  => $assetType,
                        ':ticker' => $ticker,
                        ':id'     => $fidAsset,
                        ':fid'    => $familyId,
                    ]);
                }
                return [$globalAssetId, $fidAsset];
            }
        } else {
            $fStmt = $this->pdo->prepare(
                'SELECT id, global_asset_id FROM family_assets WHERE family_id = :fid AND LOWER(name) = LOWER(:name) ORDER BY id DESC LIMIT 1'
            );
            $fStmt->execute([':fid' => $familyId, ':name' => $cleanName]);
            $fRow = $fStmt->fetch();
            if (is_array($fRow)) {
                return [$fRow['global_asset_id'] !== null ? (int) $fRow['global_asset_id'] : null, (int) $fRow['id']];
            }
        }

        $this->pdo->prepare(
            'INSERT INTO family_assets (family_id, global_asset_id, isin, ticker, name, asset_type, currency, is_active)
             VALUES (:fid, :gid, :isin, :ticker, :name, :atype, :ccy, 1)'
        )->execute([
            ':fid'    => $familyId,
            ':gid'    => $globalAssetId,
            ':isin'   => $isin,
            ':ticker' => $ticker,
            ':name'   => $cleanName,
            ':atype'  => $assetType,
            ':ccy'    => $cleanCcy,
        ]);

        return [$globalAssetId, (int) $this->pdo->lastInsertId()];
    }

    private function upsertFallbackDailyPrice(int $globalAssetId, string $date, string $priceNative, string $currency): void
    {
        if (DecimalMath::compare($priceNative, '0', 6) <= 0) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, close_price, source FROM daily_prices WHERE global_asset_id = :gid AND price_date = :dt LIMIT 1'
        );
        $stmt->execute([':gid' => $globalAssetId, ':dt' => $date]);
        $existing = $stmt->fetch();
        if (is_array($existing)) {
            $isFallbackSrc = in_array((string) $existing['source'], ['AVANZA_POSITION', 'AVANZA_SNAPSHOT', 'FALLBACK_LAST_KNOWN'], true);
            $isNonPositive = DecimalMath::compare(DecimalMath::normalize((string) $existing['close_price'], 6), '0', 6) <= 0;
            if ($isFallbackSrc || $isNonPositive) {
                $this->pdo->prepare(
                    "UPDATE daily_prices SET close_price = :p, currency = :ccy, source = 'AVANZA_POSITION' WHERE id = :id"
                )->execute([':p' => $priceNative, ':ccy' => $currency, ':id' => (int) $existing['id']]);
            }
            return;
        }

        $this->pdo->prepare(
            "INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source)
             VALUES (:gid, :dt, :p, :ccy, 'AVANZA_POSITION')"
        )->execute([
            ':gid' => $globalAssetId,
            ':dt'  => $date,
            ':p'   => $priceNative,
            ':ccy' => $currency,
        ]);
    }

    private function normalizeAssetType(string $rawType, string $rawExchange): string
    {
        $type = strtoupper(trim($rawType));
        $exch = strtoupper(trim($rawExchange));

        if ($type === 'FUND' || $type === 'FOND' || $exch === 'FUND') {
            return 'FUND';
        }
        if ($type === 'ETF') {
            return 'ETF';
        }
        if ($type === 'BOND' || $type === 'OBLIGATION') {
            return 'BOND';
        }
        if (in_array($type, ['CERTIFICATE', 'CERTIFIKAT', 'WARRANT', 'TRACKER'], true)) {
            return 'CERTIFICATE';
        }
        if ($type === '' || $type === '-' || in_array($type, ['STOCK', 'AKTIE', 'EQUITY'], true)) {
            return 'STOCK';
        }

        return 'OTHER';
    }

    private function normalizeTicker(string $rawTicker, string $instrumentName, string $assetType): ?string
    {
        $clean = trim($rawTicker);
        if ($clean === '' || $clean === '-') {
            return null;
        }
        if ($assetType === 'FUND' && mb_strtolower($clean, 'UTF-8') === mb_strtolower(trim($instrumentName), 'UTF-8')) {
            return null;
        }

        return mb_substr($clean, 0, 20, 'UTF-8');
    }

    private function parseDecimal(string $raw, int $scale, string $default): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '-') {
            return $default;
        }
        try {
            return DecimalMath::normalize($trimmed, $scale);
        } catch (Throwable) {
            return $default;
        }
    }

    private function markBatchFailed(int $batchId, int $familyId, string $message): void
    {
        try {
            $this->pdo->prepare(
                "UPDATE import_batches SET status = 'FAILED', summary_json = :summary WHERE id = :id AND family_id = :fid"
            )->execute([
                ':summary' => PiiScrubber::scrubToJson(['error' => $message]),
                ':id'      => $batchId,
                ':fid'     => $familyId,
            ]);
        } catch (Throwable) {
            // Svälj sekundärt fel
        }
    }
}
