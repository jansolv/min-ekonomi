<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Engångsimport av kategoriträd, prioriterade kategoriregler (Ekonomiuppföljning v4.xlsm, fliken "Hjälp data")
 * samt månadsbudgetar 2025–2026 (Budgetuträkning 2026 ny.xlsx, fliken "Inmatning budget").
 *
 * Låst kolumnmappning (läser strikt via Excel-cellens kolumnbokstav r="E10"):
 * - Hjälp data (rad 2 = rubriker, data fr.o.m. rad 3):
 *     * A–C ignoreras helt (Kontonummer, Kontonamn, Bank — aldrig kategorier!)
 *     * E = Underkategori (Kategorier), F = Huvudkategori (Huvud kategori)
 *     * H = Innehåller (pattern), I = Kategori (matchas mot underkategori i kolumn E/DB)
 * - Inmatning budget (rad 1 = rubriker, data fr.o.m. rad 2):
 *     * A = Typ, B = Huvudkategori, C = Kategori, D = År, E–P = Januari..December
 *
 * Säkerhetskrav:
 * - Importerar ALDRIG historiska transaktioner från Excel-filerna.
 * - Raderar alltid temporär källfil i try ... finally (@unlink).
 */
final class ExcelSeedImporter
{
    public const MODE_AUTO = 'AUTO';
    public const MODE_RULES = 'RULES';
    public const MODE_BUDGET = 'BUDGET';

    /** Kända kontonamn från Ekonomiuppföljning v4.xlsm kolumn B som aldrig får ligga som kategorier */
    public const KNOWN_ACCOUNT_NAMES = [
        'Allkonto',
        'Åsas konto',
        'Bilkonto',
        'Sparkonto',
        'Huskonto',
        'Kredikortskonto',
        'Kreditkortskonto',
        'Justering',
    ];

    /** Kända rubriker/banknamn från kolumn A–C som kan ha felimporterats som huvudkategorier */
    private const KNOWN_MISIMPORTED_GROUP_NAMES = [
        'Skandiabanken',
        'Avanza',
        'Kontonamn',
        'Kontonummer',
        'Bank',
    ];

    /** Kända tvetydiga leverantörer där always_review = 1 alltid ska sättas */
    private const AMBIGUOUS_PATTERNS = [
        'ellevio',
        'fortum',
        'vattenfall',
    ];

