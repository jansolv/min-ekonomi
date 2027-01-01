<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;

/**
 * SYSTEM_ADMIN-tjänst för att hantera globala systemmallar (`family_id IS NULL`)
 * samt befordra verifierade familjeprofiler till globala mallar utan att exponera
 * familjers privata transaktioner, konton eller kontonummer.
 */
final class GlobalImportProfileService
{
    /** Familjespecifika/känsliga nycklar som alltid rensas bort rekursivt före globalt sparande */
    private const FORBIDDEN_GLOBAL_KEYS = [
        'account_id',
        'default_account_id',
        'detected_placeholder',
        'family_id',
        'user_id',
        'account_number',
        'raw_identifier',
        'bidx',
        'account_number_bidx',
        'account_number_enc',
        'account_number_masked',
        'created_by_user_id',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Returnerar globala mallar + teknisk strukturmetadata för verifierade familjeprofiler
     * som kan befordras till globala mallar (aldrig family_id, kontonamn, kontonummer eller default_account_id).
     *
     * @return array{
     *   global_profiles: list<array<string, mixed>>,
     *   promotable_family_profiles: list<array<string, mixed>>
     * }
     */
    public function listDashboard(TenantContext $ctx): array
    {
        $this->assertSystemAdmin($ctx);

        // 1. Globala systemmallar (inkl. aggregerat antal familjer med matchande/liknande mall)
        $globalStmt = $this->pdo->query(
            'SELECT g.id, g.source_name, g.file_kind, g.target_domain, g.format_fingerprint,
                    g.profile_json, g.is_verified, g.last_used_at, g.created_at, g.updated_at,
                    (SELECT COUNT(DISTINCT fp.family_id)
                     FROM import_profiles fp
                     WHERE fp.family_id IS NOT NULL
                       AND fp.format_fingerprint = g.format_fingerprint
                       AND fp.file_kind = g.file_kind) AS matching_families_count
             FROM import_profiles g
             WHERE g.family_id IS NULL
             ORDER BY g.is_verified DESC, g.source_name ASC, g.file_kind ASC, g.id ASC'
        );

        $globalByFp = [];
        $globalProfiles = [];
        foreach ($globalStmt->fetchAll() as $row) {
            $decoded = is_string($row['profile_json']) ? json_decode($row['profile_json'], true) : $row['profile_json'];
            $pJson = is_array($decoded) ? $decoded : [];
            $fp = (string) $row['format_fingerprint'];
            $fk = (string) $row['file_kind'];

            $item = [
                'id'                      => (int) $row['id'],
                'source_name'             => (string) $row['source_name'],
                'file_kind'               => $fk,
                'target_domain'           => (string) $row['target_domain'],
                'format_fingerprint'      => $fp,
                'profile_json'            => $pJson,
                'type_mappings'           => ImportPrimitiveRegistry::listForProfileAnonymized($this->pdo, (int) $row['id']),
                'is_verified'             => (int) $row['is_verified'] === 1,
                'matching_families_count' => (int) ($row['matching_families_count'] ?? 0),
                'last_used_at'            => $row['last_used_at'] !== null ? (string) $row['last_used_at'] : null,
                'created_at'              => (string) ($row['created_at'] ?? ''),
                'updated_at'              => (string) ($row['updated_at'] ?? ''),
            ];
            $item['type_mappings_count'] = count($item['type_mappings']);
            $globalProfiles[] = $item;
            $globalByFp[$fk . '|' . $fp] = $item;
        }

        // 2. Verifierade familjeprofiler — strikt enbart teknisk strukturmetadata (NO family_id / account info)
        $famStmt = $this->pdo->query(
            'SELECT id, source_name, file_kind, target_domain, format_fingerprint,
                    profile_json, last_used_at, created_at
             FROM import_profiles
             WHERE family_id IS NOT NULL AND is_verified = 1
             ORDER BY last_used_at DESC, id DESC'
        );

        $promotable = [];
        foreach ($famStmt->fetchAll() as $row) {
            $decoded = is_string($row['profile_json']) ? json_decode($row['profile_json'], true) : $row['profile_json'];
            $rawJson = is_array($decoded) ? $decoded : [];
            $sanitized = $this->sanitizeProfileForGlobal(
                (string) $row['source_name'],
                $rawJson,
                (string) $row['file_kind'],
                (string) $row['target_domain']
            );
            $fk = (string) $row['file_kind'];
            $fp = (string) $row['format_fingerprint'];
            $gKey = $fk . '|' . $fp;
            $existingGlobal = $globalByFp[$gKey] ?? null;

            $differs = false;
            if ($existingGlobal !== null) {
                $existingClean = $this->sanitizeProfileForGlobal(
                    $existingGlobal['source_name'],
                    $existingGlobal['profile_json'],
                    $existingGlobal['file_kind'],
                    $existingGlobal['target_domain']
                );
                $differs = (
                    $sanitized['profile_json'] != $existingClean['profile_json']
                    || (string) $row['target_domain'] !== $existingGlobal['target_domain']
                );
            }

            $typeMappings = ImportPrimitiveRegistry::listForProfileAnonymized($this->pdo, (int) $row['id']);
            $promotable[] = [
                'id'                     => (int) $row['id'],
                'source_name'            => $sanitized['source_name'],
                'file_kind'              => $fk,
                'target_domain'          => (string) $row['target_domain'],
                'format_fingerprint'     => $fp,
                'sanitized_profile_json' => $sanitized['profile_json'],
                'type_mappings'          => $typeMappings,
                'type_mappings_count'    => count($typeMappings),
                'has_global_match'       => $existingGlobal !== null,
                'global_profile_id'      => $existingGlobal !== null ? (int) $existingGlobal['id'] : null,
                'global_source_name'     => $existingGlobal !== null ? (string) $existingGlobal['source_name'] : null,
                'differs_from_global'    => $differs,
                'last_used_at'           => $row['last_used_at'] !== null ? (string) $row['last_used_at'] : null,
                'created_at'             => (string) ($row['created_at'] ?? ''),
            ];
        }

        return [
            'global_profiles'            => $globalProfiles,
            'promotable_family_profiles' => $promotable,
        ];
    }

    /**
     * Befordrar en verifierad familjeprofil (`family_id IS NOT NULL AND is_verified = 1`)
     * till en global systemmall (`family_id IS NULL`, `default_account_id IS NULL`).
     *
     * Skyddar mot MySQL NULL-dubbletter via transaktionell uppslagning (FOR UPDATE på MySQL).
     *
     * @param array<string, mixed> $options
     *   - source_name: ?string (valfri justering av globalt visningsnamn)
     *   - target_domain: ?string
     *   - profile_json: ?array<string, mixed> (valfri justering före sanitisering)
     *   - overwrite: bool (default false)
     *   - delete_source_family_profile: bool (default false)
     * @return array<string, mixed>
     */
    public function promoteFamilyProfile(TenantContext $ctx, int $sourceProfileId, array $options = []): array
    {
        $this->assertSystemAdmin($ctx);

        if ($sourceProfileId <= 0) {
            throw new InvalidArgumentException('Ogiltigt källprofil-ID.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, family_id, source_name, file_kind, target_domain, format_fingerprint, profile_json, is_verified
             FROM import_profiles
             WHERE id = :id AND family_id IS NOT NULL AND is_verified = 1
             LIMIT 1'
        );
        $stmt->execute([':id' => $sourceProfileId]);
        $src = $stmt->fetch();
        if (!is_array($src)) {
            throw new RuntimeException('Källprofilen hittades inte, är redan global eller är inte verifierad.');
        }

        $decoded = is_string($src['profile_json']) ? json_decode($src['profile_json'], true) : $src['profile_json'];
        $baseJson = is_array($decoded) ? $decoded : [];

        $overrideSourceName = isset($options['source_name']) && is_string($options['source_name']) && trim($options['source_name']) !== ''
            ? trim($options['source_name'])
            : (string) $src['source_name'];
        $overrideDomain = isset($options['target_domain']) && is_string($options['target_domain']) && trim($options['target_domain']) !== ''
            ? strtoupper(trim($options['target_domain']))
            : (string) $src['target_domain'];
        if (!in_array($overrideDomain, ImportProfileMatcher::VALID_DOMAINS, true)) {
            throw new InvalidArgumentException('Ogiltig måldomän (target_domain).');
        }

        $overrideJson = is_array($options['profile_json'] ?? null) ? $options['profile_json'] : $baseJson;
        $fileKind = strtoupper((string) $src['file_kind']);
        if (!in_array($fileKind, ImportProfileMatcher::VALID_FILE_KINDS, true)) {
            throw new InvalidArgumentException('Ogiltig filtyp (file_kind).');
        }

        $sanitized = $this->sanitizeProfileForGlobal($overrideSourceName, $overrideJson, $fileKind, $overrideDomain);
        $cleanName = $sanitized['source_name'];
        $cleanJson = $sanitized['profile_json'];

        if (DocumentTemplateService::isDocumentBlueprintProfile($cleanJson, $fileKind)) {
            $fingerprint = (string) ($cleanJson['format_fingerprint'] ?? DocumentTemplateService::computeBlueprintFingerprint(
                $cleanName,
                $overrideDomain,
                (string) ($cleanJson['template_name'] ?? $cleanName)
            ));
        } else {
            $headers = is_array($cleanJson['expected_headers'] ?? null) ? $cleanJson['expected_headers'] : [];
            $fingerprint = $headers !== []
                ? ImportProfileMatcher::computeFingerprint($fileKind, $headers, (string) ($cleanJson['structure_marker'] ?? ''))
                : (string) $src['format_fingerprint'];
        }

        $overwrite = !empty($options['overwrite']);
        $mergeOnExists = !empty($options['merge_on_exists']);
        $deleteSource = !empty($options['delete_source_family_profile']);
        $srcFamilyId = (int) $src['family_id'];

        $result = $this->upsertGlobalProfileTransactional(
            $ctx,
            $cleanName,
            $fileKind,
            $overrideDomain,
            $fingerprint,
            $cleanJson,
            $overwrite,
            $deleteSource ? $sourceProfileId : null,
            $mergeOnExists
        );

        if (!empty($result['conflict'])) {
            return $result;
        }

        // Befordra/slå ihop verifierade typmappningar (strippade från PII och family_id)
        $globalProfileId = (int) ($result['profile']['id'] ?? 0);
        $promotedMappingsCount = 0;
        if ($globalProfileId > 0 && \MinEkonomi\Services\Investments\CorporateActionEngine::hasTable($this->pdo, 'import_type_mappings')) {
            $mStmt = $this->pdo->prepare(
                "SELECT raw_type_normalized, raw_type_sample, primitive_code, confidence, ai_reason
                 FROM import_type_mappings
                 WHERE family_id = :fid
                   AND (profile_id = :pid OR profile_id IS NULL)
                   AND source IN ('AI_CONFIRMED', 'USER_MANUAL')"
            );
            $mStmt->execute([
                ':fid' => $srcFamilyId,
                ':pid' => $sourceProfileId,
            ]);
            $toPromote = [];
            foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                $sample = mb_substr(trim(PiiScrubber::scrubString((string) ($mr['raw_type_sample'] ?? ''))), 0, 120);
                if ($sample === '') {
                    continue;
                }
                $toPromote[] = [
                    'raw_type_sample' => $sample,
                    'primitive_code'  => (string) ($mr['primitive_code'] ?? ''),
                    'source'          => 'PROMOTED_GLOBAL',
                    'confidence'      => (int) ($mr['confidence'] ?? 100),
                    'ai_reason'       => $mr['ai_reason'] !== null
                        ? mb_substr(PiiScrubber::scrubString((string) $mr['ai_reason']), 0, 255)
                        : 'Befordrad från verifierad familjemall',
                ];
            }
            if ($toPromote !== []) {
                $promotedMappingsCount = ImportPrimitiveRegistry::saveMappings(
                    $this->pdo,
                    null,
                    $globalProfileId,
                    $toPromote
                );
            }
            $result['profile']['type_mappings'] = ImportPrimitiveRegistry::listForProfileAnonymized($this->pdo, $globalProfileId);
            $result['profile']['type_mappings_count'] = count($result['profile']['type_mappings']);
        }

        $result['promoted_type_mappings_count'] = $promotedMappingsCount;
        $result['merged_into_existing'] = (($result['action'] ?? '') === 'MERGED');

        if ($result['merged_into_existing']) {
            Auth::auditLog(
                null,
                $ctx->userId,
                TenantContext::ROLE_SYSTEM_ADMIN,
                'GLOBAL_IMPORT_PROFILE_PROMOTED',
                'import_profile',
                (string) $globalProfileId,
                [
                    'source_name'                  => $cleanName,
                    'format_fingerprint'           => $fingerprint,
                    'merged_into_existing'         => true,
                    'promoted_type_mappings_count' => $promotedMappingsCount,
                ]
            );
        }

        return $result;
    }

    /**
     * Importerar en global systemmall från JSON-data (t.ex. flytt mellan miljöer).
     *
     * @param array<string, mixed> $templateData
     * @return array<string, mixed>
     */
    public function importGlobalJson(TenantContext $ctx, array $templateData, bool $overwrite = false): array
    {
        $this->assertSystemAdmin($ctx);

        $sourceName = trim((string) ($templateData['source_name'] ?? ''));
        if ($sourceName === '') {
            throw new InvalidArgumentException('source_name saknas i JSON-mallen.');
        }

        $fileKind = strtoupper(trim((string) ($templateData['file_kind'] ?? '')));
        if (!in_array($fileKind, ImportProfileMatcher::VALID_FILE_KINDS, true)) {
            throw new InvalidArgumentException('Ogiltig eller saknad file_kind (använd CSV, XLSX, PDF_TEXT, PDF_AI eller OCR_VISION).');
        }

        $targetDomain = strtoupper(trim((string) ($templateData['target_domain'] ?? '')));
        if (!in_array($targetDomain, ImportProfileMatcher::VALID_DOMAINS, true)) {
            throw new InvalidArgumentException('Ogiltig eller saknad target_domain.');
        }

        $rawProfileJson = $templateData['profile_json'] ?? null;
        if (!is_array($rawProfileJson)) {
            throw new InvalidArgumentException('profile_json måste vara ett JSON-objekt.');
        }

        $sanitized = $this->sanitizeProfileForGlobal($sourceName, $rawProfileJson, $fileKind, $targetDomain);
        $cleanName = $sanitized['source_name'];
        $cleanJson = $sanitized['profile_json'];

        if (DocumentTemplateService::isDocumentBlueprintProfile($cleanJson, $fileKind)) {
            $fingerprint = (string) ($cleanJson['format_fingerprint'] ?? DocumentTemplateService::computeBlueprintFingerprint(
                $cleanName,
                $targetDomain,
                (string) ($cleanJson['template_name'] ?? $cleanName)
            ));
        } else {
            $headers = is_array($cleanJson['expected_headers'] ?? null) ? $cleanJson['expected_headers'] : [];
            if ($headers === [] && isset($templateData['format_fingerprint']) && preg_match('/^[a-f0-9]{64}$/i', (string) $templateData['format_fingerprint']) === 1) {
                $fingerprint = strtolower((string) $templateData['format_fingerprint']);
            } else {
                if ($headers === []) {
                    throw new InvalidArgumentException('Mallen saknar expected_headers för att beräkna format_fingerprint.');
                }
                $fingerprint = ImportProfileMatcher::computeFingerprint($fileKind, $headers, (string) ($cleanJson['structure_marker'] ?? ''));
            }
        }

        return $this->upsertGlobalProfileTransactional(
            $ctx,
            $cleanName,
            $fileKind,
            $targetDomain,
            $fingerprint,
            $cleanJson,
            $overwrite,
            null
        );
    }

    /**
     * Uppdaterar en befintlig global systemmall (`family_id IS NULL`).
     *
     * @param array<string, mixed> $updates
     * @return array<string, mixed>
     */
    public function updateGlobalProfile(TenantContext $ctx, int $profileId, array $updates): array
    {
        $this->assertSystemAdmin($ctx);

        if ($profileId <= 0) {
            throw new InvalidArgumentException('Ogiltigt profil-ID.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, source_name, file_kind, target_domain, format_fingerprint, profile_json, is_verified
             FROM import_profiles
             WHERE id = :id AND family_id IS NULL
             LIMIT 1'
        );
        $stmt->execute([':id' => $profileId]);
        $existing = $stmt->fetch();
        if (!is_array($existing)) {
            throw new RuntimeException('Den globala importmallen hittades inte.');
        }

        $existingJson = is_string($existing['profile_json']) ? json_decode($existing['profile_json'], true) : $existing['profile_json'];
        $existingJson = is_array($existingJson) ? $existingJson : [];

        $newName = array_key_exists('source_name', $updates)
            ? trim((string) $updates['source_name'])
            : (string) $existing['source_name'];
        if ($newName === '') {
            throw new InvalidArgumentException('Källnamn (source_name) får inte vara tomt.');
        }

        $newDomain = array_key_exists('target_domain', $updates)
            ? strtoupper(trim((string) $updates['target_domain']))
            : (string) $existing['target_domain'];
        if (!in_array($newDomain, ImportProfileMatcher::VALID_DOMAINS, true)) {
            throw new InvalidArgumentException('Ogiltig måldomän (target_domain).');
        }

        $newVerified = array_key_exists('is_verified', $updates)
            ? (!empty($updates['is_verified']) ? 1 : 0)
            : (int) $existing['is_verified'];

        $rawJson = array_key_exists('profile_json', $updates) && is_array($updates['profile_json'])
            ? $updates['profile_json']
            : $existingJson;

        $fileKind = (string) $existing['file_kind'];
        $sanitized = $this->sanitizeProfileForGlobal($newName, $rawJson, $fileKind, $newDomain);
        $cleanName = $sanitized['source_name'];
        $cleanJson = $sanitized['profile_json'];

        if (DocumentTemplateService::isDocumentBlueprintProfile($cleanJson, $fileKind)) {
            $newFp = (string) ($cleanJson['format_fingerprint'] ?? DocumentTemplateService::computeBlueprintFingerprint(
                $cleanName,
                $newDomain,
                (string) ($cleanJson['template_name'] ?? $cleanName)
            ));
        } else {
            $headers = is_array($cleanJson['expected_headers'] ?? null) ? $cleanJson['expected_headers'] : [];
            $newFp = $headers !== []
                ? ImportProfileMatcher::computeFingerprint($fileKind, $headers, (string) ($cleanJson['structure_marker'] ?? ''))
                : (string) $existing['format_fingerprint'];
        }

        $encoded = json_encode($cleanJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            throw new RuntimeException('Kunde inte JSON-koda profile_json.');
        }

        Database::transaction(function () use ($profileId, $newFp, $cleanName, $newDomain, $newVerified, $encoded): void {
            $dupStmt = $this->pdo->prepare(
                'SELECT id FROM import_profiles
                 WHERE family_id IS NULL AND format_fingerprint = :fp AND id <> :id
                 LIMIT 1' . $this->forUpdateSuffix()
            );
            $dupStmt->execute([':fp' => $newFp, ':id' => $profileId]);
            if ($dupStmt->fetch() !== false) {
                throw new RuntimeException('En annan global importmall har redan samma format_fingerprint.');
            }

            $this->pdo->prepare(
                'UPDATE import_profiles
                 SET source_name = :src,
                     target_domain = :dom,
                     format_fingerprint = :fp,
                     profile_json = :pjson,
                     default_account_id = NULL,
                     is_verified = :ver
                 WHERE id = :id AND family_id IS NULL'
            )->execute([
                ':src'   => $cleanName,
                ':dom'   => $newDomain,
                ':fp'    => $newFp,
                ':pjson' => $encoded,
                ':ver'   => $newVerified,
                ':id'    => $profileId,
            ]);
        });

        Auth::auditLog(
            null,
            $ctx->userId,
            TenantContext::ROLE_SYSTEM_ADMIN,
            'GLOBAL_IMPORT_PROFILE_UPDATED',
            'import_profile',
            (string) $profileId,
            [
                'source_name'        => $cleanName,
                'file_kind'          => $fileKind,
                'target_domain'      => $newDomain,
                'format_fingerprint' => $newFp,
                'is_verified'        => $newVerified === 1,
            ]
        );

        return $this->fetchGlobalProfile($profileId);
    }

    /**
     * Raderar en global systemmall (`family_id IS NULL`). Historiska batchers `import_profile_id`
     * sätts säkert till NULL via FK (ON DELETE SET NULL).
     *
     * @return array<string, mixed>
     */
    public function deleteGlobalProfile(TenantContext $ctx, int $profileId): array
    {
        $this->assertSystemAdmin($ctx);

        if ($profileId <= 0) {
            throw new InvalidArgumentException('Ogiltigt profil-ID.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, source_name, file_kind, format_fingerprint
             FROM import_profiles
             WHERE id = :id AND family_id IS NULL
             LIMIT 1'
        );
        $stmt->execute([':id' => $profileId]);
        $existing = $stmt->fetch();
        if (!is_array($existing)) {
            throw new RuntimeException('Den globala importmallen hittades inte.');
        }

        $this->pdo->prepare('DELETE FROM import_profiles WHERE id = :id AND family_id IS NULL')
            ->execute([':id' => $profileId]);

        Auth::auditLog(
            null,
            $ctx->userId,
            TenantContext::ROLE_SYSTEM_ADMIN,
            'GLOBAL_IMPORT_PROFILE_DELETED',
            'import_profile',
            (string) $profileId,
            [
                'source_name'        => (string) $existing['source_name'],
                'file_kind'          => (string) $existing['file_kind'],
                'format_fingerprint' => (string) $existing['format_fingerprint'],
            ]
        );

        return [
            'deleted'            => true,
            'id'                 => $profileId,
            'source_name'        => (string) $existing['source_name'],
            'format_fingerprint' => (string) $existing['format_fingerprint'],
        ];
    }

    /**
     * Sanitiserar source_name och profile_json strikt före global publicering.
     * Tar bort alla familjespecifika nycklar och tvättar all text med PiiScrubber.
     *
     * @param array<string, mixed> $profileJson
     * @return array{source_name: string, profile_json: array<string, mixed>}
     */
    public function sanitizeProfileForGlobal(
        string $sourceName,
        array $profileJson,
        string $fileKind = 'CSV',
        ?string $targetDomain = null
    ): array {
        $cleanName = mb_substr(trim(PiiScrubber::scrubString($sourceName)), 0, 80);
        if ($cleanName === '') {
            $cleanName = 'Global importmall';
        }

        $stripped = $this->stripForbiddenKeysRecursive($profileJson);
        if (DocumentTemplateService::isDocumentBlueprintProfile($stripped, $fileKind)) {
            $bp = DocumentTemplateService::sanitizeBlueprint($stripped, $cleanName, $targetDomain);
            return [
                'source_name'  => (string) $bp['source_name'],
                'profile_json' => $bp,
            ];
        }

        $out = [];

        if (isset($stripped['adapter']) && is_string($stripped['adapter']) && trim($stripped['adapter']) !== '') {
            $out['adapter'] = mb_substr(strtoupper(trim($stripped['adapter'])), 0, 40);
        }

        if (isset($stripped['structure_marker']) && is_string($stripped['structure_marker'])) {
            $marker = trim(PiiScrubber::scrubString($stripped['structure_marker']));
            if ($marker !== '') {
                $out['structure_marker'] = mb_substr($marker, 0, 120);
            }
        }

        $out['header_row_index'] = isset($stripped['header_row_index']) && is_numeric($stripped['header_row_index'])
            ? max(0, (int) $stripped['header_row_index'])
            : 0;

        $expectedHeaders = [];
        if (is_array($stripped['expected_headers'] ?? null)) {
            foreach ($stripped['expected_headers'] as $h) {
                if (is_string($h)) {
                    $ch = trim(PiiScrubber::scrubString($h));
                    if ($ch !== '') {
                        $expectedHeaders[] = mb_substr($ch, 0, 120);
                    }
                }
            }
        }
        $out['expected_headers'] = $expectedHeaders;

        $colMap = [];
        if (is_array($stripped['column_map'] ?? null)) {
            foreach ($stripped['column_map'] as $k => $v) {
                $key = trim((string) $k);
                if ($key === '' || !is_string($v)) {
                    continue;
                }
                $val = trim(PiiScrubber::scrubString($v));
                if ($val !== '') {
                    $colMap[$key] = mb_substr($val, 0, 120);
                }
            }
        }
        $out['column_map'] = $colMap;

        $rawRules = is_array($stripped['parsing_rules'] ?? null) ? $stripped['parsing_rules'] : [];
        $rules = [
            'date_format'        => trim((string) ($rawRules['date_format'] ?? 'YYYY-MM-DD')) ?: 'YYYY-MM-DD',
            'decimal_separator'  => (($rawRules['decimal_separator'] ?? ',') === '.') ? '.' : ',',
            'invert_amount_sign' => !empty($rawRules['invert_amount_sign']),
        ];
        if (isset($rawRules['thousands_separator']) && is_string($rawRules['thousands_separator'])) {
            $rules['thousands_separator'] = mb_substr($rawRules['thousands_separator'], 0, 4);
        }
        if (isset($rawRules['data_start_row_index']) && is_numeric($rawRules['data_start_row_index'])) {
            $rules['data_start_row_index'] = max($out['header_row_index'] + 1, (int) $rawRules['data_start_row_index']);
        }
        if (isset($rawRules['snapshot_date_row_index']) && is_numeric($rawRules['snapshot_date_row_index'])) {
            $rules['snapshot_date_row_index'] = max(0, (int) $rawRules['snapshot_date_row_index']);
        }
        if (isset($rawRules['snapshot_date_col_index']) && is_numeric($rawRules['snapshot_date_col_index'])) {
            $rules['snapshot_date_col_index'] = max(0, (int) $rawRules['snapshot_date_col_index']);
        }
        if (isset($rawRules['snapshot_date_pattern']) && is_string($rawRules['snapshot_date_pattern']) && trim($rawRules['snapshot_date_pattern']) !== '') {
            $rules['snapshot_date_pattern'] = mb_substr(trim(PiiScrubber::scrubString($rawRules['snapshot_date_pattern'])), 0, 120);
        }
        if (isset($rawRules['skip_footer_patterns']) && is_array($rawRules['skip_footer_patterns'])) {
            $cleanPatterns = [];
            foreach ($rawRules['skip_footer_patterns'] as $pat) {
                if (is_string($pat)) {
                    $cp = trim(PiiScrubber::scrubString($pat));
                    if ($cp !== '') {
                        $cleanPatterns[] = mb_substr($cp, 0, 120);
                    }
                }
            }
            if ($cleanPatterns !== []) {
                $rules['skip_footer_patterns'] = array_values(array_unique($cleanPatterns));
            }
        }
        if (array_key_exists('deduplicate_paired_issue_qty', $rawRules)) {
            $rules['deduplicate_paired_issue_qty'] = !empty($rawRules['deduplicate_paired_issue_qty']);
        }
        $out['parsing_rules'] = $rules;

        $rawAcct = is_array($stripped['account_source'] ?? null) ? $stripped['account_source'] : [];
        $mode = strtoupper(trim((string) ($rawAcct['mode'] ?? 'NONE')));
        if (!in_array($mode, ['COLUMN', 'METADATA_CELL', 'NONE'], true)) {
            $mode = 'NONE';
        }
        $acctSrc = ['mode' => $mode];
        if ($mode === 'COLUMN' && isset($rawAcct['column_name']) && is_string($rawAcct['column_name']) && trim($rawAcct['column_name']) !== '') {
            $acctSrc['column_name'] = mb_substr(trim(PiiScrubber::scrubString($rawAcct['column_name'])), 0, 120);
        } elseif ($mode === 'METADATA_CELL') {
            if (isset($rawAcct['metadata_row_index']) && is_numeric($rawAcct['metadata_row_index'])) {
                $acctSrc['metadata_row_index'] = max(0, (int) $rawAcct['metadata_row_index']);
            }
            if (isset($rawAcct['metadata_col_index']) && is_numeric($rawAcct['metadata_col_index'])) {
                $acctSrc['metadata_col_index'] = max(0, (int) $rawAcct['metadata_col_index']);
            }
        }
        $out['account_source'] = $acctSrc;

        $valueMappings = [];
        if (isset($stripped['value_mappings']['transaction_type']) && is_array($stripped['value_mappings']['transaction_type'])) {
            $cleanTxMap = [];
            foreach ($stripped['value_mappings']['transaction_type'] as $rawKey => $canonCode) {
                $rk = trim(PiiScrubber::scrubString((string) $rawKey));
                $cc = strtoupper(trim(PiiScrubber::scrubString((string) $canonCode)));
                if ($rk !== '' && in_array($cc, ImportFormatAnalyzer::CANONICAL_BEHAVIOR_CODES, true)) {
                    $cleanTxMap[mb_substr($rk, 0, 120)] = $cc;
                }
            }
            if ($cleanTxMap !== []) {
                $valueMappings['transaction_type'] = $cleanTxMap;
            }
        }
        $out['value_mappings'] = $valueMappings;

        if (isset($stripped['reasoning']) && is_string($stripped['reasoning']) && trim($stripped['reasoning']) !== '') {
            $out['reasoning'] = mb_substr(trim(PiiScrubber::scrubString($stripped['reasoning'])), 0, 255);
        }
        if (isset($stripped['summary']) && is_string($stripped['summary']) && trim($stripped['summary']) !== '') {
            $out['summary'] = mb_substr(trim(PiiScrubber::scrubString($stripped['summary'])), 0, 255);
        }

        return [
            'source_name'  => $cleanName,
            'profile_json' => $out,
        ];
    }

    /**
     * @param array<string, mixed> $cleanJson
     * @return array<string, mixed>
     */
    private function upsertGlobalProfileTransactional(
        TenantContext $ctx,
        string $cleanName,
        string $fileKind,
        string $targetDomain,
        string $fingerprint,
        array $cleanJson,
        bool $overwrite,
        ?int $deleteSourceProfileId,
        bool $mergeOnExists = false
    ): array {
        $encoded = json_encode($cleanJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            throw new RuntimeException('Kunde inte JSON-koda profile_json.');
        }

        $outcome = Database::transaction(function () use (
            $ctx,
            $cleanName,
            $fileKind,
            $targetDomain,
            $fingerprint,
            $encoded,
            $overwrite,
            $deleteSourceProfileId,
            $mergeOnExists
        ): array {
            $findStmt = $this->pdo->prepare(
                'SELECT id, source_name FROM import_profiles
                 WHERE family_id IS NULL AND format_fingerprint = :fp
                 LIMIT 1' . $this->forUpdateSuffix()
            );
            $findStmt->execute([':fp' => $fingerprint]);
            $existing = $findStmt->fetch();

            if (is_array($existing)) {
                $existingId = (int) $existing['id'];
                if (!$overwrite && $mergeOnExists) {
                    return [
                        'conflict'   => false,
                        'action'     => 'MERGED',
                        'profile_id' => $existingId,
                    ];
                }
                if (!$overwrite) {
                    return [
                        'conflict'             => true,
                        'existing_global_id'   => $existingId,
                        'existing_source_name' => (string) $existing['source_name'],
                        'format_fingerprint'   => $fingerprint,
                    ];
                }

                $this->pdo->prepare(
                    'UPDATE import_profiles
                     SET source_name = :src,
                         file_kind = :fk,
                         target_domain = :dom,
                         profile_json = :pjson,
                         default_account_id = NULL,
                         is_verified = 1,
                         created_by_user_id = :uid
                     WHERE id = :id AND family_id IS NULL'
                )->execute([
                    ':src'   => $cleanName,
                    ':fk'    => $fileKind,
                    ':dom'   => $targetDomain,
                    ':pjson' => $encoded,
                    ':uid'   => $ctx->userId,
                    ':id'    => $existingId,
                ]);

                if ($deleteSourceProfileId !== null) {
                    $this->pdo->prepare('DELETE FROM import_profiles WHERE id = :id AND family_id IS NOT NULL')
                        ->execute([':id' => $deleteSourceProfileId]);
                }

                return [
                    'conflict'   => false,
                    'action'     => 'UPDATED',
                    'profile_id' => $existingId,
                ];
            }

            $this->pdo->prepare(
                'INSERT INTO import_profiles (
                    family_id, source_name, file_kind, target_domain, format_fingerprint,
                    profile_json, default_account_id, is_verified, created_by_user_id
                 ) VALUES (
                    NULL, :src, :fk, :dom, :fp,
                    :pjson, NULL, 1, :uid
                 )'
            )->execute([
                ':src'   => $cleanName,
                ':fk'    => $fileKind,
                ':dom'   => $targetDomain,
                ':fp'    => $fingerprint,
                ':pjson' => $encoded,
                ':uid'   => $ctx->userId,
            ]);
            $newId = (int) $this->pdo->lastInsertId();

            if ($deleteSourceProfileId !== null) {
                $this->pdo->prepare('DELETE FROM import_profiles WHERE id = :id AND family_id IS NOT NULL')
                    ->execute([':id' => $deleteSourceProfileId]);
            }

            return [
                'conflict'   => false,
                'action'     => 'PUBLISHED',
                'profile_id' => $newId,
            ];
        });

        if (!empty($outcome['conflict'])) {
            return $outcome;
        }

        $profileId = (int) $outcome['profile_id'];
        if ($outcome['action'] !== 'MERGED') {
            $auditAction = $outcome['action'] === 'UPDATED'
                ? 'GLOBAL_IMPORT_PROFILE_UPDATED'
                : 'GLOBAL_IMPORT_PROFILE_PUBLISHED';

            Auth::auditLog(
                null,
                $ctx->userId,
                TenantContext::ROLE_SYSTEM_ADMIN,
                $auditAction,
                'import_profile',
                (string) $profileId,
                [
                    'source_name'        => $cleanName,
                    'file_kind'          => $fileKind,
                    'target_domain'      => $targetDomain,
                    'format_fingerprint' => $fingerprint,
                ]
            );
        }

        return [
            'conflict' => false,
            'action'   => $outcome['action'],
            'profile'  => $this->fetchGlobalProfile($profileId),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchGlobalProfile(int $profileId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, family_id, source_name, file_kind, target_domain, format_fingerprint,
                    profile_json, default_account_id, is_verified, last_used_at, created_at, updated_at
             FROM import_profiles
             WHERE id = :id AND family_id IS NULL
             LIMIT 1'
        );
        $stmt->execute([':id' => $profileId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('Kunde inte läsa tillbaka den globala importmallen.');
        }

        $decoded = is_string($row['profile_json']) ? json_decode($row['profile_json'], true) : $row['profile_json'];
        return [
            'id'                 => (int) $row['id'],
            'family_id'          => null,
            'source_name'        => (string) $row['source_name'],
            'file_kind'          => (string) $row['file_kind'],
            'target_domain'      => (string) $row['target_domain'],
            'format_fingerprint' => (string) $row['format_fingerprint'],
            'profile_json'       => is_array($decoded) ? $decoded : [],
            'default_account_id' => null,
            'is_verified'        => (int) $row['is_verified'] === 1,
            'last_used_at'       => $row['last_used_at'] !== null ? (string) $row['last_used_at'] : null,
            'created_at'         => (string) ($row['created_at'] ?? ''),
            'updated_at'         => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /**
     * @param array<mixed> $node
     * @return array<mixed>
     */
    private function stripForbiddenKeysRecursive(array $node): array
    {
        $out = [];
        foreach ($node as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::FORBIDDEN_GLOBAL_KEYS, true)) {
                continue;
            }
            if (is_array($v)) {
                $out[$k] = $this->stripForbiddenKeysRecursive($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    private function forUpdateSuffix(): string
    {
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        return $driver === 'sqlite' ? '' : ' FOR UPDATE';
    }

    private function assertSystemAdmin(TenantContext $ctx): void
    {
        if (!$ctx->isSystemAdmin) {
            throw new RuntimeException('Åtkomst nekad. Endast SYSTEM_ADMIN kan hantera globala importmallar.');
        }
    }
}
