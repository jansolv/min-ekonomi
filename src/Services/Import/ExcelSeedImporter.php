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
 * Engångsimport av:
 * 1. Kategoriträd & prioriterade regler från Ekonomiuppföljning v4.xlsm → fliken "Hjälp data"
 *    (rad 2 = rubriker, data fr.o.m. rad 3; kolumn A–C ignoreras, E=Underkategori, F=Huvudkategori, H=Innehåller, I=Kategori).
 * 2. Komplett årsbudget från Budgetuträkning 2026 ny.xlsx → flikarna:
 *    - "Budget Diagram" (valfri huvudkategorimappning under Utgifter: kolumn A=Huvudkategori, B=Underkategori)
 *    - "Budget utgifter" (rad 3+, kolumn A=kategoriblock, B="Summa:" eller radsumma som fallback, D–O=Jan–Dec)
 *    - "Budget inkomster" (rad 3+ tills tom A eller "Summa", kolumn A=underkategori under Intäkter, D–O=Jan–Dec)
 *    - "Avstämning" (cell C1 för budgetår, fallback filnamn / 2026).
 *    Fliken "Inmatning budget" är ofullständig och används INTE.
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

    /** Kända stavningsvarianter för huvudkategorier (normaliserad nyckel => kanoniskt namn) */
    private const GROUP_NAME_ALIASES = [
        'studiellån' => 'Studielån',
    ];

    /**
     * Sammanslagna eller omdöpta kategorinamn mellan äldre regelfil ("Ekonomiuppföljning v4.xlsm" / "Hjälp data")
     * och 2026-budgeten ("Budgetuträkning 2026 ny.xlsx").
     * Mappas automatiskt till mål-kategorin om den redan finns i familjen.
     */
    private const LEGACY_CATEGORY_ALIASES = [
        'jannes bil leasing'       => 'Bil, leasing',
        'jannes bil skatt'         => 'Bil, skatt',
        'jannes bil övrigt'        => 'Bil, service & rep.',
        'åsa bil övrigt'           => 'Bil, service & rep.',
        'hus - el'                 => 'Huset, drift',
        'hus - sopor'              => 'Huset, drift',
        'hus - vatten och avlopp'  => 'Huset, drift',
        'hus - försäkring'         => 'Huset, drift',
        'lån - hus'                => 'Huset, lån',
        'tele bredband media'      => 'Tele & Media',
        'glasögon'                 => 'Glasögon och Linser',
        'försäkringar'             => 'Försäkringar, övrigt',
        'presenter och julklappar' => 'Presenter & Julklappar',
        'fritid och hobby'         => 'Fritid',
    ];

    /** Strikt månadsmappning för "Budget utgifter" och "Budget inkomster": kolumn D (mån 1) till O (mån 12) */
    private const BUDGET_MONTH_COLUMNS = [
        'D' => 1,
        'E' => 2,
        'F' => 3,
        'G' => 4,
        'H' => 5,
        'I' => 6,
        'J' => 7,
        'K' => 8,
        'L' => 9,
        'M' => 10,
        'N' => 11,
        'O' => 12,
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
     * @return array<string, mixed>
     */
    public function parseAndCleanupFile(
        string $tmpFilePath,
        string $mode = self::MODE_AUTO,
        ?int $targetYear = null,
        string $originalFilename = ''
    ): array {
        $resolvedMode = strtoupper(trim($mode));
        if (!in_array($resolvedMode, [self::MODE_AUTO, self::MODE_RULES, self::MODE_BUDGET], true)) {
            $resolvedMode = self::MODE_AUTO;
        }

        try {
            $reader = new XlsxReader($tmpFilePath);
            $sheetsFound = $reader->getSheetNames();
            $sheetsRead = [];
            $rowsScanned = 0;

            $rulesData = [
                'categories'             => [],
                'rules'                  => [],
                'detected_account_names' => [],
                'skipped_rows'           => [],
                'rows_scanned'           => 0,
            ];
            $budgetData = [
                'budget_year'              => null,
                'years'                    => [],
                'diagram_group_map'        => [],
                'income_categories_count'  => 0,
                'expense_categories_count' => 0,
                'income_annual_total_sek'  => '0.00',
                'expense_annual_total_sek' => '0.00',
                'has_detailed_salary_rows' => false,
                'skipped_rows'             => [],
                'rows_scanned'             => 0,
            ];

            $helpSheet = $reader->findSheetName('Hjälp data')
                ?? $reader->findSheetName('Hjälpdata');

            $expenseSheet = $reader->findSheetName('Budget utgifter');
            $incomeSheet = $reader->findSheetName('Budget inkomster');
            $diagramSheet = $reader->findSheetName('Budget Diagram');
            $reconcileSheet = $reader->findSheetName('Avstämning');

            if ($resolvedMode === self::MODE_RULES || ($resolvedMode === self::MODE_AUTO && $helpSheet !== null)) {
                if ($helpSheet === null) {
                    throw new RuntimeException('Kunde inte hitta fliken "Hjälp data" i uppladdad Excel-fil.');
                }
                $rowsByCol = $reader->readSheetRowsByColumnLetter($helpSheet);
                $rulesData = self::parseHelpDataSheet($rowsByCol, $helpSheet);
                $sheetsRead[] = [
                    'sheet_name'   => $helpSheet,
                    'rows_scanned' => $rulesData['rows_scanned'],
                ];
                $rowsScanned += $rulesData['rows_scanned'];
            }

            if (
                $resolvedMode === self::MODE_BUDGET
                || ($resolvedMode === self::MODE_AUTO && ($expenseSheet !== null || $incomeSheet !== null))
            ) {
                if ($expenseSheet === null && $incomeSheet === null) {
                    throw new RuntimeException(
                        'Kunde inte hitta fliken "Budget utgifter" eller "Budget inkomster" i uppladdad Excel-fil.'
                    );
                }

                // 1. Identifiera budgetår: explicit target_year → Avstämning!C1 → filnamn → fallback 2026
                $avstamningYear = null;
                if ($reconcileSheet !== null) {
                    $recRows = $reader->readSheetRowsByColumnLetter($reconcileSheet);
                    $avstamningYear = self::extractYearFromCell((string) ($recRows[1]['C'] ?? ''));
                }
                $resolvedYear = $targetYear
                    ?? $avstamningYear
                    ?? self::inferYearFromFilename($originalFilename)
                    ?? 2026;

                $budgetData['budget_year'] = $resolvedYear;

                // 2. Läs huvudkategorimappning från Budget Diagram (om fliken finns)
                $diagramMap = [];
                if ($diagramSheet !== null) {
                    $diagramRows = $reader->readSheetRowsByColumnLetter($diagramSheet);
                    $diagramParsed = self::parseBudgetDiagramSheet($diagramRows);
                    $diagramMap = $diagramParsed['map'];
                    $budgetData['diagram_group_map'] = $diagramMap;
                    $sheetsRead[] = [
                        'sheet_name'   => $diagramSheet,
                        'rows_scanned' => $diagramParsed['rows_scanned'],
                    ];
                    $rowsScanned += $diagramParsed['rows_scanned'];
                    $budgetData['rows_scanned'] += $diagramParsed['rows_scanned'];
                }

                $yearEntries = [];

                // 3. Läs samtliga intäktskategorier från Budget inkomster (rad 3+, kolumn A & D–O)
                if ($incomeSheet !== null) {
                    $incomeRowsByCol = $reader->readSheetRowsByColumnLetter($incomeSheet);
                    $parsedIncome = self::parseBudgetIncomeSheet($incomeRowsByCol, $incomeSheet);
                    $sheetsRead[] = [
                        'sheet_name'   => $incomeSheet,
                        'rows_scanned' => $parsedIncome['rows_scanned'],
                    ];
                    $rowsScanned += $parsedIncome['rows_scanned'];
                    $budgetData['rows_scanned'] += $parsedIncome['rows_scanned'];
                    $budgetData['has_detailed_salary_rows'] = $parsedIncome['has_detailed_salary_rows'];
                    $budgetData['income_categories_count'] = count($parsedIncome['entries']);
                    $budgetData['income_annual_total_sek'] = $parsedIncome['annual_total_sek'];

                    foreach ($parsedIncome['entries'] as $entry) {
                        $yearEntries[] = $entry;
                    }
                }

                // 4. Läs samtliga utgifts- och sparkategorier från Budget utgifter (rad 3+, kolumn A/B & D–O)
                if ($expenseSheet !== null) {
                    $expenseRowsByCol = $reader->readSheetRowsByColumnLetter($expenseSheet);
                    $parsedExpenses = self::parseBudgetExpensesSheet($expenseRowsByCol, $diagramMap, $expenseSheet);
                    $sheetsRead[] = [
                        'sheet_name'   => $expenseSheet,
                        'rows_scanned' => $parsedExpenses['rows_scanned'],
                    ];
                    $rowsScanned += $parsedExpenses['rows_scanned'];
                    $budgetData['rows_scanned'] += $parsedExpenses['rows_scanned'];
                    $budgetData['expense_categories_count'] = count($parsedExpenses['entries']);
                    $budgetData['expense_annual_total_sek'] = $parsedExpenses['annual_total_sek'];
                    $budgetData['skipped_rows'] = array_merge($budgetData['skipped_rows'], $parsedExpenses['skipped_rows']);

                    foreach ($parsedExpenses['entries'] as $entry) {
                        $yearEntries[] = $entry;
                    }
                }

                if ($yearEntries !== []) {
                    $budgetData['years'][$resolvedYear] = $yearEntries;
                }
            }

            if (
                $rulesData['categories'] === []
                && $rulesData['rules'] === []
                && $budgetData['years'] === []
            ) {
                throw new RuntimeException(
                    'Inga igenkända kategorier, regler eller budgetrader hittades. Kontrollera att filen innehåller "Hjälp data", "Budget utgifter" eller "Budget inkomster".'
                );
            }

            $sheetNamesRead = array_map(static fn (array $s): string => (string) $s['sheet_name'], $sheetsRead);

            return [
                'sheet_name'   => implode(', ', $sheetNamesRead),
                'sheets_read'  => $sheetsRead,
                'rows_scanned' => $rowsScanned,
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
        ?int $targetYear = null,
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
            $parsed = $this->parseAndCleanupFile($tmpFilePath, $mode, $targetYear, $safeFilename);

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
                     committed_at = CURRENT_TIMESTAMP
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
                'sheet_name'     => $parsed['sheet_name'],
                'sheets_read'    => $parsed['sheets_read'],
                'rows_scanned'   => $parsed['rows_scanned'],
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
     * Rensar familjens samtliga seed-data i strikt FK-ordning i en databastransaktion:
     *   1. budget_lines (för familjens budget_versions)
     *   2. budget_versions
     *   3. categorization_rules
     *   4. categories
     *   5. category_groups
     *
     * Säkerhetsspärr: Blockerar totalrensningen om familjen redan har bokförda rader i
     * bank_transactions eller transaction_splits.
     *
     * @return array{
     *   deleted_budget_lines: int,
     *   deleted_budget_versions: int,
     *   deleted_rules: int,
     *   deleted_categories: int,
     *   deleted_groups: int
     * }
     */
    public function resetSeedData(TenantContext $ctx): array
    {
        $familyId = $ctx->requireFamilyId();
        $pdo = $this->pdo ?? Database::connection();

        $result = $this->runInTransaction($pdo, static function (PDO $tx) use ($familyId): array {
            $txStmt = $tx->prepare('SELECT COUNT(*) FROM bank_transactions WHERE family_id = :fid');
            $txStmt->execute([':fid' => $familyId]);
            $txCount = (int) $txStmt->fetchColumn();

            $splitStmt = $tx->prepare('SELECT COUNT(*) FROM transaction_splits WHERE family_id = :fid');
            $splitStmt->execute([':fid' => $familyId]);
            $splitCount = (int) $splitStmt->fetchColumn();

            if ($txCount > 0 || $splitCount > 0) {
                throw new RuntimeException(
                    'Kan inte rensa kategoriregistret eftersom det redan finns kopplade transaktioner.'
                );
            }

            // 1. budget_lines (för familjens budget_versions)
            $delBudgetLines = $tx->prepare(
                'DELETE FROM budget_lines
                 WHERE family_id = :fid
                   AND budget_version_id IN (SELECT id FROM budget_versions WHERE family_id = :fid2)'
            );
            $delBudgetLines->execute([':fid' => $familyId, ':fid2' => $familyId]);
            $deletedBudgetLines = $delBudgetLines->rowCount();

            // 2. budget_versions
            $delBudgetVersions = $tx->prepare('DELETE FROM budget_versions WHERE family_id = :fid');
            $delBudgetVersions->execute([':fid' => $familyId]);
            $deletedBudgetVersions = $delBudgetVersions->rowCount();

            // 3. categorization_rules
            $delRules = $tx->prepare('DELETE FROM categorization_rules WHERE family_id = :fid');
            $delRules->execute([':fid' => $familyId]);
            $deletedRules = $delRules->rowCount();

            // 4. categories
            $delCategories = $tx->prepare('DELETE FROM categories WHERE family_id = :fid');
            $delCategories->execute([':fid' => $familyId]);
            $deletedCategories = $delCategories->rowCount();

            // 5. category_groups
            $delGroups = $tx->prepare('DELETE FROM category_groups WHERE family_id = :fid');
            $delGroups->execute([':fid' => $familyId]);
            $deletedGroups = $delGroups->rowCount();

            return [
                'deleted_budget_lines'    => $deletedBudgetLines,
                'deleted_budget_versions' => $deletedBudgetVersions,
                'deleted_rules'           => $deletedRules,
                'deleted_categories'      => $deletedCategories,
                'deleted_groups'          => $deletedGroups,
            ];
        });

        Auth::auditLog(
            $familyId,
            $ctx->userId,
            $ctx->actorRole(),
            'EXCEL_SEED_DATA_RESET',
            'category_group',
            null,
            $result
        );

        return $result;
    }

    /**
     * Säker rensning av felimporterade kontokategorier för verifierad familj.
     * Raderar ENDAST kategorier vars namn eller föräldragrupp matchar kända kontonamn eller familjens accounts.display_name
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

        $result = $this->runInTransaction($pdo, static function (PDO $tx) use ($familyId, $extraAccountNames): array {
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
     * @param array<int, array<string, string>> $rowsByCol
     * @return array{
     *   categories: list<array{row: int, group: string, flow_type: string, category: string}>,
     *   rules: list<array{row: int, priority: int, pattern: string, category: string, group: ?string, always_review: bool}>,
     *   detected_account_names: list<string>,
     *   skipped_rows: list<array<string, mixed>>,
     *   rows_scanned: int
     * }
     */
    public static function parseHelpDataSheet(array $rowsByCol, string $sheetLabel = 'Hjälp data'): array
    {
        $categories = [];
        $categoriesByLower = [];
        $seenCatPairs = [];
        $rules = [];
        $detectedAccounts = [];
        $skippedRows = [];
        $rowsScanned = 0;

        foreach ($rowsByCol as $rowNum => $row) {
            if ($rowNum < 3) {
                continue;
            }
            $rowsScanned++;

            // Samla kontonamn från kolumn B enbart för att kunna städa ev. tidigare felimporter (aldrig som kategorier!)
            $colB = self::cleanLabel((string) ($row['B'] ?? ''));
            if ($colB !== '' && !self::isHeaderLiteral($colB)) {
                $detectedAccounts[self::normalizeKey($colB)] = $colB;
            }

            $subCat = self::cleanLabel((string) ($row['E'] ?? ''));
            $mainGroup = self::cleanLabel((string) ($row['F'] ?? ''));

            if ($subCat === '' && $mainGroup === '') {
                continue;
            }
            if (self::isHeaderLiteral($subCat) || self::isHeaderLiteral($mainGroup)) {
                continue;
            }

            if ($subCat !== '' && $mainGroup === '') {
                $skippedRows[] = [
                    'sheet'  => $sheetLabel,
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

            $subKey = self::normalizeKey($subCat);
            if (!isset($seenCatPairs[$subKey])) {
                $seenCatPairs[$subKey] = true;
                $cleanGroup = self::canonicalizeGroupName($mainGroup);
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

        // Läs regler strikt från kolumn H (Innehåller) & I (Kategori), fr.o.m. rad 3
        foreach ($rowsByCol as $rowNum => $row) {
            if ($rowNum < 3) {
                continue;
            }

            $pattern = self::cleanLabel((string) ($row['H'] ?? ''));
            $targetCat = self::cleanLabel((string) ($row['I'] ?? ''));

            if ($pattern === '' && $targetCat === '') {
                continue;
            }
            if (self::isHeaderLiteral($pattern) || self::isHeaderLiteral($targetCat)) {
                continue;
            }

            if ($pattern === '' || $targetCat === '') {
                $skippedRows[] = [
                    'sheet'  => $sheetLabel,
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
            'skipped_rows'           => $skippedRows,
            'rows_scanned'           => $rowsScanned,
        ];
    }

    /**
     * Läser huvudkategorimappningen under "Utgifter" i fliken "Budget Diagram" (fr.o.m. rad 4 tills SUMMA i kolumn B).
     * - Kolumn A (när ifylld) sätter aktuell Huvudkategori (t.ex. Bilkostnader, Huset, Löpande utgifter, Studielån, Sparande).
     * - Kolumn B mappas (skiftlägesokänsligt) till aktuell Huvudkategori.
     *
     * @param array<int, array<string, string>> $rowsByCol
     * @return array{map: array<string, string>, rows_scanned: int}
     */
    public static function parseBudgetDiagramSheet(array $rowsByCol): array
    {
        $map = [];
        $currentGroup = '';
        $rowsScanned = 0;

        foreach ($rowsByCol as $rowNum => $row) {
            if ($rowNum < 4) {
                continue;
            }
            $rowsScanned++;

            $colA = self::cleanLabel((string) ($row['A'] ?? ''));
            $colB = self::cleanLabel((string) ($row['B'] ?? ''));

            if ($colB !== '' && preg_match('/^summa\b/iu', $colB) === 1) {
                break;
            }
            if ($colA !== '' && preg_match('/^(summa|totalt)\b/iu', $colA) === 1) {
                break;
            }

            if ($colA !== '' && !self::isHeaderLiteral($colA) && mb_strtolower($colA, 'UTF-8') !== 'utgifter') {
                $currentGroup = self::canonicalizeGroupName($colA);
            }

            if ($colB !== '' && $currentGroup !== '' && !self::isHeaderLiteral($colB)) {
                $map[self::normalizeKey($colB)] = $currentGroup;
            }
        }

        return [
            'map'          => $map,
            'rows_scanned' => $rowsScanned,
        ];
    }

    /**
     * Läser samtliga utgifts- och sparkategorier från fliken "Budget utgifter" (fr.o.m. rad 3, kolumn D–O = Jan–Dec):
     * - Icke-tom kolumn A som inte börjar med "(" och inte är Summa/Totalt startar ett nytt kategoriblock.
     * - När kolumn B (trimmad, skiftlägesokänsligt, med/utan kolon) är "summa" läses blockets 12 månadsbelopp från D–O.
     * - Om ett block saknar Summa:-rad används summan av blockets enskilda rader som fallback.
     * - Importerar ALLA kategorier, inklusive de med 0 kr i alla 12 månader.
     *
     * @param array<int, array<string, string>> $rowsByCol
     * @param array<string, string> $diagramMap norm(subcategory) => mainGroup
     * @return array{
     *   entries: list<array{
     *     row: int,
     *     kind: string,
     *     category: string,
     *     diagram_group: ?string,
     *     fallback_group: string,
     *     group: string,
     *     flow_type: string,
     *     months: array<int, string>,
     *     annual_total_sek: string
     *   }>,
     *   annual_total_sek: string,
     *   skipped_rows: list<array<string, mixed>>,
     *   rows_scanned: int
     * }
     */
    public static function parseBudgetExpensesSheet(
        array $rowsByCol,
        array $diagramMap = [],
        string $sheetLabel = 'Budget utgifter'
    ): array {
        $entries = [];
        $skippedRows = [];
        $rowsScanned = 0;
        $annualGrandTotal = '0.00';

        $currentCategory = null;
        $currentStartRow = 0;
        $pendingRowSums = self::zeroMonths();

        $finalizeBlock = static function (
            string $categoryName,
            int $startRow,
            array $months
        ) use (&$entries, &$annualGrandTotal, $diagramMap): void {
            $cleanCat = mb_substr(self::cleanLabel($categoryName), 0, 100);
            $normCat = self::normalizeKey($cleanCat);
            $diagramGroup = isset($diagramMap[$normCat])
                ? self::canonicalizeGroupName($diagramMap[$normCat])
                : null;
            $fallbackGroup = self::inferExpenseGroupFallback($cleanCat);
            $resolvedGroup = $diagramGroup ?? $fallbackGroup;
            $flowType = self::inferGroupFlowType($resolvedGroup);

            $rowAnnual = '0.00';
            for ($m = 1; $m <= 12; $m++) {
                $rowAnnual = DecimalMath::add($rowAnnual, $months[$m] ?? '0.00', 2);
            }
            $annualGrandTotal = DecimalMath::add($annualGrandTotal, $rowAnnual, 2);

            $entries[] = [
                'row'              => $startRow,
                'kind'             => 'EXPENSE',
                'category'         => $cleanCat,
                'diagram_group'    => $diagramGroup,
                'fallback_group'   => $fallbackGroup,
                'group'            => $resolvedGroup,
                'flow_type'        => $flowType,
                'months'           => $months,
                'annual_total_sek' => $rowAnnual,
            ];
        };

        foreach ($rowsByCol as $rowNum => $row) {
            if ($rowNum < 3) {
                continue;
            }
            $rowsScanned++;

            $colA = self::cleanLabel((string) ($row['A'] ?? ''));
            $colB = self::cleanLabel((string) ($row['B'] ?? ''));
            $colBNorm = rtrim(mb_strtolower($colB, 'UTF-8'), ": \t");

            // Ignorera totalsummor i kolumn A ("Summa", "Summa utgifter", "Totalt" m.fl.)
            if ($colA !== '' && preg_match('/^(summa|totalt|total)\b/iu', $colA) === 1) {
                if ($currentCategory !== null) {
                    $finalizeBlock($currentCategory, $currentStartRow, $pendingRowSums);
                    $currentCategory = null;
                    $pendingRowSums = self::zeroMonths();
                }
                continue;
            }

            // Nytt kategoriblock när kolumn A är ifylld och INTE börjar med "(" (t.ex. "(inkl försäkr + service)")
            if ($colA !== '' && !str_starts_with($colA, '(') && !self::isHeaderLiteral($colA)) {
                if ($currentCategory !== null) {
                    // Föregående block saknade Summa:-rad -> använd summering av dess enskilda rader som fallback
                    $finalizeBlock($currentCategory, $currentStartRow, $pendingRowSums);
                }
                $currentCategory = $colA;
                $currentStartRow = $rowNum;
                $pendingRowSums = self::zeroMonths();
            }

            if ($currentCategory === null) {
                continue;
            }

            $rowMonths = self::readBudgetMonthsFromRow($row);

            if ($colBNorm === 'summa') {
                // Blockets definitiva Summa:-rad i kolumn D–O
                $finalizeBlock($currentCategory, $currentStartRow, $rowMonths);
                $currentCategory = null;
                $pendingRowSums = self::zeroMonths();
            } elseif (preg_match('/^(totalt|summa\s+utgifter|total\s+utgift)/iu', $colB) === 1) {
                // Övergripande totalsumma på arknivå -> avsluta ev. öppet block med fallback-summa och ignorera raden
                $finalizeBlock($currentCategory, $currentStartRow, $pendingRowSums);
                $currentCategory = null;
                $pendingRowSums = self::zeroMonths();
            } else {
                // Ackumulera enskilda rader som fallback utifall blocket saknar Summa:-rad
                for ($m = 1; $m <= 12; $m++) {
                    $pendingRowSums[$m] = DecimalMath::add($pendingRowSums[$m], $rowMonths[$m], 2);
                }
            }
        }

        // Om sista blocket i arket saknade Summa:-rad, spara fallback-summan
        if ($currentCategory !== null) {
            $finalizeBlock($currentCategory, $currentStartRow, $pendingRowSums);
        }

        return [
            'entries'          => $entries,
            'annual_total_sek' => $annualGrandTotal,
            'skipped_rows'     => $skippedRows,
            'rows_scanned'     => $rowsScanned,
        ];
    }

    /**
     * Låst parser för fliken "Budget inkomster" i Budgetuträkning 2026 ny.xlsx:
     * - Läser från rad 3 och nedåt tills kolumn A är tom eller börjar med "Summa"
     *   (rad 10+ är summor/differenser och importeras aldrig).
     * - Kolumn A = Underkategori under huvudkategorin "Intäkter" (flow_type = 'INCOME').
     * - Kolumn D–O = Månad 1 (Jan) till 12 (Dec).
     * - Inkluderar även rader med 0 kr (t.ex. Studiebidrag, Bonus, Skatteåterbäring).
     *
     * @param array<int, array<string, string>> $rowsByCol
     * @return array{
     *   entries: list<array{
     *     row: int,
     *     kind: string,
     *     category: string,
     *     diagram_group: ?string,
     *     fallback_group: string,
     *     group: string,
     *     flow_type: string,
     *     months: array<int, string>,
     *     annual_total_sek: string
     *   }>,
     *   annual_total_sek: string,
     *   has_detailed_salary_rows: bool,
     *   rows_scanned: int
     * }
     */
    public static function parseBudgetIncomeSheet(array $rowsByCol, string $sheetLabel = 'Budget inkomster'): array
    {
        $entries = [];
        $hasDetailedSalaryRows = false;
        $rowsScanned = 0;
        $annualGrandTotal = '0.00';

        if ($rowsByCol === []) {
            return [
                'entries'                  => [],
                'annual_total_sek'         => '0.00',
                'has_detailed_salary_rows' => false,
                'rows_scanned'             => 0,
            ];
        }

        $maxRow = max(array_keys($rowsByCol));
        for ($rowNum = 3; $rowNum <= $maxRow; $rowNum++) {
            $row = $rowsByCol[$rowNum] ?? [];
            $catCol = self::cleanLabel((string) ($row['A'] ?? ''));

            // Avbryt direkt när kolumn A är tom eller börjar med "Summa"
            if ($catCol === '' || preg_match('/^summa\b/iu', $catCol) === 1) {
                break;
            }

            $rowsScanned++;

            if (preg_match('/^lön\s+\S+/iu', $catCol) === 1) {
                $hasDetailedSalaryRows = true;
            }

            $months = self::readBudgetMonthsFromRow($row);
            $rowAnnual = '0.00';
            for ($m = 1; $m <= 12; $m++) {
                $rowAnnual = DecimalMath::add($rowAnnual, $months[$m], 2);
            }
            $annualGrandTotal = DecimalMath::add($annualGrandTotal, $rowAnnual, 2);

            $entries[] = [
                'row'              => $rowNum,
                'kind'             => 'INCOME',
                'category'         => mb_substr($catCol, 0, 100),
                'diagram_group'    => 'Intäkter',
                'fallback_group'   => 'Intäkter',
                'group'            => 'Intäkter',
                'flow_type'        => 'INCOME',
                'months'           => $months,
                'annual_total_sek' => $rowAnnual,
            ];
        }

        return [
            'entries'                  => $entries,
            'annual_total_sek'         => $annualGrandTotal,
            'has_detailed_salary_rows' => $hasDetailedSalaryRows,
            'rows_scanned'             => $rowsScanned,
        ];
    }

    /**
     * Fallback-mappning av utgifts-/sparkategori till huvudkategori när varken Budget Diagram eller DB har match:
     * - Bil... -> Bilkostnader
     * - Huset.../Hus... -> Huset
     * - Norrfjärd... -> Norrfjärd
     * - Sparande... / Jämna Födelsedagar -> Sparande
     * - Studielån... -> Studielån
     * - Övriga -> Löpande utgifter
     */
    public static function inferExpenseGroupFallback(string $categoryName): string
    {
        $lower = mb_strtolower(self::cleanLabel($categoryName), 'UTF-8');

        if (preg_match('/^bil(?!jett)/u', $lower) === 1) {
            return 'Bilkostnader';
        }
        if (preg_match('/^hus(?!djur)/u', $lower) === 1) {
            return 'Huset';
        }
        if (preg_match('/^norrfjärd|^nfj\b/u', $lower) === 1) {
            return 'Norrfjärd';
        }
        if (preg_match('/^sparande|jämna\s+födelsedagar/u', $lower) === 1) {
            return 'Sparande';
        }
        if (preg_match('/^studielån/u', $lower) === 1) {
            return 'Studielån';
        }

        return 'Löpande utgifter';
    }

    /**
     * Härleder flow_type för huvudkategori:
     * Intäkt/Intäkter -> INCOME, Sparande -> SAVING, Överföring -> INTERNAL_TRANSFER,
     * Tjänsteutgifter -> REIMBURSABLE, annars EXPENSE.
     */
    public static function inferGroupFlowType(string $groupName, string $typeHint = ''): string
    {
        $gLower = mb_strtolower(self::cleanLabel($groupName), 'UTF-8');
        $tLower = mb_strtolower(self::cleanLabel($typeHint), 'UTF-8');

        if (preg_match('/^intäkt|inkomst/u', $tLower) === 1 || preg_match('/^intäkt|inkomst/u', $gLower) === 1) {
            return 'INCOME';
        }
        if (preg_match('/^sparande|investering/u', $tLower) === 1 || preg_match('/^sparande|investering/u', $gLower) === 1) {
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

    public static function cleanLabel(string $text): string
    {
        $noNbsp = str_replace("\u{00A0}", ' ', $text);
        return preg_replace('/\s+/u', ' ', trim($noNbsp)) ?? trim($noNbsp);
    }

    /**
     * Normaliserar kända stavningsvarianter för huvudkategorier (t.ex. "Studiellån" -> "Studielån").
     */
    public static function canonicalizeGroupName(string $groupName): string
    {
        $clean = mb_substr(self::cleanLabel($groupName), 0, 100);
        $norm = self::normalizeKey($clean);
        return self::GROUP_NAME_ALIASES[$norm] ?? $clean;
    }

    /**
     * Returnerar motsvarande 2026-budgetkategori för ett äldre kategorinamn från Ekonomiuppföljning v4.xlsm,
     * eller null om ingen sammanslagningsmappning finns.
     */
    public static function resolveLegacyCategoryAlias(string $categoryName): ?string
    {
        $norm = self::normalizeKey($categoryName);
        return self::LEGACY_CATEGORY_ALIASES[$norm] ?? null;
    }

    /**
     * Kör callback i transaktion på angiven PDO-anslutning (stödjer både injicerad test-PDO och Database::connection()).
     *
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    private function runInTransaction(PDO $pdo, callable $callback): mixed
    {
        if ($this->pdo === null) {
            return Database::transaction($callback);
        }

        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }

        try {
            $result = $callback($pdo);
            if ($started) {
                $pdo->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $parsed
     * @return array<string, mixed>
     */
    private function persistParsedSeed(PDO $pdo, TenantContext $ctx, array $parsed): array
    {
        $familyId = $ctx->requireFamilyId();

        return $this->runInTransaction($pdo, static function (PDO $tx) use ($familyId, $ctx, $parsed): array {
            $groupsCreated = 0;
            $groupsExistingMatched = [];
            $categoriesCreated = 0;
            $categoriesExistingMatched = [];
            $categoriesUpserted = 0;
            $rulesCreated = 0;
            $rulesUpdated = 0;
            $rulesAliased = 0;
            $budgetYearsImported = [];
            $budgetRowsPerYear = [];
            $budgetLinesPerYear = [];
            $budgetLinesUpserted = 0;

            $skippedRows = array_merge(
                $parsed['rules_data']['skipped_rows'] ?? [],
                $parsed['budget_data']['skipped_rows'] ?? []
            );

            // Ladda befintliga huvudkategorier för hela familjen (inkl. ev. arkiverade så vi kan återaktivera)
            $groupCache = []; // norm(canonical(name)) => ['id' => int, 'name' => string, 'is_active' => int]
            $groupById = [];  // id => ['id' => int, 'name' => string, 'is_active' => int]
            $gStmt = $tx->prepare(
                'SELECT id, name, is_active FROM category_groups WHERE family_id = :fid ORDER BY is_active DESC, id ASC'
            );
            $gStmt->execute([':fid' => $familyId]);
            foreach ($gStmt->fetchAll() as $g) {
                $gid = (int) $g['id'];
                $gName = (string) $g['name'];
                $normKey = self::normalizeKey(self::canonicalizeGroupName($gName));
                $entry = [
                    'id'        => $gid,
                    'name'      => $gName,
                    'is_active' => (int) $g['is_active'],
                ];
                if (!isset($groupCache[$normKey])) {
                    $groupCache[$normKey] = $entry;
                }
                $groupById[$gid] = $entry;
            }

            // Ladda befintliga underkategorier globalt över hela familjen (aldrig dubbletter över huvudkategorier)
            $catByLower = []; // norm(name) => ['id' => int, 'group_id' => int, 'name' => string, 'is_active' => int]
            $cStmt = $tx->prepare(
                'SELECT id, category_group_id, name, is_active FROM categories WHERE family_id = :fid ORDER BY is_active DESC, id ASC'
            );
            $cStmt->execute([':fid' => $familyId]);
            foreach ($cStmt->fetchAll() as $c) {
                $cName = (string) $c['name'];
                $normName = self::normalizeKey($cName);
                if (!isset($catByLower[$normName])) {
                    $catByLower[$normName] = [
                        'id'        => (int) $c['id'],
                        'group_id'  => (int) $c['category_group_id'],
                        'name'      => $cName,
                        'is_active' => (int) $c['is_active'],
                    ];
                }
            }

            $maxSortStmt = $tx->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM category_groups WHERE family_id = :fid');
            $maxSortStmt->execute([':fid' => $familyId]);
            $maxGroupSort = (int) $maxSortStmt->fetchColumn();
            $maxCatSortByGroup = [];
            $maxCatSortStmt = $tx->prepare(
                'SELECT category_group_id, COALESCE(MAX(sort_order), 0) AS max_sort FROM categories WHERE family_id = :fid GROUP BY category_group_id'
            );
            $maxCatSortStmt->execute([':fid' => $familyId]);
            foreach ($maxCatSortStmt->fetchAll() as $msRow) {
                $maxCatSortByGroup[(int) $msRow['category_group_id']] = (int) $msRow['max_sort'];
            }
            $paletteIdx = count($groupCache);

            $findGroupGlobal = $tx->prepare(
                'SELECT id, name, is_active
                 FROM category_groups
                 WHERE family_id = :fid AND LOWER(TRIM(name)) = LOWER(TRIM(:name))
                 ORDER BY is_active DESC, id ASC
                 LIMIT 1'
            );
            $insertGroup = $tx->prepare(
                'INSERT INTO category_groups (family_id, name, flow_type, color_hex, sort_order, is_active)
                 VALUES (:fid, :name, :flow, :color, :sort, 1)'
            );
            $reactivateGroup = $tx->prepare('UPDATE category_groups SET is_active = 1 WHERE id = :id AND family_id = :fid');

            $findCategoryGlobal = $tx->prepare(
                'SELECT id, category_group_id, name, is_active
                 FROM categories
                 WHERE family_id = :fid AND LOWER(TRIM(name)) = LOWER(TRIM(:name))
                 ORDER BY is_active DESC, id ASC
                 LIMIT 1'
            );
            $insertCategory = $tx->prepare(
                'INSERT INTO categories (family_id, category_group_id, name, sort_order, is_active)
                 VALUES (:fid, :gid, :name, :sort, 1)'
            );
            $reactivateCategory = $tx->prepare('UPDATE categories SET is_active = 1 WHERE id = :id AND family_id = :fid');

            $ensureGroup = static function (string $groupName, string $flowType) use (
                $tx,
                $familyId,
                &$groupCache,
                &$groupById,
                &$maxGroupSort,
                &$paletteIdx,
                &$groupsCreated,
                &$groupsExistingMatched,
                $findGroupGlobal,
                $insertGroup,
                $reactivateGroup
            ): int {
                $cleanGroup = self::canonicalizeGroupName($groupName);
                $normGroup = self::normalizeKey($cleanGroup);

                if (isset($groupCache[$normGroup])) {
                    $gid = $groupCache[$normGroup]['id'];
                    if ($groupCache[$normGroup]['is_active'] !== 1) {
                        $reactivateGroup->execute([':id' => $gid, ':fid' => $familyId]);
                        $groupCache[$normGroup]['is_active'] = 1;
                        if (isset($groupById[$gid])) {
                            $groupById[$gid]['is_active'] = 1;
                        }
                    }
                    $groupsExistingMatched[$gid] = true;
                    return $gid;
                }

                // Extra global DB-kontroll på (family_id, LOWER(TRIM(name))) innan INSERT
                $findGroupGlobal->execute([':fid' => $familyId, ':name' => $cleanGroup]);
                $dbGroup = $findGroupGlobal->fetch();
                if (is_array($dbGroup)) {
                    $gid = (int) $dbGroup['id'];
                    $dbName = (string) $dbGroup['name'];
                    if ((int) $dbGroup['is_active'] !== 1) {
                        $reactivateGroup->execute([':id' => $gid, ':fid' => $familyId]);
                    }
                    $entry = ['id' => $gid, 'name' => $dbName, 'is_active' => 1];
                    $groupCache[$normGroup] = $entry;
                    $groupById[$gid] = $entry;
                    $groupsExistingMatched[$gid] = true;
                    return $gid;
                }

                $maxGroupSort += 1;
                $color = self::NORDIC_PALETTE[$paletteIdx % count(self::NORDIC_PALETTE)];
                $paletteIdx++;

                $insertGroup->execute([
                    ':fid'   => $familyId,
                    ':name'  => $cleanGroup,
                    ':flow'  => $flowType,
                    ':color' => $color,
                    ':sort'  => $maxGroupSort,
                ]);
                $gid = (int) $tx->lastInsertId();
                $groupsCreated++;

                $entry = ['id' => $gid, 'name' => $cleanGroup, 'is_active' => 1];
                $groupCache[$normGroup] = $entry;
                $groupById[$gid] = $entry;
                return $gid;
            };

            $reuseExistingCategory = static function (array &$catEntry) use (
                $familyId,
                &$groupCache,
                &$groupById,
                &$categoriesExistingMatched,
                &$categoriesUpserted,
                $reactivateCategory,
                $reactivateGroup
            ): int {
                $cid = (int) $catEntry['id'];
                if ((int) $catEntry['is_active'] !== 1) {
                    $reactivateCategory->execute([':id' => $cid, ':fid' => $familyId]);
                    $catEntry['is_active'] = 1;
                }
                $parentGid = (int) $catEntry['group_id'];
                if (isset($groupById[$parentGid]) && (int) $groupById[$parentGid]['is_active'] !== 1) {
                    $reactivateGroup->execute([':id' => $parentGid, ':fid' => $familyId]);
                    $groupById[$parentGid]['is_active'] = 1;
                    $pNorm = self::normalizeKey(self::canonicalizeGroupName($groupById[$parentGid]['name']));
                    if (isset($groupCache[$pNorm])) {
                        $groupCache[$pNorm]['is_active'] = 1;
                    }
                }
                $categoriesExistingMatched[$cid] = true;
                $categoriesUpserted++;
                return $cid;
            };

            $ensureCategoryUnderGroup = static function (string $groupName, string $catName, string $flowType) use (
                $tx,
                $familyId,
                $ensureGroup,
                $reuseExistingCategory,
                &$catByLower,
                &$maxCatSortByGroup,
                &$categoriesCreated,
                &$categoriesUpserted,
                $findCategoryGlobal,
                $insertCategory
            ): int {
                $cleanCat = mb_substr(self::cleanLabel($catName), 0, 100);
                $normCat = self::normalizeKey($cleanCat);

                // Global unikhet per familj: återanvänd alltid befintlig underkategori oavsett huvudkategori
                if (isset($catByLower[$normCat])) {
                    return $reuseExistingCategory($catByLower[$normCat]);
                }

                // Extra global DB-kontroll på (family_id, LOWER(TRIM(name))) innan huvudkategori/underkategori skapas
                $findCategoryGlobal->execute([':fid' => $familyId, ':name' => $cleanCat]);
                $dbCat = $findCategoryGlobal->fetch();
                if (is_array($dbCat)) {
                    $catByLower[$normCat] = [
                        'id'        => (int) $dbCat['id'],
                        'group_id'  => (int) $dbCat['category_group_id'],
                        'name'      => (string) $dbCat['name'],
                        'is_active' => (int) $dbCat['is_active'],
                    ];
                    return $reuseExistingCategory($catByLower[$normCat]);
                }

                $groupId = $ensureGroup($groupName, $flowType);
                $maxCatSortByGroup[$groupId] = ($maxCatSortByGroup[$groupId] ?? 0) + 1;

                $insertCategory->execute([
                    ':fid'  => $familyId,
                    ':gid'  => $groupId,
                    ':name' => $cleanCat,
                    ':sort' => $maxCatSortByGroup[$groupId],
                ]);
                $cid = (int) $tx->lastInsertId();
                $categoriesCreated++;

                $catByLower[$normCat] = [
                    'id'        => $cid,
                    'group_id'  => $groupId,
                    'name'      => $cleanCat,
                    'is_active' => 1,
                ];
                $categoriesUpserted++;

                return $cid;
            };

            // 1. Månadsbudgetar från Budget inkomster & Budget utgifter (ersätter budget_lines för importerat år)
            $findVersion = $tx->prepare(
                'SELECT id FROM budget_versions WHERE family_id = :fid AND budget_year = :yr AND version_no = 1 LIMIT 1'
            );
            $insertVersion = $tx->prepare(
                "INSERT INTO budget_versions (family_id, budget_year, version_no, effective_from_month, label, created_by_user_id)
                 VALUES (:fid, :yr, 1, 1, 'Ursprunglig budget (Excel Seed)', :uid)"
            );
            $deleteVersionLines = $tx->prepare(
                'DELETE FROM budget_lines WHERE family_id = :fid AND budget_version_id = :vid'
            );
            $insertLine = $tx->prepare(
                'INSERT INTO budget_lines (family_id, budget_version_id, category_id, month_no, amount_sek)
                 VALUES (:fid, :vid, :cid, :month, :amt)'
            );
            $updateLine = $tx->prepare(
                'UPDATE budget_lines
                 SET amount_sek = :amt
                 WHERE family_id = :fid AND budget_version_id = :vid AND category_id = :cid AND month_no = :month'
            );

            $mergedLonRemoved = false;
            $hasDetailedSalaryRows = (bool) ($parsed['budget_data']['has_detailed_salary_rows'] ?? false);
            $importedVersionIds = [];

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

                // Ersätt budgetrader för målversionen (ingen ackumulering/dubbelräkning vid omkörning)
                $deleteVersionLines->execute([
                    ':fid' => $familyId,
                    ':vid' => $versionId,
                ]);

                $importedVersionIds[] = $versionId;
                $rowsThisYear = 0;
                $linesThisYear = 0;
                $writtenLineKeys = [];

                foreach ($entries as $entry) {
                    $normCat = self::normalizeKey($entry['category']);

                    // Prioriterad huvudkategorilösning för utgifter:
                    // 1. Budget Diagram (diagram_group, kanoniserad t.ex. Studiellån -> Studielån)
                    // 2. Befintlig kategori i databasen med samma namn (skiftlägesokänsligt)
                    // 3. Prefix-/nyckelordsfallback (fallback_group)
                    if (($entry['kind'] ?? 'EXPENSE') === 'INCOME') {
                        $resolvedGroup = 'Intäkter';
                        $resolvedFlow = 'INCOME';
                    } elseif (!empty($entry['diagram_group'])) {
                        $resolvedGroup = self::canonicalizeGroupName((string) $entry['diagram_group']);
                        $resolvedFlow = self::inferGroupFlowType($resolvedGroup);
                    } elseif (isset($catByLower[$normCat], $groupById[$catByLower[$normCat]['group_id']])) {
                        $resolvedGroup = $groupById[$catByLower[$normCat]['group_id']]['name'];
                        $resolvedFlow = self::inferGroupFlowType($resolvedGroup);
                    } else {
                        $resolvedGroup = self::canonicalizeGroupName((string) ($entry['fallback_group'] ?? 'Löpande utgifter'));
                        $resolvedFlow = self::inferGroupFlowType($resolvedGroup);
                    }

                    $catId = $ensureCategoryUnderGroup($resolvedGroup, $entry['category'], $resolvedFlow);
                    $rowsThisYear++;

                    foreach ($entry['months'] as $monthNo => $amountSek) {
                        $monthInt = (int) $monthNo;
                        $normalizedAmt = DecimalMath::normalize($amountSek, 2);
                        $lineKey = $versionId . ':' . $catId . ':' . $monthInt;

                        if (isset($writtenLineKeys[$lineKey])) {
                            $updateLine->execute([
                                ':fid'   => $familyId,
                                ':vid'   => $versionId,
                                ':cid'   => $catId,
                                ':month' => $monthInt,
                                ':amt'   => $normalizedAmt,
                            ]);
                        } else {
                            $insertLine->execute([
                                ':fid'   => $familyId,
                                ':vid'   => $versionId,
                                ':cid'   => $catId,
                                ':month' => $monthInt,
                                ':amt'   => $normalizedAmt,
                            ]);
                            $writtenLineKeys[$lineKey] = true;
                        }
                        $linesThisYear++;
                        $budgetLinesUpserted++;
                    }
                }

                $budgetYearsImported[] = $yearInt;
                $budgetRowsPerYear[(string) $yearInt] = $rowsThisYear;
                $budgetLinesPerYear[(string) $yearInt] = $linesThisYear;
            }

            // 2. Kategorier från Hjälp data (strikt kolumn E & F)
            foreach ($parsed['rules_data']['categories'] as $catDef) {
                // Om äldre kategorinamn slagits ihop med en befintlig 2026-budgetkategori i familjen:
                // återanvänd den befintliga kategorin utan att skapa dubblett eller extra huvudkategori.
                $aliasTarget = self::resolveLegacyCategoryAlias($catDef['category']);
                if ($aliasTarget !== null) {
                    $normAlias = self::normalizeKey($aliasTarget);
                    if (isset($catByLower[$normAlias])) {
                        $reuseExistingCategory($catByLower[$normAlias]);
                        continue;
                    }
                }

                $ensureCategoryUnderGroup($catDef['group'], $catDef['category'], $catDef['flow_type']);
            }

            // 3. Prioriterade regler från Hjälp data (strikt kolumn H & I)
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
                $matched = null;

                // 3a. Mappa äldre/sammanslagna kategorinamn till motsvarande befintlig kategori i familjen
                $aliasTarget = self::resolveLegacyCategoryAlias($rule['category']);
                if ($aliasTarget !== null) {
                    $normAlias = self::normalizeKey($aliasTarget);
                    if (isset($catByLower[$normAlias])) {
                        $matched = $catByLower[$normAlias];
                        $rulesAliased++;
                    }
                }

                // 3b. Exakt match (skiftlägesokänsligt) i hela familjens kategoriregister
                if ($matched === null && isset($catByLower[$normTarget])) {
                    $matched = $catByLower[$normTarget];
                }

                // 3c. Om äldre kategorinamn saknar motsvarande sammanslagen kategori i familjen:
                //     skapa underkategorin utan budgetrader så att regeln kan kopplas.
                if ($matched === null && $aliasTarget !== null) {
                    $fallbackGroup = $rule['group'] ?? self::inferExpenseGroupFallback($rule['category']);
                    $fallbackFlow = self::inferGroupFlowType($fallbackGroup);
                    $createdCatId = $ensureCategoryUnderGroup($fallbackGroup, $rule['category'], $fallbackFlow);
                    $matched = $catByLower[$normTarget] ?? [
                        'id'        => $createdCatId,
                        'group_id'  => 0,
                        'name'      => $rule['category'],
                        'is_active' => 1,
                    ];
                }

                if ($matched === null) {
                    $skippedRows[] = [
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

            // Radera tidigare ihopslagen "Lön"-kategori under "Intäkter" (samt dess budget_lines) om den saknar kopplade transaktioner
            if ($hasDetailedSalaryRows && isset($groupCache['intäkter'])) {
                $intakterGroupId = (int) $groupCache['intäkter']['id'];

                if (isset($catByLower['lön']) && (int) $catByLower['lön']['group_id'] === $intakterGroupId) {
                    $lonCatId = (int) $catByLower['lön']['id'];

                    $txCntStmt = $tx->prepare('SELECT COUNT(*) FROM bank_transactions WHERE family_id = :fid AND category_id = :cid');
                    $txCntStmt->execute([':fid' => $familyId, ':cid' => $lonCatId]);
                    $txCount = (int) $txCntStmt->fetchColumn();

                    $spCntStmt = $tx->prepare('SELECT COUNT(*) FROM transaction_splits WHERE family_id = :fid AND category_id = :cid');
                    $spCntStmt->execute([':fid' => $familyId, ':cid' => $lonCatId]);
                    $splitCount = (int) $spCntStmt->fetchColumn();

                    if ($txCount === 0 && $splitCount === 0) {
                        $tx->prepare('DELETE FROM categories WHERE family_id = :fid AND id = :cid')
                            ->execute([':fid' => $familyId, ':cid' => $lonCatId]);
                        unset($catByLower['lön']);
                        $mergedLonRemoved = true;
                    } elseif ($importedVersionIds !== []) {
                        $vPlaceholders = implode(',', array_fill(0, count($importedVersionIds), '?'));
                        $delLines = $tx->prepare(
                            "DELETE FROM budget_lines WHERE family_id = ? AND category_id = ? AND budget_version_id IN ({$vPlaceholders})"
                        );
                        $delLines->execute(array_merge([$familyId, $lonCatId], $importedVersionIds));
                    }
                }
            }

            $totGroupsStmt = $tx->prepare('SELECT COUNT(*) FROM category_groups WHERE family_id = :fid AND is_active = 1');
            $totGroupsStmt->execute([':fid' => $familyId]);
            $totalGroupsAfter = (int) $totGroupsStmt->fetchColumn();

            $totCatsStmt = $tx->prepare('SELECT COUNT(*) FROM categories WHERE family_id = :fid AND is_active = 1');
            $totCatsStmt->execute([':fid' => $familyId]);
            $totalCatsAfter = (int) $totCatsStmt->fetchColumn();

            $skippedSlice = array_slice($skippedRows, 0, 100);

            return [
                'sheet_name'               => $parsed['sheet_name'],
                'sheets_read'              => $parsed['sheets_read'],
                'rows_scanned'             => $parsed['rows_scanned'],
                'budget_year'              => $parsed['budget_data']['budget_year'],
                'groups_created'           => $groupsCreated,
                'groups_existing'          => count($groupsExistingMatched),
                'groups_total'             => $totalGroupsAfter,
                'categories_created'       => $categoriesCreated,
                'categories_existing'      => count($categoriesExistingMatched),
                'categories_upserted'      => $categoriesUpserted,
                'categories_total'         => $totalCatsAfter,
                'rules_created'            => $rulesCreated,
                'rules_updated'            => $rulesUpdated,
                'rules_aliased'            => $rulesAliased,
                'rules_upserted'           => $rulesCreated + $rulesUpdated,
                'income_categories_count'  => (int) ($parsed['budget_data']['income_categories_count'] ?? 0),
                'expense_categories_count' => (int) ($parsed['budget_data']['expense_categories_count'] ?? 0),
                'income_annual_total_sek'  => (string) ($parsed['budget_data']['income_annual_total_sek'] ?? '0.00'),
                'expense_annual_total_sek' => (string) ($parsed['budget_data']['expense_annual_total_sek'] ?? '0.00'),
                'budget_years_imported'    => $budgetYearsImported,
                'budget_rows_per_year'     => $budgetRowsPerYear,
                'budget_lines_per_year'    => $budgetLinesPerYear,
                'budget_lines_upserted'    => $budgetLinesUpserted,
                'merged_lon_removed'       => $mergedLonRemoved,
                'skipped_rows'             => $skippedSlice,
                'skipped_count'            => count($skippedRows),
                'unmatched_rows'           => $skippedSlice,
                'unmatched_count'          => count($skippedRows),
            ];
        });
    }

    /**
     * @param array<string, string> $row
     * @return array<int, string>
     */
    private static function readBudgetMonthsFromRow(array $row): array
    {
        $months = self::zeroMonths();
        foreach (self::BUDGET_MONTH_COLUMNS as $colLetter => $monthNo) {
            $rawVal = trim((string) ($row[$colLetter] ?? ''));
            if ($rawVal === '' || $rawVal === '-' || $rawVal === '−') {
                continue;
            }
            $months[$monthNo] = self::parseExcelMoneyValue($rawVal);
        }
        return $months;
    }

    /**
     * @return array<int, string>
     */
    private static function zeroMonths(): array
    {
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[$m] = '0.00';
        }
        return $months;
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

    private static function extractYearFromCell(string $rawVal): ?int
    {
        $trimmed = trim($rawVal);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/\b(20\d{2})(?:\.0+)?\b/', $trimmed, $m) === 1) {
            return (int) $m[1];
        }
        return null;
    }

    private static function inferYearFromFilename(string $filename): ?int
    {
        if (preg_match('/\b(202[0-9]|203[0-9])\b/', $filename, $m) === 1) {
            return (int) $m[1];
        }
        return null;
    }

    private static function normalizeKey(string $text): string
    {
        return mb_strtolower(self::cleanLabel($text), 'UTF-8');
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
            'utgifter',
            'inkomster',
        ], true);
    }
}
