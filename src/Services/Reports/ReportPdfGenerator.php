<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Reports;

use MinEkonomi\Core\Config;
use MinEkonomi\Core\DecimalMath;
use PDO;
use RuntimeException;

/**
 * Deterministisk flersidig svensk PDF-rapportgenerator (0 vendor/, 0 AI-tokens).
 * Genererar `MinEkonomi_Analys_<Ticker>_<Year>_<Quarter>.pdf` per familj i
 * `storage/reports/pdf_analyses/<family_id>/` med strikt realpath()-vakt.
 */
final class ReportPdfGenerator
{
    /** @var array<string, string> */
    private const STANDARD_KPI_LABELS = [
        'omsattning'           => 'Omsättning',
        'rorelseresultat_ebit' => 'Rörelseresultat (EBIT)',
        'ebitda'               => 'EBITDA',
        'arets_resultat'       => 'Årets / Periodens resultat',
        'fritt_kassaflode'     => 'Fritt kassaflöde',
        'capex'                => 'Capex',
    ];

    /** @var array<string, string> */
    private const PROSE_RAW_DATA_LABELS = [
        'nettoskuld'        => 'Nettoskuld & skuldsättning',
        'utestaende_aktier' => 'Utestående aktier & utspädning',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function generateForReport(int $familyId, int $reportId, bool $forceRegenerate = false): string
    {
        if ($reportId <= 0 || $familyId <= 0) {
            throw new ReportIngestionException('INVALID_REPORT_ID', 'Ogiltigt rapport-ID för PDF-export.', 422);
        }

        $row = $this->loadReportWithAsset($familyId, $reportId);
        if ($row === null) {
            throw new ReportIngestionException('REPORT_NOT_FOUND', 'Kvartalsrapporten hittades inte i din familj.', 404);
        }

        $rawJson = is_string($row['ai_analysis_json']) ? trim($row['ai_analysis_json']) : '';
        if ($rawJson === '' || !ReportIngestionService::isReportRowAnalyzed(['ai_analysis_json' => $rawJson])) {
            throw new ReportIngestionException(
                'REPORT_NOT_ANALYZED',
                'Kvartalsrapporten saknar färdig 6-sektions analys och kan inte exporteras som PDF ännu.',
                422
            );
        }

        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            $decoded = json_decode(ReportIngestionService::sanitizeRawJsonString($rawJson), true);
        }
        if (!is_array($decoded)) {
            throw new ReportIngestionException('INVALID_ANALYSIS_JSON', 'Sparad analys-JSON är ogiltig och kunde inte läsas.', 500);
        }

        $ticker = (string) ($row['asset_ticker'] ?? 'BOLAG');
        $year = (int) $row['report_year'];
        $quarter = strtoupper(trim((string) $row['report_quarter']));

        $fileName = self::buildDownloadFilename($ticker, $year, $quarter);
        $relPath = "reports/pdf_analyses/{$familyId}/{$fileName}";
        $pdfDir = $this->resolvePdfStorageDir($familyId);
        $absPath = $pdfDir . DIRECTORY_SEPARATOR . $fileName;

        if (!$forceRegenerate && is_file($absPath) && (int) @filesize($absPath) > 200) {
            if ((string) ($row['generated_analysis_pdf_path'] ?? '') !== $relPath) {
                $this->persistPdfPath($familyId, $reportId, $relPath);
            }
            return $absPath;
        }

        $latestPrice = $this->getLatestClosePrice($row['global_asset_id'] !== null ? (int) $row['global_asset_id'] : null);
        $overallSignal = ReportIngestionService::deriveOverallSignal(
            $latestPrice,
            DecimalMath::normalize((string) ($row['neg_max'] ?? '0'), 4),
            DecimalMath::normalize((string) ($row['neutral_max'] ?? '0'), 4)
        );

        $pdfBytes = self::renderPdfBytes([
            'report_id'          => $reportId,
            'family_name'        => (string) ($row['family_name'] ?? ''),
            'asset_name'         => (string) ($row['asset_name'] ?? ''),
            'asset_ticker'       => $ticker,
            'asset_isin'         => (string) ($row['asset_isin'] ?? ''),
            'sector_name'        => (string) ($row['sector_name'] ?? ''),
            'report_year'        => $year,
            'report_quarter'     => $quarter,
            'valuation_currency' => strtoupper(trim((string) ($row['valuation_currency'] ?: ($row['currency'] ?: 'SEK')))),
            'neg_min'            => (string) ($row['neg_min'] ?? '0'),
            'neg_max'            => (string) ($row['neg_max'] ?? '0'),
            'neutral_min'        => (string) ($row['neutral_min'] ?? '0'),
            'neutral_max'        => (string) ($row['neutral_max'] ?? '0'),
            'pos_min'            => (string) ($row['pos_min'] ?? '0'),
            'pos_max'            => (string) ($row['pos_max'] ?? '0'),
            'overall_signal'     => $overallSignal,
            'updated_at'         => (string) ($row['updated_at'] ?? $row['created_at'] ?? date('Y-m-d')),
        ], $decoded);

        if (!is_dir($pdfDir) && !@mkdir($pdfDir, 0750, true) && !is_dir($pdfDir)) {
            throw new RuntimeException('Kunde inte skapa lagringskatalog för PDF-rapporter.');
        }

        $tmpPath = $absPath . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmpPath, $pdfBytes, LOCK_EX) === false) {
            @unlink($tmpPath);
            throw new RuntimeException('Kunde inte skriva genererad PDF-fil till lagring.');
        }
        if (!@rename($tmpPath, $absPath)) {
            @copy($tmpPath, $absPath);
            @unlink($tmpPath);
        }

        $this->persistPdfPath($familyId, $reportId, $relPath);
        return $absPath;
    }

    /**
     * @return array{absPath: string, downloadFilename: string, reportId: int}
     */
    public function resolveDownloadablePdf(int $familyId, int $reportId, bool $forceRegenerate = false): array
    {
        $row = $this->loadReportWithAsset($familyId, $reportId);
        if ($row === null) {
            throw new ReportIngestionException('REPORT_NOT_FOUND', 'Kvartalsrapporten hittades inte i din familj.', 404);
        }

        $ticker = (string) ($row['asset_ticker'] ?? 'BOLAG');
        $year = (int) $row['report_year'];
        $quarter = strtoupper(trim((string) $row['report_quarter']));
        $downloadName = self::buildDownloadFilename($ticker, $year, $quarter);

        $absPath = null;
        $storedRel = trim((string) ($row['generated_analysis_pdf_path'] ?? ''));

        if (!$forceRegenerate && $storedRel !== '') {
            $candidate = $this->resolveStrictPdfPath($familyId, $storedRel);
            if ($candidate !== null && is_file($candidate) && (int) @filesize($candidate) > 200) {
                $absPath = $candidate;
            }
        }

        if ($absPath === null) {
            $generatedPath = $this->generateForReport($familyId, $reportId, $forceRegenerate);
            $absPath = $this->resolveStrictPdfPath($familyId, basename($generatedPath));
        }

        if ($absPath === null || !is_file($absPath)) {
            throw new ReportIngestionException('PDF_NOT_FOUND', 'Kunde inte verifiera den genererade PDF-filen på servern.', 500);
        }

        return [
            'absPath'          => $absPath,
            'downloadFilename' => $downloadName,
            'reportId'         => $reportId,
        ];
    }

    /**
     * @return array{total_count: int, regenerated_count: int, failed_count: int, errors: list<array{report_id: int, message: string}>, message: string}
     */
    public function regenerateAllForFamily(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, ai_analysis_json
             FROM reports
             WHERE family_id = :fid AND ai_analysis_json IS NOT NULL AND TRIM(ai_analysis_json) <> ''
             ORDER BY report_year DESC, report_quarter DESC, id DESC"
        );
        $stmt->execute([':fid' => $familyId]);
        $rows = $stmt->fetchAll();

        $total = 0;
        $regen = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $r) {
            if (!ReportIngestionService::isReportRowAnalyzed($r)) {
                continue;
            }
            $total++;
            $rid = (int) $r['id'];
            try {
                $this->generateForReport($familyId, $rid, true);
                $regen++;
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = ['report_id' => $rid, 'message' => $e->getMessage()];
            }
        }

        $msg = $total === 0
            ? 'Inga analyserade kvartalsrapporter hittades för familjen.'
            : ($failed === 0
                ? "{$regen} av {$total} analys-PDF:er regenererade."
                : "{$regen} av {$total} analys-PDF:er regenererade ({$failed} misslyckades).");

        return [
            'total_count'       => $total,
            'regenerated_count' => $regen,
            'failed_count'      => $failed,
            'errors'            => $errors,
            'message'           => $msg,
        ];
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $rawAnalysis
     */
    public static function renderPdfBytes(array $meta, array $rawAnalysis): string
    {
        $replacements = 0;
        $analysis = ReportIngestionService::normalizeLegacyTaxonomy($rawAnalysis, $replacements);

        $s1 = is_array($analysis['1_sektor_och_bolagstyp'] ?? null) ? $analysis['1_sektor_och_bolagstyp'] : [];
        $s2 = is_array($analysis['2_radata_och_finansiella_nyckeltal'] ?? null) ? $analysis['2_radata_och_finansiella_nyckeltal'] : [];
        $s3 = is_array($analysis['3_sekventiell_analys'] ?? null) ? $analysis['3_sekventiell_analys'] : [];
        $s4 = is_array($analysis['4_risker_och_mojligheter'] ?? null) ? $analysis['4_risker_och_mojligheter'] : [];
        $s5 = is_array($analysis['5_fundamentalt_varderingsresonemang'] ?? null) ? $analysis['5_fundamentalt_varderingsresonemang'] : [];
        $s6 = is_array($analysis['6_teoretiska_varderingsscenarier'] ?? null) ? $analysis['6_teoretiska_varderingsscenarier'] : [];

        $familyName = trim((string) ($meta['family_name'] ?? ''));
        $companyName = trim((string) ($meta['asset_name'] ?: ($s1['bolag'] ?? 'Bolag')));
        $ticker = trim((string) ($meta['asset_ticker'] ?? ''));
        $isin = trim((string) ($meta['asset_isin'] ?? ''));
        $year = (int) ($meta['report_year'] ?? date('Y'));
        $quarter = strtoupper(trim((string) ($meta['report_quarter'] ?? 'Q3')));
        $quarterLabel = "{$quarter} {$year}";
        $valCurrency = strtoupper(trim((string) ($meta['valuation_currency'] ?? 'SEK')));
        $repCurrency = trim((string) ($s1['rapporteringsvaluta'] ?? $valCurrency));
        $dateLabel = substr((string) ($meta['updated_at'] ?? date('Y-m-d')), 0, 10);

        $negSpan = self::formatBandRange($meta['neg_min'] ?? null, $meta['neg_max'] ?? null, $valCurrency);
        $neuSpan = self::formatBandRange($meta['neutral_min'] ?? null, $meta['neutral_max'] ?? null, $valCurrency);
        $posSpan = self::formatBandRange($meta['pos_min'] ?? null, $meta['pos_max'] ?? null, $valCurrency);

        $footer = 'Min Ekonomi · Familjeekonomi & Investeringar' . ($familyName !== '' ? " · {$familyName}" : '');
        $pdf = new SimpleSwedishPdfWriter("Min Ekonomi Analys - {$companyName} ({$quarterLabel})");
        $pdf->setFooterLeft($footer);

        $headerMeta = [];
        if ($isin !== '') {
            $headerMeta['ISIN'] = $isin;
        }
        $headerMeta['Handelsvaluta'] = $valCurrency;
        if ($repCurrency !== '' && strtoupper($repCurrency) !== $valCurrency) {
            $headerMeta['Rapportvaluta'] = $repCurrency;
        }
        $headerMeta['Analysdatum'] = $dateLabel;

        $pdf->addCoverBanner($companyName, $ticker, $quarterLabel, $headerMeta, [
            'neg'      => $negSpan,
            'neu'      => $neuSpan,
            'pos'      => $posSpan,
            'currency' => $valCurrency,
            'signal'   => (string) ($meta['overall_signal'] ?? 'NEUTRAL'),
        ], $familyName !== '' ? $familyName : null);

        $pdf->addInfoBox(
            'Läsanvisning',
            'Denna analys är framtagen för familjens långsiktiga investeringsunderlag. Finansiella facktermer och nyckeltal förklaras i ordlistan längst ned.',
            [15, 118, 110],
            [240, 253, 250],
            [204, 251, 241],
            [15, 118, 110]
        );

        // Sektion 1
        $pdf->addSectionHeader('1', 'Sektor och bolagstyp', 56.0);
        $bransch = self::stringifyValue($s1['bransch_sektor'] ?? ($meta['sector_name'] ?? ''));
        $affarsmodell = self::stringifyValue($s1['affarsmodell'] ?? '');
        $kvartalTxt = self::stringifyValue($s1['kvartal_som_analyseras'] ?? $quarterLabel);
        if ($bransch !== '') {
            $pdf->addLabeledBlock('Bransch & sektor', $bransch);
        }
        if ($kvartalTxt !== '' && strcasecmp($kvartalTxt, $quarterLabel) !== 0) {
            $pdf->addLabeledBlock('Analyserad period', $kvartalTxt);
        }
        if ($affarsmodell !== '') {
            $pdf->addLabeledBlock('Affärsmodell', $affarsmodell);
        }
        self::renderExtraFields($pdf, $s1, ['bolag', 'kvartal_som_analyseras', 'rapporteringsvaluta', 'bransch_sektor', 'affarsmodell']);

        // Sektion 2
        [$qCurLabel, $qPrevLabel, $qYoyLabel] = self::buildQuarterColumnLabels($year, $quarter);
        $tableHeaders = ['Nyckeltal', $qCurLabel, $qPrevLabel, $qYoyLabel];
        $tableWidths = [181.28, 110.0, 110.0, 110.0];
        $tableAlign = ['left', 'right', 'right', 'right'];

        $stdRaw = is_array($s2['standard_radata'] ?? null) ? $s2['standard_radata'] : $s2;
        $stdRows = [];
        $proseBoxes = [];
        $consumedStdKeys = [];

        foreach (self::STANDARD_KPI_LABELS as $key => $label) {
            if (!array_key_exists($key, $stdRaw)) {
                continue;
            }
            $consumedStdKeys[$key] = true;
            $val = $stdRaw[$key];
            if (is_array($val)) {
                $stdRows[] = array_merge([$label], self::extractQuarterTriple($val));
            } elseif (self::stringifyValue($val) !== '') {
                $stdRows[] = [$label, self::stringifyValue($val), '-', '-'];
            }
        }

        foreach (self::PROSE_RAW_DATA_LABELS as $key => $label) {
            if (!array_key_exists($key, $stdRaw)) {
                continue;
            }
            $consumedStdKeys[$key] = true;
            $textVal = self::stringifyProseOrTriple($stdRaw[$key], $qCurLabel, $qPrevLabel, $qYoyLabel);
            if ($textVal !== '') {
                $proseBoxes[] = ['title' => $label, 'body' => $textVal];
            }
        }

        foreach ($stdRaw as $k => $v) {
            $kStr = (string) $k;
            if (isset($consumedStdKeys[$kStr]) || $kStr === 'sektorspecifika_nyckeltal' || str_starts_with($kStr, '_')) {
                continue;
            }
            if (is_array($v) && self::looksLikeQuarterTriple($v)) {
                $stdRows[] = array_merge([self::humanizeKey($kStr)], self::extractQuarterTriple($v));
            } else {
                $txt = self::stringifyValue($v);
                if ($txt !== '') {
                    $proseBoxes[] = ['title' => self::humanizeKey($kStr), 'body' => $txt];
                }
            }
        }

        $sectorKpis = $s2['sektorspecifika_nyckeltal'] ?? null;
        $secRows = (is_array($sectorKpis) && $sectorKpis !== []) ? self::normalizeSectorKpiRows($sectorKpis) : [];

        $stdSubTitle = 'Standardiserad finansiell rådata (' . ($repCurrency !== '' ? $repCurrency : $valCurrency) . ')';
        $s2Min = $stdRows !== []
            ? ($pdf->measureSubHeadingHeight($stdSubTitle) + $pdf->measureTableMinHeight($tableHeaders, $stdRows, $tableWidths))
            : ($proseBoxes !== [] ? $pdf->measureInfoBoxHeight($proseBoxes[0]['title'], $proseBoxes[0]['body']) : 60.0);

        $pdf->addSectionHeader('2', 'Rådata och finansiella nyckeltal', $s2Min);
        if ($stdRows !== []) {
            $pdf->addSubHeading($stdSubTitle, [15, 23, 42], $pdf->measureTableMinHeight($tableHeaders, $stdRows, $tableWidths));
            $pdf->addTable($tableHeaders, $stdRows, $tableWidths, $tableAlign);
        }
        foreach ($proseBoxes as $pb) {
            $pdf->addInfoBox($pb['title'], $pb['body']);
        }
        if ($secRows !== []) {
            $pdf->addSubHeading('Sektorspecifika nyckeltal', [15, 23, 42], $pdf->measureTableMinHeight($tableHeaders, $secRows, $tableWidths));
            $pdf->addTable($tableHeaders, $secRows, $tableWidths, $tableAlign);
        }
        if (is_array($s2['standard_radata'] ?? null)) {
            self::renderExtraFields($pdf, $s2, ['standard_radata', 'sektorspecifika_nyckeltal']);
        }

        // Sektion 3
        $s3Map = [
            'tillvaxttrend'           => 'Tillväxttrend',
            'marginaltrend'           => 'Marginaltrend',
            'kassaflodesanalys'       => 'Kassaflödesanalys',
            'uppfoljning_av_guidning' => 'Uppföljning av guidning',
        ];
        $pdf->addSectionHeader('3', 'Utveckling över tid och måluppfyllelse', 56.0);
        foreach ($s3Map as $k => $lbl) {
            $val = self::stringifyValue($s3[$k] ?? '');
            if ($val !== '') {
                $pdf->addLabeledBlock($lbl, $val);
            }
        }
        $avvikelser = self::stringifyValue($s3['viktiga_avvikelser'] ?? '');
        if ($avvikelser !== '') {
            $pdf->addInfoBox('Viktiga avvikelser & engångsposter', $avvikelser, [29, 78, 216], [239, 246, 255], [191, 219, 254], [29, 78, 216]);
        }
        self::renderExtraFields($pdf, $s3, array_merge(array_keys($s3Map), ['viktiga_avvikelser']));

        // Sektion 4
        $negTriggers = self::extractListOrText($s4['negativa_triggers'] ?? ($s4['risker'] ?? null));
        $posCatalysts = self::extractListOrText($s4['positiva_katalysatorer'] ?? ($s4['mojligheter'] ?? null));
        $outlook = self::stringifyValue($s4['ledningens_framtidsutsikter'] ?? ($s4['framtidsutsikter'] ?? ''));
        $pdf->addSectionHeader('4', 'Risker, möjligheter och framtidsutsikter', ($negTriggers !== [] || $posCatalysts !== []) ? 72.0 : 56.0);
        if ($negTriggers !== []) {
            $pdf->addSubHeading('Risker som kan pressa aktien', [190, 18, 60], 56.0);
            $pdf->addBulletList($negTriggers, 9.0, [190, 18, 60]);
        }
        if ($posCatalysts !== []) {
            $pdf->addSubHeading('Möjligheter som kan lyfta aktien', [4, 120, 87], 56.0);
            $pdf->addBulletList($posCatalysts, 9.0, [4, 120, 87]);
        }
        if ($outlook !== '') {
            $pdf->addLabeledBlock('Ledningens framtidsutsikter', $outlook);
        }
        self::renderExtraFields($pdf, $s4, ['negativa_triggers', 'risker', 'positiva_katalysatorer', 'mojligheter', 'ledningens_framtidsutsikter', 'framtidsutsikter']);

        // Sektion 5
        $pdf->addSectionHeader('5', 'Värderingsresonemang', 56.0);
        $s5Map = [
            'motiverad_multipel'             => 'Motiverad multipel',
            'tillvaxt_och_lonsamhetspremie'  => 'Premie eller rabatt?',
            'balansrakning_och_skuldsattning'=> 'Balansräkning och skuldsättning',
            'katalysatorer_dolda_risker'     => 'Dolda risker',
        ];
        foreach ($s5Map as $k => $lbl) {
            $val = self::stringifyValue($s5[$k] ?? '');
            if ($val !== '') {
                $pdf->addLabeledBlock($lbl, $val);
            }
        }
        self::renderExtraFields($pdf, $s5, array_keys($s5Map));

        // Sektion 6
        $scenarioCards = [
            self::buildScenarioCard('NEGATIVE', 'Negativ bedömning', $s6['negativ_bedomning'] ?? ($s6['bear_bedomning'] ?? null), $negSpan),
            self::buildScenarioCard('NEUTRAL', 'Neutral bedömning', $s6['neutral_bedomning'] ?? null, $neuSpan),
            self::buildScenarioCard('POSITIVE', 'Positiv bedömning', $s6['positiv_bedomning'] ?? ($s6['bull_bedomning'] ?? null), $posSpan),
        ];
        $pdf->addSectionHeader('6', 'Värderingsscenarier och sammanfattning', $pdf->measureValuationScenarioHeight($scenarioCards));
        $pdf->addValuationScenarioCards($scenarioCards);

        $summaryText = self::stringifyValue($s6['sammanfattande_bedomning'] ?? '');
        $avstamning = self::stringifyValue($s6['avstamning_mot_foregaende_analys'] ?? '');
        $spannDiff = self::stringifyValue($s6['varderingsspann_forandringar'] ?? '');
        if ($summaryText !== '') {
            $pdf->addLabeledBlock('Sammanfattande bedömning', $summaryText);
        }
        if ($avstamning !== '') {
            $pdf->addInfoBox('AVSTÄMNING MOT FÖREGÅENDE ANALYS', $avstamning, [15, 118, 110], [240, 253, 250], [153, 246, 228], [15, 118, 110]);
        }
        if ($spannDiff !== '') {
            $pdf->addInfoBox('VÄRDERINGSSPANN - FÖRÄNDRINGAR', $spannDiff, [29, 78, 216], [239, 246, 255], [191, 219, 254], [29, 78, 216]);
        }
        self::renderExtraFields($pdf, $s6, ['negativ_bedomning', 'bear_bedomning', 'neutral_bedomning', 'positiv_bedomning', 'bull_bedomning', 'sammanfattande_bedomning', 'avstamning_mot_foregaende_analys', 'varderingsspann_forandringar']);

        // Sektion 7: Ordlista
        $glossaryEntries = FinancialGlossaryLoader::load();
        if ($glossaryEntries !== []) {
            $gHeaders = ['Begrepp', 'Förklaring'];
            $gWidths = [155.0, 356.28];
            $gRows = [];
            foreach ($glossaryEntries as $entry) {
                $gRows[] = [$entry['term'], $entry['explanation']];
            }
            $pdf->addSectionHeader('7', 'Ordlista – Finansiella begrepp', $pdf->measureTableMinHeight($gHeaders, $gRows, $gWidths));
            $pdf->addTable($gHeaders, $gRows, $gWidths, ['left', 'left']);
        }

        return $pdf->output();
    }

    public static function buildDownloadFilename(string $ticker, int $year, string $quarter): string
    {
        $cleanTicker = strtr(trim($ticker), ['Å' => 'A', 'Ä' => 'A', 'Ö' => 'O', 'å' => 'a', 'ä' => 'a', 'ö' => 'o']);
        $cleanTicker = trim((string) (preg_replace('/[^A-Za-z0-9_-]+/', '_', $cleanTicker) ?? 'BOLAG'), '_');
        if ($cleanTicker === '') {
            $cleanTicker = 'BOLAG';
        }
        $qNorm = preg_match('/^Q[1-4]$/i', trim($quarter)) === 1 ? strtoupper(trim($quarter)) : 'Q3';
        return sprintf('MinEkonomi_Analys_%s_%04d_%s.pdf', $cleanTicker, $year, $qNorm);
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    public static function buildQuarterColumnLabels(int $year, string $quarter): array
    {
        $qNum = (int) ltrim(strtoupper(trim($quarter)), 'Q');
        if ($qNum < 1 || $qNum > 4) {
            $qNum = 3;
        }
        $prevQ = $qNum === 1 ? 4 : ($qNum - 1);
        $prevY = $qNum === 1 ? ($year - 1) : $year;
        return ["Q{$qNum} {$year}", "Q{$prevQ} {$prevY}", "Q{$qNum} " . ($year - 1)];
    }

    private function resolvePdfStorageDir(int $familyId): string
    {
        return Config::storagePath("reports/pdf_analyses/{$familyId}");
    }

    private function resolveStrictPdfPath(int $familyId, string $relativeOrFile): ?string
    {
        $pdfDir = $this->resolvePdfStorageDir($familyId);
        $realPdfDir = realpath($pdfDir);
        if ($realPdfDir === false) {
            return null;
        }
        $baseName = basename(str_replace('\\', '/', $relativeOrFile));
        if ($baseName === '' || !str_ends_with(strtolower($baseName), '.pdf')) {
            return null;
        }
        $realCandidate = realpath($realPdfDir . DIRECTORY_SEPARATOR . $baseName);
        if ($realCandidate === false) {
            return null;
        }
        $prefix = rtrim($realPdfDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($realCandidate, $prefix) ? $realCandidate : null;
    }

    /**
     * @return ?array<string, mixed>
     */
    private function loadReportWithAsset(int $familyId, int $reportId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.id, r.family_id, r.family_asset_id, r.report_year, r.report_quarter,
                    r.ai_analysis_json, r.valuation_currency,
                    r.neg_min, r.neg_max, r.neutral_min, r.neutral_max, r.pos_min, r.pos_max,
                    r.generated_analysis_pdf_path, r.created_at, r.updated_at,
                    fa.ticker AS asset_ticker, fa.name AS asset_name, fa.isin AS asset_isin,
                    fa.currency, fa.global_asset_id,
                    s.name AS sector_name,
                    f.name AS family_name
             FROM reports r
             INNER JOIN family_assets fa ON fa.id = r.family_asset_id AND fa.family_id = r.family_id
             INNER JOIN families f ON f.id = r.family_id
             LEFT JOIN sectors s ON s.id = fa.sector_id AND (s.family_id IS NULL OR s.family_id = r.family_id)
             WHERE r.id = :rid AND r.family_id = :fid
             LIMIT 1'
        );
        $stmt->execute([':rid' => $reportId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    private function persistPdfPath(int $familyId, int $reportId, string $relativePath): void
    {
        $this->pdo->prepare(
            'UPDATE reports SET generated_analysis_pdf_path = :path WHERE id = :rid AND family_id = :fid'
        )->execute([
            ':path' => $relativePath,
            ':rid'  => $reportId,
            ':fid'  => $familyId,
        ]);
    }

    private function getLatestClosePrice(?int $globalAssetId): ?string
    {
        if ($globalAssetId === null || $globalAssetId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT close_price FROM daily_prices WHERE global_asset_id = :gid ORDER BY price_date DESC LIMIT 1'
        );
        $stmt->execute([':gid' => $globalAssetId]);
        $val = $stmt->fetchColumn();
        if ($val === false || $val === null) {
            return null;
        }
        try {
            $norm = DecimalMath::normalize((string) $val, 4);
            return DecimalMath::compare($norm, '0', 4) > 0 ? $norm : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function formatBandRange(mixed $min, mixed $max, string $currency): string
    {
        try {
            $minStr = DecimalMath::normalize((string) ($min ?? '0'), 2);
            $maxStr = DecimalMath::normalize((string) ($max ?? '0'), 2);
        } catch (\Throwable) {
            return '-';
        }
        if (DecimalMath::compare($maxStr, '0', 2) <= 0) {
            return '-';
        }
        $fmt = static function (string $numStr): string {
            $f = (float) $numStr;
            $dec = (abs($f - round($f)) < 0.005) ? 0 : 2;
            return number_format($f, $dec, ',', ' ');
        };
        return $fmt($minStr) . ' - ' . $fmt($maxStr) . ' ' . $currency;
    }

    /**
     * @param array<string, mixed> $node
     * @return array{0: string, 1: string, 2: string}
     */
    private static function extractQuarterTriple(array $node): array
    {
        $lower = [];
        foreach ($node as $k => $v) {
            $lower[strtolower(trim((string) $k))] = $v;
        }
        $pick = static function (array $aliases) use ($lower): string {
            foreach ($aliases as $a) {
                if (array_key_exists($a, $lower)) {
                    $s = self::stringifyValue($lower[$a]);
                    if ($s !== '') {
                        return $s;
                    }
                }
            }
            return '-';
        };
        return [
            $pick(['t', 'current', 'aktuellt', 'nuvarande', 'q_current', '0']),
            $pick(['t_minus_1', 't-1', 'prev', 'foregaende', 'q_prev', 'qoq', '1']),
            $pick(['yoy', 't_minus_4', 't-4', 'prev_year', 'foregaende_ar', 'q_yoy', '2']),
        ];
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function looksLikeQuarterTriple(array $node): bool
    {
        $keys = array_map(static fn ($k): string => strtolower(trim((string) $k)), array_keys($node));
        foreach (['t', 't_minus_1', 't-1', 'yoy', 't_minus_4', 'current', 'prev'] as $probe) {
            if (in_array($probe, $keys, true)) {
                return true;
            }
        }
        return false;
    }

    private static function stringifyProseOrTriple(mixed $value, string $qCur, string $qPrev, string $qYoy): string
    {
        if (is_array($value) && self::looksLikeQuarterTriple($value)) {
            [$v1, $v2, $v3] = self::extractQuarterTriple($value);
            return "{$qCur}: {$v1}  |  {$qPrev}: {$v2}  |  {$qYoy}: {$v3}";
        }
        return self::stringifyValue($value);
    }

    /**
     * @param array<mixed> $sectorKpis
     * @return list<list<string>>
     */
    private static function normalizeSectorKpiRows(array $sectorKpis): array
    {
        $rows = [];
        if (array_is_list($sectorKpis)) {
            foreach ($sectorKpis as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $name = trim((string) ($item['namn'] ?? $item['nyckeltal'] ?? $item['name'] ?? $item['kpi'] ?? 'Nyckeltal'));
                $unit = trim((string) ($item['enhet'] ?? $item['unit'] ?? ''));
                if ($unit !== '' && !str_contains($name, $unit)) {
                    $name .= " ({$unit})";
                }
                [$c1, $c2, $c3] = self::extractQuarterTriple($item);
                if ($c1 === '-' && isset($item['varde'])) {
                    $c1 = self::stringifyValue($item['varde']);
                }
                $rows[] = [$name, $c1, $c2, $c3];
            }
            return $rows;
        }
        foreach ($sectorKpis as $key => $val) {
            $label = self::humanizeKey((string) $key);
            if (is_array($val)) {
                $unit = trim((string) ($val['enhet'] ?? $val['unit'] ?? ''));
                if ($unit !== '' && !str_contains($label, $unit)) {
                    $label .= " ({$unit})";
                }
                [$c1, $c2, $c3] = self::extractQuarterTriple($val);
                $rows[] = [$label, $c1, $c2, $c3];
            } else {
                $str = self::stringifyValue($val);
                if ($str !== '') {
                    $rows[] = [$label, $str, '-', '-'];
                }
            }
        }
        return $rows;
    }

    /**
     * @return array{taxonomy: 'NEGATIVE'|'NEUTRAL'|'POSITIVE', title: string, span: string, body: string}
     */
    private static function buildScenarioCard(string $taxonomy, string $title, mixed $node, string $fallbackSpan): array
    {
        $span = $fallbackSpan;
        $parts = [];
        if (is_string($node)) {
            $parts[] = trim($node);
        } elseif (is_array($node)) {
            $rawSpan = trim((string) ($node['motiverad_aktiekurs_spann'] ?? $node['kurs_spann'] ?? $node['spann'] ?? ''));
            if ($rawSpan !== '') {
                $span = $rawSpan;
            }
            foreach (['antaganden', 'motivering', 'beskrivning', 'resonemang', 'multipel', 'kommentar'] as $field) {
                $txt = self::stringifyValue($node[$field] ?? '');
                if ($txt !== '') {
                    $parts[] = $txt;
                }
            }
        }
        return [
            'taxonomy' => $taxonomy,
            'title'    => $title,
            'span'     => $span !== '' ? $span : '-',
            'body'     => $parts !== [] ? implode("\n", $parts) : 'Inga specificerade antaganden.',
        ];
    }

    /**
     * @param array<string, mixed> $section
     * @param list<string> $knownKeys
     */
    private static function renderExtraFields(SimpleSwedishPdfWriter $pdf, array $section, array $knownKeys): void
    {
        $knownSet = array_flip($knownKeys);
        foreach ($section as $k => $v) {
            $kStr = (string) $k;
            if (isset($knownSet[$kStr]) || str_starts_with($kStr, '_')) {
                continue;
            }
            $label = self::humanizeKey($kStr);
            if (is_array($v) && array_is_list($v)) {
                $items = self::extractListOrText($v);
                if ($items !== []) {
                    $pdf->addSubHeading($label);
                    $pdf->addBulletList($items);
                }
            } else {
                $txt = self::stringifyValue($v);
                if ($txt !== '') {
                    $pdf->addLabeledBlock($label, $txt);
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function extractListOrText(mixed $val): array
    {
        if (is_array($val)) {
            $out = [];
            foreach ($val as $k => $item) {
                $s = self::stringifyValue($item);
                if ($s === '') {
                    continue;
                }
                if (!is_int($k)) {
                    $s = self::humanizeKey((string) $k) . ': ' . $s;
                }
                $out[] = $s;
            }
            return $out;
        }
        $str = trim(self::stringifyValue($val));
        if ($str === '') {
            return [];
        }
        $lines = preg_split('/\r?\n+/', $str) ?: [$str];
        $clean = [];
        foreach ($lines as $l) {
            $t = ltrim(trim($l), "-*• \t");
            if ($t !== '') {
                $clean[] = $t;
            }
        }
        return $clean;
    }

    private static function stringifyValue(mixed $val): string
    {
        if ($val === null || is_bool($val)) {
            return '';
        }
        if (is_scalar($val)) {
            return trim((string) $val);
        }
        if (!is_array($val) || $val === []) {
            return '';
        }
        if (array_is_list($val)) {
            $parts = [];
            foreach ($val as $item) {
                $s = self::stringifyValue($item);
                if ($s !== '') {
                    $parts[] = $s;
                }
            }
            return implode("\n", $parts);
        }
        $parts = [];
        foreach ($val as $k => $v) {
            if (str_starts_with((string) $k, '_')) {
                continue;
            }
            $s = self::stringifyValue($v);
            if ($s !== '') {
                $parts[] = self::humanizeKey((string) $k) . ': ' . $s;
            }
        }
        return implode("\n", $parts);
    }

    private static function humanizeKey(string $key): string
    {
        $clean = preg_replace('/^\d+_/', '', trim($key)) ?? trim($key);
        $clean = preg_replace('/\s+/', ' ', str_replace('_', ' ', $clean)) ?? $clean;
        if ($clean === '') {
            return 'Uppgift';
        }
        return function_exists('mb_strtoupper')
            ? mb_strtoupper(mb_substr($clean, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($clean, 1, null, 'UTF-8')
            : ucfirst($clean);
    }
}
