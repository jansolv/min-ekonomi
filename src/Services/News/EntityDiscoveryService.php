<?php

declare(strict_types=1);

namespace MinEkonomi\Services\News;

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Reports\ReportIngestionService;
use PDO;
use Throwable;

/**
 * Multi-tenant tjänst för entitets- och makrokänslighetsupptäckt (ENTITY_DISCOVERY).
 * Uppdaterar family_assets.search_profile_json för ACTIVE, INDIRECT_HOLDING och WATCHLIST STOCK-innehav.
 * Cachar aldrig en död PDO över MindStudio-anrop; skickar publika bolagsdata utan siffermaskering.
 */
final class EntityDiscoveryService
{
    public const DEFAULT_ENTITY_WORKFLOW = 'EntityDiscovery.flow';
    public const STALE_AFTER_DAYS = 90;

    /** @var list<string> */
    public const PROFILE_ARRAY_KEYS = [
        'key_persons',
        'board_members',
        'group_companies',
        'macro_and_commodity_sensitivities',
    ];

    /** @var list<string> */
    private const ENVELOPE_KEYS = [
        'search_profile_json',
        'search_profile',
        'profile',
        'output',
        'result',
        'data',
        'json',
        'text',
        'response',
    ];

    private ?PDO $injectedPdo;
    private MindStudioClient $mindStudio;

