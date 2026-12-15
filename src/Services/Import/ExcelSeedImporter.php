<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Budget\CategoryService;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Engångsimport av kategoriträd, prioriterade kategoriregler (Ekonomiuppföljning v4.xlsm, fliken "Hjälp data")
 * samt månadsbudgetar 2025–2026 (Budgetuträkning 2026 ny.xlsx, fliken "Inmatning budget").
 *
 * Säkerhetskrav:
 * - Importerar ALDRIG historiska transaktioner från Excel-filerna.
 * - Raderar alltid temporär källfil i try ... finally (@unlink).
 * - Loggar importen i import_batches (source_type = 'EXCEL_SEED').
 */
final class ExcelSeedImporter
{
    public const MODE_AUTO = 'AUTO';
    public const MODE_RULES = 'RULES';
    public const MODE_BUDGET = 'BUDGET';

    /** Kända tvetydiga leverantörer där always_review = 1 alltid ska sättas */
    private const AMBIGUOUS_PATTERNS = [
        'ellevio',
        'fortum',
        'vattenfall',
    ];

    /** Svenska och engelska månadsnamn till månadsnummer 1–12 */
    private const MONTH_MAP = [
        'jan'       => 1,  'januari'   => 1,  'january'   => 1,
        'feb'       => 2,  'februari'  => 2,  'february'  => 2,
        'mar'       => 3,  'mars'      => 3,  'march'     => 3,
        'apr'       => 4,  'april'     => 4,
        'maj'       => 5,  'may'       => 5,
        'jun'       => 6,  'juni'      => 6,  'june'      => 6,
        'jul'       => 7,  'juli'      => 7,  'july'      => 7,
        'aug'       => 8,  'augusti'   => 8,  'august'    => 8,
        'sep'       => 9,  'sept'      => 9,  'september' => 9,
        'okt'       => 10, 'oktober'   => 10, 'oct'       => 10, 'october' => 10,
        'nov'       => 11, 'november'  => 11,
        'dec'       => 12, 'december'  => 12,
    ];

    private const NORDIC_PALETTE = [
        '#0F766E', '#2563EB', '#D97706', '#7C3AED', '#059669', '#475569', '#E11D48',
    ];

    private ?PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    /**
     * Parsar en temporär .xlsx/.xlsm-fil och RADERAR den omedelbart i try ... finally.
     * Kan användas fristående i CLI-tester utan databas.
     *
     * @return array{
     *   sheets_found: list<string>,
     *   rules_data: array{categories: list<array{group: string, flow_type: string, category: string}>, rules: list<array{priority: int, pattern: string, group: string, category: string, always_review: bool}>},
     *   budget_data: array{years: array<int, list<array{group: string, category: string, months: array<int, string>}>>}
     * }
     */
    public function parseAndCleanupFile(
        string $tmpFilePath,
        string $mode = self::MODE_AUTO,
        ?int $fallbackBudgetYear = null,
        string $originalFilename = ''
    ): array {
        $resolvedMode = strtoupper(trim($mode));
        if (!in_array($resolvedMode, [self::MODE_AUTO, self::MODE_RULES, self::MODE_BUDGET], true)) {
            $resolvedMode = self::MODE_AUTO;
        }

        try {
            $reader = new XlsxReader($tmpFilePath);
            $sheetsFound = $reader->getSheetNames();

            $rulesData = ['categories' => [], 'rules' => []];
            $budgetData = ['years' => []];

            $helpSheet = $reader->findSheetName('Hjälp data')
                ?? $reader->findSheetName('Hjälpdata')
                ?? $reader->findSheetName('Regler');

            $budgetSheet = $reader->findSheetName('Inmatning budget')
                ?? $reader->findSheetName('Budget');

            if ($resolvedMode === self::MODE_RULES || ($resolvedMode === self::MODE_AUTO && $helpSheet !== null)) {
                if ($helpSheet === null) {
                    throw new RuntimeException('Kunde inte hitta fliken "Hjälp data" i uppladdad Excel-fil.');
                }
                $rows = $reader->readSheetRows($helpSheet);
                $rulesData = self::parseRulesSheetRows($rows);
            }

            if ($resolvedMode === self::MODE_BUDGET || ($resolvedMode === self::MODE_AUTO && $budgetSheet !== null)) {
                if ($budgetSheet === null) {
                    throw new RuntimeException('Kunde inte hitta fliken "Inmatning budget" i uppladdad Excel-fil.');
                }
                $inferredYear = $fallbackBudgetYear ?? self::inferYearFromFilename($originalFilename) ?? (int) date('Y');
                $rows = $reader->readSheetRows($budgetSheet);
                $budgetData = self::parseBudgetSheetRows($rows, $inferredYear);
            }

            if (
                $rulesData['categories'] === []
                && $rulesData['rules'] === []
                && $budgetData['years'] === []
            ) {
                throw new RuntimeException(
                    'Inga igenkända regler eller budgetrader hittades. Kontrollera att filen innehåller fliken "Hjälp data" eller "Inmatning budget".'
                );
            }

            return [
                'sheets_found' => $sheetsFound,
                'rules_data'   => $rulesData,
                'budget_data'  => $budgetData,
            ];
        } finally {
            if (is_file($tmpFilePath)) {
                @unlink($tmpFilePath);
            }
        }
    }

