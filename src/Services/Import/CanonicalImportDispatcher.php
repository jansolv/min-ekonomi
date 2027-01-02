<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Transactions\CategorizationPipeline;
use MinEkonomi\Services\Transactions\TransferMatcher;
use PDO;
use RuntimeException;

/**
 * Deterministisk router och radparsare för alla 4 kanoniska måldomäner (Fas 1.4.5, Zero AI Math):
 *   1. BANK_TRANSACTIONS       -> bank_transactions + TransferMatcher + CategorizationPipeline
 *   2. INVESTMENT_TRANSACTIONS -> investment_transactions + CorporateActionEngine
 *   3. INVESTMENT_POSITIONS    -> position_snapshots + daily_prices (implicerad NAV) + CorporateActionEngine
 *   4. ACCOUNT_BALANCES        -> BalanceImportService (account_balance_snapshots)
 *
 * Stöder även ren minnesparsning (`parseRowsForPreview`) utan DB-skrivning för Universal Pre-Import Gate.
 */
final class CanonicalImportDispatcher
{
    private const BUILTIN_TYPE_MAPPINGS = [
        'köp'                            => ['code' => 'BUY', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'buy'                            => ['code' => 'BUY', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'sälj'                           => ['code' => 'SELL', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'sell'                           => ['code' => 'SELL', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'utdelning'                      => ['code' => 'DIVIDEND', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'dividend'                       => ['code' => 'DIVIDEND', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'utländsk källskatt'             => ['code' => 'WITHHOLDING_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'källskatt'                      => ['code' => 'WITHHOLDING_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'återbetalning utländsk källskatt' => ['code' => 'FOREIGN_TAX_REFUND', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'återbetalning källskatt'        => ['code' => 'FOREIGN_TAX_REFUND', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'tax refund'                     => ['code' => 'FOREIGN_TAX_REFUND', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'prelskatt utdelning'            => ['code' => 'WITHHOLDING_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'preliminärskatt utdelning'       => ['code' => 'WITHHOLDING_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'preliminärskatt kapitalränta'   => ['code' => 'PRELIMINARY_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'preliminärskatt'               => ['code' => 'PRELIMINARY_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'avkastningsskatt'               => ['code' => 'ACCOUNT_TAX', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'utbetalning aktielån'           => ['code' => 'LENDING_INTEREST', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'utlåningsränta'                 => ['code' => 'LENDING_INTEREST', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'kreditränta'                    => ['code' => 'MARGIN_INTEREST', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'ränta'                          => ['code' => 'INTEREST_INCOME', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'swish insättning'               => ['code' => 'CASH_DEPOSIT', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'insättning'                     => ['code' => 'CASH_DEPOSIT', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'deposit'                        => ['code' => 'CASH_DEPOSIT', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'uttag'                          => ['code' => 'CASH_WITHDRAWAL', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'withdrawal'                     => ['code' => 'CASH_WITHDRAWAL', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'intern överföring'              => ['code' => 'INTERNAL_TRANSFER', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'flytt från annat pensionsbolag' => ['code' => 'INTERNAL_TRANSFER', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'värdepappersinsättning'         => ['code' => 'SECURITY_TRANSFER', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'värdepappersuttag'              => ['code' => 'SECURITY_TRANSFER', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'inbokning'                      => ['code' => 'SECURITY_TRANSFER', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'värdepappersöverföring'         => ['code' => 'SECURITY_TRANSFER', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'split'                          => ['code' => 'SPLIT', 'qty' => 1, 'cost' => 0, 'cash' => 0],
        'omvänd split'                   => ['code' => 'REVERSE_SPLIT', 'qty' => 1, 'cost' => 0, 'cash' => 0],
        'inlösen'                        => ['code' => 'REDEMPTION', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'inlösenlikvid'                  => ['code' => 'REDEMPTION_CASH', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'tilldelning nyemission'         => ['code' => 'RIGHTS_ISSUE', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'nyemission'                     => ['code' => 'RIGHTS_ISSUE', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'teckning likvid'                => ['code' => 'SUBSCRIPTION', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'teckning rätter'                => ['code' => 'SUBSCRIPTION', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'teckning inlägg'                => ['code' => 'SUBSCRIPTION', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'teckning'                       => ['code' => 'SUBSCRIPTION', 'qty' => 1, 'cost' => 1, 'cash' => 1],
        'avknoppning'                    => ['code' => 'SPINOFF', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'fusion'                         => ['code' => 'MERGER', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'byte värdepapper'               => ['code' => 'NAME_OR_ISIN_CHANGE', 'qty' => 1, 'cost' => 0, 'cash' => 0],
        'namnbyte'                       => ['code' => 'NAME_OR_ISIN_CHANGE', 'qty' => 1, 'cost' => 0, 'cash' => 0],
        'fondbyte'                       => ['code' => 'FUND_SWITCH', 'qty' => 1, 'cost' => 1, 'cash' => 0],
        'kontoavgift'                    => ['code' => 'OTHER_FEE_OR_ADJUSTMENT', 'qty' => 0, 'cost' => 0, 'cash' => 1],
        'övrigt'                         => ['code' => 'SECURITY_QTY_ADJUST', 'qty' => 1, 'cost' => 0, 'cash' => 0],
    ];

    private ?PDO $injectedPdo;
    private CryptoService $crypto;

    public function __construct(?PDO $pdo = null, ?CryptoService $crypto = null)
    {
        $this->injectedPdo = $pdo;
        $this->crypto = $crypto ?? new CryptoService();
    }

    private function db(): PDO
    {
        return Database::resolveLive($this->injectedPdo);
    }

    /**
     * Parsar råtabellen i minnet enligt en deklarativ profil utan att skriva till DB.
     *
     * @param array<string, mixed> $extracted
     * @param array<string, mixed> $profile
     * @param array<string, int> $accountResolutionMap bidx => account_id (0 = ignored)
     * @param array<string, string> $overrideTypeMappings raw_type_normalized => primitive_code
     * @return array{
     *   rows: list<array<string, mixed>>,
     *   valid_count: int,
     *   invalid_count: int,
     *   ignored_count: int,
     *   ignored_info_count: int,
     *   total_data_rows: int,
     *   validity_pct: int,
     *   unknown_transaction_types: list<string>,
     *   paired_issue_duplicates: array{count: int, samples: list<array<string, mixed>>, deduplicate_active: bool},
     *   detected_accounts: list<array{bidx: string, label_masked: string, raw_identifier: string, row_count: int}>,
     *   snapshot_date_resolved: ?string
     * }
     */
    public function parseWithProfile(
        int $familyId,
        array $extracted,
        array $profile,
        array $accountResolutionMap = [],
        ?int $fallbackAccountId = null,
        ?string $overrideSnapshotDate = null,
        array $overrideTypeMappings = [],
        ?bool $deduplicatePairedIssueQty = null
    ): array {
        $rows = is_array($extracted['rows'] ?? null) ? $extracted['rows'] : [];
        $targetDomain = strtoupper(trim((string) ($profile['target_domain'] ?? 'BANK_TRANSACTIONS')));
        $sourceName = trim((string) ($profile['source_name'] ?? 'Okänd källa'));
        $pJson = is_array($profile['profile_json'] ?? null) ? $profile['profile_json'] : [];

        $headerRowIdx = isset($pJson['header_row_index']) ? (int) $pJson['header_row_index'] : 0;
        $headers = ImportProfileMatcher::extractHeadersAtRow($rows, $headerRowIdx);
        $colIdxByName = [];
        foreach ($headers as $idx => $h) {
            if ($h !== '' && !isset($colIdxByName[$h])) {
                $colIdxByName[$h] = $idx;
            }
            $norm = BankRowNormalizer::normalizeHeader($h);
            if ($norm !== '' && !isset($colIdxByName['__norm:' . $norm])) {
                $colIdxByName['__norm:' . $norm] = $idx;
            }
        }

        $colMap = is_array($pJson['column_map'] ?? null) ? $pJson['column_map'] : [];
        $colMap = ImportFormatAnalyzer::normalizeColumnMap($colMap, $targetDomain);
        $rules = is_array($pJson['parsing_rules'] ?? null) ? $pJson['parsing_rules'] : [];
        $accountSource = is_array($pJson['account_source'] ?? null) ? $pJson['account_source'] : ['mode' => 'NONE'];
        $valueMappings = is_array($pJson['value_mappings']['transaction_type'] ?? null)
            ? $pJson['value_mappings']['transaction_type']
            : [];

        $invertSign = !empty($rules['invert_amount_sign']);
        $dateFormat = (string) ($rules['date_format'] ?? 'YYYY-MM-DD');
        $decimalSep = (($rules['decimal_separator'] ?? ',') === '.') ? '.' : ',';

        $filenameClean = (string) ($extracted['filename_clean'] ?? '');
        $resolvedSnapshotDate = $this->resolveSnapshotDate($rows, $rules, $overrideSnapshotDate, $filenameClean);
        if ($resolvedSnapshotDate === null && $targetDomain === 'INVESTMENT_POSITIONS') {
            $resolvedSnapshotDate = date('Y-m-d');
        }

        $profileId = isset($profile['id']) && (int) $profile['id'] > 0 ? (int) $profile['id'] : null;
        $dedupPairedActive = $deduplicatePairedIssueQty !== null
            ? $deduplicatePairedIssueQty
            : (isset($profile['deduplicate_paired_issue_qty'])
                ? !empty($profile['deduplicate_paired_issue_qty'])
                : (!isset($rules['deduplicate_paired_issue_qty']) || !empty($rules['deduplicate_paired_issue_qty'])));

        // Primitiv-mappning (4-nivås DB-uppslag + ev. session-overrides)
        $hasTypeTable = CorporateActionEngine::hasTable($this->db(), 'import_type_mappings');
        $primitiveLookup = ImportPrimitiveRegistry::loadResolvedMappings($this->db(), $familyId, $profileId);
        foreach ($valueMappings as $rawVmKey => $vmCode) {
            $vmNorm = ImportPrimitiveRegistry::normalizeRawType((string) $rawVmKey);
            $vmPrim = ImportPrimitiveRegistry::toPrimitive((string) $vmCode);
            if ($vmNorm !== '' && $vmPrim !== null && !isset($primitiveLookup[$vmNorm])) {
                $primitiveLookup[$vmNorm] = [
                    'primitive_code'  => $vmPrim,
                    'source'          => 'PROFILE',
                    'priority'        => 3,
                    'raw_type_sample' => (string) $rawVmKey,
                    'confidence'      => 100,
                    'ai_reason'       => null,
                ];
            }
        }
        foreach ($overrideTypeMappings as $ovKey => $ovVal) {
            $ovNorm = ImportPrimitiveRegistry::normalizeRawType((string) $ovKey);
            $ovPrim = ImportPrimitiveRegistry::toPrimitive((string) $ovVal);
            if ($ovNorm !== '' && $ovPrim !== null) {
                $primitiveLookup[$ovNorm] = [
                    'primitive_code'  => $ovPrim,
                    'source'          => 'OVERRIDE',
                    'priority'        => 0,
                    'raw_type_sample' => (string) $ovKey,
                    'confidence'      => 100,
                    'ai_reason'       => null,
                ];
            }
        }
        $typeLookup = $this->loadTypeMappings($familyId, $sourceName, $valueMappings);

        // Metadata-cell för konto om mode === 'METADATA_CELL'
        $metadataRawAccount = null;
        if (strtoupper((string) ($accountSource['mode'] ?? '')) === 'METADATA_CELL') {
            $metadataRawAccount = $this->extractMetadataAccount($rows, $accountSource, $headerRowIdx);
        }

        $acctMode = strtoupper((string) ($accountSource['mode'] ?? 'NONE'));
        $acctColIdx = ($acctMode === 'COLUMN' && isset($accountSource['column_name']))
            ? $this->resolveColIndex((string) $accountSource['column_name'], $colIdxByName)
            : null;
        if ($acctColIdx === null) {
            foreach (['account', 'account_ref', 'account_name', 'external_account_ref', 'account_number'] as $acctAliasKey) {
                if (isset($colMap[$acctAliasKey]) && (is_string($colMap[$acctAliasKey]) || is_int($colMap[$acctAliasKey]))) {
                    $acctColIdx = $this->resolveColIndex($colMap[$acctAliasKey], $colIdxByName);
                    if ($acctColIdx !== null) {
                        break;
                    }
                }
            }
        }
        if ($acctColIdx === null && in_array($targetDomain, ['INVESTMENT_TRANSACTIONS', 'INVESTMENT_POSITIONS'], true)) {
            if (isset($colIdxByName['__norm:kontonummer'])) {
                $acctColIdx = $colIdxByName['__norm:kontonummer'];
            } elseif (isset($colIdxByName['__norm:konto'])) {
                $acctColIdx = $colIdxByName['__norm:konto'];
            }
        }

        $skipFooterPatterns = is_array($rules['skip_footer_patterns'] ?? null)
            ? array_values(array_filter(array_map(static fn ($p): string => mb_strtolower(trim((string) $p), 'UTF-8'), $rules['skip_footer_patterns'])))
            : [];
        $normHeaderList = array_values(array_filter(array_map(
            static fn (string $h): string => preg_replace('/[\s.:]+/u', '', mb_strtolower(trim($h), 'UTF-8')) ?? '',
            $headers
        )));

        $detectedAccountsMap = [];
        $unknownTxTypes = [];
        $parsedRows = [];
        $validCount = 0;
        $invalidCount = 0;
        $ignoredCount = 0;
        $ignoredInfoCount = 0;
        $totalDataRows = 0;
        $closingBalanceSek = null;
        $closingBalanceDate = null;

        $dataStartIdx = isset($rules['data_start_row_index']) && is_numeric($rules['data_start_row_index'])
            ? max($headerRowIdx + 1, (int) $rules['data_start_row_index'])
            : ($headerRowIdx + 1);

        $rowCount = count($rows);
        for ($i = $dataStartIdx; $i < $rowCount; $i++) {
            $cells = $rows[$i]['cells'] ?? [];
            $nonEmpty = false;
            foreach ($cells as $c) {
                if (trim((string) $c) !== '') {
                    $nonEmpty = true;
                    break;
                }
            }
            if (!$nonEmpty) {
                continue;
            }

            // Hoppa över uppenbara summa-/saldorader, sidnummer, upprepade sidrubriker, sidfötter och lagtext
            // före $totalDataRows++ så att de aldrig drar ned valid_ratio / validity_pct
            $firstCellLower = mb_strtolower(trim((string) ($cells[0] ?? '')), 'UTF-8');
            if (in_array($firstCellLower, ['summa', 'totalt', 'total', 'summa:', 'ingående saldo', 'utgående saldo', 'slutsaldo', 'closing balance', 'ending balance', 'överfört', 'transport'], true)) {
                if (in_array($firstCellLower, ['utgående saldo', 'slutsaldo', 'closing balance', 'ending balance'], true)) {
                    $balCand = $this->readMappedCell($cells, $colMap, $colIdxByName, ['running_balance_sek', 'balance', 'amount', 'amount_sek']);
                    if ($balCand === '') {
                        for ($ci = count($cells) - 1; $ci >= 1; $ci--) {
                            $cv = trim((string) ($cells[$ci] ?? ''));
                            if ($cv !== '' && $this->normalizeNumber($cv, $decimalSep, 2) !== null) {
                                $balCand = $cv;
                                break;
                            }
                        }
                    }
                    $parsedClosing = $balCand !== '' ? $this->normalizeNumber($balCand, $decimalSep, 2) : null;
                    if ($parsedClosing !== null) {
                        $closingBalanceSek = $parsedClosing;
                        foreach ($cells as $cv) {
                            $dCand = $this->normalizeDateWithFormat(trim((string) $cv), $dateFormat);
                            if ($dCand !== null) {
                                $closingBalanceDate = $dCand;
                                break;
                            }
                        }
                    }
                }
                continue;
            }

            if ($this->shouldSkipNonDataRow($cells, $normHeaderList, $skipFooterPatterns)) {
                continue;
            }

            $totalDataRows++;
            $assocRaw = $this->buildAssocRaw($headers, $cells);

            // Hämta ev. kontoidentifierare på raden / metadata
            $rawAcctId = null;
            if ($acctColIdx !== null) {
                $candidate = trim((string) ($cells[$acctColIdx] ?? ''));
                if ($candidate !== '') {
                    $rawAcctId = $candidate;
                }
            } elseif ($metadataRawAccount !== null) {
                $rawAcctId = $metadataRawAccount;
            }

            $acctBidx = null;
            $acctKey = null;
            $acctLabelMasked = null;
            $resolvedAcctId = $fallbackAccountId;
            $isIgnored = false;
            if ($rawAcctId !== null) {
                $acctBidx = $this->crypto->buildSourceAccountBlindIndex($familyId, $sourceName, $rawAcctId);
                $acctKey = self::computeStableAccountKey($familyId, $rawAcctId);
                $acctLabelMasked = $this->crypto->formatAccountIdentifierLabel($rawAcctId);
                if (!isset($detectedAccountsMap[$acctBidx])) {
                    $detectedAccountsMap[$acctBidx] = [
                        'bidx'           => $acctBidx,
                        'account_key'    => $acctKey,
                        'label_masked'   => $acctLabelMasked,
                        'raw_identifier' => $rawAcctId,
                        'row_count'      => 1,
                    ];
                } else {
                    $detectedAccountsMap[$acctBidx]['row_count']++;
                }

                if (array_key_exists($acctBidx, $accountResolutionMap)) {
                    $mapped = (int) $accountResolutionMap[$acctBidx];
                    if ($mapped === 0) {
                        $isIgnored = true;
                    } elseif ($mapped > 0) {
                        $resolvedAcctId = $mapped;
                    }
                } elseif (array_key_exists($acctKey, $accountResolutionMap)) {
                    $mapped = (int) $accountResolutionMap[$acctKey];
                    if ($mapped === 0) {
                        $isIgnored = true;
                    } elseif ($mapped > 0) {
                        $resolvedAcctId = $mapped;
                    }
                }
            }

            if ($isIgnored) {
                $ignoredCount++;
                $parsedRows[] = [
                    'row_index' => $i + 1,
                    'valid'     => false,
                    'ignored'   => true,
                    'raw_row'   => $assocRaw,
                ];
                continue;
            }

            $getCell = fn (string ...$keys): string => $this->readMappedCell($cells, $colMap, $colIdxByName, $keys);

            if ($targetDomain === 'BANK_TRANSACTIONS') {
                $rawDate = $getCell('booking_date', 'transaction_date', 'date');
                $rawValDate = $getCell('value_date');
                $rawDesc = $getCell('description', 'text', 'merchant');
                $rawAmt = $getCell('amount', 'amount_sek');
                $rawDebit = $getCell('amount_debit', 'debit');
                $rawCredit = $getCell('amount_credit', 'credit');
                $rawBal = $getCell('running_balance_sek', 'balance');

                $bookingDate = $this->normalizeDateWithFormat($rawDate, $dateFormat);
                $valDate = $rawValDate !== '' ? $this->normalizeDateWithFormat($rawValDate, $dateFormat) : null;
                $descClean = BankRowNormalizer::cleanDescription($rawDesc);

                $amountSek = null;
                if ($rawAmt !== '') {
                    $amountSek = $this->normalizeNumber($rawAmt, $decimalSep, 2);
                } elseif ($rawDebit !== '' || $rawCredit !== '') {
                    $d = $rawDebit !== '' ? $this->normalizeNumber($rawDebit, $decimalSep, 2) : '0.00';
                    $cr = $rawCredit !== '' ? $this->normalizeNumber($rawCredit, $decimalSep, 2) : '0.00';
                    if ($d !== null && $cr !== null) {
                        $amountSek = DecimalMath::sub(DecimalMath::abs($cr, 2), DecimalMath::abs($d, 2), 2);
                    }
                }

                if ($amountSek !== null && $invertSign) {
                    $amountSek = DecimalMath::negate($amountSek, 2);
                }
                $balSek = $rawBal !== '' ? $this->normalizeNumber($rawBal, $decimalSep, 2) : null;

                $isValid = $bookingDate !== null && $descClean !== '' && $amountSek !== null;
                $err = $isValid ? null : $this->buildValidationError($bookingDate === null, $descClean === '', $amountSek === null);

                $parsedRows[] = [
                    'row_index'           => $i + 1,
                    'valid'               => $isValid,
                    'ignored'             => false,
                    'account_id'          => $resolvedAcctId,
                    'account_bidx'        => $acctBidx,
                    'account_key'         => $acctKey,
                    'account_label_masked'=> $acctLabelMasked,
                    'booking_date'        => $bookingDate,
                    'value_date'          => $valDate,
                    'description_clean'   => $descClean,
                    'amount_sek'          => $amountSek,
                    'running_balance_sek' => $balSek,
                    'error_message'       => $err,
                    'raw_row'             => $assocRaw,
                ];
            } elseif ($targetDomain === 'INVESTMENT_TRANSACTIONS') {
                $rawDate = $getCell('transaction_date', 'booking_date', 'settlement_date', 'date');
                $rawSettle = $getCell('settlement_date');
                $rawType = trim($getCell('broker_type_raw', 'transaction_type', 'type'));
                $rawName = BankRowNormalizer::cleanDescription($getCell('instrument_name', 'security_name', 'description', 'name'));
                $rawIsin = strtoupper(trim($getCell('isin')));
                $rawQty = $getCell('quantity', 'units');
                $rawPrice = $getCell('price_native', 'price');
                $rawAmt = $getCell('amount_sek', 'amount', 'total_amount');
                $rawFee = $getCell('fee_sek', 'fee', 'courtage');
                $rawTxCurr = strtoupper(trim($getCell('transaction_currency')));
                $rawCurr = strtoupper(trim($getCell('instrument_currency', 'currency', 'transaction_currency'))) ?: 'SEK';
                $rawFx = $getCell('fx_rate', 'exchange_rate');
                $rawResult = $getCell('realized_result_sek', 'result');

                $txDate = $this->normalizeDateWithFormat($rawDate, $dateFormat);
                $settleDate = $rawSettle !== '' ? $this->normalizeDateWithFormat($rawSettle, $dateFormat) : null;
                $qty = $rawQty !== '' ? ($this->normalizeNumber($rawQty, $decimalSep, 6) ?? '0.000000') : '0.000000';
                $price = $rawPrice !== '' ? $this->normalizeNumber($rawPrice, $decimalSep, 6) : null;
                $amt = $rawAmt !== '' ? $this->normalizeNumber($rawAmt, $decimalSep, 2) : null;
                if ($amt !== null && $invertSign) {
                    $amt = DecimalMath::negate($amt, 2);
                }
                $fee = $rawFee !== '' ? ($this->normalizeNumber($rawFee, $decimalSep, 2) ?? '0.00') : '0.00';
                $fx = $rawFx !== '' ? ($this->normalizeNumber($rawFx, $decimalSep, 6) ?? '1.000000') : '1.000000';
                $realizedResult = $rawResult !== '' ? $this->normalizeNumber($rawResult, $decimalSep, 2) : null;

                $normType = ImportPrimitiveRegistry::normalizeRawType($rawType);
                $isPolymorphicType = ImportPrimitiveRegistry::isPolymorphicRawType($rawType);
                $resolvedPrimEntry = $primitiveLookup[$normType] ?? null;
                $primitiveCode = $resolvedPrimEntry !== null ? (string) $resolvedPrimEntry['primitive_code'] : null;

                // Bakåtkompatibilitet endast om import_type_mappings-tabellen saknas helt i äldre SQLite-test
                if ($primitiveCode === null && !$hasTypeTable && isset($typeLookup[$normType]['code'])) {
                    $primitiveCode = ImportPrimitiveRegistry::toPrimitive((string) $typeLookup[$normType]['code']);
                }

                // Rad-smart (polymorf) tolkning för slasktyper (övrigt, other, diverse, misc, övrig transaktion)
                // samt för kända typer som saknar belopp men har giltigt Antal + ISIN.
                $primitiveCode = ImportPrimitiveRegistry::resolveRowPrimitive(
                    $primitiveCode,
                    $rawType,
                    [
                        'quantity'        => $qty,
                        'amount_sek'      => $amt,
                        'isin'            => $rawIsin,
                        'instrument_name' => $rawName,
                    ],
                    false,
                    $dedupPairedActive
                );

                if ($rawType !== '' && $primitiveCode === null) {
                    $unknownTxTypes[$rawType] = $rawType;
                }

                // IGNORE_INFO_ROW: hoppa över rent utan karantän och utan att sänka validity_pct
                if ($primitiveCode === 'IGNORE_INFO_ROW') {
                    $ignoredInfoCount++;
                    $parsedRows[] = [
                        'row_index'       => $i + 1,
                        'valid'           => true,
                        'ignored'         => true,
                        'ignored_reason'  => 'IGNORE_INFO_ROW',
                        'broker_type_raw' => $rawType,
                        'primitive_code'  => 'IGNORE_INFO_ROW',
                        'raw_row'         => $assocRaw,
                    ];
                    continue;
                }

                // SECURITY_QTY_ADJUST tillåter tomt Belopp -> '0.00'
                if ($primitiveCode === 'SECURITY_QTY_ADJUST' && $amt === null) {
                    $amt = '0.00';
                }

                $effectiveInstName = $rawName;
                if ($effectiveInstName === '' && $primitiveCode !== null && ImportPrimitiveRegistry::allowsEmptyDescription($primitiveCode)) {
                    $effectiveInstName = $rawType;
                }

                // Välj DB canonical_behavior_code (för polymorfa typer härleds den alltid ur den upplösta primitivkoden)
                $behaviorCode = $primitiveCode !== null
                    ? (($hasTypeTable || $isPolymorphicType)
                        ? ImportPrimitiveRegistry::toDbBehaviorCode($primitiveCode, $rawType)
                        : ($typeLookup[$normType]['code'] ?? ImportPrimitiveRegistry::toDbBehaviorCode($primitiveCode, $rawType)))
                    : 'OTHER_FEE_OR_ADJUSTMENT';

                // Primitiv-styrd radvalidering (samma sanningskälla i Gate och Commit!)
                $validation = ImportPrimitiveRegistry::validateRow($primitiveCode ?? '', [
                    'transaction_date' => $txDate,
                    'broker_type_raw'  => $rawType,
                    'instrument_name'  => $effectiveInstName,
                    'isin'             => $rawIsin,
                    'quantity'         => $qty,
                    'amount_sek'       => $amt,
                ]);
                $isValid = (bool) $validation['valid'];

                $parsedRows[] = [
                    'row_index'               => $i + 1,
                    'valid'                   => $isValid,
                    'ignored'                 => false,
                    'account_id'              => $resolvedAcctId,
                    'account_bidx'            => $acctBidx,
                    'account_key'             => $acctKey,
                    'account_label_masked'    => $acctLabelMasked,
                    'transaction_date'        => $txDate,
                    'settlement_date'         => $settleDate,
                    'broker_type_raw'         => $rawType,
                    'primitive_code'          => $primitiveCode,
                    'is_polymorphic_type'     => $isPolymorphicType,
                    'canonical_behavior_code' => $behaviorCode,
                    'instrument_name'         => $effectiveInstName !== '' ? $effectiveInstName : $rawType,
                    'isin'                    => $rawIsin !== '' ? $rawIsin : null,
                    'quantity'                => $qty,
                    'price_native'            => $price,
                    'amount_sek'              => $amt,
                    'fee_sek'                 => DecimalMath::abs($fee, 2),
                    'currency'                => substr($rawCurr, 0, 3),
                    'transaction_currency'    => $rawTxCurr !== '' ? substr($rawTxCurr, 0, 3) : null,
                    'has_explicit_fx'         => ($rawFx !== ''),
                    'fx_rate'                 => $fx,
                    'realized_result_sek'     => $realizedResult,
                    'error_message'           => $validation['error'],
                    'raw_row'                 => $assocRaw,
                ];
            } elseif ($targetDomain === 'INVESTMENT_POSITIONS') {
                $rawName = BankRowNormalizer::cleanDescription($getCell('instrument_name', 'security_name', 'name', 'description'));
                $rawTicker = mb_substr(trim($getCell('ticker', 'short_name', 'symbol')), 0, 32);
                $rawIsin = strtoupper(trim($getCell('isin')));
                $rawQty = $getCell('quantity', 'units', 'volume', 'shares');
                $rawGav = $getCell('avg_cost_sek', 'gav', 'average_price', 'avg_price');
                $rawPrice = $getCell('market_price_native', 'price', 'last_price');
                $rawMkt = $getCell('market_value_sek', 'market_value', 'value');
                $rawCurr = strtoupper(trim($getCell('currency'))) ?: 'SEK';
                $rawCountry = strtoupper(mb_substr(trim($getCell('country')), 0, 64));
                $rawMarketMic = strtoupper(mb_substr(trim($getCell('market_mic', 'market', 'exchange')), 0, 16));
                $rawType = strtoupper(trim($getCell('asset_type', 'type')));
                $rawDate = $getCell('snapshot_date', 'date');

                $snapDate = $rawDate !== ''
                    ? ($this->normalizeDateWithFormat($rawDate, $dateFormat) ?? $resolvedSnapshotDate)
                    : $resolvedSnapshotDate;
                $qty = $rawQty !== '' ? $this->normalizeNumber($rawQty, $decimalSep, 6) : null;
                $gav = $rawGav !== '' ? ($this->normalizeNumber($rawGav, $decimalSep, 6) ?? '0.000000') : '0.000000';
                $price = $rawPrice !== '' ? $this->normalizeNumber($rawPrice, $decimalSep, 6) : null;
                $mkt = $rawMkt !== '' ? $this->normalizeNumber($rawMkt, $decimalSep, 2) : null;

                $lastPriceSek = null;
                if ($qty !== null && $mkt !== null && DecimalMath::compare($qty, '0', 6) > 0) {
                    $lastPriceSek = DecimalMath::div($mkt, $qty, 6);
                }
                if ($price === null && $lastPriceSek !== null) {
                    $price = $lastPriceSek;
                }

                // Kontrollera EXCHANGE_TRADED_FUND / ETF FÖRE FUND / FOND!
                $assetType = match (true) {
                    str_contains($rawType, 'EXCHANGE_TRADED_FUND') || str_contains($rawType, 'ETF') => 'ETF',
                    str_contains($rawType, 'FUND') || str_contains($rawType, 'FOND')                 => 'FUND',
                    str_contains($rawType, 'BOND') || str_contains($rawType, 'OBLIG')                => 'BOND',
                    str_contains($rawType, 'CERT')                                                   => 'CERTIFICATE',
                    default                                                                          => 'STOCK',
                };

                $isValid = $rawName !== '' && $qty !== null && ($mkt !== null || $price !== null);
                $parsedRows[] = [
                    'row_index'           => $i + 1,
                    'valid'               => $isValid,
                    'ignored'             => false,
                    'account_id'          => $resolvedAcctId,
                    'account_bidx'        => $acctBidx,
                    'account_key'         => $acctKey,
                    'account_label_masked'=> $acctLabelMasked,
                    'snapshot_date'       => $snapDate ?? date('Y-m-d'),
                    'instrument_name'     => $rawName,
                    'ticker'              => $rawTicker !== '' ? $rawTicker : null,
                    'isin'                => $rawIsin !== '' ? $rawIsin : null,
                    'asset_type'          => $assetType,
                    'quantity'            => $qty,
                    'avg_cost_sek'        => $gav,
                    'market_price_native' => $price ?? '0.000000',
                    'last_price_sek'      => $lastPriceSek ?? $price ?? '0.000000',
                    'market_value_sek'    => $mkt ?? '0.00',
                    'currency'            => substr($rawCurr, 0, 3),
                    'country'             => $rawCountry !== '' ? $rawCountry : null,
                    'market_mic'          => $rawMarketMic !== '' ? $rawMarketMic : null,
                    'error_message'       => $isValid ? null : 'Saknar värdepappersnamn, antal eller värde',
                    'raw_row'             => $assocRaw,
                ];
            } else {
                // ACCOUNT_BALANCES
                $rawDate = $getCell('balance_date', 'snapshot_date', 'date');
                $rawBal = $getCell('balance_sek', 'balance', 'saldo', 'current_balance');
                $rawNote = $getCell('account_name', 'description', 'note');

                $snapDate = $rawDate !== ''
                    ? $this->normalizeDateWithFormat($rawDate, $dateFormat)
                    : $resolvedSnapshotDate;
                $balSek = $rawBal !== '' ? $this->normalizeNumber($rawBal, $decimalSep, 2) : null;
                if ($balSek !== null && $invertSign) {
                    $balSek = DecimalMath::negate($balSek, 2);
                }

                $isValid = $snapDate !== null && $balSek !== null;
                $parsedRows[] = [
                    'row_index'     => $i + 1,
                    'valid'         => $isValid,
                    'ignored'       => false,
                    'account_id'    => $resolvedAcctId,
                    'account_bidx'  => $acctBidx,
                    'account_key'   => $acctKey,
                    'account_label_masked' => $acctLabelMasked,
                    'snapshot_date' => $snapDate,
                    'balance_sek'   => $balSek,
                    'note'          => BankRowNormalizer::cleanDescription($rawNote),
                    'error_message' => $isValid ? null : ($balSek === null ? 'Ogiltigt saldo' : 'Saknar balansdatum'),
                    'raw_row'       => $assocRaw,
                ];
            }

            if ($isValid) {
                $validCount++;
            } else {
                $invalidCount++;
            }
        }

        // Generell sanitets-heuristik: detektera & deduplicera parade nyemissions-/teckningsrader
        $pairedIssueDuplicates = [
            'count'              => 0,
            'samples'            => [],
            'deduplicate_active' => $dedupPairedActive,
        ];
        if ($targetDomain === 'INVESTMENT_TRANSACTIONS') {
            $pairedIssueDuplicates = $this->detectAndApplyPairedIssueDeduplication($parsedRows, $dedupPairedActive);
        }

        $nonIgnoredTotal = $validCount + $invalidCount;
        $validityPct = $nonIgnoredTotal > 0
            ? (int) round(($validCount / $nonIgnoredTotal) * 100)
            : ($ignoredInfoCount > 0 ? 100 : 0);

        return [
            'rows'                      => $parsedRows,
            'valid_count'               => $validCount,
            'invalid_count'             => $invalidCount,
            'ignored_count'             => $ignoredCount,
            'ignored_info_count'        => $ignoredInfoCount,
            'total_data_rows'           => $totalDataRows,
            'validity_pct'              => $validityPct,
            'unknown_transaction_types' => array_values($unknownTxTypes),
            'paired_issue_duplicates'   => $pairedIssueDuplicates,
            'detected_accounts'         => array_values($detectedAccountsMap),
            'snapshot_date_resolved'    => $resolvedSnapshotDate,
            'closing_balance_sek'       => $closingBalanceSek,
            'closing_balance_date'      => $closingBalanceDate,
        ];
    }

    /**
     * Skriver tolkade rader deterministiskt till rätt kanonisk måldomän.
     *
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function dispatch(
        TenantContext $ctx,
        array $parsed,
        array $profile,
        array $meta
    ): array {
        $targetDomain = strtoupper(trim((string) ($profile['target_domain'] ?? 'BANK_TRANSACTIONS')));

        if ($targetDomain === 'ACCOUNT_BALANCES') {
            return (new BalanceImportService($this->db()))->importRows($ctx, $parsed['rows'], array_merge($meta, [
                'source_name'              => (string) ($profile['source_name'] ?? 'Saldoimport'),
                'import_profile_id'        => $profile['id'] ?? null,
                'skipped_ignored_accounts' => (int) ($parsed['ignored_count'] ?? 0),
            ]));
        }

        if ($targetDomain === 'BANK_TRANSACTIONS') {
            return $this->dispatchBankTransactions($ctx, $parsed, $profile, $meta);
        }

        if ($targetDomain === 'INVESTMENT_TRANSACTIONS') {
            return $this->dispatchInvestmentTransactions($ctx, $parsed, $profile, $meta);
        }

        if ($targetDomain === 'INVESTMENT_POSITIONS') {
            return $this->dispatchInvestmentPositions($ctx, $parsed, $profile, $meta);
        }

        throw new RuntimeException('Okänd måldomän: ' . $targetDomain);
    }

    /**
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function dispatchBankTransactions(TenantContext $ctx, array $parsed, array $profile, array $meta): array
    {
        $familyId = $ctx->requireFamilyId();
        $safeFilename = mb_substr(PiiScrubber::scrubString((string) ($meta['filename'] ?? 'bank.csv')), 0, 255);
        $fileHash = isset($meta['file_hash_sha256']) ? (string) $meta['file_hash_sha256'] : null;
        $profileId = isset($profile['id']) && (int) $profile['id'] > 0 ? (int) $profile['id'] : null;
        $defaultAccountId = isset($meta['account_id']) && (int) $meta['account_id'] > 0
            ? (int) $meta['account_id']
            : ($profile['default_account_id'] ?? null);
        $sourceName = (string) ($profile['source_name'] ?? 'Generisk bank');
        $sourceType = self::resolveBatchSourceType($meta);

        $pdo = $this->db();
        $pdo->prepare(
            "INSERT INTO import_batches (
                family_id, account_id, import_profile_id, source_type, original_filename, file_hash_sha256,
                status, uploaded_by_user_id
             ) VALUES (
                :fid, :aid, :pid, :stype, :fname, :hash,
                'STAGING', :uid
             )"
        )->execute([
            ':fid'   => $familyId,
            ':aid'   => $defaultAccountId !== null ? (int) $defaultAccountId : null,
            ':pid'   => $profileId,
            ':stype' => $sourceType,
            ':fname' => $safeFilename,
            ':hash'  => $fileHash,
            ':uid'   => $ctx->userId,
        ]);
        $batchId = (int) $pdo->lastInsertId();

        $totalRows = 0;
        $insertedNew = 0;
        $skippedDuplicates = 0;
        $skippedIgnored = (int) ($parsed['ignored_count'] ?? 0);
        $quarantinedRows = 0;
        $insertedIds = [];
        $resolvedAccountIds = [];
        $intraDayCounters = [];

        $txPdo = $this->db();
        $existsStmt = $txPdo->prepare(
            'SELECT id FROM bank_transactions WHERE family_id = :fid AND row_hash = :hash LIMIT 1'
        );
        $insertTxStmt = $txPdo->prepare(
            "INSERT INTO bank_transactions (
                family_id, account_id, import_batch_id, booking_date, value_date,
                description_clean, amount_sek, running_balance_sek, intra_day_seq, row_hash,
                categorization_source, review_status, raw_row_json
             ) VALUES (
                :fid, :aid, :bid, :bdate, :vdate,
                :desc, :amt, :bal, :seq, :hash,
                'UNASSIGNED', 'NEEDS_REVIEW', :raw
             )"
        );
        $insertStaging = $txPdo->prepare(
            "INSERT INTO import_staging_rows (
                family_id, import_batch_id, row_index, row_type, status,
                parsed_json, raw_row_json, error_message
             ) VALUES (
                :fid, :bid, :ridx, 'BANK_TX', 'QUARANTINE',
                :parsed, :raw, :err
             )"
        );

        Database::transaction(function () use (
            $txPdo,
            $parsed,
            $familyId,
            $batchId,
            $defaultAccountId,
            $existsStmt,
            $insertTxStmt,
            $insertStaging,
            &$totalRows,
            &$insertedNew,
            &$skippedDuplicates,
            &$quarantinedRows,
            &$insertedIds,
            &$resolvedAccountIds,
            &$intraDayCounters
        ): void {
            foreach ($parsed['rows'] as $row) {
                $totalRows++;
                if (!empty($row['ignored'])) {
                    continue;
                }
                $rawRow = is_array($row['raw_row'] ?? null) ? $row['raw_row'] : [];
                $scrubbedRaw = PiiScrubber::scrubToJson($rawRow);
                $acctId = isset($row['account_id']) && (int) $row['account_id'] > 0
                    ? (int) $row['account_id']
                    : ($defaultAccountId !== null ? (int) $defaultAccountId : 0);

                if (empty($row['valid']) || $acctId <= 0) {
                    $bankErr = empty($row['valid'])
                        ? (trim((string) ($row['error_message'] ?? '')) ?: 'Ogiltig banktransaktionsrad.')
                        : 'Saknar målkonto (account_id kunde inte kopplas — välj konto eller kontobeslut i Steg B).';
                    $insertStaging->execute([
                        ':fid'    => $familyId,
                        ':bid'    => $batchId,
                        ':ridx'   => (int) ($row['row_index'] ?? 0),
                        ':parsed' => PiiScrubber::scrubToJson([
                            'booking_date'      => $row['booking_date'] ?? null,
                            'description_clean' => $row['description_clean'] ?? '',
                            'amount_sek'        => $row['amount_sek'] ?? null,
                        ]),
                        ':raw'    => $scrubbedRaw,
                        ':err'    => mb_substr($bankErr, 0, 255),
                    ]);
                    $quarantinedRows++;
                    continue;
                }

                $bDate = (string) $row['booking_date'];
                $vDate = $row['value_date'] !== null ? (string) $row['value_date'] : null;
                $desc = (string) $row['description_clean'];
                $amt = DecimalMath::normalize((string) $row['amount_sek'], 2);
                $bal = $row['running_balance_sek'] !== null ? DecimalMath::normalize((string) $row['running_balance_sek'], 2) : null;

                $dayKey = $acctId . '|' . $bDate . '|' . $amt . '|' . $desc;
                $intraDayCounters[$dayKey] = ($intraDayCounters[$dayKey] ?? 0) + 1;
                $seq = $intraDayCounters[$dayKey];

                $hash = BankImportService::computeRowHash($familyId, $acctId, $bDate, $amt, $desc, $seq);
                $existsStmt->execute([':fid' => $familyId, ':hash' => $hash]);
                if ($existsStmt->fetchColumn() !== false) {
                    $skippedDuplicates++;
                    continue;
                }

                $insertTxStmt->execute([
                    ':fid'   => $familyId,
                    ':aid'   => $acctId,
                    ':bid'   => $batchId,
                    ':bdate' => $bDate,
                    ':vdate' => $vDate,
                    ':desc'  => $desc,
                    ':amt'   => $amt,
                    ':bal'   => $bal,
                    ':seq'   => $seq,
                    ':hash'  => $hash,
                    ':raw'   => $scrubbedRaw,
                ]);
                $insertedIds[] = (int) $txPdo->lastInsertId();
                $resolvedAccountIds[$acctId] = $acctId;
                $insertedNew++;
            }
        });

        $batchAccountId = $defaultAccountId !== null ? (int) $defaultAccountId : null;
        if ($batchAccountId === null && count($resolvedAccountIds) === 1) {
            $batchAccountId = (int) reset($resolvedAccountIds);
        }

        $pipelineStats = [
            'transfers_linked' => 0,
            'categorized'      => null,
        ];
        if ($insertedIds !== []) {
            if (class_exists(TransferMatcher::class)) {
                try {
                    $matchRes = (new TransferMatcher($this->db()))->matchForFamily($ctx, $insertedIds);
                    $pipelineStats['transfers_linked'] = (int) ($matchRes['linked_pairs'] ?? 0);
                } catch (\Throwable $e) {
                    Response::logError($e);
                }
            }
            if (class_exists(CategorizationPipeline::class)) {
                try {
                    $pipelineStats['categorized'] = (new CategorizationPipeline($this->db()))->runForTransactions($ctx, $insertedIds, false);
                } catch (\Throwable $e) {
                    Response::logError($e);
                }
            }
        }

        $invertSign = !empty($meta['invert_amount_sign']) || !empty($profile['profile_json']['parsing_rules']['invert_amount_sign']);
        $closingBalMeta = $meta['closing_balance_sek']
            ?? $meta['closing_balance']
            ?? $meta['ending_balance']
            ?? ($parsed['closing_balance_sek'] ?? null);
        $closingDateMeta = $meta['closing_balance_date'] ?? ($parsed['closing_balance_date'] ?? null);
        $balanceSync = (new BankBalanceSnapshotSyncService($this->injectedPdo))->syncFromImportedRows(
            $familyId,
            $batchId,
            $parsed['rows'],
            $batchAccountId ?? ($defaultAccountId !== null ? (int) $defaultAccountId : null),
            [
                'source_name'          => $sourceName,
                'invert_amount_sign'   => $invertSign,
                'closing_balance_sek'  => is_scalar($closingBalMeta) ? (string) $closingBalMeta : null,
                'closing_balance_date' => is_scalar($closingDateMeta) ? (string) $closingDateMeta : null,
            ]
        );

        $summary = [
            'source_name'                => $sourceName,
            'target_domain'              => 'BANK_TRANSACTIONS',
            'total_rows'                 => $totalRows,
            'inserted_new'               => $insertedNew,
            'skipped_duplicates'         => $skippedDuplicates,
            'skipped_ignored_accounts'   => $skippedIgnored,
            'quarantined_rows'           => $quarantinedRows,
            'balance_snapshots_upserted' => (int) ($balanceSync['balance_snapshots_upserted'] ?? 0),
            'updated_account_balances'   => $balanceSync['updated_account_balances'] ?? [],
            'balance_sync'               => $balanceSync,
            'pipeline'                   => $pipelineStats,
        ];

        $this->finalizeBatch($batchId, $familyId, $summary, $batchAccountId);

        Auth::auditLog($familyId, $ctx->userId, $ctx->actorRole(), 'UNIVERSAL_BANK_IMPORT_COMMITTED', 'import_batch', (string) $batchId, $summary);

        return array_merge([
            'status'            => 'COMMITTED',
            'batch_id'          => (int) $batchId,
            'source_type'       => $sourceType,
            'filename'          => $safeFilename,
            'import_profile_id' => $profileId,
            'account_id'        => $batchAccountId,
        ], $summary);
    }

    /**
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function dispatchInvestmentTransactions(TenantContext $ctx, array $parsed, array $profile, array $meta): array
    {
        $familyId = $ctx->requireFamilyId();
        $safeFilename = mb_substr(PiiScrubber::scrubString((string) ($meta['filename'] ?? 'investments.csv')), 0, 255);
        $fileHash = isset($meta['file_hash_sha256']) ? (string) $meta['file_hash_sha256'] : null;
        $profileId = isset($profile['id']) && (int) $profile['id'] > 0 ? (int) $profile['id'] : null;
        $defaultAccountId = isset($meta['account_id']) && (int) $meta['account_id'] > 0
            ? (int) $meta['account_id']
            : ($profile['default_account_id'] ?? null);
        $sourceName = (string) ($profile['source_name'] ?? 'Investeringsimport');
        $sourceType = self::resolveBatchSourceType($meta);

        $pdo = $this->db();
        $pdo->prepare(
            "INSERT INTO import_batches (
                family_id, account_id, import_profile_id, source_type, original_filename, file_hash_sha256,
                status, uploaded_by_user_id
             ) VALUES (
                :fid, :aid, :pid, :stype, :fname, :hash,
                'STAGING', :uid
             )"
        )->execute([
            ':fid'   => $familyId,
            ':aid'   => $defaultAccountId !== null ? (int) $defaultAccountId : null,
            ':pid'   => $profileId,
            ':stype' => $sourceType,
            ':fname' => $safeFilename,
            ':hash'  => $fileHash,
            ':uid'   => $ctx->userId,
        ]);
        $batchId = (int) $pdo->lastInsertId();

        $totalRows = 0;
        $insertedNew = 0;
        $skippedDuplicates = 0;
        $skippedIgnored = (int) ($parsed['ignored_count'] ?? 0);
        $ignoredInfoRows = (int) ($parsed['ignored_info_count'] ?? 0);
        $quarantinedRows = 0;
        $intraDayCounters = [];

        $existsStmt = $this->db()->prepare(
            'SELECT id FROM investment_transactions WHERE family_id = :fid AND row_hash = :hash LIMIT 1'
        );
        $insertInv = $this->db()->prepare(
            'INSERT INTO investment_transactions (
                family_id, account_id, import_batch_id, family_asset_id,
                transaction_date, settlement_date, broker_type_raw, canonical_behavior_code,
                quantity, price_native, amount_native, amount_sek, fee_sek, tax_sek, fx_rate, currency,
                intra_day_seq, row_hash, is_quarantined, quarantine_reason, raw_row_json
             ) VALUES (
                :fid, :aid, :bid, :faid,
                :tdate, :sdate, :btype, :code,
                :qty, :price, :amt_nat, :amt_sek, :fee, 0.00, :fx, :curr,
                :seq, :hash, :quar, :qreason, :raw
             )'
        );
        $insertStaging = $this->db()->prepare(
            "INSERT INTO import_staging_rows (
                family_id, import_batch_id, row_index, row_type, status,
                parsed_json, raw_row_json, error_message
             ) VALUES (
                :fid, :bid, :ridx, 'INVESTMENT_TX', 'QUARANTINE',
                :parsed, :raw, :err
             )"
        );

        Database::transaction(function () use (
            $parsed,
            $familyId,
            $batchId,
            $defaultAccountId,
            $existsStmt,
            $insertInv,
            $insertStaging,
            &$totalRows,
            &$insertedNew,
            &$skippedDuplicates,
            &$quarantinedRows,
            &$intraDayCounters
        ): void {
            foreach ($parsed['rows'] as $row) {
                $totalRows++;
                if (!empty($row['ignored'])) {
                    continue;
                }

                $rawRow = is_array($row['raw_row'] ?? null) ? $row['raw_row'] : [];
                $scrubbedRaw = PiiScrubber::scrubToJson($rawRow);
                $acctId = isset($row['account_id']) && (int) $row['account_id'] > 0
                    ? (int) $row['account_id']
                    : ($defaultAccountId !== null ? (int) $defaultAccountId : 0);

                if (empty($row['valid']) || $acctId <= 0) {
                    $rawLookup = [];
                    foreach ($rawRow as $rk => $rv) {
                        $rawLookup[BankRowNormalizer::normalizeHeader((string) $rk)] = trim((string) $rv);
                    }
                    $fallbackDate = $row['transaction_date'] ?? null;
                    if ($fallbackDate === null || $fallbackDate === '') {
                        $rawDateCand = $rawLookup['datum'] ?? $rawLookup['transaktionsdatum'] ?? $rawLookup['bokföringsdag'] ?? '';
                        if ($rawDateCand !== '') {
                            $fallbackDate = BankRowNormalizer::normalizeDate($rawDateCand) ?? $rawDateCand;
                        }
                    }
                    $fallbackType = trim((string) ($row['broker_type_raw'] ?? ''));
                    if ($fallbackType === '') {
                        $fallbackType = $rawLookup['typ av transaktion'] ?? $rawLookup['transaktionstyp'] ?? '';
                    }
                    $fallbackName = trim((string) ($row['instrument_name'] ?? ''));
                    if ($fallbackName === '') {
                        $fallbackName = $rawLookup['värdepapper/beskrivning'] ?? $rawLookup['värdepapper'] ?? $rawLookup['beskrivning'] ?? $fallbackType;
                    }
                    $fallbackAmt = $row['amount_sek'] ?? null;
                    if ($fallbackAmt === null || $fallbackAmt === '') {
                        $rawAmtCand = $rawLookup['belopp'] ?? $rawLookup['belopp (sek)'] ?? '';
                        if ($rawAmtCand !== '') {
                            $fallbackAmt = BankRowNormalizer::normalizeAmount($rawAmtCand) ?? $rawAmtCand;
                        }
                    }
                    $invErr = empty($row['valid'])
                        ? (trim((string) ($row['error_message'] ?? '')) ?: 'Ogiltig investeringsrad (saknar datum, transaktionstyp eller belopp).')
                        : 'Saknar målkonto (account_id kunde inte kopplas — välj konto eller kontobeslut i Steg B).';
                    $insertStaging->execute([
                        ':fid'    => $familyId,
                        ':bid'    => $batchId,
                        ':ridx'   => (int) ($row['row_index'] ?? 0),
                        ':parsed' => PiiScrubber::scrubToJson([
                            'booking_date'      => $fallbackDate,
                            'transaction_date'  => $fallbackDate,
                            'description_clean' => $fallbackName,
                            'instrument_name'   => $fallbackName,
                            'broker_type_raw'   => $fallbackType,
                            'amount_sek'        => $fallbackAmt,
                            'isin'              => $row['isin'] ?? ($rawLookup['isin'] ?? null),
                            'currency'          => $row['currency'] ?? null,
                            'fx_rate'           => $row['fx_rate'] ?? null,
                        ]),
                        ':raw'    => $scrubbedRaw,
                        ':err'    => mb_substr($invErr, 0, 255),
                    ]);
                    $quarantinedRows++;
                    continue;
                }

                try {
                    $txDate = (string) $row['transaction_date'];
                    $sDate = $row['settlement_date'] !== null ? (string) $row['settlement_date'] : null;
                    $bType = (string) $row['broker_type_raw'];
                    $code = self::normalizeCanonicalBehaviorCode((string) ($row['canonical_behavior_code'] ?? 'OTHER_FEE_OR_ADJUSTMENT'));
                    $instName = (string) $row['instrument_name'];
                    $isin = $row['isin'] !== null ? (string) $row['isin'] : null;
                    $qty = DecimalMath::normalize((string) ($row['quantity'] ?? '0.000000'), 6);
                    $price = $row['price_native'] !== null ? DecimalMath::normalize((string) $row['price_native'], 6) : null;
                    $amtSek = DecimalMath::normalize((string) ($row['amount_sek'] ?? '0.00'), 2);
                    $fee = DecimalMath::normalize((string) ($row['fee_sek'] ?? '0.00'), 2);
                    $curr = strtoupper((string) ($row['currency'] ?? 'SEK'));
                    $txCurr = strtoupper(trim((string) ($row['transaction_currency'] ?? '')));
                    $fx = DecimalMath::normalize((string) ($row['fx_rate'] ?? '1.000000'), 6);
                    $hasExplicitFx = !empty($row['has_explicit_fx']);
                    $primForFx = (string) ($row['primitive_code'] ?? $code);
                    $isFxSensitiveTrade = ImportPrimitiveRegistry::requiresFxQuarantine($primForFx);

                    $isQuar = 0;
                    $qReason = null;
                    if ($curr !== 'SEK') {
                        if ($isFxSensitiveTrade) {
                            if (DecimalMath::compare($fx, '1.000000', 6) === 0 || DecimalMath::compare($fx, '0', 6) <= 0) {
                                $isQuar = 1;
                                $qReason = 'Utländsk affär (' . $curr . ') saknar fastställd växelkurs (FX = 1.0).';
                            }
                        } else {
                            // Utdelning, skatt och övriga kassaflödesrader i SEK karantänsätts inte när Valutakurs saknas.
                            // Härled implicit fx_rate deterministiskt om antal & pris finns i instrumentvalutan.
                            $fxMissingOrOne = !$hasExplicitFx || DecimalMath::compare($fx, '1.000000', 6) === 0 || DecimalMath::compare($fx, '0', 6) <= 0;
                            if ($fxMissingOrOne) {
                                $absQty = DecimalMath::abs($qty, 6);
                                $absAmt = DecimalMath::abs($amtSek, 2);
                                if (DecimalMath::compare($absQty, '0', 6) > 0
                                    && $price !== null
                                    && DecimalMath::compare($price, '0', 6) > 0
                                    && DecimalMath::compare($absAmt, '0', 2) > 0
                                ) {
                                    $nativeTotal = DecimalMath::mul($absQty, $price, 6);
                                    if (DecimalMath::compare($nativeTotal, '0', 6) > 0) {
                                        $impliedFx = DecimalMath::div($absAmt, $nativeTotal, 6);
                                        if (DecimalMath::compare($impliedFx, '0', 6) > 0) {
                                            $fx = $impliedFx;
                                        }
                                    }
                                }
                            }
                            if ($txCurr !== '' && $txCurr !== 'SEK' && DecimalMath::compare($fx, '1.000000', 6) === 0) {
                                // Om själva transaktionsvalutan inte är SEK och ingen kurs finns, logga men karantänsätt inte GAV-neutral rad
                                $fx = '1.000000';
                            }
                        }
                    }

                    $amtNative = ($curr !== 'SEK' && DecimalMath::compare($fx, '0', 6) > 0)
                        ? DecimalMath::div($amtSek, $fx, 2)
                        : $amtSek;

                    $familyAssetId = null;
                    if ($isin !== null || ($instName !== '' && !in_array($code, ['CASH_DEPOSIT', 'CASH_WITHDRAWAL', 'INTERNAL_TRANSFER', 'ACCOUNT_TAX', 'MARGIN_INTEREST', 'INTEREST_INCOME', 'OTHER_FEE_OR_ADJUSTMENT'], true))) {
                        $familyAssetId = $this->upsertFamilyAsset($familyId, $isin, $instName, $curr, 'STOCK');
                    }

                    $isinOrName = $isin ?? $instName;
                    $dayKey = $acctId . '|' . $txDate . '|' . mb_strtolower($bType, 'UTF-8') . '|' . mb_strtoupper($isinOrName, 'UTF-8') . '|' . $qty . '|' . $amtSek;
                    $intraDayCounters[$dayKey] = ($intraDayCounters[$dayKey] ?? 0) + 1;
                    $seq = $intraDayCounters[$dayKey];

                    $rowHash = AvanzaCsvImporter::computeRowHash($familyId, $acctId, $txDate, $bType, $isinOrName, $qty, $amtSek, $seq);
                    $existsStmt->execute([':fid' => $familyId, ':hash' => $rowHash]);
                    if ($existsStmt->fetchColumn() !== false) {
                        $skippedDuplicates++;
                        continue;
                    }

                    $insertInv->execute([
                        ':fid'     => $familyId,
                        ':aid'     => $acctId,
                        ':bid'     => $batchId,
                        ':faid'    => $familyAssetId,
                        ':tdate'   => $txDate,
                        ':sdate'   => $sDate,
                        ':btype'   => mb_substr($bType, 0, 120),
                        ':code'    => $code,
                        ':qty'     => $qty,
                        ':price'   => $price,
                        ':amt_nat' => $amtNative,
                        ':amt_sek' => $amtSek,
                        ':fee'     => $fee,
                        ':fx'      => $fx,
                        ':curr'    => $curr,
                        ':seq'     => $seq,
                        ':hash'    => $rowHash,
                        ':quar'    => $isQuar,
                        ':qreason' => $qReason,
                        ':raw'     => $scrubbedRaw,
                    ]);
                    if ($isQuar === 1) {
                        $quarantinedRows++;
                        $insertStaging->execute([
                            ':fid'    => $familyId,
                            ':bid'    => $batchId,
                            ':ridx'   => (int) ($row['row_index'] ?? 0),
                            ':parsed' => PiiScrubber::scrubToJson([
                                'booking_date'      => $txDate,
                                'transaction_date'  => $txDate,
                                'description_clean' => $instName,
                                'instrument_name'   => $instName,
                                'broker_type_raw'   => $bType,
                                'amount_sek'        => $amtSek,
                                'currency'          => $curr,
                            ]),
                            ':raw'    => $scrubbedRaw,
                            ':err'    => $qReason,
                        ]);
                    } else {
                        $insertedNew++;
                    }
                } catch (\Throwable $e) {
                    $errId = Response::logError($e);
                    throw new RuntimeException(
                        sprintf('Rad %d kunde inte sparas i investment_transactions (%s): %s', (int) ($row['row_index'] ?? 0), $errId, $e->getMessage()),
                        0,
                        $e
                    );
                }
            }
        });

        if ($insertedNew > 0) {
            try {
                (new CorporateActionEngine($this->db()))->recalculateForFamily($familyId, true);
            } catch (\Throwable $e) {
                Response::logError($e);
            }
        }

        $summary = [
            'source_name'                   => $sourceName,
            'target_domain'                 => 'INVESTMENT_TRANSACTIONS',
            'total_rows'                    => $totalRows,
            'inserted_new'                  => $insertedNew,
            'skipped_duplicates'            => $skippedDuplicates,
            'skipped_ignored_accounts'      => $skippedIgnored,
            'ignored_info_rows'             => $ignoredInfoRows,
            'paired_issue_deduplicated'     => !empty($parsed['paired_issue_duplicates']['deduplicate_active'])
                ? (int) ($parsed['paired_issue_duplicates']['count'] ?? 0)
                : 0,
            'quarantined_rows'              => $quarantinedRows,
        ];

        $this->finalizeBatch($batchId, $familyId, $summary);
        Auth::auditLog($familyId, $ctx->userId, $ctx->actorRole(), 'UNIVERSAL_INV_IMPORT_COMMITTED', 'import_batch', (string) $batchId, $summary);

        return array_merge([
            'status'            => 'COMMITTED',
            'batch_id'          => $batchId,
            'source_type'       => $sourceType,
            'filename'          => $safeFilename,
            'import_profile_id' => $profileId,
        ], $summary);
    }

    /**
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function dispatchInvestmentPositions(TenantContext $ctx, array $parsed, array $profile, array $meta): array
    {
        $familyId = $ctx->requireFamilyId();
        $safeFilename = mb_substr(PiiScrubber::scrubString((string) ($meta['filename'] ?? 'positions.csv')), 0, 255);
        $fileHash = isset($meta['file_hash_sha256']) ? (string) $meta['file_hash_sha256'] : null;
        $profileId = isset($profile['id']) && (int) $profile['id'] > 0 ? (int) $profile['id'] : null;
        $defaultAccountId = isset($meta['account_id']) && (int) $meta['account_id'] > 0
            ? (int) $meta['account_id']
            : ($profile['default_account_id'] ?? null);
        $sourceName = (string) ($profile['source_name'] ?? 'Positionsimport');
        $sourceType = self::resolveBatchSourceType($meta);

        $pdo = $this->db();
        $pdo->prepare(
            "INSERT INTO import_batches (
                family_id, account_id, import_profile_id, source_type, original_filename, file_hash_sha256,
                status, uploaded_by_user_id
             ) VALUES (
                :fid, :aid, :pid, :stype, :fname, :hash,
                'STAGING', :uid
             )"
        )->execute([
            ':fid'   => $familyId,
            ':aid'   => $defaultAccountId !== null ? (int) $defaultAccountId : null,
            ':pid'   => $profileId,
            ':stype' => $sourceType,
            ':fname' => $safeFilename,
            ':hash'  => $fileHash,
            ':uid'   => $ctx->userId,
        ]);
        $batchId = (int) $pdo->lastInsertId();

        $totalRows = 0;
        $insertedNew = 0;
        $skippedDuplicates = 0;
        $skippedIgnored = (int) ($parsed['ignored_count'] ?? 0);
        $quarantinedRows = 0;

        $findSnap = $this->db()->prepare(
            'SELECT id FROM position_snapshots WHERE family_id = :fid AND account_id = :aid AND family_asset_id = :faid AND snapshot_date = :dt LIMIT 1'
        );
        $insertSnap = $this->db()->prepare(
            'INSERT INTO position_snapshots (
                family_id, account_id, family_asset_id, snapshot_date,
                quantity, avg_cost_sek, market_price_native, fx_rate, market_value_sek, unrealized_pnl_sek, import_batch_id
             ) VALUES (
                :fid, :aid, :faid, :dt,
                :qty, :gav, :price, 1.000000, :mkt, :unreal, :bid
             )'
        );
        $updateSnap = $this->db()->prepare(
            'UPDATE position_snapshots
             SET quantity = :qty, avg_cost_sek = :gav, market_price_native = :price,
                 market_value_sek = :mkt, unrealized_pnl_sek = :unreal, import_batch_id = :bid
             WHERE id = :id AND family_id = :fid'
        );
        $insertPosStaging = $this->db()->prepare(
            "INSERT INTO import_staging_rows (
                family_id, import_batch_id, row_index, row_type, status,
                parsed_json, raw_row_json, error_message
             ) VALUES (
                :fid, :bid, :ridx, 'POSITION', 'QUARANTINE',
                :parsed, :raw, :err
             )"
        );

        Database::transaction(function () use (
            $parsed,
            $familyId,
            $batchId,
            $defaultAccountId,
            $findSnap,
            $insertSnap,
            $updateSnap,
            $insertPosStaging,
            &$totalRows,
            &$insertedNew,
            &$skippedIgnored,
            &$quarantinedRows
        ): void {
            foreach ($parsed['rows'] as $row) {
                $totalRows++;
                if (!empty($row['ignored'])) {
                    continue;
                }
                $acctId = isset($row['account_id']) && (int) $row['account_id'] > 0
                    ? (int) $row['account_id']
                    : ($defaultAccountId !== null ? (int) $defaultAccountId : 0);

                if (empty($row['valid']) || $acctId <= 0) {
                    $posErr = empty($row['valid'])
                        ? (trim((string) ($row['error_message'] ?? '')) ?: 'Ogiltig positionsrad.')
                        : 'Saknar målkonto (account_id kunde inte kopplas — välj konto eller kontobeslut i Steg B).';
                    $rawRow = is_array($row['raw_row'] ?? null) ? $row['raw_row'] : [];
                    $insertPosStaging->execute([
                        ':fid'    => $familyId,
                        ':bid'    => $batchId,
                        ':ridx'   => (int) ($row['row_index'] ?? 0),
                        ':parsed' => PiiScrubber::scrubToJson([
                            'booking_date'      => $row['snapshot_date'] ?? null,
                            'description_clean' => $row['instrument_name'] ?? '',
                            'amount_sek'        => $row['market_value_sek'] ?? null,
                        ]),
                        ':raw'    => PiiScrubber::scrubToJson($rawRow),
                        ':err'    => mb_substr($posErr, 0, 255),
                    ]);
                    $quarantinedRows++;
                    continue;
                }

                $assetType = (string) ($row['asset_type'] ?? 'STOCK');
                $curr = strtoupper((string) ($row['currency'] ?? 'SEK'));
                $faid = $this->upsertFamilyAsset(
                    $familyId,
                    $row['isin'],
                    (string) $row['instrument_name'],
                    $curr,
                    $assetType,
                    isset($row['ticker']) ? (string) $row['ticker'] : null,
                    isset($row['country']) ? (string) $row['country'] : null,
                    isset($row['market_mic']) ? (string) $row['market_mic'] : null
                );

                $snapDate = (string) ($row['snapshot_date'] ?? date('Y-m-d'));
                $qty = DecimalMath::normalize((string) $row['quantity'], 6);
                $gav = DecimalMath::normalize((string) ($row['avg_cost_sek'] ?? '0'), 6);
                $price = DecimalMath::normalize((string) ($row['market_price_native'] ?? '0'), 6);
                $mkt = DecimalMath::normalize((string) ($row['market_value_sek'] ?? '0'), 2);
                $costBasis = DecimalMath::mul($qty, $gav, 2);
                $unreal = DecimalMath::sub($mkt, $costBasis, 2);

                $findSnap->execute([':fid' => $familyId, ':aid' => $acctId, ':faid' => $faid, ':dt' => $snapDate]);
                $existingId = $findSnap->fetchColumn();
                if ($existingId !== false) {
                    $updateSnap->execute([
                        ':qty'    => $qty,
                        ':gav'    => $gav,
                        ':price'  => $price,
                        ':mkt'    => $mkt,
                        ':unreal' => $unreal,
                        ':bid'    => $batchId,
                        ':id'     => (int) $existingId,
                        ':fid'    => $familyId,
                    ]);
                } else {
                    $insertSnap->execute([
                        ':fid'    => $familyId,
                        ':aid'    => $acctId,
                        ':faid'   => $faid,
                        ':dt'     => $snapDate,
                        ':qty'    => $qty,
                        ':gav'    => $gav,
                        ':price'  => $price,
                        ':mkt'    => $mkt,
                        ':unreal' => $unreal,
                        ':bid'    => $batchId,
                    ]);
                }
                $insertedNew++;
            }
        });

        $summary = [
            'source_name'              => $sourceName,
            'target_domain'            => 'INVESTMENT_POSITIONS',
            'total_rows'               => $totalRows,
            'inserted_new'             => $insertedNew,
            'skipped_duplicates'       => $skippedDuplicates,
            'skipped_ignored_accounts' => $skippedIgnored,
            'quarantined_rows'         => $quarantinedRows,
        ];

        $this->finalizeBatch($batchId, $familyId, $summary);
        Auth::auditLog($familyId, $ctx->userId, $ctx->actorRole(), 'UNIVERSAL_POS_IMPORT_COMMITTED', 'import_batch', (string) $batchId, $summary);

        return array_merge([
            'status'            => 'COMMITTED',
            'batch_id'          => $batchId,
            'source_type'       => $sourceType,
            'filename'          => $safeFilename,
            'import_profile_id' => $profileId,
        ], $summary);
    }

    /**
     * Sparar en idempotent minPension.se-snapshot (fonder -> position_snapshots + daily_prices,
     * saldobaserade konton -> account_balance_snapshots) samt förifyller pension_account_plans
     * UTAN att skriva över användarens manuellt ändrade uttagsplaner.
     *
     * @param list<array<string, mixed>> $resolvedAccounts
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function dispatchMinPensionSnapshot(TenantContext $ctx, array $resolvedAccounts, array $meta): array
    {
        $familyId = $ctx->requireFamilyId();
        $safeFilename = mb_substr(PiiScrubber::scrubString((string) ($meta['filename'] ?? 'minpension.pdf')), 0, 255);
        $fileHash = isset($meta['file_hash_sha256']) && is_string($meta['file_hash_sha256']) ? $meta['file_hash_sha256'] : null;
        $sourceName = (string) ($meta['source_name'] ?? 'minPension');
        $skippedIgnored = (int) ($meta['skipped_ignored_accounts'] ?? 0);

        $profileId = isset($meta['import_profile_id']) && (int) $meta['import_profile_id'] > 0
            ? (int) $meta['import_profile_id']
            : null;
        $singleAccountId = count($resolvedAccounts) === 1
            ? (int) ($resolvedAccounts[0]['target_account_id'] ?? 0)
            : 0;

        $pdo = $this->db();
        $pdo->prepare(
            "INSERT INTO import_batches (
                family_id, account_id, import_profile_id, source_type, original_filename, file_hash_sha256,
                status, uploaded_by_user_id
             ) VALUES (
                :fid, :aid, :pid, 'PENSION_SNAPSHOT', :fname, :hash,
                'STAGING', :uid
             )"
        )->execute([
            ':fid'   => $familyId,
            ':aid'   => $singleAccountId > 0 ? $singleAccountId : null,
            ':pid'   => $profileId,
            ':fname' => $safeFilename,
            ':hash'  => $fileHash,
            ':uid'   => $ctx->userId,
        ]);
        $batchId = (int) $pdo->lastInsertId();

        $totalRows = 0;
        $insertedNew = 0;
        $skippedDuplicates = 0;
        $balanceSnapshotsSaved = 0;
        $positionSnapshotsSaved = 0;
        $plansCreated = 0;
        $hasPlansTable = CorporateActionEngine::hasTable($this->db(), 'pension_account_plans');
        $hasDailyPrices = CorporateActionEngine::hasTable($this->db(), 'daily_prices');
        $hasGlobalAssets = CorporateActionEngine::hasTable($this->db(), 'global_assets');

        $findBalSameDate = $this->db()->prepare(
            "SELECT id, balance_sek FROM account_balance_snapshots
             WHERE family_id = :fid AND account_id = :aid AND snapshot_date = :dt
             ORDER BY id DESC LIMIT 1"
        );
        $insertBal = $this->db()->prepare(
            "INSERT INTO account_balance_snapshots (
                family_id, account_id, snapshot_date, balance_sek, source, import_batch_id, note
             ) VALUES (
                :fid, :aid, :dt, :bal, 'IMPORT', :bid, :note
             )"
        );
        $updateBal = $this->db()->prepare(
            "UPDATE account_balance_snapshots
             SET balance_sek = :bal, source = 'IMPORT', import_batch_id = :bid, note = :note
             WHERE id = :id AND family_id = :fid"
        );
        $selectPosByDate = $this->db()->prepare(
            'SELECT family_asset_id, quantity, market_price_native, market_value_sek
             FROM position_snapshots
             WHERE family_id = :fid AND account_id = :aid AND snapshot_date = :dt'
        );
        $delPosByDate = $this->db()->prepare(
            'DELETE FROM position_snapshots WHERE family_id = :fid AND account_id = :aid AND snapshot_date = :dt'
        );
        $insertPos = $this->db()->prepare(
            'INSERT INTO position_snapshots (
                family_id, account_id, family_asset_id, snapshot_date,
                quantity, avg_cost_sek, market_price_native, fx_rate, market_value_sek, unrealized_pnl_sek, import_batch_id
             ) VALUES (
                :fid, :aid, :faid, :dt,
                :qty, 0.000000, :price, 1.000000, :mkt, 0.00, :bid
             )'
        );
        $chkPlan = $hasPlansTable ? $this->db()->prepare(
            'SELECT account_id FROM pension_account_plans WHERE account_id = :aid LIMIT 1'
        ) : null;
        $insertPlan = $hasPlansTable ? $this->db()->prepare(
            'INSERT INTO pension_account_plans (
                account_id, family_id, pension_category, pension_subtype,
                expected_annual_return_pct, payout_start_month,
                payout_duration_type, payout_duration_years,
                divisor_override, fixed_monthly_payout_sek
             ) VALUES (
                :aid, :fid, :cat, :sub,
                :ret, :start_m,
                :dur_type, :dur_yrs,
                NULL, :fixed_pmt
             )'
        ) : null;

        Database::transaction(function () use (
            $resolvedAccounts,
            $familyId,
            $batchId,
            $sourceName,
            $hasGlobalAssets,
            $hasDailyPrices,
            $findBalSameDate,
            $insertBal,
            $updateBal,
            $selectPosByDate,
            $delPosByDate,
            $insertPos,
            $chkPlan,
            $insertPlan,
            &$totalRows,
            &$insertedNew,
            &$skippedDuplicates,
            &$balanceSnapshotsSaved,
            &$positionSnapshotsSaved,
            &$plansCreated
        ): void {
            foreach ($resolvedAccounts as $acc) {
                $aid = (int) ($acc['target_account_id'] ?? 0);
                if ($aid <= 0) {
                    continue;
                }
                $valDate = (string) ($acc['value_date'] ?? date('Y-m-d'));
                $capitalSek = DecimalMath::normalize((string) ($acc['capital_sek'] ?? '0.00'), 2);
                $funds = is_array($acc['funds'] ?? null) ? $acc['funds'] : [];
                $validFunds = [];
                foreach ($funds as $f) {
                    if (!is_array($f)) {
                        continue;
                    }
                    $qtyStr = (string) ($f['units'] ?? '0');
                    $valStr = (string) ($f['value_sek'] ?? '0');
                    try {
                        $qty = DecimalMath::normalize($qtyStr, 6);
                        $val = DecimalMath::normalize($valStr, 2);
                    } catch (\InvalidArgumentException) {
                        continue;
                    }
                    if (DecimalMath::compare($qty, '0', 6) <= 0) {
                        continue;
                    }
                    $navRaw = (string) ($f['nav_price'] ?? '0');
                    try {
                        $nav = DecimalMath::normalize($navRaw, 6);
                    } catch (\InvalidArgumentException) {
                        $nav = '0.000000';
                    }
                    if (DecimalMath::compare($nav, '0', 6) <= 0) {
                        $nav = DecimalMath::div($val, $qty, 6);
                    }
                    $isinRaw = strtoupper(preg_replace('/\s+/', '', (string) ($f['isin'] ?? '')) ?? '');
                    $fundIsin = preg_match('/^[A-Z]{2}[A-Z0-9]{10}$/', $isinRaw) === 1 ? $isinRaw : null;
                    $validFunds[] = [
                        'fund_name'  => trim((string) ($f['fund_name'] ?? 'Fond')),
                        'isin'       => $fundIsin,
                        'value_sek'  => $val,
                        'units'      => $qty,
                        'nav_price'  => $nav,
                        'value_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f['value_date'] ?? '')) === 1
                            ? (string) $f['value_date']
                            : $valDate,
                    ];
                }

                if ($validFunds !== []) {
                    $resolvedFunds = [];
                    $newSignatureParts = [];
                    foreach ($validFunds as $vf) {
                        $globalId = $hasGlobalAssets ? $this->upsertGlobalFundByName($vf['fund_name'], $vf['isin'] ?? null) : null;
                        $familyAssetId = $this->upsertFamilyFundByName($familyId, $globalId, $vf['fund_name'], $vf['isin'] ?? null);
                        $vf['global_asset_id'] = $globalId;
                        $vf['family_asset_id'] = $familyAssetId;
                        $resolvedFunds[] = $vf;
                        $newSignatureParts[] = $familyAssetId . '|' . $vf['units'] . '|' . $vf['nav_price'] . '|' . $vf['value_sek'];
                    }
                    sort($newSignatureParts);

                    $selectPosByDate->execute([':fid' => $familyId, ':aid' => $aid, ':dt' => $valDate]);
                    $existingPosRows = $selectPosByDate->fetchAll();
                    $existingSignatureParts = [];
                    foreach ($existingPosRows as $epr) {
                        $existingSignatureParts[] = (int) $epr['family_asset_id']
                            . '|' . DecimalMath::normalize((string) $epr['quantity'], 6)
                            . '|' . DecimalMath::normalize((string) $epr['market_price_native'], 6)
                            . '|' . DecimalMath::normalize((string) $epr['market_value_sek'], 2);
                    }
                    sort($existingSignatureParts);

                    if ($existingSignatureParts !== [] && $existingSignatureParts === $newSignatureParts) {
                        // Exakt samma fondsnapshot finns redan för konto + datum — behåll ursprunglig import_batch_id
                        foreach ($resolvedFunds as $vf) {
                            $totalRows++;
                            $skippedDuplicates++;
                        }
                    } else {
                        $delPosByDate->execute([':fid' => $familyId, ':aid' => $aid, ':dt' => $valDate]);
                        foreach ($resolvedFunds as $vf) {
                            $totalRows++;
                            $globalId = $vf['global_asset_id'];
                            $familyAssetId = $vf['family_asset_id'];

                            $insertPos->execute([
                                ':fid'   => $familyId,
                                ':aid'   => $aid,
                                ':faid'  => $familyAssetId,
                                ':dt'    => $valDate,
                                ':qty'   => $vf['units'],
                                ':price' => $vf['nav_price'],
                                ':mkt'   => $vf['value_sek'],
                                ':bid'   => $batchId,
                            ]);

                            if ($hasDailyPrices && $globalId !== null && DecimalMath::compare($vf['nav_price'], '0', 6) > 0) {
                                $this->upsertMinPensionDailyPrice($globalId, $vf['value_date'], $vf['nav_price']);
                            }

                            $positionSnapshotsSaved++;
                            $insertedNew++;
                        }
                    }
                } else {
                    $totalRows++;
                    $note = mb_substr(PiiScrubber::scrubString(
                        trim(sprintf('%s (%s)', (string) ($acc['product_name'] ?? 'Pension'), $sourceName))
                    ), 0, 255);
                    $findBalSameDate->execute([':fid' => $familyId, ':aid' => $aid, ':dt' => $valDate]);
                    $existingBal = $findBalSameDate->fetch();
                    if (is_array($existingBal)) {
                        $existingVal = DecimalMath::normalize((string) $existingBal['balance_sek'], 2);
                        if (DecimalMath::compare($existingVal, $capitalSek, 2) === 0) {
                            $skippedDuplicates++;
                        } else {
                            $updateBal->execute([
                                ':bal'  => $capitalSek,
                                ':bid'  => $batchId,
                                ':note' => $note,
                                ':id'   => (int) $existingBal['id'],
                                ':fid'  => $familyId,
                            ]);
                            $balanceSnapshotsSaved++;
                            $insertedNew++;
                        }
                    } else {
                        $insertBal->execute([
                            ':fid'  => $familyId,
                            ':aid'  => $aid,
                            ':dt'   => $valDate,
                            ':bal'  => $capitalSek,
                            ':bid'  => $batchId,
                            ':note' => $note,
                        ]);
                        $balanceSnapshotsSaved++;
                        $insertedNew++;
                    }
                }

                // Förifyll pension_account_plans ENDAST om rad saknas — skriv ALDRIG över användarens manuella planinställningar:
                // is_tax_free_payout, contribution_mode, contribution_monthly_sek, contribution_salary_pct,
                // contribution_end_month, target_monthly_pension_sek, payout_schedule_json, expected_annual_return_pct,
                // payout_start_month, payout_duration_type, payout_duration_years, divisor_override, fixed_monthly_payout_sek,
                // capital_fee_pct, fixed_annual_fee_sek, has_repayment_protection, forecast_rate_pct, guaranteed_monthly_sek,
                // payout_events_json.
                if ($chkPlan !== null && $insertPlan !== null) {
                    $chkPlan->execute([':aid' => $aid]);
                    if ($chkPlan->fetchColumn() === false) {
                        $pCat = strtoupper((string) ($acc['pension_category'] ?? 'OCCUPATIONAL'));
                        if (!in_array($pCat, ['PUBLIC', 'OCCUPATIONAL', 'PRIVATE'], true)) {
                            $pCat = 'OCCUPATIONAL';
                        }
                        $pSub = strtoupper((string) ($acc['pension_subtype'] ?? ($validFunds !== [] ? 'FUND' : 'TRADITIONAL')));
                        if (!in_array($pSub, ['INCOME_PENSION', 'PREMIUM_PENSION', 'DEFINED_BENEFIT', 'TRADITIONAL', 'FUND', 'DEPOT'], true)) {
                            $pSub = $validFunds !== [] ? 'FUND' : 'TRADITIONAL';
                        }
                        // Default real nettoavkastning i dagens penningvärde (Inkomstpension = 0,00 % utöver inkomstindex)
                        $defaultRet = $pSub === 'INCOME_PENSION' ? '0.00' : '2.10';
                        $startMonth = isset($acc['agreed_payout_start_month']) && preg_match('/^\d{4}-\d{2}$/', (string) $acc['agreed_payout_start_month']) === 1
                            ? (string) $acc['agreed_payout_start_month']
                            : null;
                        $durType = strtoupper((string) ($acc['agreed_payout_duration_type'] ?? 'LIFETIME')) === 'FIXED_YEARS'
                            ? 'FIXED_YEARS'
                            : 'LIFETIME';
                        $durYears = ($durType === 'FIXED_YEARS' && isset($acc['agreed_payout_duration_years']) && (int) $acc['agreed_payout_duration_years'] > 0)
                            ? (int) $acc['agreed_payout_duration_years']
                            : null;
                        if ($durType === 'FIXED_YEARS' && $durYears === null) {
                            $durType = 'LIFETIME';
                        }
                        $fixedPmt = isset($acc['earned_monthly_pension_sek']) && $acc['earned_monthly_pension_sek'] !== null && $acc['earned_monthly_pension_sek'] !== ''
                            ? DecimalMath::normalize((string) $acc['earned_monthly_pension_sek'], 2)
                            : null;

                        $insertPlan->execute([
                            ':aid'       => $aid,
                            ':fid'       => $familyId,
                            ':cat'       => $pCat,
                            ':sub'       => $pSub,
                            ':ret'       => $defaultRet,
                            ':start_m'   => $startMonth,
                            ':dur_type'  => $durType,
                            ':dur_yrs'   => $durYears,
                            ':fixed_pmt' => $fixedPmt,
                        ]);
                        $plansCreated++;
                    }
                }
            }
        });

        $summary = [
            'source_name'              => $sourceName,
            'target_domain'            => 'PENSION_SNAPSHOT',
            'total_rows'               => $totalRows,
            'inserted_new'             => $insertedNew,
            'skipped_duplicates'       => $skippedDuplicates,
            'skipped_ignored_accounts' => $skippedIgnored,
            'quarantined_rows'         => 0,
            'balance_snapshots_saved'  => $balanceSnapshotsSaved,
            'position_snapshots_saved' => $positionSnapshotsSaved,
            'plans_created'            => $plansCreated,
            'accounts_processed'       => count($resolvedAccounts),
        ];

        $this->finalizeBatch($batchId, $familyId, $summary, $singleAccountId > 0 ? $singleAccountId : null);
        Auth::auditLog($familyId, $ctx->userId, $ctx->actorRole(), 'MINPENSION_IMPORT_COMMITTED', 'import_batch', (string) $batchId, $summary);

        return array_merge([
            'status'       => 'COMMITTED',
            'batch_id'     => $batchId,
            'source_type'  => 'PENSION_SNAPSHOT',
            'filename'     => $safeFilename,
            'account_id'   => $singleAccountId > 0 ? $singleAccountId : null,
        ], $summary);
    }

    private function upsertGlobalFundByName(string $fundName, ?string $isin = null): ?int
    {
        $clean = mb_substr(trim($fundName), 0, 160);
        if ($clean === '') {
            return null;
        }
        $cleanIsin = ($isin !== null && preg_match('/^[A-Z]{2}[A-Z0-9]{10}$/', $isin) === 1) ? $isin : null;
        try {
            if ($cleanIsin !== null) {
                $byIsin = $this->db()->prepare('SELECT id FROM global_assets WHERE isin = :isin LIMIT 1');
                $byIsin->execute([':isin' => $cleanIsin]);
                $isinId = $byIsin->fetchColumn();
                if ($isinId !== false) {
                    return (int) $isinId;
                }
            }
            $stmt = $this->db()->prepare(
                "SELECT id, isin FROM global_assets WHERE asset_type = 'FUND' AND LOWER(TRIM(name)) = LOWER(:name) LIMIT 1"
            );
            $stmt->execute([':name' => $clean]);
            $row = $stmt->fetch();
            if (is_array($row)) {
                $gid = (int) $row['id'];
                if ($cleanIsin !== null && empty($row['isin'])) {
                    $this->db()->prepare('UPDATE global_assets SET isin = :isin WHERE id = :id')
                        ->execute([':isin' => $cleanIsin, ':id' => $gid]);
                }
                return $gid;
            }
            $pdo = $this->db();
            $pdo->prepare(
                "INSERT INTO global_assets (isin, ticker, name, asset_type, currency, is_active)
                 VALUES (:isin, NULL, :name, 'FUND', 'SEK', 1)"
            )->execute([':isin' => $cleanIsin, ':name' => $clean]);
            return (int) $pdo->lastInsertId();
        } catch (\Throwable) {
            return null;
        }
    }

    private function upsertFamilyFundByName(int $familyId, ?int $globalAssetId, string $fundName, ?string $isin = null): int
    {
        $clean = mb_substr(trim($fundName), 0, 160);
        $cleanIsin = ($isin !== null && preg_match('/^[A-Z]{2}[A-Z0-9]{10}$/', $isin) === 1) ? $isin : null;
        $stmt = $this->db()->prepare(
            "SELECT id, global_asset_id, isin FROM family_assets
             WHERE family_id = :fid AND LOWER(TRIM(name)) = LOWER(:name)
             LIMIT 1"
        );
        $stmt->execute([':fid' => $familyId, ':name' => $clean]);
        $row = $stmt->fetch();
        if (is_array($row)) {
            $fidAsset = (int) $row['id'];
            if ($row['global_asset_id'] === null && $globalAssetId !== null) {
                $this->db()->prepare('UPDATE family_assets SET global_asset_id = :gid WHERE id = :id AND family_id = :fid')
                    ->execute([':gid' => $globalAssetId, ':id' => $fidAsset, ':fid' => $familyId]);
            }
            if ($cleanIsin !== null && empty($row['isin'])) {
                $this->db()->prepare('UPDATE family_assets SET isin = :isin WHERE id = :id AND family_id = :fid')
                    ->execute([':isin' => $cleanIsin, ':id' => $fidAsset, ':fid' => $familyId]);
            }
            return $fidAsset;
        }

        $pdo = $this->db();
        $hasStatus = CorporateActionEngine::hasColumn($pdo, 'family_assets', 'status');
        if ($hasStatus) {
            $pdo->prepare(
                "INSERT INTO family_assets (family_id, global_asset_id, isin, ticker, name, asset_type, currency, is_active, status)
                 VALUES (:fid, :gid, :isin, NULL, :name, 'FUND', 'SEK', 1, 'ACTIVE')"
            )->execute([':fid' => $familyId, ':gid' => $globalAssetId, ':isin' => $cleanIsin, ':name' => $clean]);
        } else {
            $pdo->prepare(
                "INSERT INTO family_assets (family_id, global_asset_id, isin, ticker, name, asset_type, currency, is_active)
                 VALUES (:fid, :gid, :isin, NULL, :name, 'FUND', 'SEK', 1)"
            )->execute([':fid' => $familyId, ':gid' => $globalAssetId, ':isin' => $cleanIsin, ':name' => $clean]);
        }
        return (int) $pdo->lastInsertId();
    }

    private function upsertMinPensionDailyPrice(int $globalAssetId, string $priceDate, string $navPrice): void
    {
        if (DecimalMath::compare($navPrice, '0', 6) <= 0) {
            return;
        }
        // Spara inte över en nyare extern marknadskurs
        $newerExt = $this->db()->prepare(
            "SELECT id FROM daily_prices
             WHERE global_asset_id = :gid AND price_date >= :dt
               AND source NOT IN ('MINPENSION_SNAPSHOT', 'FALLBACK_LAST_KNOWN', 'AVANZA_SNAPSHOT', 'AVANZA_POSITION')
               AND (close_price + 0) > 0
             LIMIT 1"
        );
        $newerExt->execute([':gid' => $globalAssetId, ':dt' => $priceDate]);
        if ($newerExt->fetchColumn() !== false) {
            return;
        }

        $sameDay = $this->db()->prepare(
            'SELECT id, source FROM daily_prices WHERE global_asset_id = :gid AND price_date = :dt LIMIT 1'
        );
        $sameDay->execute([':gid' => $globalAssetId, ':dt' => $priceDate]);
        $existing = $sameDay->fetch();
        if (is_array($existing)) {
            $src = strtoupper((string) ($existing['source'] ?? ''));
            if (in_array($src, ['MINPENSION_SNAPSHOT', 'FALLBACK_LAST_KNOWN', 'AVANZA_SNAPSHOT', 'AVANZA_POSITION'], true)) {
                $this->db()->prepare(
                    "UPDATE daily_prices SET close_price = :p, currency = 'SEK', source = 'MINPENSION_SNAPSHOT' WHERE id = :id"
                )->execute([':p' => $navPrice, ':id' => (int) $existing['id']]);
            }
            return;
        }

        $this->db()->prepare(
            "INSERT INTO daily_prices (global_asset_id, price_date, close_price, currency, source)
             VALUES (:gid, :dt, :p, 'SEK', 'MINPENSION_SNAPSHOT')"
        )->execute([
            ':gid' => $globalAssetId,
            ':dt'  => $priceDate,
            ':p'   => $navPrice,
        ]);
    }

    /**
     * @param array<string, mixed> $meta
     */
    private static function resolveBatchSourceType(array $meta): string
    {
        $allowed = ['UNIVERSAL_IMPORT', 'AI_DOCUMENT', 'VISION_OCR', 'PDF_TEXT', 'PENSION_SNAPSHOT'];
        $candidate = strtoupper(trim((string) ($meta['source_type'] ?? 'UNIVERSAL_IMPORT')));
        return in_array($candidate, $allowed, true) ? $candidate : 'UNIVERSAL_IMPORT';
    }

    /**
     * Beräknar stabil, källoberoende SHA-256-nyckel för ett upptäckt konto i importflödet
     * (påverkas inte av om användaren ändrar source_name i Steg A eller maskar numret i UI).
     */
    public static function computeStableAccountKey(int $familyId, string $rawIdentifier): string
    {
        $trimmed = trim($rawIdentifier);
        if ($trimmed === '') {
            return '';
        }
        $isNumeric = preg_match('/\d/', $trimmed) === 1 && preg_match('/\p{L}/u', $trimmed) !== 1;
        if ($isNumeric) {
            $digits = preg_replace('/\D+/', '', $trimmed) ?? $trimmed;
            return hash('sha256', sprintf('acctkey:%d:num:%s', $familyId, $digits));
        }
        $collapsed = preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
        return hash('sha256', sprintf('acctkey:%d:txt:%s', $familyId, mb_strtolower($collapsed, 'UTF-8')));
    }

    /**
     * Mappar kortformer från MindStudio `extract_document_rows` till databasens fullständiga kanoniska beteendekoder.
     */
    public static function normalizeCanonicalBehaviorCode(string $code): string
    {
        $upper = strtoupper(trim($code));
        return match ($upper) {
            'DEPOSIT'                => 'CASH_DEPOSIT',
            'WITHDRAWAL'             => 'CASH_WITHDRAWAL',
            'INTEREST'               => 'INTEREST_INCOME',
            'TAX_REFUND',
            'WITHHOLDING_TAX_REFUND' => 'FOREIGN_TAX_REFUND',
            'FEE', 'OTHER'           => 'OTHER_FEE_OR_ADJUSTMENT',
            'TRANSFER_IN', 'TRANSFER_OUT' => 'INTERNAL_TRANSFER',
            ''                       => 'OTHER_FEE_OR_ADJUSTMENT',
            default                  => $upper,
        };
    }

    /**
     * @param array<string, mixed> $summary
     */
    private function finalizeBatch(int $batchId, int $familyId, array $summary, ?int $resolvedAccountId = null): void
    {
        $this->db()->prepare(
            "UPDATE import_batches
             SET account_id = COALESCE(account_id, :resolved_aid),
                 status = 'COMMITTED',
                 total_rows = :total,
                 inserted_new = :ins,
                 skipped_duplicates = :dup,
                 skipped_ignored_accounts = :ign,
                 quarantined_rows = :quar,
                 summary_json = :sum,
                 committed_at = CURRENT_TIMESTAMP
             WHERE id = :bid AND family_id = :fid"
        )->execute([
            ':resolved_aid' => $resolvedAccountId,
            ':total'        => (int) ($summary['total_rows'] ?? 0),
            ':ins'          => (int) ($summary['inserted_new'] ?? 0),
            ':dup'          => (int) ($summary['skipped_duplicates'] ?? 0),
            ':ign'          => (int) ($summary['skipped_ignored_accounts'] ?? 0),
            ':quar'         => (int) ($summary['quarantined_rows'] ?? 0),
            ':sum'          => PiiScrubber::scrubToJson($summary),
            ':bid'          => $batchId,
            ':fid'          => $familyId,
        ]);
    }

    private function upsertFamilyAsset(
        int $familyId,
        ?string $isin,
        string $name,
        string $currency,
        string $assetType,
        ?string $ticker = null,
        ?string $country = null,
        ?string $marketMic = null
    ): int {
        $cleanName = mb_substr(trim($name) !== '' ? trim($name) : 'Okänt värdepapper', 0, 160);
        $cleanIsin = $isin !== null && trim($isin) !== '' ? strtoupper(mb_substr(trim($isin), 0, 20)) : null;
        $cleanTicker = $ticker !== null && trim($ticker) !== '' ? mb_substr(trim($ticker), 0, 32) : null;
        $cleanCountry = $country !== null && trim($country) !== '' ? strtoupper(mb_substr(trim($country), 0, 64)) : null;
        $cleanMic = $marketMic !== null && trim($marketMic) !== '' ? strtoupper(mb_substr(trim($marketMic), 0, 16)) : null;

        if ($cleanIsin !== null) {
            $stmt = $this->db()->prepare('SELECT id FROM family_assets WHERE family_id = :fid AND isin = :isin LIMIT 1');
            $stmt->execute([':fid' => $familyId, ':isin' => $cleanIsin]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                $existingId = (int) $id;
                $this->enrichExistingFamilyAsset($familyId, $existingId, $cleanTicker, $cleanCountry, $cleanMic, $assetType);
                return $existingId;
            }
        } else {
            $stmt = $this->db()->prepare('SELECT id FROM family_assets WHERE family_id = :fid AND isin IS NULL AND LOWER(name) = LOWER(:name) LIMIT 1');
            $stmt->execute([':fid' => $familyId, ':name' => $cleanName]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                $existingId = (int) $id;
                $this->enrichExistingFamilyAsset($familyId, $existingId, $cleanTicker, $cleanCountry, $cleanMic, $assetType);
                return $existingId;
            }
        }

        $globalAssetId = null;
        if ($cleanIsin !== null) {
            try {
                $gStmt = $this->db()->prepare('SELECT id FROM global_assets WHERE isin = :isin LIMIT 1');
                $gStmt->execute([':isin' => $cleanIsin]);
                $gId = $gStmt->fetchColumn();
                if ($gId !== false) {
                    $globalAssetId = (int) $gId;
                } else {
                    $pdo = $this->db();
                    $pdo->prepare(
                        'INSERT INTO global_assets (isin, ticker, name, asset_type, currency, is_active) VALUES (:isin, :ticker, :name, :type, :curr, 1)'
                    )->execute([
                        ':isin'   => $cleanIsin,
                        ':ticker' => $cleanTicker,
                        ':name'   => $cleanName,
                        ':type'   => $assetType,
                        ':curr'   => substr($currency, 0, 3),
                    ]);
                    $globalAssetId = (int) $pdo->lastInsertId();
                }
            } catch (\Throwable) {
                $globalAssetId = null;
            }
        }

        $pdo = $this->db();
        if ($this->familyAssetsHasMetadataColumns()) {
            $pdo->prepare(
                'INSERT INTO family_assets (family_id, global_asset_id, isin, ticker, name, asset_type, currency, country, market_mic, is_active)
                 VALUES (:fid, :gid, :isin, :ticker, :name, :type, :curr, :country, :mic, 1)'
            )->execute([
                ':fid'     => $familyId,
                ':gid'     => $globalAssetId,
                ':isin'    => $cleanIsin,
                ':ticker'  => $cleanTicker,
                ':name'    => $cleanName,
                ':type'    => $assetType,
                ':curr'    => substr($currency, 0, 3),
                ':country' => $cleanCountry,
                ':mic'     => $cleanMic,
            ]);
        } else {
            $pdo->prepare(
                'INSERT INTO family_assets (family_id, global_asset_id, isin, ticker, name, asset_type, currency, is_active)
                 VALUES (:fid, :gid, :isin, :ticker, :name, :type, :curr, 1)'
            )->execute([
                ':fid'    => $familyId,
                ':gid'    => $globalAssetId,
                ':isin'   => $cleanIsin,
                ':ticker' => $cleanTicker,
                ':name'   => $cleanName,
                ':type'   => $assetType,
                ':curr'   => substr($currency, 0, 3),
            ]);
        }
        return (int) $pdo->lastInsertId();
    }

    private ?bool $hasAssetMetaCols = null;

    private function familyAssetsHasMetadataColumns(): bool
    {
        if ($this->hasAssetMetaCols !== null) {
            return $this->hasAssetMetaCols;
        }
        try {
            $driver = (string) $this->db()->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $cols = $this->db()->query('PRAGMA table_info(family_assets)')->fetchAll(PDO::FETCH_COLUMN, 1);
                $this->hasAssetMetaCols = in_array('country', $cols, true) && in_array('market_mic', $cols, true);
            } else {
                $stmt = $this->db()->query("SHOW COLUMNS FROM family_assets LIKE 'market_mic'");
                $this->hasAssetMetaCols = $stmt !== false && $stmt->fetch() !== false;
            }
        } catch (\Throwable) {
            $this->hasAssetMetaCols = false;
        }
        return $this->hasAssetMetaCols;
    }

    private function enrichExistingFamilyAsset(
        int $familyId,
        int $assetId,
        ?string $ticker,
        ?string $country,
        ?string $marketMic,
        string $assetType
    ): void {
        if ($ticker === null && $country === null && $marketMic === null && $assetType === 'STOCK') {
            return;
        }
        try {
            if ($this->familyAssetsHasMetadataColumns()) {
                $this->db()->prepare(
                    "UPDATE family_assets
                     SET ticker = COALESCE(NULLIF(ticker, ''), :ticker),
                         country = COALESCE(NULLIF(country, ''), :country),
                         market_mic = COALESCE(NULLIF(market_mic, ''), :mic),
                         asset_type = CASE WHEN :atype IN ('ETF','FUND','BOND','CERTIFICATE') AND asset_type = 'STOCK' THEN :atype_val ELSE asset_type END
                     WHERE id = :id AND family_id = :fid"
                )->execute([
                    ':ticker'    => $ticker,
                    ':country'   => $country,
                    ':mic'       => $marketMic,
                    ':atype'     => $assetType,
                    ':atype_val' => $assetType,
                    ':id'        => $assetId,
                    ':fid'       => $familyId,
                ]);
            }
        } catch (\Throwable) {
            // Best-effort berikning
        }
    }

    /**
     * @param list<array{row_index: int, cells: list<string>}> $rows
     * @param array<string, mixed> $rules
     */
    private function resolveSnapshotDate(array $rows, array $rules, ?string $override, string $filename = ''): ?string
    {
        if ($override !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($override)) === 1) {
            return trim($override);
        }

        if (isset($rules['snapshot_date_row_index']) && is_numeric($rules['snapshot_date_row_index'])) {
            $rIdx = (int) $rules['snapshot_date_row_index'];
            if (isset($rows[$rIdx])) {
                $cells = $rows[$rIdx]['cells'] ?? [];
                if (isset($rules['snapshot_date_col_index']) && is_numeric($rules['snapshot_date_col_index'])) {
                    $cIdx = (int) $rules['snapshot_date_col_index'];
                    $val = trim((string) ($cells[$cIdx] ?? ''));
                    $norm = $this->extractIsoDateFromString($val);
                    if ($norm !== null) {
                        return $norm;
                    }
                }
                foreach ($cells as $c) {
                    $norm = $this->extractIsoDateFromString((string) $c);
                    if ($norm !== null) {
                        return $norm;
                    }
                }
            }
        }

        if ($filename !== '') {
            $fromName = SwedishBankHintDetector::extractDateFromFilename($filename);
            if ($fromName !== null) {
                return $fromName;
            }
        }

        return null;
    }

    private function extractIsoDateFromString(string $text): ?string
    {
        $direct = BankRowNormalizer::normalizeDate($text);
        if ($direct !== null) {
            return $direct;
        }
        if (preg_match('/(\d{4}-\d{2}-\d{2})/', $text, $m) === 1) {
            return BankRowNormalizer::normalizeDate($m[1]);
        }
        if (preg_match('/(\d{1,2}[.\-\/]\d{1,2}[.\-\/]\d{4})/', $text, $m) === 1) {
            return BankRowNormalizer::normalizeDate($m[1]);
        }
        return null;
    }

    /**
     * Avgör om en rad är en upprepad tabellrubrik, sidnummer, sidfot, lagtext eller matchar
     * skip_footer_patterns (och därför ska hoppas över utan att räknas som ogiltig transaktionsrad).
     *
     * @param list<string> $cells
     * @param list<string> $normHeaderList
     * @param list<string> $skipFooterPatterns
     */
    private function shouldSkipNonDataRow(array $cells, array $normHeaderList, array $skipFooterPatterns): bool
    {
        $joined = trim(implode(' ', array_map(static fn ($c): string => trim((string) $c), $cells)));
        if ($joined === '') {
            return true;
        }
        $joinedLower = mb_strtolower($joined, 'UTF-8');

        // 1. Profilerade skip_footer_patterns
        foreach ($skipFooterPatterns as $pat) {
            if ($pat !== '' && str_contains($joinedLower, $pat)) {
                return true;
            }
        }

        // 2. Sidnummer ("Sid 1(2)", "Sida 2 av 2", "Page 1 of 2")
        if (preg_match('/^(?:sid(?:a)?|page)\s*\d+\s*(?:\(\d+\)|(?:av|of|\/)\s*\d+)$/iu', $joined) === 1) {
            return true;
        }

        // 3. Upprepad rubrikrad (exakt normaliserad match)
        if ($normHeaderList !== []) {
            $normCells = array_values(array_filter(array_map(
                static fn ($c): string => preg_replace('/[\s.:]+/u', '', mb_strtolower(trim((string) $c), 'UTF-8')) ?? '',
                $cells
            )));
            if ($normCells !== [] && $normCells === $normHeaderList) {
                return true;
            }
        }

        // 4. Om raden börjar med giltigt datum eller innehåller ett belopp är det sannolikt en datarad
        $first = trim((string) ($cells[0] ?? ''));
        if (BankRowNormalizer::normalizeDate($first) !== null) {
            return false;
        }
        foreach ($cells as $c) {
            $s = trim(str_replace(["\u{00A0}", "\u{202F}", "\u{2013}", "\u{2212}"], [' ', ' ', '-', '-'], (string) $c));
            if (preg_match('/^[+\-]?\d{1,3}(?:[ .]?\d{3})*[,.]\d{2}(?:\s*(?:SEK|kr))?$/iu', $s) === 1
                || preg_match('/^[+\-]?\d+[,.]\d{2}(?:\s*(?:SEK|kr))?$/iu', $s) === 1) {
                return false;
            }
        }

        // 5. Sidfots- / bolags- / lagtextrader utan datum och utan belopp
        if (preg_match('/\b(?:org\.?\s*nr|säte\s*:|aktiebolag|bankaktiebolag|insättningsgaranti|riksgälden|postadress|besöksadress)\b/iu', $joined) === 1) {
            return true;
        }
        if (mb_strlen($joined, 'UTF-8') > 80) {
            return true;
        }

        return false;
    }

    /**
     * @param list<array{row_index: int, cells: list<string>}> $rows
     * @param array<string, mixed> $accountSource
     */
    private function extractMetadataAccount(array $rows, array $accountSource, int $headerRowIdx = 0): ?string
    {
        $isCandidateAccountNumber = static function (string $val): ?string {
            $v = trim($val);
            if ($v === '' || preg_match('/^\d{4}-\d{2}-\d{2}/', $v) === 1) {
                return null;
            }
            if (preg_match('/\b(?:org\.?\s*nr|period|datum)\b/iu', $v) === 1) {
                return null;
            }
            if (preg_match('/^\d{6}-\d{4}$/', $v) === 1) {
                // Undvik svenskt org.nr/personnr (XXXXXX-XXXX)
                return null;
            }
            if (preg_match('/^[+\-]?\d{1,3}(?:[ .]\d{3})*[,.]\d{2}$/', $v) === 1) {
                // Undvik rena belopp
                return null;
            }
            if (preg_match('/[0-9][0-9\s.\-]{4,24}[0-9]/', $v, $m) === 1) {
                $candidate = trim($m[0]);
                $digits = preg_replace('/\D+/', '', $candidate) ?? '';
                if (strlen($digits) >= 6 && preg_match('/^\d{4}-\d{2}-\d{2}/', $candidate) !== 1 && preg_match('/^\d{6}-\d{4}$/', $candidate) !== 1) {
                    return $candidate;
                }
            }
            return null;
        };

        $rowIdx = isset($accountSource['metadata_row_index']) && is_numeric($accountSource['metadata_row_index'])
            ? (int) $accountSource['metadata_row_index']
            : 0;
        $colIdx = isset($accountSource['metadata_col_index']) && is_numeric($accountSource['metadata_col_index'])
            ? (int) $accountSource['metadata_col_index']
            : null;

        // 1. Exakt angiven (metadata_row_index, metadata_col_index)
        if (isset($rows[$rowIdx])) {
            $cells = $rows[$rowIdx]['cells'] ?? [];
            if ($colIdx !== null && isset($cells[$colIdx])) {
                $hit = $isCandidateAccountNumber((string) $cells[$colIdx]);
                if ($hit !== null) {
                    return $hit;
                }
            }
            foreach ($cells as $c) {
                $str = trim((string) $c);
                if (preg_match('/^\d{4}-\d{2}-\d{2}/', $str) === 1) {
                    continue;
                }
                if (preg_match('/\b(\d{4}(?:-\d)?[\s\-]\d{2,4}[\s.\-]?\d{3,4}(?:[\s.\-]?\d{1,4})?)\b/', $str, $m) === 1) {
                    return trim($m[1]);
                }
            }
        }

        // 2. Generell dynamisk fallback i raderna ovanför transaktionstabellens rubrikrad (0 .. $headerRowIdx - 1)
        //    (hanterar t.ex. varierande adressrader i PDF:er med övre kontosammanfattningstabell)
        $metaLimit = $headerRowIdx > 0 ? min($headerRowIdx, count($rows)) : min(15, count($rows));
        for ($r = 0; $r < $metaLimit; $r++) {
            $cells = $rows[$r]['cells'] ?? [];
            foreach ($cells as $cIdx => $cell) {
                $text = trim((string) $cell);
                if ($text === '') {
                    continue;
                }

                // Inline i samma cell (t.ex. "Kontonummer: 9169-123.456-7")
                if (preg_match('/(?:kontonummer|kontonr|konto|account(?:\s*number|\s*no)?|kortnummer|kortnr|depå(?:nummer)?)\s*[:\-]?\s*([0-9][0-9\s.\-]{5,24}[0-9])/iu', $text, $im) === 1) {
                    $hit = $isCandidateAccountNumber($im[1]);
                    if ($hit !== null) {
                        return $hit;
                    }
                }

                if (preg_match('/^(?:kontonummer|kontonr|konto|account(?:\s*number|\s*no)?|kortnummer|kortnr|depå(?:nummer)?):?$/iu', $text) !== 1) {
                    continue;
                }

                // (a) Cellen direkt under ($r + 1, samma kolumn $cIdx — övre kontosammanfattningstabell)
                if ($r + 1 < $metaLimit && isset($rows[$r + 1]['cells'][$cIdx])) {
                    $hit = $isCandidateAccountNumber((string) $rows[$r + 1]['cells'][$cIdx]);
                    if ($hit !== null) {
                        return $hit;
                    }
                }

                // (b) Cellen direkt bredvid ($r, $cIdx + 1)
                if (isset($cells[$cIdx + 1])) {
                    $hit = $isCandidateAccountNumber((string) $cells[$cIdx + 1]);
                    if ($hit !== null) {
                        return $hit;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $cells
     * @param array<string, mixed> $colMap
     * @param array<string, int> $colIdxByName
     * @param list<string> $candidateKeys
     */
    private function readMappedCell(array $cells, array $colMap, array $colIdxByName, array $candidateKeys): string
    {
        $cellCount = count($cells);
        foreach ($candidateKeys as $key) {
            if (!isset($colMap[$key])) {
                continue;
            }
            $target = $colMap[$key];
            if (!is_string($target) && !is_int($target)) {
                continue;
            }
            $idx = $this->resolveColIndex($target, $colIdxByName, $cellCount);
            if ($idx !== null && array_key_exists($idx, $cells)) {
                $val = trim(BankRowNormalizer::stripBom((string) $cells[$idx]));
                if ($val !== '') {
                    return $val;
                }
            }
        }
        return '';
    }

    /**
     * @param array<string, int> $colIdxByName
     */
    private function resolveColIndex(string|int $headerNameOrIndex, array $colIdxByName, int $cellCount = 0): ?int
    {
        if (is_int($headerNameOrIndex)) {
            if ($headerNameOrIndex < 0) {
                return null;
            }
            return ($cellCount === 0 || $headerNameOrIndex < $cellCount) ? $headerNameOrIndex : null;
        }
        $trimmed = trim(BankRowNormalizer::stripBom($headerNameOrIndex));
        if ($trimmed === '') {
            return null;
        }
        if (isset($colIdxByName[$trimmed])) {
            return $colIdxByName[$trimmed];
        }
        $norm = BankRowNormalizer::normalizeHeader($trimmed);
        if (isset($colIdxByName['__norm:' . $norm])) {
            return $colIdxByName['__norm:' . $norm];
        }
        if (ctype_digit($trimmed)) {
            $numIdx = (int) $trimmed;
            if ($numIdx >= 0 && ($cellCount === 0 || $numIdx < $cellCount)) {
                return $numIdx;
            }
        }
        return null;
    }

    private function normalizeDateWithFormat(string $raw, string $dateFormat): ?string
    {
        $val = trim($raw);
        if ($val === '') {
            return null;
        }
        if (strtoupper($dateFormat) === 'MM/DD/YYYY' && preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $val, $m) === 1) {
            $mm = (int) $m[1];
            $dd = (int) $m[2];
            $yy = (int) $m[3];
            if (checkdate($mm, $dd, $yy)) {
                return sprintf('%04d-%02d-%02d', $yy, $mm, $dd);
            }
        }
        return BankRowNormalizer::normalizeDate($val);
    }

    private function normalizeNumber(string $raw, string $decimalSep, int $scale): ?string
    {
        $val = trim($raw);
        if ($val === '') {
            return null;
        }
        $val = str_replace("\u{2013}", '-', $val);
        $val = preg_replace('/\s*(?:SEK|kr|USD|EUR|NOK|DKK|GBP)\s*$/iu', '', $val) ?? $val;
        $val = trim($val);
        if ($val === '' || $val === '-') {
            return null;
        }
        if ($decimalSep === '.' && !str_contains($val, ',') && preg_match('/^[−\-+]?\d+\.\d+$/u', $val) === 1) {
            try {
                return DecimalMath::normalize($val, $scale);
            } catch (\InvalidArgumentException) {
                return null;
            }
        }
        try {
            return DecimalMath::normalize($val, $scale);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function buildValidationError(bool $badDate, bool $badDesc, bool $badAmt): string
    {
        $parts = [];
        if ($badDate) {
            $parts[] = 'ogiltigt datum';
        }
        if ($badDesc) {
            $parts[] = 'saknar beskrivning';
        }
        if ($badAmt) {
            $parts[] = 'ogiltigt belopp';
        }
        return 'Rad avvisades: ' . implode(', ', $parts);
    }

    private function buildInvestmentValidationError(bool $badDate, bool $badType, bool $badAmt): string
    {
        $parts = [];
        if ($badDate) {
            $parts[] = 'saknar giltigt transaktionsdatum';
        }
        if ($badType) {
            $parts[] = 'saknar transaktionstyp';
        }
        if ($badAmt) {
            $parts[] = 'saknar giltigt belopp';
        }
        return 'Rad avvisades: ' . ($parts !== [] ? implode(', ', $parts) : 'okänt valideringsfel');
    }

    /**
     * @param array<string, string> $profileValueMappings
     * @return array<string, array{code: string}>
     */
    private function loadTypeMappings(int $familyId, string $sourceName, array $profileValueMappings): array
    {
        $map = [];
        foreach (self::BUILTIN_TYPE_MAPPINGS as $k => $v) {
            $map[$k] = ['code' => $v['code']];
        }

        try {
            $stmt = $this->db()->prepare(
                'SELECT broker_type_raw, canonical_behavior_code, family_id
                 FROM transaction_type_mappings
                 WHERE is_active = 1
                   AND (family_id IS NULL OR family_id = :fid)
                   AND (UPPER(institution) = :inst OR UPPER(institution) = \'AVANZA\')
                 ORDER BY CASE WHEN family_id IS NULL THEN 0 ELSE 1 END ASC'
            );
            $stmt->execute([':fid' => $familyId, ':inst' => strtoupper(trim($sourceName))]);
            foreach ($stmt->fetchAll() as $r) {
                $key = mb_strtolower(trim((string) $r['broker_type_raw']), 'UTF-8');
                if ($key !== '') {
                    $map[$key] = ['code' => (string) $r['canonical_behavior_code']];
                }
            }
        } catch (\Throwable) {
            // Använd inbyggda mappningar om tabellen saknas i isolerade tester
        }

        foreach ($profileValueMappings as $rawType => $code) {
            $key = mb_strtolower(trim((string) $rawType), 'UTF-8');
            if ($key !== '') {
                $map[$key] = ['code' => strtoupper(trim((string) $code))];
            }
        }

        return $map;
    }

    /**
     * Generell mäklaroberoende heuristik för dubbelbokad nyemission / teckning:
     * Hittar datum där samma (konto, datum, ISIN) har både en betald rad (amount_sek < 0, qty > 0, ej TRADE_BUY)
     * och en 0-kronors leveransrad (amount_sek == 0, exakt samma qty > 0).
     * När `$deduplicateActive` är true sätts betalningsbenet till `COST_ADJUST_ONLY` (`SUBSCRIPTION_PAYMENT_CASH`)
     * och leveransbenet till `SECURITY_QTY_ADJUST` så aktieantalet enbart adderas en gång.
     *
     * @param list<array<string, mixed>> $parsedRows
     * @return array{count: int, samples: list<array<string, mixed>>, deduplicate_active: bool}
     */
    private function detectAndApplyPairedIssueDeduplication(array &$parsedRows, bool $deduplicateActive): array
    {
        $groups = [];
        foreach ($parsedRows as $idx => $r) {
            if (!empty($r['ignored']) || empty($r['valid'])) {
                continue;
            }
            $date = (string) ($r['transaction_date'] ?? '');
            $isin = strtoupper(trim((string) ($r['isin'] ?? '')));
            if ($date === '' || $isin === '') {
                continue;
            }
            $prim = (string) ($r['primitive_code'] ?? '');
            $isPolymorphic = !empty($r['is_polymorphic_type']);
            if (in_array($prim, ['TRADE_SELL', 'INCOME_CASH', 'EXPENSE_OR_TAX'], true)
                || ($prim === 'TRADE_BUY' && !$isPolymorphic)
            ) {
                continue;
            }
            $qty = DecimalMath::normalize((string) ($r['quantity'] ?? '0'), 6);
            $amt = DecimalMath::normalize((string) ($r['amount_sek'] ?? '0'), 2);
            if (DecimalMath::compare($qty, '0', 6) <= 0) {
                continue;
            }
            $acctGroup = (string) ($r['account_key'] ?? $r['account_bidx'] ?? $r['account_id'] ?? '0');
            $gKey = $acctGroup . '|' . $date . '|' . $isin;
            $groups[$gKey][] = ['idx' => $idx, 'qty' => $qty, 'amt' => $amt];
        }

        $count = 0;
        $samples = [];
        foreach ($groups as $gKey => $items) {
            if (count($items) < 2) {
                continue;
            }
            $paidLegs = [];
            $zeroLegs = [];
            foreach ($items as $it) {
                $amtCmp = DecimalMath::compare($it['amt'], '0.00', 2);
                if ($amtCmp < 0) {
                    $paidLegs[] = $it;
                } elseif ($amtCmp === 0) {
                    $zeroLegs[] = $it;
                }
            }
            if ($paidLegs === [] || $zeroLegs === []) {
                continue;
            }
            $usedZero = [];
            foreach ($paidLegs as $paid) {
                foreach ($zeroLegs as $zPos => $zero) {
                    if (isset($usedZero[$zPos])) {
                        continue;
                    }
                    if (DecimalMath::compare($paid['qty'], $zero['qty'], 6) !== 0) {
                        continue;
                    }
                    $usedZero[$zPos] = true;
                    $count++;
                    $pIdx = $paid['idx'];
                    $zIdx = $zero['idx'];
                    if (count($samples) < 5) {
                        $samples[] = [
                            'transaction_date' => (string) ($parsedRows[$pIdx]['transaction_date'] ?? ''),
                            'isin'             => (string) ($parsedRows[$pIdx]['isin'] ?? ''),
                            'quantity'         => $paid['qty'],
                            'paid_type'        => (string) ($parsedRows[$pIdx]['broker_type_raw'] ?? ''),
                            'delivery_type'    => (string) ($parsedRows[$zIdx]['broker_type_raw'] ?? ''),
                        ];
                    }
                    if ($deduplicateActive) {
                        $paidPrim = ImportPrimitiveRegistry::resolveRowPrimitive(
                            (string) ($parsedRows[$pIdx]['primitive_code'] ?? 'COST_ADJUST_ONLY'),
                            (string) ($parsedRows[$pIdx]['broker_type_raw'] ?? ''),
                            [
                                'quantity'   => $paid['qty'],
                                'amount_sek' => $paid['amt'],
                                'isin'       => $parsedRows[$pIdx]['isin'] ?? '',
                            ],
                            true,
                            true
                        );
                        $parsedRows[$pIdx]['primitive_code'] = $paidPrim ?? 'COST_ADJUST_ONLY';
                        $parsedRows[$pIdx]['canonical_behavior_code'] = 'SUBSCRIPTION_PAYMENT_CASH';
                        $parsedRows[$pIdx]['paired_dedup_role'] = 'COST_ONLY_LEG';

                        $parsedRows[$zIdx]['primitive_code'] = 'SECURITY_QTY_ADJUST';
                        $parsedRows[$zIdx]['canonical_behavior_code'] = 'SECURITY_QTY_ADJUST';
                        $parsedRows[$zIdx]['paired_dedup_role'] = 'DELIVERY_QTY_LEG';
                    }
                    break;
                }
            }
        }

        return [
            'count'              => $count,
            'samples'            => $samples,
            'deduplicate_active' => $deduplicateActive,
        ];
    }

    /**
     * @param list<string> $headers
     * @param list<string> $cells
     * @return array<string, string>
     */
    private function buildAssocRaw(array $headers, array $cells): array
    {
        $assoc = [];
        foreach ($cells as $idx => $val) {
            $key = isset($headers[$idx]) && trim($headers[$idx]) !== ''
                ? trim($headers[$idx])
                : ('col_' . ($idx + 1));
            $assoc[$key] = (string) $val;
        }
        return $assoc;
    }
}