    public function __construct(
        ?PDO $pdo = null,
        ?MindStudioClient $mindStudio = null
    ) {
        $this->injectedPdo = $pdo;
        $this->mindStudio = $mindStudio ?? new MindStudioClient($pdo);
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

    /**
     * Uppdaterar saknade eller gamla (>90 dagar) sökprofiler för familjens aktier.
     *
     * @return array{
     *   checked: int,
     *   updated: int,
     *   skipped: int,
     *   failed: int,
     *   total_cost_usd: string,
     *   total_cost_sek: string,
     *   updated_assets: list<array<string, mixed>>,
     *   errors: list<array{asset_id: int, ticker: string, name: string, message: string}>
     * }
     */
    public function refreshStaleProfiles(
        int $familyId,
        ?int $assetId = null,
        bool $force = false,
        ?int $userId = null
    ): array {
        if ($familyId <= 0) {
            throw new NewsSweepException('INVALID_FAMILY_ID', 'Ogiltigt family_id.', 422);
        }

        $candidates = $this->loadCandidateStocks($familyId, $assetId);
        $workflow = MindStudioClient::resolveWorkflowName('entity_discovery', self::DEFAULT_ENTITY_WORKFLOW);

        $checked = count($candidates);
        $updated = 0;
        $skipped = 0;
        $failed = 0;
        $totalCostUsd = '0.000000';
        $totalCostSek = '0.00';
        $updatedAssets = [];
        $errors = [];

        $staleCutoffTs = time() - (self::STALE_AFTER_DAYS * 86400);

        foreach ($candidates as $asset) {
            $aid = (int) $asset['id'];
            $name = (string) ($asset['name'] ?? '');
            $ticker = (string) ($asset['ticker'] ?? '');
            $assetType = strtoupper(trim((string) ($asset['asset_type'] ?? '')));

            if ($assetType !== 'STOCK') {
                $skipped++;
                continue;
            }

            $shouldRefresh = $force || $assetId !== null || $this->isProfileStale(
                is_string($asset['search_profile_json'] ?? null) ? $asset['search_profile_json'] : null,
                is_string($asset['search_profile_updated_at'] ?? null) ? $asset['search_profile_updated_at'] : null,
                $staleCutoffTs
            );

            if (!$shouldRefresh) {
                $skipped++;
                continue;
            }

            try {
                $variables = [
                    'company_name' => $name,
                    'ticker'       => $ticker,
                    'isin'         => (string) ($asset['isin'] ?? ''),
                    'country'      => (string) ($asset['country'] ?? ''),
                ];

                $msResp = $this->mindStudio->runWorkflow(
                    $familyId,
                    $userId !== null && $userId > 0 ? $userId : null,
                    'entity',
                    $workflow,
                    'ENTITY_DISCOVERY',
                    $variables,
                    true,
                    false
                );

                $parsedProfile = $this->extractAndValidateProfile($msResp['result']);
                $mergedProfile = $this->mergeWithManualProfileFields(
                    $parsedProfile,
                    is_string($asset['search_profile_json'] ?? null) ? $asset['search_profile_json'] : null
                );

                $encodedProfile = json_encode($mergedProfile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($encodedProfile === false) {
                    throw new NewsSweepException(
                        'PROFILE_ENCODE_ERROR',
                        "Kunde inte serialisera search_profile_json för {$name}.",
                        500
                    );
                }

                $db = $this->db();
                $upd = $db->prepare(
                    'UPDATE family_assets
                     SET search_profile_json = :sp_json,
                         search_profile_updated_at = :sp_updated_at
                     WHERE id = :sp_aid AND family_id = :sp_fid'
                );
                $upd->execute([
                    ':sp_json'       => $encodedProfile,
                    ':sp_updated_at' => date('Y-m-d H:i:s'),
                    ':sp_aid'        => $aid,
                    ':sp_fid'        => $familyId,
                ]);

                $usage = is_array($msResp['usage'] ?? null) ? $msResp['usage'] : [];
                $costUsd = (string) ($usage['cost_usd'] ?? $msResp['cost_usd'] ?? '0.000000');
                $costSek = (string) ($usage['cost_sek'] ?? '0.00');
                $totalCostUsd = DecimalMath::add($totalCostUsd, $costUsd, 6);
                $totalCostSek = DecimalMath::add($totalCostSek, $costSek, 2);

                $updated++;
                $updatedAssets[] = [
                    'asset_id' => $aid,
                    'ticker'   => $ticker,
                    'name'     => $name,
                    'cost_usd' => $costUsd,
                    'cost_sek' => $costSek,
                    'model'    => (string) ($msResp['model_name'] ?? ''),
                    'counts'   => [
                        'key_persons'                       => count($mergedProfile['key_persons']),
                        'board_members'                     => count($mergedProfile['board_members']),
                        'group_companies'                   => count($mergedProfile['group_companies']),
                        'macro_and_commodity_sensitivities' => count($mergedProfile['macro_and_commodity_sensitivities']),
                    ],
                ];
            } catch (Throwable $e) {
                $failed++;
                $errors[] = [
                    'asset_id' => $aid,
                    'ticker'   => $ticker,
                    'name'     => $name,
                    'message'  => $e->getMessage(),
                ];
            }
        }

        return [
            'checked'        => $checked,
            'updated'        => $updated,
            'skipped'        => $skipped,
            'failed'         => $failed,
            'total_cost_usd' => $totalCostUsd,
            'total_cost_sek' => $totalCostSek,
            'updated_assets' => $updatedAssets,
            'errors'         => $errors,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadCandidateStocks(int $familyId, ?int $assetId): array
    {
        $db = $this->db();

        if ($assetId !== null) {
            if ($assetId <= 0) {
                throw new NewsSweepException('INVALID_ASSET_ID', 'Ogiltigt asset_id.', 422);
            }
            $stmt = $db->prepare(
                'SELECT id, isin, ticker, name, asset_type, country, status,
                        search_profile_json, search_profile_updated_at
                 FROM family_assets
                 WHERE id = :aid AND family_id = :fid
                 LIMIT 1'
            );
            $stmt->execute([':aid' => $assetId, ':fid' => $familyId]);
            $row = $stmt->fetch();
            if (!is_array($row)) {
                throw new NewsSweepException('ASSET_NOT_FOUND', 'Vald tillgång hittades inte i din familj.', 404);
            }
            return [$row];
        }

        $stmt = $db->prepare(
            "SELECT id, isin, ticker, name, asset_type, country, status,
                    search_profile_json, search_profile_updated_at
             FROM family_assets
             WHERE family_id = :fid
               AND parent_asset_id IS NULL
               AND asset_type = 'STOCK'
               AND status IN ('ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST')
             ORDER BY CASE status WHEN 'ACTIVE' THEN 1 WHEN 'INDIRECT_HOLDING' THEN 2 WHEN 'WATCHLIST' THEN 3 ELSE 4 END ASC,
                      name ASC"
        );
        $stmt->execute([':fid' => $familyId]);
        return $stmt->fetchAll() ?: [];
    }

    private function isProfileStale(?string $profileJson, ?string $updatedAt, int $staleCutoffTs): bool
    {
        if ($profileJson === null || trim($profileJson) === '') {
            return true;
        }
        $decoded = json_decode($profileJson, true);
        if (!is_array($decoded)) {
            return true;
        }

        $hasAnyEntry = false;
        foreach (self::PROFILE_ARRAY_KEYS as $k) {
            if (isset($decoded[$k]) && is_array($decoded[$k]) && $decoded[$k] !== []) {
                $hasAnyEntry = true;
                break;
            }
        }
        if (!$hasAnyEntry) {
            return true;
        }
        if ($updatedAt === null || trim($updatedAt) === '') {
            return true;
        }
        $ts = strtotime($updatedAt);
        if ($ts === false) {
            return true;
        }
        return $ts < $staleCutoffTs;
    }

    /**
     * @return array{
     *   key_persons: list<string>,
     *   board_members: list<string>,
     *   group_companies: list<string>,
     *   macro_and_commodity_sensitivities: list<string>
     * }
     */
    public function extractAndValidateProfile(mixed $rawResult): array
    {
        $unwrapped = self::unwrapJsonObject($rawResult, self::ENVELOPE_KEYS, 0);
        if (!is_array($unwrapped)) {
            throw new NewsSweepException(
                'INVALID_ENTITY_PROFILE',
                'MindStudio returnerade ingen giltig JSON-struktur för search_profile_json.',
                502
            );
        }

        $lowerMap = [];
        foreach ($unwrapped as $k => $v) {
            if (is_string($k)) {
                $lowerMap[strtolower(trim($k))] = $v;
            }
        }

        $keyAliases = [
            'key_persons'                       => ['key_persons', 'key_people', 'executives', 'management', 'nyckelpersoner'],
            'board_members'                     => ['board_members', 'board', 'directors', 'styrelse', 'styrelseledamoter'],
            'group_companies'                   => ['group_companies', 'subsidiaries', 'brands', 'divisions', 'koncernbolag', 'dotterbolag'],
            'macro_and_commodity_sensitivities' => ['macro_and_commodity_sensitivities', 'macro_sensitivities', 'commodity_sensitivities', 'macro_factors', 'makrofaktorer'],
        ];

        $profile = [];
        $foundKeys = 0;

        foreach (self::PROFILE_ARRAY_KEYS as $canonicalKey) {
            $rawList = null;
            foreach ($keyAliases[$canonicalKey] as $alias) {
                if (array_key_exists($alias, $lowerMap)) {
                    $rawList = $lowerMap[$alias];
                    $foundKeys++;
                    break;
                }
            }
            $profile[$canonicalKey] = self::sanitizeStringList($rawList, 30, 160);
        }

        if ($foundKeys === 0) {
            throw new NewsSweepException(
                'INVALID_ENTITY_PROFILE',
                'MindStudio-svaret saknade förväntade sökprofilsfält (key_persons, board_members, group_companies, macro_and_commodity_sensitivities).',
                502
            );
        }

        return $profile;
    }

    /**
     * @param array<string, list<string>> $newProfile
     * @return array<string, mixed>
     */
    private function mergeWithManualProfileFields(array $newProfile, ?string $existingRawJson): array
    {
        if ($existingRawJson === null || trim($existingRawJson) === '') {
            return $newProfile;
        }
        $existing = json_decode($existingRawJson, true);
        if (!is_array($existing)) {
            return $newProfile;
        }
        foreach (['custom_keywords', 'news_urls'] as $manualKey) {
            if (isset($existing[$manualKey]) && (is_array($existing[$manualKey]) || is_string($existing[$manualKey]))) {
                $clean = self::sanitizeStringList($existing[$manualKey], 30, 300);
                if ($clean !== []) {
                    $newProfile[$manualKey] = $clean;
                }
            }
        }
        return $newProfile;
    }

    /**
     * @param list<string> $preferredKeys
     * @return ?array<string, mixed>
     */
    public static function unwrapJsonObject(mixed $raw, array $preferredKeys, int $depth = 0): ?array
    {
        if ($depth > 4 || $raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $decoded = self::parseJsonTolerant($raw);
            return is_array($decoded) ? self::unwrapJsonObject($decoded, $preferredKeys, $depth + 1) : null;
        }
        if (!is_array($raw)) {
            return null;
        }

        foreach ($raw as $k => $_) {
            if (is_string($k) && in_array(strtolower(trim($k)), self::PROFILE_ARRAY_KEYS, true)) {
                return $raw;
            }
        }

        $lowerLookup = [];
        foreach ($raw as $k => $v) {
            if (is_string($k)) {
                $lowerLookup[strtolower(trim($k))] = $v;
            }
        }

        foreach ($preferredKeys as $pk) {
            $lk = strtolower($pk);
            if (array_key_exists($lk, $lowerLookup)) {
                $inner = self::unwrapJsonObject($lowerLookup[$lk], $preferredKeys, $depth + 1);
                if (is_array($inner)) {
                    return $inner;
                }
            }
        }

        if (count($raw) === 1) {
            $onlyVal = reset($raw);
            $inner = self::unwrapJsonObject($onlyVal, $preferredKeys, $depth + 1);
            if (is_array($inner)) {
                return $inner;
            }
        }

        return $raw;
    }

    public static function parseJsonTolerant(string $raw): mixed
    {
        $sanitized = ReportIngestionService::sanitizeRawJsonString($raw);
        if ($sanitized === '') {
            return null;
        }
        $decoded = json_decode($sanitized, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $firstObj = strpos($sanitized, '{');
        $firstArr = strpos($sanitized, '[');
        $start = null;
        $endChar = null;
        if ($firstObj !== false && ($firstArr === false || $firstObj < $firstArr)) {
            $start = $firstObj;
            $endChar = '}';
        } elseif ($firstArr !== false) {
            $start = $firstArr;
            $endChar = ']';
        }

        if ($start !== null && $endChar !== null) {
            $end = strrpos($sanitized, $endChar);
            if ($end !== false && $end > $start) {
                $slice = substr($sanitized, $start, $end - $start + 1);
                $d = json_decode($slice, true);
                if (is_array($d)) {
                    return $d;
                }
                $d2 = json_decode(ReportIngestionService::sanitizeRawJsonString($slice), true);
                if (is_array($d2)) {
                    return $d2;
                }
            }
        }
        return null;
    }

    /**
     * @return list<string>
     */
    public static function sanitizeStringList(mixed $raw, int $maxItems = 30, int $maxLength = 160): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/\s*[,;\n]+\s*/u', trim($raw)) ?: [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $seen = [];
        $out = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $item = (string) ($item['name'] ?? $item['label'] ?? $item['value'] ?? '');
            } elseif (!is_scalar($item)) {
                continue;
            }
            $clean = trim((string) preg_replace('/\s+/u', ' ', (string) $item));
            if ($clean === '') {
                continue;
            }
            if (function_exists('mb_strlen') && mb_strlen($clean, 'UTF-8') > $maxLength) {
                $clean = trim(mb_substr($clean, 0, $maxLength, 'UTF-8'));
            } elseif (strlen($clean) > $maxLength) {
                $clean = trim(substr($clean, 0, $maxLength));
            }
            $dedupeKey = function_exists('mb_strtolower') ? mb_strtolower($clean, 'UTF-8') : strtolower($clean);
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;
            $out[] = $clean;
            if (count($out) >= $maxItems) {
                break;
            }
        }
        return $out;
    }
}