    /**
     * Importerar uppladdad Excel-seed till databasen för verifierad tenant och raderar alltid källfilen.
     *
     * @return array<string, mixed>
     */
    public function importFromTempFile(
        TenantContext $ctx,
        string $tmpFilePath,
        string $originalFilename,
        string $mode = self::MODE_AUTO,
        ?int $fallbackBudgetYear = null
    ): array {
        $familyId = $ctx->requireFamilyId();
        $pdo = $this->pdo ?? Database::connection();
        $safeFilename = mb_substr(PiiScrubber::scrubString(basename($originalFilename)), 0, 255);
        $fileHash = is_file($tmpFilePath) ? (hash_file('sha256', $tmpFilePath) ?: null) : null;

        // Skapa batch-post innan parsning så även misslyckade försök spåras
        $batchStmt = $pdo->prepare(
            "INSERT INTO import_batches (
                family_id, account_id, source_type, original_filename, file_hash_sha256, status, uploaded_by_user_id
             ) VALUES (
                :fid, NULL, 'EXCEL_SEED', :fname, :hash, 'STAGING', :uid
             )"
        );
        $batchStmt->execute([
            ':fid'   => $familyId,
            ':fname' => $safeFilename,
            ':hash'  => $fileHash,
            ':uid'   => $ctx->userId,
        ]);
        $batchId = (int) $pdo->lastInsertId();

        try {
            // parseAndCleanupFile garanterar @unlink($tmpFilePath) i finally!
            $parsed = $this->parseAndCleanupFile($tmpFilePath, $mode, $fallbackBudgetYear, $safeFilename);
            $stats = $this->persistParsedSeed($pdo, $ctx, $parsed);

            $totalRows = $stats['categories_upserted'] + $stats['rules_upserted'] + $stats['budget_lines_upserted'];
            $summaryJson = PiiScrubber::scrubToJson($stats);

            $pdo->prepare(
                "UPDATE import_batches
                 SET status = 'COMMITTED',
                     total_rows = :total,
                     inserted_new = :inserted,
                     skipped_duplicates = :updated,
                     summary_json = :summary,
                     committed_at = NOW()
                 WHERE id = :id AND family_id = :fid"
            )->execute([
                ':total'    => $totalRows,
                ':inserted' => $stats['groups_created'] + $stats['categories_created'] + $stats['rules_created'] + $stats['budget_lines_upserted'],
                ':updated'  => $stats['rules_updated'],
                ':summary'  => $summaryJson,
                ':id'       => $batchId,
                ':fid'      => $familyId,
            ]);

            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                'IMPORT_EXCEL_SEED_COMMITTED',
                'import_batch',
                (string) $batchId,
                $stats
            );

