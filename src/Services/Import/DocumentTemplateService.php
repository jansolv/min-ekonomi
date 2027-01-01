<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;

/**
 * Hanterar generella, självlärande och garanterat PII-fria dokumentmallar (`blueprint_json`)
 * för PDF-dokument (inkl. `Microsoft: Print To PDF` & `Skia/PDF`) och skärmdumpar
 * över samtliga 5 kanoniska måldomäner.
 *
 * Mallar lagras i `import_profiles` med `file_kind IN ('PDF_AI', 'OCR_VISION')`
 * och `is_verified = 1`. Familjens egna mallar prioriteras alltid över globala mallar.
 */
final class DocumentTemplateService
{
    /** @var list<string> */
    public const DOCUMENT_FILE_KINDS = ['PDF_AI', 'OCR_VISION'];

    /** @var list<string> */
    public const ALLOWED_DOMAINS = [
        'BANK_TRANSACTIONS',
        'INVESTMENT_TRANSACTIONS',
        'INVESTMENT_POSITIONS',
        'ACCOUNT_BALANCES',
        'PENSION_SNAPSHOT',
    ];

    /** @var list<string> */
    public const ALLOWED_CATEGORIES = [
        'LIQUID_BANK',
        'CREDIT_CARD',
        'INVESTMENT',
        'PENSION',
        'RECEIVABLE',
        'LIABILITY',
        'MANUAL_ASSET',
    ];

    /** @var list<string> Familjespecifika eller känsliga nycklar som aldrig får sparas i mall */
    private const FORBIDDEN_BLUEPRINT_KEYS = [
        'family_id',
        'account_id',
        'default_account_id',
        'user_id',
        'created_by_user_id',
        'account_number',
        'account_number_enc',
        'account_number_bidx',
        'account_number_masked',
        'raw_identifier',
        'bidx',
        'policy_number',
        'ssn',
        'personnummer',
        'iban',
        'card_number',
    ];

