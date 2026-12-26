<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Reports;

use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\AI\MindStudioClient;
use PDO;
use RuntimeException;

/**
 * Multi-tenant MindStudio 6-sektions kvartalsrapportanalys & lättläst omskrivning.
 * - Publik kvartalsrapporttext skickas utan siffermaskering så tabeller och datum förblir 100 % intakta.
 * - Använder MindStudioClient::runWorkflow() (Database::reset/reconnect, App-ID-fallback & ai_usage_logs).
 * - Hämtar alltid en levande PDO-anslutning via Database::ensureAlive() efter långa AI-anrop.
 * - Validerar oförändrade värderingsband (DecimalMath) vid lättläst omskrivning och skapar atomär JSON-backup.
 */
final class ReportAnalysisService
{
    private const ALLOWED_QUARTERS = ['Q1', 'Q2', 'Q3', 'Q4'];

    /** @var list<string> */
    public const CANONICAL_SECTIONS = [
        '1_sektor_och_bolagstyp',
        '2_radata_och_finansiella_nyckeltal',
        '3_sekventiell_analys',
        '4_risker_och_mojligheter',
        '5_fundamentalt_varderingsresonemang',
        '6_teoretiska_varderingsscenarier',
    ];

    /** @var list<string> */
    private const SEARCH_PROFILE_KEYS = [
        'key_persons',
        'board_members',
        'group_companies',
        'macro_and_commodity_sensitivities',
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

    /**
     * Hämtar alltid en levande PDO-anslutning (undviker MySQL 2006 efter långa AI-anrop).
     */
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
        } catch (\Throwable $e) {
            if (Database::isConnectionLostException($e)) {
                $this->injectedPdo = Database::reconnect();
            }
        }
        return $this->injectedPdo;
    }

    private function ensureFreshConnectionAfterAi(): PDO
    {
        return $this->db();
    }

    /**
     * @return array<string, mixed>
     */
    public function analyzeReport(
        TenantContext $ctx,
        ?int $reportId,
        ?int $assetId = null,
        ?int $year = null,
        ?string $quarter = null,
        bool $forceRerun = false
    ): array {
        $familyId = $ctx->requireFamilyId();
        $isAdmin = $ctx->isFamilyAdmin();

        $record = $this->resolveReportAndAsset($familyId, $reportId, $assetId, $year, $quarter);
        $resolvedReportId = (int) $record['report_id'];
        $resolvedAssetId = (int) $record['family_asset_id'];
        $globalAssetId = $record['global_asset_id'] !== null ? (int) $record['global_asset_id'] : null;
        $reportYear = (int) $record['report_year'];
        $reportQuarter = strtoupper((string) $record['report_quarter']);
        $assetName = (string) $record['asset_name'];
        $assetTicker = (string) ($record['asset_ticker'] ?? '');
        $assetType = strtoupper((string) $record['asset_type']);
        $instrumentCurrency = strtoupper((string) ($record['currency'] ?: 'SEK'));

        if ($assetType === 'BENCHMARK') {
            throw new ReportIngestionException('INVALID_ASSET_TYPE', 'AI-kvartalsanalys kan inte köras på ett jämförelseindex.', 422);
        }
        if ($assetType === 'CERTIFICATE') {
            throw new ReportIngestionException(
                'INVALID_ASSET_TYPE',
                'AI-kvartalsanalys kan inte köras på ett certifikat. Ladda upp kvartalsrapporten på det underliggande bolaget istället.',
                422
            );
        }

        $alreadyAnalyzed = ReportIngestionService::isReportRowAnalyzed(['ai_analysis_json' => $record['ai_analysis_json'] ?? null]);
        if ($alreadyAnalyzed) {
            if (!$forceRerun) {
                throw new ReportIngestionException(
                    'REPORT_ALREADY_ANALYZED',
                    "Kvartalsrapporten för {$assetName} ({$reportQuarter} {$reportYear}) är redan analyserad. Administratörer kan välja \"Kör om AI-analys\".",
                    409
                );
            }
            if (!$isAdmin) {
                throw new ReportIngestionException(
                    'FORBIDDEN',
                    'Endast familjeadministratörer (FAMILY_ADMIN) får köra om en redan analyserad kvartalsrapport.',
                    403
                );
            }
        }

        $assembled = $this->assembleLaunchVariables($familyId, $record);
        $priorReportId = $assembled['prior_report_id'];
        // Publika bolagsrapporter ska INTE siffer-/kontonummermaskeras (bevarar nyckeltalstabeller och datum)
        $variables = $assembled['variables'];

        $workflow = MindStudioClient::resolveWorkflowName('quarterly_report', 'Main.flow');
        $msResp = $this->mindStudio->runWorkflow(
            $familyId,
            $ctx->userId > 0 ? $ctx->userId : null,
            'report',
            $workflow,
            'QUARTERLY_REPORT',
            $variables,
            true,
            false
        );

        $db = $this->ensureFreshConnectionAfterAi();

        $extracted = $this->decodeMindStudioAnalysisPayload($msResp['result']);
        $analysisPayload = $extracted['analysis'];
        $rawSearchProfile = $extracted['search_profile'];

        foreach (['1_sektor_och_bolagstyp', '2_radata_och_finansiella_nyckeltal', '6_teoretiska_varderingsscenarier'] as $rk) {
            if (!isset($analysisPayload[$rk]) || !is_array($analysisPayload[$rk])) {
                throw new ReportIngestionException(
                    'AI_MISSING_SECTION',
                    "MindStudio-svaret saknade den obligatoriska sektionen \"{$rk}\". Försök igen.",
                    502
                );
            }
        }

        unset($analysisPayload['search_profile']);
        $taxonomyReplacements = 0;
        $analysisPayload = ReportIngestionService::normalizeLegacyTaxonomy($analysisPayload, $taxonomyReplacements);

        $cleanAnalysis = [];
        foreach (self::CANONICAL_SECTIONS as $secKey) {
            if (isset($analysisPayload[$secKey]) && is_array($analysisPayload[$secKey])) {
                $cleanAnalysis[$secKey] = $analysisPayload[$secKey];
            }
        }
        $cleanAnalysis['_meta'] = [
            'status'          => 'ANALYZED',
            'prior_report_id' => $priorReportId,
            'analyzed_via'    => 'MINDSTUDIO',
            'model_name'      => (string) ($msResp['model_name'] ?? ''),
            'analyzed_at'     => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        $parsedBands = ReportIngestionService::parseValuationBandsFromSection6(
            $cleanAnalysis['6_teoretiska_varderingsscenarier'],
            $instrumentCurrency
        );
        $latestPrice = $this->getLatestClosePrice($globalAssetId);
        $overallSignal = ReportIngestionService::deriveOverallSignal($latestPrice, $parsedBands['neg_max'], $parsedBands['neutral_max']);

        $encodedJson = json_encode($cleanAnalysis, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encodedJson === false) {
            throw new RuntimeException('Kunde inte serialisera AI-analysens JSON.');
        }

        $now = date('Y-m-d H:i:s');
        $searchProfileUpdated = false;
        $sanitizedProfile = $assetType === 'STOCK' ? self::sanitizeSearchProfile($rawSearchProfile) : null;

        $db->beginTransaction();
        try {
            $db->prepare(
                'UPDATE reports
                 SET ai_analysis_json = :json, valuation_currency = :ccy,
                     neg_min = :nmin, neg_max = :nmax, neutral_min = :neumin, neutral_max = :neumax,
                     pos_min = :pmin, pos_max = :pmax, uploaded_by_user_id = :uid, updated_at = :uat
                 WHERE id = :rid AND family_id = :fid'
            )->execute([
                ':json'   => $encodedJson,
                ':ccy'    => $parsedBands['currency'],
                ':nmin'   => $parsedBands['neg_min'],
                ':nmax'   => $parsedBands['neg_max'],
                ':neumin' => $parsedBands['neutral_min'],
                ':neumax' => $parsedBands['neutral_max'],
                ':pmin'   => $parsedBands['pos_min'],
                ':pmax'   => $parsedBands['pos_max'],
                ':uid'    => $ctx->userId > 0 ? $ctx->userId : null,
                ':uat'    => $now,
                ':rid'    => $resolvedReportId,
                ':fid'    => $familyId,
            ]);

            if ($sanitizedProfile !== null) {
                $spJson = json_encode($sanitizedProfile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($spJson !== false) {
                    $db->prepare(
                        'UPDATE family_assets
                         SET search_profile_json = :sp, search_profile_updated_at = :uat
                         WHERE id = :aid AND family_id = :fid AND asset_type = :atype'
                    )->execute([
                        ':sp'    => $spJson,
                        ':uat'   => $now,
                        ':aid'   => $resolvedAssetId,
                        ':fid'   => $familyId,
                        ':atype' => 'STOCK',
                    ]);
                    $searchProfileUpdated = true;
                }
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        $generatedPdfPath = null;
        try {
            $absPdf = (new ReportPdfGenerator($db))->generateForReport($familyId, $resolvedReportId, true);
            $generatedPdfPath = "reports/pdf_analyses/{$familyId}/" . basename($absPdf);
        } catch (\Throwable) {
            $generatedPdfPath = null;
        }

        $usage = is_array($msResp['usage'] ?? null) ? $msResp['usage'] : [];
        return [
            'report_id'                   => $resolvedReportId,
            'prior_report_id'             => $priorReportId,
            'family_asset_id'             => $resolvedAssetId,
            'asset_name'                  => $assetName,
            'asset_ticker'                => $assetTicker,
            'year'                        => $reportYear,
            'quarter'                     => $reportQuarter,
            'valuation_currency'          => $parsedBands['currency'],
            'generated_analysis_pdf_path' => $generatedPdfPath,
            'bands'                       => [
                'neg_min'     => $parsedBands['neg_min'],
                'neg_max'     => $parsedBands['neg_max'],
                'neutral_min' => $parsedBands['neutral_min'],
                'neutral_max' => $parsedBands['neutral_max'],
                'pos_min'     => $parsedBands['pos_min'],
                'pos_max'     => $parsedBands['pos_max'],
            ],
            'overall_signal'         => $overallSignal,
            'taxonomy_replacements'  => $taxonomyReplacements,
            'search_profile_updated' => $searchProfileUpdated,
            'cost_usd'               => (string) ($usage['cost_usd'] ?? $msResp['cost_usd'] ?? '0.000000'),
            'cost_sek'               => (string) ($usage['cost_sek'] ?? '0.00'),
            'tokens_in'              => (int) ($msResp['tokens_in'] ?? 0),
            'tokens_out'             => (int) ($msResp['tokens_out'] ?? 0),
            'model_name'             => (string) ($msResp['model_name'] ?? ''),
            'report'                 => [
                'id'                 => $resolvedReportId,
                'prior_report_id'    => $priorReportId,
                'is_analyzed'        => true,
                'year'               => $reportYear,
                'quarter'            => $reportQuarter,
                'valuation_currency' => $parsedBands['currency'],
                'neg_min'            => $parsedBands['neg_min'],
                'neg_max'            => $parsedBands['neg_max'],
                'neutral_min'        => $parsedBands['neutral_min'],
                'neutral_max'        => $parsedBands['neutral_max'],
                'pos_min'            => $parsedBands['pos_min'],
                'pos_max'            => $parsedBands['pos_max'],
                'overall_signal'     => $overallSignal,
                'ai_analysis_json'   => $cleanAnalysis,
            ],
            'message' => sprintf('Analys klar för %s (%s %d)!', $assetName, $reportQuarter, $reportYear),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildDebugPayload(
        TenantContext $ctx,
        ?int $reportId,
        ?int $assetId = null,
        ?int $year = null,
        ?string $quarter = null
    ): array {
        $familyId = $ctx->requireFamilyId();
        $record = $this->resolveReportAndAsset($familyId, $reportId, $assetId, $year, $quarter);
        $assembled = $this->assembleLaunchVariables($familyId, $record);
        $debugVars = $assembled['variables'];
        $reportText = (string) ($debugVars['report_text'] ?? '');

        return [
            'mode'               => 'report_payload_preview',
            'note'               => 'MindStudio-payload för publik bolagsrapport (0 AI-tokens — inget API-anrop gjordes; siffertabeller och datum bevaras intakta).',
            'report_id'          => (int) $record['report_id'],
            'prior_report_id'    => $assembled['prior_report_id'],
            'family_asset_id'    => (int) $record['family_asset_id'],
            'asset_name'         => (string) $record['asset_name'],
            'asset_ticker'       => (string) ($record['asset_ticker'] ?? ''),
            'year'               => (int) $record['report_year'],
            'quarter'            => strtoupper((string) $record['report_quarter']),
            'already_analyzed'   => ReportIngestionService::isReportRowAnalyzed(['ai_analysis_json' => $record['ai_analysis_json'] ?? null]),
            'appId'              => MindStudioClient::resolveAppId('report'),
            'workflow'           => MindStudioClient::resolveWorkflowName('quarterly_report', 'Main.flow'),
            'includeBillingCost' => true,
            'report_text_length' => function_exists('mb_strlen') ? mb_strlen($reportText, 'UTF-8') : strlen($reportText),
            'variables'          => $debugVars,
        ];
    }

    /**
     * @return array{year: ?int, quarter: string, available_years: list<int>, count: int, reports: list<array<string, mixed>>}
     */
    public function listAnalyzedReportsForEasyRead(TenantContext $ctx, ?int $year = null, string $quarter = 'ALL'): array
    {
        $familyId = $ctx->requireFamilyId();
        $qNorm = strtoupper(trim($quarter));
        if ($qNorm !== 'ALL' && !in_array($qNorm, self::ALLOWED_QUARTERS, true)) {
            $qNorm = 'ALL';
        }

        $yearsStmt = $this->db()->prepare(
            'SELECT DISTINCT report_year FROM reports WHERE family_id = :fid AND ai_analysis_json IS NOT NULL ORDER BY report_year DESC'
        );
        $yearsStmt->execute([':fid' => $familyId]);
        $availableYears = array_map(static fn ($v): int => (int) $v, $yearsStmt->fetchAll(PDO::FETCH_COLUMN));

        $sql = 'SELECT r.id, r.family_asset_id, r.report_year, r.report_quarter,
                       r.ai_analysis_json, r.valuation_currency, r.updated_at,
                       fa.name AS asset_name, fa.ticker AS asset_ticker, fa.status AS asset_status
                FROM reports r
                INNER JOIN family_assets fa ON fa.id = r.family_asset_id AND fa.family_id = r.family_id
                WHERE r.family_id = :fid AND r.ai_analysis_json IS NOT NULL';
        $params = [':fid' => $familyId];
        if ($year !== null && $year > 2000) {
            $sql .= ' AND r.report_year = :yr';
            $params[':yr'] = $year;
        }
        if ($qNorm !== 'ALL') {
            $sql .= ' AND r.report_quarter = :q';
            $params[':q'] = $qNorm;
        }
        $sql .= " ORDER BY r.report_year DESC,
                  CASE r.report_quarter WHEN 'Q4' THEN 4 WHEN 'Q3' THEN 3 WHEN 'Q2' THEN 2 ELSE 1 END DESC,
                  fa.name ASC, r.id DESC";

        $stmt = $this->db()->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            if (!ReportIngestionService::isReportRowAnalyzed($row)) {
                continue;
            }
            $decoded = json_decode((string) $row['ai_analysis_json'], true);
            $easyReadAt = is_array($decoded) && isset($decoded['_meta']['easyread_rewritten_at'])
                ? (string) $decoded['_meta']['easyread_rewritten_at']
                : null;
            $items[] = [
                'report_id'             => (int) $row['id'],
                'family_asset_id'       => (int) $row['family_asset_id'],
                'asset_name'            => (string) $row['asset_name'],
                'asset_ticker'          => (string) ($row['asset_ticker'] ?? ''),
                'asset_status'          => (string) ($row['asset_status'] ?? 'ACTIVE'),
                'year'                  => (int) $row['report_year'],
                'quarter'               => strtoupper((string) $row['report_quarter']),
                'valuation_currency'    => (string) ($row['valuation_currency'] ?? 'SEK'),
                'updated_at'            => (string) ($row['updated_at'] ?? ''),
                'already_easyread'      => ($easyReadAt !== null && $easyReadAt !== ''),
                'easyread_rewritten_at' => $easyReadAt,
            ];
        }

        return [
            'year'            => $year,
            'quarter'         => $qNorm,
            'available_years' => array_values(array_unique($availableYears)),
            'count'           => count($items),
            'reports'         => $items,
        ];
    }

    /**
     * Skriver om en befintlig 6-sektions analys till lättläst svenska:
     *  1. Skapar atomär JSON-backup i storage/reports/backups/<family_id>/ FÖRE AI-anrop.
     *  2. Validerar att alla 6 sektioner finns och att neg_min..pos_max är exakt oförändrade (DecimalMath).
     *  3. Uppdaterar DB och regenererar PDF endast om valideringen godkänns.
     *
     * @return array<string, mixed>
     */
    public function rewriteReportEasyRead(TenantContext $ctx, int $reportId): array
    {
        $familyId = $ctx->requireFamilyId();
        if (!$ctx->isFamilyAdmin()) {
            throw new ReportIngestionException('FORBIDDEN', 'Endast familjeadministratörer (FAMILY_ADMIN) får skriva om rapporter.', 403);
        }
        if ($reportId <= 0) {
            throw new ReportIngestionException('INVALID_REPORT_ID', 'Ange ett giltigt report_id.', 422);
        }

        $stmt = $this->db()->prepare(
            'SELECT r.id, r.family_id, r.family_asset_id, r.report_year, r.report_quarter,
                    r.ai_analysis_json, r.valuation_currency,
                    r.neg_min, r.neg_max, r.neutral_min, r.neutral_max, r.pos_min, r.pos_max,
                    fa.name AS asset_name, fa.ticker AS asset_ticker, fa.currency
             FROM reports r
             INNER JOIN family_assets fa ON fa.id = r.family_asset_id AND fa.family_id = r.family_id
             WHERE r.id = :rid AND r.family_id = :fid
             LIMIT 1'
        );
        $stmt->execute([':rid' => $reportId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ReportIngestionException('REPORT_NOT_FOUND', 'Kvartalsrapporten hittades inte i din familj.', 404);
        }

        $rawJson = is_string($row['ai_analysis_json']) ? trim($row['ai_analysis_json']) : '';
        if ($rawJson === '' || !ReportIngestionService::isReportRowAnalyzed(['ai_analysis_json' => $rawJson])) {
            throw new ReportIngestionException('REPORT_NOT_ANALYZED', 'Rapporten saknar färdig 6-sektions analys att skriva om.', 422);
        }

        $existingDecoded = json_decode($rawJson, true);
        if (!is_array($existingDecoded)) {
            $existingDecoded = json_decode(ReportIngestionService::sanitizeRawJsonString($rawJson), true);
        }
        if (!is_array($existingDecoded)) {
            throw new ReportIngestionException('INVALID_EXISTING_JSON', 'Befintlig analys-JSON kunde inte tolkas.', 500);
        }

        $assetName = (string) $row['asset_name'];
        $assetTicker = (string) ($row['asset_ticker'] ?? 'BOLAG');
        $reportYear = (int) $row['report_year'];
        $reportQuarter = strtoupper(trim((string) $row['report_quarter']));
        $dbCurrency = strtoupper(trim((string) ($row['valuation_currency'] ?: ($row['currency'] ?: 'SEK'))));

        // 1. Obligatorisk atomär JSON-backup i storage/reports/backups/<family_id>/
        $backupDir = \MinEkonomi\Core\Config::storagePath("reports/backups/{$familyId}");
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0750, true) && !is_dir($backupDir)) {
            throw new ReportIngestionException('BACKUP_FAILED', 'Kunde inte skapa backup-katalogen. Avbrutet före AI-anrop.', 500);
        }
        $safeTicker = trim((string) (preg_replace('/[^A-Za-z0-9_-]+/', '_', strtr($assetTicker, ['Å' => 'A', 'Ä' => 'A', 'Ö' => 'O', 'å' => 'a', 'ä' => 'a', 'ö' => 'o'])) ?? 'BOLAG'), '_') ?: 'BOLAG';
        $backupFilename = sprintf('report_%d_%s_%04d_%s_%s.json', $reportId, $safeTicker, $reportYear, $reportQuarter, date('Ymd_His'));
        $backupAbsPath = $backupDir . DIRECTORY_SEPARATOR . $backupFilename;
        $backupPayload = json_encode([
            'backup_created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'family_id'         => $familyId,
            'report_id'         => $reportId,
            'family_asset_id'   => (int) $row['family_asset_id'],
            'asset_name'        => $assetName,
            'report_year'       => $reportYear,
            'report_quarter'    => $reportQuarter,
            'valuation_bands'   => [
                'currency'    => $dbCurrency,
                'neg_min'     => (string) $row['neg_min'],
                'neg_max'     => (string) $row['neg_max'],
                'neutral_min' => (string) $row['neutral_min'],
                'neutral_max' => (string) $row['neutral_max'],
                'pos_min'     => (string) $row['pos_min'],
                'pos_max'     => (string) $row['pos_max'],
            ],
            'ai_analysis_json' => $existingDecoded,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $tmpBackup = $backupAbsPath . '.tmp.' . bin2hex(random_bytes(4));
        if (!is_string($backupPayload) || @file_put_contents($tmpBackup, $backupPayload, LOCK_EX) === false) {
            @unlink($tmpBackup);
            throw new ReportIngestionException('BACKUP_FAILED', 'Kunde inte skriva säkerhetskopia före AI-anrop.', 500);
        }
        if (!@rename($tmpBackup, $backupAbsPath)) {
            @copy($tmpBackup, $backupAbsPath);
            @unlink($tmpBackup);
        }

        // 2. Exkludera _meta och search_profile och anropa MindStudio utan siffermaskering
        $inputForAi = $existingDecoded;
        unset($inputForAi['_meta'], $inputForAi['search_profile']);
        $existingJsonStr = json_encode($inputForAi, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($existingJsonStr === false) {
            throw new RuntimeException('Kunde inte serialisera rapport-JSON inför omskrivning.');
        }

        $workflow = MindStudioClient::resolveWorkflowName('report_rewrite', 'rewrite_reports.flow');
        $msResp = $this->mindStudio->runWorkflow(
            $familyId,
            $ctx->userId > 0 ? $ctx->userId : null,
            'report',
            $workflow,
            'REPORT_REWRITE',
            ['existing_analysis_json' => $existingJsonStr],
            true,
            false
        );

        $db = $this->ensureFreshConnectionAfterAi();

        $extracted = $this->decodeMindStudioAnalysisPayload($msResp['result']);
        $rewritten = $extracted['analysis'];

        foreach (self::CANONICAL_SECTIONS as $secKey) {
            if (!isset($rewritten[$secKey]) || !is_array($rewritten[$secKey]) || $rewritten[$secKey] === []) {
                throw new ReportIngestionException(
                    'AI_MISSING_SECTION',
                    "Omskrivet svar saknade eller tömde sektionen \"{$secKey}\". Originalet är bevarat.",
                    502
                );
            }
        }

        unset($rewritten['search_profile']);
        $taxonomyReplacements = 0;
        $rewritten = ReportIngestionService::normalizeLegacyTaxonomy($rewritten, $taxonomyReplacements);

        // 3. Verifiera exakt oförändrade värderingsband via DecimalMath
        $parsedBands = ReportIngestionService::parseValuationBandsFromSection6($rewritten['6_teoretiska_varderingsscenarier'], $dbCurrency);
        $bandPairs = [
            'neg_min'     => [$parsedBands['neg_min'], DecimalMath::normalize((string) $row['neg_min'], 4)],
            'neg_max'     => [$parsedBands['neg_max'], DecimalMath::normalize((string) $row['neg_max'], 4)],
            'neutral_min' => [$parsedBands['neutral_min'], DecimalMath::normalize((string) $row['neutral_min'], 4)],
            'neutral_max' => [$parsedBands['neutral_max'], DecimalMath::normalize((string) $row['neutral_max'], 4)],
            'pos_min'     => [$parsedBands['pos_min'], DecimalMath::normalize((string) $row['pos_min'], 4)],
            'pos_max'     => [$parsedBands['pos_max'], DecimalMath::normalize((string) $row['pos_max'], 4)],
        ];
        $changed = [];
        foreach ($bandPairs as $col => [$newVal, $oldVal]) {
            if (DecimalMath::compare($newVal, $oldVal, 4) !== 0) {
                $changed[] = "{$col}: {$oldVal} → {$newVal}";
            }
        }
        if ($changed !== []) {
            throw new ReportIngestionException(
                'VALUATION_BANDS_CHANGED',
                'Omskrivningen avvisades eftersom värderingsintervallen ändrades (' . implode(', ', $changed) . '). Originalet är bevarat.',
                422
            );
        }

        $cleanAnalysis = [];
        foreach (self::CANONICAL_SECTIONS as $secKey) {
            $cleanAnalysis[$secKey] = $rewritten[$secKey];
        }
        $existingMeta = is_array($existingDecoded['_meta'] ?? null) ? $existingDecoded['_meta'] : [];
        $cleanAnalysis['_meta'] = array_merge($existingMeta, [
            'status'                => 'ANALYZED',
            'easyread_rewritten_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'easyread_workflow'     => $workflow,
            'easyread_model_name'   => (string) ($msResp['model_name'] ?? ''),
            'easyread_backup_file'  => $backupFilename,
        ]);

        $encodedUpdated = json_encode($cleanAnalysis, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encodedUpdated === false) {
            throw new RuntimeException('Kunde inte serialisera omskriven analys-JSON.');
        }

        $db->prepare(
            'UPDATE reports SET ai_analysis_json = :json, updated_at = :uat WHERE id = :rid AND family_id = :fid'
        )->execute([
            ':json' => $encodedUpdated,
            ':uat'  => date('Y-m-d H:i:s'),
            ':rid'  => $reportId,
            ':fid'  => $familyId,
        ]);

        $pdfRegenerated = false;
        $generatedPdfPath = null;
        try {
            $absPdf = (new ReportPdfGenerator($db))->generateForReport($familyId, $reportId, true);
            $generatedPdfPath = "reports/pdf_analyses/{$familyId}/" . basename($absPdf);
            $pdfRegenerated = true;
        } catch (\Throwable) {
            $pdfRegenerated = false;
        }

        $usage = is_array($msResp['usage'] ?? null) ? $msResp['usage'] : [];
        return [
            'report_id'                   => $reportId,
            'family_asset_id'             => (int) $row['family_asset_id'],
            'asset_name'                  => $assetName,
            'year'                        => $reportYear,
            'quarter'                     => $reportQuarter,
            'backup_file'                 => $backupFilename,
            'pdf_regenerated'             => $pdfRegenerated,
            'generated_analysis_pdf_path' => $generatedPdfPath,
            'taxonomy_replacements'       => $taxonomyReplacements,
            'cost_sek'                    => (string) ($usage['cost_sek'] ?? '0.00'),
            'cost_usd'                    => (string) ($usage['cost_usd'] ?? $msResp['cost_usd'] ?? '0.000000'),
            'message'                     => "{$assetName} {$reportQuarter} {$reportYear} omskriven till lättläst svenska.",
        ];
    }

    /**
     * @return array{analysis: array<string, mixed>, search_profile: ?array<string, mixed>}
     */
    public function decodeMindStudioAnalysisPayload(mixed $rawResult): array
    {
        $searchProfile = null;
        $candidate = $rawResult;
        $wrapperKeys = ['output', 'analysis_json', 'analysis', 'result', 'data', 'text', 'response'];

        for ($depth = 0; $depth < 4; $depth++) {
            if (is_string($candidate)) {
                $parsed = $this->parseJsonTolerant($candidate);
                if (!is_array($parsed)) {
                    throw new ReportIngestionException('AI_INVALID_JSON', 'Kunde inte tolka 6-sektions JSON från MindStudios svar.', 502);
                }
                $candidate = $parsed;
            }
            if (!is_array($candidate)) {
                throw new ReportIngestionException('AI_INVALID_JSON', 'MindStudio returnerade ett oväntat format.', 502);
            }
            foreach ($candidate as $ck => $cv) {
                if (is_string($ck) && strtolower($ck) === 'search_profile' && is_array($cv)) {
                    $searchProfile = $cv;
                }
            }
            if (isset($candidate['1_sektor_och_bolagstyp']) && is_array($candidate['1_sektor_och_bolagstyp'])) {
                break;
            }
            $lowerMap = [];
            foreach ($candidate as $ck => $cv) {
                if (is_string($ck)) {
                    $lowerMap[strtolower($ck)] = $cv;
                }
            }
            $unwrapped = false;
            foreach ($wrapperKeys as $wk) {
                if (array_key_exists($wk, $lowerMap)) {
                    $candidate = $lowerMap[$wk];
                    $unwrapped = true;
                    break;
                }
            }
            if ($unwrapped) {
                continue;
            }
            if (count($candidate) === 1) {
                $candidate = reset($candidate);
                continue;
            }
            break;
        }

        if (is_string($candidate)) {
            $candidate = $this->parseJsonTolerant($candidate);
        }
        if (!is_array($candidate)) {
            throw new ReportIngestionException('AI_INVALID_JSON', 'Kunde inte tolka 6-sektions JSON från MindStudios svar.', 502);
        }
        if ($searchProfile === null && isset($candidate['search_profile']) && is_array($candidate['search_profile'])) {
            $searchProfile = $candidate['search_profile'];
        }

        return ['analysis' => $candidate, 'search_profile' => $searchProfile];
    }

    /**
     * @param ?array<string, mixed> $rawProfile
     * @return ?array<string, list<string>>
     */
    public static function sanitizeSearchProfile(?array $rawProfile): ?array
    {
        if (!is_array($rawProfile) || $rawProfile === []) {
            return null;
        }
        $clean = [];
        $hasData = false;
        foreach (self::SEARCH_PROFILE_KEYS as $key) {
            $val = $rawProfile[$key] ?? [];
            $items = [];
            if (is_array($val)) {
                foreach ($val as $item) {
                    if (is_scalar($item) && trim((string) $item) !== '') {
                        $items[] = trim((string) $item);
                    }
                }
            } elseif (is_string($val) && trim($val) !== '') {
                $items[] = trim($val);
            }
            $unique = array_values(array_unique($items));
            $clean[$key] = $unique;
            if ($unique !== []) {
                $hasData = true;
            }
        }
        return $hasData ? $clean : null;
    }

    /**
     * @return ?array<string, mixed>
     */
    private function parseJsonTolerant(string $raw): ?array
    {
        $sanitized = ReportIngestionService::sanitizeRawJsonString($raw);
        if ($sanitized === '') {
            return null;
        }
        $decoded = json_decode($sanitized, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $first = strpos($sanitized, '{');
        $last = strrpos($sanitized, '}');
        if ($first !== false && $last !== false && $last > $first) {
            $slice = substr($sanitized, $first, $last - $first + 1);
            $d = json_decode($slice, true);
            if (is_array($d)) {
                return $d;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $record
     * @return array{prior_report_id: ?int, variables: array<string, string>}
     */
    private function assembleLaunchVariables(int $familyId, array $record): array
    {
        $reportId = (int) $record['report_id'];
        $assetId = (int) $record['family_asset_id'];
        $year = (int) $record['report_year'];
        $quarter = strtoupper((string) $record['report_quarter']);
        $sectorId = $record['sector_id'] !== null ? (int) $record['sector_id'] : null;

        $prior = $this->loadPreviousAnalyzedReport($familyId, $assetId, $year, $quarter);
        return [
            'prior_report_id' => $prior['id'],
            'variables'       => [
                'company_name'           => (string) $record['asset_name'],
                'ticker'                 => (string) ($record['asset_ticker'] ?? ''),
                'asset_type'             => strtoupper((string) $record['asset_type']),
                'quarter_label'          => "{$quarter} {$year}",
                'instrument_currency'    => strtoupper((string) ($record['currency'] ?: 'SEK')),
                'target_kpis_json'       => $this->loadTargetKpisJson($familyId, $sectorId),
                'previous_analysis_json' => $prior['json_string'],
                'report_text'            => $this->loadConcatenatedReportText($familyId, $reportId),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveReportAndAsset(int $familyId, ?int $reportId, ?int $assetId, ?int $year, ?string $quarter): array
    {
        if ($reportId !== null && $reportId > 0) {
            $stmt = $this->db()->prepare(
                'SELECT r.id AS report_id, r.family_asset_id, r.report_year, r.report_quarter,
                        r.ai_analysis_json, r.pos_max,
                        fa.global_asset_id, fa.name AS asset_name, fa.ticker AS asset_ticker,
                        fa.asset_type, fa.currency, fa.sector_id, fa.status
                 FROM reports r
                 INNER JOIN family_assets fa ON fa.id = r.family_asset_id AND fa.family_id = r.family_id
                 WHERE r.id = :rid AND r.family_id = :fid
                 LIMIT 1'
            );
            $stmt->execute([':rid' => $reportId, ':fid' => $familyId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new ReportIngestionException('REPORT_NOT_FOUND', 'Rapporten hittades inte i din familj.', 404);
            }
            return $row;
        }

        if ($assetId === null || $assetId <= 0 || $year === null || $quarter === null) {
            throw new ReportIngestionException('MISSING_PARAMETERS', 'Ange antingen report_id eller kombinationen asset_id, year och quarter.', 422);
        }

        $qNorm = strtoupper(trim($quarter));
        if (!in_array($qNorm, self::ALLOWED_QUARTERS, true)) {
            throw new ReportIngestionException('INVALID_QUARTER', 'Ogiltigt kvartal. Använd Q1, Q2, Q3 eller Q4.', 422);
        }

        $rootAssetId = $this->resolveRootAssetId($familyId, $assetId);
        $stmt = $this->db()->prepare(
            'SELECT r.id AS report_id, r.family_asset_id, r.report_year, r.report_quarter,
                    r.ai_analysis_json, r.pos_max,
                    fa.global_asset_id, fa.name AS asset_name, fa.ticker AS asset_ticker,
                    fa.asset_type, fa.currency, fa.sector_id, fa.status
             FROM reports r
             INNER JOIN family_assets fa ON fa.id = r.family_asset_id AND fa.family_id = r.family_id
             WHERE r.family_id = :fid AND r.family_asset_id = :aid AND r.report_year = :yr AND r.report_quarter = :q
             LIMIT 1'
        );
        $stmt->execute([':fid' => $familyId, ':aid' => $rootAssetId, ':yr' => $year, ':q' => $qNorm]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ReportIngestionException('REPORT_NOT_FOUND', "Ingen uppladdad rapport hittades för {$qNorm} {$year}.", 404);
        }
        return $row;
    }

    private function resolveRootAssetId(int $familyId, int $assetId): int
    {
        $stmt = $this->db()->prepare('SELECT id, parent_asset_id FROM family_assets WHERE id = :aid AND family_id = :fid LIMIT 1');
        $curr = $assetId;
        $visited = [];
        while ($curr > 0 && !isset($visited[$curr])) {
            $visited[$curr] = true;
            $stmt->execute([':aid' => $curr, ':fid' => $familyId]);
            $r = $stmt->fetch();
            if (!$r) {
                throw new ReportIngestionException('ASSET_NOT_FOUND', 'Vald tillgång hittades inte i din familj.', 404);
            }
            if ($r['parent_asset_id'] === null) {
                return (int) $r['id'];
            }
            $curr = (int) $r['parent_asset_id'];
        }
        return $assetId;
    }

    private function loadTargetKpisJson(int $familyId, ?int $sectorId): string
    {
        if ($sectorId !== null && $sectorId > 0) {
            $stmt = $this->db()->prepare(
                'SELECT name, unit, extraction_hint
                 FROM kpi_definitions
                 WHERE (family_id IS NULL OR family_id = :fid)
                   AND (sector_id IS NULL OR sector_id = :sid)
                 ORDER BY sort_order ASC, id ASC'
            );
            $stmt->execute([':fid' => $familyId, ':sid' => $sectorId]);
        } else {
            $stmt = $this->db()->prepare(
                'SELECT name, unit, extraction_hint
                 FROM kpi_definitions
                 WHERE (family_id IS NULL OR family_id = :fid)
                   AND sector_id IS NULL
                 ORDER BY sort_order ASC, id ASC'
            );
            $stmt->execute([':fid' => $familyId]);
        }
        $kpis = [];
        foreach ($stmt->fetchAll() as $r) {
            $kpis[] = [
                'kpi_name'        => (string) $r['name'],
                'unit'            => (string) ($r['unit'] ?? ''),
                'extraction_hint' => (string) ($r['extraction_hint'] ?? ''),
            ];
        }
        $encoded = json_encode($kpis, JSON_UNESCAPED_UNICODE);
        return $encoded !== false ? $encoded : '[]';
    }

    /**
     * @return array{id: ?int, json_string: string}
     */
    private function loadPreviousAnalyzedReport(int $familyId, int $assetId, int $year, string $quarter): array
    {
        $qNum = (int) substr($quarter, 1);
        $stmt = $this->db()->prepare(
            "SELECT id, report_year, report_quarter, ai_analysis_json
             FROM reports
             WHERE family_id = :fid AND family_asset_id = :aid AND report_year <= :yr AND ai_analysis_json IS NOT NULL
             ORDER BY report_year DESC,
                      CASE report_quarter WHEN 'Q4' THEN 4 WHEN 'Q3' THEN 3 WHEN 'Q2' THEN 2 ELSE 1 END DESC,
                      id DESC"
        );
        $stmt->execute([':fid' => $familyId, ':aid' => $assetId, ':yr' => $year]);

        foreach ($stmt->fetchAll() as $row) {
            $ry = (int) $row['report_year'];
            $rq = (int) substr((string) $row['report_quarter'], 1);
            if (!($ry < $year || ($ry === $year && $rq < $qNum))) {
                continue;
            }
            if (!ReportIngestionService::isReportRowAnalyzed($row)) {
                continue;
            }
            $decoded = json_decode((string) $row['ai_analysis_json'], true);
            if (!is_array($decoded)) {
                continue;
            }
            unset($decoded['_meta'], $decoded['search_profile']);
            $enc = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($enc !== false) {
                return ['id' => (int) $row['id'], 'json_string' => $enc];
            }
        }
        return ['id' => null, 'json_string' => 'Ingen tidigare analys tillgänglig'];
    }

    private function loadConcatenatedReportText(int $familyId, int $reportId): string
    {
        $stmt = $this->db()->prepare(
            'SELECT original_file_name, extracted_markdown_text
             FROM report_files
             WHERE family_id = :fid AND report_id = :rid
             ORDER BY id ASC'
        );
        $stmt->execute([':fid' => $familyId, ':rid' => $reportId]);
        $chunks = [];
        foreach ($stmt->fetchAll() as $f) {
            $name = trim((string) ($f['original_file_name'] ?? 'rapport'));
            $text = trim((string) ($f['extracted_markdown_text'] ?? ''));
            if ($text !== '') {
                $chunks[] = "=== FIL: {$name} ===\n\n{$text}";
            }
        }
        if ($chunks === []) {
            throw new ReportIngestionException(
                'NO_REPORT_TEXT',
                'Ingen extraherad text finns för denna rapport. Ladda upp minst en fil med läsbar text först.',
                422
            );
        }
        return implode("\n\n", $chunks);
    }

    private function getLatestClosePrice(?int $globalAssetId): ?string
    {
        if ($globalAssetId === null || $globalAssetId <= 0) {
            return null;
        }
        $stmt = $this->db()->prepare('SELECT close_price FROM daily_prices WHERE global_asset_id = :gid ORDER BY price_date DESC LIMIT 1');
        $stmt->execute([':gid' => $globalAssetId]);
        $val = $stmt->fetchColumn();
        if ($val === false || $val === null) {
            return null;
        }
        try {
            $norm = DecimalMath::normalize((string) $val, 6);
            return DecimalMath::compare($norm, '0', 6) > 0 ? $norm : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
