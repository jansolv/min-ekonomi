<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;

/**
 * Hanterar SHA-256-formatfingeravtryck, matchning mot familjens sparade formatprofiler
 * samt globala systemmallar (Skandiabanken & Avanza), schema-drift-detektering (75–99 %)
 * och CRUD för import_profiles och account_import_aliases.
 */
final class ImportProfileMatcher
{
    public const VALID_FILE_KINDS = ['CSV', 'XLSX', 'PDF_TEXT', 'PDF_AI', 'OCR_VISION'];
    public const VALID_DOMAINS = [
        'BANK_TRANSACTIONS',
        'INVESTMENT_TRANSACTIONS',
        'INVESTMENT_POSITIONS',
        'ACCOUNT_BALANCES',
        'PENSION_SNAPSHOT',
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
     * Beräknar deterministiskt SHA-256-fingeravtryck över filtyp, normaliserade rubriker och strukturmarkör.
     *
     * @param list<string> $headers
     */
    public static function computeFingerprint(string $fileKind, array $headers, string $structureMarker = ''): string
    {
        $normHeaders = array_values(array_filter(
            array_map(static fn ($h): string => BankRowNormalizer::normalizeHeader((string) $h), $headers),
            static fn (string $h): bool => $h !== ''
        ));

        $payload = strtoupper(trim($fileKind)) . '|' . implode('|', $normHeaders) . '|' . trim($structureMarker);
        return hash('sha256', $payload);
    }

    /**
     * Identifierar den mest sannolika rubrikraden (0-baserat row_index) bland de första 26 raderna.
     * Undviker korta metarader som ["Exportdatum:", "2026-12-20"] och prioriterar rader med
     * kanoniska transaktionsrubriker (t.ex. Bokf.datum, Beskrivning, Belopp, Saldo).
     *
     * @param list<array{row_index: int, cells: list<string>}> $rows
     */
    public static function detectCandidateHeaderRowIndex(array $rows): int
    {
        $bestIdx = 0;
        $bestScore = -1;
        $limit = min(26, count($rows));

        for ($i = 0; $i < $limit; $i++) {
            $cells = $rows[$i]['cells'] ?? [];
            $nonEmpty = [];
            $alphaCount = 0;
            $numericOrDateCount = 0;
            $canonicalHits = [];

            foreach ($cells as $c) {
                $val = trim((string) $c);
                if ($val === '') {
                    continue;
                }
                $nonEmpty[] = $val;
                if (BankRowNormalizer::normalizeDate($val) !== null || preg_match('/^[−\-+]?\d[\d\s.,]*$/u', $val) === 1) {
                    $numericOrDateCount++;
                } elseif (preg_match('/\p{L}/u', $val) === 1) {
                    $alphaCount++;
                    $alias = BankRowNormalizer::canonicalizeHeaderAlias($val);
                    if ($alias !== null) {
                        $canonicalHits[$alias] = true;
                    }
                }
            }

            $count = count($nonEmpty);
            if ($count < 2) {
                continue;
            }

            // En rubrikrad har många textkolumner och få rena tal/datum
            $score = ($alphaCount * 3) + $count - ($numericOrDateCount * 4);
            if ($count >= 3 && $alphaCount >= 2) {
                $score += 5;
            }
            // Extra poäng för kända transaktionsrubriker (gör att transaktionstabellen slår övre sammanfattningstabeller)
            if (count($canonicalHits) >= 2) {
                $score += count($canonicalHits) * 6;
            }
            // Om första cellen slutar med ':' är det typiskt en metadata-rad ("Kontonummer:", "Exportdatum:")
            if (str_ends_with($nonEmpty[0], ':')) {
                $score -= 10;
            }

            // Kontrollera om nästföljande rad verkar vara datarad (innehåller tal/datum)
            if ($i + 1 < count($rows)) {
                $nextCells = $rows[$i + 1]['cells'] ?? [];
                $nextHasData = false;
                foreach ($nextCells as $nc) {
                    $nv = trim((string) $nc);
                    if ($nv !== '' && (BankRowNormalizer::normalizeDate($nv) !== null || preg_match('/^[−\-+]?\d[\d\s.,]*$/u', $nv) === 1)) {
                        $nextHasData = true;
                        break;
                    }
                }
                if ($nextHasData) {
                    $score += 4;
                }
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestIdx = $i;
            }
        }

        return $bestIdx;
    }

    /**
     * Returnerar headers från angivet row_index (exkl. efterföljande tomma celler).
     *
     * @param list<array{row_index: int, cells: list<string>}> $rows
     * @return list<string>
     */
    public static function extractHeadersAtRow(array $rows, int $headerRowIndex): array
    {
        if (!isset($rows[$headerRowIndex])) {
            return [];
        }
        $cells = $rows[$headerRowIndex]['cells'] ?? [];
        while ($cells !== [] && trim(BankRowNormalizer::stripBom((string) end($cells))) === '') {
            array_pop($cells);
        }
        return array_values(array_map(static fn ($c): string => trim(BankRowNormalizer::stripBom((string) $c)), $cells));
    }

    /**
     * Matchar extraherad fil mot familjens profiler (prioriterade) och globala systemmallar.
     *
     * @param array<string, mixed> $extracted
     * @return array{
     *   match_type: 'EXACT'|'SCHEMA_DRIFT'|'NONE',
     *   profile: ?array<string, mixed>,
     *   existing_profile_hint: ?array<string, mixed>,
     *   overlap_pct: int,
     *   candidate_header_row_index: int,
     *   candidate_headers: list<string>,
     *   computed_fingerprint: string
     * }
     */
    public function match(int $familyId, array $extracted): array
    {
        $fileKind = strtoupper((string) ($extracted['file_kind'] ?? 'CSV'));
        $rows = is_array($extracted['rows'] ?? null) ? $extracted['rows'] : [];
        $candidateIdx = self::detectCandidateHeaderRowIndex($rows);
        $candidateHeaders = self::extractHeadersAtRow($rows, $candidateIdx);
        $candidateFp = self::computeFingerprint($fileKind, $candidateHeaders);

        $profiles = $this->loadCandidateProfiles($familyId, $fileKind);

        // Samla samtliga kandidatrader (0..25) med >= 2 icke-tomma celler för flerrads-fingeravtryck
        $scanLimit = min(26, count($rows));
        $allCandidateIndices = [];
        for ($ri = 0; $ri < $scanLimit; $ri++) {
            $hdrsAtRow = self::extractHeadersAtRow($rows, $ri);
            $nonEmptyCnt = 0;
            foreach ($hdrsAtRow as $hc) {
                if (trim($hc) !== '') {
                    $nonEmptyCnt++;
                }
            }
            if ($nonEmptyCnt >= 2) {
                $allCandidateIndices[] = $ri;
            }
        }

        // 1. Exakt fingeravtrycksträff (familjens egna först, sedan globala systemmallar)
        foreach ($profiles as $prof) {
            $profJson = $prof['profile_json'];
            $profHeaderIdx = isset($profJson['header_row_index']) ? (int) $profJson['header_row_index'] : $candidateIdx;
            $structureMarker = (string) ($profJson['structure_marker'] ?? '');

            $idxToCheck = array_values(array_unique(array_merge([$profHeaderIdx, $candidateIdx], $allCandidateIndices)));
            foreach ($idxToCheck as $idx) {
                if (!isset($rows[$idx])) {
                    continue;
                }
                $hdrs = self::extractHeadersAtRow($rows, $idx);
                if (count($hdrs) < 2) {
                    continue;
                }
                $fp = self::computeFingerprint($fileKind, $hdrs, $structureMarker);
                if (hash_equals((string) $prof['format_fingerprint'], $fp)) {
                    $prof['profile_json']['header_row_index'] = $idx;
                    $prof['profile_json']['parsing_rules'] = is_array($prof['profile_json']['parsing_rules'] ?? null)
                        ? $prof['profile_json']['parsing_rules']
                        : [];
                    $prof['profile_json']['parsing_rules']['data_start_row_index'] = $idx + 1;
                    return [
                        'match_type'                 => 'EXACT',
                        'profile'                    => $prof,
                        'existing_profile_hint'      => null,
                        'overlap_pct'                => 100,
                        'candidate_header_row_index' => $idx,
                        'candidate_headers'          => $hdrs,
                        'computed_fingerprint'       => $fp,
                    ];
                }
            }
        }

        // 2. Kontrollera schema-drift (75–99 % rubriköverlapp över kandidatrader 0..25)
        $bestDrift = null;
        $bestOverlap = 0;
        $bestCandIdx = $candidateIdx;
        $bestCandHeaders = $candidateHeaders;

        $driftIndices = array_values(array_unique(array_merge([$candidateIdx], $allCandidateIndices)));
        foreach ($profiles as $prof) {
            $profHeaders = $prof['profile_json']['expected_headers'] ?? [];
            if (!is_array($profHeaders) || $profHeaders === []) {
                $colMap = $prof['profile_json']['column_map'] ?? [];
                if (is_array($colMap)) {
                    $profHeaders = array_values(array_filter($colMap, static fn ($v): bool => is_string($v) && trim($v) !== ''));
                }
            }
            $normProf = $this->normalizeHeaderSet(is_array($profHeaders) ? $profHeaders : []);
            if ($normProf === []) {
                continue;
            }

            foreach ($driftIndices as $ri) {
                $hdrs = self::extractHeadersAtRow($rows, $ri);
                $normCand = $this->normalizeHeaderSet($hdrs);
                if ($normCand === []) {
                    continue;
                }
                $overlap = $this->computeHeaderOverlapPct($normCand, $normProf);
                if ($overlap >= 75 && $overlap < 100 && $overlap > $bestOverlap) {
                    $bestOverlap = $overlap;
                    $bestDrift = $prof;
                    $bestCandIdx = $ri;
                    $bestCandHeaders = $hdrs;
                }
            }
        }

        if ($bestDrift !== null) {
            return [
                'match_type'                 => 'SCHEMA_DRIFT',
                'profile'                    => null,
                'existing_profile_hint'      => [
                    'id'            => (int) $bestDrift['id'],
                    'source_name'   => (string) $bestDrift['source_name'],
                    'target_domain' => (string) $bestDrift['target_domain'],
                    'overlap_pct'   => $bestOverlap,
                    'profile_json'  => $bestDrift['profile_json'],
                ],
                'overlap_pct'                => $bestOverlap,
                'candidate_header_row_index' => $bestCandIdx,
                'candidate_headers'          => $bestCandHeaders,
                'computed_fingerprint'       => self::computeFingerprint($fileKind, $bestCandHeaders),
            ];
        }

        return [
            'match_type'                 => 'NONE',
            'profile'                    => null,
            'existing_profile_hint'      => null,
            'overlap_pct'                => 0,
            'candidate_header_row_index' => $candidateIdx,
            'candidate_headers'          => $candidateHeaders,
            'computed_fingerprint'       => $candidateFp,
        ];
    }

    public function touchLastUsed(int $profileId): void
    {
        if ($profileId <= 0) {
            return;
        }
        $this->db()->prepare(
            'UPDATE import_profiles SET last_used_at = CURRENT_TIMESTAMP WHERE id = :id'
        )->execute([':id' => $profileId]);
    }

    /**
     * Sparar eller uppdaterar en formatprofil för familjen (eller global mall om $isGlobal && SYSTEM_ADMIN).
     *
     * @param array<string, mixed> $profileData
     * @return array<string, mixed>
     */
    public function saveProfile(TenantContext $ctx, array $profileData, bool $isGlobal = false): array
    {
        if ($isGlobal && !$ctx->isSystemAdmin) {
            throw new RuntimeException('Endast SYSTEM_ADMIN kan skapa globala formatmallar.');
        }

        $familyId = $isGlobal ? null : $ctx->requireFamilyId();
        $sourceName = mb_substr(trim((string) ($profileData['source_name'] ?? 'Okänd källa')), 0, 80);
        if ($sourceName === '') {
            $sourceName = 'Okänd källa';
        }

        $fileKind = strtoupper(trim((string) ($profileData['file_kind'] ?? 'CSV')));
        if (!in_array($fileKind, self::VALID_FILE_KINDS, true)) {
            throw new InvalidArgumentException('Ogiltig filtyp (file_kind).');
        }

        $targetDomain = strtoupper(trim((string) ($profileData['target_domain'] ?? 'BANK_TRANSACTIONS')));
        if (!in_array($targetDomain, self::VALID_DOMAINS, true)) {
            throw new InvalidArgumentException('Ogiltig måldomän (target_domain).');
        }

        $profileJson = is_array($profileData['profile_json'] ?? null) ? $profileData['profile_json'] : [];
        $fingerprint = trim((string) ($profileData['format_fingerprint'] ?? ''));
        if ($fingerprint === '' || strlen($fingerprint) !== 64) {
            $headers = is_array($profileJson['expected_headers'] ?? null) ? $profileJson['expected_headers'] : [];
            $fingerprint = self::computeFingerprint($fileKind, $headers, (string) ($profileJson['structure_marker'] ?? ''));
        }

        $defaultAccountId = isset($profileData['default_account_id']) && (int) $profileData['default_account_id'] > 0
            ? (int) $profileData['default_account_id']
            : null;
        if ($defaultAccountId !== null && $familyId !== null) {
            $chk = $this->db()->prepare('SELECT id FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1');
            $chk->execute([':aid' => $defaultAccountId, ':fid' => $familyId]);
            if ($chk->fetch() === false) {
                throw new InvalidArgumentException('Valt standardkonto tillhör inte din familj.');
            }
        }

        $isVerified = !empty($profileData['is_verified']) ? 1 : 0;
        $encodedJson = json_encode($profileJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encodedJson === false) {
            throw new RuntimeException('Kunde inte JSON-koda profile_json.');
        }

        // Kolla om profil med samma (family_id, format_fingerprint) redan finns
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
        $existingId = $find->fetchColumn();

        if ($existingId !== false) {
            $profileId = (int) $existingId;
            $this->db()->prepare(
                'UPDATE import_profiles
                 SET source_name = :src,
                     file_kind = :fk,
                     target_domain = :dom,
                     profile_json = :pjson,
                     default_account_id = :daid,
                     is_verified = :ver,
                     last_used_at = CURRENT_TIMESTAMP
                 WHERE id = :id'
            )->execute([
                ':src'   => $sourceName,
                ':fk'    => $fileKind,
                ':dom'   => $targetDomain,
                ':pjson' => $encodedJson,
                ':daid'  => $defaultAccountId,
                ':ver'   => $isVerified,
                ':id'    => $profileId,
            ]);
        } else {
            $pdo = $this->db();
            $pdo->prepare(
                'INSERT INTO import_profiles (
                    family_id, source_name, file_kind, target_domain, format_fingerprint,
                    profile_json, default_account_id, is_verified, created_by_user_id, last_used_at
                 ) VALUES (
                    :fid, :src, :fk, :dom, :fp,
                    :pjson, :daid, :ver, :uid, CURRENT_TIMESTAMP
                 )'
            )->execute([
                ':fid'   => $familyId,
                ':src'   => $sourceName,
                ':fk'    => $fileKind,
                ':dom'   => $targetDomain,
                ':fp'    => $fingerprint,
                ':pjson' => $encodedJson,
                ':daid'  => $defaultAccountId,
                ':ver'   => $isVerified,
                ':uid'   => $ctx->userId,
            ]);
            $profileId = (int) $pdo->lastInsertId();
            if ($profileId <= 0) {
                throw new RuntimeException('Kunde inte spara formatprofilen (giltigt profil-ID saknas).', 500);
            }
        }

        return $this->getProfileById($profileId, $familyId) ?? [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listProfiles(int $familyId, bool $includeGlobal = true): array
    {
        $sql = 'SELECT p.id, p.family_id, p.source_name, p.file_kind, p.target_domain,
                       p.format_fingerprint, p.profile_json, p.default_account_id,
                       p.is_verified, p.last_used_at, p.created_at, p.updated_at,
                       a.display_name AS default_account_name, a.account_number_masked AS default_account_masked,
                       (SELECT COUNT(*) FROM account_import_aliases aa
                        WHERE aa.family_id = :fid_cnt AND LOWER(aa.source_name) = LOWER(p.source_name)) AS alias_count,
                       EXISTS (
                           SELECT 1 FROM import_profiles g
                           WHERE g.family_id IS NULL
                             AND g.is_verified = 1
                             AND g.file_kind = p.file_kind
                             AND g.format_fingerprint = p.format_fingerprint
                       ) AS has_global_match
                FROM import_profiles p
                LEFT JOIN accounts a ON a.id = p.default_account_id AND a.family_id = p.family_id
                WHERE ' . ($includeGlobal ? '(p.family_id = :fid OR (p.family_id IS NULL AND p.is_verified = 1))' : 'p.family_id = :fid') . '
                ORDER BY CASE WHEN p.family_id IS NULL THEN 1 ELSE 0 END ASC, p.last_used_at DESC, p.source_name ASC';

        $stmt = $this->db()->prepare($sql);
        $stmt->execute([':fid' => $familyId, ':fid_cnt' => $familyId]);

        return array_map([$this, 'hydrateProfileRow'], $stmt->fetchAll());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getProfileById(int $profileId, ?int $familyId): ?array
    {
        $sql = 'SELECT p.id, p.family_id, p.source_name, p.file_kind, p.target_domain,
                       p.format_fingerprint, p.profile_json, p.default_account_id,
                       p.is_verified, p.last_used_at, p.created_at, p.updated_at,
                       a.display_name AS default_account_name, a.account_number_masked AS default_account_masked,
                       0 AS alias_count
                FROM import_profiles p
                LEFT JOIN accounts a ON a.id = p.default_account_id AND a.family_id = p.family_id
                WHERE p.id = :id';
        $params = [':id' => $profileId];
        if ($familyId !== null) {
            $sql .= ' AND (p.family_id = :fid OR p.family_id IS NULL)';
            $params[':fid'] = $familyId;
        }
        $sql .= ' LIMIT 1';

        $stmt = $this->db()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return is_array($row) ? $this->hydrateProfileRow($row) : null;
    }

    /**
     * @param array<string, mixed> $updates
     * @return array<string, mixed>
     */
    public function updateProfile(TenantContext $ctx, int $profileId, array $updates): array
    {
        $stmt = $this->db()->prepare('SELECT id, family_id, profile_json FROM import_profiles WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $profileId]);
        $existing = $stmt->fetch();
        if (!is_array($existing)) {
            throw new RuntimeException('Formatprofilen hittades inte.');
        }

        if ($existing['family_id'] === null) {
            if (!$ctx->isSystemAdmin) {
                throw new RuntimeException('Endast SYSTEM_ADMIN kan ändra globala formatmallar.');
            }
        } else {
            if (!$ctx->isFamilyAdmin() || (int) $existing['family_id'] !== $ctx->requireFamilyId()) {
                throw new RuntimeException('Åtkomst nekad till denna formatprofil.');
            }
        }

        $sets = [];
        $params = [':id' => $profileId];

        if (array_key_exists('source_name', $updates)) {
            $name = mb_substr(trim((string) $updates['source_name']), 0, 80);
            if ($name === '') {
                throw new InvalidArgumentException('Källnamn får inte vara tomt.');
            }
            $sets[] = 'source_name = :src';
            $params[':src'] = $name;
        }

        if (array_key_exists('is_verified', $updates)) {
            $sets[] = 'is_verified = :ver';
            $params[':ver'] = !empty($updates['is_verified']) ? 1 : 0;
        }

        if (array_key_exists('target_domain', $updates)) {
            $dom = strtoupper(trim((string) $updates['target_domain']));
            if (!in_array($dom, self::VALID_DOMAINS, true)) {
                throw new InvalidArgumentException('Ogiltig måldomän.');
            }
            $sets[] = 'target_domain = :dom';
            $params[':dom'] = $dom;
        }

        if (array_key_exists('default_account_id', $updates) && $existing['family_id'] !== null) {
            $daid = ($updates['default_account_id'] !== null && (int) $updates['default_account_id'] > 0)
                ? (int) $updates['default_account_id']
                : null;
            if ($daid !== null) {
                $chk = $this->db()->prepare('SELECT id FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1');
                $chk->execute([':aid' => $daid, ':fid' => (int) $existing['family_id']]);
                if ($chk->fetch() === false) {
                    throw new InvalidArgumentException('Valt standardkonto tillhör inte din familj.');
                }
            }
            $sets[] = 'default_account_id = :daid';
            $params[':daid'] = $daid;
        }

        if (isset($updates['profile_json']) && is_array($updates['profile_json'])) {
            $enc = json_encode($updates['profile_json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($enc !== false) {
                $sets[] = 'profile_json = :pjson';
                $params[':pjson'] = $enc;
            }
        }

        if ($sets !== []) {
            $this->db()->prepare('UPDATE import_profiles SET ' . implode(', ', $sets) . ' WHERE id = :id')
                ->execute($params);
        }

        $famId = $existing['family_id'] !== null ? (int) $existing['family_id'] : null;
        return $this->getProfileById($profileId, $famId) ?? [];
    }

    public function deleteProfile(TenantContext $ctx, int $profileId): void
    {
        $stmt = $this->db()->prepare('SELECT id, family_id FROM import_profiles WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $profileId]);
        $existing = $stmt->fetch();
        if (!is_array($existing)) {
            throw new RuntimeException('Formatprofilen hittades inte.');
        }

        if ($existing['family_id'] === null) {
            if (!$ctx->isSystemAdmin) {
                throw new RuntimeException('Endast SYSTEM_ADMIN kan radera globala formatmallar.');
            }
        } else {
            if (!$ctx->isFamilyAdmin() || (int) $existing['family_id'] !== $ctx->requireFamilyId()) {
                throw new RuntimeException('Åtkomst nekad till denna formatprofil.');
            }
        }

        $this->db()->prepare('DELETE FROM import_profiles WHERE id = :id')->execute([':id' => $profileId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAliases(int $familyId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT aa.id, aa.account_id, aa.source_name, aa.alias_label_masked, aa.created_at,
                    a.display_name AS account_display_name, a.account_number_masked, a.account_category
             FROM account_import_aliases aa
             INNER JOIN accounts a ON a.id = aa.account_id AND a.family_id = aa.family_id
             WHERE aa.family_id = :fid
             ORDER BY aa.source_name ASC, aa.alias_label_masked ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        return array_map(static fn (array $r): array => [
            'id'                    => (int) $r['id'],
            'account_id'            => (int) $r['account_id'],
            'account_display_name'  => (string) $r['account_display_name'],
            'account_number_masked' => (string) ($r['account_number_masked'] ?? ''),
            'account_category'      => (string) $r['account_category'],
            'source_name'           => (string) $r['source_name'],
            'alias_label_masked'    => (string) $r['alias_label_masked'],
            'created_at'            => (string) $r['created_at'],
        ], $stmt->fetchAll());
    }

    public function deleteAlias(TenantContext $ctx, int $aliasId): void
    {
        $familyId = $ctx->requireFamilyId();
        $stmt = $this->db()->prepare(
            'DELETE FROM account_import_aliases WHERE id = :id AND family_id = :fid'
        );
        $stmt->execute([':id' => $aliasId, ':fid' => $familyId]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('Kontoaliaset hittades inte i din familj.');
        }
    }

    /**
     * Globala verifierade standardmallar för Skandiabanken och Avanza.
     *
     * @return list<array<string, mixed>>
     */
    public static function globalSystemProfileDefinitions(): array
    {
        $defs = [
            [
                'source_name'   => 'Skandiabanken',
                'file_kind'     => 'CSV',
                'target_domain' => 'BANK_TRANSACTIONS',
                'headers'       => ['Bokföringsdag', 'Valutadag', 'Beskrivning', 'Belopp', 'Saldo'],
                'profile_json'  => [
                    'adapter'            => 'SKANDIABANKEN',
                    'header_row_index'   => 1,
                    'expected_headers'   => ['Bokföringsdag', 'Valutadag', 'Beskrivning', 'Belopp', 'Saldo'],
                    'column_map'         => [
                        'booking_date'        => 'Bokföringsdag',
                        'value_date'          => 'Valutadag',
                        'description'         => 'Beskrivning',
                        'amount'              => 'Belopp',
                        'running_balance_sek' => 'Saldo',
                    ],
                    'parsing_rules'      => [
                        'date_format'        => 'YYYY-MM-DD',
                        'decimal_separator'  => ',',
                        'invert_amount_sign' => false,
                    ],
                    'account_source'     => [
                        'mode'               => 'METADATA_CELL',
                        'metadata_row_index' => 0,
                    ],
                    'value_mappings'     => [],
                ],
            ],
            [
                'source_name'   => 'Skandiabanken',
                'file_kind'     => 'XLSX',
                'target_domain' => 'BANK_TRANSACTIONS',
                'headers'       => ['Bokf. datum', 'Beskrivning', 'Belopp', 'Saldo'],
                'profile_json'  => [
                    'adapter'            => 'SKANDIABANKEN',
                    'header_row_index'   => 3,
                    'expected_headers'   => ['Bokf. datum', 'Beskrivning', 'Belopp', 'Saldo'],
                    'column_map'         => [
                        'booking_date'        => 'Bokf. datum',
                        'description'         => 'Beskrivning',
                        'amount'              => 'Belopp',
                        'running_balance_sek' => 'Saldo',
                    ],
                    'parsing_rules'      => [
                        'date_format'        => 'YYYY-MM-DD',
                        'decimal_separator'  => ',',
                        'invert_amount_sign' => false,
                    ],
                    'account_source'     => [
                        'mode'               => 'METADATA_CELL',
                        'metadata_row_index' => 0,
                    ],
                    'value_mappings'     => [],
                ],
            ],
            [
                'source_name'   => 'Skandiabanken Kreditkort',
                'file_kind'     => 'XLSX',
                'target_domain' => 'BANK_TRANSACTIONS',
                'headers'       => ['Köpdatum', 'Inköpsställe', 'Belopp'],
                'profile_json'  => [
                    'adapter'            => 'SKANDIABANKEN',
                    'header_row_index'   => 0,
                    'expected_headers'   => ['Köpdatum', 'Inköpsställe', 'Belopp'],
                    'column_map'         => [
                        'booking_date' => 'Köpdatum',
                        'description'  => 'Inköpsställe',
                        'amount'       => 'Belopp',
                    ],
                    'parsing_rules'      => [
                        'date_format'        => 'YYYY-MM-DD',
                        'decimal_separator'  => ',',
                        'invert_amount_sign' => false,
                    ],
                    'account_source'     => [
                        'mode' => 'NONE',
                    ],
                    'value_mappings'     => [],
                ],
            ],
            [
                'source_name'   => 'Avanza',
                'file_kind'     => 'CSV',
                'target_domain' => 'INVESTMENT_TRANSACTIONS',
                'headers'       => ['Datum', 'Konto', 'Typ av transaktion', 'Värdepapper/beskrivning', 'Antal', 'Kurs', 'Belopp', 'Courtage', 'Valuta', 'ISIN'],
                'profile_json'  => [
                    'adapter'            => 'AVANZA',
                    'header_row_index'   => 0,
                    'expected_headers'   => ['Datum', 'Konto', 'Typ av transaktion', 'Värdepapper/beskrivning', 'Antal', 'Kurs', 'Belopp', 'Courtage', 'Valuta', 'ISIN'],
                    'column_map'         => [
                        'transaction_date' => 'Datum',
                        'account'          => 'Konto',
                        'broker_type_raw'  => 'Typ av transaktion',
                        'instrument_name'  => 'Värdepapper/beskrivning',
                        'quantity'         => 'Antal',
                        'price_native'     => 'Kurs',
                        'amount_sek'       => 'Belopp',
                        'fee_sek'          => 'Courtage',
                        'currency'         => 'Valuta',
                        'isin'             => 'ISIN',
                    ],
                    'parsing_rules'      => [
                        'date_format'        => 'YYYY-MM-DD',
                        'decimal_separator'  => ',',
                        'invert_amount_sign' => false,
                    ],
                    'account_source'     => [
                        'mode'        => 'COLUMN',
                        'column_name' => 'Konto',
                    ],
                    'value_mappings'     => [],
                ],
            ],
            [
                'source_name'   => 'Avanza',
                'file_kind'     => 'CSV',
                'target_domain' => 'INVESTMENT_TRANSACTIONS',
                'headers'       => ['Datum', 'Konto', 'Typ av transaktion', 'Värdepapper/beskrivning', 'Antal', 'Kurs', 'Belopp', 'Courtage', 'Valuta', 'ISIN', 'Resultat'],
                'profile_json'  => [
                    'adapter'            => 'AVANZA',
                    'header_row_index'   => 0,
                    'expected_headers'   => ['Datum', 'Konto', 'Typ av transaktion', 'Värdepapper/beskrivning', 'Antal', 'Kurs', 'Belopp', 'Courtage', 'Valuta', 'ISIN', 'Resultat'],
                    'column_map'         => [
                        'transaction_date'    => 'Datum',
                        'account'             => 'Konto',
                        'broker_type_raw'     => 'Typ av transaktion',
                        'instrument_name'     => 'Värdepapper/beskrivning',
                        'quantity'            => 'Antal',
                        'price_native'        => 'Kurs',
                        'amount_sek'          => 'Belopp',
                        'fee_sek'             => 'Courtage',
                        'currency'            => 'Valuta',
                        'isin'                => 'ISIN',
                        'realized_result_sek' => 'Resultat',
                    ],
                    'parsing_rules'      => [
                        'date_format'        => 'YYYY-MM-DD',
                        'decimal_separator'  => ',',
                        'invert_amount_sign' => false,
                    ],
                    'account_source'     => [
                        'mode'        => 'COLUMN',
                        'column_name' => 'Konto',
                    ],
                    'value_mappings'     => [],
                ],
            ],
            [
                'source_name'   => 'Avanza',
                'file_kind'     => 'CSV',
                'target_domain' => 'INVESTMENT_TRANSACTIONS',
                'headers'       => ['Datum', 'Konto', 'Typ av transaktion', 'Värdepapper/beskrivning', 'Antal', 'Kurs', 'Belopp', 'Transaktionsvaluta', 'Courtage', 'Valutakurs', 'Instrumentvaluta', 'ISIN', 'Resultat'],
                'profile_json'  => [
                    'adapter'            => 'AVANZA',
                    'header_row_index'   => 0,
                    'expected_headers'   => ['Datum', 'Konto', 'Typ av transaktion', 'Värdepapper/beskrivning', 'Antal', 'Kurs', 'Belopp', 'Transaktionsvaluta', 'Courtage', 'Valutakurs', 'Instrumentvaluta', 'ISIN', 'Resultat'],
                    'column_map'         => [
                        'transaction_date'     => 'Datum',
                        'account'              => 'Konto',
                        'broker_type_raw'      => 'Typ av transaktion',
                        'instrument_name'      => 'Värdepapper/beskrivning',
                        'quantity'             => 'Antal',
                        'price_native'         => 'Kurs',
                        'amount_sek'           => 'Belopp',
                        'transaction_currency' => 'Transaktionsvaluta',
                        'fee_sek'              => 'Courtage',
                        'fx_rate'              => 'Valutakurs',
                        'instrument_currency'  => 'Instrumentvaluta',
                        'isin'                 => 'ISIN',
                        'realized_result_sek'  => 'Resultat',
                    ],
                    'parsing_rules'      => [
                        'date_format'        => 'YYYY-MM-DD',
                        'decimal_separator'  => ',',
                        'invert_amount_sign' => false,
                    ],
                    'account_source'     => [
                        'mode'        => 'COLUMN',
                        'column_name' => 'Konto',
                    ],
                    'value_mappings'     => [],
                ],
            ],
            [
                'source_name'   => 'Avanza',
                'file_kind'     => 'CSV',
                'target_domain' => 'INVESTMENT_POSITIONS',
                'headers'       => ['Konto', 'Namn', 'Volym', 'GAV', 'Marknadsvärde', 'Valuta', 'ISIN', 'Typ'],
                'profile_json'  => [
                    'adapter'            => 'AVANZA',
                    'header_row_index'   => 0,
                    'expected_headers'   => ['Konto', 'Namn', 'Volym', 'GAV', 'Marknadsvärde', 'Valuta', 'ISIN', 'Typ'],
                    'column_map'         => [
                        'account'          => 'Konto',
                        'instrument_name'  => 'Namn',
                        'quantity'         => 'Volym',
                        'avg_cost_sek'     => 'GAV',
                        'market_value_sek' => 'Marknadsvärde',
                        'currency'         => 'Valuta',
                        'isin'             => 'ISIN',
                        'asset_type'       => 'Typ',
                    ],
                    'parsing_rules'      => [
                        'date_format'        => 'YYYY-MM-DD',
                        'decimal_separator'  => ',',
                        'invert_amount_sign' => false,
                    ],
                    'account_source'     => [
                        'mode'        => 'COLUMN',
                        'column_name' => 'Konto',
                    ],
                    'value_mappings'     => [],
                ],
            ],
            [
                'source_name'   => 'Avanza',
                'file_kind'     => 'CSV',
                'target_domain' => 'INVESTMENT_POSITIONS',
                'headers'       => ['Kontonummer', 'Namn', 'Kortnamn', 'Volym', 'Marknadsvärde', 'GAV (SEK)', 'GAV', 'Valuta', 'Land', 'ISIN', 'Marknad', 'Typ'],
                'profile_json'  => [
                    'adapter'            => 'AVANZA',
                    'header_row_index'   => 0,
                    'expected_headers'   => ['Kontonummer', 'Namn', 'Kortnamn', 'Volym', 'Marknadsvärde', 'GAV (SEK)', 'GAV', 'Valuta', 'Land', 'ISIN', 'Marknad', 'Typ'],
                    'column_map'         => [
                        'account'          => 'Kontonummer',
                        'instrument_name'  => 'Namn',
                        'ticker'           => 'Kortnamn',
                        'quantity'         => 'Volym',
                        'market_value_sek' => 'Marknadsvärde',
                        'avg_cost_sek'     => 'GAV (SEK)',
                        'currency'         => 'Valuta',
                        'country'          => 'Land',
                        'isin'             => 'ISIN',
                        'market_mic'       => 'Marknad',
                        'asset_type'       => 'Typ',
                    ],
                    'parsing_rules'      => [
                        'date_format'        => 'YYYY-MM-DD',
                        'decimal_separator'  => ',',
                        'invert_amount_sign' => false,
                    ],
                    'account_source'     => [
                        'mode'        => 'COLUMN',
                        'column_name' => 'Kontonummer',
                    ],
                    'value_mappings'     => [],
                ],
            ],
        ];

        foreach ($defs as &$d) {
            $d['format_fingerprint'] = self::computeFingerprint($d['file_kind'], $d['headers']);
        }
        unset($d);

        return $defs;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadCandidateProfiles(int $familyId, string $fileKind): array
    {
        // Strikt prioriteringsordning:
        //   0 = familjens egen verifierade profil (family_id = :fid AND is_verified = 1)
        //   1 = aktiv global systemmall (family_id IS NULL AND is_verified = 1)
        //   2 = övriga (overifierad familjeprofil)
        // Inaktiverade globala mallar (family_id IS NULL AND is_verified = 0) matchas aldrig.
        $stmt = $this->db()->prepare(
            'SELECT id, family_id, source_name, file_kind, target_domain,
                    format_fingerprint, profile_json, default_account_id,
                    is_verified, last_used_at, created_at, updated_at,
                    NULL AS default_account_name, NULL AS default_account_masked,
                    0 AS alias_count,
                    0 AS has_global_match
             FROM import_profiles
             WHERE (family_id = :fid OR (family_id IS NULL AND is_verified = 1))
               AND file_kind = :fk
             ORDER BY CASE
                 WHEN family_id IS NOT NULL AND is_verified = 1 THEN 0
                 WHEN family_id IS NULL AND is_verified = 1 THEN 1
                 ELSE 2
             END ASC, last_used_at DESC, id DESC'
        );
        $stmt->execute([':fid' => $familyId, ':fk' => $fileKind]);
        $hydrated = array_map([$this, 'hydrateProfileRow'], $stmt->fetchAll());

        // Samla alla globala fingeravtryck som finns i DB (inkl. inaktiverade is_verified = 0)
        // så manuell inaktivering i /sysadmin alltid respekteras.
        $existingGlobalFps = [];
        try {
            $gStmt = $this->db()->prepare(
                'SELECT format_fingerprint FROM import_profiles WHERE family_id IS NULL AND file_kind = :fk'
            );
            $gStmt->execute([':fk' => $fileKind]);
            foreach ($gStmt->fetchAll(PDO::FETCH_COLUMN) as $fpVal) {
                if (is_string($fpVal) && $fpVal !== '') {
                    $existingGlobalFps[$fpVal] = true;
                }
            }
        } catch (\Throwable) {
            // Ignorera i isolerade tester utan kolumnen
        }

        // Lägg inbyggda CSV/XLSX-systemmallar (t.ex. Avanza 13-kolumners CSV) som fallback
        // om de ännu inte hunnit seedas via SQL-migrering i produktionsdatabasen.
        foreach (self::globalSystemProfileDefinitions() as $def) {
            if (strtoupper((string) ($def['file_kind'] ?? '')) !== strtoupper($fileKind)) {
                continue;
            }
            $fp = (string) ($def['format_fingerprint'] ?? '');
            if ($fp === '' || isset($existingGlobalFps[$fp])) {
                continue;
            }
            $hydrated[] = [
                'id'                     => null,
                'family_id'              => null,
                'is_global'              => true,
                'has_global_match'       => false,
                'source_name'            => (string) $def['source_name'],
                'file_kind'              => (string) $def['file_kind'],
                'target_domain'          => (string) $def['target_domain'],
                'format_fingerprint'     => $fp,
                'profile_json'           => $def['profile_json'],
                'default_account_id'     => null,
                'default_account_name'   => null,
                'default_account_masked' => null,
                'is_verified'            => true,
                'alias_count'            => 0,
                'last_used_at'           => null,
                'created_at'             => '',
                'updated_at'             => '',
            ];
        }

        return $hydrated;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateProfileRow(array $row): array
    {
        $decoded = is_string($row['profile_json']) ? json_decode($row['profile_json'], true) : $row['profile_json'];
        $pJson = is_array($decoded) ? $decoded : [];
        $fileKind = (string) $row['file_kind'];
        $isDocBlueprint = DocumentTemplateService::isDocumentBlueprintProfile($pJson, $fileKind);
        $templateName = $isDocBlueprint && !empty($pJson['template_name'])
            ? (string) $pJson['template_name']
            : (string) $row['source_name'];
        return [
            'id'                     => (int) $row['id'],
            'family_id'              => $row['family_id'] !== null ? (int) $row['family_id'] : null,
            'is_global'              => $row['family_id'] === null,
            'has_global_match'       => (int) ($row['has_global_match'] ?? 0) === 1,
            'source_name'            => (string) $row['source_name'],
            'template_name'          => $templateName,
            'is_document_blueprint'  => $isDocBlueprint,
            'file_kind'              => $fileKind,
            'target_domain'          => (string) $row['target_domain'],
            'format_fingerprint'     => (string) $row['format_fingerprint'],
            'profile_json'           => $pJson,
            'default_account_id'     => $row['default_account_id'] !== null ? (int) $row['default_account_id'] : null,
            'default_account_name'   => $row['default_account_name'] ?? null,
            'default_account_masked' => $row['default_account_masked'] ?? null,
            'is_verified'            => (int) $row['is_verified'] === 1,
            'alias_count'            => (int) ($row['alias_count'] ?? 0),
            'last_used_at'           => $row['last_used_at'] ?? null,
            'created_at'             => (string) ($row['created_at'] ?? ''),
            'updated_at'             => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /**
     * @param list<string> $headers
     * @return list<string>
     */
    private function normalizeHeaderSet(array $headers): array
    {
        $set = [];
        foreach ($headers as $h) {
            $n = BankRowNormalizer::normalizeHeader((string) $h);
            if ($n !== '') {
                $set[$n] = true;
            }
        }
        return array_keys($set);
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private function computeHeaderOverlapPct(array $a, array $b): int
    {
        $inter = count(array_intersect($a, $b));
        $union = count(array_unique(array_merge($a, $b)));
        if ($union === 0) {
            return 0;
        }
        return (int) round(($inter / $union) * 100);
    }
}