    private ?PDO $injectedPdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->injectedPdo = $pdo;
    }

    private function db(): PDO
    {
        return Database::resolveLive($this->injectedPdo);
    }

    /**
     * Deterministiskt fingeravtryck för dokumentmallar.
     */
    public static function computeBlueprintFingerprint(string $sourceName, string $targetDomain, string $templateName): string
    {
        $normSrc = mb_strtolower(trim($sourceName), 'UTF-8');
        $normDom = strtoupper(trim($targetDomain));
        $normTpl = mb_strtolower(trim($templateName), 'UTF-8');
        return hash('sha256', 'DOC_BLUEPRINT|' . $normSrc . '|' . $normDom . '|' . $normTpl);
    }

    /**
     * Avgör om en profilrad eller `profile_json`-struktur representerar en dokumentmall.
     *
     * @param array<string, mixed> $profileOrJson
     */
    public static function isDocumentBlueprintProfile(array $profileOrJson, ?string $fileKind = null): bool
    {
        $fk = strtoupper(trim((string) ($fileKind ?? ($profileOrJson['file_kind'] ?? ''))));
        if (in_array($fk, self::DOCUMENT_FILE_KINDS, true)) {
            return true;
        }
        $pJson = is_array($profileOrJson['profile_json'] ?? null) ? $profileOrJson['profile_json'] : $profileOrJson;
        if (strtoupper((string) ($pJson['blueprint_type'] ?? '')) === 'DOCUMENT_BLUEPRINT') {
            return true;
        }
        return array_key_exists('extraction_rules', $pJson) && is_array($pJson['extraction_rules']);
    }

    /**
     * Hämtar familjens egna samt globala aktiva, verifierade dokumentmallar.
     * Familjens egna mallar sorteras alltid först.
     *
     * @return list<array<string, mixed>>
     */
    public function findCandidateBlueprints(int $familyId): array
    {
        $stmt = $this->db()->prepare(
            "SELECT id, family_id, source_name, file_kind, target_domain,
                    format_fingerprint, profile_json, is_verified, last_used_at,
                    created_at, updated_at
             FROM import_profiles
             WHERE (family_id = :fid OR (family_id IS NULL AND is_verified = 1))
               AND file_kind IN ('PDF_AI', 'OCR_VISION')
               AND is_verified = 1
             ORDER BY CASE WHEN family_id IS NOT NULL THEN 0 ELSE 1 END ASC,
                      last_used_at DESC,
                      id DESC"
        );
        $stmt->execute([':fid' => $familyId]);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $rawJson = is_string($row['profile_json']) ? json_decode($row['profile_json'], true) : $row['profile_json'];
            $jsonArr = is_array($rawJson) ? $rawJson : [];
            $sanitized = self::sanitizeBlueprint($jsonArr, (string) $row['source_name'], (string) $row['target_domain']);
            $out[] = [
                'id'                 => (int) $row['id'],
                'family_id'          => $row['family_id'] !== null ? (int) $row['family_id'] : null,
                'is_global'          => $row['family_id'] === null,
                'source_name'        => $sanitized['source_name'],
                'template_name'      => $sanitized['template_name'],
                'file_kind'          => (string) $row['file_kind'],
                'target_domain'      => $sanitized['target_domain'],
                'format_fingerprint' => (string) $row['format_fingerprint'],
                'blueprint'          => $sanitized,
                'is_verified'        => (int) $row['is_verified'] === 1,
                'last_used_at'       => $row['last_used_at'] !== null ? (string) $row['last_used_at'] : null,
            ];
        }

        return $out;
    }

    /**
     * Försöker matcha en uppladdad fil lokalt (0 AI-tokens) mot verifierade dokumentmallar:
     *   1. Manuellt vald mall (`requestedProfileId`) — alltid efter tenant-/global-behörighetskontroll.
     *   2. Exakt träff på PDF `/Title` mot `document_signature.title_contains`.
     *   3. Stark filnamnsträff mot `document_signature.filename_contains`.
     * Returnerar `null` vid ingen eller tvetydig träff.
     *
     * @param list<array<string, mixed>> $blueprints
     * @return array<string, mixed>|null
     */
    public function tryLocalSignatureMatch(
        array $blueprints,
        ?string $pdfTitle,
        string $filenameClean,
        ?int $requestedProfileId = null
    ): ?array {
        if ($requestedProfileId !== null && $requestedProfileId > 0) {
            foreach ($blueprints as $bp) {
                if ((int) ($bp['id'] ?? 0) === $requestedProfileId) {
                    $bp['match_reason'] = 'MANUAL_SELECTED';
                    return $bp;
                }
            }
            throw new RuntimeException('Vald dokumentmall hittades inte eller är inte tillgänglig för din familj.', 403);
        }

        if ($blueprints === []) {
            return null;
        }

        // 1. Matcha mot PDF /Title
        $titleLower = $pdfTitle !== null ? mb_strtolower(trim($pdfTitle), 'UTF-8') : '';
        if ($titleLower !== '') {
            $titleMatches = [];
            $seenFingerprints = [];
            foreach ($blueprints as $bp) {
                $sig = is_array($bp['blueprint']['document_signature'] ?? null) ? $bp['blueprint']['document_signature'] : [];
                $terms = self::normalizeStringList($sig['title_contains'] ?? []);
                if ($terms === []) {
                    continue;
                }
                if (self::allTermsContained($titleLower, $terms)) {
                    $fp = (string) ($bp['format_fingerprint'] ?? '');
                    // Familjens egna ligger först i $blueprints -> dedup på fingerprint ger familjens prioritet
                    if ($fp !== '' && isset($seenFingerprints[$fp])) {
                        continue;
                    }
                    $seenFingerprints[$fp] = true;
                    $titleMatches[] = $bp;
                }
            }
            if (count($titleMatches) === 1) {
                $hit = $titleMatches[0];
                $hit['match_reason'] = 'PDF_TITLE';
                return $hit;
            }
            if (count($titleMatches) > 1) {
                // Tvetydig träff — låt AI avgöra via analyze_document_template
                return null;
            }
        }

        // 2. Matcha mot filnamn (filename_contains)
        $fileLower = mb_strtolower(trim($filenameClean), 'UTF-8');
        if ($fileLower !== '') {
            $fileMatches = [];
            $seenFingerprints = [];
            foreach ($blueprints as $bp) {
                $sig = is_array($bp['blueprint']['document_signature'] ?? null) ? $bp['blueprint']['document_signature'] : [];
                $terms = self::normalizeStringList($sig['filename_contains'] ?? []);
                if ($terms === []) {
                    continue;
                }
                if (self::allTermsContained($fileLower, $terms)) {
                    $fp = (string) ($bp['format_fingerprint'] ?? '');
                    if ($fp !== '' && isset($seenFingerprints[$fp])) {
                        continue;
                    }
                    $seenFingerprints[$fp] = true;
                    $fileMatches[] = $bp;
                }
            }
            if (count($fileMatches) === 1) {
                $hit = $fileMatches[0];
                $hit['match_reason'] = 'FILENAME';
                return $hit;
            }
        }

        return null;
    }

    /**
     * Bygger en kompakt, garanterat PII-fri katalog över befintliga mallar att skicka till AI.
     *
     * @param list<array<string, mixed>> $blueprints
     * @return list<array<string, mixed>>
     */
    public function buildCompactCatalogForAi(array $blueprints): array
    {
        $catalog = [];
        foreach (array_slice($blueprints, 0, 50) as $bp) {
            $b = is_array($bp['blueprint'] ?? null) ? $bp['blueprint'] : [];
            $catalog[] = [
                'profile_id'         => (int) ($bp['id'] ?? 0),
                'template_name'      => self::scrubRuleText((string) ($b['template_name'] ?? $bp['template_name'] ?? '')),
                'source_name'        => self::scrubRuleText((string) ($b['source_name'] ?? $bp['source_name'] ?? '')),
                'target_domain'      => (string) ($b['target_domain'] ?? $bp['target_domain'] ?? 'BANK_TRANSACTIONS'),
                'document_signature' => is_array($b['document_signature'] ?? null) ? $b['document_signature'] : [
                    'title_contains'    => [],
                    'filename_contains' => [],
                    'visual_markers'    => [],
                ],
                'extraction_rules'   => array_slice(self::scrubRuleList($b['extraction_rules'] ?? []), 0, 12),
                'ignore_rules'       => array_slice(self::scrubRuleList($b['ignore_rules'] ?? []), 0, 10),
            ];
        }
        return $catalog;
    }

    /**
     * Validerar och PII-tvättar en dokumentmall (`blueprint_json`) strikt.
     * Maskerar kontonummer, personnummer, e-post, IBAN, kortnummer och stora kundbelopp.
     *
     * @param array<string, mixed> $blueprint
     * @return array<string, mixed>
     */
    public static function sanitizeBlueprint(
        array $blueprint,
        ?string $fallbackSourceName = null,
        ?string $fallbackTargetDomain = null
    ): array {
        $cleaned = self::stripForbiddenKeys($blueprint);

        $rawDomain = strtoupper(trim((string) ($cleaned['target_domain'] ?? $fallbackTargetDomain ?? 'BANK_TRANSACTIONS')));
        $targetDomain = in_array($rawDomain, self::ALLOWED_DOMAINS, true)
            ? $rawDomain
            : 'BANK_TRANSACTIONS';

        $defaultCat = match ($targetDomain) {
            'PENSION_SNAPSHOT'                                => 'PENSION',
            'INVESTMENT_TRANSACTIONS', 'INVESTMENT_POSITIONS' => 'INVESTMENT',
            default                                           => 'LIQUID_BANK',
        };
        $rawCat = strtoupper(trim((string) ($cleaned['suggested_account_category'] ?? '')));
        $suggestedCategory = in_array($rawCat, self::ALLOWED_CATEGORIES, true) ? $rawCat : $defaultCat;

        $sourceRaw = trim((string) ($cleaned['source_name'] ?? $fallbackSourceName ?? 'Okänd källa'));
        $sourceName = self::scrubRuleText($sourceRaw, 80);
        if ($sourceName === '') {
            $sourceName = 'Okänd källa';
        }

        $tplRaw = trim((string) ($cleaned['template_name'] ?? ''));
        if ($tplRaw === '') {
            $tplRaw = $sourceName . ' — ' . self::domainLabelSv($targetDomain);
        }
        $templateName = self::scrubRuleText($tplRaw, 120);
        if ($templateName === '') {
            $templateName = $sourceName . ' — ' . self::domainLabelSv($targetDomain);
        }

        $rawSig = is_array($cleaned['document_signature'] ?? null) ? $cleaned['document_signature'] : [];
        $signature = [
            'title_contains'    => self::scrubRuleList($rawSig['title_contains'] ?? [], 80, 10),
            'filename_contains' => self::scrubRuleList($rawSig['filename_contains'] ?? [], 80, 10),
            'visual_markers'    => self::scrubRuleList($rawSig['visual_markers'] ?? [], 120, 12),
        ];

        $extractionRules = self::scrubRuleList($cleaned['extraction_rules'] ?? [], 280, 25);
        $ignoreRules = self::scrubRuleList($cleaned['ignore_rules'] ?? [], 240, 20);
        $summary = self::scrubRuleText((string) ($cleaned['summary'] ?? ''), 300);

        $fieldHints = [];
        if (is_array($cleaned['field_hints'] ?? null)) {
            foreach ($cleaned['field_hints'] as $k => $v) {
                $key = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $k) ?? '';
                if ($key === '' || !is_scalar($v)) {
                    continue;
                }
                $val = self::scrubRuleText((string) $v, 180);
                if ($val !== '') {
                    $fieldHints[$key] = $val;
                }
            }
        }

        $out = [
            'blueprint_type'             => 'DOCUMENT_BLUEPRINT',
            'schema_version'             => 1,
            'template_name'              => $templateName,
            'source_name'                => $sourceName,
            'target_domain'              => $targetDomain,
            'suggested_account_category' => $suggestedCategory,
            'document_signature'         => $signature,
            'extraction_rules'           => $extractionRules,
            'ignore_rules'               => $ignoreRules,
            'format_fingerprint'         => self::computeBlueprintFingerprint($sourceName, $targetDomain, $templateName),
        ];

        if ($summary !== '') {
            $out['summary'] = $summary;
        }
        if ($fieldHints !== []) {
            $out['field_hints'] = $fieldHints;
        }
        if (isset($cleaned['pension_category']) && is_string($cleaned['pension_category'])) {
            $pCat = strtoupper(trim($cleaned['pension_category']));
            if (in_array($pCat, ['PUBLIC', 'OCCUPATIONAL', 'PRIVATE'], true)) {
                $out['pension_category'] = $pCat;
            }
        }

        return $out;
    }

    /**
     * Sparar eller uppdaterar en verifierad dokumentmall i `import_profiles` (`is_verified = 1`).
     *
     * @param array<string, mixed> $blueprint
     * @return array<string, mixed>
     */
    public function saveVerifiedBlueprint(
        TenantContext $ctx,
        array $blueprint,
        string $fileKind = 'PDF_AI',
        bool $isGlobal = false,
        ?int $existingProfileId = null
    ): array {
        if ($isGlobal && !$ctx->isSystemAdmin) {
            throw new RuntimeException('Endast SYSTEM_ADMIN kan spara globala dokumentmallar.', 403);
        }

        $fk = strtoupper(trim($fileKind));
        if (!in_array($fk, self::DOCUMENT_FILE_KINDS, true)) {
            $fk = 'PDF_AI';
        }

        $sanitized = self::sanitizeBlueprint($blueprint);
        $sourceName = (string) $sanitized['source_name'];
        $targetDomain = (string) $sanitized['target_domain'];
        $fingerprint = (string) $sanitized['format_fingerprint'];
        $familyId = $isGlobal ? null : $ctx->requireFamilyId();

        $encodedJson = json_encode($sanitized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encodedJson === false) {
            throw new RuntimeException('Kunde inte JSON-koda dokumentmallen.');
        }

        $updateId = null;

        // 1. Om användaren uppdaterar en befintlig mall inom samma tenant (aldrig skriva över global mall för en vanlig familj!)
        if ($existingProfileId !== null && $existingProfileId > 0) {
            if ($familyId === null) {
                $chk = $this->db()->prepare(
                    'SELECT id FROM import_profiles WHERE id = :id AND family_id IS NULL LIMIT 1'
                );
                $chk->execute([':id' => $existingProfileId]);
            } else {
                $chk = $this->db()->prepare(
                    'SELECT id FROM import_profiles WHERE id = :id AND family_id = :fid LIMIT 1'
                );
                $chk->execute([':id' => $existingProfileId, ':fid' => $familyId]);
            }
            $foundId = $chk->fetchColumn();
            if ($foundId !== false) {
                $updateId = (int) $foundId;
            }
        }

        // 2. Annars leta på (family_id, format_fingerprint) för idempotent upsert
        if ($updateId === null) {
            if ($familyId === null) {
                $find = $this->db()->prepare(
                    'SELECT id FROM import_profiles WHERE family_id IS NULL AND format_fingerprint = :fp LIMIT 1'
                );
                $find->execute([':fp' => $fingerprint]);
            } else {
                $find = $this->db()->prepare(
                    'SELECT id FROM import_profiles WHERE family_id = :fid AND format_fingerprint = :fp LIMIT 1'
                );
                $find->execute([':fid' => $familyId, ':fp' => $fingerprint]);
            }
            $foundFpId = $find->fetchColumn();
            if ($foundFpId !== false) {
                $updateId = (int) $foundFpId;
            }
        }

        if ($updateId !== null) {
            $this->db()->prepare(
                'UPDATE import_profiles
                 SET source_name = :src,
                     file_kind = :fk,
                     target_domain = :dom,
                     format_fingerprint = :fp,
                     profile_json = :pjson,
                     default_account_id = NULL,
                     is_verified = 1,
                     last_used_at = CURRENT_TIMESTAMP
                 WHERE id = :id'
            )->execute([
                ':src'   => $sourceName,
                ':fk'    => $fk,
                ':dom'   => $targetDomain,
                ':fp'    => $fingerprint,
                ':pjson' => $encodedJson,
                ':id'    => $updateId,
            ]);
            $profileId = $updateId;
        } else {
            $pdo = $this->db();
            $pdo->prepare(
                'INSERT INTO import_profiles (
                    family_id, source_name, file_kind, target_domain, format_fingerprint,
                    profile_json, default_account_id, is_verified, created_by_user_id, last_used_at
                 ) VALUES (
                    :fid, :src, :fk, :dom, :fp,
                    :pjson, NULL, 1, :uid, CURRENT_TIMESTAMP
                 )'
            )->execute([
                ':fid'   => $familyId,
                ':src'   => $sourceName,
                ':fk'    => $fk,
                ':dom'   => $targetDomain,
                ':fp'    => $fingerprint,
                ':pjson' => $encodedJson,
                ':uid'   => $ctx->userId,
            ]);
            $profileId = (int) $pdo->lastInsertId();
            if ($profileId <= 0) {
                throw new RuntimeException('Kunde inte spara dokumentmallen (giltigt profil-ID saknas).', 500);
            }
        }

        $matcher = new ImportProfileMatcher($this->db());
        $saved = $matcher->getProfileById($profileId, $familyId);
        if (is_array($saved)) {
            $saved['template_name'] = (string) $sanitized['template_name'];
            $saved['is_document_blueprint'] = true;
            return $saved;
        }

        return [
            'id'                    => $profileId,
            'family_id'             => $familyId,
            'is_global'             => $isGlobal,
            'source_name'           => $sourceName,
            'template_name'         => (string) $sanitized['template_name'],
            'file_kind'             => $fk,
            'target_domain'         => $targetDomain,
            'format_fingerprint'    => $fingerprint,
            'profile_json'          => $sanitized,
            'is_verified'           => true,
            'is_document_blueprint' => true,
        ];
    }

    /**
     * Slår ihop användarens redigerade mallfält över en befintlig mall och sanitiserar resultatet.
     *
     * @param array<string, mixed> $baseBlueprint
     * @param array<string, mixed> $userEdits
     * @return array<string, mixed>
     */
    public static function mergeAndSanitizeBlueprint(array $baseBlueprint, array $userEdits): array
    {
        $merged = $baseBlueprint;
        foreach (['template_name', 'source_name', 'target_domain', 'suggested_account_category', 'pension_category', 'summary'] as $k) {
            if (array_key_exists($k, $userEdits) && is_scalar($userEdits[$k])) {
                $v = trim((string) $userEdits[$k]);
                if ($v !== '') {
                    $merged[$k] = $v;
                }
            }
        }
        if (isset($userEdits['extraction_rules']) && is_array($userEdits['extraction_rules'])) {
            $merged['extraction_rules'] = $userEdits['extraction_rules'];
        }
        if (isset($userEdits['ignore_rules']) && is_array($userEdits['ignore_rules'])) {
            $merged['ignore_rules'] = $userEdits['ignore_rules'];
        }
        if (isset($userEdits['document_signature']) && is_array($userEdits['document_signature'])) {
            $baseSig = is_array($merged['document_signature'] ?? null) ? $merged['document_signature'] : [];
            $merged['document_signature'] = array_merge($baseSig, $userEdits['document_signature']);
        }
        if (isset($userEdits['field_hints']) && is_array($userEdits['field_hints'])) {
            $baseHints = is_array($merged['field_hints'] ?? null) ? $merged['field_hints'] : [];
            $merged['field_hints'] = array_merge($baseHints, $userEdits['field_hints']);
        }

        return self::sanitizeBlueprint($merged);
    }

    /**
     * Tvättar en regeltext från PII (kontonr, personnr, e-post, IBAN, kortnr)
     * samt stora specifika kundbelopp (t.ex. "1 234 567 kr" -> "[BELOPP]").
     */
    public static function scrubRuleText(string $input, int $maxLen = 280): string
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return '';
        }

        $scrubbed = PiiScrubber::scrubString($trimmed);

        // Maskera specifika stora kundbelopp med tusentalsavgränsare eller >= 4 siffror före kr/SEK
        // (bevarar korta regeltrösklar som "5 kr" eller "65 år").
        $scrubbed = preg_replace(
            '/(?<!\d)\d{1,3}(?:[\s\x{00A0}\x{202F}]\d{3})+(?:[,.]\d{1,2})?\s*(?:kr|SEK)\b/iu',
            '[BELOPP]',
            $scrubbed
        ) ?? $scrubbed;
        $scrubbed = preg_replace(
            '/(?<!\d)\d{4,}(?:[,.]\d{1,2})?\s*(?:kr|SEK)\b/iu',
            '[BELOPP]',
            $scrubbed
        ) ?? $scrubbed;

        // Maskera policynr-mönster som "SEB-1234567" eller "POL-2026-0091"
        $scrubbed = preg_replace(
            '/\b[A-ZÅÄÖ]{2,10}[\-\/]\d{4,}(?:[\-\/]\d+)*\b/u',
            '[ID-MASKERAT]',
            $scrubbed
        ) ?? $scrubbed;

        $scrubbed = preg_replace('/\s+/u', ' ', $scrubbed) ?? $scrubbed;
        $scrubbed = trim($scrubbed);
        return $scrubbed !== '' ? mb_substr($scrubbed, 0, $maxLen, 'UTF-8') : '';
    }

    /**
     * @param mixed $rawList
     * @return list<string>
     */
    private static function scrubRuleList(mixed $rawList, int $maxItemLen = 280, int $maxItems = 25): array
    {
        if (is_string($rawList)) {
            $rawList = preg_split('/\r\n|\r|\n/', $rawList) ?: [];
        }
        if (!is_array($rawList)) {
            return [];
        }

        $out = [];
        $seen = [];
        foreach ($rawList as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $clean = self::scrubRuleText((string) $item, $maxItemLen);
            if ($clean === '') {
                continue;
            }
            $key = mb_strtolower($clean, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $clean;
            if (count($out) >= $maxItems) {
                break;
            }
        }
        return $out;
    }

    /**
     * @param mixed $rawList
     * @return list<string>
     */
    private static function normalizeStringList(mixed $rawList): array
    {
        if (!is_array($rawList)) {
            return [];
        }
        $out = [];
        foreach ($rawList as $v) {
            if (is_scalar($v)) {
                $t = mb_strtolower(trim((string) $v), 'UTF-8');
                if ($t !== '') {
                    $out[] = $t;
                }
            }
        }
        return $out;
    }

    /**
     * @param list<string> $terms
     */
    private static function allTermsContained(string $haystackLower, array $terms): bool
    {
        if ($terms === []) {
            return false;
        }
        foreach ($terms as $term) {
            if (!str_contains($haystackLower, $term)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<mixed> $node
     * @return array<mixed>
     */
    private static function stripForbiddenKeys(array $node): array
    {
        $out = [];
        foreach ($node as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::FORBIDDEN_BLUEPRINT_KEYS, true)) {
                continue;
            }
            $out[$k] = is_array($v) ? self::stripForbiddenKeys($v) : $v;
        }
        return $out;
    }

    public static function domainLabelSv(string $domain): string
    {
        return match (strtoupper(trim($domain))) {
            'BANK_TRANSACTIONS'       => 'Banktransaktioner',
            'INVESTMENT_TRANSACTIONS' => 'Investeringstransaktioner',
            'INVESTMENT_POSITIONS'    => 'Investeringspositioner',
            'ACCOUNT_BALANCES'        => 'Kontosaldon',
            'PENSION_SNAPSHOT'        => 'Pensionsöversikt',
            default                   => $domain,
        };
    }
}
