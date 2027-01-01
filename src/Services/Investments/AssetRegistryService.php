<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Investments;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use PDO;
use RuntimeException;

/**
 * Hanterar familjens investeringsregister (CRUD för family_assets),
 * Parent_Asset_ID-länkning med cykelskydd, sektorer/KPI-definitioner samt marknadsdatastatus.
 * Strikt multi-tenant-isolering och 3-nivåers RBAC (SYSTEM_ADMIN, FAMILY_ADMIN, FAMILY_MEMBER).
 */
final class AssetRegistryService
{
    public const VALID_STATUSES = [
        'ACTIVE',
        'INDIRECT_HOLDING',
        'WATCHLIST',
        'EXITED',
        'DELISTED_FROZEN',
    ];

    public const VALID_ASSET_TYPES = [
        'STOCK',
        'FUND',
        'ETF',
        'CERTIFICATE',
        'BOND',
        'CORPORATE_ACTION_SUB',
        'OTHER',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAssets(TenantContext $ctx, ?string $statusFilter = null, ?string $search = null): array
    {
        $familyId = $ctx->requireFamilyId();
        $hasStatus = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status');
        $hasSector = CorporateActionEngine::hasTable($this->pdo, 'sectors');
        $hasUnderlying = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'underlying_asset_id');
        $hasPriceSym = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'price_symbol');
        $hasMic = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'market_mic');
        $hasCountry = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'country');
        $hasExpDir = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'exposure_direction');
        $hasSp = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'search_profile_json');

        $select = 'fa.id, fa.family_id, fa.global_asset_id, fa.parent_asset_id, fa.isin, fa.ticker, fa.name, fa.asset_type, fa.currency, fa.is_active';
        $select .= $hasStatus ? ', fa.status' : ", CASE WHEN fa.is_active = 1 THEN 'ACTIVE' ELSE 'EXITED' END AS status";
        $select .= $hasUnderlying ? ', fa.underlying_asset_id' : ', NULL AS underlying_asset_id';
        $select .= $hasExpDir ? ', fa.exposure_direction' : ', NULL AS exposure_direction';
        $select .= $hasSector ? ', fa.sector_id, s.name AS sector_name' : ", NULL AS sector_id, 'Övrigt' AS sector_name";
        $select .= $hasMic ? ', fa.market_mic' : ', NULL AS market_mic';
        $select .= $hasCountry ? ', fa.country' : ', NULL AS country';
        $select .= $hasPriceSym ? ', fa.price_symbol' : ', NULL AS price_symbol';
        $select .= $hasSp ? ', fa.search_profile_json, fa.search_profile_updated_at' : ', NULL AS search_profile_json, NULL AS search_profile_updated_at';
        $select .= ', (SELECT COUNT(*) FROM investment_transactions it WHERE it.family_id = fa.family_id AND it.family_asset_id = fa.id AND it.is_quarantined = 0) AS tx_count';
        $select .= ', p.name AS parent_name, p.isin AS parent_isin';
        $select .= $hasUnderlying ? ', u.name AS underlying_name, u.ticker AS underlying_ticker' : ', NULL AS underlying_name, NULL AS underlying_ticker';

        $joins = ' LEFT JOIN family_assets p ON p.id = fa.parent_asset_id AND p.family_id = fa.family_id';
        if ($hasUnderlying) {
            $joins .= ' LEFT JOIN family_assets u ON u.id = fa.underlying_asset_id AND u.family_id = fa.family_id';
        }
        if ($hasSector) {
            $joins .= ' LEFT JOIN sectors s ON s.id = fa.sector_id AND (s.family_id IS NULL OR s.family_id = fa.family_id)';
        }

        $sql = "SELECT {$select} FROM family_assets fa {$joins} WHERE fa.family_id = :fid";
        $params = [':fid' => $familyId];

        if ($statusFilter !== null && $statusFilter !== '' && strtoupper($statusFilter) !== 'ALL' && $hasStatus) {
            $st = strtoupper(trim($statusFilter));
            if (!in_array($st, self::VALID_STATUSES, true)) {
                throw new InvalidArgumentException('Ogiltigt statusfilter.');
            }
            $sql .= ' AND fa.status = :status';
            $params[':status'] = $st;
        }

        if ($search !== null && trim($search) !== '') {
            $q = '%' . trim($search) . '%';
            $sql .= ' AND (fa.name LIKE :q OR fa.isin LIKE :q OR fa.ticker LIKE :q)';
            $params[':q'] = $q;
        }

        $sql .= ' ORDER BY fa.name ASC, fa.id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $hiddenAssetIds = array_flip((new AccountVisibilityService($this->pdo))->getHiddenPrivatePensionAssetIds($familyId, $ctx->userId));

        $out = [];
        foreach ($rows as $r) {
            if (isset($hiddenAssetIds[(int) $r['id']])) {
                continue;
            }
            $sp = null;
            if (!empty($r['search_profile_json']) && is_string($r['search_profile_json'])) {
                $decoded = json_decode($r['search_profile_json'], true);
                if (is_array($decoded)) {
                    $sp = $decoded;
                }
            }
            $out[] = [
                'id'                        => (int) $r['id'],
                'family_id'                 => (int) $r['family_id'],
                'global_asset_id'           => $r['global_asset_id'] !== null ? (int) $r['global_asset_id'] : null,
                'parent_asset_id'           => $r['parent_asset_id'] !== null ? (int) $r['parent_asset_id'] : null,
                'parent_name'               => $r['parent_name'] !== null ? (string) $r['parent_name'] : null,
                'parent_isin'               => $r['parent_isin'] !== null ? (string) $r['parent_isin'] : null,
                'underlying_asset_id'       => $r['underlying_asset_id'] !== null ? (int) $r['underlying_asset_id'] : null,
                'underlying_name'           => $r['underlying_name'] !== null ? (string) $r['underlying_name'] : null,
                'underlying_ticker'         => $r['underlying_ticker'] !== null ? (string) $r['underlying_ticker'] : null,
                'exposure_direction'        => $r['exposure_direction'] !== null ? (string) $r['exposure_direction'] : null,
                'sector_id'                 => $r['sector_id'] !== null ? (int) $r['sector_id'] : null,
                'sector_name'               => (string) ($r['sector_name'] ?? 'Övrigt'),
                'isin'                      => $r['isin'] !== null ? (string) $r['isin'] : null,
                'ticker'                    => $r['ticker'] !== null ? (string) $r['ticker'] : null,
                'name'                      => (string) $r['name'],
                'asset_type'                => (string) $r['asset_type'],
                'currency'                  => (string) $r['currency'],
                'market_mic'                => $r['market_mic'] !== null ? (string) $r['market_mic'] : null,
                'country'                   => $r['country'] !== null ? (string) $r['country'] : null,
                'price_symbol'              => $r['price_symbol'] !== null ? (string) $r['price_symbol'] : null,
                'status'                    => (string) $r['status'],
                'is_active'                 => ((int) $r['is_active']) === 1,
                'tx_count'                  => (int) $r['tx_count'],
                'search_profile'            => $sp,
                'search_profile_updated_at' => $r['search_profile_updated_at'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createAsset(TenantContext $ctx, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Namn på värdepapperet krävs.');
        }

        $status = strtoupper(trim((string) ($input['status'] ?? ($ctx->isFamilyAdmin() ? 'WATCHLIST' : 'WATCHLIST'))));
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new InvalidArgumentException('Ogiltig status.');
        }

        // RBAC: FAMILY_MEMBER får endast skapa WATCHLIST-tillgångar
        if (!$ctx->isFamilyAdmin() && $status !== 'WATCHLIST') {
            throw new DomainException('FORBIDDEN_WATCHLIST_ONLY: Som familjemedlem får du endast lägga till bevakningskandidater (WATCHLIST).');
        }

        $isin = $this->normalizeValidatedIsin($input['isin'] ?? null);

        $ticker = $this->normalizeOptionalUpper($input['ticker'] ?? null, 24);
        $currency = strtoupper(trim((string) ($input['currency'] ?? 'SEK'))) ?: 'SEK';
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException('Valuta måste vara en 3-ställig ISO-kod (t.ex. SEK, USD, EUR).');
        }

        $assetType = strtoupper(trim((string) ($input['asset_type'] ?? 'STOCK'))) ?: 'STOCK';
        if (!in_array($assetType, self::VALID_ASSET_TYPES, true)) {
            if (CorporateActionEngine::isCertificateName($name)) {
                $assetType = 'CERTIFICATE';
            } elseif (CorporateActionEngine::isEtfName($name)) {
                $assetType = 'ETF';
            } elseif (CorporateActionEngine::isFundName($name)) {
                $assetType = 'FUND';
            } else {
                $assetType = 'STOCK';
            }
        }

        $sectorId = $this->validateSectorId($familyId, $input['sector_id'] ?? null);
        $underlyingId = $this->validateFamilyAssetId($familyId, $input['underlying_asset_id'] ?? null, 'underlying_asset_id');
        $marketMic = $this->normalizeOptionalUpper($input['market_mic'] ?? null, 16);
        $country = $this->normalizeOptionalTrim($input['country'] ?? null, 64);
        $priceSymbol = $this->normalizeOptionalTrim($input['price_symbol'] ?? null, 64);

        $exposureDirection = null;
        if ($assetType === 'CERTIFICATE') {
            $rawDir = strtoupper(trim((string) ($input['exposure_direction'] ?? '')));
            $exposureDirection = in_array($rawDir, ['LONG', 'INVERSE'], true)
                ? $rawDir
                : CorporateActionEngine::detectCertificateDirection($name);
        }

        $searchProfileJson = $this->normalizeSearchProfile($input['search_profile'] ?? $input['search_profile_json'] ?? null);

        if ($isin !== null) {
            $dup = $this->pdo->prepare('SELECT id FROM family_assets WHERE family_id = :fid AND isin = :isin LIMIT 1');
            $dup->execute([':fid' => $familyId, ':isin' => $isin]);
            if ($dup->fetchColumn() !== false) {
                throw new DomainException('CONFLICT_DUPLICATE: En tillgång med samma ISIN finns redan i familjens register.');
            }
        }

        $globalAssetId = $this->resolveOrCreateGlobalAsset($isin, $ticker, $name, $assetType, $currency, $priceSymbol);
        $isActive = in_array($status, ['ACTIVE', 'WATCHLIST', 'INDIRECT_HOLDING'], true) ? 1 : 0;

        $cols = ['family_id', 'global_asset_id', 'isin', 'ticker', 'name', 'asset_type', 'currency', 'is_active'];
        $params = [
            ':fid'       => $familyId,
            ':gid'       => $globalAssetId,
            ':isin'      => $isin,
            ':ticker'    => $ticker,
            ':name'      => mb_substr($name, 0, 200),
            ':atype'     => $assetType,
            ':ccy'       => $currency,
            ':is_active' => $isActive,
        ];
        $vals = [':fid', ':gid', ':isin', ':ticker', ':name', ':atype', ':ccy', ':is_active'];

        if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status')) {
            $cols[] = 'status';
            $vals[] = ':status';
            $params[':status'] = $status;
        }
        if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'sector_id')) {
            $cols[] = 'sector_id';
            $vals[] = ':sector_id';
            $params[':sector_id'] = $sectorId;
        }
        if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'underlying_asset_id')) {
            $cols[] = 'underlying_asset_id';
            $vals[] = ':underlying_asset_id';
            $params[':underlying_asset_id'] = $underlyingId;
        }
        if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'exposure_direction')) {
            $cols[] = 'exposure_direction';
            $vals[] = ':exposure_direction';
            $params[':exposure_direction'] = $exposureDirection;
        }
        if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'market_mic')) {
            $cols[] = 'market_mic';
            $vals[] = ':market_mic';
            $params[':market_mic'] = $marketMic;
        }
        if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'country')) {
            $cols[] = 'country';
            $vals[] = ':country';
            $params[':country'] = $country;
        }
        if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'price_symbol')) {
            $cols[] = 'price_symbol';
            $vals[] = ':price_symbol';
            $params[':price_symbol'] = $priceSymbol;
        }
        if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'search_profile_json') && $searchProfileJson !== null) {
            $cols[] = 'search_profile_json';
            $vals[] = ':sp_json';
            $params[':sp_json'] = $searchProfileJson;
            $cols[] = 'search_profile_updated_at';
            $vals[] = ':sp_updated';
            $params[':sp_updated'] = date('Y-m-d H:i:s');
        }

        $sql = 'INSERT INTO family_assets (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $newId = (int) $this->pdo->lastInsertId();

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'FAMILY_ASSET_CREATED',
            'family_asset',
            (string) $newId,
            ['name' => $name, 'status' => $status, 'asset_type' => $assetType]
        );

        $all = $this->listAssets($ctx);
        foreach ($all as $item) {
            if ($item['id'] === $newId) {
                return $item;
            }
        }

        return ['id' => $newId, 'name' => $name, 'status' => $status];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateAsset(TenantContext $ctx, int $assetId, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $existing = $this->loadAssetRow($familyId, $assetId);
        if ($existing === null) {
            throw new RuntimeException('NOT_FOUND: Tillgången hittades inte i din familj.');
        }

        $hiddenAssetIds = (new AccountVisibilityService($this->pdo))->getHiddenPrivatePensionAssetIds($familyId, $ctx->userId);
        if (in_array($assetId, $hiddenAssetIds, true)) {
            throw new RuntimeException('NOT_FOUND: Tillgången hittades inte i din familj.');
        }

        $txCount = $this->countAssetTransactions($familyId, $assetId);
        $currentStatus = strtoupper((string) ($existing['status'] ?? (((int) $existing['is_active'] === 1) ? 'ACTIVE' : 'EXITED')));

        // RBAC: FAMILY_MEMBER får endast ändra WATCHLIST (0 tx) eller egna PENSION-innehav
        if (!$ctx->isFamilyAdmin()) {
            $isWatchlistCandidate = ($currentStatus === 'WATCHLIST' && $txCount === 0);
            if ($isWatchlistCandidate) {
                if (array_key_exists('status', $input) && strtoupper(trim((string) $input['status'])) !== 'WATCHLIST') {
                    throw new DomainException('FORBIDDEN_WATCHLIST_ONLY: Som familjemedlem får du inte ändra status bort från WATCHLIST.');
                }
            } elseif ($this->isOwnPensionAssetOwner($ctx, $familyId, $assetId)) {
                if (array_key_exists('status', $input) && strtoupper(trim((string) $input['status'])) !== $currentStatus) {
                    throw new DomainException('FORBIDDEN_STATUS_CHANGE: Endast familjeadministratörer får ändra tillgångens status.');
                }
            } else {
                throw new DomainException('FORBIDDEN_WATCHLIST_ONLY: Som familjemedlem får du endast redigera bevakningskandidater (WATCHLIST) utan transaktioner.');
            }
        }

        $sets = [];
        $params = [':id' => $assetId, ':fid' => $familyId];
        $needsRecalc = false;

        $existingGid = $existing['global_asset_id'] !== null ? (int) $existing['global_asset_id'] : null;
        $hasIsinUpdate = false;
        $newIsin = $existing['isin'] !== null ? strtoupper(trim((string) $existing['isin'])) : null;
        if (array_key_exists('isin', $input)) {
            $hasIsinUpdate = true;
            $newIsin = $this->normalizeValidatedIsin($input['isin']);
            if ($newIsin !== null) {
                $famDupStmt = $this->pdo->prepare(
                    'SELECT id, name FROM family_assets WHERE family_id = :fid AND UPPER(isin) = :isin AND id <> :aid LIMIT 1'
                );
                $famDupStmt->execute([':fid' => $familyId, ':isin' => $newIsin, ':aid' => $assetId]);
                $famDup = $famDupStmt->fetch();
                if (is_array($famDup)) {
                    throw new DomainException(
                        'CONFLICT_ISIN: ISIN ' . $newIsin . ' används redan av "' . (string) $famDup['name'] . '" i familjens register.'
                    );
                }

                if ($existingGid !== null) {
                    $gDupStmt = $this->pdo->prepare(
                        'SELECT id, name FROM global_assets WHERE UPPER(isin) = :isin AND id <> :gid LIMIT 1'
                    );
                    $gDupStmt->execute([':isin' => $newIsin, ':gid' => $existingGid]);
                } else {
                    $gDupStmt = $this->pdo->prepare(
                        'SELECT id, name FROM global_assets WHERE UPPER(isin) = :isin LIMIT 1'
                    );
                    $gDupStmt->execute([':isin' => $newIsin]);
                }
                $gDup = $gDupStmt->fetch();
                if (is_array($gDup)) {
                    throw new DomainException(
                        'CONFLICT_ISIN: ISIN ' . $newIsin . ' används redan av tillgången "' . (string) $gDup['name'] . '".'
                    );
                }
            }
            $sets[] = 'isin = :isin';
            $params[':isin'] = $newIsin;
        }

        $effectiveName = (string) $existing['name'];
        if (array_key_exists('name', $input)) {
            $name = trim((string) $input['name']);
            if ($name === '') {
                throw new InvalidArgumentException('Namn kan inte vara tomt.');
            }
            $effectiveName = mb_substr($name, 0, 200);
            $sets[] = 'name = :name';
            $params[':name'] = $effectiveName;
        }

        $effectiveTicker = $existing['ticker'] !== null ? (string) $existing['ticker'] : null;
        if (array_key_exists('ticker', $input)) {
            $effectiveTicker = $this->normalizeOptionalUpper($input['ticker'], 24);
            $sets[] = 'ticker = :ticker';
            $params[':ticker'] = $effectiveTicker;
        }

        $effectiveCurrency = strtoupper((string) ($existing['currency'] ?? 'SEK'));
        if (array_key_exists('currency', $input)) {
            $ccy = strtoupper(trim((string) $input['currency']));
            if (preg_match('/^[A-Z]{3}$/', $ccy) !== 1) {
                throw new InvalidArgumentException('Valuta måste vara en 3-ställig ISO-kod.');
            }
            $effectiveCurrency = $ccy;
            $sets[] = 'currency = :ccy';
            $params[':ccy'] = $ccy;
        }

        $effectiveType = strtoupper((string) $existing['asset_type']);
        if (array_key_exists('asset_type', $input)) {
            $atype = strtoupper(trim((string) $input['asset_type']));
            if (!in_array($atype, self::VALID_ASSET_TYPES, true)) {
                throw new InvalidArgumentException('Ogiltig tillgångstyp.');
            }
            $effectiveType = $atype;
            $sets[] = 'asset_type = :atype';
            $params[':atype'] = $atype;
            $needsRecalc = true;
        }

        if (array_key_exists('status', $input) && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status')) {
            $newStatus = strtoupper(trim((string) $input['status']));
            if (!in_array($newStatus, self::VALID_STATUSES, true)) {
                throw new InvalidArgumentException('Ogiltig status.');
            }
            $sets[] = 'status = :status';
            $params[':status'] = $newStatus;
            $sets[] = 'is_active = :is_active';
            $params[':is_active'] = in_array($newStatus, ['ACTIVE', 'WATCHLIST', 'INDIRECT_HOLDING'], true) ? 1 : 0;
            $needsRecalc = true;
        }

        if (array_key_exists('sector_id', $input) && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'sector_id')) {
            $sets[] = 'sector_id = :sector_id';
            $params[':sector_id'] = $this->validateSectorId($familyId, $input['sector_id']);
        }

        if (array_key_exists('underlying_asset_id', $input) && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'underlying_asset_id')) {
            $uId = $this->validateFamilyAssetId($familyId, $input['underlying_asset_id'], 'underlying_asset_id');
            if ($uId !== null && $uId === $assetId) {
                throw new InvalidArgumentException('En tillgång kan inte vara sitt eget underliggande bolag.');
            }
            $sets[] = 'underlying_asset_id = :underlying_asset_id';
            $params[':underlying_asset_id'] = $uId;
            $needsRecalc = true;
        }

        if (array_key_exists('exposure_direction', $input) && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'exposure_direction')) {
            $rawDir = strtoupper(trim((string) ($input['exposure_direction'] ?? '')));
            if ($rawDir === '') {
                $dir = $effectiveType === 'CERTIFICATE'
                    ? CorporateActionEngine::detectCertificateDirection((string) ($input['name'] ?? $existing['name']))
                    : null;
            } elseif (in_array($rawDir, ['LONG', 'INVERSE'], true)) {
                $dir = $rawDir;
            } else {
                throw new InvalidArgumentException('exposure_direction måste vara LONG, INVERSE eller tom.');
            }
            $sets[] = 'exposure_direction = :exp_dir';
            $params[':exp_dir'] = $dir;
        } elseif ($effectiveType === 'CERTIFICATE' && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'exposure_direction') && empty($existing['exposure_direction'])) {
            $sets[] = 'exposure_direction = :exp_dir';
            $params[':exp_dir'] = CorporateActionEngine::detectCertificateDirection((string) ($input['name'] ?? $existing['name']));
        }

        if (array_key_exists('market_mic', $input) && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'market_mic')) {
            $sets[] = 'market_mic = :market_mic';
            $params[':market_mic'] = $this->normalizeOptionalUpper($input['market_mic'], 16);
        }

        if (array_key_exists('country', $input) && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'country')) {
            $sets[] = 'country = :country';
            $params[':country'] = $this->normalizeOptionalTrim($input['country'], 64);
        }

        $effectivePriceSymbol = $existing['price_symbol'] !== null ? (string) $existing['price_symbol'] : null;
        $newPriceSymbol = null;
        if (array_key_exists('price_symbol', $input) && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'price_symbol')) {
            $newPriceSymbol = $this->normalizeOptionalTrim($input['price_symbol'], 64);
            $effectivePriceSymbol = $newPriceSymbol;
            $sets[] = 'price_symbol = :price_symbol';
            $params[':price_symbol'] = $newPriceSymbol;
        }

        if ((array_key_exists('search_profile', $input) || array_key_exists('search_profile_json', $input))
            && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'search_profile_json')
        ) {
            $spJson = $this->normalizeSearchProfile($input['search_profile'] ?? $input['search_profile_json'] ?? null);
            $sets[] = 'search_profile_json = :sp_json';
            $params[':sp_json'] = $spJson;
            $sets[] = 'search_profile_updated_at = :sp_updated';
            $params[':sp_updated'] = date('Y-m-d H:i:s');
        }

        // Om tillgången saknar global_asset_id men nu får ett giltigt ISIN: skapa/länka global_asset
        if ($hasIsinUpdate && $existingGid === null && $newIsin !== null) {
            $createdGid = $this->resolveOrCreateGlobalAsset(
                $newIsin,
                $effectiveTicker,
                $effectiveName,
                $effectiveType,
                $effectiveCurrency,
                $effectivePriceSymbol
            );
            if ($createdGid !== null && $createdGid > 0) {
                $sets[] = 'global_asset_id = :gid';
                $params[':gid'] = $createdGid;
                $existingGid = $createdGid;
            }
        }

        if ($sets !== []) {
            $sql = 'UPDATE family_assets SET ' . implode(', ', $sets) . ' WHERE id = :id AND family_id = :fid';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        }

        // Synka eventuell ny isin / price_symbol / ticker mot kopplad global_asset
        if ($existingGid !== null && ($hasIsinUpdate || $newPriceSymbol !== null || array_key_exists('ticker', $input))) {
            $gSets = [];
            $gParams = [':gid' => $existingGid];
            if ($hasIsinUpdate) {
                if ($newIsin !== null) {
                    $gSets[] = 'isin = :gisin';
                    $gParams[':gisin'] = $newIsin;
                } else {
                    $otherStmt = $this->pdo->prepare(
                        'SELECT COUNT(*) FROM family_assets WHERE global_asset_id = :gid AND family_id <> :fid'
                    );
                    $otherStmt->execute([':gid' => $existingGid, ':fid' => $familyId]);
                    if ((int) $otherStmt->fetchColumn() === 0) {
                        $gSets[] = 'isin = :gisin';
                        $gParams[':gisin'] = null;
                    }
                }
            }
            if ($newPriceSymbol !== null && $newPriceSymbol !== '') {
                $ySym = (PriceSyncService::extractAvanzaOrderbookId($newPriceSymbol) !== null || PriceSyncService::extractAvanzaFundOrderbookId($newPriceSymbol) !== null)
                    ? $newPriceSymbol
                    : PriceSyncService::convertSymbolToYahoo($newPriceSymbol, $effectiveType, (string) ($params[':ticker'] ?? $existing['ticker'] ?? ''));
                if ($ySym !== null && $ySym !== '') {
                    $gSets[] = 'yahoo_symbol = :ysym';
                    $gParams[':ysym'] = $ySym;
                }
            }
            if (array_key_exists(':ticker', $params)) {
                $gSets[] = 'ticker = :gticker';
                $gParams[':gticker'] = $params[':ticker'];
            }
            if ($gSets !== []) {
                $this->pdo->prepare('UPDATE global_assets SET ' . implode(', ', $gSets) . ' WHERE id = :gid')->execute($gParams);
            }
        }

        if ($needsRecalc) {
            (new CorporateActionEngine($this->pdo))->recalculateForFamily($familyId, true);
        }

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'FAMILY_ASSET_UPDATED',
            'family_asset',
            (string) $assetId,
            ['fields' => array_keys($input)]
        );

        foreach ($this->listAssets($ctx) as $item) {
            if ($item['id'] === $assetId) {
                return $item;
            }
        }

        throw new RuntimeException('NOT_FOUND: Tillgången hittades inte efter uppdatering.');
    }

    public function deleteAsset(TenantContext $ctx, int $assetId): void
    {
        $familyId = $ctx->requireFamilyId();
        $existing = $this->loadAssetRow($familyId, $assetId);
        if ($existing === null) {
            throw new RuntimeException('NOT_FOUND: Tillgången hittades inte i din familj.');
        }

        $txCount = $this->countAssetTransactions($familyId, $assetId);
        $currentStatus = strtoupper((string) ($existing['status'] ?? (((int) $existing['is_active'] === 1) ? 'ACTIVE' : 'EXITED')));

        if (!$ctx->isFamilyAdmin()) {
            if ($currentStatus !== 'WATCHLIST' || $txCount > 0) {
                throw new DomainException('FORBIDDEN_WATCHLIST_ONLY: Som familjemedlem får du endast ta bort bevakningskandidater (WATCHLIST) utan transaktioner.');
            }
        }

        if ($txCount > 0) {
            throw new DomainException('CONFLICT_IN_USE: Tillgången har ' . $txCount . ' transaktioner och kan inte tas bort. Ändra status till EXITED eller DELISTED_FROZEN istället.');
        }

        $snapStmt = $this->pdo->prepare('SELECT COUNT(*) FROM position_snapshots WHERE family_id = :fid AND family_asset_id = :aid');
        $snapStmt->execute([':fid' => $familyId, ':aid' => $assetId]);
        if ((int) $snapStmt->fetchColumn() > 0) {
            throw new DomainException('CONFLICT_IN_USE: Tillgången refereras av position_snapshots och kan inte tas bort.');
        }

        // Lossa ev. barn/certifikatlänkar innan borttagning
        $this->pdo->prepare('UPDATE family_assets SET parent_asset_id = NULL WHERE family_id = :fid AND parent_asset_id = :aid')
            ->execute([':fid' => $familyId, ':aid' => $assetId]);
        if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'underlying_asset_id')) {
            $this->pdo->prepare('UPDATE family_assets SET underlying_asset_id = NULL WHERE family_id = :fid AND underlying_asset_id = :aid')
                ->execute([':fid' => $familyId, ':aid' => $assetId]);
        }

        $this->pdo->prepare('DELETE FROM family_assets WHERE family_id = :fid AND id = :aid')
            ->execute([':fid' => $familyId, ':aid' => $assetId]);

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'FAMILY_ASSET_DELETED',
            'family_asset',
            (string) $assetId,
            ['name' => (string) $existing['name']]
        );
    }

    /**
     * Multi-tenant-port av Okalens hierarchy.php: hittar okopplade dotterinstrument / gamla split-ISIN.
     *
     * @return array{unlinked_candidates: list<array<string, mixed>>, linked_children: list<array<string, mixed>>, parent_options: list<array<string, mixed>>}
     */
    public function getHierarchy(TenantContext $ctx): array
    {
        $familyId = $ctx->requireFamilyId();
        $assets = $this->listAssets($ctx);

        $parentOptions = [];
        $activeParentsByBase = [];
        $activeParentsByName = [];

        foreach ($assets as $a) {
            $name = (string) ($a['name'] ?? '');
            $isin = $a['isin'] !== null ? (string) $a['isin'] : null;
            $ticker = $a['ticker'] !== null ? (string) $a['ticker'] : null;
            $assetType = strtoupper((string) ($a['asset_type'] ?? ''));
            $status = strtoupper((string) ($a['status'] ?? ''));

            if ($a['parent_asset_id'] !== null || $assetType === 'CORPORATE_ACTION_SUB') {
                continue;
            }
            $parentOptions[] = [
                'id'         => $a['id'],
                'name'       => $name,
                'isin'       => $isin,
                'ticker'     => $ticker,
                'asset_type' => $assetType,
                'status'     => $status,
            ];

            if (in_array($status, ['ACTIVE', 'WATCHLIST', 'INDIRECT_HOLDING'], true)) {
                $base = strtolower(CorporateActionEngine::extractBaseCompanyName($name));
                if ($base !== '') {
                    $activeParentsByBase[$base] = $a['id'];
                }
                $trimmedName = strtolower(trim($name));
                if ($trimmedName !== '') {
                    $activeParentsByName[$trimmedName] = $a['id'];
                }
            }
        }

        $unlinked = [];
        $linked = [];

        foreach ($assets as $a) {
            $name = (string) ($a['name'] ?? '');
            $isin = $a['isin'] !== null ? (string) $a['isin'] : null;
            $assetType = strtoupper((string) ($a['asset_type'] ?? ''));
            $status = strtoupper((string) ($a['status'] ?? ''));

            if ($a['parent_asset_id'] !== null) {
                $linked[] = [
                    'id'              => $a['id'],
                    'name'            => $name,
                    'isin'            => $isin,
                    'asset_type'      => $assetType,
                    'status'          => $status,
                    'tx_count'        => $a['tx_count'],
                    'parent_asset_id' => $a['parent_asset_id'],
                    'parent_name'     => $a['parent_name'],
                    'parent_isin'     => $a['parent_isin'],
                ];
                continue;
            }

            $isSub = $assetType === 'CORPORATE_ACTION_SUB'
                || CorporateActionEngine::isCorporateActionSubIsin($isin)
                || CorporateActionEngine::isCorporateActionSubName($name)
                || CorporateActionEngine::isWarrantToName($name);

            $base = strtolower(CorporateActionEngine::extractBaseCompanyName($name));
            $trimmedName = strtolower(trim($name));
            $sameNameActiveParent = $trimmedName !== '' ? ($activeParentsByName[$trimmedName] ?? null) : null;
            $baseActiveParent = $base !== '' ? ($activeParentsByBase[$base] ?? null) : null;

            $suggestedParentId = null;
            $reason = null;

            if ($isSub) {
                $reason = 'Dotterinstrument (UR/TR/BTU/BTA/TO/SR)';
                if ($baseActiveParent !== null && $baseActiveParent !== $a['id']) {
                    $suggestedParentId = $baseActiveParent;
                }
            } elseif ($status === 'EXITED' && $sameNameActiveParent !== null && $sameNameActiveParent !== $a['id']) {
                $suggestedParentId = $sameNameActiveParent;
                $reason = 'Sannolikt gammalt ISIN efter split/namnbyte';
            } elseif ($status === 'EXITED' && $baseActiveParent !== null && $baseActiveParent !== $a['id'] && strlen($base) >= 4) {
                $suggestedParentId = $baseActiveParent;
                $reason = 'Liknande bolagsnamn som aktivt innehav';
            }

            if ($isSub || $suggestedParentId !== null) {
                $unlinked[] = [
                    'id'                  => $a['id'],
                    'name'                => $name,
                    'isin'                => $isin,
                    'asset_type'          => $assetType,
                    'status'              => $status,
                    'tx_count'            => $a['tx_count'],
                    'suggestedParentId'   => $suggestedParentId,
                    'reason'              => $reason ?? 'Möjlig koppling',
                ];
            }
        }

        return [
            'unlinked_candidates' => $unlinked,
            'linked_children'     => $linked,
            'parent_options'      => $parentOptions,
        ];
    }

    /**
     * Kopplar eller lossar parent_asset_id med strikt cykelskydd och kör om CorporateActionEngine.
     *
     * @return array<string, mixed>
     */
    public function updateParentLink(TenantContext $ctx, int $assetId, ?int $parentAssetId): array
    {
        $familyId = $ctx->requireFamilyId();
        $child = $this->loadAssetRow($familyId, $assetId);
        if ($child === null) {
            throw new RuntimeException('NOT_FOUND: Tillgången hittades inte i din familj.');
        }

        if ($parentAssetId !== null) {
            if ($parentAssetId === $assetId) {
                throw new InvalidArgumentException('En tillgång kan inte vara sin egen moder (självlänk).');
            }
            $parent = $this->loadAssetRow($familyId, $parentAssetId);
            if ($parent === null) {
                throw new InvalidArgumentException('Vald modertillgång hittades inte i din familj.');
            }

            // Cykelskydd: vandra uppåt från parentAssetId och kontrollera att vi aldrig når assetId
            $visited = [$assetId => true];
            $cursor = $parentAssetId;
            while ($cursor !== null) {
                if (isset($visited[$cursor])) {
                    throw new DomainException('CONFLICT_CYCLE: Cirkulär parent_asset_id-kedja upptäcktes och blockerades.');
                }
                $visited[$cursor] = true;
                $stmt = $this->pdo->prepare('SELECT parent_asset_id FROM family_assets WHERE family_id = :fid AND id = :id LIMIT 1');
                $stmt->execute([':fid' => $familyId, ':id' => $cursor]);
                $next = $stmt->fetchColumn();
                $cursor = ($next !== false && $next !== null && (int) $next > 0) ? (int) $next : null;
            }
        }

        $stmt = $this->pdo->prepare('UPDATE family_assets SET parent_asset_id = :pid WHERE family_id = :fid AND id = :id');
        $stmt->execute([
            ':pid' => $parentAssetId,
            ':fid' => $familyId,
            ':id'  => $assetId,
        ]);

        $recalc = (new CorporateActionEngine($this->pdo))->recalculateForFamily($familyId, true);

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'ASSET_PARENT_LINK_UPDATED',
            'family_asset',
            (string) $assetId,
            ['parent_asset_id' => $parentAssetId]
        );

        return [
            'asset_id'        => $assetId,
            'parent_asset_id' => $parentAssetId,
            'tx_count'        => (int) ($recalc['tx_count'] ?? 0),
        ];
    }

    /**
     * Hämtar globala (family_id IS NULL) och familjens egna sektorer inkl. KPI-definitioner.
     *
     * @return array{sectors: list<array<string, mixed>>, universal_kpis: list<array<string, mixed>>}
     */
    public function listSectorsAndKpis(TenantContext $ctx): array
    {
        if (!CorporateActionEngine::hasTable($this->pdo, 'sectors')) {
            return ['sectors' => [], 'universal_kpis' => []];
        }

        $familyId = $ctx->activeFamilyId;
        if ($familyId !== null && $familyId > 0) {
            $sStmt = $this->pdo->prepare(
                'SELECT id, family_id, name, description, is_active, sort_order
                 FROM sectors
                 WHERE family_id IS NULL OR family_id = :fid
                 ORDER BY sort_order ASC, name ASC'
            );
            $sStmt->execute([':fid' => $familyId]);
        } else {
            $sStmt = $this->pdo->query(
                'SELECT id, family_id, name, description, is_active, sort_order
                 FROM sectors
                 WHERE family_id IS NULL
                 ORDER BY sort_order ASC, name ASC'
            );
        }
        $sectorRows = $sStmt !== false ? $sStmt->fetchAll() : [];

        $hasKpi = CorporateActionEngine::hasTable($this->pdo, 'kpi_definitions');
        $kpisBySector = [];
        $universalKpis = [];
        if ($hasKpi) {
            if ($familyId !== null && $familyId > 0) {
                $kStmt = $this->pdo->prepare(
                    'SELECT id, family_id, sector_id, name, unit, extraction_hint, sort_order
                     FROM kpi_definitions
                     WHERE family_id IS NULL OR family_id = :fid
                     ORDER BY sort_order ASC, name ASC'
                );
                $kStmt->execute([':fid' => $familyId]);
            } else {
                $kStmt = $this->pdo->query(
                    'SELECT id, family_id, sector_id, name, unit, extraction_hint, sort_order
                     FROM kpi_definitions
                     WHERE family_id IS NULL
                     ORDER BY sort_order ASC, name ASC'
                );
            }
            $kpiRows = $kStmt !== false ? $kStmt->fetchAll() : [];
            foreach ($kpiRows as $k) {
                $item = [
                    'id'              => (int) $k['id'],
                    'family_id'       => $k['family_id'] !== null ? (int) $k['family_id'] : null,
                    'sector_id'       => $k['sector_id'] !== null ? (int) $k['sector_id'] : null,
                    'is_global'       => $k['family_id'] === null,
                    'name'            => (string) $k['name'],
                    'unit'            => (string) $k['unit'],
                    'extraction_hint' => (string) ($k['extraction_hint'] ?? ''),
                    'sort_order'      => (int) $k['sort_order'],
                ];
                if ($item['sector_id'] === null) {
                    $universalKpis[] = $item;
                } else {
                    $kpisBySector[$item['sector_id']][] = $item;
                }
            }
        }

        $assetCounts = [];
        if ($familyId !== null && $familyId > 0 && CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'sector_id')) {
            $cStmt = $this->pdo->prepare(
                'SELECT sector_id, COUNT(*) AS cnt FROM family_assets WHERE family_id = :fid AND sector_id IS NOT NULL GROUP BY sector_id'
            );
            $cStmt->execute([':fid' => $familyId]);
            foreach ($cStmt->fetchAll() as $cr) {
                $assetCounts[(int) $cr['sector_id']] = (int) $cr['cnt'];
            }
        }

        $sectors = [];
        foreach ($sectorRows as $s) {
            $sid = (int) $s['id'];
            $sectors[] = [
                'id'          => $sid,
                'family_id'   => $s['family_id'] !== null ? (int) $s['family_id'] : null,
                'is_global'   => $s['family_id'] === null,
                'name'        => (string) $s['name'],
                'description' => $s['description'] !== null ? (string) $s['description'] : null,
                'is_active'   => ((int) $s['is_active']) === 1,
                'sort_order'  => (int) $s['sort_order'],
                'asset_count' => $assetCounts[$sid] ?? 0,
                'kpis'        => $kpisBySector[$sid] ?? [],
            ];
        }

        return [
            'sectors'        => $sectors,
            'universal_kpis' => $universalKpis,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createSector(TenantContext $ctx, array $input): array
    {
        $isGlobal = (bool) ($input['is_global'] ?? false);
        $targetFamilyId = $this->resolveSectorWriteScope($ctx, $isGlobal);

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Sektornamn krävs.');
        }
        $description = $this->normalizeOptionalTrim($input['description'] ?? null, 255);
        $sortOrder = isset($input['sort_order']) ? (int) $input['sort_order'] : 50;

        if ($this->sectorNameExists($targetFamilyId, $name)) {
            throw new DomainException('CONFLICT_DUPLICATE: En sektor med samma namn finns redan.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO sectors (family_id, name, description, is_active, sort_order)
             VALUES (:fid, :name, :desc, 1, :sort)'
        );
        $stmt->execute([
            ':fid'  => $targetFamilyId,
            ':name' => mb_substr($name, 0, 100),
            ':desc' => $description,
            ':sort' => $sortOrder,
        ]);
        $newId = (int) $this->pdo->lastInsertId();

        return [
            'id'          => $newId,
            'family_id'   => $targetFamilyId,
            'is_global'   => $targetFamilyId === null,
            'name'        => mb_substr($name, 0, 100),
            'description' => $description,
            'is_active'   => true,
            'sort_order'  => $sortOrder,
            'kpis'        => [],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateSector(TenantContext $ctx, int $sectorId, array $input): array
    {
        $stmt = $this->pdo->prepare('SELECT id, family_id, name, description, is_active, sort_order FROM sectors WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $sectorId]);
        $existing = $stmt->fetch();
        if (!$existing) {
            throw new RuntimeException('NOT_FOUND: Sektorn hittades inte.');
        }

        $rowFamilyId = $existing['family_id'] !== null ? (int) $existing['family_id'] : null;
        $this->assertCanMutateScope($ctx, $rowFamilyId);

        $name = array_key_exists('name', $input) ? trim((string) $input['name']) : (string) $existing['name'];
        if ($name === '') {
            throw new InvalidArgumentException('Sektornamn kan inte vara tomt.');
        }
        if (strcasecmp($name, (string) $existing['name']) !== 0 && $this->sectorNameExists($rowFamilyId, $name)) {
            throw new DomainException('CONFLICT_DUPLICATE: En sektor med samma namn finns redan.');
        }

        $desc = array_key_exists('description', $input)
            ? $this->normalizeOptionalTrim($input['description'], 255)
            : ($existing['description'] !== null ? (string) $existing['description'] : null);
        $isActive = array_key_exists('is_active', $input) ? ((bool) $input['is_active'] ? 1 : 0) : (int) $existing['is_active'];
        $sortOrder = array_key_exists('sort_order', $input) ? (int) $input['sort_order'] : (int) $existing['sort_order'];

        $this->pdo->prepare(
            'UPDATE sectors SET name = :name, description = :desc, is_active = :active, sort_order = :sort WHERE id = :id'
        )->execute([
            ':name'   => mb_substr($name, 0, 100),
            ':desc'   => $desc,
            ':active' => $isActive,
            ':sort'   => $sortOrder,
            ':id'     => $sectorId,
        ]);

        return [
            'id'          => $sectorId,
            'family_id'   => $rowFamilyId,
            'is_global'   => $rowFamilyId === null,
            'name'        => mb_substr($name, 0, 100),
            'description' => $desc,
            'is_active'   => $isActive === 1,
            'sort_order'  => $sortOrder,
        ];
    }

    public function deleteSector(TenantContext $ctx, int $sectorId): void
    {
        $stmt = $this->pdo->prepare('SELECT id, family_id FROM sectors WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $sectorId]);
        $existing = $stmt->fetch();
        if (!$existing) {
            throw new RuntimeException('NOT_FOUND: Sektorn hittades inte.');
        }

        $rowFamilyId = $existing['family_id'] !== null ? (int) $existing['family_id'] : null;
        $this->assertCanMutateScope($ctx, $rowFamilyId);

        if (CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'sector_id')) {
            $cStmt = $this->pdo->prepare('SELECT COUNT(*) FROM family_assets WHERE sector_id = :sid');
            $cStmt->execute([':sid' => $sectorId]);
            $usedCount = (int) $cStmt->fetchColumn();
            if ($usedCount > 0) {
                throw new DomainException('CONFLICT_IN_USE: Sektorn används av ' . $usedCount . ' tillgångar och kan inte tas bort.');
            }
        }

        $this->pdo->prepare('DELETE FROM sectors WHERE id = :id')->execute([':id' => $sectorId]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createKpi(TenantContext $ctx, array $input): array
    {
        $isGlobal = (bool) ($input['is_global'] ?? false);
        $targetFamilyId = $this->resolveSectorWriteScope($ctx, $isGlobal);

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('KPI-namn krävs.');
        }

        $sectorId = isset($input['sector_id']) && $input['sector_id'] !== '' && $input['sector_id'] !== null
            ? (int) $input['sector_id']
            : null;
        if ($sectorId === null || $sectorId <= 0) {
            throw new InvalidArgumentException('En giltig sektor måste väljas för KPI-definitionen.');
        }
        $sStmt = $this->pdo->prepare('SELECT id, family_id FROM sectors WHERE id = :id LIMIT 1');
        $sStmt->execute([':id' => $sectorId]);
        $sec = $sStmt->fetch();
        if (!$sec) {
            throw new InvalidArgumentException('Vald sektor hittades inte.');
        }
        if ($targetFamilyId !== null && $sec['family_id'] !== null && (int) $sec['family_id'] !== $targetFamilyId) {
            throw new DomainException('FORBIDDEN_SCOPE: Du kan inte skapa KPI under en annan familjs sektor.');
        }

        $unit = mb_substr(trim((string) ($input['unit'] ?? '%')) ?: '%', 0, 32);
        $hint = mb_substr(trim((string) ($input['extraction_hint'] ?? '')), 0, 255);
        $sortOrder = isset($input['sort_order']) ? (int) $input['sort_order'] : 10;

        $stmt = $this->pdo->prepare(
            'INSERT INTO kpi_definitions (family_id, sector_id, name, unit, extraction_hint, sort_order)
             VALUES (:fid, :sid, :name, :unit, :hint, :sort)'
        );
        $stmt->execute([
            ':fid'  => $targetFamilyId,
            ':sid'  => $sectorId,
            ':name' => mb_substr($name, 0, 120),
            ':unit' => $unit,
            ':hint' => $hint,
            ':sort' => $sortOrder,
        ]);

        return [
            'id'              => (int) $this->pdo->lastInsertId(),
            'family_id'       => $targetFamilyId,
            'sector_id'       => $sectorId,
            'is_global'       => $targetFamilyId === null,
            'name'            => mb_substr($name, 0, 120),
            'unit'            => $unit,
            'extraction_hint' => $hint,
            'sort_order'      => $sortOrder,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateKpi(TenantContext $ctx, int $kpiId, array $input): array
    {
        $stmt = $this->pdo->prepare('SELECT id, family_id, sector_id, name, unit, extraction_hint, sort_order FROM kpi_definitions WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $kpiId]);
        $existing = $stmt->fetch();
        if (!$existing) {
            throw new RuntimeException('NOT_FOUND: KPI-definitionen hittades inte.');
        }

        $rowFamilyId = $existing['family_id'] !== null ? (int) $existing['family_id'] : null;
        $this->assertCanMutateScope($ctx, $rowFamilyId);

        $name = array_key_exists('name', $input) ? trim((string) $input['name']) : (string) $existing['name'];
        if ($name === '') {
            throw new InvalidArgumentException('KPI-namn kan inte vara tomt.');
        }
        $unit = array_key_exists('unit', $input) ? (trim((string) $input['unit']) ?: '%') : (string) $existing['unit'];
        $hint = array_key_exists('extraction_hint', $input) ? trim((string) $input['extraction_hint']) : (string) ($existing['extraction_hint'] ?? '');
        $sortOrder = array_key_exists('sort_order', $input) ? (int) $input['sort_order'] : (int) $existing['sort_order'];

        $this->pdo->prepare(
            'UPDATE kpi_definitions SET name = :name, unit = :unit, extraction_hint = :hint, sort_order = :sort WHERE id = :id'
        )->execute([
            ':name' => mb_substr($name, 0, 120),
            ':unit' => mb_substr($unit, 0, 32),
            ':hint' => mb_substr($hint, 0, 255),
            ':sort' => $sortOrder,
            ':id'   => $kpiId,
        ]);

        return [
            'id'              => $kpiId,
            'family_id'       => $rowFamilyId,
            'sector_id'       => $existing['sector_id'] !== null ? (int) $existing['sector_id'] : null,
            'is_global'       => $rowFamilyId === null,
            'name'            => mb_substr($name, 0, 120),
            'unit'            => mb_substr($unit, 0, 32),
            'extraction_hint' => mb_substr($hint, 0, 255),
            'sort_order'      => $sortOrder,
        ];
    }

    public function deleteKpi(TenantContext $ctx, int $kpiId): void
    {
        $stmt = $this->pdo->prepare('SELECT id, family_id FROM kpi_definitions WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $kpiId]);
        $existing = $stmt->fetch();
        if (!$existing) {
            throw new RuntimeException('NOT_FOUND: KPI-definitionen hittades inte.');
        }

        $rowFamilyId = $existing['family_id'] !== null ? (int) $existing['family_id'] : null;
        $this->assertCanMutateScope($ctx, $rowFamilyId);

        $this->pdo->prepare('DELETE FROM kpi_definitions WHERE id = :id')->execute([':id' => $kpiId]);
    }

    /**
     * Hämtar marknadsdatastatus för familjens aktiva/bevakade/indirekta tillgångar,
     * OMXSPI samt dynamiska FX-kurser.
     *
     * @return array<string, mixed>
     */
    public function getMarketStatus(TenantContext $ctx): array
    {
        $familyId = $ctx->requireFamilyId();
        $hasStatus = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'status');
        $hasPriceSym = CorporateActionEngine::hasColumn($this->pdo, 'family_assets', 'price_symbol');
        $hasRsi = CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'rsi_14');
        $has1v = CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'change_1v_pct');
        $has1m = CorporateActionEngine::hasColumn($this->pdo, 'daily_prices', 'change_1m_pct');

        $whereStatus = $hasStatus
            ? "fa.status IN ('ACTIVE', 'WATCHLIST', 'INDIRECT_HOLDING')"
            : 'fa.is_active = 1';
        $selectExtra = ($hasStatus ? 'fa.status,' : "'ACTIVE' AS status,")
            . ($hasPriceSym ? 'fa.price_symbol,' : 'NULL AS price_symbol,');

        $stmt = $this->pdo->prepare(
            "SELECT fa.id, fa.global_asset_id, fa.name, fa.isin, fa.ticker, fa.currency, fa.asset_type, {$selectExtra}
                    ga.yahoo_symbol, ga.ft_symbol
             FROM family_assets fa
             LEFT JOIN global_assets ga ON ga.id = fa.global_asset_id
             WHERE fa.family_id = :fid AND {$whereStatus} AND fa.parent_asset_id IS NULL
             ORDER BY fa.name ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        $assetRows = $stmt->fetchAll();

        $staleCutoff = (new DateTimeImmutable('today'))->modify('-5 days')->format('Y-m-d');
        $items = [];
        $missingCount = 0;
        $staleCount = 0;

        $dpCols = 'price_date, close_price, currency, source'
            . ($hasRsi ? ', rsi_14' : ', NULL AS rsi_14')
            . ($has1v ? ', change_1v_pct' : ', NULL AS change_1v_pct')
            . ($has1m ? ', change_1m_pct' : ', NULL AS change_1m_pct');

        $latestStmt = $this->pdo->prepare(
            "SELECT {$dpCols} FROM daily_prices WHERE global_asset_id = :gid ORDER BY price_date DESC LIMIT 1"
        );
        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM daily_prices WHERE global_asset_id = :gid AND (close_price + 0) > 0'
        );

        foreach ($assetRows as $r) {
            $gid = $r['global_asset_id'] !== null ? (int) $r['global_asset_id'] : 0;
            $latest = null;
            $daysCount = 0;
            if ($gid > 0) {
                $latestStmt->execute([':gid' => $gid]);
                $latest = $latestStmt->fetch() ?: null;
                $countStmt->execute([':gid' => $gid]);
                $daysCount = (int) $countStmt->fetchColumn();
            }

            $priceDate = $latest ? (string) $latest['price_date'] : null;
            $missing = $latest === null;
            $isStale = !$missing && $priceDate < $staleCutoff;
            if ($missing) {
                $missingCount++;
            } elseif ($isStale) {
                $staleCount++;
            }

            $items[] = [
                'family_asset_id' => (int) $r['id'],
                'global_asset_id' => $gid > 0 ? $gid : null,
                'name'            => (string) $r['name'],
                'isin'            => $r['isin'] !== null ? (string) $r['isin'] : null,
                'ticker'          => $r['ticker'] !== null ? (string) $r['ticker'] : null,
                'currency'        => (string) $r['currency'],
                'status'          => (string) $r['status'],
                'price_symbol'    => $r['price_symbol'] ?? $r['yahoo_symbol'] ?? $r['ft_symbol'] ?? null,
                'latest_date'     => $priceDate,
                'latest_price'    => $latest ? DecimalMath::normalize((string) $latest['close_price'], 2) : null,
                'source'          => $latest ? (string) $latest['source'] : null,
                'history_days'    => $daysCount,
                'rsi_14'          => ($latest && $latest['rsi_14'] !== null) ? DecimalMath::normalize((string) $latest['rsi_14'], 2) : null,
                'change_1v_pct'   => ($latest && $latest['change_1v_pct'] !== null) ? DecimalMath::normalize((string) $latest['change_1v_pct'], 2) : null,
                'change_1m_pct'   => ($latest && $latest['change_1m_pct'] !== null) ? DecimalMath::normalize((string) $latest['change_1m_pct'], 2) : null,
                'missing_price'   => $missing,
                'is_stale'        => $isStale,
            ];
        }

        // OMXSPI-status
        $omx = null;
        $oStmt = $this->pdo->query(
            "SELECT dp.price_date, dp.close_price, dp.source
             FROM daily_prices dp
             INNER JOIN global_assets ga ON ga.id = dp.global_asset_id
             WHERE UPPER(ga.ticker) = 'OMXSPI' OR ga.asset_type IN ('BENCHMARK', 'BENCHMARK_INDEX')
             ORDER BY dp.price_date DESC
             LIMIT 1"
        );
        if ($oStmt !== false) {
            $oRow = $oStmt->fetch();
            if ($oRow) {
                $omx = [
                    'latest_date'  => (string) $oRow['price_date'],
                    'latest_price' => DecimalMath::normalize((string) $oRow['close_price'], 2),
                    'source'       => (string) $oRow['source'],
                ];
            }
        }

        // Dynamiska FX-kurser
        $targetCurrencies = (new PriceSyncService($this->pdo))->resolveTargetCurrencies();
        $fxList = [];
        $fxStmt = $this->pdo->prepare(
            "SELECT rate_date, rate, source FROM fx_rates WHERE base_currency = :ccy AND quote_currency = 'SEK' ORDER BY rate_date DESC LIMIT 1"
        );
        foreach ($targetCurrencies as $ccy) {
            $fxStmt->execute([':ccy' => $ccy]);
            $row = $fxStmt->fetch();
            $fxList[] = [
                'currency'    => $ccy,
                'rate_date'   => $row ? (string) $row['rate_date'] : null,
                'rate_to_sek' => $row ? DecimalMath::normalize((string) $row['rate'], 4) : null,
                'source'      => $row ? (string) $row['source'] : null,
                'is_missing'  => !$row,
            ];
        }

        return [
            'summary' => [
                'total_assets'  => count($items),
                'missing_price' => $missingCount,
                'stale_price'   => $staleCount,
                'currencies'    => count($fxList),
            ],
            'omxspi'   => $omx,
            'assets'   => $items,
            'fx_rates' => $fxList,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadAssetRow(int $familyId, int $assetId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM family_assets WHERE family_id = :fid AND id = :id LIMIT 1');
        $stmt->execute([':fid' => $familyId, ':id' => $assetId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private function countAssetTransactions(int $familyId, int $assetId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM investment_transactions WHERE family_id = :fid AND family_asset_id = :aid AND is_quarantined = 0'
        );
        $stmt->execute([':fid' => $familyId, ':aid' => $assetId]);
        return (int) $stmt->fetchColumn();
    }

    private function validateSectorId(int $familyId, mixed $rawSectorId): ?int
    {
        if ($rawSectorId === null || $rawSectorId === '' || $rawSectorId === '0' || $rawSectorId === 0) {
            return null;
        }
        $sid = (int) $rawSectorId;
        if ($sid <= 0 || !CorporateActionEngine::hasTable($this->pdo, 'sectors')) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id FROM sectors WHERE id = :id AND (family_id IS NULL OR family_id = :fid) LIMIT 1'
        );
        $stmt->execute([':id' => $sid, ':fid' => $familyId]);
        if ($stmt->fetchColumn() === false) {
            throw new InvalidArgumentException('Vald sektor är ogiltig eller tillhör en annan familj.');
        }
        return $sid;
    }

    private function validateFamilyAssetId(int $familyId, mixed $rawId, string $fieldLabel): ?int
    {
        if ($rawId === null || $rawId === '' || $rawId === '0' || $rawId === 0) {
            return null;
        }
        $id = (int) $rawId;
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT id FROM family_assets WHERE id = :id AND family_id = :fid LIMIT 1');
        $stmt->execute([':id' => $id, ':fid' => $familyId]);
        if ($stmt->fetchColumn() === false) {
            throw new InvalidArgumentException("Ogiltigt {$fieldLabel} — tillgången finns inte i familjens register.");
        }
        return $id;
    }

    private function resolveOrCreateGlobalAsset(
        ?string $isin,
        ?string $ticker,
        string $name,
        string $assetType,
        string $currency,
        ?string $priceSymbol
    ): ?int {
        if ($isin !== null) {
            $stmt = $this->pdo->prepare('SELECT id FROM global_assets WHERE isin = :isin LIMIT 1');
            $stmt->execute([':isin' => $isin]);
            $found = $stmt->fetchColumn();
            if ($found !== false) {
                return (int) $found;
            }
        } elseif ($ticker !== null) {
            $stmt = $this->pdo->prepare('SELECT id FROM global_assets WHERE UPPER(ticker) = :t AND currency = :ccy LIMIT 1');
            $stmt->execute([':t' => $ticker, ':ccy' => $currency]);
            $found = $stmt->fetchColumn();
            if ($found !== false) {
                return (int) $found;
            }
        }

        $yahooSym = null;
        if ($priceSymbol !== null && $priceSymbol !== '') {
            $yahooSym = (PriceSyncService::extractAvanzaOrderbookId($priceSymbol) !== null || PriceSyncService::extractAvanzaFundOrderbookId($priceSymbol) !== null)
                ? $priceSymbol
                : PriceSyncService::convertSymbolToYahoo($priceSymbol, $assetType, $ticker ?? '');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO global_assets (isin, ticker, yahoo_symbol, name, asset_type, currency, is_active)
             VALUES (:isin, :ticker, :ysym, :name, :atype, :ccy, 1)'
        );
        $stmt->execute([
            ':isin'   => $isin,
            ':ticker' => $ticker,
            ':ysym'   => $yahooSym,
            ':name'   => mb_substr($name, 0, 200),
            ':atype'  => $assetType,
            ':ccy'    => $currency,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function resolveSectorWriteScope(TenantContext $ctx, bool $isGlobal): ?int
    {
        if ($isGlobal) {
            if (!$ctx->isSystemAdmin) {
                throw new DomainException('FORBIDDEN_SYSADMIN_ONLY: Endast SYSTEM_ADMIN får skapa globala sektorer och KPI-mallar.');
            }
            return null;
        }

        if (!$ctx->isFamilyAdmin()) {
            throw new DomainException('FORBIDDEN_FAMILY_ADMIN_ONLY: Kräver behörigheten Familjeadministratör.');
        }

        return $ctx->requireFamilyId();
    }

    private function assertCanMutateScope(TenantContext $ctx, ?int $rowFamilyId): void
    {
        if ($rowFamilyId === null) {
            if (!$ctx->isSystemAdmin) {
                throw new DomainException('FORBIDDEN_SYSADMIN_ONLY: Globala sektorer och KPI-mallar kan endast ändras av SYSTEM_ADMIN.');
            }
            return;
        }

        if (!$ctx->isFamilyAdmin() || $ctx->activeFamilyId !== $rowFamilyId) {
            throw new DomainException('FORBIDDEN_FAMILY_ADMIN_ONLY: Du saknar behörighet att ändra denna sektor/KPI.');
        }
    }

    private function sectorNameExists(?int $familyId, string $name): bool
    {
        if ($familyId === null) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM sectors WHERE family_id IS NULL AND LOWER(name) = LOWER(:name)');
            $stmt->execute([':name' => $name]);
        } else {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM sectors WHERE family_id = :fid AND LOWER(name) = LOWER(:name)');
            $stmt->execute([':fid' => $familyId, ':name' => $name]);
        }
        return (int) $stmt->fetchColumn() > 0;
    }

    private function isOwnPensionAssetOwner(TenantContext $ctx, int $familyId, int $assetId): bool
    {
        $accIds = [];
        if (CorporateActionEngine::hasTable($this->pdo, 'position_snapshots')) {
            $psStmt = $this->pdo->prepare(
                "SELECT DISTINCT ps.account_id
                 FROM position_snapshots ps
                 INNER JOIN accounts a ON a.id = ps.account_id AND a.family_id = ps.family_id
                 WHERE ps.family_id = :fid AND ps.family_asset_id = :faid AND a.account_category = 'PENSION'"
            );
            $psStmt->execute([':fid' => $familyId, ':faid' => $assetId]);
            foreach ($psStmt->fetchAll() ?: [] as $r) {
                $accIds[] = (int) $r['account_id'];
            }
        }
        if (CorporateActionEngine::hasTable($this->pdo, 'investment_transactions')) {
            $txStmt = $this->pdo->prepare(
                "SELECT DISTINCT it.account_id
                 FROM investment_transactions it
                 INNER JOIN accounts a ON a.id = it.account_id AND a.family_id = it.family_id
                 WHERE it.family_id = :fid AND it.family_asset_id = :faid AND a.account_category = 'PENSION'"
            );
            $txStmt->execute([':fid' => $familyId, ':faid' => $assetId]);
            foreach ($txStmt->fetchAll() ?: [] as $r) {
                $accIds[] = (int) $r['account_id'];
            }
        }
        $accIds = array_values(array_unique($accIds));
        if ($accIds === []) {
            return false;
        }

        $visibility = new AccountVisibilityService($this->pdo);
        foreach ($accIds as $aid) {
            if ($visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $aid)) {
                return true;
            }
        }
        return false;
    }

    private function normalizeValidatedIsin(mixed $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $isin = strtoupper((string) (preg_replace('/\s+/', '', (string) $val) ?? ''));
        if ($isin === '') {
            return null;
        }
        if (preg_match('/^[A-Z]{2}[A-Z0-9]{9}[0-9]$/', $isin) !== 1) {
            throw new InvalidArgumentException('Ogiltigt ISIN-format. Ange exakt 12 tecken (t.ex. SE0000108656) eller lämna tomt.');
        }
        return $isin;
    }

    private function normalizeOptionalUpper(mixed $val, int $maxLen): ?string
    {
        if ($val === null) {
            return null;
        }
        $s = strtoupper(trim((string) $val));
        return $s === '' ? null : mb_substr($s, 0, $maxLen);
    }

    private function normalizeOptionalTrim(mixed $val, int $maxLen): ?string
    {
        if ($val === null) {
            return null;
        }
        $s = trim((string) $val);
        return $s === '' ? null : mb_substr($s, 0, $maxLen);
    }

    private function normalizeSearchProfile(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            $encoded = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return is_string($encoded) ? $encoded : null;
        }
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return null;
            }
            $decoded = json_decode($trimmed, true);
            if (!is_array($decoded)) {
                throw new InvalidArgumentException('search_profile_json måste vara giltig JSON.');
            }
            $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return is_string($encoded) ? $encoded : null;
        }
        return null;
    }
}
