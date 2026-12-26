<?php

declare(strict_types=1);

namespace MinEkonomi\Services\News;

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\AI\MindStudioClient;
use PDO;
use PDOException;
use Throwable;

/**
 * Multi-tenant dagligt bolags- & makronyhetssvep (DAILY_NEWS_SWEEP).
 * - Batchar max 4 aktier per MindStudio-anrop (sweep_mode = 'ASSETS') + 1 portföljmikro-/makrobatch ('MACRO').
 * - Brus-/platshållarfilter (okalen-bevakning / min ekonomi-bevakning) + datumgrind (lookback_hours + 24h).
 * - Per-familj URL-normalisering och SHA-256-deduplicering i asset_news + kopplingar i asset_news_links.
 */
final class DailyNewsSweepService
{
    public const DEFAULT_NEWS_WORKFLOW = 'Main.flow';
    public const BATCH_SIZE = 4;
    public const MIN_LOOKBACK_HOURS = 24;
    public const MAX_LOOKBACK_HOURS = 168;
    public const DEFAULT_LOOKBACK_HOURS = 48;

    /** @var list<array{label: string, value: string}> */
    public const DEFAULT_MACRO_TOPICS = [
        [
            'label' => 'Riksbanken & Svensk styrränta',
            'value' => 'Riksbanken styrränta inflation svensk konjunktur OMXSPI',
        ],
        [
            'label' => 'Valuta (USD/SEK, EUR/SEK, DKK/SEK)',
            'value' => 'USD/SEK EUR/SEK DKK/SEK valutakurs svensk krona påverkan exportbolag',
        ],
        [
            'label' => 'OMXSPI & Nordisk aktiemarknad',
            'value' => 'Stockholmsbörsen OMXSPI rapportperiod börssentiment Norden',
        ],
        [
            'label' => 'Råvaror, Energi & Metaller',
            'value' => 'Olja gas elpris koppar guld råvaror industrikostnader Europa',
        ],
        [
            'label' => 'Fed, ECB & Global konjunktur',
            'value' => 'Federal Reserve ECB räntebesked tullar geopolitik global tillväxt',
        ],
    ];

    /** @var list<string> */
    private const ENVELOPE_KEYS = [
        'news_json',
        'articles',
        'news',
        'items',
        'output',
        'result',
        'data',
        'json',
        'text',
        'response',
    ];

    /** @var list<string> */
    private const TRACKING_QUERY_PARAMS = [
        'fbclid', 'gclid', 'dclid', 'msclkid', 'mc_cid', 'mc_eid',
        'igshid', 'yclid', 'ref', 'ref_src', 'ref_url', '_hsenc', '_hsmi', 's', 'si',
    ];

    private ?PDO $injectedPdo;
    private MindStudioClient $mindStudio;
    private EntityDiscoveryService $entityDiscovery;

    public function __construct(
        ?PDO $pdo = null,
        ?MindStudioClient $mindStudio = null,
        ?EntityDiscoveryService $entityDiscovery = null
    ) {
        $this->injectedPdo = $pdo;
        $this->mindStudio = $mindStudio ?? new MindStudioClient($pdo);
        $this->entityDiscovery = $entityDiscovery ?? new EntityDiscoveryService($pdo, $this->mindStudio);
    }

    private function db(): PDO
    {
        if ($this->injectedPdo === null) {
            return Database::ensureAlive();
        }
        try {
            $driver = strtolower((string) $this->injectedPdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'mysql') {
                $this->injectedPdo->query('SELECT 1');
            }
        } catch (Throwable $e) {
            if (Database::isConnectionLostException($e)) {
                $this->injectedPdo = Database::reconnect();
            }
        }
        return $this->injectedPdo;
    }

    // ==================== KÄLLOR & MAKROÄMNEN (CRUD + SEED) ====================