    /** Strikt månadsmappning för Inmatning budget: kolumn E (mån 1) till P (mån 12) */
    private const BUDGET_MONTH_COLUMNS = [
        'E' => 1,
        'F' => 2,
        'G' => 3,
        'H' => 4,
        'I' => 5,
        'J' => 6,
        'K' => 7,
        'L' => 8,
        'M' => 9,
        'N' => 10,
        'O' => 11,
        'P' => 12,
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
     *   rules_data: array{
     *     categories: list<array{row: int, group: string, flow_type: string, category: string}>,
     *     rules: list<array{row: int, priority: int, pattern: string, category: string, group: ?string, always_review: bool}>,
     *     detected_account_names: list<string>,
     *     unmatched_rows: list<array<string, mixed>>
     *   },
     *   budget_data: array{
     *     years: array<int, list<array{row: int, type: string, group: string, flow_type: string, category: string, months: array<int, string>}>>,
     *     unmatched_rows: list<array<string, mixed>>
     *   }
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

            $rulesData = [
                'categories'             => [],
                'rules'                  => [],
                'detected_account_names' => [],
                'unmatched_rows'         => [],
            ];
            $budgetData = [
                'years'          => [],
                'unmatched_rows' => [],
            ];

            $helpSheet = $reader->findSheetName('Hjälp data')
                ?? $reader->findSheetName('Hjälpdata');

            $budgetSheet = $reader->findSheetName('Inmatning budget');

            if ($resolvedMode === self::MODE_RULES || ($resolvedMode === self::MODE_AUTO && $helpSheet !== null)) {
                if ($helpSheet === null) {
                    throw new RuntimeException('Kunde inte hitta fliken "Hjälp data" i uppladdad Excel-fil.');
                }
                $rowsByCol = $reader->readSheetRowsByColumnLetter($helpSheet);
                $rulesData = self::parseHelpDataSheet($rowsByCol);
            }

            if ($resolvedMode === self::MODE_BUDGET || ($resolvedMode === self::MODE_AUTO && $budgetSheet !== null)) {
                if ($budgetSheet === null) {
                    throw new RuntimeException('Kunde inte hitta fliken "Inmatning budget" i uppladdad Excel-fil.');
                }
                $inferredYear = $fallbackBudgetYear ?? self::inferYearFromFilename($originalFilename) ?? (int) date('Y');
                $rowsByCol = $reader->readSheetRowsByColumnLetter($budgetSheet);
                $budgetData = self::parseBudgetInputSheet($rowsByCol, $inferredYear);
            }

            if (
                $rulesData['categories'] === []
                && $rulesData['rules'] === []
                && $budgetData['years'] === []
            ) {
                throw new RuntimeException(
                    'Inga igenkända kategorier, regler eller budgetrader hittades. Kontrollera att filen innehåller fliken "Hjälp data" eller "Inmatning budget".'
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
        ?int $fallbackBudgetYear = null,
        bool $cleanupMisimported = true
    ): array {
        $familyId = $ctx->requireFamilyId();
        $pdo = $this->pdo ?? Database::connection();
        $safeFilename = mb_substr(PiiScrubber::scrubString(basename($originalFilename)), 0, 255);
        $fileHash = is_file($tmpFilePath) ? (hash_file('sha256', $tmpFilePath) ?: null) : null;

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

            $cleanupStats = null;
            if ($cleanupMisimported) {
                $cleanupStats = $this->cleanupMisimportedAccountCategories(
                    $ctx,
                    $parsed['rules_data']['detected_account_names']
                );
            }

            $stats = $this->persistParsedSeed($pdo, $ctx, $parsed);
            if ($cleanupStats !== null) {
                $stats['cleanup'] = $cleanupStats;
            }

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
                'batch_id'       => $batchId,
                'filename'       => $safeFilename,
                'source_deleted' => !is_file($tmpFilePath),
                'sheets_found'   => $parsed['sheets_found'],
                'stats'          => $stats,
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
     * Säker rensning av felimporterade kontokategorier för verifierad familj.
     * Raderar ENDAST kategorier vars namn matchar kända kontonamn eller familjens accounts.display_name
     * OCH som helt saknar kopplade banktransaktioner, splittar eller budgetrader med belopp != 0.
     *
     * @param list<string> $extraAccountNames
     * @return array{
     *   deleted_categories: int,
     *   deleted_groups: int,
     *   deleted_category_names: list<string>,
     *   deleted_group_names: list<string>,
     *   skipped_in_use: list<string>
     * }
     */
    public function cleanupMisimportedAccountCategories(TenantContext $ctx, array $extraAccountNames = []): array
    {
        $familyId = $ctx->requireFamilyId();
        $pdo = $this->pdo ?? Database::connection();

        $result = Database::transaction(static function (PDO $tx) use ($familyId, $extraAccountNames): array {
            $accStmt = $tx->prepare('SELECT display_name, institution FROM accounts WHERE family_id = :fid');
            $accStmt->execute([':fid' => $familyId]);

            $accountNameSet = [];
            $groupCandidateSet = [];

            foreach (self::KNOWN_ACCOUNT_NAMES as $name) {
                $norm = self::normalizeKey($name);
                $accountNameSet[$norm] = true;
                $groupCandidateSet[$norm] = true;
            }
            foreach (self::KNOWN_MISIMPORTED_GROUP_NAMES as $gName) {
                $groupCandidateSet[self::normalizeKey($gName)] = true;
            }
            foreach ($extraAccountNames as $extra) {
                $norm = self::normalizeKey($extra);
                if ($norm !== '') {
                    $accountNameSet[$norm] = true;
                    $groupCandidateSet[$norm] = true;
                }
            }
            foreach ($accStmt->fetchAll() as $accRow) {
                $disp = self::normalizeKey((string) $accRow['display_name']);
                $inst = self::normalizeKey((string) $accRow['institution']);
                if ($disp !== '') {
                    $accountNameSet[$disp] = true;
                    $groupCandidateSet[$disp] = true;
                }
                if ($inst !== '') {
                    $groupCandidateSet[$inst] = true;
                }
            }

            // Hämta familjens kategorier (inkl. huvudkategorins namn) och kontrollera om kategori eller föräldragrupp är ett kontonamn
            $catStmt = $tx->prepare(
                'SELECT c.id, c.name, g.name AS group_name
                 FROM categories c
                 INNER JOIN category_groups g ON g.id = c.category_group_id AND g.family_id = c.family_id
                 WHERE c.family_id = :fid'
            );
            $catStmt->execute([':fid' => $familyId]);

            $checkTx = $tx->prepare('SELECT COUNT(*) FROM bank_transactions WHERE family_id = :fid AND category_id = :cid');
            $checkSplit = $tx->prepare('SELECT COUNT(*) FROM transaction_splits WHERE family_id = :fid AND category_id = :cid');
            $checkBudget = $tx->prepare('SELECT COUNT(*) FROM budget_lines WHERE family_id = :fid AND category_id = :cid AND amount_sek <> 0');
            $deleteCat = $tx->prepare('DELETE FROM categories WHERE family_id = :fid AND id = :cid');

            $deletedCatNames = [];
            $skippedInUse = [];

            foreach ($catStmt->fetchAll() as $cat) {
                $cid = (int) $cat['id'];
                $cname = (string) $cat['name'];
                $gname = (string) $cat['group_name'];
                $normName = self::normalizeKey($cname);
                $normGroup = self::normalizeKey($gname);

                if (!isset($accountNameSet[$normName]) && !isset($accountNameSet[$normGroup])) {
                    continue;
                }

                $checkTx->execute([':fid' => $familyId, ':cid' => $cid]);
                $txCount = (int) $checkTx->fetchColumn();

                $checkSplit->execute([':fid' => $familyId, ':cid' => $cid]);
                $splitCount = (int) $checkSplit->fetchColumn();

                $checkBudget->execute([':fid' => $familyId, ':cid' => $cid]);
                $budgetNonZeroCount = (int) $checkBudget->fetchColumn();

                if ($txCount > 0 || $splitCount > 0 || $budgetNonZeroCount > 0) {
                    $skippedInUse[] = "{$gname} / {$cname}";
                    continue;
                }

                $deleteCat->execute([':fid' => $familyId, ':cid' => $cid]);
                $deletedCatNames[] = isset($accountNameSet[$normGroup]) && !isset($accountNameSet[$normName])
                    ? "{$gname} / {$cname}"
                    : $cname;
            }

            // Rensa tomma huvudkategorier som matchar kontonamn/banknamn (och helt saknar underkategorier)
            $grpStmt = $tx->prepare(
                'SELECT g.id, g.name, (SELECT COUNT(*) FROM categories c WHERE c.family_id = g.family_id AND c.category_group_id = g.id) AS cat_count
                 FROM category_groups g
                 WHERE g.family_id = :fid'
            );
            $grpStmt->execute([':fid' => $familyId]);
            $deleteGroup = $tx->prepare('DELETE FROM category_groups WHERE family_id = :fid AND id = :gid');

            $deletedGroupNames = [];
            foreach ($grpStmt->fetchAll() as $grp) {
                $gid = (int) $grp['id'];
                $gname = (string) $grp['name'];
                $catCount = (int) $grp['cat_count'];

                if ($catCount > 0) {
                    continue;
                }

                $normGroup = self::normalizeKey($gname);
                if (isset($groupCandidateSet[$normGroup])) {
                    $deleteGroup->execute([':fid' => $familyId, ':gid' => $gid]);
                    $deletedGroupNames[] = $gname;
                }
            }

            return [
                'deleted_categories'     => count($deletedCatNames),
                'deleted_groups'         => count($deletedGroupNames),
                'deleted_category_names' => $deletedCatNames,
                'deleted_group_names'    => $deletedGroupNames,
                'skipped_in_use'         => $skippedInUse,
            ];
        });

        if ($result['deleted_categories'] > 0 || $result['deleted_groups'] > 0) {
            Auth::auditLog(
                $familyId,
                $ctx->userId,
                $ctx->actorRole(),
                'EXCEL_SEED_MISIMPORTED_CLEANED',
                'category',
                null,
                $result
            );
        }

        return $result;
    }

    /**
     * Låst parser för Ekonomiuppföljning v4.xlsm → fliken "Hjälp data".
     * - Rad 2 = rubriker, data fr.o.m. rad 3
     * - Kolumn A–C (Kontonummer, Kontonamn, Bank) ignoreras helt för kategorier/regler
     * - Kolumn E = Underkategori (Kategorier), Kolumn F = Huvudkategori (Huvud kategori)
     * - Kolumn H = Innehåller (pattern), Kolumn I = Kategori (matchas mot underkategori i kolumn E)
     *
     * @param array<int, array<string, string>> $rowsByCol [excelRowNumber => ['E' => '...', 'F' => '...', 'H' => '...', 'I' => '...']]
     * @return array{
     *   categories: list<array{row: int, group: string, flow_type: string, category: string}>,
     *   rules: list<array{row: int, priority: int, pattern: string, category: string, group: ?string, always_review: bool}>,
     *   detected_account_names: list<string>,
     *   unmatched_rows: list<array<string, mixed>>
     * }
     */
    public static function parseHelpDataSheet(array $rowsByCol): array
    {
        $categories = [];
        $categoriesByLower = []; // norm(category) => group
        $seenCatPairs = [];
        $rules = [];
        $detectedAccounts = [];
        $unmatchedRows = [];

        // Steg 1: Läs kategorilistan strikt från kolumn E (underkategori) & F (huvudkategori), fr.o.m. rad 3
        foreach ($rowsByCol as $rowNum => $row) {
            if ($rowNum < 3) {
                continue;
            }

            // Samla kontonamn från kolumn B enbart för att kunna städa ev. tidigare felimporter (aldrig som kategorier!)
            $colB = trim((string) ($row['B'] ?? ''));
            if ($colB !== '' && !self::isHeaderLiteral($colB)) {
                $detectedAccounts[self::normalizeKey($colB)] = $colB;
            }

            $subCat = trim((string) ($row['E'] ?? ''));
            $mainGroup = trim((string) ($row['F'] ?? ''));

            if ($subCat === '' && $mainGroup === '') {
                continue;
            }
            if (self::isHeaderLiteral($subCat) || self::isHeaderLiteral($mainGroup)) {
                continue;
            }

            if ($subCat !== '' && $mainGroup === '') {
                $unmatchedRows[] = [
                    'sheet'  => 'Hjälp data',
                    'row'    => $rowNum,
                    'type'   => 'category',
                    'value'  => $subCat,
                    'reason' => 'Saknar huvudkategori i kolumn F',
                ];
                continue;
            }
            if ($subCat === '' && $mainGroup !== '') {
                continue;
            }

            $pairKey = self::normalizeKey($mainGroup) . '::' . self::normalizeKey($subCat);
            if (!isset($seenCatPairs[$pairKey])) {
                $seenCatPairs[$pairKey] = true;
                $cleanGroup = mb_substr($mainGroup, 0, 100);
                $cleanSub = mb_substr($subCat, 0, 100);

                $categories[] = [
                    'row'       => $rowNum,
                    'group'     => $cleanGroup,
                    'flow_type' => self::inferGroupFlowType($cleanGroup),
                    'category'  => $cleanSub,
                ];
                $categoriesByLower[self::normalizeKey($cleanSub)] = $cleanGroup;
            }
        }

        // Steg 2: Läs automatisk kategorimappning strikt från kolumn H (Innehåller) & I (Kategori), fr.o.m. rad 3
        foreach ($rowsByCol as $rowNum => $row) {
            if ($rowNum < 3) {
                continue;
            }

            $pattern = trim((string) ($row['H'] ?? ''));
            $targetCat = trim((string) ($row['I'] ?? ''));

            if ($pattern === '' && $targetCat === '') {
                continue;
            }
            if (self::isHeaderLiteral($pattern) || self::isHeaderLiteral($targetCat)) {
                continue;
            }

            if ($pattern === '' || $targetCat === '') {
                $unmatchedRows[] = [
                    'sheet'  => 'Hjälp data',
                    'row'    => $rowNum,
                    'type'   => 'rule',
                    'value'  => $pattern !== '' ? $pattern : $targetCat,
                    'reason' => $pattern === '' ? 'Saknar nyckelord i kolumn H' : 'Saknar kategori i kolumn I',
                ];
                continue;
            }

            $normTarget = self::normalizeKey($targetCat);
            $matchedGroup = $categoriesByLower[$normTarget] ?? null;

            $rules[] = [
                'row'           => $rowNum,
                'priority'      => $rowNum,
                'pattern'       => mb_substr($pattern, 0, 191),
                'category'      => mb_substr($targetCat, 0, 100),
                'group'         => $matchedGroup,
                'always_review' => self::isAmbiguousSupplier($pattern),
            ];
        }

        return [
            'categories'             => $categories,
            'rules'                  => $rules,
            'detected_account_names' => array_values($detectedAccounts),
            'unmatched_rows'         => $unmatchedRows,
        ];
    }

    /**
     * Låst parser för Budgetuträkning 2026 ny.xlsx → fliken "Inmatning budget".
     * - Rad 1 = rubriker, data fr.o.m. rad 2
     * - Kolumn A = Typ (Intäkt, Kostnad m.fl.)
     * - Kolumn B = Huvudkategori
     * - Kolumn C = Kategori (underkategori)
     * - Kolumn D = År (t.ex. 2025, 2026)
     * - Kolumn E–P = Januari (mån 1) till December (mån 12)
     *
     * @param array<int, array<string, string>> $rowsByCol
     * @return array{
     *   years: array<int, list<array{row: int, type: string, group: string, flow_type: string, category: string, months: array<int, string>}>>,
     *   unmatched_rows: list<array<string, mixed>>
     * }
     */
    public static function parseBudgetInputSheet(array $rowsByCol, int $fallbackYear): array
    {
        $years = [];
        $unmatchedRows = [];

        foreach ($rowsByCol as $rowNum => $row) {
            if ($rowNum < 2) {
                continue;
            }

            $typeCol = trim((string) ($row['A'] ?? ''));
            $groupCol = trim((string) ($row['B'] ?? ''));
            $catCol = trim((string) ($row['C'] ?? ''));
            $yearRaw = trim((string) ($row['D'] ?? ''));

            if ($groupCol === '' && $catCol === '') {
                continue;
            }
            if (self::isHeaderLiteral($groupCol) || self::isHeaderLiteral($catCol) || self::isSummaryRowLabel($catCol) || self::isSummaryRowLabel($groupCol)) {
                continue;
            }

            if ($groupCol === '' || $catCol === '') {
                $unmatchedRows[] = [
                    'sheet'  => 'Inmatning budget',
                    'row'    => $rowNum,
                    'type'   => 'budget',
                    'value'  => $catCol !== '' ? $catCol : $groupCol,
                    'reason' => $groupCol === '' ? 'Saknar huvudkategori i kolumn B' : 'Saknar underkategori i kolumn C',
                ];
                continue;
            }

            // Läs år från kolumn D (hantera ev. Excel-decimal "2026.0")
            $year = $fallbackYear;
            if ($yearRaw !== '') {
                if (preg_match('/^(20\d{2})(?:\.0+)?$/', $yearRaw, $ym) === 1) {
                    $year = (int) $ym[1];
                } else {
                    $unmatchedRows[] = [
                        'sheet'  => 'Inmatning budget',
                        'row'    => $rowNum,
                        'type'   => 'budget',
                        'value'  => "{$groupCol} / {$catCol} (År: {$yearRaw})",
                        'reason' => 'Ogiltigt årtal i kolumn D',
                    ];
                    continue;
                }
            }

            $months = [];
            for ($m = 1; $m <= 12; $m++) {
                $months[$m] = '0.00';
            }

            foreach (self::BUDGET_MONTH_COLUMNS as $colLetter => $monthNo) {
                $rawVal = trim((string) ($row[$colLetter] ?? ''));
                if ($rawVal === '' || $rawVal === '-' || $rawVal === '−') {
                    continue;
                }
                $months[$monthNo] = self::parseExcelMoneyValue($rawVal);
            }

            $cleanGroup = mb_substr($groupCol, 0, 100);
            $cleanCat = mb_substr($catCol, 0, 100);

            $years[$year][] = [
                'row'       => $rowNum,
                'type'      => $typeCol,
                'group'     => $cleanGroup,
                'flow_type' => self::inferGroupFlowType($cleanGroup, $typeCol),
                'category'  => $cleanCat,
                'months'    => $months,
            ];
        }

        ksort($years);

        return [
            'years'          => $years,
            'unmatched_rows' => $unmatchedRows,
        ];
    }

    /**
     * Härleder flow_type för huvudkategori:
     * Intäkter -> INCOME, Sparande -> SAVING, Överföring -> INTERNAL_TRANSFER,
     * Tjänsteutgifter -> REIMBURSABLE, övriga -> EXPENSE.
     */
    public static function inferGroupFlowType(string $groupName, string $typeHint = ''): string
    {
        $gLower = mb_strtolower(trim($groupName), 'UTF-8');
        $tLower = mb_strtolower(trim($typeHint), 'UTF-8');

        if (preg_match('/^intäkt|inkomst/u', $gLower) === 1 || preg_match('/^intäkt|inkomst/u', $tLower) === 1) {
            return 'INCOME';
        }
        if (preg_match('/^sparande|investering/u', $gLower) === 1 || preg_match('/^sparande/u', $tLower) === 1) {
            return 'SAVING';
        }
        if (preg_match('/^överföring|interna överföringar/u', $gLower) === 1) {
            return 'INTERNAL_TRANSFER';
        }
        if (preg_match('/^tjänsteutg/u', $gLower) === 1) {
            return 'REIMBURSABLE';
        }

        return 'EXPENSE';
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
            $budgetRowsPerYear = [];
            $budgetLinesPerYear = [];
            $budgetLinesUpserted = 0;

            $unmatchedRows = array_merge(
                $parsed['rules_data']['unmatched_rows'] ?? [],
                $parsed['budget_data']['unmatched_rows'] ?? []
            );

            // Ladda befintliga huvudkategorier för familjen
            $groupCache = []; // norm(name) => id
            $gStmt = $tx->prepare('SELECT id, name FROM category_groups WHERE family_id = :fid');
            $gStmt->execute([':fid' => $familyId]);
            foreach ($gStmt->fetchAll() as $g) {
                $groupCache[self::normalizeKey((string) $g['name'])] = (int) $g['id'];
            }

            // Ladda befintliga underkategorier för familjen
            $catByLower = []; // norm(name) => ['id' => int, 'group_id' => int]
            $catByGroupAndLower = []; // group_id . '::' . norm(name) => id
            $cStmt = $tx->prepare('SELECT id, category_group_id, name FROM categories WHERE family_id = :fid');
            $cStmt->execute([':fid' => $familyId]);
            foreach ($cStmt->fetchAll() as $c) {
                $normName = self::normalizeKey((string) $c['name']);
                $gid = (int) $c['category_group_id'];
                $cid = (int) $c['id'];
                $catByLower[$normName] = ['id' => $cid, 'group_id' => $gid];
                $catByGroupAndLower[$gid . '::' . $normName] = $cid;
            }

            $maxSortStmt = $tx->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM category_groups WHERE family_id = :fid');
            $maxSortStmt->execute([':fid' => $familyId]);
            $maxGroupSort = (int) $maxSortStmt->fetchColumn();
            $paletteIdx = count($groupCache);

            $insertGroup = $tx->prepare(
                'INSERT INTO category_groups (family_id, name, flow_type, color_hex, sort_order, is_active)
                 VALUES (:fid, :name, :flow, :color, :sort, 1)'
            );
            $insertCategory = $tx->prepare(
                'INSERT INTO categories (family_id, category_group_id, name, sort_order, is_active)
                 VALUES (:fid, :gid, :name, :sort, 1)'
            );

            $ensureGroup = static function (string $groupName, string $flowType) use (
                $tx,
                $familyId,
                &$groupCache,
                &$maxGroupSort,
                &$paletteIdx,
                &$groupsCreated,
                $insertGroup
            ): int {
                $cleanGroup = trim($groupName);
                $normGroup = self::normalizeKey($cleanGroup);

                if (!isset($groupCache[$normGroup])) {
                    $maxGroupSort += 10;
                    $color = self::NORDIC_PALETTE[$paletteIdx % count(self::NORDIC_PALETTE)];
                    $paletteIdx++;

                    $insertGroup->execute([
                        ':fid'   => $familyId,
                        ':name'  => $cleanGroup,
                        ':flow'  => $flowType,
                        ':color' => $color,
                        ':sort'  => $maxGroupSort,
                    ]);
                    $groupCache[$normGroup] = (int) $tx->lastInsertId();
                    $groupsCreated++;
                }

                return $groupCache[$normGroup];
            };

            $ensureCategoryUnderGroup = static function (string $groupName, string $catName, string $flowType) use (
                $tx,
                $familyId,
                $ensureGroup,
                &$catByLower,
                &$catByGroupAndLower,
                &$categoriesCreated,
                &$categoriesUpserted,
                $insertCategory
            ): int {
                $groupId = $ensureGroup($groupName, $flowType);
                $cleanCat = trim($catName);
                $normCat = self::normalizeKey($cleanCat);
                $compositeKey = $groupId . '::' . $normCat;

                if (!isset($catByGroupAndLower[$compositeKey])) {
                    $insertCategory->execute([
                        ':fid'  => $familyId,
                        ':gid'  => $groupId,
                        ':name' => $cleanCat,
                        ':sort' => (count($catByGroupAndLower) + 1) * 10,
                    ]);
                    $cid = (int) $tx->lastInsertId();
                    $catByGroupAndLower[$compositeKey] = $cid;
                    $catByLower[$normCat] = ['id' => $cid, 'group_id' => $groupId];
                    $categoriesCreated++;
                }

                $categoriesUpserted++;
                return $catByGroupAndLower[$compositeKey];
            };

            // 1. Kategorier från Hjälp data (strikt kolumn E & F)
            foreach ($parsed['rules_data']['categories'] as $catDef) {
                $ensureCategoryUnderGroup($catDef['group'], $catDef['category'], $catDef['flow_type']);
            }

            // 2. Prioriterade regler från Hjälp data (strikt kolumn H & I)
            $findRule = $tx->prepare(
                "SELECT id FROM categorization_rules
                 WHERE family_id = :fid AND match_type = 'CONTAINS'
                   AND LOWER(pattern) = LOWER(:pattern) AND target_category_id = :cat_id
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
                 SET priority = :prio, always_review = :always_review, is_active = 1
                 WHERE id = :id AND family_id = :fid'
            );

            foreach ($parsed['rules_data']['rules'] as $rule) {
                $normTarget = self::normalizeKey($rule['category']);
                $matched = $catByLower[$normTarget] ?? null;

                if ($matched === null) {
                    $unmatchedRows[] = [
                        'sheet'  => 'Hjälp data',
                        'row'    => $rule['row'],
                        'type'   => 'rule',
                        'value'  => $rule['pattern'] . ' → ' . $rule['category'],
                        'reason' => 'Kategorin i kolumn I hittades varken i kolumn E eller i familjens kategoriregister',
                    ];
                    continue;
                }

                $catId = (int) $matched['id'];
                $findRule->execute([
                    ':fid'     => $familyId,
                    ':pattern' => $rule['pattern'],
                    ':cat_id'  => $catId,
                ]);
                $existingRule = $findRule->fetch();

                if (is_array($existingRule)) {
                    $updateRule->execute([
                        ':prio'          => $rule['priority'],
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

            // 3. Månadsbudgetar från Inmatning budget (strikt kolumn A–P)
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

                $rowsThisYear = 0;
                $linesThisYear = 0;

                foreach ($entries as $entry) {
                    // Skapa saknad huvud- eller underkategori så att ingen budgetrad hoppas över
                    $catId = $ensureCategoryUnderGroup($entry['group'], $entry['category'], $entry['flow_type']);
                    $rowsThisYear++;

                    foreach ($entry['months'] as $monthNo => $amountSek) {
                        $upsertLine->execute([
                            ':fid'   => $familyId,
                            ':vid'   => $versionId,
                            ':cid'   => $catId,
                            ':month' => (int) $monthNo,
                            ':amt'   => DecimalMath::normalize($amountSek, 2),
                        ]);
                        $linesThisYear++;
                        $budgetLinesUpserted++;
                    }
                }

                $budgetYearsImported[] = $yearInt;
                $budgetRowsPerYear[(string) $yearInt] = $rowsThisYear;
                $budgetLinesPerYear[(string) $yearInt] = $linesThisYear;
            }

            // Räkna totalt antal aktiva huvud- och underkategorier i familjen efter importen
            $totGroupsStmt = $tx->prepare('SELECT COUNT(*) FROM category_groups WHERE family_id = :fid AND is_active = 1');
            $totGroupsStmt->execute([':fid' => $familyId]);
            $totalGroupsAfter = (int) $totGroupsStmt->fetchColumn();

            $totCatsStmt = $tx->prepare('SELECT COUNT(*) FROM categories WHERE family_id = :fid AND is_active = 1');
            $totCatsStmt->execute([':fid' => $familyId]);
            $totalCatsAfter = (int) $totCatsStmt->fetchColumn();

            return [
                'groups_created'        => $groupsCreated,
                'groups_total'          => $totalGroupsAfter,
                'categories_created'    => $categoriesCreated,
                'categories_upserted'   => $categoriesUpserted,
                'categories_total'      => $totalCatsAfter,
                'rules_created'         => $rulesCreated,
                'rules_updated'         => $rulesUpdated,
                'rules_upserted'        => $rulesCreated + $rulesUpdated,
                'budget_years_imported' => $budgetYearsImported,
                'budget_rows_per_year'  => $budgetRowsPerYear,
                'budget_lines_per_year' => $budgetLinesPerYear,
                'budget_lines_upserted' => $budgetLinesUpserted,
                'unmatched_rows'        => array_slice($unmatchedRows, 0, 50),
                'unmatched_count'       => count($unmatchedRows),
            ];
        });
    }

    private static function parseExcelMoneyValue(string $rawVal): string
    {
        $trimmed = trim($rawVal);
        // Hantera vetenskaplig notation från Excel-formler (t.ex. 1.1368E-13 eller 1.5E+4)
        if (preg_match('/^[+-]?\d+(?:\.\d+)?[eE][+-]?\d+$/', $trimmed) === 1) {
            $trimmed = sprintf('%.6F', (float) $trimmed);
        }

        try {
            return DecimalMath::abs($trimmed, 2);
        } catch (InvalidArgumentException) {
            return '0.00';
        }
    }

    private static function normalizeKey(string $text): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
        return mb_strtolower($collapsed, 'UTF-8');
    }

    private static function isHeaderLiteral(string $text): bool
    {
        $norm = self::normalizeKey($text);
        return in_array($norm, [
            'kategorier',
            'kategori',
            'huvud kategori',
            'huvudkategori',
            'innehåller',
            'kontonummer',
            'kontonamn',
            'bank',
            'typ',
            'år',
        ], true);
    }

    private static function isSummaryRowLabel(string $label): bool
    {
        $lower = self::normalizeKey($label);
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
