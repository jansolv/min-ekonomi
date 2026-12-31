<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Investments;

use InvalidArgumentException;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use PDO;
use RuntimeException;

/**
 * Okalens deterministiska 20-beteendens Corporate Action- & GAV-motor (Zero AI Math).
 * All matematik sker med DecimalMath (bcmath) strikt isolerad per family_id.
 */
final class CorporateActionEngine
{
    public const DUST_THRESHOLD = '0.000001';

    /**
     * Delad intradagssortering så att CorporateActionEngine och SnapshotBackfillService
     * alltid spelar upp transaktioner i exakt samma ordning (t.ex. BUY/SECURITY_QTY_ADJUST före SELL).
     */
    public const CHRONOLOGICAL_ORDER_SQL = "ORDER BY transaction_date ASC,
                      CASE
                          WHEN canonical_behavior_code IN ('SUBSCRIPTION_PAYMENT_CASH', 'COST_ADJUST_ONLY') THEN 0
                          WHEN canonical_behavior_code NOT IN ('SELL', 'REDEMPTION', 'REDEMPTION_EXPIRATION', 'SECURITY_QTY_ADJUST') AND (quantity + 0) > 0 THEN 1
                          WHEN canonical_behavior_code = 'SECURITY_QTY_ADJUST' AND (quantity + 0) < 0 THEN 2
                          WHEN canonical_behavior_code = 'SECURITY_QTY_ADJUST' AND (quantity + 0) > 0 THEN 3
                          WHEN (quantity + 0) = 0 THEN 4
                          ELSE 5
                      END ASC,
                      intra_day_seq ASC,
                      id ASC";

    /**
     * Kassaflödesjusterat dagligt kedjelänkat TWR-steg (funding-gap-skyddat, 100 % DecimalMath/bcmath):
     *   V_eff(d)       = market_value(d) + max(0, cash(d))
     *   funding_gap(d) = max(0, -cash(d))
     *   CF_eff(d)      = explicitCf + (gapToday - gapPrev)
     *   denom          = V_eff(prev) + max(0, CF_eff)
     *   r              = (V_eff(today) - V_eff(prev) - CF_eff) / denom
     *   TWR(today)     = max(0.000001, prevTwr * (1 + r))
     */
    public static function computeChainedTwrStep(
        string $prevTwr,
        string $mvPrev,
        string $cashPrev,
        string $mvToday,
        string $cashToday,
        string $explicitCf
    ): string {
        $safePrevTwr = DecimalMath::normalize($prevTwr, 6);
        if (DecimalMath::compare($safePrevTwr, '0', 6) <= 0) {
            $safePrevTwr = '100.000000';
        }

        $posCashPrev = DecimalMath::compare($cashPrev, '0', 2) > 0 ? $cashPrev : '0.00';
        $gapPrev = DecimalMath::compare($cashPrev, '0', 2) < 0 ? DecimalMath::abs($cashPrev, 2) : '0.00';
        $vPrev = DecimalMath::add($mvPrev, $posCashPrev, 2);

        $posCashToday = DecimalMath::compare($cashToday, '0', 2) > 0 ? $cashToday : '0.00';
        $gapToday = DecimalMath::compare($cashToday, '0', 2) < 0 ? DecimalMath::abs($cashToday, 2) : '0.00';
        $vToday = DecimalMath::add($mvToday, $posCashToday, 2);

        $deltaGap = DecimalMath::sub($gapToday, $gapPrev, 2);
        $cfEff = DecimalMath::add($explicitCf, $deltaGap, 2);
        if (DecimalMath::compare($vPrev, '0', 2) <= 0 && DecimalMath::compare($cfEff, '0', 2) <= 0) {
            return $safePrevTwr;
        }
        $posCf = DecimalMath::compare($cfEff, '0', 2) > 0 ? $cfEff : '0.00';
        $denom = DecimalMath::add($vPrev, $posCf, 2);

        if (DecimalMath::compare($denom, '0', 2) <= 0) {
            return $safePrevTwr;
        }

        $gain = DecimalMath::sub(DecimalMath::sub($vToday, $vPrev, 2), $cfEff, 2);
        $dailyReturn = DecimalMath::div($gain, $denom, 8);
        $factor = DecimalMath::add('1.00000000', $dailyReturn, 8);
        $nextTwr = DecimalMath::mul($safePrevTwr, $factor, 6);
        if (DecimalMath::compare($nextTwr, '0.000001', 6) < 0) {
            $nextTwr = '0.000001';
        }

        return $nextTwr;
    }

    /** @var \WeakMap<PDO, array<string, array<string, bool>>>|null */
    private static ?\WeakMap $schemaColumnCache = null;

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Portabel kontroll (SQLite & MySQL/MariaDB) om en kolumn existerar i angiven tabell.
     * Cachas säkert per PDO-instans via WeakMap så äldre Fas 1-testdatabaser fungerar utan ändring.
     */
    public static function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        if (self::$schemaColumnCache === null) {
            self::$schemaColumnCache = new \WeakMap();
        }
        $tableKey = strtolower(trim($table));
        $colKey = strtolower(trim($column));

        $perPdo = self::$schemaColumnCache->offsetExists($pdo) ? self::$schemaColumnCache[$pdo] : [];
        if (!isset($perPdo[$tableKey])) {
            $cols = [];
            try {
                $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $stmt = $pdo->query("PRAGMA table_info(`{$tableKey}`)");
                    if ($stmt !== false) {
                        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                            $name = strtolower((string) ($r['name'] ?? ''));
                            if ($name !== '') {
                                $cols[$name] = true;
                            }
                        }
                    }
                } else {
                    $stmt = $pdo->query("SHOW COLUMNS FROM `{$tableKey}`");
                    if ($stmt !== false) {
                        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                            $name = strtolower((string) ($r['Field'] ?? ''));
                            if ($name !== '') {
                                $cols[$name] = true;
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                $cols = [];
            }
            $perPdo[$tableKey] = $cols;
            self::$schemaColumnCache[$pdo] = $perPdo;
        }

        return isset($perPdo[$tableKey][$colKey]);
    }

