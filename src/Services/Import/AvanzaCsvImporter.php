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
 * Deterministisk importör för Avanza transaktioner.csv (0 AI-tokens):
 * - Passerar alltid AvanzaAccountGate (pensionsfilter) innan DB-skrivning.
 * - Mappar transaktionstyper mot transaction_type_mappings (20-beteendens modell).
 * - Deduplicerar via intra_day_seq + SHA-256 row_hash.
 * - Karantänlägger utländska affärer med FX = 1.0 / saknad växelkurs (preliminär avräkning).
 * - Raderar källfilen omedelbart (@unlink) i try ... finally.
 */
final class AvanzaCsvImporter
{
    private const BUILTIN_TYPE_MAPPINGS = [
        'köp'                          => ['code' => 'BUY', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'sälj'                         => ['code' => 'SELL', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'utdelning'                    => ['code' => 'DIVIDEND', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'utländsk källskatt'           => ['code' => 'WITHHOLDING_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'källskatt'                    => ['code' => 'WITHHOLDING_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'återbetalning utländsk källskatt' => ['code' => 'FOREIGN_TAX_REFUND', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'återbetalning källskatt'      => ['code' => 'FOREIGN_TAX_REFUND', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'prelskatt utdelning'          => ['code' => 'WITHHOLDING_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'preliminärskatt utdelning'     => ['code' => 'WITHHOLDING_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'preliminärskatt kapitalränta'  => ['code' => 'PRELIMINARY_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'preliminärskatt'             => ['code' => 'PRELIMINARY_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'avkastningsskatt'             => ['code' => 'ACCOUNT_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'utbetalning aktielån'         => ['code' => 'LENDING_INTEREST', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'utlåningsränta'               => ['code' => 'LENDING_INTEREST', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'kreditränta'                  => ['code' => 'MARGIN_INTEREST', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'ränta'                        => ['code' => 'INTEREST_INCOME', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'swish insättning'             => ['code' => 'CASH_DEPOSIT', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'insättning'                   => ['code' => 'CASH_DEPOSIT', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'uttag'                        => ['code' => 'CASH_WITHDRAWAL', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'intern överföring'            => ['code' => 'INTERNAL_TRANSFER', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'flytt från annat pensionsbolag' => ['code' => 'INTERNAL_TRANSFER', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'värdepappersinsättning'       => ['code' => 'SECURITY_TRANSFER', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'värdepappersuttag'            => ['code' => 'SECURITY_TRANSFER', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'inbokning'                    => ['code' => 'SECURITY_TRANSFER', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'värdepappersöverföring'       => ['code' => 'SECURITY_TRANSFER', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'split'                        => ['code' => 'SPLIT', 'qty' => 1, 'cost' => 0, 'cash' => 0],
        'omvänd split'                 => ['code' => 'REVERSE_SPLIT', 'qty' => 1, 'cost' => 0, 'cash' => 0],
        'inlösen'                      => ['code' => 'REDEMPTION', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'inlösenlikvid'                => ['code' => 'REDEMPTION_CASH', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'tilldelning nyemission'       => ['code' => 'RIGHTS_ISSUE', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'nyemission'                   => ['code' => 'RIGHTS_ISSUE', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'teckning likvid'              => ['code' => 'SUBSCRIPTION', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'teckning rätter'              => ['code' => 'SUBSCRIPTION', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'teckning inlägg'              => ['code' => 'SUBSCRIPTION', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'teckning'                     => ['code' => 'SUBSCRIPTION', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'avknoppning'                  => ['code' => 'SPINOFF', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'fusion'                       => ['code' => 'MERGER', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'byte värdepapper'             => ['code' => 'NAME_OR_ISIN_CHANGE', 'qty' => 1, 'cost' => 0, 'cash' => 0],
        'namnbyte'                     => ['code' => 'NAME_OR_ISIN_CHANGE', 'qty' => 1, 'cost' => 0, 'cash' => 0],
        'fondbyte'                     => ['code' => 'FUND_SWITCH', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'kontoavgift'                  => ['code' => 'OTHER_FEE_OR_ADJUSTMENT', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'övrigt'                       => ['code' => 'OTHER_FEE_OR_ADJUSTMENT', 'qty' => 0, 'cost' => 0, 'cash' => 1],
    ];

    private const FX_SENSITIVE_BEHAVIORS = [
        'BUY',
        'SELL',
        'REDEMPTION',
        'SUBSCRIPTION',
        'RIGHTS_ISSUE',
    ];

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

    public static function computeRowHash(
        int $familyId,
        int $accountId,
        string $txDate,
        string $brokerTypeRaw,
        string $isinOrName,
        string $quantity,
        string $amountSek,
        int $intraDaySeq
    ): string {
        $payload = sprintf(
            '%d|%d|%s|%s|%s|%s|%s|%d',
            $familyId,
            $accountId,
            $txDate,
            mb_strtolower(trim($brokerTypeRaw), 'UTF-8'),
            mb_strtoupper(trim($isinOrName), 'UTF-8'),
            DecimalMath::normalize($quantity, 6),
            DecimalMath::normalize($amountSek, 2),
            $intraDaySeq
        );
        return hash('sha256', $payload);
    }

    /**
     * Importerar Avanza transaktioner.csv. Pausa i staging om okända konton finns.
     *
     * @return array<string, mixed>
     */
    public function importFromTempFile(
        TenantContext $ctx,
        string $tmpFilePath,
        string $originalFilename,
        ?int $existingBatchId = null
    ): array {
        $familyId = $ctx->requireFamilyId();
        $scan = $this->gate->scanCsvFile($familyId, $tmpFilePath, 'AVANZA_TRANSACTIONS');

        if ($scan['unknown_accounts'] !== [] && $existingBatchId === null) {
            return $this->gate->createStagedBatch(
                $ctx,
                $tmpFilePath,
                $originalFilename,
                'AVANZA_TRANSACTIONS',
                $scan
            );
        }

        if ($scan['unknown_accounts'] !== [] && $existingBatchId !== null) {
            throw new RuntimeException('Det finns fortfarande okända konton utan beslut i filen.');
        }

        $safeFilename = mb_substr(PiiScrubber::scrubString(basename($originalFilename)), 0, 255);
        $fileHash = is_file($tmpFilePath) ? (hash_file('sha256', $tmpFilePath) ?: null) : null;
        $batchId = $existingBatchId;

        if ($batchId === null) {
            $batchStmt = $this->pdo->prepare(
                "INSERT INTO import_batches (
                    family_id, account_id, source_type, original_filename, file_hash_sha256,
                    status, uploaded_by_user_id
                 ) VALUES (
                    :fid, NULL, 'AVANZA_TRANSACTIONS', :fname, :hash,
                    'STAGING', :uid
                 )"
            );
            $batchStmt->execute([
                ':fid'   => $familyId,
                ':fname' => $safeFilename,
                ':hash'  => $fileHash,
                ':uid'   => $ctx->userId,
            ]);
            $batchId = (int) $this->pdo->lastInsertId();
        }

        try {
            $colMap = $this->mapColumns($familyId, $scan['headers']);
            $typeMap = $this->loadTypeMappings($familyId);
            $headers = $scan['headers'];
            $accountColIdx = $scan['account_col_idx'];
            $knownAccounts = $scan['known_accounts'];
            $ignoredAccounts = $scan['ignored_accounts'];

            $totalRows = 0;
            $insertedNew = 0;
            $skippedDuplicates = 0;
            $skippedIgnored = 0;
            $quarantinedRows = 0;
            $intraDayCounters = [];

            $existsStmt = $this->pdo->prepare(
                'SELECT id FROM investment_transactions WHERE family_id = :fid AND row_hash = :hash LIMIT 1'
            );
            $insertTxStmt = $this->pdo->prepare(
                'INSERT INTO investment_transactions (
                    family_id, account_id, import_batch_id, family_asset_id,
                    transaction_date, settlement_date, broker_type_raw, canonical_behavior_code,
                    quantity, price_native, amount_native, amount_sek, fee_sek, tax_sek,
                    fx_rate, currency, intra_day_seq, row_hash, is_quarantined, quarantine_reason, raw_row_json
                 ) VALUES (
                    :fid, :aid, :bid, :asset_id,
                    :tx_date, :settle_date, :raw_type, :behavior,
                    :qty, :price, :amt_native, :amt_sek, :fee, :tax,
                    :fx, :ccy, :seq, :hash, 0, NULL, :raw_json
                 )'
            );
            $insertStagingStmt = $this->pdo->prepare(
                "INSERT INTO import_staging_rows (
                    family_id, import_batch_id, row_index, row_type, status,
                    parsed_json, raw_row_json, error_message
                 ) VALUES (
                    :fid, :bid, :ridx, 'INVESTMENT_TX', 'QUARANTINE',
                    :parsed, :raw, :err
                 )"
            );

            Database::transaction(function () use (
                $scan,
                $familyId,
                $batchId,
                $colMap,
                $typeMap,
                $headers,
                $accountColIdx,
                $knownAccounts,
                $ignoredAccounts,
                &$totalRows,
                &$insertedNew,
                &$skippedDuplicates,
                &$skippedIgnored,
                &$quarantinedRows,
                &$intraDayCounters,
                $existsStmt,
                $insertTxStmt,
                $insertStagingStmt
            ): void {
                foreach ($scan['data_rows'] as $rowNum => $row) {
                    $rawAcct = trim((string) ($row[$accountColIdx] ?? ''));
                    if ($rawAcct === '') {
                        continue;
                    }

                    $bidx = $this->crypto->buildAvanzaAccountBlindIndex($familyId, $rawAcct);

                    // 1. Ignorerat pensionskonto -> hoppa över helt i minnet utan att skriva någonting till DB
                    if (isset($ignoredAccounts[$bidx])) {
                        $skippedIgnored++;
                        continue;
                    }

                    if (!isset($knownAccounts[$bidx])) {
                        continue;
                    }

                    $totalRows++;
                    $accountId = (int) $knownAccounts[$bidx]['account_id'];

                    $rawDate = (string) ($row[$colMap['transaction_date']] ?? '');
                    $rawType = trim((string) ($row[$colMap['broker_type_raw']] ?? ''));
                    $rawDesc = isset($colMap['instrument_name']) ? (string) ($row[$colMap['instrument_name']] ?? '') : '';
                    $rawQty = isset($colMap['quantity']) ? (string) ($row[$colMap['quantity']] ?? '') : '';
                    $rawPrice = isset($colMap['price_native']) ? (string) ($row[$colMap['price_native']] ?? '') : '';
                    $rawAmt = isset($colMap['amount_sek']) ? (string) ($row[$colMap['amount_sek']] ?? '') : '';
                    $rawFee = isset($colMap['fee_sek']) ? (string) ($row[$colMap['fee_sek']] ?? '') : '';
                    $rawTax = isset($colMap['tax_sek']) ? (string) ($row[$colMap['tax_sek']] ?? '') : '';
                    $rawCcy = isset($colMap['currency']) ? strtoupper(trim((string) ($row[$colMap['currency']] ?? 'SEK'))) : 'SEK';
                    $rawIsin = isset($colMap['isin']) ? strtoupper(trim((string) ($row[$colMap['isin']] ?? ''))) : '';
                    $rawFx = isset($colMap['fx_rate']) ? (string) ($row[$colMap['fx_rate']] ?? '') : '';
                    $rawSettle = isset($colMap['settlement_date']) ? (string) ($row[$colMap['settlement_date']] ?? '') : '';

                    if ($rawCcy === '' || $rawCcy === '-') {
                        $rawCcy = 'SEK';
                    }

                    $txDate = BankRowNormalizer::normalizeDate($rawDate);
                    $settleDate = $rawSettle !== '' ? BankRowNormalizer::normalizeDate($rawSettle) : null;
                    $instrumentName = BankRowNormalizer::cleanDescription($rawDesc);
                    $qty = $this->parseOptionalDecimal($rawQty, 6, '0.000000');
                    $priceNative = $rawPrice !== '' && $rawPrice !== '-' ? $this->parseOptionalNullableDecimal($rawPrice, 6) : null;
                    $amtSek = $this->parseOptionalDecimal($rawAmt, 2, '0.00');
                    $feeSek = $this->parseOptionalDecimal($rawFee, 2, '0.00');
                    $taxSek = $this->parseOptionalDecimal($rawTax, 2, '0.00');

                    $behaviorInfo = $this->resolveBehavior($rawType, $typeMap);
                    $behaviorCode = $behaviorInfo['code'];

                    $scrubbedRawJson = $this->buildScrubbedRawJson($headers, $row, $accountColIdx);

                    // Validera grundfält
                    if ($txDate === null || $rawType === '') {
                        $insertStagingStmt->execute([
                            ':fid'    => $familyId,
                            ':bid'    => $batchId,
                            ':ridx'   => (int) $rowNum,
                            ':parsed' => PiiScrubber::scrubToJson([
                                'transaction_date' => $txDate,
                                'broker_type_raw'  => $rawType,
                                'instrument_name'  => $instrumentName,
                                'isin'             => $rawIsin,
                                'amount_sek'       => $amtSek,
                                'currency'         => $rawCcy,
                            ]),
                            ':raw'    => $scrubbedRawJson,
                            ':err'    => 'Ogiltigt transaktionsdatum eller saknad transaktionstyp.',
                        ]);
                        $quarantinedRows++;
                        continue;
                    }

                    // FX = 1.0-skydd / Preliminär utlandsaffär-karantän
                    $fxCheck = $this->evaluateForeignExchange($txDate, $rawCcy, $rawFx, $qty, $priceNative, $amtSek, $behaviorCode);
                    if ($fxCheck['quarantine']) {
                        $insertStagingStmt->execute([
                            ':fid'    => $familyId,
                            ':bid'    => $batchId,
                            ':ridx'   => (int) $rowNum,
                            ':parsed' => PiiScrubber::scrubToJson([
                                'transaction_date'        => $txDate,
                                'broker_type_raw'         => $rawType,
                                'canonical_behavior_code' => $behaviorCode,
                                'instrument_name'         => $instrumentName,
                                'isin'                    => $rawIsin,
                                'quantity'                => $qty,
                                'price_native'            => $priceNative,
                                'amount_sek'              => $amtSek,
                                'currency'                => $rawCcy,
                            ]),
                            ':raw'    => $scrubbedRawJson,
                            ':err'    => $fxCheck['reason'],
                        ]);
                        $quarantinedRows++;
                        continue;
                    }

                    $fxRate = $fxCheck['fx_rate'];
                    $amtNative = ($rawCcy !== 'SEK' && DecimalMath::compare($fxRate, '0', 6) > 0)
                        ? DecimalMath::div($amtSek, $fxRate, 2)
                        : $amtSek;

                    // Skapa eller matcha global_asset + family_asset om raden avser ett värdepapper
                    $familyAssetId = null;
                    if ($rawIsin !== '' || ($instrumentName !== '' && !in_array($behaviorCode, ['CASH_DEPOSIT', 'CASH_WITHDRAWAL', 'INTERNAL_TRANSFER', 'INTEREST_INCOME', 'ACCOUNT_TAX', 'PRELIMINARY_TAX'], true))) {
                        $familyAssetId = $this->resolveOrCreateFamilyAsset(
                            $familyId,
                            $rawIsin !== '' ? $rawIsin : null,
                            $instrumentName !== '' ? $instrumentName : ($rawIsin ?: 'Okänt värdepapper'),
                            $rawCcy,
                            $behaviorCode
                        );
                    }

                    $hashKey = $txDate . '|' . $accountId . '|' . $rawType . '|' . ($rawIsin !== '' ? $rawIsin : $instrumentName) . '|' . $qty . '|' . $amtSek;
                    $intraDayCounters[$hashKey] = ($intraDayCounters[$hashKey] ?? 0) + 1;
                    $seq = $intraDayCounters[$hashKey];

                    $rowHash = self::computeRowHash(
                        $familyId,
                        $accountId,
                        $txDate,
                        $rawType,
                        $rawIsin !== '' ? $rawIsin : $instrumentName,
                        $qty,
                        $amtSek,
                        $seq
                    );

                    $existsStmt->execute([':fid' => $familyId, ':hash' => $rowHash]);
                    if ($existsStmt->fetch() !== false) {
                        $skippedDuplicates++;
                        continue;
                    }

                    $insertTxStmt->execute([
                        ':fid'         => $familyId,
                        ':aid'         => $accountId,
                        ':bid'         => $batchId,
                        ':asset_id'    => $familyAssetId,
                        ':tx_date'     => $txDate,
                        ':settle_date' => $settleDate,
                        ':raw_type'    => mb_substr($rawType, 0, 120),
                        ':behavior'    => $behaviorCode,
                        ':qty'         => $qty,
                        ':price'       => $priceNative,
                        ':amt_native'  => $amtNative,
                        ':amt_sek'     => $amtSek,
                        ':fee'         => DecimalMath::abs($feeSek, 2),
                        ':tax'         => DecimalMath::abs($taxSek, 2),
                        ':fx'          => $fxRate,
                        ':ccy'         => mb_substr($rawCcy, 0, 3),
                        ':seq'         => $seq,
                        ':hash'        => $rowHash,
                        ':raw_json'    => $scrubbedRawJson,
                    ]);
                    $insertedNew++;
                }
            });

            // Kör deterministisk Corporate Action- & GAV-omräkning
            $engine = new CorporateActionEngine($this->pdo);
            $recalc = $engine->recalculateForFamily($familyId, true);

            $summaryPayload = [
                'gate_status'              => 'COMPLETED',
                'total_rows'               => $totalRows,
                'inserted_new'             => $insertedNew,
                'skipped_duplicates'       => $skippedDuplicates,
                'skipped_ignored_accounts' => $skippedIgnored,
                'quarantined_rows'         => $quarantinedRows,
                'auto_linked_isin_pairs'   => $recalc['auto_linked_pairs'],
            ];

            $this->pdo->prepare(
                "UPDATE import_batches
                 SET status = 'COMMITTED',
                     total_rows = :total,
                     inserted_new = :inserted,
                     skipped_duplicates = :dups,
                     skipped_ignored_accounts = :ignored,
                     quarantined_rows = :quar,
                     summary_json = :summary,
                     committed_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND family_id = :fid"
            )->execute([
                ':total'    => $totalRows,
                ':inserted' => $insertedNew,
                ':dups'     => $skippedDuplicates,
                ':ignored'  => $skippedIgnored,
                ':quar'     => $quarantinedRows,
                ':summary'  => PiiScrubber::scrubToJson($summaryPayload),
                ':id'       => $batchId,
                ':fid'      => $familyId,
            ]);

            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                'AVANZA_TRANSACTIONS_IMPORTED',
                'import_batch',
                (string) $batchId,
                $summaryPayload
            );

            return [
                'status'                   => 'COMMITTED',
                'batch_id'                 => $batchId,
                'source_type'              => 'AVANZA_TRANSACTIONS',
                'filename'                 => $safeFilename,
                'total_rows'               => $totalRows,
                'inserted_new'             => $insertedNew,
                'skipped_duplicates'       => $skippedDuplicates,
                'skipped_ignored_accounts' => $skippedIgnored,
                'quarantined_rows'         => $quarantinedRows,
                'auto_linked_isin_pairs'   => $recalc['auto_linked_pairs'],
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
     * Kontrollerar FX = 1.0 eller saknad växelkurs på utländska transaktioner.
     *
     * @return array{quarantine: bool, reason: string, fx_rate: string}
     */
    private function evaluateForeignExchange(
        string $txDate,
        string $currency,
        string $rawFx,
        string $qty,
        ?string $priceNative,
        string $amtSek,
        string $behaviorCode
    ): array {
        if ($currency === 'SEK') {
            return ['quarantine' => false, 'reason' => '', 'fx_rate' => '1.000000'];
        }

        if (!in_array($behaviorCode, self::FX_SENSITIVE_BEHAVIORS, true)) {
            $absQty = DecimalMath::abs($qty, 6);
            $absAmt = DecimalMath::abs($amtSek, 2);
            if (DecimalMath::compare($absQty, '0', 6) > 0
                && $priceNative !== null
                && DecimalMath::compare($priceNative, '0', 6) > 0
                && DecimalMath::compare($absAmt, '0', 2) > 0
            ) {
                $nativeTotal = DecimalMath::mul($absQty, $priceNative, 6);
                if (DecimalMath::compare($nativeTotal, '0', 6) > 0) {
                    $impliedFx = DecimalMath::div($absAmt, $nativeTotal, 6);
                    if (DecimalMath::compare($impliedFx, '0', 6) > 0 && !$this->isNearOne($impliedFx)) {
                        return ['quarantine' => false, 'reason' => '', 'fx_rate' => $impliedFx];
                    }
                }
            }
            $stored = $this->lookupFxRate($currency, $txDate);
            return ['quarantine' => false, 'reason' => '', 'fx_rate' => $stored ?? '1.000000'];
        }

        // 1. Om uttrycklig valutakurskolumn finns i CSV:n
        if (trim($rawFx) !== '' && trim($rawFx) !== '-') {
            $parsedFx = $this->parseOptionalNullableDecimal($rawFx, 6);
            if ($parsedFx === null || DecimalMath::compare($parsedFx, '0', 6) <= 0 || $this->isNearOne($parsedFx)) {
                return [
                    'quarantine' => true,
                    'reason'     => sprintf('Preliminär utlandsaffär (%s): växelkurs saknas eller är 1.0.', $currency),
                    'fx_rate'    => '1.000000',
                ];
            }
            return ['quarantine' => false, 'reason' => '', 'fx_rate' => $parsedFx];
        }

        // 2. Härled växelkurs från Belopp / (Antal * Kurs) om antal & pris finns
        $absQty = DecimalMath::abs($qty, 6);
        $absAmt = DecimalMath::abs($amtSek, 2);
        if (DecimalMath::compare($absQty, '0', 6) > 0 && $priceNative !== null && DecimalMath::compare($priceNative, '0', 6) > 0 && DecimalMath::compare($absAmt, '0', 2) > 0) {
            $nativeTotal = DecimalMath::mul($absQty, $priceNative, 6);
            $impliedFx = DecimalMath::div($absAmt, $nativeTotal, 6);
            if ($this->isNearOne($impliedFx)) {
                return [
                    'quarantine' => true,
                    'reason'     => sprintf('Preliminär utlandsaffär (%s): härledd växelkurs är ~1.0 (%s).', $currency, $impliedFx),
                    'fx_rate'    => '1.000000',
                ];
            }
            return ['quarantine' => false, 'reason' => '', 'fx_rate' => $impliedFx];
        }

        // 3. Kassaflöde i utländsk valuta (t.ex. utdelning/källskatt) — slå upp fx_rates
        $storedFx = $this->lookupFxRate($currency, $txDate);
        if ($storedFx === null || $this->isNearOne($storedFx)) {
            return [
                'quarantine' => true,
                'reason'     => sprintf('Växelkurs för %s/SEK saknas eller är 1.0 per %s (preliminär avräkning).', $currency, $txDate),
                'fx_rate'    => '1.000000',
            ];
        }

        return ['quarantine' => false, 'reason' => '', 'fx_rate' => $storedFx];
    }

    private function isNearOne(string $fx): bool
    {
        return DecimalMath::compare($fx, '0.980000', 6) >= 0 && DecimalMath::compare($fx, '1.020000', 6) <= 0;
    }

    private function lookupFxRate(string $baseCurrency, string $txDate): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT rate FROM fx_rates
             WHERE base_currency = :ccy AND quote_currency = 'SEK' AND rate_date <= :dt
             ORDER BY rate_date DESC
             LIMIT 1"
        );
        $stmt->execute([':ccy' => $baseCurrency, ':dt' => $txDate]);
        $val = $stmt->fetchColumn();
        return $val !== false ? DecimalMath::normalize((string) $val, 6) : null;
    }

    /**
     * @param list<string> $headers
     * @return array<string, int>
     */
    private function mapColumns(int $familyId, array $headers): array
    {
        $aliases = [
            'datum'                    => 'transaction_date',
            'affärsdag'                => 'transaction_date',
            'likviddag'                => 'settlement_date',
            'konto'                    => 'account_number',
            'typ av transaktion'       => 'broker_type_raw',
            'transaktionstyp'          => 'broker_type_raw',
            'värdepapper/beskrivning'  => 'instrument_name',
            'värdepapper / beskrivning'=> 'instrument_name',
            'beskrivning'              => 'instrument_name',
            'namn'                     => 'instrument_name',
            'antal'                    => 'quantity',
            'kurs'                     => 'price_native',
            'belopp'                   => 'amount_sek',
            'courtage'                 => 'fee_sek',
            'källskatt'                => 'tax_sek',
            'skatt'                    => 'tax_sek',
            'valuta'                   => 'currency',
            'transaktionsvaluta'       => 'currency',
            'valutakurs'               => 'fx_rate',
            'isin'                     => 'isin',
            'resultat'                 => 'realized_result_sek',
        ];

        try {
            $stmt = $this->pdo->prepare(
                "SELECT source_header, canonical_field
                 FROM column_header_aliases
                 WHERE is_active = 1
                   AND source_profile = 'AVANZA_TRANSACTIONS'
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
            // Standardalias räcker
        }

        $map = [];
        foreach ($headers as $idx => $h) {
            $norm = BankRowNormalizer::normalizeHeader((string) $h);
            if ($norm !== '' && isset($aliases[$norm])) {
                $canonical = $aliases[$norm];
                if (!isset($map[$canonical])) {
                    $map[$canonical] = (int) $idx;
                }
            }
        }

        if (!isset($map['transaction_date'], $map['broker_type_raw'])) {
            throw new RuntimeException('Avanza transaktionsfil saknar obligatoriska kolumner (Datum, Typ av transaktion).');
        }

        return $map;
    }

    /**
     * @return array<string, array{code: string, qty: int, cost: int, cash: int}>
     */
    private function loadTypeMappings(int $familyId): array
    {
        $map = self::BUILTIN_TYPE_MAPPINGS;

        try {
            $stmt = $this->pdo->prepare(
                "SELECT broker_type_raw, canonical_behavior_code, affects_quantity, affects_cost_basis, affects_cash
                 FROM transaction_type_mappings
                 WHERE is_active = 1 AND institution = 'AVANZA' AND (family_id IS NULL OR family_id = :fid)
                 ORDER BY CASE WHEN family_id IS NULL THEN 0 ELSE 1 END ASC"
            );
            $stmt->execute([':fid' => $familyId]);
            foreach ($stmt->fetchAll() as $r) {
                $key = mb_strtolower(trim((string) $r['broker_type_raw']), 'UTF-8');
                if ($key !== '') {
                    $map[$key] = [
                        'code' => (string) $r['canonical_behavior_code'],
                        'qty'  => (int) $r['affects_quantity'],
                        'cost' => (int) $r['affects_cost_basis'],
                        'cash' => (int) $r['affects_cash'],
                    ];
                }
            }
        } catch (\Throwable) {
            // Använd inbyggda mappningar
        }

        return $map;
    }

    /**
     * @param array<string, array{code: string, qty: int, cost: int, cash: int}> $typeMap
     * @return array{code: string, qty: int, cost: int, cash: int}
     */
    private function resolveBehavior(string $rawType, array $typeMap): array
    {
        $norm = mb_strtolower(trim($rawType), 'UTF-8');
        if (isset($typeMap[$norm])) {
            return $typeMap[$norm];
        }

        // Matcha längsta delsträng först så att t.ex. "utländsk källskatt" inte skuggas av kortare nyckel
        $sortedKeys = array_keys($typeMap);
        usort($sortedKeys, static fn (string $a, string $b): int => mb_strlen((string) $b, 'UTF-8') <=> mb_strlen((string) $a, 'UTF-8'));

        foreach ($sortedKeys as $key) {
            if (str_contains($norm, (string) $key)) {
                return $typeMap[$key];
            }
        }

        return ['code' => 'OTHER_FEE_OR_ADJUSTMENT', 'qty' => 0, 'cost' => 0, 'cash' => 1];
    }

    private function resolveOrCreateFamilyAsset(int $familyId, ?string $isin, string $name, string $currency, string $behaviorCode = ''): int
    {
        $cleanIsin = $isin !== null && trim($isin) !== '' && trim($isin) !== '-' ? strtoupper(trim($isin)) : null;
        $cleanName = mb_substr(trim($name), 0, 160);
        $cleanCcy = mb_substr(strtoupper(trim($currency)), 0, 3) ?: 'SEK';
        $hasStatusCol = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status');

        if ($cleanIsin !== null) {
            $find = $this->pdo->prepare(
                'SELECT id' . ($hasStatusCol ? ', status' : '') . ' FROM family_assets WHERE family_id = :fid AND isin = :isin ORDER BY id DESC LIMIT 1'
            );
            $find->execute([':fid' => $familyId, ':isin' => $cleanIsin]);
            $existing = $find->fetch();
            if (is_array($existing)) {
                $existingId = (int) $existing['id'];
                if ($hasStatusCol && strtoupper($behaviorCode) === 'BUY' && strtoupper((string) ($existing['status'] ?? '')) === 'WATCHLIST') {
                    $this->pdo->prepare("UPDATE family_assets SET status = 'ACTIVE', is_active = 1 WHERE id = :id AND family_id = :fid")
                        ->execute([':id' => $existingId, ':fid' => $familyId]);
                }
                return $existingId;
            }
        } else {
            $findByName = $this->pdo->prepare(
                'SELECT id' . ($hasStatusCol ? ', status' : '') . ' FROM family_assets WHERE family_id = :fid AND LOWER(name) = LOWER(:name) ORDER BY id DESC LIMIT 1'
            );
            $findByName->execute([':fid' => $familyId, ':name' => $cleanName]);
            $existing = $findByName->fetch();
            if (is_array($existing)) {
                $existingId = (int) $existing['id'];
                if ($hasStatusCol && strtoupper($behaviorCode) === 'BUY' && strtoupper((string) ($existing['status'] ?? '')) === 'WATCHLIST') {
                    $this->pdo->prepare("UPDATE family_assets SET status = 'ACTIVE', is_active = 1 WHERE id = :id AND family_id = :fid")
                        ->execute([':id' => $existingId, ':fid' => $familyId]);
                }
                return $existingId;
            }
        }

        $isSub = ($cleanIsin !== null && CorporateActionEngine::isCorporateActionSubIsin($cleanIsin))
            || CorporateActionEngine::isCorporateActionSubName($cleanName)
            || in_array(strtoupper($behaviorCode), ['RIGHTS_ALLOTMENT', 'RIGHTS_EXERCISE_OUT', 'SUBSCRIPTION_DELIVERY_IN', 'SUBSCRIPTION_PAYMENT_CASH'], true);
        $assetType = 'STOCK';
        $exposureDir = null;
        if ($isSub) {
            $assetType = 'CORPORATE_ACTION_SUB';
        } elseif (CorporateActionEngine::isCertificateName($cleanName)) {
            $assetType = 'CERTIFICATE';
            $exposureDir = CorporateActionEngine::detectCertificateDirection($cleanName);
        } elseif (CorporateActionEngine::isEtfName($cleanName)) {
            $assetType = 'ETF';
        } elseif (CorporateActionEngine::isFundName($cleanName)) {
            $assetType = 'FUND';
        }

        $globalAssetId = $this->resolveOrCreateGlobalAsset($cleanIsin, $cleanName, $cleanCcy);

        $cols = ['family_id', 'global_asset_id', 'isin', 'name', 'asset_type', 'currency', 'is_active'];
        $vals = [':fid', ':gid', ':isin', ':name', ':atype', ':ccy', '1'];
        $params = [
            ':fid'   => $familyId,
            ':gid'   => $globalAssetId,
            ':isin'  => $cleanIsin,
            ':name'  => $cleanName,
            ':atype' => $assetType,
            ':ccy'   => $cleanCcy,
        ];
        if ($hasStatusCol) {
            $cols[] = 'status';
            $vals[] = ':status';
            $params[':status'] = 'ACTIVE';
        }
        if ($exposureDir !== null && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'exposure_direction')) {
            $cols[] = 'exposure_direction';
            $vals[] = ':edir';
            $params[':edir'] = $exposureDir;
        }

        $sql = 'INSERT INTO family_assets (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    private function resolveOrCreateGlobalAsset(?string $isin, string $name, string $currency): ?int
    {
        if ($isin === null) {
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT id FROM global_assets WHERE isin = :isin LIMIT 1');
        $stmt->execute([':isin' => $isin]);
        $existing = $stmt->fetchColumn();
        if ($existing !== false) {
            return (int) $existing;
        }

        $this->pdo->prepare(
            "INSERT INTO global_assets (isin, name, asset_type, currency, is_active)
             VALUES (:isin, :name, 'STOCK', :ccy, 1)"
        )->execute([
            ':isin' => $isin,
            ':name' => $name,
            ':ccy'  => $currency,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function parseOptionalDecimal(string $raw, int $scale, string $default): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '-') {
            return $default;
        }
        $norm = BankRowNormalizer::normalizeAmount($trimmed);
        if ($norm === null) {
            try {
                return DecimalMath::normalize($trimmed, $scale);
            } catch (Throwable) {
                return $default;
            }
        }
        return DecimalMath::normalize($norm, $scale);
    }

    private function parseOptionalNullableDecimal(string $raw, int $scale): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '-') {
            return null;
        }
        try {
            return DecimalMath::normalize($trimmed, $scale);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param list<string> $headers
     * @param list<string> $row
     */
    private function buildScrubbedRawJson(array $headers, array $row, int $accountColIdx): string
    {
        $assoc = [];
        foreach ($row as $idx => $val) {
            if ((int) $idx === $accountColIdx) {
                continue; // Lagra aldrig kontonummerkolumnen i raw_row_json
            }
            $key = isset($headers[$idx]) && trim($headers[$idx]) !== ''
                ? trim($headers[$idx])
                : ('col_' . ($idx + 1));
            $assoc[$key] = $val;
        }
        return PiiScrubber::scrubToJson($assoc);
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