    /**
     * @return array{inserted: int, skipped: int, sources: list<array<string, mixed>>}
     */
    public function seedDefaultSourcesForFamily(int $familyId): array
    {
        $db = $this->db();
        $check = $db->prepare(
            "SELECT id FROM news_search_sources
             WHERE family_id = :fid AND family_asset_id IS NULL AND source_type = 'MACRO_TOPIC' AND label = :lbl
             LIMIT 1"
        );
        $ins = $db->prepare(
            "INSERT INTO news_search_sources
               (family_id, family_asset_id, source_type, label, value_url_or_topic, is_active, created_at, updated_at)
             VALUES
               (:fid, NULL, 'MACRO_TOPIC', :lbl, :val, 1, :cat, :uat)"
        );

        $now = date('Y-m-d H:i:s');
        $inserted = 0;
        $skipped = 0;
        foreach (self::DEFAULT_MACRO_TOPICS as $topic) {
            $check->execute([':fid' => $familyId, ':lbl' => $topic['label']]);
            if ($check->fetchColumn() !== false) {
                $skipped++;
                continue;
            }
            $ins->execute([
                ':fid' => $familyId,
                ':lbl' => $topic['label'],
                ':val' => $topic['value'],
                ':cat' => $now,
                ':uat' => $now,
            ]);
            $inserted++;
        }

        return [
            'inserted' => $inserted,
            'skipped'  => $skipped,
            'sources'  => $this->listSources($familyId),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSources(int $familyId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT s.id, s.family_asset_id, s.source_type, s.label, s.value_url_or_topic,
                    s.is_active, s.created_at, s.updated_at,
                    fa.name AS asset_name, fa.ticker AS asset_ticker
             FROM news_search_sources s
             LEFT JOIN family_assets fa ON fa.id = s.family_asset_id AND fa.family_id = s.family_id
             WHERE s.family_id = :fid
             ORDER BY s.source_type ASC, s.label ASC, s.id ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $out[] = [
                'id'                 => (int) $r['id'],
                'family_asset_id'    => $r['family_asset_id'] !== null ? (int) $r['family_asset_id'] : null,
                'asset_name'         => $r['asset_name'] !== null ? (string) $r['asset_name'] : null,
                'asset_ticker'       => $r['asset_ticker'] !== null ? (string) $r['asset_ticker'] : null,
                'source_type'        => (string) $r['source_type'],
                'label'              => (string) $r['label'],
                'value_url_or_topic' => (string) $r['value_url_or_topic'],
                'is_active'          => ((int) ($r['is_active'] ?? 1)) === 1,
                'created_at'         => (string) ($r['created_at'] ?? ''),
                'updated_at'         => (string) ($r['updated_at'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createSource(int $familyId, array $data): array
    {
        $type = strtoupper(trim((string) ($data['source_type'] ?? 'MACRO_TOPIC')));
        if (!in_array($type, ['MANDATORY_URL', 'MACRO_TOPIC'], true)) {
            throw new NewsSweepException('INVALID_SOURCE_TYPE', 'Ogiltig källtyp. Använd MANDATORY_URL eller MACRO_TOPIC.', 422);
        }
        $label = self::truncateUtf8(trim((string) ($data['label'] ?? '')), 160);
        $value = self::truncateUtf8(trim((string) ($data['value_url_or_topic'] ?? $data['value'] ?? '')), 500);
        if ($label === '' || $value === '') {
            throw new NewsSweepException('MISSING_FIELDS', 'Ange både etikett och URL/ämne.', 422);
        }
        if ($type === 'MANDATORY_URL' && self::normalizeUrl($value) === null) {
            throw new NewsSweepException('INVALID_URL', 'Ange en giltig HTTP/HTTPS-URL för obligatorisk nyhetskälla.', 422);
        }

        $assetId = null;
        if (isset($data['family_asset_id']) && is_numeric($data['family_asset_id']) && (int) $data['family_asset_id'] > 0) {
            $assetId = (int) $data['family_asset_id'];
            $chk = $this->db()->prepare('SELECT id FROM family_assets WHERE id = :aid AND family_id = :fid LIMIT 1');
            $chk->execute([':aid' => $assetId, ':fid' => $familyId]);
            if ($chk->fetchColumn() === false) {
                throw new NewsSweepException('ASSET_NOT_FOUND', 'Vald tillgång tillhör inte din familj.', 404);
            }
        }

        $isActive = array_key_exists('is_active', $data) ? ((bool) $data['is_active'] ? 1 : 0) : 1;
        $now = date('Y-m-d H:i:s');
        $db = $this->db();
        $stmt = $db->prepare(
            'INSERT INTO news_search_sources
               (family_id, family_asset_id, source_type, label, value_url_or_topic, is_active, created_at, updated_at)
             VALUES
               (:fid, :aid, :stype, :lbl, :val, :act, :cat, :uat)'
        );
        $stmt->execute([
            ':fid'   => $familyId,
            ':aid'   => $assetId,
            ':stype' => $type,
            ':lbl'   => $label,
            ':val'   => $value,
            ':act'   => $isActive,
            ':cat'   => $now,
            ':uat'   => $now,
        ]);
        $newId = (int) $db->lastInsertId();
        foreach ($this->listSources($familyId) as $row) {
            if ($row['id'] === $newId) {
                return $row;
            }
        }
        return ['id' => $newId, 'source_type' => $type, 'label' => $label, 'value_url_or_topic' => $value, 'is_active' => $isActive === 1];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateSource(int $familyId, int $id, array $data): array
    {
        $db = $this->db();
        $curStmt = $db->prepare(
            'SELECT id, family_asset_id, source_type, label, value_url_or_topic, is_active
             FROM news_search_sources
             WHERE id = :id AND family_id = :fid LIMIT 1'
        );
        $curStmt->execute([':id' => $id, ':fid' => $familyId]);
        $cur = $curStmt->fetch();
        if (!is_array($cur)) {
            throw new NewsSweepException('SOURCE_NOT_FOUND', 'Nyhetskällan hittades inte i din familj.', 404);
        }

        $type = isset($data['source_type']) ? strtoupper(trim((string) $data['source_type'])) : (string) $cur['source_type'];
        if (!in_array($type, ['MANDATORY_URL', 'MACRO_TOPIC'], true)) {
            throw new NewsSweepException('INVALID_SOURCE_TYPE', 'Ogiltig källtyp.', 422);
        }
        $label = isset($data['label']) ? self::truncateUtf8(trim((string) $data['label']), 160) : (string) $cur['label'];
        $value = array_key_exists('value_url_or_topic', $data)
            ? self::truncateUtf8(trim((string) $data['value_url_or_topic']), 500)
            : (string) $cur['value_url_or_topic'];
        if ($label === '' || $value === '') {
            throw new NewsSweepException('MISSING_FIELDS', 'Etikett och URL/ämne får inte vara tomma.', 422);
        }
        if ($type === 'MANDATORY_URL' && self::normalizeUrl($value) === null) {
            throw new NewsSweepException('INVALID_URL', 'Ange en giltig HTTP/HTTPS-URL.', 422);
        }

        $isActive = array_key_exists('is_active', $data) ? ((bool) $data['is_active'] ? 1 : 0) : (int) $cur['is_active'];
        $assetId = $cur['family_asset_id'] !== null ? (int) $cur['family_asset_id'] : null;
        if (array_key_exists('family_asset_id', $data)) {
            if ($data['family_asset_id'] === null || $data['family_asset_id'] === '' || (int) $data['family_asset_id'] <= 0) {
                $assetId = null;
            } else {
                $assetId = (int) $data['family_asset_id'];
                $chk = $db->prepare('SELECT id FROM family_assets WHERE id = :aid AND family_id = :fid LIMIT 1');
                $chk->execute([':aid' => $assetId, ':fid' => $familyId]);
                if ($chk->fetchColumn() === false) {
                    throw new NewsSweepException('ASSET_NOT_FOUND', 'Vald tillgång tillhör inte din familj.', 404);
                }
            }
        }

        $db->prepare(
            'UPDATE news_search_sources
             SET family_asset_id = :aid, source_type = :stype, label = :lbl,
                 value_url_or_topic = :val, is_active = :act, updated_at = :uat
             WHERE id = :id AND family_id = :fid'
        )->execute([
            ':aid'   => $assetId,
            ':stype' => $type,
            ':lbl'   => $label,
            ':val'   => $value,
            ':act'   => $isActive,
            ':uat'   => date('Y-m-d H:i:s'),
            ':id'    => $id,
            ':fid'   => $familyId,
        ]);

        foreach ($this->listSources($familyId) as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return ['id' => $id];
    }

    public function deleteSource(int $familyId, int $id): void
    {
        $stmt = $this->db()->prepare('DELETE FROM news_search_sources WHERE id = :id AND family_id = :fid');
        $stmt->execute([':id' => $id, ':fid' => $familyId]);
        if ($stmt->rowCount() === 0) {
            throw new NewsSweepException('SOURCE_NOT_FOUND', 'Nyhetskällan hittades inte i din familj.', 404);
        }
    }

    // ==================== DAGLIGT NYHETSSVEP ====================

    /**
     * @param array{
     *   asset_id?: ?int,
     *   mode?: string,
     *   include_macro?: bool,
     *   lookback_hours?: int,
     *   refresh_missing_entities?: bool,
     *   user_id?: ?int
     * } $options
     * @return array<string, mixed>
     */
    public function runSweep(int $familyId, array $options = []): array
    {
        if ($familyId <= 0) {
            throw new NewsSweepException('INVALID_FAMILY_ID', 'Ogiltigt family_id.', 422);
        }

        $rawAssetId = $options['family_asset_id'] ?? $options['asset_id'] ?? null;
        $assetId = is_numeric($rawAssetId) && (int) $rawAssetId > 0
            ? (int) $rawAssetId
            : null;

        // Tidig tenant- och bolagsvalidering vid enskilt bolag (före ev. entitetsupptäckt)
        $targetAsset = null;
        if ($assetId !== null) {
            $singleRow = $this->loadSingleSweepableAsset($familyId, $assetId);
            $targetAsset = [
                'id'     => (int) $singleRow['id'],
                'name'   => (string) ($singleRow['name'] ?? ''),
                'ticker' => isset($singleRow['ticker']) && $singleRow['ticker'] !== null && trim((string) $singleRow['ticker']) !== ''
                    ? (string) $singleRow['ticker']
                    : null,
                'status' => strtoupper(trim((string) ($singleRow['status'] ?? 'ACTIVE'))),
            ];
        }

        $mode = strtoupper(trim((string) ($options['mode'] ?? 'ALL')));
        if (!in_array($mode, ['ALL', 'ASSETS', 'MACRO'], true)) {
            $mode = 'ALL';
        }
        if ($assetId !== null) {
            // Okalen-paritet: specifikt bolag kör ALLTID exakt 1 ASSETS-anrop utan MACRO
            $mode = 'ASSETS';
            $runAssets = true;
            $includeMacro = false;
        } else {
            $runAssets = ($mode === 'ALL' || $mode === 'ASSETS');
            $includeMacro = array_key_exists('include_macro', $options)
                ? (bool) $options['include_macro']
                : ($mode === 'ALL' || $mode === 'MACRO');
        }

        $lookbackHours = isset($options['lookback_hours']) && is_numeric($options['lookback_hours'])
            ? (int) $options['lookback_hours']
            : self::DEFAULT_LOOKBACK_HOURS;
        if ($lookbackHours < self::MIN_LOOKBACK_HOURS || $lookbackHours > self::MAX_LOOKBACK_HOURS) {
            throw new NewsSweepException(
                'INVALID_LOOKBACK_HOURS',
                'Tidsfönster (lookback_hours) måste vara mellan 24 och 168 timmar.',
                422
            );
        }

        $refreshMissingEntities = array_key_exists('refresh_missing_entities', $options)
            ? (bool) $options['refresh_missing_entities']
            : true;
        $userId = isset($options['user_id']) && is_numeric($options['user_id']) && (int) $options['user_id'] > 0
            ? (int) $options['user_id']
            : null;

        $workflow = MindStudioClient::resolveWorkflowName('daily_news_sweep', self::DEFAULT_NEWS_WORKFLOW);

        $batchesRun = 0;
        $entitiesRefreshed = 0;
        $articlesInserted = 0;
        $articlesSkippedDuplicates = 0;
        $articlesFilteredNoise = 0;
        $linksCreated = 0;
        $totalCostUsd = '0.000000';
        $totalCostSek = '0.00';
        $errors = [];

        if ($refreshMissingEntities && $runAssets) {
            try {
                $entSummary = $this->entityDiscovery->refreshStaleProfiles($familyId, $assetId, false, $userId);
                $entitiesRefreshed = (int) $entSummary['updated'];
                $totalCostUsd = DecimalMath::add($totalCostUsd, (string) $entSummary['total_cost_usd'], 6);
                $totalCostSek = DecimalMath::add($totalCostSek, (string) $entSummary['total_cost_sek'], 2);
                foreach ($entSummary['errors'] as $entErr) {
                    $errors[] = [
                        'stage'    => 'entity_discovery',
                        'asset_id' => $entErr['asset_id'] ?? null,
                        'message'  => (string) ($entErr['message'] ?? 'Okänt fel vid entitetsupptäckt.'),
                    ];
                }
            } catch (Throwable $e) {
                $errors[] = ['stage' => 'entity_discovery', 'message' => $e->getMessage()];
            }
        }

        $holdings = $this->loadActiveHoldings($familyId, $assetId);
        $sources = $this->loadActiveSearchSources($familyId);
        $validAssetMap = $this->loadValidAssetLookup($familyId);
        $referenceDate = date('Y-m-d');

        if ($runAssets && $holdings !== []) {
            $chunks = array_chunk($holdings, self::BATCH_SIZE);
            foreach ($chunks as $chunkIdx => $chunk) {
                $batchNum = $chunkIdx + 1;
                $batchAssetIds = array_map(static fn (array $h): int => (int) $h['id'], $chunk);
                $batchMandatoryUrls = $this->collectMandatoryUrlsForBatch($sources['mandatory_urls'], $batchAssetIds);

                $variables = [
                    'sweep_mode'          => 'ASSETS',
                    'lookback_hours'      => (string) $lookbackHours,
                    'reference_date'      => $referenceDate,
                    'assets_batch_json'   => $this->encodeJson($chunk),
                    'mandatory_urls_json' => $this->encodeJson($batchMandatoryUrls),
                    'macro_topics_json'   => $this->encodeJson($sources['macro_topics']),
                ];

                try {
                    $msResp = $this->mindStudio->runWorkflow(
                        $familyId,
                        $userId,
                        'news',
                        $workflow,
                        'DAILY_NEWS_SWEEP',
                        $variables,
                        true,
                        false
                    );
                    $batchesRun++;
                    $usage = is_array($msResp['usage'] ?? null) ? $msResp['usage'] : [];
                    $totalCostUsd = DecimalMath::add($totalCostUsd, (string) ($usage['cost_usd'] ?? $msResp['cost_usd'] ?? '0.000000'), 6);
                    $totalCostSek = DecimalMath::add($totalCostSek, (string) ($usage['cost_sek'] ?? '0.00'), 2);

                    $articles = $this->extractArticlesList($msResp['result']);
                    $persistStats = $this->persistArticles(
                        $familyId,
                        $articles,
                        $validAssetMap,
                        false,
                        count($chunk) === 1 ? (int) $chunk[0]['id'] : null,
                        $lookbackHours
                    );
                    $articlesInserted += $persistStats['inserted'];
                    $articlesSkippedDuplicates += $persistStats['skipped_duplicates'];
                    $articlesFilteredNoise += $persistStats['filtered_noise'];
                    $linksCreated += $persistStats['links_created'];
                    foreach ($persistStats['errors'] as $pe) {
                        $errors[] = ['stage' => "assets_batch_{$batchNum}", 'message' => $pe];
                    }
                } catch (Throwable $e) {
                    $errors[] = [
                        'stage'   => "assets_batch_{$batchNum}",
                        'assets'  => array_map(static fn (array $h): string => (string) $h['ticker'], $chunk),
                        'message' => $e->getMessage(),
                    ];
                }
            }
        }

        if ($includeMacro) {
            $compactPortfolio = array_map(
                static fn (array $h): array => [
                    'id'     => $h['id'],
                    'ticker' => $h['ticker'],
                    'name'   => $h['name'],
                    'status' => $h['status'],
                    'sector' => $h['sector'],
                ],
                $holdings
            );
            $globalMandatoryUrls = $this->collectMandatoryUrlsForBatch($sources['mandatory_urls'], []);
            $macroVariables = [
                'sweep_mode'          => 'MACRO',
                'lookback_hours'      => (string) $lookbackHours,
                'reference_date'      => $referenceDate,
                'assets_batch_json'   => $this->encodeJson($compactPortfolio),
                'mandatory_urls_json' => $this->encodeJson($globalMandatoryUrls),
                'macro_topics_json'   => $this->encodeJson($sources['macro_topics']),
            ];

            try {
                $msResp = $this->mindStudio->runWorkflow(
                    $familyId,
                    $userId,
                    'news',
                    $workflow,
                    'DAILY_NEWS_SWEEP',
                    $macroVariables,
                    true,
                    false
                );
                $batchesRun++;
                $usage = is_array($msResp['usage'] ?? null) ? $msResp['usage'] : [];
                $totalCostUsd = DecimalMath::add($totalCostUsd, (string) ($usage['cost_usd'] ?? $msResp['cost_usd'] ?? '0.000000'), 6);
                $totalCostSek = DecimalMath::add($totalCostSek, (string) ($usage['cost_sek'] ?? '0.00'), 2);

                $articles = $this->extractArticlesList($msResp['result']);
                $persistStats = $this->persistArticles($familyId, $articles, $validAssetMap, true, null, $lookbackHours);
                $articlesInserted += $persistStats['inserted'];
                $articlesSkippedDuplicates += $persistStats['skipped_duplicates'];
                $articlesFilteredNoise += $persistStats['filtered_noise'];
                $linksCreated += $persistStats['links_created'];
                foreach ($persistStats['errors'] as $pe) {
                    $errors[] = ['stage' => 'macro_batch', 'message' => $pe];
                }
            } catch (Throwable $e) {
                $errors[] = ['stage' => 'macro_batch', 'message' => $e->getMessage()];
            }
        }

        $scope = $assetId !== null ? 'SINGLE_ASSET' : 'ALL';
        $skippedCount = $articlesSkippedDuplicates + $articlesFilteredNoise;
        $periodLabel = match ($lookbackHours) {
            168 => '7 dagar',
            48  => '48 timmar',
            default => "{$lookbackHours} timmar",
        };
        $targetLabel = $targetAsset !== null
            ? ($targetAsset['name'] . ($targetAsset['ticker'] !== null ? " ({$targetAsset['ticker']})" : ''))
            : 'alla innehav';
        $errCount = count($errors);
        $message = sprintf(
            'Nyhetssvep klart för %s (%s): %d nya artiklar, %d dubbletter hoppades över%s, %d bolagskopplingar, %d uppdaterade sökprofiler. Kostnad: %s kr%s.',
            $targetLabel,
            $periodLabel,
            $articlesInserted,
            $articlesSkippedDuplicates,
            $articlesFilteredNoise > 0 ? ", {$articlesFilteredNoise} brus/gamla filtrerades bort" : '',
            $linksCreated,
            $entitiesRefreshed,
            str_replace('.', ',', $totalCostSek),
            $errCount > 0 ? " ({$errCount} varningar/fel)" : ''
        );

        return [
            'scope'                       => $scope,
            'target_asset'                => $targetAsset,
            'batches_run'                 => $batchesRun,
            'entities_refreshed'          => $entitiesRefreshed,
            'inserted_count'              => $articlesInserted,
            'skipped_count'               => $skippedCount,
            'articles_inserted'           => $articlesInserted,
            'articles_skipped_duplicates' => $articlesSkippedDuplicates,
            'articles_filtered_noise'     => $articlesFilteredNoise,
            'links_created'               => $linksCreated,
            'total_cost_usd'              => $totalCostUsd,
            'total_cost_sek'              => $totalCostSek,
            'lookback_hours'              => $lookbackHours,
            'include_macro'               => $includeMacro,
            'mode'                        => $mode,
            'family_asset_id'             => $assetId,
            'asset_id'                    => $assetId,
            'errors'                      => $errors,
            'message'                     => $message,
        ];
    }

    // ==================== NYHETSFLÖDE (GET /api/news/feed.php) ====================

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getFeed(int $familyId, array $filters = []): array
    {
        $db = $this->db();
        $scope = strtoupper(trim((string) ($filters['scope'] ?? 'ALL')));
        if (!in_array($scope, ['ALL', 'ASSETS', 'MACRO'], true)) {
            $scope = 'ALL';
        }
        $assetId = isset($filters['asset_id']) && is_numeric($filters['asset_id']) && (int) $filters['asset_id'] > 0
            ? (int) $filters['asset_id']
            : null;
        $sectorId = isset($filters['sector_id']) && is_numeric($filters['sector_id']) && (int) $filters['sector_id'] > 0
            ? (int) $filters['sector_id']
            : null;
        $sentiment = strtoupper(trim((string) ($filters['sentiment'] ?? 'ALL')));
        if (!in_array($sentiment, ['ALL', 'POSITIVE', 'NEUTRAL', 'NEGATIVE'], true)) {
            $sentiment = 'ALL';
        }
        $days = isset($filters['days']) && is_numeric($filters['days']) ? max(1, min(365, (int) $filters['days'])) : 30;
        $limit = isset($filters['limit']) && is_numeric($filters['limit']) ? max(1, min(200, (int) $filters['limit'])) : 60;
        $search = trim((string) ($filters['q'] ?? ''));

        $cutoff = date('Y-m-d H:i:s', time() - ($days * 86400));

        $stmt = $db->prepare(
            'SELECT id, url_hash, source_url, headline, news_summary, impact_analysis,
                    overall_sentiment, published_at, created_at
             FROM asset_news
             WHERE family_id = :fid AND published_at >= :cutoff
             ORDER BY published_at DESC, id DESC
             LIMIT 300'
        );
        $stmt->execute([':fid' => $familyId, ':cutoff' => $cutoff]);
        $newsRows = $stmt->fetchAll() ?: [];

        $linksByNews = [];
        if ($newsRows !== []) {
            $nIds = array_map(static fn (array $n): int => (int) $n['id'], $newsRows);
            $ph = implode(',', array_fill(0, count($nIds), '?'));
            $lStmt = $db->prepare(
                "SELECT l.news_id, l.family_asset_id, l.matched_entity_or_term,
                        l.asset_impact_sentiment, l.asset_impact_note,
                        fa.name AS asset_name, fa.ticker AS asset_ticker, fa.sector_id, fa.status AS asset_status
                 FROM asset_news_links l
                 LEFT JOIN family_assets fa ON fa.id = l.family_asset_id AND fa.family_id = l.family_id
                 WHERE l.family_id = ? AND l.news_id IN ({$ph})
                 ORDER BY l.id ASC"
            );
            $lStmt->execute(array_merge([$familyId], $nIds));
            foreach ($lStmt->fetchAll() ?: [] as $lr) {
                $nid = (int) $lr['news_id'];
                $linksByNews[$nid][] = [
                    'family_asset_id'        => $lr['family_asset_id'] !== null ? (int) $lr['family_asset_id'] : null,
                    'asset_name'             => $lr['asset_name'] !== null ? (string) $lr['asset_name'] : null,
                    'asset_ticker'           => $lr['asset_ticker'] !== null ? (string) $lr['asset_ticker'] : null,
                    'sector_id'              => $lr['sector_id'] !== null ? (int) $lr['sector_id'] : null,
                    'asset_status'           => $lr['asset_status'] !== null ? (string) $lr['asset_status'] : null,
                    'matched_entity_or_term' => $lr['matched_entity_or_term'] !== null ? (string) $lr['matched_entity_or_term'] : null,
                    'asset_impact_sentiment' => (string) ($lr['asset_impact_sentiment'] ?? 'NEUTRAL'),
                    'asset_impact_note'      => $lr['asset_impact_note'] !== null ? (string) $lr['asset_impact_note'] : null,
                ];
            }
        }

        $items = [];
        $counts = ['ALL' => 0, 'POSITIVE' => 0, 'NEUTRAL' => 0, 'NEGATIVE' => 0];
        $needle = function_exists('mb_strtolower') ? mb_strtolower($search, 'UTF-8') : strtolower($search);

        foreach ($newsRows as $nr) {
            $nid = (int) $nr['id'];
            $links = $linksByNews[$nid] ?? [];
            $hasAssetLink = false;
            $hasMacroLink = false;
            $matchesAsset = ($assetId === null);
            $matchesSector = ($sectorId === null);

            foreach ($links as $lnk) {
                if ($lnk['family_asset_id'] !== null) {
                    $hasAssetLink = true;
                    if ($assetId !== null && $lnk['family_asset_id'] === $assetId) {
                        $matchesAsset = true;
                    }
                    if ($sectorId !== null && $lnk['sector_id'] === $sectorId) {
                        $matchesSector = true;
                    }
                } else {
                    $hasMacroLink = true;
                }
            }
            if ($links === []) {
                $hasMacroLink = true;
            }

            if ($scope === 'ASSETS' && !$hasAssetLink) {
                continue;
            }
            if ($scope === 'MACRO' && $hasAssetLink && !$hasMacroLink) {
                continue;
            }
            if (!$matchesAsset || !$matchesSector) {
                continue;
            }

            $headline = (string) $nr['headline'];
            $summary = (string) $nr['news_summary'];
            $impact = (string) ($nr['impact_analysis'] ?? '');
            if ($needle !== '') {
                $hay = $headline . ' ' . $summary . ' ' . $impact;
                foreach ($links as $lnk) {
                    $hay .= ' ' . ($lnk['asset_name'] ?? '') . ' ' . ($lnk['asset_ticker'] ?? '') . ' ' . ($lnk['matched_entity_or_term'] ?? '');
                }
                $hayLower = function_exists('mb_strtolower') ? mb_strtolower($hay, 'UTF-8') : strtolower($hay);
                if (!str_contains($hayLower, $needle)) {
                    continue;
                }
            }

            $sent = strtoupper((string) ($nr['overall_sentiment'] ?? 'NEUTRAL'));
            $counts['ALL']++;
            if (isset($counts[$sent])) {
                $counts[$sent]++;
            }

            if ($sentiment !== 'ALL' && $sent !== $sentiment) {
                continue;
            }

            $items[] = [
                'id'                => $nid,
                'source_url'        => (string) $nr['source_url'],
                'headline'          => $headline,
                'news_summary'      => $summary,
                'impact_analysis'   => $impact !== '' ? $impact : null,
                'overall_sentiment' => $sent,
                'published_at'      => (string) $nr['published_at'],
                'is_macro'          => !$hasAssetLink || $hasMacroLink,
                'links'             => $links,
            ];
            if (count($items) >= $limit) {
                break;
            }
        }

        // Filteralternativ: familjens aktier & sektorer + svepbara aktier (ACTIVE/INDIRECT_HOLDING/WATCHLIST)
        // Exkludera tillgångar som uteslutande ligger i privata pensionskonton
        $hiddenPrivate = array_flip((new AccountVisibilityService($db))->getHiddenPrivatePensionAssetIds($familyId, null));
        $aStmt = $db->prepare(
            "SELECT id, name, ticker, sector_id, status
             FROM family_assets
             WHERE family_id = :fid AND parent_asset_id IS NULL AND asset_type = 'STOCK'
             ORDER BY name ASC"
        );
        $aStmt->execute([':fid' => $familyId]);
        $assetOptions = array_values(array_filter(
            $aStmt->fetchAll() ?: [],
            static fn (array $opt): bool => !isset($hiddenPrivate[(int) $opt['id']])
        ));

        $sweepAssets = [];
        foreach ($assetOptions as $opt) {
            $st = strtoupper(trim((string) ($opt['status'] ?? '')));
            if (in_array($st, ['ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST'], true)) {
                $sweepAssets[] = [
                    'id'     => (int) $opt['id'],
                    'name'   => (string) ($opt['name'] ?? ''),
                    'ticker' => isset($opt['ticker']) && $opt['ticker'] !== null && trim((string) $opt['ticker']) !== ''
                        ? (string) $opt['ticker']
                        : null,
                    'status' => $st,
                ];
            }
        }

        $sectors = [];
        try {
            $sStmt = $db->prepare(
                'SELECT id, name FROM sectors WHERE (family_id IS NULL OR family_id = :fid) AND is_active = 1 ORDER BY sort_order ASC, name ASC'
            );
            $sStmt->execute([':fid' => $familyId]);
            $sectors = $sStmt->fetchAll() ?: [];
        } catch (Throwable) {
            $sectors = [];
        }

        return [
            'items'          => $items,
            'counts'         => $counts,
            'assets_options' => $assetOptions,
            'sweep_assets'   => $sweepAssets,
            'sectors'        => $sectors,
        ];
    }

    // ==================== STATISKA FILTER & NORMALISERING ====================

    public static function normalizeUrl(string $rawUrl): ?string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '' || !preg_match('#^https?://#i', $trimmed)) {
            return null;
        }
        $parts = @parse_url($trimmed);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return null;
        }
        $portPart = '';
        if (isset($parts['port'])) {
            $port = (int) $parts['port'];
            if (!(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
                $portPart = ':' . $port;
            }
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && $path !== '/') {
            $path = rtrim($path, '/');
        }
        $queryPart = '';
        if (isset($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $qParams);
            if (is_array($qParams) && $qParams !== []) {
                $filtered = [];
                foreach ($qParams as $k => $v) {
                    $lk = strtolower((string) $k);
                    if (str_starts_with($lk, 'utm_') || in_array($lk, self::TRACKING_QUERY_PARAMS, true)) {
                        continue;
                    }
                    $filtered[$k] = $v;
                }
                if ($filtered !== []) {
                    ksort($filtered);
                    $queryPart = '?' . http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
                }
            }
        }
        $normalized = "{$scheme}://{$host}{$portPart}{$path}{$queryPart}";
        return filter_var($normalized, FILTER_VALIDATE_URL) !== false ? $normalized : null;
    }

    public static function normalizeSentiment(mixed $raw): string
    {
        if (!is_string($raw)) {
            return 'NEUTRAL';
        }
        $clean = strtoupper(trim($raw));
        return match ($clean) {
            'NEGATIVE', 'NEGATIV', 'BEAR', 'BEARISH', 'DOWN', 'BAD', 'RISK' => 'NEGATIVE',
            'POSITIVE', 'POSITIV', 'BULL', 'BULLISH', 'UP', 'GOOD', 'OPPORTUNITY' => 'POSITIVE',
            default => 'NEUTRAL',
        };
    }

    public static function isNonNewsPlaceholder(string $headline, string $summary): bool
    {
        $toLower = static function (string $s): string {
            $trimmed = trim($s);
            return function_exists('mb_strtolower') ? mb_strtolower($trimmed, 'UTF-8') : strtolower($trimmed);
        };
        $h = $toLower($headline);
        $s = $toLower($summary);

        if ($h !== '' && (
            preg_match('/^okalen[\s\-]*bevakning\s*:/u', $h) === 1
            || preg_match('/^min[\s\-]*ekonomi[\s\-]*bevakning\s*:/u', $h) === 1
        )) {
            return true;
        }

        $haystack = $h . "\n" . $s;
        $noisePhrases = [
            'utan nya väsentliga nyheter',
            'inga nya nyheter',
            'inga väsentliga nyheter',
            'inga nya väsentliga nyheter',
            'inga relevanta nyheter',
            'utanför fönstret',
            'utanför tidsfönstret',
            'no material news',
            'no significant news',
            'no relevant news',
            'no new news',
            'outside the window',
            'outside the time window',
            'outside the lookback window',
        ];
        foreach ($noisePhrases as $phrase) {
            if (str_contains($haystack, $phrase)) {
                return true;
            }
        }
        return false;
    }

    public static function isArticleTooOld(mixed $rawPublishedAt, int $lookbackHours, ?int $nowTs = null): bool
    {
        if (!is_string($rawPublishedAt)) {
            return false;
        }
        $clean = trim($rawPublishedAt);
        if ($clean === '') {
            return false;
        }
        $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) === 1
            ? strtotime($clean . ' 12:00:00')
            : strtotime($clean);
        if ($ts === false) {
            return false;
        }
        $now = $nowTs ?? time();
        $maxAgeSeconds = (max(0, $lookbackHours) + 24) * 3600;
        return $ts < ($now - $maxAgeSeconds);
    }

    public static function normalizePublishedAt(mixed $raw, ?int $nowTs = null): string
    {
        $now = $nowTs ?? time();
        if (!is_string($raw) || trim($raw) === '') {
            return date('Y-m-d H:i:s', $now);
        }
        $clean = trim($raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) === 1) {
            return $clean . ' 12:00:00';
        }
        $ts = strtotime($clean);
        if ($ts === false) {
            return date('Y-m-d H:i:s', $now);
        }
        if ($ts > $now + 86400) {
            $ts = $now;
        }
        return date('Y-m-d H:i:s', $ts);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function extractArticlesList(mixed $rawResult, int $depth = 0): array
    {
        if ($depth > 4 || $rawResult === null) {
            return [];
        }
        if (is_string($rawResult)) {
            $decoded = EntityDiscoveryService::parseJsonTolerant($rawResult);
            return $decoded !== null ? $this->extractArticlesList($decoded, $depth + 1) : [];
        }
        if (!is_array($rawResult)) {
            return [];
        }
        if (array_is_list($rawResult)) {
            $out = [];
            foreach ($rawResult as $item) {
                if (is_array($item) && !array_is_list($item)) {
                    $out[] = $item;
                }
            }
            return $out;
        }

        $lowerMap = [];
        foreach ($rawResult as $k => $v) {
            if (is_string($k)) {
                $lowerMap[strtolower(trim($k))] = $v;
            }
        }
        if (isset($lowerMap['source_url']) || isset($lowerMap['headline'])) {
            return [$rawResult];
        }
        foreach (self::ENVELOPE_KEYS as $ek) {
            if (array_key_exists($ek, $lowerMap)) {
                $val = $lowerMap[$ek];
                if (is_array($val) && $val === []) {
                    return [];
                }
                $found = $this->extractArticlesList($val, $depth + 1);
                if ($found !== [] || is_array($val)) {
                    return $found;
                }
            }
        }
        if (count($rawResult) === 1) {
            return $this->extractArticlesList(reset($rawResult), $depth + 1);
        }
        return [];
    }

    // ==================== INTERNA DB-HJÄLPARE ====================

    /**
     * Hämtar och validerar ett enskilt bolag för manuellt nyhetssvep (strikt family_id).
     *
     * @return array<string, mixed>
     */
    private function loadSingleSweepableAsset(int $familyId, int $assetId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT fa.id, fa.parent_asset_id, fa.isin, fa.ticker, fa.name, fa.asset_type,
                    fa.country, fa.status, fa.search_profile_json, s.name AS sector_name
             FROM family_assets fa
             LEFT JOIN sectors s ON s.id = fa.sector_id
             WHERE fa.id = :aid AND fa.family_id = :fid
             LIMIT 1'
        );
        $stmt->execute([':aid' => $assetId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new NewsSweepException('ASSET_NOT_FOUND', 'Vald tillgång hittades inte i din familj.', 404);
        }
        if (!(new AccountVisibilityService($this->db()))->canViewAsset($familyId, null, (int) $row['id'])) {
            throw new NewsSweepException('ASSET_NOT_SWEEPABLE', 'Privata pensionsinnehav ingår inte i delat nyhetssvep.', 403);
        }

        $assetType = strtoupper(trim((string) ($row['asset_type'] ?? '')));
        $status = strtoupper(trim((string) ($row['status'] ?? '')));
        $isChild = $row['parent_asset_id'] !== null && (int) $row['parent_asset_id'] > 0;
        if ($isChild || $assetType !== 'STOCK' || !in_array($status, ['ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST'], true)) {
            throw new NewsSweepException(
                'ASSET_NOT_SWEEPABLE',
                'Valt värdepapper måste vara en aktiv, indirekt eller bevakad aktie för att kunna ingå i nyhetssvep.',
                422
            );
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadActiveHoldings(int $familyId, ?int $assetId): array
    {
        $db = $this->db();
        if ($assetId !== null) {
            return [$this->formatHoldingForPrompt($this->loadSingleSweepableAsset($familyId, $assetId))];
        }

        $stmt = $db->prepare(
            "SELECT fa.id, fa.isin, fa.ticker, fa.name, fa.asset_type, fa.country,
                    fa.status, fa.search_profile_json, s.name AS sector_name
             FROM family_assets fa
             LEFT JOIN sectors s ON s.id = fa.sector_id
             WHERE fa.family_id = :fid
               AND fa.parent_asset_id IS NULL
               AND fa.status IN ('ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST')
               AND fa.asset_type = 'STOCK'
             ORDER BY CASE fa.status WHEN 'ACTIVE' THEN 1 WHEN 'INDIRECT_HOLDING' THEN 2 WHEN 'WATCHLIST' THEN 3 ELSE 4 END ASC,
                      fa.name ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        $hiddenPrivate = array_flip((new AccountVisibilityService($db))->getHiddenPrivatePensionAssetIds($familyId, null));
        $rows = array_values(array_filter(
            $stmt->fetchAll() ?: [],
            static fn (array $r): bool => !isset($hiddenPrivate[(int) $r['id']])
        ));
        return array_map(fn (array $r): array => $this->formatHoldingForPrompt($r), $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatHoldingForPrompt(array $row): array
    {
        $profile = [
            'key_persons'                       => [],
            'board_members'                     => [],
            'group_companies'                   => [],
            'macro_and_commodity_sensitivities' => [],
        ];
        if (is_string($row['search_profile_json'] ?? null) && trim($row['search_profile_json']) !== '') {
            $decoded = json_decode($row['search_profile_json'], true);
            if (is_array($decoded)) {
                $profile = array_merge($profile, $decoded);
            }
        }
        $status = strtoupper(trim((string) ($row['status'] ?? 'ACTIVE')));
        if (!in_array($status, ['ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST'], true)) {
            $status = 'ACTIVE';
        }
        return [
            'id'             => (int) $row['id'],
            'ticker'         => (string) ($row['ticker'] ?? ''),
            'name'           => (string) ($row['name'] ?? ''),
            'isin'           => (string) ($row['isin'] ?? ''),
            'asset_type'     => (string) ($row['asset_type'] ?? 'STOCK'),
            'status'         => $status,
            'country'        => (string) ($row['country'] ?? ''),
            'sector'         => (string) ($row['sector_name'] ?? ''),
            'search_profile' => $profile,
        ];
    }

    /**
     * @return array{mandatory_urls: list<array<string, mixed>>, macro_topics: list<array<string, mixed>>}
     */
    private function loadActiveSearchSources(int $familyId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, family_asset_id, source_type, label, value_url_or_topic
             FROM news_search_sources
             WHERE family_id = :fid AND is_active = 1
             ORDER BY id ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        $mandatoryUrls = [];
        $macroTopics = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $val = trim((string) ($r['value_url_or_topic'] ?? ''));
            if ($val === '') {
                continue;
            }
            $item = [
                'id'       => (int) $r['id'],
                'asset_id' => $r['family_asset_id'] !== null ? (int) $r['family_asset_id'] : null,
                'label'    => trim((string) ($r['label'] ?? '')),
                'value'    => $val,
            ];
            if (strtoupper((string) $r['source_type']) === 'MANDATORY_URL') {
                $mandatoryUrls[] = $item;
            } else {
                $macroTopics[] = $item;
            }
        }
        return ['mandatory_urls' => $mandatoryUrls, 'macro_topics' => $macroTopics];
    }

    /**
     * @param list<array<string, mixed>> $allMandatoryUrls
     * @param list<int> $batchAssetIds
     * @return list<array<string, mixed>>
     */
    private function collectMandatoryUrlsForBatch(array $allMandatoryUrls, array $batchAssetIds): array
    {
        $idSet = array_flip($batchAssetIds);
        $out = [];
        foreach ($allMandatoryUrls as $u) {
            $aid = $u['asset_id'];
            if ($aid === null || isset($idSet[$aid])) {
                $out[] = $u;
            }
        }
        return $out;
    }

    /**
     * @return array{by_id: array<int, int>, by_ticker: array<string, int>, by_name: array<string, int>}
     */
    private function loadValidAssetLookup(int $familyId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, parent_asset_id, ticker, name FROM family_assets WHERE family_id = :fid ORDER BY id ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        $rows = $stmt->fetchAll() ?: [];

        $parentMap = [];
        foreach ($rows as $r) {
            $parentMap[(int) $r['id']] = $r['parent_asset_id'] !== null ? (int) $r['parent_asset_id'] : null;
        }
        $resolveRoot = static function (int $id) use ($parentMap): int {
            $curr = $id;
            $visited = [];
            while (isset($parentMap[$curr]) && $parentMap[$curr] !== null && !isset($visited[$curr])) {
                $visited[$curr] = true;
                $next = $parentMap[$curr];
                if (!isset($parentMap[$next])) {
                    break;
                }
                $curr = $next;
            }
            return $curr;
        };

        $byId = [];
        $byTicker = [];
        $byName = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $rootId = $resolveRoot($id);
            $byId[$id] = $rootId;
            $tk = strtoupper(trim((string) ($r['ticker'] ?? '')));
            if ($tk !== '' && !isset($byTicker[$tk])) {
                $byTicker[$tk] = $rootId;
            }
            $nk = function_exists('mb_strtolower')
                ? mb_strtolower(trim((string) ($r['name'] ?? '')), 'UTF-8')
                : strtolower(trim((string) ($r['name'] ?? '')));
            if ($nk !== '' && !isset($byName[$nk])) {
                $byName[$nk] = $rootId;
            }
        }
        return ['by_id' => $byId, 'by_ticker' => $byTicker, 'by_name' => $byName];
    }

    /**
     * @param list<array<string, mixed>> $articles
     * @param array{by_id: array<int, int>, by_ticker: array<string, int>, by_name: array<string, int>} $validAssetMap
     * @return array{inserted: int, skipped_duplicates: int, filtered_noise: int, links_created: int, errors: list<string>}
     */
    private function persistArticles(
        int $familyId,
        array $articles,
        array $validAssetMap,
        bool $isMacroBatch,
        ?int $fallbackSingleAssetId,
        int $lookbackHours
    ): array {
        $db = $this->db();
        $inserted = 0;
        $skippedDuplicates = 0;
        $filteredNoise = 0;
        $linksCreated = 0;
        $errors = [];

        $checkStmt = $db->prepare('SELECT id FROM asset_news WHERE family_id = :fid AND url_hash = :hash LIMIT 1');
        $insertNewsStmt = $db->prepare(
            'INSERT INTO asset_news
               (family_id, url_hash, source_url, headline, news_summary, impact_analysis, overall_sentiment, published_at, created_at)
             VALUES
               (:fid, :hash, :url, :hl, :sum, :imp, :sent, :pub, :cat)'
        );
        $insertLinkStmt = $db->prepare(
            'INSERT INTO asset_news_links
               (family_id, news_id, family_asset_id, matched_entity_or_term, asset_impact_sentiment, asset_impact_note)
             VALUES
               (:fid, :nid, :aid, :ent, :sent, :note)'
        );

        foreach ($articles as $rawArticle) {
            if (!is_array($rawArticle)) {
                continue;
            }
            $a = [];
            foreach ($rawArticle as $k => $v) {
                if (is_string($k)) {
                    $a[strtolower(trim($k))] = $v;
                }
            }

            $headline = self::truncateUtf8(trim((string) ($a['headline'] ?? $a['title'] ?? '')), 300);
            $summary = trim((string) ($a['news_summary'] ?? $a['summary'] ?? ''));

            if (self::isNonNewsPlaceholder($headline, $summary)) {
                $filteredNoise++;
                continue;
            }

            $rawPublishedAt = $a['published_at'] ?? $a['published'] ?? $a['date'] ?? null;
            if (self::isArticleTooOld($rawPublishedAt, $lookbackHours)) {
                $filteredNoise++;
                continue;
            }

            $normalizedUrl = self::normalizeUrl((string) ($a['source_url'] ?? $a['url'] ?? $a['link'] ?? ''));
            if ($normalizedUrl === null) {
                $errors[] = 'Hoppade över artikel med ogiltig eller saknad HTTP/HTTPS-URL.';
                continue;
            }
            if ($headline === '' || $summary === '') {
                $errors[] = "Hoppade över artikel utan rubrik eller sammanfattning ({$normalizedUrl}).";
                continue;
            }

            $impactAnalysis = trim((string) ($a['impact_analysis'] ?? $a['impact'] ?? ''));
            $overallSentiment = self::normalizeSentiment($a['overall_sentiment'] ?? $a['sentiment'] ?? 'NEUTRAL');
            $publishedAt = self::normalizePublishedAt($rawPublishedAt);
            $urlHash = hash('sha256', $normalizedUrl);
            $storedUrl = self::truncateUtf8($normalizedUrl, 1000);

            $checkStmt->execute([':fid' => $familyId, ':hash' => $urlHash]);
            if ($checkStmt->fetchColumn() !== false) {
                $skippedDuplicates++;
                continue;
            }

            $rawLinks = $a['associated_assets'] ?? $a['associated_assets_json'] ?? $a['links'] ?? $a['assets'] ?? [];
            if (is_string($rawLinks)) {
                $decodedLinks = EntityDiscoveryService::parseJsonTolerant($rawLinks);
                $rawLinks = is_array($decodedLinks) ? $decodedLinks : [];
            }
            if (!is_array($rawLinks)) {
                $rawLinks = [];
            }

            $normalizedLinks = $this->normalizeArticleLinks(
                $rawLinks,
                $validAssetMap,
                $overallSentiment,
                $impactAnalysis,
                $isMacroBatch,
                $fallbackSingleAssetId
            );

            try {
                $db->beginTransaction();
                $insertNewsStmt->execute([
                    ':fid'  => $familyId,
                    ':hash' => $urlHash,
                    ':url'  => $storedUrl,
                    ':hl'   => $headline,
                    ':sum'  => $summary,
                    ':imp'  => $impactAnalysis !== '' ? $impactAnalysis : null,
                    ':sent' => $overallSentiment,
                    ':pub'  => $publishedAt,
                    ':cat'  => date('Y-m-d H:i:s'),
                ]);
                $newsId = (int) $db->lastInsertId();

                $createdForArticle = 0;
                foreach ($normalizedLinks as $lnk) {
                    $insertLinkStmt->execute([
                        ':fid'  => $familyId,
                        ':nid'  => $newsId,
                        ':aid'  => $lnk['asset_id'],
                        ':ent'  => $lnk['matched_entity_or_term'],
                        ':sent' => $lnk['asset_impact_sentiment'],
                        ':note' => $lnk['asset_impact_note'],
                    ]);
                    $createdForArticle++;
                }

                $db->commit();
                $inserted++;
                $linksCreated += $createdForArticle;
            } catch (PDOException $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                if ((string) $e->getCode() === '23000') {
                    $skippedDuplicates++;
                } else {
                    $errors[] = "Kunde inte spara artikel \"{$headline}\": " . $e->getMessage();
                }
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $errors[] = "Kunde inte spara artikel \"{$headline}\": " . $e->getMessage();
            }
        }

        return [
            'inserted'           => $inserted,
            'skipped_duplicates' => $skippedDuplicates,
            'filtered_noise'     => $filteredNoise,
            'links_created'      => $linksCreated,
            'errors'             => $errors,
        ];
    }

    /**
     * @param list<mixed> $rawLinks
     * @param array{by_id: array<int, int>, by_ticker: array<string, int>, by_name: array<string, int>} $validAssetMap
     * @return list<array{asset_id: ?int, matched_entity_or_term: ?string, asset_impact_sentiment: string, asset_impact_note: ?string}>
     */
    private function normalizeArticleLinks(
        array $rawLinks,
        array $validAssetMap,
        string $defaultSentiment,
        string $defaultImpactNote,
        bool $isMacroBatch,
        ?int $fallbackSingleAssetId
    ): array {
        $out = [];
        $seen = [];

        foreach ($rawLinks as $rawLnk) {
            if (!is_array($rawLnk)) {
                continue;
            }
            $l = [];
            foreach ($rawLnk as $k => $v) {
                if (is_string($k)) {
                    $l[strtolower(trim($k))] = $v;
                }
            }

            $resolvedAssetId = null;
            $rawAssetId = $l['asset_id'] ?? $l['family_asset_id'] ?? null;
            if ($rawAssetId !== null && $rawAssetId !== '' && is_numeric($rawAssetId) && (int) $rawAssetId > 0) {
                $candId = (int) $rawAssetId;
                if (isset($validAssetMap['by_id'][$candId])) {
                    $resolvedAssetId = $validAssetMap['by_id'][$candId];
                } else {
                    continue;
                }
            } elseif (isset($l['ticker']) && is_string($l['ticker']) && trim($l['ticker']) !== '') {
                $tk = strtoupper(trim($l['ticker']));
                if (isset($validAssetMap['by_ticker'][$tk])) {
                    $resolvedAssetId = $validAssetMap['by_ticker'][$tk];
                }
            } elseif (isset($l['asset_name']) && is_string($l['asset_name']) && trim($l['asset_name']) !== '') {
                $nk = function_exists('mb_strtolower')
                    ? mb_strtolower(trim($l['asset_name']), 'UTF-8')
                    : strtolower(trim($l['asset_name']));
                if (isset($validAssetMap['by_name'][$nk])) {
                    $resolvedAssetId = $validAssetMap['by_name'][$nk];
                }
            }

            $entity = self::truncateUtf8(trim((string) ($l['matched_entity_or_term'] ?? $l['matched_entity'] ?? $l['entity'] ?? '')), 160);
            $sentiment = self::normalizeSentiment($l['asset_impact_sentiment'] ?? $l['sentiment'] ?? $defaultSentiment);
            $note = trim((string) ($l['asset_impact_note'] ?? $l['impact_note'] ?? $l['note'] ?? ''));

            if ($resolvedAssetId === null && !$isMacroBatch && $entity === '') {
                continue;
            }
            $dedupeKey = ($resolvedAssetId === null ? 'MACRO' : (string) $resolvedAssetId) . '|' . strtolower($entity);
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $out[] = [
                'asset_id'               => $resolvedAssetId,
                'matched_entity_or_term' => $entity !== '' ? $entity : ($resolvedAssetId === null ? 'Makro' : null),
                'asset_impact_sentiment' => $sentiment,
                'asset_impact_note'      => $note !== '' ? $note : null,
            ];
        }

        if ($out === []) {
            if ($fallbackSingleAssetId !== null && isset($validAssetMap['by_id'][$fallbackSingleAssetId])) {
                $out[] = [
                    'asset_id'               => $validAssetMap['by_id'][$fallbackSingleAssetId],
                    'matched_entity_or_term' => null,
                    'asset_impact_sentiment' => $defaultSentiment,
                    'asset_impact_note'      => $defaultImpactNote !== '' ? $defaultImpactNote : null,
                ];
            } elseif ($isMacroBatch) {
                $out[] = [
                    'asset_id'               => null,
                    'matched_entity_or_term' => 'Makro',
                    'asset_impact_sentiment' => $defaultSentiment,
                    'asset_impact_note'      => $defaultImpactNote !== '' ? $defaultImpactNote : null,
                ];
            }
        }
        return $out;
    }

    private function encodeJson(mixed $data): string
    {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded !== false ? $encoded : '[]';
    }

    private static function truncateUtf8(string $text, int $maxChars): string
    {
        if ($text === '') {
            return '';
        }
        if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $maxChars) {
            return trim(mb_substr($text, 0, $maxChars, 'UTF-8'));
        }
        if (strlen($text) > $maxChars) {
            return trim(substr($text, 0, $maxChars));
        }
        return $text;
    }
}