    public static function hasTable(PDO $pdo, string $table): bool
    {
        $tableKey = strtolower(trim($table));
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND LOWER(name) = :t LIMIT 1");
                $stmt->execute([':t' => $tableKey]);
                return $stmt->fetchColumn() !== false;
            }
            $stmt = $pdo->prepare(
                'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = :t LIMIT 1'
            );
            $stmt->execute([':t' => $tableKey]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function isCorporateActionSubIsin(?string $isin): bool
    {
        if ($isin === null || trim($isin) === '') {
            return false;
        }
        $clean = strtoupper(trim($isin));
        return str_starts_with($clean, 'XX') || str_starts_with($clean, 'ZZ');
    }

    /**
     * Avgör om en transaktion utan kassaben är en extern värdepappersflytt (insättning/uttag/pensionsflytt)
     * vars marknadsvärde ska justeras i TWR-kassaflödet CF_t.
     * Exkluderar interna bolagshändelser (byte, split, omvandling, inlösen, emission).
     */
    public static function isExternalSecurityTransferEvent(string $code, string $rawTypeLower, string $absAmt): bool
    {
        $upper = strtoupper(trim($code));
        // SECURITY_TRANSFER* ändrar aldrig cash_balance_sek — räkna alltid som flytt även om informativt belopp finns
        if (in_array($upper, ['SECURITY_TRANSFER', 'SECURITY_TRANSFER_IN', 'SECURITY_TRANSFER_OUT'], true)) {
            return true;
        }
        if (DecimalMath::compare($absAmt, '0', 2) !== 0) {
            return false;
        }
        if ($upper !== 'SECURITY_QTY_ADJUST') {
            return false;
        }
        if (preg_match('/(byte|split|omvandl|inl[oö]sen|emission|teckn|fusion|avknopp|sakutdeln|utdeln)/iu', $rawTypeLower) === 1) {
            return false;
        }
        return preg_match('/(v[aä]rdepappersins[aä]ttn|v[aä]rdepappersuttag|aktieins[aä]ttn|aktieuttag|fondins[aä]ttn|fonduttag|utskiftning|flytt\s+fr[aå]n\s+annat\s+pensionsbolag|flytt|[oö]verf[oö]r|inbokning|utbokning|transfer)/iu', $rawTypeLower) === 1;
    }

    public static function isCorporateActionSubName(?string $name): bool
    {
        if ($name === null || trim($name) === '') {
            return false;
        }
        return (bool) preg_match('/\b(BTU|BTA|TR|UR|IL|IA|TO\s*\d+[A-Z]?|TECKNINGSRÄTT|TECKNINGSOPTION|UNITRÄTT|INTERIM|DELRÄTT|FRAKTIONER)\b/iu', $name);
    }

    public static function isWarrantToName(?string $name): bool
    {
        if ($name === null || trim($name) === '') {
            return false;
        }
        return (bool) preg_match('/\bTO\s*\d+[A-Z]?\b/iu', $name);
    }

    /**
     * Deterministisk riktningsdetektion för certifikat (Bull/Tracker = LONG, Bear = INVERSE).
     */
    public static function detectCertificateDirection(?string $name): string
    {
        if ($name === null || trim($name) === '') {
            return 'LONG';
        }
        return preg_match('/\bBEAR\b/iu', $name) === 1 ? 'INVERSE' : 'LONG';
    }

    public static function isCertificateName(?string $name): bool
    {
        if ($name === null || trim($name) === '') {
            return false;
        }
        return (bool) preg_match('/\b(TRACKER|CERTIFIKAT|CERTIFICATE)\b|\b(BULL|BEAR)\s+[A-Z0-9]/iu', $name);
    }

    public static function isEtfName(?string $name): bool
    {
        if ($name === null || trim($name) === '') {
            return false;
        }
        return (bool) preg_match('/\b(XACT|ETF|ISHARES|VANGUARD|UCITS)\b/iu', $name);
    }

    public static function isFundName(?string $name): bool
    {
        if ($name === null || trim($name) === '') {
            return false;
        }
        return (bool) preg_match('/\b(FOND|FUND|SPILTAN|AVANZA ZERO)\b/iu', $name);
    }

    public static function extractBaseCompanyName(?string $name): string
    {
        if ($name === null || trim($name) === '') {
            return '';
        }
        $clean = trim($name);
        $clean = preg_replace('/^OMVANDLING\s+/iu', '', $clean) ?? $clean;
        $clean = preg_replace('/\b(BTU|BTA|TR|UR|IL|IA|TO\s*\d+[A-Z]?|TECKNINGSRÄTT|TECKNINGSOPTION|UNITRÄTT|INTERIM|DELRÄTT|FRAKTIONER|PREF|A|B|C|D)\b.*$/iu', '', $clean) ?? $clean;
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? trim($clean);
        return $clean;
    }

    /**
     * Länkar ett historiskt värdepapper (t.ex. före ISIN-byte/split) till dess aktiva moderpost
     * och räknar om hela familjens innehav och GAV.
     */
    public function linkParentAsset(int $familyId, int $childAssetId, int $parentAssetId): void
    {
        if ($childAssetId <= 0 || $parentAssetId <= 0 || $childAssetId === $parentAssetId) {
            throw new InvalidArgumentException('Ogiltiga tillgångs-ID:n för Parent_Asset_ID-länkning.');
        }

        $check = $this->pdo->prepare(
            'SELECT id, parent_asset_id FROM family_assets WHERE family_id = :fid AND id IN (:cid, :pid)'
        );
        $check->execute([':fid' => $familyId, ':cid' => $childAssetId, ':pid' => $parentAssetId]);
        $found = $check->fetchAll();
        if (count($found) !== 2) {
            throw new RuntimeException('Båda värdepapperen måste tillhöra den aktiva familjen.');
        }

        // Förhindra cykler i parent_asset_id-kedjan
        $parentMap = [];
        $allStmt = $this->pdo->prepare('SELECT id, parent_asset_id FROM family_assets WHERE family_id = :fid');
        $allStmt->execute([':fid' => $familyId]);
        foreach ($allStmt->fetchAll() as $r) {
            $parentMap[(int) $r['id']] = $r['parent_asset_id'] !== null ? (int) $r['parent_asset_id'] : null;
        }
        $cursor = $parentAssetId;
        $visited = [$childAssetId => true];
        while ($cursor !== null) {
            if (isset($visited[$cursor])) {
                throw new InvalidArgumentException('Cirkulär Parent_Asset_ID-länkning är inte tillåten.');
            }
            $visited[$cursor] = true;
            $cursor = $parentMap[$cursor] ?? null;
        }

        $hasStatusCol = self::hasColumn($this->pdo, 'family_assets', 'status');
        if ($hasStatusCol) {
            $this->pdo->prepare(
                "UPDATE family_assets SET parent_asset_id = :pid, is_active = 0, status = 'EXITED' WHERE id = :cid AND family_id = :fid"
            )->execute([
                ':pid' => $parentAssetId,
                ':cid' => $childAssetId,
                ':fid' => $familyId,
            ]);
        } else {
            $this->pdo->prepare(
                'UPDATE family_assets SET parent_asset_id = :pid, is_active = 0 WHERE id = :cid AND family_id = :fid'
            )->execute([
                ':pid' => $parentAssetId,
                ':cid' => $childAssetId,
                ':fid' => $familyId,
            ]);
        }

        $this->recalculateForFamily($familyId, true);
    }

    /**
     * Räknar om antal, anskaffningsvärde, GAV (SEK), realiserat resultat, utdelningar,
     * kontantsaldo och tillgångsstatus (ACTIVE/EXITED via is_active) för hela familjen.
     *
     * @return array{
     *   positions_by_account_asset: array<string, array<string, mixed>>,
     *   positions_by_root_asset: array<int, array<string, mixed>>,
     *   account_summaries: array<int, array<string, mixed>>,
     *   account_cash_timeline: array<int, array<string, string>>,
     *   account_ext_cf_timeline: array<int, array<string, string>>,
     *   account_int_cf_timeline: array<int, array<string, string>>,
     *   account_sec_transfer_events: array<int, array<string, list<array<string, mixed>>>>,
     *   account_yearly_value_creation: array<int, array<string, array<string, string>>>,
     *   tx_running_state: array<int, array<string, string>>,
     *   auto_linked_pairs: int
     * }
     */
    public function recalculateForFamily(int $familyId, bool $writeSnapshots = true, ?string $snapshotDate = null): array
    {
        $syncDate = ($snapshotDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($snapshotDate)) === 1)
            ? trim($snapshotDate)
            : date('Y-m-d');
        $filterByDate = ($snapshotDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($snapshotDate)) === 1);

        $assets = $this->loadFamilyAssets($familyId);
        $autoLinkedPairs = $this->autoLinkSplitIsinPairs($familyId, $assets);
        if ($autoLinkedPairs > 0) {
            $assets = $this->loadFamilyAssets($familyId);
        }

        $rootMap = [];
        foreach ($assets as $aid => $asset) {
            $rootMap[$aid] = $this->resolveRootAssetId($aid, $assets);
        }

        // Ladda investerings- och pensionskonton i familjen (kontantsaldo beräknas deterministiskt från 0.00 utifrån transaktioner — aldrig från opening_balance_sek)
        $accStmt = $this->pdo->prepare(
            "SELECT id, account_category FROM accounts WHERE family_id = :fid AND account_category IN ('INVESTMENT', 'PENSION')"
        );
        $accStmt->execute([':fid' => $familyId]);
        $accountSummaries = [];
        $accountCategories = [];
        foreach ($accStmt->fetchAll() as $acc) {
            $aid = (int) $acc['id'];
            $accountCategories[$aid] = strtoupper((string) ($acc['account_category'] ?? 'INVESTMENT'));
            $accountSummaries[$aid] = [
                'account_id'       => $aid,
                'tx_count'         => 0,
                'cash_balance_sek' => '0.00',
                'net_deposits_sek' => '0.00',
                'deposited_sek'    => '0.00',
                'withdrawn_sek'    => '0.00',
                'transferred_sek'  => '0.00',
                'realized_pnl_sek' => '0.00',
                'dividends_sek'    => '0.00',
                'fees_sek'         => '0.00',
                'taxes_sek'        => '0.00',
                'tax_fees_sek'     => '0.00',
                'interest_sek'     => '0.00',
                'other_sek'        => '0.00',
            ];
        }

        $transactions = $this->loadChronologicalTransactions($familyId);

        /** @var array<string, array<string, string|int>> $accAssetState */
        $accAssetState = [];
        /** @var array<int, array<string, string>> $txRunningState */
        $txRunningState = [];
        // Isolerade buckets för CORPORATE_ACTION_SUB (UR/TR/BTU/BTA/TO) per konto+root
        /** @var array<string, array<int, string>> $subQtyByKey */
        $subQtyByKey = [];
        /** @var array<string, array<int, string>> $subCostByKey */
        $subCostByKey = [];
        /** @var array<string, string> $exercisedSubCostPool */
        $exercisedSubCostPool = [];
        // Pool för anskaffningsvärde (SEK) vid ISIN-byte samma dag/konto (negativ -> positiv SECURITY_QTY_ADJUST)
        /** @var array<string, list<array{from_root_id: int, cost_sek: string}>> $pendingSwapCostByAccDate */
        $pendingSwapCostByAccDate = [];
        /** @var array<int, array<string, string>> $cashTimeline */
        $cashTimeline = [];
        /** @var array<int, array<string, string>> $extCfTimeline */
        $extCfTimeline = [];
        /** @var array<int, array<string, string>> $intCfTimeline */
        $intCfTimeline = [];
        /** @var array<int, array<string, list<array<string, mixed>>>> $secTransferEvents */
        $secTransferEvents = [];
        /** @var array<int, array<string, array<string, string>>> $yearlyVcByAccount */
        $yearlyVcByAccount = [];