            return [
                'batch_id'         => $batchId,
                'filename'         => $safeFilename,
                'source_deleted'   => !is_file($tmpFilePath),
                'sheets_found'     => $parsed['sheets_found'],
                'stats'            => $stats,
            ];
        } catch (Throwable $e) {
            if (is_file($tmpFilePath)) {
                @unlink($tmpFilePath);
            }

            $pdo->prepare(
                "UPDATE import_batches
                 SET status = 'FAILED', summary_json = :summary
                 WHERE id = :id AND family_id = :fid"
            )->execute([
                ':summary' => PiiScrubber::scrubToJson(['error' => $e->getMessage()]),
                ':id'      => $batchId,
                ':fid'     => $familyId,
            ]);

            throw $e;
        }
    }

    /**
     * Ren deterministisk parser för fliken "Hjälp data" (kategoriträd + 232 prioriterade regler).
     *
     * @param list<array<int, string>> $rows
     * @return array{
     *   categories: list<array{group: string, flow_type: string, category: string}>,
     *   rules: list<array{priority: int, pattern: string, group: string, category: string, always_review: bool}>
     * }
     */
    public static function parseRulesSheetRows(array $rows): array
    {
        $categoriesMap = [];
        $rules = [];

        $headerRowIdx = null;
        $colGroup = null;
        $colCategory = null;
        $colPattern = null;
        $colPriority = null;

        // Sök rubrikrad bland de första 25 raderna
        $scanLimit = min(25, count($rows));
        for ($r = 0; $r < $scanLimit; $r++) {
            $row = $rows[$r];
            $foundGroup = null;
            $foundCat = null;
            $foundPattern = null;
            $foundPrio = null;

            foreach ($row as $colIdx => $cell) {
                $norm = mb_strtolower(trim($cell), 'UTF-8');
                if ($norm === '') {
                    continue;
                }
                if ($foundGroup === null && preg_match('/^(huvudkategori|kategori\s*grupp|grupp|main\s*category)$/u', $norm) === 1) {
                    $foundGroup = $colIdx;
                } elseif ($foundCat === null && preg_match('/^(underkategori|subkategori|kategori|target\s*category)$/u', $norm) === 1) {
                    $foundCat = $colIdx;
                } elseif ($foundPattern === null && preg_match('/^(nyckelord|sökord|mönster|text|beskrivning|regel|pattern|keyword|mottagare)$/u', $norm) === 1) {
                    $foundPattern = $colIdx;
                } elseif ($foundPrio === null && preg_match('/^(prio|prioritet|ordning|priority)$/u', $norm) === 1) {
                    $foundPrio = $colIdx;
                }
            }

            if (($foundPattern !== null && $foundCat !== null) || ($foundGroup !== null && $foundCat !== null)) {
                $headerRowIdx = $r;
                $colGroup = $foundGroup;
                $colCategory = $foundCat;
                $colPattern = $foundPattern;
                $colPriority = $foundPrio;
                break;
            }
        }

        // Fallback om fliken saknar tydlig rubrikrad: antag [0 => pattern/group, 1 => group/category, 2 => category]
        if ($headerRowIdx === null) {
            $headerRowIdx = -1;
            $colPattern = 0;
            $colGroup = 1;
            $colCategory = 2;
        }

        $autoPrio = 10;
        $seenRules = [];

        for ($r = $headerRowIdx + 1, $n = count($rows); $r < $n; $r++) {
            $row = $rows[$r];
            $group = $colGroup !== null ? trim((string) ($row[$colGroup] ?? '')) : '';
            $category = $colCategory !== null ? trim((string) ($row[$colCategory] ?? '')) : '';
            $pattern = $colPattern !== null ? trim((string) ($row[$colPattern] ?? '')) : '';

            // Hoppa över upprepade rubrikrader eller tomma rader
            if ($category === '' && $pattern === '') {
                continue;
            }
            if (preg_match('/^(huvudkategori|underkategori|nyckelord|sökord)$/iu', $category) === 1) {
                continue;
            }

            if ($group === '' && $category !== '') {
                $group = 'Övrigt';
            }

            if ($group !== '' && $category !== '') {
                $catKey = mb_strtolower($group . '::' . $category, 'UTF-8');
                if (!isset($categoriesMap[$catKey])) {
                    $categoriesMap[$catKey] = [
                        'group'     => mb_substr($group, 0, 100),
                        'flow_type' => CategoryService::inferFlowType($group),
                        'category'  => mb_substr($category, 0, 100),
                    ];
                }
            }

            if ($pattern !== '' && $category !== '') {
                $normPattern = mb_strtolower($pattern, 'UTF-8');
                if (isset($seenRules[$normPattern])) {
                    continue;
                }
                $seenRules[$normPattern] = true;

                $prioVal = $autoPrio;
                if ($colPriority !== null && isset($row[$colPriority]) && is_numeric(trim($row[$colPriority]))) {
                    $prioVal = max(1, min(65000, (int) $row[$colPriority]));
                } else {
                    $autoPrio += 10;
                }

                $rules[] = [
                    'priority'      => $prioVal,
                    'pattern'       => mb_substr($pattern, 0, 191),
                    'group'         => mb_substr($group !== '' ? $group : 'Övrigt', 0, 100),
                    'category'      => mb_substr($category, 0, 100),
                    'always_review' => self::isAmbiguousSupplier($pattern),
                ];
            }
        }

        return [
            'categories' => array_values($categoriesMap),
            'rules'      => $rules,
        ];
    }

    /**
     * Ren deterministisk parser för fliken "Inmatning budget" (månadsbudgetar 2025–2026).
     * Stöder både enkelårs- och flerårssektioner i samma flik.
     *
     * @param list<array<int, string>> $rows
     * @return array{years: array<int, list<array{group: string, category: string, months: array<int, string>}>>}
     */
    public static function parseBudgetSheetRows(array $rows, int $defaultYear): array
    {
        $years = [];
        $currentYear = $defaultYear;
        $currentGroup = 'Övrigt';
        $monthColumns = []; // colIdx => monthNo (1..12)
        $groupCol = null;
        $categoryCol = 0;

        foreach ($rows as $row) {
            // 1. Detektera årsrubrik (t.ex. "Budget 2025", "2026")
            $detectedYear = self::detectYearInRow($row);

            // 2. Detektera månadsrubrikrad (minst 6 månader på samma rad)
            $foundMonths = [];
            foreach ($row as $colIdx => $cell) {
                $norm = mb_strtolower(trim($cell), 'UTF-8');
                $norm = rtrim($norm, '.');
                if (isset(self::MONTH_MAP[$norm])) {
                    $foundMonths[$colIdx] = self::MONTH_MAP[$norm];
                } elseif (preg_match('/^(20\d{2})[-–\/](0?[1-9]|1[0-2])$/', $norm, $ym) === 1) {
                    $detectedYear = (int) $ym[1];
                    $foundMonths[$colIdx] = (int) $ym[2];
                }
            }

            if (count($foundMonths) >= 6) {
                if ($detectedYear !== null) {
                    $currentYear = $detectedYear;
                }
                $monthColumns = $foundMonths;
                $firstMonthCol = min(array_keys($monthColumns));

                // Bestäm vilka kolumner före första månadskolumnen som är grupp/underkategori
                $groupCol = null;
                $categoryCol = 0;
                for ($c = 0; $c < $firstMonthCol; $c++) {
                    $hdr = mb_strtolower(trim((string) ($row[$c] ?? '')), 'UTF-8');
                    if (preg_match('/huvudkategori|grupp/u', $hdr) === 1) {
                        $groupCol = $c;
                    } elseif (preg_match('/underkategori|kategori|post/u', $hdr) === 1) {
                        $categoryCol = $c;
                    }
                }
                if ($groupCol === null && $firstMonthCol >= 2 && $categoryCol === 0) {
                    // Om två textkolumner finns före Jan, kolla om båda används
                    $groupCol = 0;
                    $categoryCol = 1;
                }
                continue;
            }

            if ($detectedYear !== null && $monthColumns === []) {
                $currentYear = $detectedYear;
                continue;
            }

            if ($monthColumns === []) {
                continue;
            }

            // Om en ren årsavdelare dyker upp mitt i arket utan månadsbelopp, byt aktivt år
            if ($detectedYear !== null && !self::rowHasNumericValues($row, array_keys($monthColumns))) {
                $currentYear = $detectedYear;
                continue;
            }

            $rawGroup = $groupCol !== null ? trim((string) ($row[$groupCol] ?? '')) : '';
            $rawCat = trim((string) ($row[$categoryCol] ?? ''));

            // Om två-kolumnslayout men bara kolumn 0 har text: kolla om det är en grupprubrik eller enbart kategorinamn
            if ($rawGroup !== '' && $rawCat === '' && !self::rowHasNumericValues($row, array_keys($monthColumns))) {
                if (!self::isSummaryRowLabel($rawGroup)) {
                    $currentGroup = $rawGroup;
                }
                continue;
            }

            if ($rawCat === '' && $rawGroup !== '' && self::rowHasNumericValues($row, array_keys($monthColumns))) {
                $rawCat = $rawGroup;
                $rawGroup = $currentGroup;
            }

            if ($rawCat === '') {
                continue;
            }

            if (self::isSummaryRowLabel($rawCat) || self::isSummaryRowLabel($rawGroup)) {
                continue;
            }

            if (!self::rowHasNumericValues($row, array_keys($monthColumns))) {
                // Ren sektions-/huvudkategorirubrik (utan siffror i månadskolumnerna)
                $currentGroup = $rawCat;
                continue;
            }

            if ($rawGroup !== '') {
                $currentGroup = $rawGroup;
            }

            $months = [];
            $hasAnyNonZero = false;
            for ($m = 1; $m <= 12; $m++) {
                $months[$m] = '0.00';
            }

            foreach ($monthColumns as $colIdx => $monthNo) {
                $rawVal = trim((string) ($row[$colIdx] ?? ''));
                if ($rawVal === '' || $rawVal === '-' || $rawVal === '−') {
                    continue;
                }
                try {
                    // Lagra budgetbelopp som positiva belopp per kategori (abs vid ev. negativa utgiftsrader i Excel)
                    $normalized = DecimalMath::abs($rawVal, 2);
                    $months[$monthNo] = $normalized;
                    if (!DecimalMath::isZero($normalized, 2)) {
                        $hasAnyNonZero = true;
                    }
                } catch (InvalidArgumentException) {
                    // Ignorera icke-numerisk text i cell
                }
            }

            if ($hasAnyNonZero) {
                $years[$currentYear][] = [
                    'group'    => mb_substr($currentGroup !== '' ? $currentGroup : 'Övrigt', 0, 100),
                    'category' => mb_substr($rawCat, 0, 100),
                    'months'   => $months,
                ];
            }
        }

        ksort($years);
        return ['years' => $years];
    }

    public static function isAmbiguousSupplier(string $pattern): bool
    {
        $lower = mb_strtolower(trim($pattern), 'UTF-8');
        foreach (self::AMBIGUOUS_PATTERNS as $supplier) {
            if (str_contains($lower, $supplier)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $parsed
     * @return array<string, mixed>
     */
    private function persistParsedSeed(PDO $pdo, TenantContext $ctx, array $parsed): array
    {
        $familyId = $ctx->requireFamilyId();

        return Database::transaction(static function (PDO $tx) use ($familyId, $ctx, $parsed): array {
            $groupsCreated = 0;
            $categoriesCreated = 0;
            $categoriesUpserted = 0;
            $rulesCreated = 0;
            $rulesUpdated = 0;
            $budgetYearsImported = [];
            $budgetLinesUpserted = 0;

            // Ladda befintliga huvud- och underkategorier för familjen
            $groupCache = []; // lower(name) => id
            $gStmt = $tx->prepare('SELECT id, name FROM category_groups WHERE family_id = :fid');
            $gStmt->execute([':fid' => $familyId]);
            foreach ($gStmt->fetchAll() as $g) {
                $groupCache[mb_strtolower((string) $g['name'], 'UTF-8')] = (int) $g['id'];
            }

            $catCache = []; // lower(name) => ['id' => int, 'group_id' => int]
            $catByGroupCache = []; // group_id . '::' . lower(name) => id
            $cStmt = $tx->prepare('SELECT id, category_group_id, name FROM categories WHERE family_id = :fid');
            $cStmt->execute([':fid' => $familyId]);
            foreach ($cStmt->fetchAll() as $c) {
                $cnameLower = mb_strtolower((string) $c['name'], 'UTF-8');
                $gid = (int) $c['category_group_id'];
                $cid = (int) $c['id'];
                $catCache[$cnameLower] = ['id' => $cid, 'group_id' => $gid];
                $catByGroupCache[$gid . '::' . $cnameLower] = $cid;
            }

            $maxGroupSort = (int) $tx->query('SELECT COALESCE(MAX(sort_order), 0) FROM category_groups WHERE family_id = ' . $familyId)->fetchColumn();
            $paletteIdx = count($groupCache);

            $insertGroup = $tx->prepare(
                'INSERT INTO category_groups (family_id, name, flow_type, color_hex, sort_order, is_active)
                 VALUES (:fid, :name, :flow, :color, :sort, 1)'
            );
            $insertCategory = $tx->prepare(
                'INSERT INTO categories (family_id, category_group_id, name, sort_order, is_active)
                 VALUES (:fid, :gid, :name, :sort, 1)'
            );

            $resolveCategory = static function (string $groupName, string $catName, ?string $flowOverride = null) use (
                $tx,
                $familyId,
                &$groupCache,
                &$catCache,
                &$catByGroupCache,
                &$maxGroupSort,
                &$paletteIdx,
                &$groupsCreated,
                &$categoriesCreated,
                &$categoriesUpserted,
                $insertGroup,
                $insertCategory
            ): int {
                $cleanGroup = trim($groupName) !== '' ? trim($groupName) : 'Övrigt';
                $cleanCat = trim($catName);
                $groupLower = mb_strtolower($cleanGroup, 'UTF-8');
                $catLower = mb_strtolower($cleanCat, 'UTF-8');

                // Matcha befintlig underkategori vid budgetimport om gruppen är generisk
                if ($groupLower === 'övrigt' && isset($catCache[$catLower])) {
                    $categoriesUpserted++;
                    return $catCache[$catLower]['id'];
                }

                if (!isset($groupCache[$groupLower])) {
                    $maxGroupSort += 10;
                    $color = self::NORDIC_PALETTE[$paletteIdx % count(self::NORDIC_PALETTE)];
                    $paletteIdx++;
                    $flow = $flowOverride ?? CategoryService::inferFlowType($cleanGroup);

                    $insertGroup->execute([
                        ':fid'   => $familyId,
                        ':name'  => $cleanGroup,
                        ':flow'  => $flow,
                        ':color' => $color,
                        ':sort'  => $maxGroupSort,
                    ]);
                    $groupCache[$groupLower] = (int) $tx->lastInsertId();
                    $groupsCreated++;
                }

                $groupId = $groupCache[$groupLower];
                $compositeKey = $groupId . '::' . $catLower;

                if (!isset($catByGroupCache[$compositeKey])) {
                    $insertCategory->execute([
                        ':fid'  => $familyId,
                        ':gid'  => $groupId,
                        ':name' => $cleanCat,
                        ':sort' => (count($catCache) + 1) * 10,
                    ]);
                    $catId = (int) $tx->lastInsertId();
                    $catByGroupCache[$compositeKey] = $catId;
                    $catCache[$catLower] = ['id' => $catId, 'group_id' => $groupId];
                    $categoriesCreated++;
                }

                $categoriesUpserted++;
                return $catByGroupCache[$compositeKey];
            };

            // 1. Kategorier från Hjälp data
            foreach ($parsed['rules_data']['categories'] as $catDef) {
                $resolveCategory($catDef['group'], $catDef['category'], $catDef['flow_type']);
            }

            // 2. Prioriterade kategoriseringsregler (idempotent per family_id + match_type + pattern)
            $findRule = $tx->prepare(
                "SELECT id FROM categorization_rules
                 WHERE family_id = :fid AND match_type = 'CONTAINS' AND LOWER(pattern) = LOWER(:pattern)
                 LIMIT 1"
            );
            $insertRule = $tx->prepare(
                "INSERT INTO categorization_rules (
                    family_id, priority, match_type, pattern, target_category_id, always_review, is_active
                 ) VALUES (
                    :fid, :prio, 'CONTAINS', :pattern, :cat_id, :always_review, 1
                 )"
            );
            $updateRule = $tx->prepare(
                'UPDATE categorization_rules
                 SET priority = :prio, target_category_id = :cat_id, always_review = :always_review, is_active = 1
                 WHERE id = :id AND family_id = :fid'
            );

            foreach ($parsed['rules_data']['rules'] as $rule) {
                $catId = $resolveCategory($rule['group'], $rule['category']);
                $findRule->execute([':fid' => $familyId, ':pattern' => $rule['pattern']]);
                $existingRule = $findRule->fetch();

                if (is_array($existingRule)) {
                    $updateRule->execute([
                        ':prio'          => $rule['priority'],
                        ':cat_id'        => $catId,
                        ':always_review' => $rule['always_review'] ? 1 : 0,
                        ':id'            => (int) $existingRule['id'],
                        ':fid'           => $familyId,
                    ]);
                    $rulesUpdated++;
                } else {
                    $insertRule->execute([
                        ':fid'           => $familyId,
                        ':prio'          => $rule['priority'],
                        ':pattern'       => $rule['pattern'],
                        ':cat_id'        => $catId,
                        ':always_review' => $rule['always_review'] ? 1 : 0,
                    ]);
                    $rulesCreated++;
                }
            }

            // 3. Månadsbudgetar (version_no = 1, effective_from_month = 1)
            $findVersion = $tx->prepare(
                'SELECT id FROM budget_versions WHERE family_id = :fid AND budget_year = :yr AND version_no = 1 LIMIT 1'
            );
            $insertVersion = $tx->prepare(
                "INSERT INTO budget_versions (family_id, budget_year, version_no, effective_from_month, label, created_by_user_id)
                 VALUES (:fid, :yr, 1, 1, 'Ursprunglig budget (Excel Seed)', :uid)"
            );
            $upsertLine = $tx->prepare(
                'INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek)
                 VALUES (:fid, :vid, :cid, :month, :amt)
                 ON DUPLICATE KEY UPDATE amount_sek = VALUES(amount_sek)'
            );

            foreach ($parsed['budget_data']['years'] as $year => $entries) {
                $yearInt = (int) $year;
                $findVersion->execute([':fid' => $familyId, ':yr' => $yearInt]);
                $vRow = $findVersion->fetch();

                if (is_array($vRow)) {
                    $versionId = (int) $vRow['id'];
                } else {
                    $insertVersion->execute([
                        ':fid' => $familyId,
                        ':yr'  => $yearInt,
                        ':uid' => $ctx->userId,
                    ]);
                    $versionId = (int) $tx->lastInsertId();
                }

                foreach ($entries as $entry) {
                    $catId = $resolveCategory($entry['group'], $entry['category']);
                    foreach ($entry['months'] as $monthNo => $amountSek) {
                        $upsertLine->execute([
                            ':fid'   => $familyId,
                            ':vid'   => $versionId,
                            ':cid'   => $catId,
                            ':month' => (int) $monthNo,
                            ':amt'   => DecimalMath::normalize($amountSek, 2),
                        ]);
                        $budgetLinesUpserted++;
                    }
                }

                $budgetYearsImported[] = $yearInt;
            }

            return [
                'groups_created'        => $groupsCreated,
                'categories_created'    => $categoriesCreated,
                'categories_upserted'   => $categoriesUpserted,
                'rules_created'         => $rulesCreated,
                'rules_updated'         => $rulesUpdated,
                'rules_upserted'        => $rulesCreated + $rulesUpdated,
                'budget_years_imported' => $budgetYearsImported,
                'budget_lines_upserted' => $budgetLinesUpserted,
            ];
        });
    }

    /**
     * @param array<int, string> $row
     */
    private static function detectYearInRow(array $row): ?int
    {
        foreach ($row as $cell) {
            if (preg_match('/\b(202[0-9]|203[0-9])\b/', trim($cell), $m) === 1) {
                return (int) $m[1];
            }
        }
        return null;
    }

    /**
     * @param array<int, string> $row
     * @param list<int> $colIndices
     */
    private static function rowHasNumericValues(array $row, array $colIndices): bool
    {
        foreach ($colIndices as $c) {
            $val = trim((string) ($row[$c] ?? ''));
            if ($val === '' || $val === '-' || $val === '−') {
                continue;
            }
            $cleaned = str_replace(["\u{2212}", "\u{00A0}", ' ', ','], ['-', '', '', '.'], $val);
            if (is_numeric($cleaned)) {
                return true;
            }
        }
        return false;
    }

    private static function isSummaryRowLabel(string $label): bool
    {
        $lower = mb_strtolower(trim($label), 'UTF-8');
        return preg_match('/^(summa|totalt|total|resultat|netto|sparkvot|kvar\s+efter)/u', $lower) === 1;
    }

    private static function inferYearFromFilename(string $filename): ?int
    {
        if (preg_match('/\b(202[0-9]|203[0-9])\b/', $filename, $m) === 1) {
            return (int) $m[1];
        }
        return null;
    }
}
