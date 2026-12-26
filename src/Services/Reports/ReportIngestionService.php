<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Reports;

use MinEkonomi\Core\Config;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;

/**
 * Multi-tenant tjänst för uppladdning av kvartalsrapporter, 0-token 6-sektions JSON-import,
 * SHA-256-deduplicering per familj, taxonomi-normalisering (Bear/Bull -> Negativ/Positiv)
 * samt strikt realpath()-skyddad filnedladdning.
 */
final class ReportIngestionService
{
    public const MAX_FILE_BYTES = 26214400; // 25 MB per fil

    private const ALLOWED_QUARTERS = ['Q1', 'Q2', 'Q3', 'Q4'];

    /** @var array<string, list<string>> */
    private const ALLOWED_MIME_MAP = [
        'pdf'  => ['application/pdf', 'application/x-pdf', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
        'doc'  => ['application/msword', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/octet-stream'],
        'xls'  => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/octet-stream'],
        'ppt'  => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/octet-stream'],
        'html' => ['text/html', 'application/xhtml+xml', 'text/plain', 'application/octet-stream'],
        'htm'  => ['text/html', 'application/xhtml+xml', 'text/plain', 'application/octet-stream'],
        'md'   => ['text/markdown', 'text/plain', 'text/x-markdown', 'application/octet-stream'],
        'txt'  => ['text/plain', 'application/octet-stream'],
    ];

    private ReportTextExtractor $extractor;

    public function __construct(private readonly PDO $pdo)
    {
        $this->extractor = new ReportTextExtractor();
    }

    /**
     * @param list<array{name: string, tmp_name: string, size: int, error: int}> $uploadedFiles
     * @return array<string, mixed>
     */
    public function ingestUploadedFiles(
        TenantContext $ctx,
        int $assetId,
        int $year,
        string $quarter,
        array $uploadedFiles,
        bool $forceOverwrite = false
    ): array {
        $familyId = $ctx->requireFamilyId();
        $isAdmin = $ctx->isFamilyAdmin();
        $userId = $ctx->userId;

        $asset = $this->resolveRootAsset($familyId, $assetId);
        $qNorm = $this->validateYearAndQuarter($year, $quarter);

        if ($forceOverwrite && !$isAdmin) {
            throw new ReportIngestionException(
                'FORBIDDEN',
                'Endast familjeadministratörer (FAMILY_ADMIN) får skriva över en befintlig kvartalsrapport.',
                403
            );
        }

        if ($uploadedFiles === []) {
            throw new ReportIngestionException(
                'NO_FILES',
                'Välj minst en rapportfil (.pdf, .docx, .xlsx, .pptx, .html, .md, .txt) att ladda upp.',
                422
            );
        }

        $rootAssetId = (int) $asset['id'];
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;

        $validatedFiles = [];
        $seenBatchHashes = [];

        foreach ($uploadedFiles as $file) {
            $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            $origName = trim((string) ($file['name'] ?? ''));
            $tmpName = (string) ($file['tmp_name'] ?? '');
            $size = (int) ($file['size'] ?? 0);

            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $uploadMaxLabel = (string) (ini_get('upload_max_filesize') ?: 'okänd');
                throw new ReportIngestionException(
                    'FILE_TOO_LARGE',
                    "Filen \"{$origName}\" överskrider serverns storleksgräns (upload_max_filesize={$uploadMaxLabel}). Höj gränsen i cPanel eller komprimera PDF-filen.",
                    413
                );
            }
            if ($err !== UPLOAD_ERR_OK || $tmpName === '' || !is_file($tmpName)) {
                throw new ReportIngestionException(
                    'UPLOAD_ERROR',
                    "Filuppladdningen misslyckades för \"{$origName}\" (felkod {$err}).",
                    422
                );
            }
            if ($size <= 0 || $size > self::MAX_FILE_BYTES) {
                throw new ReportIngestionException(
                    'FILE_SIZE_INVALID',
                    "Filen \"{$origName}\" överskrider maxstorleken (25 MB) eller är tom.",
                    422
                );
            }

            $ext = strtolower((string) pathinfo($origName, PATHINFO_EXTENSION));
            if (!isset(self::ALLOWED_MIME_MAP[$ext])) {
                throw new ReportIngestionException(
                    'UNSUPPORTED_FILE_TYPE',
                    "Filtypen .{$ext} stöds inte för \"{$origName}\".",
                    422
                );
            }

            $detectedMime = ($finfo !== false) ? (string) (finfo_file($finfo, $tmpName) ?: 'application/octet-stream') : 'application/octet-stream';
            if (!in_array($detectedMime, self::ALLOWED_MIME_MAP[$ext], true)) {
                throw new ReportIngestionException(
                    'INVALID_MIME_TYPE',
                    "Ogiltigt filinnehåll för \"{$origName}\" (MIME: {$detectedMime}).",
                    422
                );
            }

            $headBytes = (string) @file_get_contents($tmpName, false, null, 0, 8);
            if ($ext === 'pdf' && !str_starts_with($headBytes, '%PDF-')) {
                throw new ReportIngestionException(
                    'INVALID_PDF_HEADER',
                    "Filen \"{$origName}\" saknar giltigt PDF-huvud (%PDF-).",
                    422
                );
            }
            if (in_array($ext, ['docx', 'xlsx', 'pptx'], true) && !str_starts_with($headBytes, "PK\x03\x04")) {
                throw new ReportIngestionException(
                    'INVALID_OFFICE_ARCHIVE',
                    "Filen \"{$origName}\" är inte ett giltigt Office OpenXML-arkiv (.{$ext}).",
                    422
                );
            }

            $sha256 = (string) hash_file('sha256', $tmpName);
            if (isset($seenBatchHashes[$sha256])) {
                throw new ReportIngestionException(
                    'DUPLICATE_FILE_IN_BATCH',
                    "Filen \"{$origName}\" förekommer två gånger i samma uppladdning.",
                    409
                );
            }
            $seenBatchHashes[$sha256] = true;

            $dup = $this->findDuplicateFileByHash($familyId, $sha256);
            if ($dup !== null) {
                throw new ReportIngestionException(
                    'DUPLICATE_REPORT_FILE',
                    sprintf(
                        'Filen "%s" är redan uppladdad för %s (%s %d) i din familj. Dubblett blockerades via SHA-256.',
                        $origName,
                        (string) $dup['asset_name'],
                        (string) $dup['report_quarter'],
                        (int) $dup['report_year']
                    ),
                    409
                );
            }

            $validatedFiles[] = [
                'origName' => $origName !== '' ? mb_substr($origName, 0, 255) : "rapport.{$ext}",
                'tmpName'  => $tmpName,
                'ext'      => $ext,
                'mime'     => $detectedMime,
                'size'     => $size,
                'sha256'   => $sha256,
            ];
        }

        if ($finfo !== false) {
            finfo_close($finfo);
        }

        $assetDir = Config::storagePath("reports/raw/{$familyId}/{$rootAssetId}");
        if (!is_dir($assetDir) && !@mkdir($assetDir, 0750, true) && !is_dir($assetDir)) {
            throw new RuntimeException('Kunde inte skapa lagringsmapp för kvartalsrapporter.');
        }

        $priorReportId = $this->findPriorReportId($familyId, $rootAssetId, $year, $qNorm);
        $existingReport = $this->findReportByPeriod($familyId, $rootAssetId, $year, $qNorm);
        $now = date('Y-m-d H:i:s');

        $savedFiles = [];
        $storedAbsPaths = [];
        $allWarnings = [];
        $totalChars = 0;

        $this->pdo->beginTransaction();
        try {
            if ($existingReport === null) {
                $placeholderJson = json_encode([
                    '_meta' => [
                        'status'          => 'PENDING_AI_ANALYSIS',
                        'prior_report_id' => $priorReportId,
                        'created_via'     => 'FILE_UPLOAD',
                    ],
                ], JSON_UNESCAPED_UNICODE);

                $insRep = $this->pdo->prepare(
                    'INSERT INTO reports
                       (family_id, family_asset_id, report_year, report_quarter, ai_analysis_json,
                        valuation_currency, uploaded_by_user_id, created_at, updated_at)
                     VALUES
                       (:fid, :aid, :yr, :q, :json, :ccy, :uid, :cat, :uat)'
                );
                $insRep->execute([
                    ':fid'  => $familyId,
                    ':aid'  => $rootAssetId,
                    ':yr'   => $year,
                    ':q'    => $qNorm,
                    ':json' => $placeholderJson ?: '{}',
                    ':ccy'  => (string) ($asset['currency'] ?: 'SEK'),
                    ':uid'  => $userId > 0 ? $userId : null,
                    ':cat'  => $now,
                    ':uat'  => $now,
                ]);
                $reportId = (int) $this->pdo->lastInsertId();
            } else {
                $reportId = (int) $existingReport['id'];
                if ($forceOverwrite && $isAdmin) {
                    $this->pdo->prepare(
                        'UPDATE reports SET uploaded_by_user_id = :uid, updated_at = :uat WHERE id = :rid AND family_id = :fid'
                    )->execute([
                        ':uid' => $userId > 0 ? $userId : null,
                        ':uat' => $now,
                        ':rid' => $reportId,
                        ':fid' => $familyId,
                    ]);
                }
            }

            $insFile = $this->pdo->prepare(
                'INSERT INTO report_files
                   (family_id, report_id, original_file_name, mime_type, stored_file_path,
                    file_sha256, extracted_markdown_text, uploaded_by_user_id, created_at)
                 VALUES
                   (:fid, :rid, :orig, :mime, :path, :sha, :txt, :uid, :cat)'
            );

            foreach ($validatedFiles as $vf) {
                $safeHash = substr($vf['sha256'], 0, 16);
                $storedName = sprintf('%04d_%s_%s.%s', $year, $qNorm, $safeHash, $vf['ext']);
                $absPath = $assetDir . DIRECTORY_SEPARATOR . $storedName;
                $relPath = "reports/raw/{$familyId}/{$rootAssetId}/{$storedName}";

                $moved = is_uploaded_file($vf['tmpName'])
                    ? @move_uploaded_file($vf['tmpName'], $absPath)
                    : @copy($vf['tmpName'], $absPath);
                if (!$moved) {
                    throw new RuntimeException("Kunde inte spara uppladdad fil \"{$vf['origName']}\".");
                }
                $storedAbsPaths[] = $absPath;

                $extracted = $this->extractor->extract($absPath, $vf['ext']);
                $totalChars += $extracted['charCount'];
                foreach ($extracted['warnings'] as $w) {
                    $allWarnings[] = "{$vf['origName']}: {$w}";
                }

                $insFile->execute([
                    ':fid'  => $familyId,
                    ':rid'  => $reportId,
                    ':orig' => $vf['origName'],
                    ':mime' => $vf['mime'],
                    ':path' => $relPath,
                    ':sha'  => $vf['sha256'],
                    ':txt'  => $extracted['text'],
                    ':uid'  => $userId > 0 ? $userId : null,
                    ':cat'  => $now,
                ]);

                $savedFiles[] = [
                    'id'                 => (int) $this->pdo->lastInsertId(),
                    'original_file_name' => $vf['origName'],
                    'file_type'          => strtoupper($vf['ext']),
                    'mime_type'          => $vf['mime'],
                    'size_bytes'         => $vf['size'],
                    'extracted_chars'    => $extracted['charCount'],
                ];
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach ($storedAbsPaths as $p) {
                if (is_file($p)) {
                    @unlink($p);
                }
            }
            throw $e;
        }

        $fileCount = count($savedFiles);
        return [
            'report_id'             => $reportId,
            'prior_report_id'       => $priorReportId,
            'family_asset_id'       => $rootAssetId,
            'asset_name'            => (string) $asset['name'],
            'asset_ticker'          => (string) ($asset['ticker'] ?? ''),
            'year'                  => $year,
            'quarter'               => $qNorm,
            'saved_files_count'     => $fileCount,
            'total_extracted_chars' => $totalChars,
            'files'                 => $savedFiles,
            'warnings'              => $allWarnings,
            'message'               => sprintf(
                '%d rapportfil%s sparad%s för %s (%s %d) med %s tecken extraherad text.',
                $fileCount,
                $fileCount === 1 ? '' : 'er',
                $fileCount === 1 ? '' : 'e',
                (string) $asset['name'],
                $qNorm,
                $year,
                number_format($totalChars, 0, ',', ' ')
            ),
        ];
    }

    /**
     * 0-token import av färdig 6-sektions analys-JSON.
     *
     * @return array<string, mixed>
     */
    public function importAnalysisJson(
        TenantContext $ctx,
        int $assetId,
        int $year,
        string $quarter,
        string $rawJson,
        bool $forceOverwrite = false
    ): array {
        $familyId = $ctx->requireFamilyId();
        $isAdmin = $ctx->isFamilyAdmin();
        $userId = $ctx->userId;

        $asset = $this->resolveRootAsset($familyId, $assetId);
        $qNorm = $this->validateYearAndQuarter($year, $quarter);
        $rootAssetId = (int) $asset['id'];

        $trimmed = trim($rawJson);
        if (str_starts_with($trimmed, "\xEF\xBB\xBF")) {
            $trimmed = trim(substr($trimmed, 3));
        }
        if ($trimmed === '') {
            throw new ReportIngestionException('EMPTY_JSON', 'Ingen analys-JSON skickades med.', 422);
        }

        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            $sanitized = self::sanitizeRawJsonString($rawJson);
            if ($sanitized === '') {
                throw new ReportIngestionException('EMPTY_JSON', 'Ingen analys-JSON skickades med.', 422);
            }
            $decoded = json_decode($sanitized, true);
        }
        if (!is_array($decoded)) {
            throw new ReportIngestionException('INVALID_JSON', 'Ogiltig JSON-syntax: ' . json_last_error_msg(), 422);
        }

        foreach (['1_sektor_och_bolagstyp', '2_radata_och_finansiella_nyckeltal', '6_teoretiska_varderingsscenarier'] as $rk) {
            if (!isset($decoded[$rk]) || !is_array($decoded[$rk])) {
                throw new ReportIngestionException(
                    'MISSING_JSON_SECTION',
                    "Analys-JSON saknar den obligatoriska sektionen \"{$rk}\".",
                    422
                );
            }
        }

        $rawSearchProfile = is_array($decoded['search_profile'] ?? null) ? $decoded['search_profile'] : null;
        unset($decoded['search_profile']);

        $taxonomyReplacements = 0;
        $decoded = self::normalizeLegacyTaxonomy($decoded, $taxonomyReplacements);

        $defaultCurrency = strtoupper((string) ($asset['currency'] ?: 'SEK'));
        $parsedBands = self::parseValuationBandsFromSection6($decoded['6_teoretiska_varderingsscenarier'], $defaultCurrency);

        $existingReport = $this->findReportByPeriod($familyId, $rootAssetId, $year, $qNorm);
        $alreadyAnalyzed = $existingReport !== null && self::isReportRowAnalyzed($existingReport);

        if ($alreadyAnalyzed) {
            if (!$forceOverwrite) {
                throw new ReportIngestionException(
                    'REPORT_ALREADY_EXISTS',
                    sprintf(
                        'En färdig kvartalsanalys finns redan för %s (%s %d). Administratörer kan kryssa i "Ersätt befintlig analys".',
                        (string) $asset['name'],
                        $qNorm,
                        $year
                    ),
                    409
                );
            }
            if (!$isAdmin) {
                throw new ReportIngestionException(
                    'FORBIDDEN',
                    'Endast familjeadministratörer (FAMILY_ADMIN) får skriva över en befintlig kvartalsanalys.',
                    403
                );
            }
        }

        $priorReportId = $this->findPriorReportId($familyId, $rootAssetId, $year, $qNorm);
        $decoded['_meta'] = [
            'status'          => 'ANALYZED',
            'prior_report_id' => $priorReportId,
            'imported_via'    => 'DIRECT_JSON',
            'imported_at'     => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        $encodedJson = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encodedJson === false) {
            throw new RuntimeException('Kunde inte serialisera normaliserad analys-JSON.');
        }

        $now = date('Y-m-d H:i:s');
        if ($existingReport === null) {
            $this->pdo->prepare(
                'INSERT INTO reports
                   (family_id, family_asset_id, report_year, report_quarter, ai_analysis_json,
                    valuation_currency, neg_min, neg_max, neutral_min, neutral_max,
                    pos_min, pos_max, uploaded_by_user_id, created_at, updated_at)
                 VALUES
                   (:fid, :aid, :yr, :q, :json, :ccy, :nmin, :nmax, :neumin, :neumax, :pmin, :pmax, :uid, :cat, :uat)'
            )->execute([
                ':fid'    => $familyId,
                ':aid'    => $rootAssetId,
                ':yr'     => $year,
                ':q'      => $qNorm,
                ':json'   => $encodedJson,
                ':ccy'    => $parsedBands['currency'],
                ':nmin'   => $parsedBands['neg_min'],
                ':nmax'   => $parsedBands['neg_max'],
                ':neumin' => $parsedBands['neutral_min'],
                ':neumax' => $parsedBands['neutral_max'],
                ':pmin'   => $parsedBands['pos_min'],
                ':pmax'   => $parsedBands['pos_max'],
                ':uid'    => $userId > 0 ? $userId : null,
                ':cat'    => $now,
                ':uat'    => $now,
            ]);
            $reportId = (int) $this->pdo->lastInsertId();
        } else {
            $reportId = (int) $existingReport['id'];
            $this->pdo->prepare(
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
                ':uid'    => $userId > 0 ? $userId : null,
                ':uat'    => $now,
                ':rid'    => $reportId,
                ':fid'    => $familyId,
            ]);
        }

        // Spara valfri search_profile på family_assets (STOCK)
        $sanitizedProfile = strtoupper((string) $asset['asset_type']) === 'STOCK'
            ? ReportAnalysisService::sanitizeSearchProfile($rawSearchProfile)
            : null;
        if ($sanitizedProfile !== null) {
            $spJson = json_encode($sanitizedProfile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($spJson !== false) {
                try {
                    $this->pdo->prepare(
                        'UPDATE family_assets SET search_profile_json = :sp, search_profile_updated_at = :uat WHERE id = :aid AND family_id = :fid'
                    )->execute([':sp' => $spJson, ':uat' => $now, ':aid' => $rootAssetId, ':fid' => $familyId]);
                } catch (\Throwable) {
                    // Ignorera om äldre testschema saknar kolumnen
                }
            }
        }

        $generatedPdfPath = null;
        try {
            $absPdf = (new ReportPdfGenerator($this->pdo))->generateForReport($familyId, $reportId, true);
            $generatedPdfPath = "reports/pdf_analyses/{$familyId}/" . basename($absPdf);
        } catch (\Throwable) {
            $generatedPdfPath = null;
        }

        $latestPrice = $this->getLatestClosePrice($asset['global_asset_id'] !== null ? (int) $asset['global_asset_id'] : null);
        $overallSignal = self::deriveOverallSignal($latestPrice, $parsedBands['neg_max'], $parsedBands['neutral_max']);

        return [
            'report_id'                   => $reportId,
            'prior_report_id'             => $priorReportId,
            'family_asset_id'             => $rootAssetId,
            'asset_name'                  => (string) $asset['name'],
            'asset_ticker'                => (string) ($asset['ticker'] ?? ''),
            'year'                        => $year,
            'quarter'                     => $qNorm,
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
            'overall_signal'        => $overallSignal,
            'replaced_existing'     => $alreadyAnalyzed,
            'taxonomy_replacements' => $taxonomyReplacements,
            'message'               => sprintf(
                '6-sektions analys-JSON %s för %s (%s %d) med värderingsspann %s–%s %s (0 AI-tokens).',
                $alreadyAnalyzed ? 'uppdaterad' : 'importerad',
                (string) $asset['name'],
                $qNorm,
                $year,
                DecimalMath::normalize($parsedBands['neg_min'], 0),
                DecimalMath::normalize($parsedBands['pos_max'], 0),
                $parsedBands['currency']
            ),
        ];
    }

    /**
     * Hämtar originalfil verifierad mot aktiv familjs family_id och strikt realpath()-gräns.
     *
     * @return array{absPath: string, originalFilename: string, mimeType: string}
     */
    public function resolveDownloadableFile(TenantContext $ctx, int $reportFileId): array
    {
        $familyId = $ctx->requireFamilyId();
        if ($reportFileId <= 0) {
            throw new ReportIngestionException('INVALID_FILE_ID', 'Ogiltigt fil-ID.', 422);
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, family_id, original_file_name, mime_type, stored_file_path
             FROM report_files
             WHERE id = :fid AND family_id = :fam
             LIMIT 1'
        );
        $stmt->execute([':fid' => $reportFileId, ':fam' => $familyId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ReportIngestionException('FILE_NOT_FOUND', 'Begärd originalrapport hittades inte i din familj.', 404);
        }

        $familyRawRoot = realpath(Config::storagePath("reports/raw/{$familyId}"));
        if ($familyRawRoot === false) {
            throw new ReportIngestionException('STORAGE_MISSING', 'Lagringskatalogen för familjens rapporter saknas.', 404);
        }

        $rel = ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, (string) $row['stored_file_path']), DIRECTORY_SEPARATOR);
        if (str_contains($rel, '..')) {
            throw new ReportIngestionException('FILE_ACCESS_DENIED', 'Ogiltig filsökväg blockerades.', 403);
        }

        $realTarget = realpath(Config::storagePath($rel));
        $prefix = rtrim($familyRawRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($realTarget === false || !str_starts_with($realTarget, $prefix) || !is_file($realTarget)) {
            throw new ReportIngestionException('FILE_ACCESS_DENIED', 'Åtkomst nekad till fil utanför familjens lagring.', 403);
        }

        return [
            'absPath'          => $realTarget,
            'originalFilename' => (string) $row['original_file_name'],
            'mimeType'         => (string) ($row['mime_type'] ?: 'application/octet-stream'),
        ];
    }

    /**
     * @param array<string, mixed> $s6
     * @return array{neg_min: string, neg_max: string, neutral_min: string, neutral_max: string, pos_min: string, pos_max: string, currency: string}
     */
    public static function parseValuationBandsFromSection6(array $s6, string $defaultCurrency): array
    {
        $negObj = is_array($s6['negativ_bedomning'] ?? null) ? $s6['negativ_bedomning'] : null;
        $neuObj = is_array($s6['neutral_bedomning'] ?? null) ? $s6['neutral_bedomning'] : null;
        $posObj = is_array($s6['positiv_bedomning'] ?? null) ? $s6['positiv_bedomning'] : null;

        if ($negObj === null || $neuObj === null || $posObj === null) {
            throw new ReportIngestionException(
                'MISSING_VALUATION_SCENARIOS',
                'Sektion 6 måste innehålla negativ_bedomning, neutral_bedomning och positiv_bedomning.',
                422
            );
        }

        $negRange = self::parseSpanRange((string) ($negObj['motiverad_aktiekurs_spann'] ?? $negObj['spann'] ?? ''));
        $neuRange = self::parseSpanRange((string) ($neuObj['motiverad_aktiekurs_spann'] ?? $neuObj['spann'] ?? ''));
        $posRange = self::parseSpanRange((string) ($posObj['motiverad_aktiekurs_spann'] ?? $posObj['spann'] ?? ''));

        if ($negRange === null || $neuRange === null || $posRange === null) {
            throw new ReportIngestionException(
                'INVALID_VALUATION_SPAN',
                'Kunde inte tolka motiverad_aktiekurs_spann (t.ex. "265-370 SEK") för alla tre scenarier i sektion 6.',
                422
            );
        }

        if (
            DecimalMath::compare($negRange['min'], $negRange['max'], 4) > 0
            || DecimalMath::compare($neuRange['min'], $neuRange['max'], 4) > 0
            || DecimalMath::compare($posRange['min'], $posRange['max'], 4) > 0
            || DecimalMath::compare($posRange['max'], '0', 4) <= 0
        ) {
            throw new ReportIngestionException(
                'INVALID_VALUATION_ORDER',
                'Värderingsspannen i sektion 6 har ogiltig ordning (min måste vara <= max och positivt).',
                422
            );
        }

        $detectedCcy = $posRange['currency'] ?? $neuRange['currency'] ?? $negRange['currency'] ?? $defaultCurrency;
        if ($detectedCcy === 'KR') {
            $detectedCcy = 'SEK';
        }
        if (preg_match('/^[A-Z]{3}$/', $detectedCcy) !== 1) {
            $detectedCcy = $defaultCurrency;
        }

        return [
            'neg_min'     => $negRange['min'],
            'neg_max'     => $negRange['max'],
            'neutral_min' => $neuRange['min'],
            'neutral_max' => $neuRange['max'],
            'pos_min'     => $posRange['min'],
            'pos_max'     => $posRange['max'],
            'currency'    => $detectedCcy,
        ];
    }

    /**
     * @return ?array{min: string, max: string, currency: ?string}
     */
    public static function parseSpanRange(string $span): ?array
    {
        $s = trim($span);
        if ($s === '') {
            return null;
        }

        $currency = null;
        if (preg_match('/\b(SEK|USD|EUR|DKK|NOK|GBP|CHF|CAD|JPY|KRW)\b/i', $s, $cm) === 1) {
            $currency = strtoupper($cm[1]);
        } elseif (preg_match('/\bkr\b/i', $s) === 1) {
            $currency = 'SEK';
        }

        $norm = str_replace(["\u{00A0}", "\u{202F}", '–', '—', '−'], [' ', ' ', '-', '-', '-'], $s);
        if (preg_match('/(\d[\d\s.,]*)\s*-\s*(\d[\d\s.,]*)/', $norm, $m) !== 1) {
            return null;
        }

        try {
            $min = DecimalMath::normalize(trim($m[1]), 4);
            $max = DecimalMath::normalize(trim($m[2]), 4);
        } catch (\Throwable) {
            return null;
        }

        return ['min' => $min, 'max' => $max, 'currency' => $currency];
    }

    public static function sanitizeRawJsonString(string $raw): string
    {
        $s = $raw;
        if (str_starts_with($s, "\xEF\xBB\xBF")) {
            $s = substr($s, 3);
        }
        $s = trim($s);
        if (preg_match('/\A```[a-zA-Z0-9_-]*[ \t]*\r?\n(.*?)\r?\n?[ \t]*```\z/s', $s, $m) === 1) {
            $s = trim($m[1]);
        } elseif (preg_match('/\A```[a-zA-Z0-9_-]*\s*(.*?)\s*```\z/s', $s, $m) === 1) {
            $s = trim($m[1]);
        }
        if ($s === '') {
            return '';
        }

        $len = strlen($s);
        $out = '';
        $inString = false;
        $escaped = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            $ord = ord($ch);

            if ($inString) {
                if ($escaped) {
                    if ($ch === "\r") {
                        if ($i + 1 < $len && $s[$i + 1] === "\n") {
                            $i++;
                        }
                        $out .= '\\ ';
                    } elseif ($ch === "\n" || $ch === "\t") {
                        $out .= '\\ ';
                    } elseif ($ord < 0x20) {
                        $out .= '\\';
                    } else {
                        $out .= $ch;
                    }
                    $escaped = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escaped = true;
                    $out .= $ch;
                    continue;
                }
                if ($ch === '"') {
                    $inString = false;
                    $out .= $ch;
                    continue;
                }
                if ($ch === "\r") {
                    if ($i + 1 < $len && $s[$i + 1] === "\n") {
                        $i++;
                    }
                    $out .= ' ';
                    continue;
                }
                if ($ch === "\n" || $ch === "\t") {
                    $out .= ' ';
                    continue;
                }
                if ($ord < 0x20) {
                    continue;
                }
                $out .= $ch;
            } else {
                if ($ch === '"') {
                    $inString = true;
                    $escaped = false;
                }
                $out .= $ch;
            }
        }

        return $out;
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    public static function normalizeLegacyTaxonomy(array $data, int &$replacements = 0, string $path = ''): array
    {
        $keyMap = [
            'bear_bedomning' => 'negativ_bedomning',
            'bull_bedomning' => 'positiv_bedomning',
            'bear_risks'     => 'negativa_triggers',
            'bull_drivers'   => 'positiva_katalysatorer',
        ];

        $out = [];
        foreach ($data as $k => $v) {
            $targetKey = $k;
            if (is_string($k) && isset($keyMap[$k])) {
                $mapped = $keyMap[$k];
                $replacements++;
                if (array_key_exists($mapped, $data)) {
                    continue;
                }
                $targetKey = $mapped;
            }

            $childPath = is_string($targetKey) ? ($path === '' ? $targetKey : "{$path}.{$targetKey}") : $path;
            if (is_array($v)) {
                $out[$targetKey] = self::normalizeLegacyTaxonomy($v, $replacements, $childPath);
            } elseif (is_string($v)) {
                $out[$targetKey] = $childPath === '1_sektor_och_bolagstyp.bolag'
                    ? $v
                    : self::normalizeLegacyTaxonomyString($v, $replacements);
            } else {
                $out[$targetKey] = $v;
            }
        }

        return $out;
    }

    private static function normalizeLegacyTaxonomyString(string $text, int &$replacements): string
    {
        if ($text === '' || preg_match('/\b(bear|bull)\b/iu', $text) !== 1) {
            return $text;
        }

        $rules = [
            ['/\bbear[\s\-]case\b/iu', 'negativt scenario', 'Negativt scenario'],
            ['/\bbull[\s\-]case\b/iu', 'positivt scenario', 'Positivt scenario'],
            ['/\bbear[\s\-]scenario\b/iu', 'negativt scenario', 'Negativt scenario'],
            ['/\bbull[\s\-]scenario\b/iu', 'positivt scenario', 'Positivt scenario'],
            ['/\bbear[\s\-]intervall\b/iu', 'negativt intervall', 'Negativt intervall'],
            ['/\bbull[\s\-]intervall\b/iu', 'positivt intervall', 'Positivt intervall'],
            ['/\bbear[\s\-]spann\b/iu', 'negativt spann', 'Negativt spann'],
            ['/\bbull[\s\-]spann\b/iu', 'positivt spann', 'Positivt spann'],
        ];

        $result = $text;
        foreach ($rules as [$pattern, $lowerRepl, $upperRepl]) {
            $replaced = preg_replace_callback(
                $pattern,
                static function (array $m) use ($lowerRepl, $upperRepl, &$replacements): string {
                    $replacements++;
                    $first = function_exists('mb_substr') ? mb_substr($m[0], 0, 1, 'UTF-8') : substr($m[0], 0, 1);
                    $upperFirst = function_exists('mb_strtoupper') ? mb_strtoupper($first, 'UTF-8') : strtoupper($first);
                    $lowerFirst = function_exists('mb_strtolower') ? mb_strtolower($first, 'UTF-8') : strtolower($first);
                    return ($first !== '' && $first === $upperFirst && $first !== $lowerFirst) ? $upperRepl : $lowerRepl;
                },
                $result
            );
            if (is_string($replaced)) {
                $result = $replaced;
            }
        }

        foreach ([
            '/\bBEAR\b/u' => 'NEGATIV',
            '/\bBear\b/u' => 'Negativ',
            '/\bbear\b/u' => 'negativ',
            '/\bBULL\b/u' => 'POSITIV',
            '/\bBull\b/u' => 'Positiv',
            '/\bbull\b/u' => 'positiv',
        ] as $pattern => $replacement) {
            $count = 0;
            $replaced = preg_replace($pattern, $replacement, $result, -1, $count);
            if (is_string($replaced) && $count > 0) {
                $result = $replaced;
                $replacements += $count;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $reportRow
     */
    public static function isReportRowAnalyzed(array $reportRow): bool
    {
        $raw = $reportRow['ai_analysis_json'] ?? null;
        if (!is_string($raw) || trim($raw) === '') {
            return false;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return false;
        }
        if ((string) ($decoded['_meta']['status'] ?? '') === 'PENDING_AI_ANALYSIS') {
            return false;
        }
        return isset($decoded['1_sektor_och_bolagstyp'], $decoded['6_teoretiska_varderingsscenarier']);
    }

    public static function deriveOverallSignal(?string $latestPrice, string $negMax, string $neuMax): string
    {
        try {
            if ($latestPrice === null || DecimalMath::compare($latestPrice, '0', 6) <= 0) {
                return 'NEUTRAL';
            }
            if (DecimalMath::compare($latestPrice, $negMax, 4) < 0) {
                return 'NEGATIVE';
            }
            if (DecimalMath::compare($latestPrice, $neuMax, 4) >= 0) {
                return 'POSITIVE';
            }
        } catch (\Throwable) {
            return 'NEUTRAL';
        }
        return 'NEUTRAL';
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveRootAsset(int $familyId, int $assetId): array
    {
        if ($assetId <= 0) {
            throw new ReportIngestionException('INVALID_ASSET', 'Välj en giltig tillgång.', 422);
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, global_asset_id, parent_asset_id, ticker, name, asset_type, currency
             FROM family_assets
             WHERE id = :aid AND family_id = :fid
             LIMIT 1'
        );
        $currId = $assetId;
        $visited = [];
        $row = null;

        while ($currId > 0 && !isset($visited[$currId])) {
            $visited[$currId] = true;
            $stmt->execute([':aid' => $currId, ':fid' => $familyId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new ReportIngestionException('ASSET_NOT_FOUND', 'Vald tillgång hittades inte i din familj.', 404);
            }
            if ($row['parent_asset_id'] === null) {
                break;
            }
            $currId = (int) $row['parent_asset_id'];
        }

        if (!$row || strtoupper((string) $row['asset_type']) === 'BENCHMARK') {
            throw new ReportIngestionException('INVALID_ASSET_TYPE', 'Kvartalsrapporter kan inte kopplas till ett jämförelseindex.', 422);
        }

        return $row;
    }

    private function validateYearAndQuarter(int $year, string $quarter): string
    {
        $maxYear = (int) date('Y') + 2;
        if ($year < 2000 || $year > $maxYear) {
            throw new ReportIngestionException('INVALID_YEAR', "Ogiltigt rapportår ({$year}).", 422);
        }
        $qNorm = strtoupper(trim($quarter));
        if (!in_array($qNorm, self::ALLOWED_QUARTERS, true)) {
            throw new ReportIngestionException('INVALID_QUARTER', 'Ogiltigt kvartal. Använd Q1, Q2, Q3 eller Q4.', 422);
        }
        return $qNorm;
    }

    /**
     * @return ?array<string, mixed>
     */
    private function findDuplicateFileByHash(int $familyId, string $sha256): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT rf.id, rf.original_file_name, r.report_year, r.report_quarter, fa.name AS asset_name
             FROM report_files rf
             INNER JOIN reports r ON r.id = rf.report_id AND r.family_id = rf.family_id
             INNER JOIN family_assets fa ON fa.id = r.family_asset_id AND fa.family_id = rf.family_id
             WHERE rf.family_id = :fid AND rf.file_sha256 = :sha
             LIMIT 1'
        );
        $stmt->execute([':fid' => $familyId, ':sha' => $sha256]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return ?array<string, mixed>
     */
    private function findReportByPeriod(int $familyId, int $assetId, int $year, string $quarter): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, ai_analysis_json, pos_max
             FROM reports
             WHERE family_id = :fid AND family_asset_id = :aid AND report_year = :yr AND report_quarter = :q
             LIMIT 1'
        );
        $stmt->execute([':fid' => $familyId, ':aid' => $assetId, ':yr' => $year, ':q' => $quarter]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    private function findPriorReportId(int $familyId, int $assetId, int $year, string $quarter): ?int
    {
        $qNum = (int) substr($quarter, 1);
        $stmt = $this->pdo->prepare(
            "SELECT id, report_year, report_quarter
             FROM reports
             WHERE family_id = :fid AND family_asset_id = :aid AND report_year <= :yr
             ORDER BY report_year DESC,
                      CASE report_quarter WHEN 'Q4' THEN 4 WHEN 'Q3' THEN 3 WHEN 'Q2' THEN 2 ELSE 1 END DESC,
                      id DESC"
        );
        $stmt->execute([':fid' => $familyId, ':aid' => $assetId, ':yr' => $year]);
        foreach ($stmt->fetchAll() as $r) {
            $ry = (int) $r['report_year'];
            $rq = (int) substr((string) $r['report_quarter'], 1);
            if ($ry < $year || ($ry === $year && $rq < $qNum)) {
                return (int) $r['id'];
            }
        }
        return null;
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
            $norm = DecimalMath::normalize((string) $val, 6);
            return DecimalMath::compare($norm, '0', 6) > 0 ? $norm : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