        $adjustSubQty = static function (array &$bucket, string $k, int $aid, string $delta) : void {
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
                $st['avg_cost_sek'] = DecimalMath::compare((string) $st['quantity'], self::DUST_THRESHOLD, 6) > 0
                    ? DecimalMath::div((string) $st['cost_basis_sek'], (string) $st['quantity'], 6)
                    : '0.000000';
            }
        };

        foreach ($transactions as $tx) {
            if ($filterByDate && (string) ($tx['transaction_date'] ?? '') > $syncDate) {
                continue;
            }
            $txId = (int) $tx['id'];
            $accountId = (int) $tx['account_id'];
            $rawAssetId = $tx['family_asset_id'] !== null ? (int) $tx['family_asset_id'] : null;
            $rootAssetId = ($rawAssetId !== null && isset($rootMap[$rawAssetId])) ? $rootMap[$rawAssetId] : $rawAssetId;
            $code = strtoupper(trim((string) $tx['canonical_behavior_code']));
            $rawTypeLower = mb_strtolower(trim((string) ($tx['broker_type_raw'] ?? '')), 'UTF-8');

            // Normalisera även "Teckning likvid" -> SUBSCRIPTION_PAYMENT_CASH så den ALDRIG ökar antal
            if ($code === 'SUBSCRIPTION' && str_contains($rawTypeLower, 'teckning likvid')) {
                $code = 'SUBSCRIPTION_PAYMENT_CASH';
            }

            $qty = DecimalMath::normalize((string) ($tx['quantity'] ?? '0'), 6);
            $amtSek = DecimalMath::normalize((string) ($tx['amount_sek'] ?? '0'), 2);
            $feeSek = DecimalMath::normalize((string) ($tx['fee_sek'] ?? '0'), 2);
            $taxSek = DecimalMath::normalize((string) ($tx['tax_sek'] ?? '0'), 2);
            $priceNative = $tx['price_native'] !== null ? DecimalMath::normalize((string) $tx['price_native'], 6) : '0.000000';
            $fxRate = DecimalMath::normalize((string) ($tx['fx_rate'] ?? '1.000000'), 6);

            $rawAssetMeta = ($rawAssetId !== null && isset($assets[$rawAssetId])) ? $assets[$rawAssetId] : null;
            $rawAssetType = strtoupper((string) ($rawAssetMeta['asset_type'] ?? ''));
            $rawAssetName = (string) ($rawAssetMeta['name'] ?? '');
            $rawAssetIsin = (string) ($rawAssetMeta['isin'] ?? '');
            $isChildAsset = ($rawAssetId !== null && $rootAssetId !== null && $rawAssetId !== $rootAssetId);
            $isSubAsset = ($rawAssetType === 'CORPORATE_ACTION_SUB')
                || ($isChildAsset && (
                    self::isCorporateActionSubName($rawAssetName)
                    || self::isCorporateActionSubName((string) ($tx['broker_type_raw'] ?? ''))
                    || self::isCorporateActionSubIsin($rawAssetIsin)
                ));
            $isWarrantTo = self::isWarrantToName($rawAssetName);

            if (!isset($accountSummaries[$accountId])) {
                $accountSummaries[$accountId] = [
                    'account_id'       => $accountId,
                    'tx_count'         => 0,
                    'cash_balance_sek' => '0.00',
                    'net_deposits_sek' => '0.00',
                    'deposited_sek'    => '0.00',
                    'withdrawn_sek'    => '0.00',
                    'transferred_sek'  => '0.00',
                    'realized_pnl_sek' => '0.00',
                    'dividends_sek'    => '0.00',
                    'fees_sek'         => '0.00',
                    'taxes_sek'        => '0.00',
                    'tax_fees_sek'     => '0.00',
                    'interest_sek'     => '0.00',
                    'other_sek'        => '0.00',
                ];
            }
            $accountSummaries[$accountId]['tx_count']++;

            $absQty = DecimalMath::abs($qty, 6);
            $absAmt = DecimalMath::abs($amtSek, 2);
            $absFee = DecimalMath::abs($feeSek, 2);
            $absTax = DecimalMath::abs($taxSek, 2);
            $txRealized = '0.00';

            if ($rootAssetId !== null) {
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
                $isRealTrade = in_array($code, ['BUY', 'TRADE_BUY', 'SELL', 'TRADE_SELL'], true);
                if ($isRealTrade && !$isSubAsset) {
                    $unitSekFromTrade = '0.000000';
                    if (DecimalMath::compare($absQty, self::DUST_THRESHOLD, 6) > 0 && DecimalMath::compare($absAmt, '0', 2) > 0) {
                        $unitSekFromTrade = DecimalMath::div($absAmt, $absQty, 6);
                        $accAssetState[$key]['last_tx_price_sek'] = $unitSekFromTrade;
                    }
                    if (DecimalMath::compare($priceNative, '0', 6) > 0) {
                        $accAssetState[$key]['last_tx_price_native'] = $priceNative;
                    }
                    $txCcyUp = strtoupper(trim((string) ($tx['currency'] ?? ($rawAssetMeta['currency'] ?? 'SEK'))));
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
                    if (DecimalMath::compare($effectiveFx, '0', 6) > 0 && ($txCcyUp === 'SEK' || DecimalMath::compare($effectiveFx, '1.000000', 6) !== 0)) {
                        $accAssetState[$key]['last_tx_fx_rate'] = $effectiveFx;
                    }
                }
            } else {
                $key = null;
            }

            $prevQtyForEv = ($key !== null && isset($accAssetState[$key])) ? (string) $accAssetState[$key]['quantity'] : '0.000000';
            $prevCostForEv = ($key !== null && isset($accAssetState[$key])) ? (string) $accAssetState[$key]['cost_basis_sek'] : '0.000000';

            $prevReal = (string) $accountSummaries[$accountId]['realized_pnl_sek'];
            $prevDiv = (string) $accountSummaries[$accountId]['dividends_sek'];
            $prevInt = (string) $accountSummaries[$accountId]['interest_sek'];
            $prevOther = (string) $accountSummaries[$accountId]['other_sek'];
            $prevTax = (string) $accountSummaries[$accountId]['tax_fees_sek'];

            switch ($code) {
                case 'IGNORE_INFO_ROW':
                    break;

                case 'SUBSCRIPTION_PAYMENT_CASH':
                case 'COST_ADJUST_ONLY':
                    // Teckning likvid (-Amount_SEK): ökar ALDRIG volym, även om Avanza fyller Antal (t.ex. 200 BTU)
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
                            $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($curQty, self::DUST_THRESHOLD, 6) > 0
                                ? DecimalMath::div($newCost, $curQty, 6)
                                : '0.000000';
                        }
                        $accAssetState[$key]['fees_sek'] = DecimalMath::add((string) $accAssetState[$key]['fees_sek'], $absFee, 2);
                    }
                    $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                    $accountSummaries[$accountId]['fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['fees_sek'], $absFee, 2);
                    break;

                case 'RIGHTS_ALLOTMENT':
                    // Tilldelning nyemission (0 SEK) på sub-instrument påverkar aldrig moderbolagets antal eller GAV
                    if ($key !== null && $isSubAsset && $rawAssetId !== null && DecimalMath::compare($qty, '0', 6) > 0) {
                        $adjustSubQty($subQtyByKey, $key, $rawAssetId, $absQty);
                    }
                    break;

                case 'STOCK_DIVIDEND_IN_KIND':
                    if ($key !== null && !$isSubAsset && DecimalMath::compare($absQty, '0', 6) > 0) {
                        $newQty = DecimalMath::add((string) $accAssetState[$key]['quantity'], $absQty, 6);
                        $accAssetState[$key]['quantity'] = $newQty;
                        $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) > 0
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
                    // Isolera dotterinstrument (UR/TR/BTU/BTA/TO) i egen bucket tills konvertering/inlösen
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
                            // -Qty på sub-instrument (t.ex. inlösen/omvandling BTU -> moderaktie): flytta kostnad till pool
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

                    // Fria avknoppade TO-optioner (0 SEK) får inte späda ut moderbolagets antal
                    if ($isWarrantTo && $isChildAsset) {
                        break;
                    }

                    if ($key !== null && DecimalMath::compare($absQty, '0', 6) > 0) {
                        $costAdd = DecimalMath::compare($absAmt, '0', 2) > 0
                            ? $absAmt
                            : (in_array($code, ['BUY', 'TRADE_BUY'], true)
                                ? DecimalMath::add(
                                    DecimalMath::mul(DecimalMath::mul($absQty, $priceNative, 6), $fxRate, 6),
                                    $absFee,
                                    6
                                )
                                : '0.000000');

                        if (DecimalMath::compare($qty, '0', 6) >= 0) {
                            $newQty = DecimalMath::add((string) $accAssetState[$key]['quantity'], $absQty, 6);
                            $newCost = DecimalMath::add((string) $accAssetState[$key]['cost_basis_sek'], $costAdd, 6);
                            $accAssetState[$key]['quantity'] = $newQty;
                            $accAssetState[$key]['cost_basis_sek'] = $newCost;
                            $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) > 0
                                ? DecimalMath::div($newCost, $newQty, 6)
                                : '0.000000';

                            // Om aktier levereras från emission/konvertering, töm ev. ackumulerad sub-kostnad till moderaktien
                            if (in_array($code, ['SUBSCRIPTION', 'SUBSCRIPTION_DELIVERY_IN', 'RIGHTS_ISSUE', 'RIGHTS_EXERCISE_OUT', 'SECURITY_CONVERSION', 'SECURITY_TRANSFER', 'SECURITY_TRANSFER_IN'], true)) {
                                $flushSubCostToMother($accAssetState[$key], $key);
                            }
                        } else {
                            // Utgående flytt av värdepapper minskar antal proportionellt (dust-skyddad)
                            $curQty = (string) $accAssetState[$key]['quantity'];
                            if (DecimalMath::compare($curQty, self::DUST_THRESHOLD, 6) > 0) {
                                $ratio = DecimalMath::div(
                                    DecimalMath::compare($absQty, $curQty, 6) > 0 ? $curQty : $absQty,
                                    $curQty,
                                    6
                                );
                                $costRemoved = DecimalMath::mul((string) $accAssetState[$key]['cost_basis_sek'], $ratio, 6);
                                $newQty = DecimalMath::sub($curQty, $absQty, 6);
                                if (DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) <= 0) {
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
                            $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) > 0
                                ? DecimalMath::div($newCost, $newQty, 6)
                                : '0.000000';
                        }
                        $accAssetState[$key]['fees_sek'] = DecimalMath::add((string) $accAssetState[$key]['fees_sek'], $absFee, 2);
                    } elseif ($key !== null && in_array($code, ['SUBSCRIPTION', 'RIGHTS_ISSUE'], true) && DecimalMath::compare($absAmt, '0', 2) > 0) {
                        // Kontant betalningsben för teckning ökar anskaffningsvärdet utan att ändra antal
                        $newCost = DecimalMath::add((string) $accAssetState[$key]['cost_basis_sek'], $absAmt, 6);
                        $curQty = (string) $accAssetState[$key]['quantity'];
                        $accAssetState[$key]['cost_basis_sek'] = $newCost;
                        $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($curQty, self::DUST_THRESHOLD, 6) > 0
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
                            $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) > 0
                                ? DecimalMath::div($newCost, $newQty, 6)
                                : '0.000000';
                        } else {
                            if (DecimalMath::compare($curQty, self::DUST_THRESHOLD, 6) > 0) {
                                $soldQty = DecimalMath::compare($absQty, $curQty, 6) > 0 ? $curQty : $absQty;
                                $avgCost = (string) $accAssetState[$key]['avg_cost_sek'];
                                $costRemoved = DecimalMath::compare($soldQty, $curQty, 6) === 0
                                    ? $curCost
                                    : DecimalMath::mul($avgCost, $soldQty, 6);
                                if (DecimalMath::compare($costRemoved, $curCost, 6) > 0) {
                                    $costRemoved = $curCost;
                                }

                                $proceeds = $absAmt;
                                $txRealized = DecimalMath::sub($proceeds, $costRemoved, 2);

                                $newQty = DecimalMath::sub($curQty, $soldQty, 6);
                                $newCost = DecimalMath::sub($curCost, $costRemoved, 6);
                                if (DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) <= 0) {
                                    $newQty = '0.000000';
                                    $newCost = '0.000000';
                                }

                                $accAssetState[$key]['quantity'] = $newQty;
                                $accAssetState[$key]['cost_basis_sek'] = $newCost;
                                $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) > 0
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
                    // Generell värdepappershändelse (Byte, Split, Inlösen, Sakutdelning, Inbokning, Nyemission-leverans).
                    // Hanterar negativt antal säkert (aldrig division med 0 eller negativt GAV) och överför
                    // anskaffningsvärde i SEK vid ISIN-byte samma (konto, datum).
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
                            // Utgående ben (Byte ut, Inlösen/förfall, OMVANDLING UTTAG)
                            $costRemoved = '0.000000';
                            if (DecimalMath::compare($curQty, self::DUST_THRESHOLD, 6) > 0) {
                                $removedQty = DecimalMath::compare($absQty, $curQty, 6) > 0 ? $curQty : $absQty;
                                $costRemoved = DecimalMath::compare($removedQty, $curQty, 6) === 0
                                    ? $curCost
                                    : DecimalMath::mul($curCost, DecimalMath::div($removedQty, $curQty, 6), 6);
                                if (DecimalMath::compare($costRemoved, $curCost, 6) > 0) {
                                    $costRemoved = $curCost;
                                }
                                $newQty = DecimalMath::sub($curQty, $removedQty, 6);
                                $newCost = DecimalMath::sub($curCost, $costRemoved, 6);
                                if (DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) <= 0) {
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
                            $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) > 0
                                ? DecimalMath::div($newCost, $newQty, 6)
                                : '0.000000';

                            // Om kontantbeloppet är 0, parkera borttaget anskaffningsvärde i dagens bytespool
                            if (DecimalMath::compare($absAmt, '0', 2) === 0 && DecimalMath::compare($costRemoved, '0', 6) > 0 && $rootAssetId !== null) {
                                $pendingSwapCostByAccDate[$swapPoolKey][] = [
                                    'from_root_id'      => $rootAssetId,
                                    'cost_sek'          => $costRemoved,
                                    'last_tx_price_sek' => (string) ($accAssetState[$key]['last_tx_price_sek'] ?? '0.000000'),
                                    'last_tx_fx_rate'   => (string) ($accAssetState[$key]['last_tx_fx_rate'] ?? '1.000000'),
                                ];
                            }
                        } else {
                            // Inkommande ben (Byte in, Nyemission-leverans, Teckning inlägg, OMVANDLING INLÄGG, Inbokning)
                            $newQty = DecimalMath::add($curQty, $absQty, 6);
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

                            $newCost = DecimalMath::add($curCost, $costAdd, 6);
                            $accAssetState[$key]['quantity'] = $newQty;
                            $accAssetState[$key]['cost_basis_sek'] = $newCost;
                            $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) > 0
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
                            if (DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) <= 0) {
                                $newQty = '0.000000';
                            }
                        }

                        $curCost = (string) $accAssetState[$key]['cost_basis_sek'];
                        if (DecimalMath::compare($amtSek, '0', 2) > 0) {
                            $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                        }

                        $accAssetState[$key]['quantity'] = $newQty;
                        $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) > 0
                            ? DecimalMath::div($curCost, $newQty, 6)
                            : '0.000000';
                    }
                    break;

                case 'DIVIDEND':
                case 'INCOME_CASH':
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
                    $taxFeeCashDelta = DecimalMath::compare($amtSek, '0', 2) !== 0
                        ? $amtSek
                        : ($isTaxRefund ? $taxVal : DecimalMath::negate($taxVal, 2));
                    $accountSummaries[$accountId]['tax_fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['tax_fees_sek'], $taxFeeCashDelta, 2);
                    $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                    break;

                case 'REDEMPTION_CASH':
                    if ($key !== null) {
                        $accAssetState[$key]['realized_pnl_sek'] = DecimalMath::add((string) $accAssetState[$key]['realized_pnl_sek'], $amtSek, 2);
                    }
                    $txRealized = $amtSek;
                    $accountSummaries[$accountId]['realized_pnl_sek'] = DecimalMath::add($accountSummaries[$accountId]['realized_pnl_sek'], $amtSek, 2);
                    $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                    break;

                case 'CASH_DEPOSIT':
                case 'CASH_WITHDRAWAL':
                    if (DecimalMath::compare($amtSek, '0', 2) >= 0) {
                        $accountSummaries[$accountId]['deposited_sek'] = DecimalMath::add($accountSummaries[$accountId]['deposited_sek'], $amtSek, 2);
                    } else {
                        $accountSummaries[$accountId]['withdrawn_sek'] = DecimalMath::add($accountSummaries[$accountId]['withdrawn_sek'], $amtSek, 2);
                    }
                    $accountSummaries[$accountId]['net_deposits_sek'] = DecimalMath::add($accountSummaries[$accountId]['net_deposits_sek'], $amtSek, 2);
                    $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                    break;

                case 'INTERNAL_TRANSFER':
                    $accountSummaries[$accountId]['transferred_sek'] = DecimalMath::add($accountSummaries[$accountId]['transferred_sek'], $amtSek, 2);
                    $accountSummaries[$accountId]['net_deposits_sek'] = DecimalMath::add($accountSummaries[$accountId]['net_deposits_sek'], $amtSek, 2);
                    $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                    if ($key !== null && DecimalMath::compare($absQty, '0', 6) > 0) {
                        $curQty = (string) $accAssetState[$key]['quantity'];
                        if (DecimalMath::compare($qty, '0', 6) > 0) {
                            $newQty = DecimalMath::add($curQty, $absQty, 6);
                        } else {
                            $newQty = DecimalMath::sub($curQty, $absQty, 6);
                            if (DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) <= 0) {
                                $newQty = '0.000000';
                            }
                        }
                        $accAssetState[$key]['quantity'] = $newQty;
                        $accAssetState[$key]['avg_cost_sek'] = DecimalMath::compare($newQty, self::DUST_THRESHOLD, 6) > 0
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
                    $accountSummaries[$accountId]['interest_sek'] = DecimalMath::add($accountSummaries[$accountId]['interest_sek'], $amtSek, 2);
                    $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                    if (DecimalMath::compare($absFee, '0', 2) > 0) {
                        $accountSummaries[$accountId]['fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['fees_sek'], $absFee, 2);
                    }
                    break;

                case 'OTHER_FEE_OR_ADJUSTMENT':
                default:
                    $accountSummaries[$accountId]['other_sek'] = DecimalMath::add($accountSummaries[$accountId]['other_sek'], $amtSek, 2);
                    $accountSummaries[$accountId]['cash_balance_sek'] = DecimalMath::add($accountSummaries[$accountId]['cash_balance_sek'], $amtSek, 2);
                    if (DecimalMath::compare($absFee, '0', 2) > 0) {
                        $accountSummaries[$accountId]['fees_sek'] = DecimalMath::add($accountSummaries[$accountId]['fees_sek'], $absFee, 2);
                    }
                    break;
            }

            $txDateForCash = (string) ($tx['transaction_date'] ?? '');
            if ($txDateForCash !== '') {
                $txYr = substr($txDateForCash, 0, 4);
                if (preg_match('/^\d{4}$/', $txYr) === 1) {
                    $dReal = DecimalMath::sub((string) $accountSummaries[$accountId]['realized_pnl_sek'], $prevReal, 2);
                    $dDiv = DecimalMath::sub((string) $accountSummaries[$accountId]['dividends_sek'], $prevDiv, 2);
                    $dInt = DecimalMath::sub((string) $accountSummaries[$accountId]['interest_sek'], $prevInt, 2);
                    $dOther = DecimalMath::sub((string) $accountSummaries[$accountId]['other_sek'], $prevOther, 2);
                    $dIntOther = DecimalMath::add($dInt, $dOther, 2);
                    $dTax = DecimalMath::sub((string) $accountSummaries[$accountId]['tax_fees_sek'], $prevTax, 2);

                    if (
                        DecimalMath::compare($dReal, '0', 2) !== 0
                        || DecimalMath::compare($dDiv, '0', 2) !== 0
                        || DecimalMath::compare($dIntOther, '0', 2) !== 0
                        || DecimalMath::compare($dTax, '0', 2) !== 0
                    ) {
                        if (!isset($yearlyVcByAccount[$accountId][$txYr])) {
                            $yearlyVcByAccount[$accountId][$txYr] = [
                                'realized'       => '0.00',
                                'dividends'      => '0.00',
                                'interest_other' => '0.00',
                                'tax_costs'      => '0.00',
                            ];
                        }
                        $yearlyVcByAccount[$accountId][$txYr]['realized'] = DecimalMath::add($yearlyVcByAccount[$accountId][$txYr]['realized'], $dReal, 2);
                        $yearlyVcByAccount[$accountId][$txYr]['dividends'] = DecimalMath::add($yearlyVcByAccount[$accountId][$txYr]['dividends'], $dDiv, 2);
                        $yearlyVcByAccount[$accountId][$txYr]['interest_other'] = DecimalMath::add($yearlyVcByAccount[$accountId][$txYr]['interest_other'], $dIntOther, 2);
                        $yearlyVcByAccount[$accountId][$txYr]['tax_costs'] = DecimalMath::add($yearlyVcByAccount[$accountId][$txYr]['tax_costs'], $dTax, 2);
                    }
                }

                $cashTimeline[$accountId][$txDateForCash] = (string) $accountSummaries[$accountId]['cash_balance_sek'];
                if (in_array($code, ['CASH_DEPOSIT', 'CASH_WITHDRAWAL'], true)) {
                    $extCfTimeline[$accountId][$txDateForCash] = DecimalMath::add(
                        $extCfTimeline[$accountId][$txDateForCash] ?? '0.00',
                        $amtSek,
                        2
                    );
                } elseif ($code === 'INTERNAL_TRANSFER') {
                    $intCfTimeline[$accountId][$txDateForCash] = DecimalMath::add(
                        $intCfTimeline[$accountId][$txDateForCash] ?? '0.00',
                        $amtSek,
                        2
                    );
                }

                // Spåra värdepappersflyttar utan kassaben för exakt dagsvärdering i TWR-kassaflöde (CF_t)
                if (
                    $key !== null
                    && !$isSubAsset
                    && $rootAssetId !== null
                    && DecimalMath::compare($absQty, '0', 6) > 0
                    && (
                        self::isExternalSecurityTransferEvent($code, $rawTypeLower, $absAmt)
                        || ($code === 'INTERNAL_TRANSFER' && DecimalMath::compare($absAmt, '0', 2) === 0)
                    )
                ) {
                    $qtyDeltaEv = DecimalMath::sub((string) $accAssetState[$key]['quantity'], $prevQtyForEv, 6);
                    $costDeltaEv = DecimalMath::sub((string) $accAssetState[$key]['cost_basis_sek'], $prevCostForEv, 2);
                    if (DecimalMath::compare($qtyDeltaEv, '0', 6) !== 0) {
                        $secTransferEvents[$accountId][$txDateForCash][] = [
                            'root_asset_id'   => $rootAssetId,
                            'qty_delta'       => $qtyDeltaEv,
                            'tx_price_native' => $priceNative,
                            'tx_fx_rate'      => $fxRate,
                            'cost_delta'      => $costDeltaEv,
                            'is_internal'     => ($code === 'INTERNAL_TRANSFER'),
                        ];
                    }
                }
            }

            if ($key !== null && isset($accAssetState[$key])) {
                $txRunningState[$txId] = [
                    'quantity_after'     => (string) $accAssetState[$key]['quantity'],
                    'avg_cost_sek_after' => (string) $accAssetState[$key]['avg_cost_sek'],
                    'cost_basis_after'   => DecimalMath::round((string) $accAssetState[$key]['cost_basis_sek'], 2),
                    'realized_pnl_sek'   => $txRealized,
                ];
            } else {
                $txRunningState[$txId] = [
                    'quantity_after'     => '0.000000',
                    'avg_cost_sek_after' => '0.000000',
                    'cost_basis_after'   => '0.00',
                    'realized_pnl_sek'   => $txRealized,
                ];
            }
        }

        // Aggregera per root_asset_id över familjens inkluderade konton
        $positionsByRoot = [];
        foreach ($accAssetState as $st) {
            $rid = (int) $st['root_asset_id'];
            if (!isset($positionsByRoot[$rid])) {
                $positionsByRoot[$rid] = [
                    'root_asset_id'    => $rid,
                    'quantity'         => '0.000000',
                    'cost_basis_sek'   => '0.000000',
                    'avg_cost_sek'     => '0.000000',
                    'realized_pnl_sek' => '0.00',
                    'dividends_sek'    => '0.00',
                    'fees_sek'         => '0.00',
                    'taxes_sek'        => '0.00',
                ];
            }
            $positionsByRoot[$rid]['quantity'] = DecimalMath::add((string) $positionsByRoot[$rid]['quantity'], (string) $st['quantity'], 6);
            $positionsByRoot[$rid]['cost_basis_sek'] = DecimalMath::add((string) $positionsByRoot[$rid]['cost_basis_sek'], (string) $st['cost_basis_sek'], 6);
            $positionsByRoot[$rid]['realized_pnl_sek'] = DecimalMath::add((string) $positionsByRoot[$rid]['realized_pnl_sek'], (string) $st['realized_pnl_sek'], 2);
            $positionsByRoot[$rid]['dividends_sek'] = DecimalMath::add((string) $positionsByRoot[$rid]['dividends_sek'], (string) $st['dividends_sek'], 2);
            $positionsByRoot[$rid]['fees_sek'] = DecimalMath::add((string) $positionsByRoot[$rid]['fees_sek'], (string) $st['fees_sek'], 2);
            $positionsByRoot[$rid]['taxes_sek'] = DecimalMath::add((string) $positionsByRoot[$rid]['taxes_sek'], (string) $st['taxes_sek'], 2);
            $positionsByRoot[$rid]['avg_cost_sek'] = DecimalMath::compare((string) $positionsByRoot[$rid]['quantity'], '0', 6) > 0
                ? DecimalMath::div((string) $positionsByRoot[$rid]['cost_basis_sek'], (string) $positionsByRoot[$rid]['quantity'], 6)
                : '0.000000';
        }

        // Komplettera med senaste position_snapshots för tillgångar som enbart importerats via positioner.csv
        $snapActiveRoots = $this->loadActiveSnapshotRootIds($familyId, $rootMap);
        $this->syncAssetActiveFlags($familyId, $assets, $positionsByRoot, $snapActiveRoots);

        if ($writeSnapshots) {
            $this->writePerformanceSnapshots(
                $familyId,
                $assets,
                $accAssetState,
                $accountSummaries,
                $accountCategories,
                $syncDate,
                $cashTimeline,
                $extCfTimeline,
                $intCfTimeline,
                $rootMap,
                $secTransferEvents,
                $subCostByKey,
                $exercisedSubCostPool
            );
        }

        return [
            'positions_by_account_asset'    => $accAssetState,
            'positions_by_root_asset'       => $positionsByRoot,
            'account_summaries'             => $accountSummaries,
            'account_cash_timeline'         => $cashTimeline,
            'account_ext_cf_timeline'       => $extCfTimeline,
            'account_int_cf_timeline'       => $intCfTimeline,
            'account_sec_transfer_events'   => $secTransferEvents,
            'account_yearly_value_creation' => $yearlyVcByAccount,
            'tx_running_state'              => $txRunningState,
            'auto_linked_pairs'             => $autoLinkedPairs,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadFamilyAssets(int $familyId): array
    {
        $select = 'id, global_asset_id, parent_asset_id, isin, ticker, name, asset_type, currency, is_active';
        if (self::hasColumn($this->pdo, 'family_assets', 'status')) {
            $select .= ', status';
        }
        if (self::hasColumn($this->pdo, 'family_assets', 'underlying_asset_id')) {
            $select .= ', underlying_asset_id';
        }
        if (self::hasColumn($this->pdo, 'family_assets', 'exposure_direction')) {
            $select .= ', exposure_direction';
        }

        $stmt = $this->pdo->prepare(
            "SELECT {$select}
             FROM family_assets
             WHERE family_id = :fid
             ORDER BY id ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        $map = [];
        foreach ($stmt->fetchAll() as $r) {
            if (!array_key_exists('status', $r)) {
                $r['status'] = ((int) ($r['is_active'] ?? 1)) === 1 ? 'ACTIVE' : 'EXITED';
            }
            if (!array_key_exists('underlying_asset_id', $r)) {
                $r['underlying_asset_id'] = null;
            }
            if (!array_key_exists('exposure_direction', $r)) {
                $r['exposure_direction'] = null;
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
            $parentId = (int) $assets[$cursor]['parent_asset_id'];
            if (!isset($assets[$parentId])) {
                break;
            }
            $cursor = $parentId;
        }
        return $cursor;
    }

    /**
     * Detekterar automatiskt ISIN-byten / split-par på samma konto (±5 dagar) där ena tillgången har
     * negativt antal och den nya tillgången har positivt antal i SPLIT/REVERSE_SPLIT/NAME_OR_ISIN_CHANGE/MERGER.
     *
     * @param array<int, array<string, mixed>> $assets
     */
    private function autoLinkSplitIsinPairs(int $familyId, array $assets): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, account_id, family_asset_id, transaction_date, canonical_behavior_code, quantity
             FROM investment_transactions
             WHERE family_id = :fid
               AND is_quarantined = 0
               AND family_asset_id IS NOT NULL
               AND canonical_behavior_code IN ('SPLIT', 'REVERSE_SPLIT', 'NAME_OR_ISIN_CHANGE', 'MERGER')
             ORDER BY transaction_date ASC, id ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        $rows = $stmt->fetchAll();
        if (count($rows) < 2) {
            return 0;
        }

        $negLegs = [];
        $posLegs = [];
        foreach ($rows as $r) {
            $qty = DecimalMath::normalize((string) $r['quantity'], 6);
            $cmp = DecimalMath::compare($qty, '0', 6);
            if ($cmp < 0) {
                $negLegs[] = $r;
            } elseif ($cmp > 0) {
                $posLegs[] = $r;
            }
        }

        $linked = 0;
        $updateStmt = $this->pdo->prepare(
            'UPDATE family_assets SET parent_asset_id = :pid, is_active = 0 WHERE id = :cid AND family_id = :fid AND parent_asset_id IS NULL'
        );

        foreach ($negLegs as $neg) {
            $oldAssetId = (int) $neg['family_asset_id'];
            if (!isset($assets[$oldAssetId]) || $assets[$oldAssetId]['parent_asset_id'] !== null) {
                continue;
            }

            $accId = (int) $neg['account_id'];
            $negTs = strtotime((string) $neg['transaction_date']) ?: 0;

            foreach ($posLegs as $pos) {
                $newAssetId = (int) $pos['family_asset_id'];
                if ($newAssetId === $oldAssetId || !isset($assets[$newAssetId])) {
                    continue;
                }
                if ((int) $pos['account_id'] !== $accId) {
                    continue;
                }
                $posTs = strtotime((string) $pos['transaction_date']) ?: 0;
                if (abs($posTs - $negTs) > 5 * 86400) {
                    continue;
                }

                $rootTarget = $this->resolveRootAssetId($newAssetId, $assets);
                if ($rootTarget === $oldAssetId) {
                    continue;
                }

                $updateStmt->execute([
                    ':pid' => $rootTarget,
                    ':cid' => $oldAssetId,
                    ':fid' => $familyId,
                ]);
                if ($updateStmt->rowCount() > 0) {
                    $assets[$oldAssetId]['parent_asset_id'] = $rootTarget;
                    $linked++;
                    break;
                }
            }
        }

        return $linked;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadChronologicalTransactions(int $familyId): array
    {
        $hasCurrency = self::hasColumn($this->pdo, 'investment_transactions', 'currency');
        $ccySql = $hasCurrency ? ', currency' : '';
        $stmt = $this->pdo->prepare(
            "SELECT id, account_id, family_asset_id, transaction_date, broker_type_raw,
                    canonical_behavior_code, quantity, price_native, amount_sek, fee_sek, tax_sek, fx_rate{$ccySql}
             FROM investment_transactions
             WHERE family_id = :fid AND is_quarantined = 0
             " . self::CHRONOLOGICAL_ORDER_SQL
        );
        $stmt->execute([':fid' => $familyId]);
        return $stmt->fetchAll();
    }

    /**
     * @param array<int, int> $rootMap
     * @return array<int, bool>
     */
    private function loadActiveSnapshotRootIds(int $familyId, array $rootMap): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ps.account_id, ps.family_asset_id, ps.quantity
             FROM position_snapshots ps
             WHERE ps.family_id = :fid
               AND ps.snapshot_date = (
                   SELECT MAX(ps2.snapshot_date)
                   FROM position_snapshots ps2
                   WHERE ps2.family_id = ps.family_id AND ps2.account_id = ps.account_id
               )'
        );
        $stmt->execute([':fid' => $familyId]);
        $active = [];
        foreach ($stmt->fetchAll() as $r) {
            if (DecimalMath::compare((string) $r['quantity'], '0', 6) > 0) {
                $aid = (int) $r['family_asset_id'];
                $rootId = $rootMap[$aid] ?? $aid;
                $active[$rootId] = true;
            }
        }
        return $active;
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     * @param array<int, array<string, mixed>> $positionsByRoot
     * @param array<int, bool> $snapActiveRoots
     */
    private function syncAssetActiveFlags(int $familyId, array $assets, array $positionsByRoot, array $snapActiveRoots): void
    {
        $hasStatusCol = self::hasColumn($this->pdo, 'family_assets', 'status');
        if (!$hasStatusCol) {
            $upd = $this->pdo->prepare('UPDATE family_assets SET is_active = :active WHERE id = :id AND family_id = :fid');
            foreach ($assets as $aid => $asset) {
                if ($asset['parent_asset_id'] !== null) {
                    if ((int) $asset['is_active'] !== 0) {
                        $upd->execute([':active' => 0, ':id' => $aid, ':fid' => $familyId]);
                    }
                    continue;
                }
                $qty = isset($positionsByRoot[$aid]) ? (string) $positionsByRoot[$aid]['quantity'] : '0.000000';
                $hasPos = DecimalMath::compare($qty, self::DUST_THRESHOLD, 6) > 0;
                if (!$hasPos && !isset($positionsByRoot[$aid]) && isset($snapActiveRoots[$aid])) {
                    $hasPos = true;
                }
                $desired = $hasPos ? 1 : 0;
                if ((int) $asset['is_active'] !== $desired) {
                    $upd->execute([':active' => $desired, ':id' => $aid, ':fid' => $familyId]);
                }
            }
            return;
        }

        $upd = $this->pdo->prepare(
            'UPDATE family_assets SET is_active = :active, status = :status WHERE id = :id AND family_id = :fid'
        );

        // Steg A: Volymbaserad statussynk (dust-tröskel 0.000001). Rör aldrig DELISTED_FROZEN.
        $afterStepA = [];
        foreach ($assets as $aid => $asset) {
            $currentStatus = strtoupper((string) ($asset['status'] ?? (((int) $asset['is_active'] === 1) ? 'ACTIVE' : 'EXITED')));
            $assetType = strtoupper((string) ($asset['asset_type'] ?? 'STOCK'));

            if ($currentStatus === 'DELISTED_FROZEN') {
                if ((int) $asset['is_active'] !== 0) {
                    $upd->execute([':active' => 0, ':status' => 'DELISTED_FROZEN', ':id' => $aid, ':fid' => $familyId]);
                }
                $afterStepA[$aid] = ['status' => 'DELISTED_FROZEN', 'hasPos' => false];
                continue;
            }

            if ($asset['parent_asset_id'] !== null || $assetType === 'CORPORATE_ACTION_SUB') {
                if ((int) $asset['is_active'] !== 0 || $currentStatus !== 'EXITED') {
                    $upd->execute([':active' => 0, ':status' => 'EXITED', ':id' => $aid, ':fid' => $familyId]);
                }
                $afterStepA[$aid] = ['status' => 'EXITED', 'hasPos' => false];
                continue;
            }

            $qty = isset($positionsByRoot[$aid]) ? (string) $positionsByRoot[$aid]['quantity'] : '0.000000';
            $hasPos = DecimalMath::compare($qty, self::DUST_THRESHOLD, 6) > 0;
            if (!$hasPos && !isset($positionsByRoot[$aid]) && isset($snapActiveRoots[$aid])) {
                $hasPos = true;
            }

            $nextStatus = $currentStatus;
            $nextActive = (int) $asset['is_active'];

            if ($hasPos) {
                // WATCHLIST, EXITED eller INDIRECT_HOLDING med direkt volym > dust -> ACTIVE
                $nextStatus = 'ACTIVE';
                $nextActive = 1;
            } elseif ($currentStatus === 'ACTIVE') {
                $nextStatus = 'EXITED';
                $nextActive = 0;
            } elseif ($currentStatus === 'WATCHLIST') {
                // WATCHLIST utan transaktioner/volym nedgraderas aldrig till EXITED
                $nextStatus = 'WATCHLIST';
                $nextActive = 0;
            }

            $afterStepA[$aid] = [
                'status'     => $nextStatus,
                'hasPos'     => $hasPos,
                'oldStatus'  => $currentStatus,
                'oldActive'  => (int) $asset['is_active'],
                'nextActive' => $nextActive,
            ];
        }

        // Steg B: Skydda / uppgradera / avsluta INDIRECT_HOLDING utifrån länkade ACTIVE-certifikat
        $activeLinkedUnderlying = [];
        foreach ($assets as $aid => $asset) {
            $uId = $asset['underlying_asset_id'] !== null ? (int) $asset['underlying_asset_id'] : 0;
            if ($uId <= 0) {
                continue;
            }
            $stA = $afterStepA[$aid]['status'] ?? 'EXITED';
            $aType = strtoupper((string) ($asset['asset_type'] ?? ''));
            if ($stA === 'ACTIVE' && $aType !== 'CORPORATE_ACTION_SUB') {
                $activeLinkedUnderlying[$uId] = true;
            }
        }

        foreach ($afterStepA as $aid => $info) {
            if (!isset($info['oldStatus'])) {
                continue;
            }
            $finalStatus = $info['status'];
            $finalActive = $info['nextActive'];

            if (!$info['hasPos'] && $finalStatus !== 'DELISTED_FROZEN') {
                $hasActiveCert = isset($activeLinkedUnderlying[$aid]);
                if ($hasActiveCert && in_array($finalStatus, ['WATCHLIST', 'EXITED', 'INDIRECT_HOLDING'], true)) {
                    $finalStatus = 'INDIRECT_HOLDING';
                    $finalActive = 1;
                } elseif (!$hasActiveCert && $finalStatus === 'INDIRECT_HOLDING') {
                    $finalStatus = 'EXITED';
                    $finalActive = 0;
                }
            }

            if ($finalStatus !== $info['oldStatus'] || $finalActive !== $info['oldActive']) {
                $upd->execute([':active' => $finalActive, ':status' => $finalStatus, ':id' => $aid, ':fid' => $familyId]);
            }
        }
    }

    /**
     * Skriver dagliga portföljsnapshots (investment_performance_snapshots) per konto samt familjetotal.
     *
     * @param array<int, array<string, mixed>> $assets
     * @param array<string, array<string, string|int>> $accAssetState
     * @param array<int, array<string, mixed>> $accountSummaries
     * @param array<int, string> $accountCategories
     * @param array<int, array<string, string>> $cashTimeline
     * @param array<int, array<string, string>> $extCfTimeline
     * @param array<int, array<string, string>> $intCfTimeline
     * @param array<int, int> $rootMap
     * @param array<int, array<string, list<array<string, mixed>>>> $secTransferEvents
     * @param array<string, array<int, string>> $subCostByKey
     * @param array<string, string> $exercisedSubCostPool
     */
    private function writePerformanceSnapshots(
        int $familyId,
        array $assets,
        array $accAssetState,
        array $accountSummaries,
        array $accountCategories = [],
        ?string $snapshotDate = null,
        array $cashTimeline = [],
        array $extCfTimeline = [],
        array $intCfTimeline = [],
        array $rootMap = [],
        array $secTransferEvents = [],
        array $subCostByKey = [],
        array $exercisedSubCostPool = []
    ): void {
        $today = ($snapshotDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $snapshotDate) === 1)
            ? $snapshotDate
            : date('Y-m-d');
        $latestPrices = $this->loadLatestGlobalPrices();
        $latestFx = $this->loadLatestFxRates();
        $snapPrices = $this->loadLatestSnapshotPricesByAccountAsset($familyId, $rootMap);

        $resolveUnitSekForAsset = static function (
            ?array $asset,
            int $aid,
            int $rid,
            string $qty,
            string $cost,
            string $txPriceNative = '0.000000',
            string $txFxRate = '1.000000',
            string $txPriceSek = '0.000000'
        ) use ($latestPrices, $latestFx, $snapPrices): ?string {
            $globalId = is_array($asset) && $asset['global_asset_id'] !== null ? (int) $asset['global_asset_id'] : null;
            $currency = strtoupper((string) ($asset['currency'] ?? 'SEK'));
            $hasValidTxFx = DecimalMath::compare($txFxRate, '0', 6) > 0 && ($currency === 'SEK' || DecimalMath::compare($txFxRate, '1.000000', 6) !== 0);
            $fx = $currency === 'SEK'
                ? '1.000000'
                : ($latestFx[$currency] ?? ($hasValidTxFx ? $txFxRate : '1.000000'));

            if ($globalId !== null && isset($latestPrices[$globalId])) {
                $p = $latestPrices[$globalId];
                $pCcy = strtoupper((string) $p['currency']);
                $pFx = $pCcy === 'SEK'
                    ? '1.000000'
                    : ($latestFx[$pCcy] ?? (($pCcy === $currency && $hasValidTxFx) ? $txFxRate : $fx));
                return DecimalMath::mul((string) $p['close_price'], $pFx, 6);
            }
            if (isset($snapPrices[$aid . ':' . $rid])) {
                $sp = $snapPrices[$aid . ':' . $rid];
                if (DecimalMath::compare((string) $sp['market_value_sek'], '0', 2) > 0 && DecimalMath::compare((string) $sp['quantity'], '0', 6) > 0) {
                    return DecimalMath::div((string) $sp['market_value_sek'], (string) $sp['quantity'], 6);
                }
                if (DecimalMath::compare((string) $sp['market_price_native'], '0', 6) > 0) {
                    $spFx = DecimalMath::compare((string) ($sp['fx_rate'] ?? '0'), '0', 6) > 0 ? (string) $sp['fx_rate'] : $fx;
                    return DecimalMath::mul((string) $sp['market_price_native'], $spFx, 6);
                }
            }
            if (DecimalMath::compare($txPriceSek, '0', 6) > 0) {
                return $txPriceSek;
            }
            if (DecimalMath::compare($txPriceNative, '0', 6) > 0) {
                return DecimalMath::mul($txPriceNative, $fx, 6);
            }
            if (DecimalMath::compare($qty, self::DUST_THRESHOLD, 6) > 0 && DecimalMath::compare($cost, '0', 2) > 0) {
                return DecimalMath::div($cost, $qty, 6);
            }
            return null;
        };

        $sumSecTransferFlow = static function (int $aid, string $afterDate, string $upToDate) use ($secTransferEvents, $assets, $resolveUnitSekForAsset): string {
            $sum = '0.00';
            foreach ($secTransferEvents[$aid] ?? [] as $dt => $events) {
                if ($dt <= $afterDate || $dt > $upToDate) {
                    continue;
                }
                foreach ($events as $ev) {
                    $rid = (int) ($ev['root_asset_id'] ?? 0);
                    $asset = $assets[$rid] ?? null;
                    $status = strtoupper((string) ($asset['status'] ?? 'ACTIVE'));
                    if ($status === 'DELISTED_FROZEN' || $status === 'INDIRECT_HOLDING') {
                        continue;
                    }
                    $qtyDelta = (string) ($ev['qty_delta'] ?? '0.000000');
                    $unitSek = $resolveUnitSekForAsset(
                        $asset,
                        $aid,
                        $rid,
                        DecimalMath::abs($qtyDelta, 6),
                        DecimalMath::abs((string) ($ev['cost_delta'] ?? '0.00'), 2),
                        (string) ($ev['tx_price_native'] ?? '0.000000'),
                        (string) ($ev['tx_fx_rate'] ?? '1.000000')
                    );
                    if ($unitSek !== null) {
                        $sum = DecimalMath::add($sum, DecimalMath::mul($qtyDelta, $unitSek, 2), 2);
                    } else {
                        $sum = DecimalMath::add($sum, (string) ($ev['cost_delta'] ?? '0.00'), 2);
                    }
                }
            }
            return $sum;
        };

        $accountMarket = [];
        $accountCost = [];

        foreach ($accAssetState as $st) {
            $aid = (int) $st['account_id'];
            $rid = (int) $st['root_asset_id'];
            $qty = (string) $st['quantity'];
            $cost = DecimalMath::round((string) $st['cost_basis_sek'], 2);

            $accountCost[$aid] = DecimalMath::add($accountCost[$aid] ?? '0.00', $cost, 2);

            if (DecimalMath::compare($qty, self::DUST_THRESHOLD, 6) <= 0) {
                continue;
            }

            $asset = $assets[$rid] ?? null;
            $assetStatus = strtoupper((string) ($asset['status'] ?? 'ACTIVE'));
            if ($assetStatus === 'DELISTED_FROZEN' || $assetStatus === 'INDIRECT_HOLDING') {
                // DELISTED_FROZEN tvingas alltid till 0.00 SEK; INDIRECT_HOLDING räknas via sitt certifikat
                continue;
            }

            $unitSek = $resolveUnitSekForAsset(
                $asset,
                $aid,
                $rid,
                $qty,
                $cost,
                (string) ($st['last_tx_price_native'] ?? '0.000000'),
                (string) ($st['last_tx_fx_rate'] ?? '1.000000'),
                (string) ($st['last_tx_price_sek'] ?? '0.000000')
            );
            $marketVal = $unitSek !== null ? DecimalMath::mul($qty, $unitSek, 2) : $cost;
            $accountMarket[$aid] = DecimalMath::add($accountMarket[$aid] ?? '0.00', $marketVal, 2);
        }

        // Inkludera väntande teckningskapital (Teckning likvid -> leverans) så det inte skapar falskt fall/hopp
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
        $totalDeposits = '0.00';
        $totalRealized = '0.00';
        $totalDividends = '0.00';
        $totalFees = '0.00';
        $totalTaxes = '0.00';
        $totalCashToday = '0.00';
        $nonPensionAccountIds = [];

        foreach ($accountSummaries as $aid => $sum) {
            $mkt = $accountMarket[$aid] ?? '0.00';
            $cst = $accountCost[$aid] ?? '0.00';
            $unrealized = DecimalMath::sub($mkt, $cst, 2);

            // Kedjelänka twr_index mot föregående snapshot (< $today) i stället för (mkt / cst) * 100
            $prevSnap = $this->loadPreviousPerformanceSnapshot($familyId, $aid, $today);
            $prevTwr = $prevSnap !== null ? DecimalMath::normalize((string) ($prevSnap['twr_index'] ?? '0'), 6) : '0.000000';
            $prevMv = $prevSnap !== null ? DecimalMath::normalize((string) ($prevSnap['total_market_value_sek'] ?? '0'), 2) : '0.00';
            $prevDate = $prevSnap !== null ? (string) ($prevSnap['snapshot_date'] ?? '') : '';
            $cashPrev = $prevSnap !== null ? $this->resolveCashOnDate($cashTimeline[$aid] ?? [], $prevDate) : '0.00';
            $cashToday = (string) $sum['cash_balance_sek'];
            $hasPrevValue = DecimalMath::compare($prevMv, '0', 2) > 0 || DecimalMath::compare($cashPrev, '0', 2) > 0;

            if (DecimalMath::compare($mkt, '0', 2) <= 0 && DecimalMath::compare($prevMv, '0', 2) <= 0) {
                // Avslutat/tomt konto behåller föregående twr_index oförändrat (återställs aldrig till 100.000000)
                $twr = ($prevSnap !== null && DecimalMath::compare($prevTwr, '0', 6) > 0)
                    ? $prevTwr
                    : '100.000000';
            } elseif ($prevSnap !== null && $hasPrevValue && DecimalMath::compare($prevTwr, '0', 6) > 0) {
                $extCf = $this->sumFlowBetween($extCfTimeline[$aid] ?? [], $prevDate, $today);
                $intCf = $this->sumFlowBetween($intCfTimeline[$aid] ?? [], $prevDate, $today);
                $secCf = $sumSecTransferFlow($aid, $prevDate, $today);
                $explicitCf = DecimalMath::add(DecimalMath::add($extCf, $intCf, 2), $secCf, 2);
                $twr = self::computeChainedTwrStep($prevTwr, $prevMv, $cashPrev, $mkt, $cashToday, $explicitCf);
            } elseif ($prevSnap !== null && DecimalMath::compare($prevTwr, '0', 6) > 0) {
                $twr = $prevTwr;
            } else {
                $twr = '100.000000';
            }

            $this->upsertPerfSnapshot($familyId, $aid, $today, [
                'total_market_value_sek' => $mkt,
                'total_cost_basis_sek'   => $cst,
                'net_deposits_sek'       => (string) $sum['net_deposits_sek'],
                'realized_pnl_sek'       => (string) $sum['realized_pnl_sek'],
                'unrealized_pnl_sek'     => $unrealized,
                'dividends_sek'          => (string) $sum['dividends_sek'],
                'fees_sek'               => (string) $sum['fees_sek'],
                'taxes_sek'              => (string) $sum['taxes_sek'],
                'twr_index'              => $twr,
            ]);

            // Familjeövergripande snapshot (account_id IS NULL) exkluderar privata PENSION-konton
            if (($accountCategories[$aid] ?? 'INVESTMENT') !== 'PENSION') {
                $nonPensionAccountIds[] = $aid;
                $totalMarket = DecimalMath::add($totalMarket, $mkt, 2);
                $totalCost = DecimalMath::add($totalCost, $cst, 2);
                $totalDeposits = DecimalMath::add($totalDeposits, (string) $sum['net_deposits_sek'], 2);
                $totalRealized = DecimalMath::add($totalRealized, (string) $sum['realized_pnl_sek'], 2);
                $totalDividends = DecimalMath::add($totalDividends, (string) $sum['dividends_sek'], 2);
                $totalFees = DecimalMath::add($totalFees, (string) $sum['fees_sek'], 2);
                $totalTaxes = DecimalMath::add($totalTaxes, (string) $sum['taxes_sek'], 2);
                $totalCashToday = DecimalMath::add($totalCashToday, $cashToday, 2);
            }
        }

        $totalUnrealized = DecimalMath::sub($totalMarket, $totalCost, 2);
        $prevTotalSnap = $this->loadPreviousPerformanceSnapshot($familyId, null, $today);
        $prevTotalTwr = $prevTotalSnap !== null ? DecimalMath::normalize((string) ($prevTotalSnap['twr_index'] ?? '0'), 6) : '0.000000';
        $prevTotalMv = $prevTotalSnap !== null ? DecimalMath::normalize((string) ($prevTotalSnap['total_market_value_sek'] ?? '0'), 2) : '0.00';
        $prevTotalDate = $prevTotalSnap !== null ? (string) ($prevTotalSnap['snapshot_date'] ?? '') : '';
        $totalCashPrev = '0.00';
        if ($prevTotalSnap !== null) {
            foreach ($nonPensionAccountIds as $npAid) {
                $totalCashPrev = DecimalMath::add(
                    $totalCashPrev,
                    $this->resolveCashOnDate($cashTimeline[$npAid] ?? [], $prevTotalDate),
                    2
                );
            }
        }
        $hasPrevTotalValue = DecimalMath::compare($prevTotalMv, '0', 2) > 0 || DecimalMath::compare($totalCashPrev, '0', 2) > 0;

        if (DecimalMath::compare($totalMarket, '0', 2) <= 0 && DecimalMath::compare($prevTotalMv, '0', 2) <= 0) {
            $totalTwr = ($prevTotalSnap !== null && DecimalMath::compare($prevTotalTwr, '0', 6) > 0)
                ? $prevTotalTwr
                : '100.000000';
        } elseif ($prevTotalSnap !== null && $hasPrevTotalValue && DecimalMath::compare($prevTotalTwr, '0', 6) > 0) {
            $totalExtCf = '0.00';
            foreach ($nonPensionAccountIds as $npAid) {
                $totalExtCf = DecimalMath::add(
                    $totalExtCf,
                    $this->sumFlowBetween($extCfTimeline[$npAid] ?? [], $prevTotalDate, $today),
                    2
                );
                // Interna överföringar mellan två icke-pensionskonton tar ut varandra; flyttar mot PENSION/externt justeras exakt
                $totalExtCf = DecimalMath::add(
                    $totalExtCf,
                    $this->sumFlowBetween($intCfTimeline[$npAid] ?? [], $prevTotalDate, $today),
                    2
                );
                $totalExtCf = DecimalMath::add(
                    $totalExtCf,
                    $sumSecTransferFlow($npAid, $prevTotalDate, $today),
                    2
                );
            }
            $totalTwr = self::computeChainedTwrStep($prevTotalTwr, $prevTotalMv, $totalCashPrev, $totalMarket, $totalCashToday, $totalExtCf);
        } elseif ($prevTotalSnap !== null && DecimalMath::compare($prevTotalTwr, '0', 6) > 0) {
            $totalTwr = $prevTotalTwr;
        } else {
            $totalTwr = '100.000000';
        }

        $this->upsertPerfSnapshot($familyId, null, $today, [
            'total_market_value_sek' => $totalMarket,
            'total_cost_basis_sek'   => $totalCost,
            'net_deposits_sek'       => $totalDeposits,
            'realized_pnl_sek'       => $totalRealized,
            'unrealized_pnl_sek'     => $totalUnrealized,
            'dividends_sek'          => $totalDividends,
            'fees_sek'               => $totalFees,
            'taxes_sek'              => $totalTaxes,
            'twr_index'              => $totalTwr,
        ]);
    }

    /**
     * @param array<string, string> $data
     */
    private function upsertPerfSnapshot(int $familyId, ?int $accountId, string $snapshotDate, array $data): void
    {
        if ($accountId === null) {
            $find = $this->pdo->prepare(
                'SELECT id FROM investment_performance_snapshots WHERE family_id = :fid AND account_id IS NULL AND snapshot_date = :dt LIMIT 1'
            );
            $find->execute([':fid' => $familyId, ':dt' => $snapshotDate]);
        } else {
            $find = $this->pdo->prepare(
                'SELECT id FROM investment_performance_snapshots WHERE family_id = :fid AND account_id = :aid AND snapshot_date = :dt LIMIT 1'
            );
            $find->execute([':fid' => $familyId, ':aid' => $accountId, ':dt' => $snapshotDate]);
        }

        $existingId = $find->fetchColumn();
        if ($existingId !== false) {
            $this->pdo->prepare(
                'UPDATE investment_performance_snapshots
                 SET total_market_value_sek = :mkt,
                     total_cost_basis_sek = :cst,
                     net_deposits_sek = :dep,
                     realized_pnl_sek = :real,
                     unrealized_pnl_sek = :unreal,
                     dividends_sek = :div,
                     fees_sek = :fee,
                     taxes_sek = :tax,
                     twr_index = :twr
                 WHERE id = :id AND family_id = :fid'
            )->execute([
                ':mkt'    => $data['total_market_value_sek'],
                ':cst'    => $data['total_cost_basis_sek'],
                ':dep'    => $data['net_deposits_sek'],
                ':real'   => $data['realized_pnl_sek'],
                ':unreal' => $data['unrealized_pnl_sek'],
                ':div'    => $data['dividends_sek'],
                ':fee'    => $data['fees_sek'],
                ':tax'    => $data['taxes_sek'],
                ':twr'    => $data['twr_index'],
                ':id'     => (int) $existingId,
                ':fid'    => $familyId,
            ]);
            return;
        }

        $this->pdo->prepare(
            'INSERT INTO investment_performance_snapshots (
                family_id, account_id, snapshot_date, total_market_value_sek, total_cost_basis_sek,
                net_deposits_sek, realized_pnl_sek, unrealized_pnl_sek, dividends_sek, fees_sek, taxes_sek, twr_index
             ) VALUES (
                :fid, :aid, :dt, :mkt, :cst,
                :dep, :real, :unreal, :div, :fee, :tax, :twr
             )'
        )->execute([
            ':fid'    => $familyId,
            ':aid'    => $accountId,
            ':dt'     => $snapshotDate,
            ':mkt'    => $data['total_market_value_sek'],
            ':cst'    => $data['total_cost_basis_sek'],
            ':dep'    => $data['net_deposits_sek'],
            ':real'   => $data['realized_pnl_sek'],
            ':unreal' => $data['unrealized_pnl_sek'],
            ':div'    => $data['dividends_sek'],
            ':fee'    => $data['fees_sek'],
            ':tax'    => $data['taxes_sek'],
            ':twr'    => $data['twr_index'],
        ]);
    }

    /**
     * @return array<int, array{close_price: string, currency: string}>
     */
    private function loadLatestGlobalPrices(): array
    {
        $rows = $this->pdo->query(
            'SELECT dp.global_asset_id, dp.close_price, dp.currency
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
     * Hämtar senaste snapshot före angivet datum (< $beforeDate) för kedjelänkning av twr_index.
     *
     * @return array<string, mixed>|null
     */
    private function loadPreviousPerformanceSnapshot(int $familyId, ?int $accountId, string $beforeDate): ?array
    {
        if ($accountId === null) {
            $stmt = $this->pdo->prepare(
                'SELECT snapshot_date, total_market_value_sek, total_cost_basis_sek, net_deposits_sek, twr_index
                 FROM investment_performance_snapshots
                 WHERE family_id = :fid AND account_id IS NULL AND snapshot_date < :dt
                 ORDER BY snapshot_date DESC, id DESC
                 LIMIT 1'
            );
            $stmt->execute([':fid' => $familyId, ':dt' => $beforeDate]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT snapshot_date, total_market_value_sek, total_cost_basis_sek, net_deposits_sek, twr_index
                 FROM investment_performance_snapshots
                 WHERE family_id = :fid AND account_id = :aid AND snapshot_date < :dt
                 ORDER BY snapshot_date DESC, id DESC
                 LIMIT 1'
            );
            $stmt->execute([':fid' => $familyId, ':aid' => $accountId, ':dt' => $beforeDate]);
        }
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, string> $timeline
     */
    private function resolveCashOnDate(array $timeline, string $targetDate): string
    {
        $last = '0.00';
        foreach ($timeline as $dt => $bal) {
            if ($dt <= $targetDate) {
                $last = $bal;
            }
        }
        return $last;
    }

    /**
     * @param array<string, string> $timeline
     */
    private function sumFlowBetween(array $timeline, string $afterDate, string $upToDate): string
    {
        $sum = '0.00';
        foreach ($timeline as $dt => $flow) {
            if ($dt > $afterDate && $dt <= $upToDate) {
                $sum = DecimalMath::add($sum, $flow, 2);
            }
        }
        return $sum;
    }

    /**
     * @param array<int, int> $rootMap
     * @return array<string, array<string, mixed>>
     */
    private function loadLatestSnapshotPricesByAccountAsset(int $familyId, array $rootMap = []): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ps.account_id, ps.family_asset_id, ps.quantity, ps.market_price_native, ps.fx_rate, ps.market_value_sek
             FROM position_snapshots ps
             WHERE ps.family_id = :fid
               AND ps.snapshot_date = (
                   SELECT MAX(ps2.snapshot_date) FROM position_snapshots ps2
                   WHERE ps2.family_id = ps.family_id AND ps2.account_id = ps.account_id
               )'
        );
        $stmt->execute([':fid' => $familyId]);

        $map = [];
        foreach ($stmt->fetchAll() as $r) {
            $rawId = (int) $r['family_asset_id'];
            $rootId = $rootMap[$rawId] ?? $rawId;
            $map[(int) $r['account_id'] . ':' . $rootId] = $r;
        }
        return $map;
    }
}
