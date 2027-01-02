<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Import;

use InvalidArgumentException;
use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use PDO;
use RuntimeException;

/**
 * Universal Pre-Import Gate (FR-4.6 – FR-4.8, Fas 1.4.5).
 *
 * Orkestrerar hela 4-stegs importflödet:
 *   1. TabularFileExtractor (ren PHP)
 *   2. ImportProfileMatcher (+ ImportFormatAnalyzer vid okänt format eller SCHEMA_DRIFT)
 *   3. Två kontrollplan: Format-gate & Konto-gate (krypterad staging-session med 24h TTL; originalfil raderas alltid direkt!)
 *   4. CanonicalImportDispatcher (deterministisk, 0 AI-tokens)
 */
final class UniversalImportGate
{
    private const STAGING_TTL_HOURS = 24;

    /** @var list<string> Filändelser som routas till Spår 2 (MindStudio extract_document_rows) */
    public const AI_DOCUMENT_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'webp'];

    private ?PDO $injectedPdo;
    private CryptoService $crypto;
    private ?MindStudioClient $aiClient;
    private TabularFileExtractor $extractor;
    private ImportProfileMatcher $matcher;
    private ImportFormatAnalyzer $analyzer;
    private CanonicalImportDispatcher $dispatcher;
    private AccountVisibilityService $visibility;
    private DocumentTemplateService $templateService;

    public function __construct(
        ?PDO $pdo = null,
        ?CryptoService $crypto = null,
        ?MindStudioClient $aiClient = null
    ) {
        $this->injectedPdo = $pdo;
        $this->crypto = $crypto ?? new CryptoService();
        $this->aiClient = $aiClient;
        $this->extractor = new TabularFileExtractor();
        $this->matcher = new ImportProfileMatcher($this->injectedPdo);
        $this->analyzer = new ImportFormatAnalyzer($this->injectedPdo, $aiClient);
        $this->dispatcher = new CanonicalImportDispatcher($this->injectedPdo, $this->crypto);
        $this->visibility = new AccountVisibilityService($this->injectedPdo);
        $this->templateService = new DocumentTemplateService($this->injectedPdo);
    }

    private function db(): PDO
    {
        return Database::resolveLive($this->injectedPdo);
    }

    public static function looksLikePensionAccountName(?string $name): bool
    {
        if ($name === null || trim($name) === '') {
            return false;
        }
        return preg_match('/(pension|tjänstepension|tjanstepension|avtalspension|inkomstpension|premiepension|\bips\b|\bppm\b)/iu', $name) === 1;
    }

    public static function defaultCategoryForDomain(string $targetDomain): string
    {
        $dom = strtoupper(trim($targetDomain));
        return in_array($dom, ['INVESTMENT_TRANSACTIONS', 'INVESTMENT_POSITIONS'], true)
            ? 'INVESTMENT'
            : 'LIQUID_BANK';
    }

    /**
     * Härleder ett kort, användbart institutnamn för förifyllning i Steg B.
     * Filtrerar bort långa generiska AI-beskrivningar som "Bankfil med värdepappersaffärer (transaktioner)".
     *
     * @param list<string> $headers
     */
    public static function deriveShortInstitutionName(?string $sourceName, array $headers = []): string
    {
        $headerSet = [];
        foreach ($headers as $h) {
            $n = BankRowNormalizer::normalizeHeader((string) $h);
            if ($n !== '') {
                $headerSet[$n] = true;
            }
        }
        $looksAvanza = SwedishBankHintDetector::headersLookLikeAvanza($headerSet);

        $trimmed = trim((string) ($sourceName ?? ''));
        $lower = mb_strtolower($trimmed, 'UTF-8');
        $isGeneric = $trimmed === ''
            || mb_strlen($trimmed, 'UTF-8') > 28
            || preg_match('/(bankfil|värdepappersaffärer|transaktioner|kontoutdrag|export|fil\s+med|okänd\s+källa|manuell\s+källa)/iu', $lower) === 1;

        if ($isGeneric) {
            return $looksAvanza ? 'Avanza' : '';
        }

        return $trimmed;
    }

    /**
     * Tar emot en uppladdad temporär fil, raderar alltid originalfilen i try ... finally,
     * och routar enligt tvåspårsmodellen:
     *   - Spår 1 (.csv, .xlsx, .xlsm, .txt): formatprofiler + auto-commit eller gate
     *   - Spår 2 (.pdf, .png, .jpg, .jpeg, .webp): generell självlärande dokumentmall-pipeline
     *     (lokal signaturmatchning -> `extract_document_rows`, annars `analyze_document_template`)
     *     + deterministisk bcmath-kontroll (alltid paus i gate).
     *
     * @return array<string, mixed>
     */
    public function processUpload(
        TenantContext $ctx,
        string $tmpFilePath,
        string $originalFilename,
        bool $forceTabular = false,
        bool $forceAiAnalysis = false,
        ?int $requestedProfileId = null
    ): array {
        $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        if (!$forceTabular && in_array($ext, self::AI_DOCUMENT_EXTENSIONS, true)) {
            return $this->processAiDocumentUpload($ctx, $tmpFilePath, $originalFilename, $requestedProfileId, $forceAiAnalysis);
        }

        if ($forceAiAnalysis && !$ctx->isFamilyAdmin()) {
            if (is_file($tmpFilePath)) {
                @unlink($tmpFilePath);
            }
            throw new RuntimeException('Endast Familjeadministratör kan tvinga AI-formatanalys.', 403);
        }

        $familyId = $ctx->requireFamilyId();

        try {
            $extracted = $this->extractor->extract($tmpFilePath, $originalFilename);
        } finally {
            if (is_file($tmpFilePath)) {
                @unlink($tmpFilePath);
            }
        }

        $match = $this->matcher->match($familyId, $extracted);
        $gateReasons = [];
        $aiError = null;
        $aiUsage = null;
        $confidencePct = 100;
        $uncertainties = [];
        $suggestedAccountCategory = 'LIQUID_BANK';
        $requiresFormatConfirmation = false;

        if (!$forceAiAnalysis && $match['match_type'] === 'EXACT' && is_array($match['profile'])) {
            $profile = $match['profile'];
            $confidencePct = 100;
            if (!$profile['is_verified']) {
                $requiresFormatConfirmation = true;
                $gateReasons[] = 'Formatprofilen är ännu inte verifierad av en familjeadministratör.';
            }
        } else {
            $requiresFormatConfirmation = true;
            $existingHint = $match['existing_profile_hint'];
            if ($forceAiAnalysis) {
                $gateReasons[] = 'Manuell AI-formatanalys begärd av Familjeadministratör.';
                if ($existingHint === null && is_array($match['profile'])) {
                    $existingHint = $match['profile'];
                }
            } elseif ($match['match_type'] === 'SCHEMA_DRIFT') {
                $hintSrc = (string) ($match['existing_profile_hint']['source_name'] ?? 'befintlig profil');
                $gateReasons[] = sprintf(
                    'SCHEMA_DRIFT: Formatet liknar "%s" (%d %% rubriköverlapp), men kolumnerna har ändrats.',
                    $hintSrc,
                    $match['overlap_pct']
                );
            } else {
                $gateReasons[] = 'Nytt filformat upptäckt (ingen tidigare sparad formatprofil matchade).';
            }

            $validityEvaluator = $this->buildValidityEvaluator($familyId, $extracted);
            $analysis = $this->analyzer->analyze($ctx, $extracted, $existingHint, $validityEvaluator);
            if ($analysis['success'] && is_array($analysis['proposal'])) {
                $prop = $analysis['proposal'];
                $aiUsage = $analysis['usage'];
                $confidencePct = (int) ($prop['confidence_pct'] ?? 50);
                $uncertainties = is_array($prop['uncertainties'] ?? null) ? $prop['uncertainties'] : [];
                $suggestedAccountCategory = (string) ($prop['suggested_account_category'] ?? 'LIQUID_BANK');

                $profile = [
                    'id'                 => null,
                    'family_id'          => $familyId,
                    'source_name'        => (string) ($prop['source_name'] ?? 'Okänd källa'),
                    'file_kind'          => (string) $extracted['file_kind'],
                    'target_domain'      => (string) ($prop['target_domain'] ?? 'BANK_TRANSACTIONS'),
                    'format_fingerprint' => ImportProfileMatcher::computeFingerprint(
                        (string) $extracted['file_kind'],
                        $prop['profile_json']['expected_headers'] ?? $match['candidate_headers']
                    ),
                    'profile_json'       => $prop['profile_json'],
                    'default_account_id' => null,
                    'is_verified'        => false,
                ];

                $autoConfThreshold = Config::isLoaded()
                    ? max(50, min(100, (int) Config::get('mindstudio.import_auto_confidence', 90)))
                    : 90;
                if ($confidencePct < $autoConfThreshold) {
                    $gateReasons[] = sprintf(
                        'AI-konfidens %d %% ligger under gränsen (%d %%) — kontrollera mappning och beloppstecken.',
                        $confidencePct,
                        $autoConfThreshold
                    );
                }
                foreach ($uncertainties as $u) {
                    $gateReasons[] = 'AI-osäkerhet: ' . $u;
                }
            } else {
                $aiError = $analysis['error'];
                $confidencePct = 0;
                if ($aiError !== null && $aiError !== '') {
                    $gateReasons[] = 'AI-formatanalys kunde inte köras (' . $aiError . '). Mappa kolumnerna manuellt.';
                }
                $profile = [
                    'id'                 => null,
                    'family_id'          => $familyId,
                    'source_name'        => 'Manuell källa',
                    'file_kind'          => (string) $extracted['file_kind'],
                    'target_domain'      => 'BANK_TRANSACTIONS',
                    'format_fingerprint' => $match['computed_fingerprint'],
                    'profile_json'       => [
                        'header_row_index' => $match['candidate_header_row_index'],
                        'expected_headers' => $match['candidate_headers'],
                        'column_map'       => [],
                        'parsing_rules'    => [
                            'date_format'        => 'YYYY-MM-DD',
                            'decimal_separator'  => ',',
                            'invert_amount_sign' => false,
                        ],
                        'account_source'   => ['mode' => 'NONE'],
                        'value_mappings'   => [],
                    ],
                    'default_account_id' => null,
                    'is_verified'        => false,
                ];
            }
        }

        // Konto-gate + minnesparsning (respekterar ägarskap för privata pensionskonton)
        $sourceName = (string) ($profile['source_name'] ?? 'Okänd källa');
        $targetDomain = (string) ($profile['target_domain'] ?? 'BANK_TRANSACTIONS');
        $fallbackAcctId = isset($profile['default_account_id']) && (int) $profile['default_account_id'] > 0
            ? (int) $profile['default_account_id']
            : null;
        if ($fallbackAcctId !== null && $this->isOtherMembersPensionAccount($familyId, $ctx->userId, $fallbackAcctId)) {
            $fallbackAcctId = null;
        }

        // Hel-filsskanning av okända transaktionstyper -> PII-fri statistikprofil + AI/heuristik
        $unknownTypeSuggestions = [];
        $suggestedOverrideMap = [];
        $dedupPairedDefault = isset($profile['deduplicate_paired_issue_qty'])
            ? !empty($profile['deduplicate_paired_issue_qty'])
            : (!isset($profile['profile_json']['parsing_rules']['deduplicate_paired_issue_qty'])
                || !empty($profile['profile_json']['parsing_rules']['deduplicate_paired_issue_qty']));

        if ($targetDomain === 'INVESTMENT_TRANSACTIONS') {
            $knownMap = $this->buildKnownTypeLookupForScan($familyId, $profile);
            $colMapForScan = ImportFormatAnalyzer::normalizeColumnMap(
                is_array($profile['profile_json']['column_map'] ?? null) ? $profile['profile_json']['column_map'] : [],
                $targetDomain
            );
            $rulesForScan = is_array($profile['profile_json']['parsing_rules'] ?? null) ? $profile['profile_json']['parsing_rules'] : [];
            $hdrIdxForScan = (int) ($profile['profile_json']['header_row_index'] ?? 0);
            $instHint = self::deriveShortInstitutionName($sourceName, $extracted['rows'][$hdrIdxForScan]['cells'] ?? []);
            if ($instHint === '') {
                $hints = SwedishBankHintDetector::detect($extracted['rows'], $extracted['filename_clean'] ?? '');
                $instHint = $hints['detected_bank_hint'] ?? null;
            }
            $statProfiles = ImportTypeClassifier::buildStatisticalProfiles(
                $extracted['rows'],
                $colMapForScan,
                $rulesForScan,
                $knownMap,
                $instHint,
                $hdrIdxForScan
            );
            if ($statProfiles !== []) {
                $unknownTypeSuggestions = ImportTypeClassifier::classifyUnknownTypes($ctx, $statProfiles, $this->aiClient);
                foreach ($unknownTypeSuggestions as $sug) {
                    $suggestedOverrideMap[(string) $sug['raw_type_normalized']] = (string) $sug['suggested_primitive'];
                }
            }
        }

        $preParse = $this->dispatcher->parseWithProfile(
            $familyId,
            $extracted,
            $profile,
            [],
            $fallbackAcctId,
            null,
            $suggestedOverrideMap,
            $dedupPairedDefault
        );
        $acctEval = $this->evaluateAccounts($familyId, $sourceName, $preParse['detected_accounts'], $profile, $fallbackAcctId, $ctx->userId, $targetDomain, $ctx->isFamilyAdmin());

        if (!$requiresFormatConfirmation) {
            $suggestedAccountCategory = self::defaultCategoryForDomain($targetDomain);
        }

        // Parsa om med upplösta konton (inkl. ignorerade konton) och ev. förslag på okända typer
        $resolvedParse = $this->dispatcher->parseWithProfile(
            $familyId,
            $extracted,
            $profile,
            $acctEval['resolution_map'],
            $acctEval['default_account_id'],
            null,
            $suggestedOverrideMap,
            $dedupPairedDefault
        );

        $unknownTypeNames = $unknownTypeSuggestions !== []
            ? array_values(array_map(static fn (array $s): string => (string) $s['raw_type'], $unknownTypeSuggestions))
            : $resolvedParse['unknown_transaction_types'];

        // Kontrollera samtliga Format-gate-villkor
        if ($unknownTypeNames !== []) {
            $requiresFormatConfirmation = true;
            $gateReasons[] = sprintf(
                'Filen innehåller %d okända transaktionstyper: %s.',
                count($unknownTypeNames),
                implode(', ', array_slice($unknownTypeNames, 0, 5))
            );
        }

        $pairedIssueDuplicates = is_array($resolvedParse['paired_issue_duplicates'] ?? null)
            ? $resolvedParse['paired_issue_duplicates']
            : ['count' => 0, 'samples' => [], 'deduplicate_active' => $dedupPairedDefault];
        $pairedIssueDuplicates['deduplicate_paired_issue_qty'] = $dedupPairedDefault;

        $nonIgnoredRows = $resolvedParse['valid_count'] + $resolvedParse['invalid_count'];
        $lowValidity = $resolvedParse['total_data_rows'] === 0
            || ($nonIgnoredRows > 0 && $resolvedParse['validity_pct'] < 95)
            || ($resolvedParse['valid_count'] === 0 && $resolvedParse['ignored_count'] === 0 && ($resolvedParse['ignored_info_count'] ?? 0) === 0);

        if ($lowValidity) {
            $requiresFormatConfirmation = true;
            if (!$forceAiAnalysis && $match['match_type'] === 'EXACT') {
                $gateReasons[] = sprintf(
                    'Profilen matchade men kunde bara tolka %d %% av raderna (%d av %d) — kontrollera kolumnmappningen eller analysera om formatet med AI.',
                    $resolvedParse['validity_pct'],
                    $resolvedParse['valid_count'],
                    $nonIgnoredRows
                );
            } else {
                $gateReasons[] = sprintf(
                    'Parsningstestet gav %d %% giltiga rader (kräver minst 95 %% för direktimport).',
                    $resolvedParse['validity_pct']
                );
            }
        }

        if ($acctEval['unknown_accounts'] !== []) {
            $gateReasons[] = sprintf(
                '%d nya eller okända konton hittades i filen och kräver beslut.',
                count($acctEval['unknown_accounts'])
            );
        }

        if ($acctEval['needs_default_account']) {
            $gateReasons[] = 'Filen saknar kontokolumn/kontonummer — välj vilket målkonto den tillhör.';
        }

        $autoImportAllowed = !$requiresFormatConfirmation
            && !$forceAiAnalysis
            && $match['match_type'] === 'EXACT'
            && !empty($profile['is_verified'])
            && $acctEval['unknown_accounts'] === []
            && !$acctEval['needs_default_account']
            && $unknownTypeNames === []
            && $resolvedParse['validity_pct'] >= 95
            && $resolvedParse['valid_count'] > 0
            && $resolvedParse['total_data_rows'] > 0;

        if ($autoImportAllowed) {
            $receipt = $this->dispatcher->dispatch($ctx, $resolvedParse, $profile, [
                'filename'             => $extracted['filename_clean'],
                'file_hash_sha256'     => $extracted['file_hash_sha256'],
                'account_id'           => $acctEval['default_account_id'],
                'closing_balance_sek'  => $resolvedParse['closing_balance_sek'] ?? null,
                'closing_balance_date' => $resolvedParse['closing_balance_date'] ?? null,
            ]);
            if (!empty($profile['id'])) {
                try {
                    $this->matcher->touchLastUsed((int) $profile['id']);
                } catch (\Throwable $e) {
                    Response::logError($e);
                }
            }
            $receipt['auto_matched_profile'] = true;
            $receipt['source_name'] = (string) $sourceName;
            $receipt['ai_used'] = false;
            $receipt['import_profile_id'] = !empty($profile['id']) ? (int) $profile['id'] : null;
            $receipt['source_deleted'] = (bool) !is_file($tmpFilePath);
            $receipt['profile_label'] = sprintf('%s · %s · 0 AI-tokens', (string) $sourceName, (string) ($profile['target_domain'] ?? 'BANK_TRANSACTIONS'));
            return $receipt;
        }

        // Pausa i krypterad staging-session (TTL 24h) — originalfilen på disk är redan raderad
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', time() + (self::STAGING_TTL_HOURS * 3600));

        $proposedMeta = [
            'profile'                      => $profile,
            'match_type'                   => $match['match_type'],
            'confidence_pct'               => $confidencePct,
            'uncertainties'                => $uncertainties,
            'suggested_account_category'   => $suggestedAccountCategory,
            'requires_format_step'         => $requiresFormatConfirmation,
            'requires_account_step'        => ($acctEval['unknown_accounts'] !== [] || $acctEval['needs_default_account']),
            'requires_type_step'           => ($unknownTypeSuggestions !== []),
            'unknown_transaction_types'    => $unknownTypeNames,
            'unknown_type_suggestions'     => $unknownTypeSuggestions,
            'paired_issue_duplicates'      => $pairedIssueDuplicates,
            'ai_error'                     => $aiError,
            'ai_usage'                     => $aiUsage,
        ];

        $encryptedPayload = $this->crypto->encryptJsonPayload($familyId, [
            'extracted'         => $extracted,
            'detected_accounts' => $resolvedParse['detected_accounts'],
        ], 'import_staging');

        $pdo = $this->db();
        $pdo->prepare(
            "INSERT INTO import_staging_sessions (
                token_hash, family_id, created_by_user_id, original_filename_clean,
                file_kind, proposed_profile_json, payload_enc, gate_reasons_json,
                status, expires_at
             ) VALUES (
                :th, :fid, :uid, :fname,
                :fk, :pjson, :penc, :reasons,
                'AWAITING_CONFIRMATION', :exp
             )"
        )->execute([
            ':th'      => $tokenHash,
            ':fid'     => $familyId,
            ':uid'     => $ctx->userId,
            ':fname'   => $extracted['filename_clean'],
            ':fk'      => $extracted['file_kind'],
            ':pjson'   => json_encode($proposedMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            ':penc'    => $encryptedPayload,
            ':reasons' => json_encode(array_values(array_unique($gateReasons)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
            ':exp'     => $expiresAt,
        ]);

        $sessionId = (int) $pdo->lastInsertId();

        $canConfirm = $ctx->isFamilyAdmin() || !$requiresFormatConfirmation;
        $memberPensionOnlyMode = !$ctx->isFamilyAdmin();

        return [
            'status'                     => 'NEEDS_CONFIRMATION',
            'staging_session_id'         => $sessionId,
            'staging_token'              => $rawToken,
            'can_confirm'                => $canConfirm,
            'member_pension_only_mode'   => $memberPensionOnlyMode,
            'current_user_id'            => $ctx->userId,
            'family_members'             => $this->visibility->listActiveFamilyMembers($familyId),
            'rb_message'                 => $ctx->isFamilyAdmin()
                ? null
                : ($requiresFormatConfirmation
                    ? 'Nytt filformat kräver bekräftelse av Familjeadministratör innan import.'
                    : 'Som familjemedlem kan du importera och skapa dina egna privata pensionskonton (PENSION). Delade familjekonton kräver Familjeadministratör.'),
            'filename'                   => $extracted['filename_clean'],
            'file_kind'                  => $extracted['file_kind'],
            'source_deleted'             => !is_file($tmpFilePath),
            'match_type'                 => $match['match_type'],
            'confidence_pct'             => $confidencePct,
            'uncertainties'              => $uncertainties,
            'gate_reasons'               => array_values(array_unique($gateReasons)),
            'requires_format_step'       => $requiresFormatConfirmation,
            'requires_account_step'      => ($acctEval['unknown_accounts'] !== [] || $acctEval['needs_default_account']),
            'needs_default_account'      => $acctEval['needs_default_account'],
            'suggested_account_category' => $suggestedAccountCategory,
            'profile'                    => $profile,
            'available_headers'          => ImportProfileMatcher::extractHeadersAtRow($extracted['rows'], (int) ($profile['profile_json']['header_row_index'] ?? 0)),
            'raw_header_candidates'      => $this->buildHeaderCandidates($extracted['rows']),
            'preview_rows'               => $this->buildPreviewRows($resolvedParse['rows']),
            'parse_stats'                => [
                'valid_count'        => $resolvedParse['valid_count'],
                'invalid_count'      => $resolvedParse['invalid_count'],
                'ignored_count'      => $resolvedParse['ignored_count'],
                'ignored_info_count' => (int) ($resolvedParse['ignored_info_count'] ?? 0),
                'total_data_rows'    => $resolvedParse['total_data_rows'],
                'validity_pct'       => $resolvedParse['validity_pct'],
            ],
            'unknown_transaction_types'  => $unknownTypeNames,
            'unknown_type_suggestions'   => $unknownTypeSuggestions,
            'primitive_options'          => ImportPrimitiveRegistry::getUiOptions(),
            'paired_issue_duplicates'    => $pairedIssueDuplicates,
            'requires_type_step'         => ($unknownTypeSuggestions !== []),
            'unknown_accounts'           => $this->stripRawIdentifiers($acctEval['unknown_accounts'], $ctx->userId),
            'known_accounts_count'       => count($acctEval['known_accounts']),
            'ignored_rows_count'         => $resolvedParse['ignored_count'],
            'family_accounts'            => $this->loadFamilyAccountsForUi($familyId, $ctx->userId, $ctx->isFamilyAdmin()),
            'snapshot_date_resolved'     => $resolvedParse['snapshot_date_resolved'],
            'expires_at'                 => $expiresAt,
            'ai_error'                   => $aiError,
        ];
    }

    /**
     * Live-förhandsvisning (5 rader) mot krypterad staging-session utan skrivning till DB.
     *
     * @param array<string, mixed> $adjustedProfile
     * @return array<string, mixed>
     */
    public function previewStagingSession(
        TenantContext $ctx,
        string $stagingToken,
        array $adjustedProfile
    ): array {
        $familyId = $ctx->requireFamilyId();
        $session = $this->loadActiveSession($familyId, $stagingToken);
        $payload = $this->crypto->decryptJsonPayload($familyId, (string) $session['payload_enc'], 'import_staging');
        $proposedMeta = is_array($session['proposed_profile_json']) ? $session['proposed_profile_json'] : [];

        if (($proposedMeta['extraction_mode'] ?? '') === 'AI_DOCUMENT') {
            return $this->previewAiDocumentSession($familyId, $proposedMeta, $payload, $adjustedProfile, $ctx->userId, $ctx->isFamilyAdmin());
        }

        $extracted = $payload['extracted'];
        $baseProfile = is_array($proposedMeta['profile'] ?? null) ? $proposedMeta['profile'] : [];

        $mergedProfile = $this->mergeAdjustedProfile($baseProfile, $adjustedProfile, $extracted);
        $sourceName = (string) ($mergedProfile['source_name'] ?? 'Okänd källa');
        $targetDomain = (string) ($mergedProfile['target_domain'] ?? 'BANK_TRANSACTIONS');
        $fallbackAcctId = isset($mergedProfile['default_account_id']) && (int) $mergedProfile['default_account_id'] > 0
            ? (int) $mergedProfile['default_account_id']
            : null;
        $overrideSnapDate = isset($adjustedProfile['snapshot_date']) ? (string) $adjustedProfile['snapshot_date'] : null;
        $overrideTypeMap = is_array($adjustedProfile['transaction_type_mappings'] ?? null)
            ? $adjustedProfile['transaction_type_mappings']
            : [];
        // Inkludera sparade AI-förslag för ev. okända typer som användaren ännu inte ändrat
        $aiSugMap = is_array($proposedMeta['unknown_type_suggestions'] ?? null)
            ? $proposedMeta['unknown_type_suggestions']
            : [];
        $effectiveTypeOverrides = [];
        foreach ($aiSugMap as $sug) {
            if (is_array($sug) && isset($sug['raw_type_normalized'], $sug['suggested_primitive'])) {
                $effectiveTypeOverrides[(string) $sug['raw_type_normalized']] = (string) $sug['suggested_primitive'];
            }
        }
        foreach ($overrideTypeMap as $k => $v) {
            if (is_string($k) && is_string($v) && trim($v) !== '') {
                $effectiveTypeOverrides[ImportPrimitiveRegistry::normalizeRawType($k)] = $v;
            }
        }
        $dedupPaired = array_key_exists('deduplicate_paired_issue_qty', $adjustedProfile)
            ? !empty($adjustedProfile['deduplicate_paired_issue_qty'])
            : null;

        $preParse = $this->dispatcher->parseWithProfile($familyId, $extracted, $mergedProfile, [], $fallbackAcctId, $overrideSnapDate, $effectiveTypeOverrides, $dedupPaired);
        $acctEval = $this->evaluateAccounts($familyId, $sourceName, $preParse['detected_accounts'], $mergedProfile, $fallbackAcctId, $ctx->userId, $targetDomain, $ctx->isFamilyAdmin());
        $parsed = $this->dispatcher->parseWithProfile($familyId, $extracted, $mergedProfile, $acctEval['resolution_map'], $acctEval['default_account_id'], $overrideSnapDate, $effectiveTypeOverrides, $dedupPaired);

        $headerIdx = (int) ($mergedProfile['profile_json']['header_row_index'] ?? 0);
        $pairedInfo = is_array($parsed['paired_issue_duplicates'] ?? null)
            ? $parsed['paired_issue_duplicates']
            : ['count' => 0, 'samples' => [], 'deduplicate_active' => true];
        $pairedInfo['deduplicate_paired_issue_qty'] = (bool) ($pairedInfo['deduplicate_active'] ?? true);

        return [
            'profile'                   => $mergedProfile,
            'available_headers'         => ImportProfileMatcher::extractHeadersAtRow($extracted['rows'], $headerIdx),
            'preview_rows'              => $this->buildPreviewRows($parsed['rows']),
            'parse_stats'               => [
                'valid_count'        => $parsed['valid_count'],
                'invalid_count'      => $parsed['invalid_count'],
                'ignored_count'      => $parsed['ignored_count'],
                'ignored_info_count' => (int) ($parsed['ignored_info_count'] ?? 0),
                'total_data_rows'    => $parsed['total_data_rows'],
                'validity_pct'       => $parsed['validity_pct'],
            ],
            'unknown_transaction_types' => $parsed['unknown_transaction_types'],
            'unknown_type_suggestions'  => $aiSugMap,
            'primitive_options'         => ImportPrimitiveRegistry::getUiOptions(),
            'paired_issue_duplicates'   => $pairedInfo,
            'unknown_accounts'          => $this->stripRawIdentifiers($acctEval['unknown_accounts'], $ctx->userId),
            'needs_default_account'     => $acctEval['needs_default_account'],
            'snapshot_date_resolved'    => $parsed['snapshot_date_resolved'],
        ];
    }

    /**
     * Bekräftar staging-session (kräver FAMILY_ADMIN): sparar profil, verkställer kontobeslut
     * och kör CanonicalImportDispatcher.
     *
     * @param array<string, mixed> $confirmPayload
     * @return array<string, mixed>
     */
    public function confirmStagingSession(
        TenantContext $ctx,
        string $stagingToken,
        array $confirmPayload
    ): array {
        $familyId = $ctx->requireFamilyId();
        $session = $this->loadActiveSession($familyId, $stagingToken);
        $payload = $this->crypto->decryptJsonPayload($familyId, (string) $session['payload_enc'], 'import_staging');
        $proposedMeta = is_array($session['proposed_profile_json']) ? $session['proposed_profile_json'] : [];

        if (($proposedMeta['extraction_mode'] ?? '') === 'AI_DOCUMENT') {
            return $this->confirmAiDocumentSession($ctx, $session, $proposedMeta, $payload, $confirmPayload);
        }

        $isAdmin = $ctx->isFamilyAdmin();
        if (!$isAdmin && !empty($proposedMeta['requires_format_step'])) {
            throw new RuntimeException('Endast Familjeadministratör kan bekräfta nya formatprofiler.', 403);
        }
        if (!$isAdmin && (!empty($confirmPayload['save_profile']) || !empty($confirmPayload['save_default_account']))) {
            throw new RuntimeException('Endast Familjeadministratör kan spara formatprofiler eller standardkonton.', 403);
        }

        $extracted = $payload['extracted'];
        $baseProfile = is_array($proposedMeta['profile'] ?? null) ? $proposedMeta['profile'] : [];

        $adjustedProfile = $isAdmin && is_array($confirmPayload['profile'] ?? null) ? $confirmPayload['profile'] : [];
        $profile = $this->mergeAdjustedProfile($baseProfile, $adjustedProfile, $extracted);
        $sourceName = (string) ($profile['source_name'] ?? 'Okänd källa');
        $targetDomain = (string) ($profile['target_domain'] ?? 'BANK_TRANSACTIONS');
        $overrideSnapDate = isset($confirmPayload['snapshot_date']) ? (string) $confirmPayload['snapshot_date'] : null;

        // Spara & validera ev. transaktionstypsmappningar från UI (endast FAMILY_ADMIN)
        $txTypeMappings = $isAdmin && is_array($confirmPayload['transaction_type_mappings'] ?? null)
            ? $confirmPayload['transaction_type_mappings']
            : [];
        $dedupPairedCommit = array_key_exists('deduplicate_paired_issue_qty', $confirmPayload)
            ? !empty($confirmPayload['deduplicate_paired_issue_qty'])
            : (isset($profile['deduplicate_paired_issue_qty']) ? !empty($profile['deduplicate_paired_issue_qty']) : true);
        $profile['deduplicate_paired_issue_qty'] = $dedupPairedCommit;
        $profile['profile_json']['parsing_rules']['deduplicate_paired_issue_qty'] = $dedupPairedCommit;

        $normalizedOverrideMap = [];
        $aiSugByNorm = [];
        foreach (($proposedMeta['unknown_type_suggestions'] ?? []) as $sug) {
            if (is_array($sug) && isset($sug['raw_type_normalized'])) {
                $aiSugByNorm[(string) $sug['raw_type_normalized']] = $sug;
            }
        }
        $mappingsToPersistInNewTable = [];
        foreach ($txTypeMappings as $rawKey => $chosenVal) {
            if (!is_string($rawKey) || !is_string($chosenVal)) {
                continue;
            }
            $normKey = ImportPrimitiveRegistry::normalizeRawType($rawKey);
            $prim = ImportPrimitiveRegistry::toPrimitive($chosenVal);
            if ($normKey === '' || $prim === null) {
                continue;
            }
            $normalizedOverrideMap[$normKey] = $prim;
            $sugMeta = $aiSugByNorm[$normKey] ?? null;
            $isAiConfirmed = $sugMeta !== null && strtoupper((string) ($sugMeta['suggested_primitive'] ?? '')) === $prim;
            $mappingsToPersistInNewTable[] = [
                'raw_type_sample' => $sugMeta !== null ? (string) ($sugMeta['raw_type'] ?? $rawKey) : $rawKey,
                'primitive_code'  => $prim,
                'source'          => $isAiConfirmed ? 'AI_CONFIRMED' : 'USER_MANUAL',
                'confidence'      => $isAiConfirmed ? (int) ($sugMeta['confidence'] ?? 90) : 100,
                'ai_reason'       => $isAiConfirmed ? (string) ($sugMeta['ai_reason'] ?? '') : 'Manuellt vald av användaren vid import',
            ];
        }

        if ($txTypeMappings !== []) {
            $this->persistTransactionTypeMappings($familyId, $sourceName, $txTypeMappings);
            $existingMap = is_array($profile['profile_json']['value_mappings']['transaction_type'] ?? null)
                ? $profile['profile_json']['value_mappings']['transaction_type']
                : [];
            $profile['profile_json']['value_mappings']['transaction_type'] = array_merge($existingMap, $normalizedOverrideMap);
        }

        // Kontrollera att inga okända transaktionstyper kvarstår oklassificerade
        if ($targetDomain === 'INVESTMENT_TRANSACTIONS' && $aiSugByNorm !== []) {
            $missingTypes = [];
            foreach ($aiSugByNorm as $normK => $sugMeta) {
                if (!isset($normalizedOverrideMap[$normK])) {
                    $missingTypes[] = (string) ($sugMeta['raw_type'] ?? $normK);
                }
            }
            if ($missingTypes !== []) {
                throw new RuntimeException(
                    'Importen stoppades: följande okända transaktionstyper saknar vald primitiv: ' . implode(', ', $missingTypes) . '.',
                    422
                );
            }
        }

        $fallbackAcctId = isset($confirmPayload['default_account_id']) && (int) $confirmPayload['default_account_id'] > 0
            ? (int) $confirmPayload['default_account_id']
            : (isset($profile['default_account_id']) && (int) $profile['default_account_id'] > 0 ? (int) $profile['default_account_id'] : null);

        if ($fallbackAcctId !== null) {
            $this->assertImportTargetAccountAllowed($ctx, $fallbackAcctId, 'Valt målkonto tillhör inte din familj.');
        }

        // Hämta råa kontoidentifierare från den krypterade staging-sessionen
        $preParse = $this->dispatcher->parseWithProfile($familyId, $extracted, $profile, [], $fallbackAcctId, $overrideSnapDate, $normalizedOverrideMap, $dedupPairedCommit);
        $rawAcctByBidx = [];
        foreach ($preParse['detected_accounts'] as $da) {
            $rawAcctByBidx[$da['bidx']] = $da;
        }

        // Verkställ kontobeslut (LINK_EXISTING / CREATE_NEW / IGNORE_PERMANENT) med strikt pensions-RBAC
        $accountDecisions = is_array($confirmPayload['account_decisions'] ?? null) ? $confirmPayload['account_decisions'] : [];
        $explicitResolutionMap = $this->applyAccountDecisions($ctx, $familyId, $sourceName, $accountDecisions, $rawAcctByBidx);

        // Förbered profilmetadata för ev. sparning (sparas först EFTER giltighetskontroll!)
        $saveProfile = $isAdmin && !empty($confirmPayload['save_profile']);
        $saveDefaultAccount = $isAdmin && !empty($confirmPayload['save_default_account']);
        $headerIdx = (int) ($profile['profile_json']['header_row_index'] ?? 0);
        $actualHeaders = ImportProfileMatcher::extractHeadersAtRow($extracted['rows'], $headerIdx);
        $profile['profile_json']['expected_headers'] = $actualHeaders;
        $profile['profile_json']['parsing_rules'] = is_array($profile['profile_json']['parsing_rules'] ?? null)
            ? $profile['profile_json']['parsing_rules']
            : [];
        $profile['profile_json']['parsing_rules']['data_start_row_index'] = $headerIdx + 1;
        $profile['format_fingerprint'] = ImportProfileMatcher::computeFingerprint(
            (string) $extracted['file_kind'],
            $actualHeaders,
            (string) ($profile['profile_json']['structure_marker'] ?? '')
        );

        if ($saveDefaultAccount && $fallbackAcctId !== null) {
            $profile['default_account_id'] = $fallbackAcctId;
        }

        // Utvärdera slutlig kontoresolution och kör minnesparsning innan sparning/commit
        $acctEval = $this->evaluateAccounts($familyId, $sourceName, $preParse['detected_accounts'], $profile, $fallbackAcctId, $ctx->userId, $targetDomain, $ctx->isFamilyAdmin());
        $finalResMap = array_merge($acctEval['resolution_map'], $explicitResolutionMap);

        // För FAMILY_MEMBER: tillåt slutlig import enbart till egna PENSION-konton (eller ignorerade rader)
        if (!$isAdmin) {
            foreach ($finalResMap as $mappedAid) {
                if ((int) $mappedAid > 0) {
                    $this->assertMemberOwnsPensionAccount($ctx, (int) $mappedAid);
                }
            }
        }

        $finalParse = $this->dispatcher->parseWithProfile(
            $familyId,
            $extracted,
            $profile,
            $finalResMap,
            $fallbackAcctId ?? $acctEval['default_account_id'],
            $overrideSnapDate,
            $normalizedOverrideMap,
            $dedupPairedCommit
        );

        $finalNonIgnored = $finalParse['valid_count'] + $finalParse['invalid_count'];
        if ($finalParse['valid_count'] === 0 && $finalParse['invalid_count'] > 0) {
            throw new RuntimeException(
                'Importen stoppades: 0 giltiga rader kunde tolkas med aktuell kolumnmappning. Kontrollera kolumnmappningen eller kör "Analysera format med AI" i Steg A.',
                422
            );
        }

        $effectiveFallbackAcctId = $fallbackAcctId ?? $acctEval['default_account_id'];
        $unresolvedValidRows = 0;
        $unresolvedLabels = [];
        foreach ($finalParse['rows'] as $fRow) {
            if (!empty($fRow['ignored']) || empty($fRow['valid'])) {
                continue;
            }
            $rowAcctId = isset($fRow['account_id']) && (int) $fRow['account_id'] > 0
                ? (int) $fRow['account_id']
                : ($effectiveFallbackAcctId !== null ? (int) $effectiveFallbackAcctId : 0);
            if ($rowAcctId <= 0) {
                $unresolvedValidRows++;
                $lbl = trim((string) ($fRow['account_label_masked'] ?? ''));
                if ($lbl !== '') {
                    $unresolvedLabels[$lbl] = $lbl;
                }
            }
        }
        if ($unresolvedValidRows > 0) {
            $detailSuffix = $unresolvedLabels !== []
                ? ' Saknade konton: ' . implode(', ', array_slice(array_values($unresolvedLabels), 0, 8)) . '.'
                : ' (Inga konton detekterades i filen — kontrollera kontokolumnen i Steg A.)';
            throw new RuntimeException(
                sprintf(
                    'Importen stoppades: %d giltiga rader saknar kopplat målkonto. Gå till Steg B och välj eller skapa konto för samtliga konton i filen.%s',
                    $unresolvedValidRows,
                    $detailSuffix
                ),
                422
            );
        }

        $profileIsVerified = $finalNonIgnored === 0 || $finalParse['validity_pct'] >= 95;
        if ($saveProfile && $profileIsVerified) {
            $saved = $this->matcher->saveProfile($ctx, [
                'source_name'        => $sourceName,
                'file_kind'          => (string) $extracted['file_kind'],
                'target_domain'      => $targetDomain,
                'format_fingerprint' => $profile['format_fingerprint'],
                'profile_json'       => $profile['profile_json'],
                'default_account_id' => $saveDefaultAccount ? $fallbackAcctId : null,
                'is_verified'        => true,
            ], false);
            if (!empty($saved['id'])) {
                $profile['id'] = (int) $saved['id'];
                if (\MinEkonomi\Services\Investments\CorporateActionEngine::hasColumn($this->db(), 'import_profiles', 'deduplicate_paired_issue_qty')) {
                    $this->db()->prepare('UPDATE import_profiles SET deduplicate_paired_issue_qty = :d WHERE id = :id')
                        ->execute([':d' => $dedupPairedCommit ? 1 : 0, ':id' => (int) $saved['id']]);
                }
            }
        } else {
            $saveProfile = false;
        }

        // Spara bekräftade typmappningar i självlärande `import_type_mappings` (familj + profil)
        if ($isAdmin && $mappingsToPersistInNewTable !== []) {
            $targetProfileId = !empty($profile['id']) ? (int) $profile['id'] : null;
            // Spara inte in i global profil om en familj bara använder den globala mallen — bind till familjen!
            ImportPrimitiveRegistry::saveMappings($this->db(), $familyId, $targetProfileId, $mappingsToPersistInNewTable);
        }

        $receipt = $this->dispatcher->dispatch($ctx, $finalParse, $profile, [
            'filename'             => (string) $session['original_filename_clean'],
            'file_hash_sha256'     => $extracted['file_hash_sha256'] ?? null,
            'account_id'           => $fallbackAcctId ?? $acctEval['default_account_id'],
            'closing_balance_sek'  => $finalParse['closing_balance_sek'] ?? null,
            'closing_balance_date' => $finalParse['closing_balance_date'] ?? null,
        ]);

        if (!empty($profile['id'])) {
            try {
                $this->matcher->touchLastUsed((int) $profile['id']);
            } catch (\Throwable $e) {
                Response::logError($e);
            }
        }

        // Markera staging-session som COMMITTED och töm krypterad payload + ev. källdokument
        $this->finalizeStagingSession((int) $session['id'], $familyId, 'COMMITTED');

        $receipt['status'] = (string) ($receipt['status'] ?? 'COMMITTED');
        $receipt['source_name'] = (string) $sourceName;
        $receipt['profile_saved'] = (bool) $saveProfile;
        $receipt['import_profile_id'] = !empty($profile['id']) ? (int) $profile['id'] : null;

        return $receipt;
    }

    /**
     * Kör om AI-formatanalys (`analyze_import_format`) på en aktiv tabell-staging-session
     * (endast FAMILY_ADMIN) och uppdaterar staging-sessionen i databasen.
     *
     * @return array<string, mixed>
     */
    public function reanalyzeStagingSessionWithAi(TenantContext $ctx, string $stagingToken): array
    {
        if (!$ctx->isFamilyAdmin()) {
            throw new RuntimeException('Endast Familjeadministratör kan köra om AI-formatanalys.', 403);
        }

        $familyId = $ctx->requireFamilyId();
        $session = $this->loadActiveSession($familyId, $stagingToken);
        $payload = $this->crypto->decryptJsonPayload($familyId, (string) $session['payload_enc'], 'import_staging');
        $proposedMeta = is_array($session['proposed_profile_json']) ? $session['proposed_profile_json'] : [];

        if (($proposedMeta['extraction_mode'] ?? '') === 'AI_DOCUMENT') {
            throw new RuntimeException('AI-dokumentextraktion (Spår 2) använder inte tabellformatanalys.', 422);
        }

        $extracted = is_array($payload['extracted'] ?? null) ? $payload['extracted'] : [];
        $existingHint = is_array($proposedMeta['profile'] ?? null) ? $proposedMeta['profile'] : null;

        $validityEvaluator = $this->buildValidityEvaluator($familyId, $extracted);
        $analysis = $this->analyzer->analyze($ctx, $extracted, $existingHint, $validityEvaluator);
        $gateReasons = ['Manuell AI-formatanalys körd från Universal Pre-Import Gate.'];
        $aiError = null;
        $aiUsage = $analysis['usage'] ?? null;
        $confidencePct = 0;
        $uncertainties = [];
        $suggestedAccountCategory = (string) ($proposedMeta['suggested_account_category'] ?? 'LIQUID_BANK');

        if ($analysis['success'] && is_array($analysis['proposal'])) {
            $prop = $analysis['proposal'];
            $confidencePct = (int) ($prop['confidence_pct'] ?? 50);
            $uncertainties = is_array($prop['uncertainties'] ?? null) ? $prop['uncertainties'] : [];
            $suggestedAccountCategory = (string) ($prop['suggested_account_category'] ?? $suggestedAccountCategory);
            $profile = [
                'id'                 => null,
                'family_id'          => $familyId,
                'source_name'        => (string) ($prop['source_name'] ?? ($existingHint['source_name'] ?? 'Okänd källa')),
                'file_kind'          => (string) ($extracted['file_kind'] ?? 'CSV'),
                'target_domain'      => (string) ($prop['target_domain'] ?? ($existingHint['target_domain'] ?? 'BANK_TRANSACTIONS')),
                'format_fingerprint' => ImportProfileMatcher::computeFingerprint(
                    (string) ($extracted['file_kind'] ?? 'CSV'),
                    $prop['profile_json']['expected_headers'] ?? []
                ),
                'profile_json'       => $prop['profile_json'],
                'default_account_id' => $existingHint['default_account_id'] ?? null,
                'is_verified'        => false,
            ];
            foreach ($uncertainties as $u) {
                $gateReasons[] = 'AI-osäkerhet: ' . $u;
            }
        } else {
            $aiError = $analysis['error'] ?? 'AI-formatanalys misslyckades.';
            $profile = $existingHint ?? [];
            $gateReasons[] = 'AI-formatanalys kunde inte köras (' . $aiError . ').';
        }

        $sourceName = (string) ($profile['source_name'] ?? 'Okänd källa');
        $targetDomain = (string) ($profile['target_domain'] ?? 'BANK_TRANSACTIONS');
        $fallbackAcctId = isset($profile['default_account_id']) && (int) $profile['default_account_id'] > 0
            ? (int) $profile['default_account_id']
            : null;

        $preParse = $this->dispatcher->parseWithProfile($familyId, $extracted, $profile, [], $fallbackAcctId);
        $acctEval = $this->evaluateAccounts($familyId, $sourceName, $preParse['detected_accounts'], $profile, $fallbackAcctId, $ctx->userId, $targetDomain, $ctx->isFamilyAdmin());
        $resolvedParse = $this->dispatcher->parseWithProfile(
            $familyId,
            $extracted,
            $profile,
            $acctEval['resolution_map'],
            $acctEval['default_account_id']
        );

        $proposedMeta['profile'] = $profile;
        $proposedMeta['confidence_pct'] = $confidencePct;
        $proposedMeta['uncertainties'] = $uncertainties;
        $proposedMeta['suggested_account_category'] = $suggestedAccountCategory;
        $proposedMeta['requires_format_step'] = true;
        $proposedMeta['requires_account_step'] = ($acctEval['unknown_accounts'] !== [] || $acctEval['needs_default_account']);
        $proposedMeta['unknown_transaction_types'] = $resolvedParse['unknown_transaction_types'];
        $proposedMeta['ai_error'] = $aiError;
        $proposedMeta['ai_usage'] = $aiUsage;

        $this->db()->prepare(
            'UPDATE import_staging_sessions
             SET proposed_profile_json = :pjson, gate_reasons_json = :reasons
             WHERE id = :id AND family_id = :fid'
        )->execute([
            ':pjson'   => json_encode($proposedMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            ':reasons' => json_encode(array_values(array_unique($gateReasons)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
            ':id'      => (int) $session['id'],
            ':fid'     => $familyId,
        ]);

        $headerIdx = (int) ($profile['profile_json']['header_row_index'] ?? 0);

        return [
            'profile'                   => $profile,
            'confidence_pct'            => $confidencePct,
            'uncertainties'             => $uncertainties,
            'gate_reasons'              => array_values(array_unique($gateReasons)),
            'available_headers'         => ImportProfileMatcher::extractHeadersAtRow($extracted['rows'] ?? [], $headerIdx),
            'preview_rows'              => $this->buildPreviewRows($resolvedParse['rows']),
            'parse_stats'               => [
                'valid_count'     => $resolvedParse['valid_count'],
                'invalid_count'   => $resolvedParse['invalid_count'],
                'ignored_count'   => $resolvedParse['ignored_count'],
                'total_data_rows' => $resolvedParse['total_data_rows'],
                'validity_pct'    => $resolvedParse['validity_pct'],
            ],
            'unknown_transaction_types' => $resolvedParse['unknown_transaction_types'],
            'unknown_accounts'          => $this->stripRawIdentifiers($acctEval['unknown_accounts'], $ctx->userId),
            'needs_default_account'     => $acctEval['needs_default_account'],
            'snapshot_date_resolved'    => $resolvedParse['snapshot_date_resolved'],
            'ai_error'                  => $aiError,
            'ai_usage'                  => $aiUsage,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelStagingSession(TenantContext $ctx, string $stagingToken): array
    {
        $familyId = $ctx->requireFamilyId();
        $session = $this->loadActiveSession($familyId, $stagingToken);

        $this->finalizeStagingSession((int) $session['id'], $familyId, 'CANCELLED');

        return [
            'status'             => 'CANCELLED',
            'staging_session_id' => (int) $session['id'],
        ];
    }

    /**
     * Avbryter en väntande staging-session via session-ID (för direkt rensning i /import).
     *
     * @return array<string, mixed>
     */
    public function cancelStagingSessionById(TenantContext $ctx, int $sessionId): array
    {
        $familyId = $ctx->requireFamilyId();
        if ($sessionId <= 0) {
            throw new InvalidArgumentException('Ogiltigt session-ID.');
        }

        $stmt = $this->db()->prepare(
            'SELECT id, family_id, created_by_user_id, status
             FROM import_staging_sessions
             WHERE id = :id AND family_id = :fid
             LIMIT 1'
        );
        $stmt->execute([':id' => $sessionId, ':fid' => $familyId]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            throw new RuntimeException('Import-sessionen hittades inte eller tillhör inte din familj.', 422);
        }
        if (!$ctx->isFamilyAdmin() && (int) ($row['created_by_user_id'] ?? 0) !== $ctx->userId) {
            throw new RuntimeException('Du kan endast avbryta dina egna väntande importsessioner.', 403);
        }

        $this->finalizeStagingSession($sessionId, $familyId, 'CANCELLED');

        return [
            'status'             => 'CANCELLED',
            'staging_session_id' => $sessionId,
        ];
    }

    /**
     * Återupptar en väntande staging-session i Universal Pre-Import Gate genom att rotera
     * en ny `staging_token` och bygga upp granskningspayloaden ur krypterad staging.
     *
     * @return array<string, mixed>
     */
    public function resumeStagingSessionById(TenantContext $ctx, int $sessionId): array
    {
        $familyId = $ctx->requireFamilyId();
        if ($sessionId <= 0) {
            throw new InvalidArgumentException('Ogiltigt session-ID.');
        }

        $pdo = $this->db();
        $hasSourceDocCol = CorporateActionEngine::hasColumn($pdo, 'import_staging_sessions', 'source_document_enc');
        $hasMatchedProfCol = CorporateActionEngine::hasColumn($pdo, 'import_staging_sessions', 'matched_profile_id');
        $extraCols = ($hasMatchedProfCol ? ', matched_profile_id' : ', NULL AS matched_profile_id')
            . ($hasSourceDocCol ? ', source_document_enc' : ', NULL AS source_document_enc');

        $stmt = $pdo->prepare(
            "SELECT id, family_id, created_by_user_id, original_filename_clean, file_kind,
                    proposed_profile_json, payload_enc, gate_reasons_json, status, expires_at{$extraCols}
             FROM import_staging_sessions
             WHERE id = :id AND family_id = :fid
             LIMIT 1"
        );
        $stmt->execute([':id' => $sessionId, ':fid' => $familyId]);
        $session = $stmt->fetch();

        if (!is_array($session)) {
            throw new RuntimeException('Import-sessionen hittades inte eller tillhör inte din familj.', 422);
        }
        if ((string) $session['status'] !== 'AWAITING_CONFIRMATION') {
            throw new RuntimeException('Import-sessionen är redan slutförd, avbruten eller har löpt ut.', 422);
        }
        if ((string) $session['expires_at'] < date('Y-m-d H:i:s')) {
            $this->finalizeStagingSession($sessionId, $familyId, 'EXPIRED');
            throw new RuntimeException('Import-sessionen har löpt ut och har rensats. Ladda upp filen igen.', 422);
        }
        if (!$ctx->isFamilyAdmin() && (int) ($session['created_by_user_id'] ?? 0) !== $ctx->userId) {
            throw new RuntimeException('Du har inte behörighet att återuppta denna importsession.', 403);
        }

        $proposedMeta = is_string($session['proposed_profile_json'])
            ? (json_decode($session['proposed_profile_json'], true) ?: [])
            : (is_array($session['proposed_profile_json']) ? $session['proposed_profile_json'] : []);
        $gateReasons = is_string($session['gate_reasons_json'])
            ? (json_decode($session['gate_reasons_json'], true) ?: [])
            : (is_array($session['gate_reasons_json']) ? $session['gate_reasons_json'] : []);
        $payload = $this->crypto->decryptJsonPayload($familyId, (string) $session['payload_enc'], 'import_staging');

        $newRawToken = bin2hex(random_bytes(32));
        $newTokenHash = hash('sha256', $newRawToken);
        $this->db()->prepare(
            'UPDATE import_staging_sessions SET token_hash = :th WHERE id = :id AND family_id = :fid'
        )->execute([
            ':th'  => $newTokenHash,
            ':id'  => $sessionId,
            ':fid' => $familyId,
        ]);

        if (($proposedMeta['extraction_mode'] ?? '') === 'AI_DOCUMENT') {
            $sourceName = (string) ($proposedMeta['source_name'] ?? 'Okänd källa');
            $targetDomain = (string) ($proposedMeta['target_domain'] ?? 'BANK_TRANSACTIONS');
            $suggestedCategory = (string) ($proposedMeta['suggested_account_category'] ?? 'LIQUID_BANK');
            $docAcctId = isset($payload['document_account_identifier']) && is_string($payload['document_account_identifier'])
                ? $payload['document_account_identifier']
                : null;
            $docAcctName = isset($payload['document_account_name']) && is_string($payload['document_account_name'])
                ? $payload['document_account_name']
                : null;
            $rows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];
            $pensionAccounts = is_array($payload['pension_accounts'] ?? null) ? $payload['pension_accounts'] : [];
            $documentTotalSek = $payload['document_total_sek'] ?? ($proposedMeta['document_total_sek'] ?? null);

            if ($targetDomain === 'PENSION_SNAPSHOT') {
                $balanceCheck = AiDocumentExtractor::verifyPensionSnapshot($pensionAccounts, is_scalar($documentTotalSek) ? (string) $documentTotalSek : null);
                $acctEval = $this->evaluatePensionDocumentAccounts($familyId, $sourceName, $pensionAccounts, $ctx->userId, $ctx->isFamilyAdmin());
                $parseStats = self::computePensionAccountStats($pensionAccounts);
            } else {
                $balanceCheck = AiDocumentExtractor::verifyRunningBalances($rows, $targetDomain);
                $acctEval = $this->evaluateAiDocumentAccounts($familyId, $sourceName, $rows, $docAcctId, $docAcctName, $suggestedCategory, $ctx->userId);
                $parseStats = self::computeAiRowStats($rows);
            }

            return $this->buildAiDocumentGateResponse(
                $ctx,
                $sessionId,
                $newRawToken,
                (string) $session['original_filename_clean'],
                (string) $session['file_kind'],
                (string) ($payload['mime_type'] ?? 'application/pdf'),
                $proposedMeta,
                $rows,
                $pensionAccounts,
                $balanceCheck,
                $parseStats,
                $acctEval,
                is_array($gateReasons) ? array_values($gateReasons) : [],
                (string) $session['expires_at'],
                true,
                '0.000000'
            );
        }

        // TABULAR_PROFILE
        $preview = $this->previewStagingSession($ctx, $newRawToken, []);
        $extracted = is_array($payload['extracted'] ?? null) ? $payload['extracted'] : ['rows' => []];
        $profile = is_array($preview['profile'] ?? null) ? $preview['profile'] : (is_array($proposedMeta['profile'] ?? null) ? $proposedMeta['profile'] : []);
        $targetDomain = (string) ($profile['target_domain'] ?? 'BANK_TRANSACTIONS');
        $requiresFormatConfirmation = !$ctx->isFamilyAdmin() ? !empty($proposedMeta['requires_format_step']) : true;
        $unknownTypeSuggestions = is_array($proposedMeta['unknown_type_suggestions'] ?? null) ? $proposedMeta['unknown_type_suggestions'] : [];
        $unknownAccounts = is_array($preview['unknown_accounts'] ?? null) ? $preview['unknown_accounts'] : [];
        $needsDefault = !empty($preview['needs_default_account']);

        return [
            'status'                     => 'NEEDS_CONFIRMATION',
            'extraction_mode'            => 'TABULAR_PROFILE',
            'staging_session_id'         => $sessionId,
            'staging_token'              => $newRawToken,
            'can_confirm'                => $ctx->isFamilyAdmin() || !$requiresFormatConfirmation,
            'member_pension_only_mode'   => !$ctx->isFamilyAdmin(),
            'current_user_id'            => $ctx->userId,
            'family_members'             => $this->visibility->listActiveFamilyMembers($familyId),
            'rb_message'                 => $ctx->isFamilyAdmin()
                ? null
                : ($requiresFormatConfirmation
                    ? 'Nytt filformat kräver bekräftelse av Familjeadministratör innan import.'
                    : 'Som familjemedlem kan du importera och skapa dina egna privata pensionskonton (PENSION). Delade familjekonton kräver Familjeadministratör.'),
            'filename'                   => (string) $session['original_filename_clean'],
            'file_kind'                  => (string) $session['file_kind'],
            'source_deleted'             => true,
            'match_type'                 => (string) ($proposedMeta['match_type'] ?? 'NEW_FORMAT'),
            'confidence_pct'             => (int) ($proposedMeta['confidence_pct'] ?? 0),
            'uncertainties'              => is_array($proposedMeta['uncertainties'] ?? null) ? $proposedMeta['uncertainties'] : [],
            'gate_reasons'               => is_array($gateReasons) ? array_values($gateReasons) : [],
            'requires_format_step'       => !empty($proposedMeta['requires_format_step']),
            'requires_account_step'      => ($unknownAccounts !== [] || $needsDefault),
            'needs_default_account'      => $needsDefault,
            'suggested_account_category' => self::defaultCategoryForDomain($targetDomain),
            'profile'                    => $profile,
            'available_headers'          => is_array($preview['available_headers'] ?? null) ? $preview['available_headers'] : [],
            'raw_header_candidates'      => $this->buildHeaderCandidates(is_array($extracted['rows'] ?? null) ? $extracted['rows'] : []),
            'preview_rows'               => is_array($preview['preview_rows'] ?? null) ? $preview['preview_rows'] : [],
            'parse_stats'                => is_array($preview['parse_stats'] ?? null) ? $preview['parse_stats'] : [],
            'unknown_transaction_types'  => is_array($proposedMeta['unknown_transaction_types'] ?? null) ? $proposedMeta['unknown_transaction_types'] : [],
            'unknown_type_suggestions'   => $unknownTypeSuggestions,
            'primitive_options'          => ImportPrimitiveRegistry::getUiOptions(),
            'paired_issue_duplicates'    => is_array($preview['paired_issue_duplicates'] ?? null) ? $preview['paired_issue_duplicates'] : ['count' => 0, 'samples' => [], 'deduplicate_active' => true],
            'requires_type_step'         => ($unknownTypeSuggestions !== []),
            'unknown_accounts'           => $unknownAccounts,
            'known_accounts_count'       => (int) ($preview['known_accounts_count'] ?? 0),
            'ignored_rows_count'         => (int) ($preview['ignored_rows_count'] ?? 0),
            'family_accounts'            => $this->loadFamilyAccountsForUi($familyId, $ctx->userId, $ctx->isFamilyAdmin()),
            'snapshot_date_resolved'     => $preview['snapshot_date_resolved'] ?? null,
            'expires_at'                 => (string) $session['expires_at'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPendingStagingSessions(int $familyId, ?int $userId = null, bool $isFamilyAdmin = true): array
    {
        $now = date('Y-m-d H:i:s');
        $sql = "SELECT id, original_filename_clean, file_kind, proposed_profile_json, gate_reasons_json,
                       status, expires_at, created_at
                FROM import_staging_sessions
                WHERE family_id = :fid AND status = 'AWAITING_CONFIRMATION'
                  AND expires_at > :now";
        $params = [':fid' => $familyId, ':now' => $now];

        if (!$isFamilyAdmin && $userId !== null && $userId > 0) {
            $sql .= ' AND created_by_user_id = :uid';
            $params[':uid'] = $userId;
        }
        $sql .= ' ORDER BY created_at DESC';

        $stmt = $this->db()->prepare($sql);
        $stmt->execute($params);

        return array_map(static function (array $r): array {
            $prop = is_string($r['proposed_profile_json']) ? json_decode($r['proposed_profile_json'], true) : null;
            $reasons = is_string($r['gate_reasons_json']) ? json_decode($r['gate_reasons_json'], true) : [];
            return [
                'id'              => (int) $r['id'],
                'filename'        => (string) $r['original_filename_clean'],
                'file_kind'       => (string) $r['file_kind'],
                'extraction_mode' => (string) ($prop['extraction_mode'] ?? 'TABULAR_PROFILE'),
                'source_name'     => (string) ($prop['source_name'] ?? $prop['profile']['source_name'] ?? 'Okänd källa'),
                'target_domain'   => (string) ($prop['target_domain'] ?? $prop['profile']['target_domain'] ?? ''),
                'gate_reasons'    => is_array($reasons) ? $reasons : [],
                'expires_at'      => (string) $r['expires_at'],
                'created_at'      => (string) $r['created_at'],
                'can_resume'      => true,
                'can_cancel'      => true,
            ];
        }, $stmt->fetchAll());
    }

    /**
     * @param list<array{bidx: string, label_masked: string, raw_identifier: string, row_count: int}> $detectedAccounts
     * @param array<string, mixed> $profile
     * @return array{
     *   resolution_map: array<string, int>,
     *   known_accounts: list<array<string, mixed>>,
     *   unknown_accounts: list<array<string, mixed>>,
     *   default_account_id: ?int,
     *   needs_default_account: bool
     * }
     */
    /**
     * Skapar en callback som utvärderar giltighetsgraden för ett AI-genererat profilförslag i minnet.
     *
     * @param array<string, mixed> $extracted
     */
    private function buildValidityEvaluator(int $familyId, array $extracted): callable
    {
        return function (array $proposal) use ($familyId, $extracted): array {
            $candProfile = [
                'source_name'   => (string) ($proposal['source_name'] ?? 'Okänd källa'),
                'target_domain' => (string) ($proposal['target_domain'] ?? 'BANK_TRANSACTIONS'),
                'profile_json'  => is_array($proposal['profile_json'] ?? null) ? $proposal['profile_json'] : [],
            ];
            $p = $this->dispatcher->parseWithProfile($familyId, $extracted, $candProfile, [], null);
            $sampleErrors = [];
            foreach ($p['rows'] as $pr) {
                if (empty($pr['ignored']) && empty($pr['valid']) && !empty($pr['error_message'])) {
                    $sampleErrors[] = (string) $pr['error_message'];
                    if (count($sampleErrors) >= 5) {
                        break;
                    }
                }
            }
            return [
                'validity_pct'    => (int) $p['validity_pct'],
                'total_data_rows' => (int) $p['total_data_rows'],
                'sample_errors'   => $sampleErrors,
            ];
        };
    }

    private function evaluateAccounts(
        int $familyId,
        string $sourceName,
        array $detectedAccounts,
        array $profile,
        ?int $fallbackAcctId,
        ?int $currentUserId = null,
        string $targetDomain = 'BANK_TRANSACTIONS',
        bool $isAdmin = true
    ): array {
        $resolutionMap = [];
        $known = [];
        $unknown = [];
        $hasOwnerCol = $this->visibility->hasOwnerColumn();
        $ownerSel = $hasOwnerCol ? ', owner_user_id' : ', NULL AS owner_user_id';
        $defaultCat = self::defaultCategoryForDomain($targetDomain);

        $ignoredStmt = $this->db()->prepare(
            'SELECT id, label_masked FROM ignored_external_accounts WHERE family_id = :fid AND account_number_bidx = :bidx LIMIT 1'
        );
        $aliasStmt = $this->db()->prepare(
            'SELECT account_id FROM account_import_aliases WHERE family_id = :fid AND alias_bidx = :bidx LIMIT 1'
        );
        $acctByBidxStmt = $this->db()->prepare(
            "SELECT id, display_name, account_number_masked, account_category{$ownerSel} FROM accounts WHERE family_id = :fid AND account_number_bidx = :bidx AND is_active = 1 LIMIT 1"
        );
        $legacyAliasStmt = $this->db()->prepare(
            "SELECT canonical_field FROM column_header_aliases WHERE family_id = :fid AND source_profile = 'AVANZA_ACCOUNT_ALIAS' AND source_header = :bidx AND is_active = 1 LIMIT 1"
        );
        $acctByIdStmt = $this->db()->prepare(
            "SELECT id, display_name, account_number_masked, account_category{$ownerSel} FROM accounts WHERE id = :id AND family_id = :fid AND is_active = 1 LIMIT 1"
        );

        foreach ($detectedAccounts as $da) {
            $bidx = $da['bidx'];

            $ignoredStmt->execute([':fid' => $familyId, ':bidx' => $bidx]);
            if ($ignoredStmt->fetch() !== false) {
                $resolutionMap[$bidx] = 0;
                continue;
            }

            $acctRow = false;
            $aliasStmt->execute([':fid' => $familyId, ':bidx' => $bidx]);
            $aliasAcctId = $aliasStmt->fetchColumn();
            if ($aliasAcctId !== false) {
                $acctByIdStmt->execute([':id' => (int) $aliasAcctId, ':fid' => $familyId]);
                $acctRow = $acctByIdStmt->fetch();
            }

            if (!is_array($acctRow)) {
                $acctByBidxStmt->execute([':fid' => $familyId, ':bidx' => $bidx]);
                $acctRow = $acctByBidxStmt->fetch();
            }

            // Bakåtkompatibilitet för alternativa institutionsnamn (t.ex. Skandiabanken vs. Skandia)
            if (!is_array($acctRow) && $this->crypto->isNumericAccountIdentifier($da['raw_identifier'])) {
                $altSources = [];
                if (stripos($sourceName, 'skandia') !== false) {
                    $altSources = ['Skandiabanken', 'Skandia'];
                }
                foreach ($altSources as $altSource) {
                    if (strcasecmp($altSource, $sourceName) === 0) {
                        continue;
                    }
                    try {
                        $altBidx = $this->crypto->computeBlindIndex($familyId, $altSource, $da['raw_identifier']);
                        $acctByBidxStmt->execute([':fid' => $familyId, ':bidx' => $altBidx]);
                        $acctRow = $acctByBidxStmt->fetch();
                        if (is_array($acctRow)) {
                            break;
                        }
                    } catch (\Throwable) {
                        continue;
                    }
                }
            }

            // Bakåtkompatibilitet med befintliga Avanza textalias
            if (!is_array($acctRow) && strcasecmp($sourceName, 'Avanza') === 0) {
                $legacyAliasStmt->execute([':fid' => $familyId, ':bidx' => $bidx]);
                $cf = $legacyAliasStmt->fetchColumn();
                if (is_string($cf) && preg_match('/^account:(\d+)$/', $cf, $m) === 1) {
                    $acctByIdStmt->execute([':id' => (int) $m[1], ':fid' => $familyId]);
                    $acctRow = $acctByIdStmt->fetch();
                }
            }

            if (is_array($acctRow)) {
                $matchedCat = strtoupper((string) ($acctRow['account_category'] ?? ''));
                $matchedOwnerId = $acctRow['owner_user_id'] !== null ? (int) $acctRow['owner_user_id'] : 0;
                // Blockera import till annan familjemedlems privata pensionskonto utan att avslöja namn/saldo
                if ($matchedCat === 'PENSION' && $currentUserId !== null && $matchedOwnerId !== $currentUserId) {
                    throw new RuntimeException('Filen innehåller ett privat pensionskonto som tillhör en annan familjemedlem och kan inte importeras av dig.', 403);
                }

                $resolutionMap[$bidx] = (int) $acctRow['id'];
                if (!empty($da['account_key'])) {
                    $resolutionMap[(string) $da['account_key']] = (int) $acctRow['id'];
                }
                $known[] = [
                    'bidx'             => $bidx,
                    'account_key'      => (string) ($da['account_key'] ?? ''),
                    'account_id'       => (int) $acctRow['id'],
                    'account_category' => $matchedCat,
                    'display_name'     => (string) $acctRow['display_name'],
                    'row_count'        => $da['row_count'],
                ];
            } else {
                $rawIdStr = (string) ($da['raw_identifier'] ?? '');
                $lblStr = trim((string) ($da['label_masked'] ?? ''));
                $isPensionHint = self::looksLikePensionAccountName($rawIdStr)
                    || self::looksLikePensionAccountName($lblStr);
                $expectedHeaders = is_array($profile['profile_json']['expected_headers'] ?? null)
                    ? $profile['profile_json']['expected_headers']
                    : [];
                $shortInst = self::deriveShortInstitutionName($sourceName, $expectedHeaders);
                if ($shortInst === '' && $rawIdStr !== '') {
                    $shortInst = SwedishBankHintDetector::detectBankFromClearingNumber($rawIdStr) ?? '';
                }
                $isMaskedNumeric = str_starts_with($lblStr, '****');
                $suggestedName = $isMaskedNumeric && $shortInst !== ''
                    ? ($shortInst . ' ' . $lblStr)
                    : $lblStr;

                $smartMatch = $this->findSuggestedExistingAccount(
                    $familyId,
                    $shortInst !== '' ? $shortInst : $sourceName,
                    $rawIdStr,
                    $targetDomain,
                    $currentUserId,
                    $isAdmin
                );

                $da['account_key'] = (string) ($da['account_key'] ?? CanonicalImportDispatcher::computeStableAccountKey($familyId, $rawIdStr));
                $da['display_label'] = $lblStr;
                $da['suggested_account_category'] = $isPensionHint ? 'PENSION' : $defaultCat;
                $da['suggested_display_name'] = $suggestedName;
                $da['suggested_institution'] = $shortInst;
                $da['suggested_action'] = $smartMatch !== null ? 'LINK_EXISTING' : 'CREATE_NEW';
                $da['suggested_target_account_id'] = $smartMatch !== null ? (int) $smartMatch['id'] : null;
                $da['suggested_match_label'] = $smartMatch !== null ? (string) $smartMatch['label'] : null;
                $da['suggested_match_reason'] = $smartMatch !== null ? (string) $smartMatch['reason'] : null;
                $unknown[] = $da;
            }
        }

        $needsDefault = ($detectedAccounts === [] && $fallbackAcctId === null);

        return [
            'resolution_map'        => $resolutionMap,
            'known_accounts'        => $known,
            'unknown_accounts'      => $unknown,
            'default_account_id'    => $fallbackAcctId,
            'needs_default_account' => $needsDefault,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadActiveSession(int $familyId, string $rawToken): array
    {
        if (trim($rawToken) === '') {
            throw new InvalidArgumentException('staging_token saknas.');
        }

        $tokenHash = hash('sha256', trim($rawToken));
        $hasSourceDocCol = CorporateActionEngine::hasColumn($this->db(), 'import_staging_sessions', 'source_document_enc');
        $hasMatchedProfCol = CorporateActionEngine::hasColumn($this->db(), 'import_staging_sessions', 'matched_profile_id');
        $extraCols = ($hasMatchedProfCol ? ', matched_profile_id' : ', NULL AS matched_profile_id')
            . ($hasSourceDocCol ? ', source_document_enc' : ', NULL AS source_document_enc');
        $stmt = $this->db()->prepare(
            "SELECT id, family_id, original_filename_clean, file_kind, proposed_profile_json,
                    payload_enc, gate_reasons_json, status, expires_at{$extraCols}
             FROM import_staging_sessions
             WHERE token_hash = :th AND family_id = :fid
             LIMIT 1"
        );
        $stmt->execute([':th' => $tokenHash, ':fid' => $familyId]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            throw new RuntimeException('Import-sessionen hittades inte eller tillhör inte din familj.');
        }
        if ((string) $row['status'] !== 'AWAITING_CONFIRMATION') {
            throw new RuntimeException('Import-sessionen är redan slutförd, avbruten eller har löpt ut.');
        }
        if ((string) $row['expires_at'] < date('Y-m-d H:i:s')) {
            throw new RuntimeException('Import-sessionen har löpt ut. Ladda upp filen igen.');
        }

        $row['proposed_profile_json'] = is_string($row['proposed_profile_json'])
            ? json_decode($row['proposed_profile_json'], true)
            : $row['proposed_profile_json'];
        return $row;
    }

    /**
     * @param array<string, mixed> $baseProfile
     * @param array<string, mixed> $adjusted
     * @param array<string, mixed> $extracted
     * @return array<string, mixed>
     */
    private function mergeAdjustedProfile(array $baseProfile, array $adjusted, array $extracted): array
    {
        $profile = $baseProfile;
        if (isset($adjusted['source_name']) && trim((string) $adjusted['source_name']) !== '') {
            $profile['source_name'] = mb_substr(trim((string) $adjusted['source_name']), 0, 80);
        }
        if (isset($adjusted['target_domain'])) {
            $dom = strtoupper(trim((string) $adjusted['target_domain']));
            if (in_array($dom, ImportProfileMatcher::VALID_DOMAINS, true)) {
                $profile['target_domain'] = $dom;
            }
        }
        if (array_key_exists('default_account_id', $adjusted)) {
            $profile['default_account_id'] = ($adjusted['default_account_id'] !== null && (int) $adjusted['default_account_id'] > 0)
                ? (int) $adjusted['default_account_id']
                : null;
        }

        $pJson = is_array($profile['profile_json'] ?? null) ? $profile['profile_json'] : [];
        if (isset($adjusted['header_row_index']) && is_numeric($adjusted['header_row_index'])) {
            $maxIdx = max(0, count($extracted['rows'] ?? []) - 1);
            $pJson['header_row_index'] = max(0, min($maxIdx, (int) $adjusted['header_row_index']));
        }
        if (isset($adjusted['column_map']) && is_array($adjusted['column_map'])) {
            $cleanMap = [];
            foreach ($adjusted['column_map'] as $k => $v) {
                $keyStr = (string) $k;
                if (is_int($v) && $v >= 0) {
                    $cleanMap[$keyStr] = $v;
                } elseif (is_string($v) && trim($v) !== '') {
                    $cleanMap[$keyStr] = trim(BankRowNormalizer::stripBom($v));
                }
            }
            $effDomain = (string) ($profile['target_domain'] ?? 'BANK_TRANSACTIONS');
            $cleanMap = ImportFormatAnalyzer::normalizeColumnMap($cleanMap, $effDomain);
            $pJson['column_map'] = $cleanMap;
        }
        if (isset($adjusted['parsing_rules']) && is_array($adjusted['parsing_rules'])) {
            $rules = is_array($pJson['parsing_rules'] ?? null) ? $pJson['parsing_rules'] : [];
            if (isset($adjusted['parsing_rules']['date_format'])) {
                $rules['date_format'] = trim((string) $adjusted['parsing_rules']['date_format']) ?: 'YYYY-MM-DD';
            }
            if (isset($adjusted['parsing_rules']['decimal_separator'])) {
                $rules['decimal_separator'] = $adjusted['parsing_rules']['decimal_separator'] === '.' ? '.' : ',';
            }
            if (array_key_exists('invert_amount_sign', $adjusted['parsing_rules'])) {
                $rules['invert_amount_sign'] = !empty($adjusted['parsing_rules']['invert_amount_sign']);
            }
            $pJson['parsing_rules'] = $rules;
        }
        if (isset($adjusted['account_source']) && is_array($adjusted['account_source'])) {
            $pJson['account_source'] = $adjusted['account_source'];
        }
        if (isset($adjusted['column_map']) && is_array($adjusted['column_map'])) {
            $acctColVal = $pJson['column_map']['account'] ?? null;
            $hasExplicitMetadata = isset($adjusted['account_source'])
                && is_array($adjusted['account_source'])
                && strtoupper((string) ($adjusted['account_source']['mode'] ?? '')) === 'METADATA_CELL';
            if (!$hasExplicitMetadata && (is_int($acctColVal) || (is_string($acctColVal) && trim($acctColVal) !== ''))) {
                $pJson['account_source'] = [
                    'mode'        => 'COLUMN',
                    'column_name' => is_int($acctColVal) ? (string) $acctColVal : trim($acctColVal),
                ];
            }
            // Bevara befintlig account_source (mode = COLUMN) om klienten bara råkade skicka tom account i column_map
        }
        $profile['profile_json'] = $pJson;
        return $profile;
    }

    private function upsertAccountAlias(
        int $familyId,
        int $accountId,
        string $sourceName,
        string $aliasBidx,
        string $labelMasked,
        string $decisionContext = 'UNKNOWN'
    ): void {
        if ($accountId <= 0) {
            Response::logError(new RuntimeException(sprintf(
                'Avbröt sparning i account_import_aliases: ogiltigt account_id=%d (decision=%s, source=%s, label=%s).',
                $accountId,
                $decisionContext,
                mb_substr($sourceName, 0, 40),
                mb_substr($labelMasked, 0, 40)
            )));
            throw new InvalidArgumentException('Välj eller skapa ett giltigt konto för "' . $labelMasked . '" i Steg B.');
        }

        $pdo = $this->db();
        $chk = $pdo->prepare(
            'SELECT id FROM account_import_aliases WHERE family_id = :fid AND source_name = :src AND alias_bidx = :bidx LIMIT 1'
        );
        $chk->execute([':fid' => $familyId, ':src' => $sourceName, ':bidx' => $aliasBidx]);
        $existingId = $chk->fetchColumn();
        if ($existingId !== false) {
            $pdo->prepare(
                'UPDATE account_import_aliases SET account_id = :aid, alias_label_masked = :lbl WHERE id = :id AND family_id = :fid'
            )->execute([':aid' => $accountId, ':lbl' => $labelMasked, ':id' => (int) $existingId, ':fid' => $familyId]);
            return;
        }

        $pdo->prepare(
            'INSERT INTO account_import_aliases (family_id, account_id, source_name, alias_bidx, alias_label_masked)
             VALUES (:fid, :aid, :src, :bidx, :lbl)'
        )->execute([
            ':fid'  => $familyId,
            ':aid'  => $accountId,
            ':src'  => mb_substr($sourceName, 0, 80),
            ':bidx' => $aliasBidx,
            ':lbl'  => mb_substr($labelMasked, 0, 80),
        ]);
    }

    /**
     * Bygger uppslagstabell för redan kända transaktionstyper vid hel-filsskanning.
     *
     * @param array<string, mixed> $profile
     * @return array<string, true>
     */
    private function buildKnownTypeLookupForScan(int $familyId, array $profile): array
    {
        $known = [];
        $profileId = isset($profile['id']) && (int) $profile['id'] > 0 ? (int) $profile['id'] : null;
        $resolved = ImportPrimitiveRegistry::loadResolvedMappings($this->db(), $familyId, $profileId);
        foreach ($resolved as $norm => $_meta) {
            $known[$norm] = true;
        }
        // Polymorfa slasktyper hanteras automatiskt av ImportPrimitiveRegistry::resolveRowPrimitive().
        foreach (ImportPrimitiveRegistry::POLYMORPHIC_RAW_TYPES as $polyNorm) {
            $known[$polyNorm] = true;
        }
        $vm = is_array($profile['profile_json']['value_mappings']['transaction_type'] ?? null)
            ? $profile['profile_json']['value_mappings']['transaction_type']
            : [];
        foreach ($vm as $rawK => $code) {
            $norm = ImportPrimitiveRegistry::normalizeRawType((string) $rawK);
            if ($norm !== '' && ImportPrimitiveRegistry::toPrimitive((string) $code) !== null) {
                $known[$norm] = true;
            }
        }
        return $known;
    }

    /**
     * @param array<string, string> $mappings
     */
    private function persistTransactionTypeMappings(int $familyId, string $sourceName, array $mappings): void
    {
        $inst = strtoupper(trim($sourceName));
        foreach ($mappings as $rawType => $code) {
            $rt = trim((string) $rawType);
            $rawCode = strtoupper(trim((string) $code));
            $cc = in_array($rawCode, ImportFormatAnalyzer::CANONICAL_BEHAVIOR_CODES, true)
                ? $rawCode
                : ImportPrimitiveRegistry::toDbBehaviorCode($rawCode, $rt);
            if ($rt === '' || $cc === 'IGNORE_INFO_ROW' || !in_array($cc, ImportFormatAnalyzer::CANONICAL_BEHAVIOR_CODES, true)) {
                continue;
            }
            $scopeKey = sprintf('family:%d:%s:%s', $familyId, $inst, mb_strtolower($rt, 'UTF-8'));
            $chk = $this->db()->prepare('SELECT id FROM transaction_type_mappings WHERE scope_key = :sk LIMIT 1');
            $chk->execute([':sk' => mb_substr($scopeKey, 0, 160)]);
            if ($chk->fetchColumn() !== false) {
                $this->db()->prepare('UPDATE transaction_type_mappings SET canonical_behavior_code = :cc WHERE scope_key = :sk')
                    ->execute([':cc' => $cc, ':sk' => mb_substr($scopeKey, 0, 160)]);
            } else {
                $this->db()->prepare(
                    'INSERT INTO transaction_type_mappings (family_id, scope_key, institution, broker_type_raw, canonical_behavior_code, is_active)
                     VALUES (:fid, :sk, :inst, :raw, :cc, 1)'
                )->execute([
                    ':fid'  => $familyId,
                    ':sk'   => mb_substr($scopeKey, 0, 160),
                    ':inst' => mb_substr($inst, 0, 64),
                    ':raw'  => mb_substr($rt, 0, 120),
                    ':cc'   => $cc,
                ]);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $parsedRows
     * @return list<array<string, mixed>>
     */
    private function buildPreviewRows(array $parsedRows): array
    {
        $out = [];
        foreach ($parsedRows as $r) {
            if (!empty($r['ignored'])) {
                continue;
            }
            $clean = $r;
            unset($clean['raw_row']);
            $out[] = $clean;
            if (count($out) >= 5) {
                break;
            }
        }
        return $out;
    }

    /**
     * @param list<array{row_index: int, cells: list<string>}> $rows
     * @return list<array{row_index: int, preview: string}>
     */
    private function buildHeaderCandidates(array $rows): array
    {
        $out = [];
        $limit = min(15, count($rows));
        for ($i = 0; $i < $limit; $i++) {
            $cells = array_slice($rows[$i]['cells'] ?? [], 0, 6);
            $out[] = [
                'row_index' => $i,
                'preview'   => mb_substr(PiiScrubber::scrubString(implode(' | ', $cells)), 0, 100),
            ];
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $accounts
     * @return list<array<string, mixed>>
     */
    private function stripRawIdentifiers(array $accounts, ?int $defaultOwnerUserId = null): array
    {
        return array_map(static fn (array $a): array => [
            'bidx'                        => (string) $a['bidx'],
            'account_key'                 => (string) ($a['account_key'] ?? ''),
            'display_label'               => (string) ($a['display_label'] ?? $a['label_masked']),
            'label_masked'                => (string) $a['label_masked'],
            'row_count'                   => (int) $a['row_count'],
            'suggested_account_category'  => (string) ($a['suggested_account_category'] ?? 'LIQUID_BANK'),
            'suggested_display_name'      => (string) ($a['suggested_display_name'] ?? $a['label_masked']),
            'suggested_institution'       => (string) ($a['suggested_institution'] ?? ''),
            'suggested_owner_user_id'     => $defaultOwnerUserId,
            'suggested_action'            => (string) ($a['suggested_action'] ?? 'CREATE_NEW'),
            'suggested_target_account_id' => isset($a['suggested_target_account_id']) && $a['suggested_target_account_id'] !== null
                ? (int) $a['suggested_target_account_id']
                : null,
            'suggested_match_label'       => isset($a['suggested_match_label']) ? (string) $a['suggested_match_label'] : null,
            'suggested_match_reason'      => isset($a['suggested_match_reason']) ? (string) $a['suggested_match_reason'] : null,
        ], $accounts);
    }

    /**
     * Dubbelriktad smart kontomatchning för Steg B (respekterar alltid AccountVisibilityService & pensions-RBAC):
     *   1. Matchar fullt clearing+kontonummer (t.ex. 9553-6328575) <-> enbart kontonummer (6328575)
     *      via Blind Index och lokal dekryptering av behöriga konton.
     *   2. Fallback: unik träff (exakt 1 behörigt konto) på sista 4 siffrorna (****8575 / ****-8575).
     *   3. Namnmatchning: exakt normaliserad träff på `display_name` (t.ex. "Bilspar" -> "Bilspar (****6216)"),
     *      prioriterat inom samma institut/kontoklass.
     *
     * @return array{id: int, label: string, reason: string}|null
     */
    private function findSuggestedExistingAccount(
        int $familyId,
        string $sourceName,
        string $rawIdentifier,
        string $targetDomain,
        ?int $currentUserId,
        bool $isAdmin
    ): ?array {
        $trimmedRaw = trim($rawIdentifier);
        if ($trimmedRaw === '') {
            return null;
        }
        $isNumeric = $this->crypto->isNumericAccountIdentifier($trimmedRaw);
        $rawDigits = $isNumeric ? (preg_replace('/\D+/', '', $trimmedRaw) ?? '') : '';

        $visibleIds = $this->visibility->getVisibleAccountIds($familyId, $currentUserId, 'include', false);
        if ($visibleIds === []) {
            return null;
        }

        $hasOwner = $this->visibility->hasOwnerColumn();
        $ownerSel = $hasOwner ? ', owner_user_id' : ', NULL AS owner_user_id';
        $ph = implode(',', array_fill(0, count($visibleIds), '?'));
        $stmt = $this->db()->prepare(
            "SELECT id, account_category, institution, display_name, account_number_enc, account_number_bidx, account_number_masked{$ownerSel}
             FROM accounts
             WHERE family_id = ? AND is_active = 1 AND id IN ({$ph})
             ORDER BY id ASC"
        );
        $stmt->execute(array_merge([$familyId], $visibleIds));

        $eligible = [];
        $eligibleById = [];
        foreach ($stmt->fetchAll() as $r) {
            $cat = strtoupper((string) ($r['account_category'] ?? ''));
            $ownerId = $r['owner_user_id'] !== null ? (int) $r['owner_user_id'] : null;
            // Föreslå aldrig en annan medlems privata pensionskonto (inte ens vid fullmakt)
            if ($cat === 'PENSION' && $currentUserId !== null && $ownerId !== $currentUserId) {
                continue;
            }
            if (!$isAdmin && $cat !== 'PENSION') {
                continue;
            }
            $eligible[] = $r;
            $eligibleById[(int) $r['id']] = $r;
        }
        if ($eligible === []) {
            return null;
        }

        $isInvDomain = in_array(strtoupper($targetDomain), ['INVESTMENT_TRANSACTIONS', 'INVESTMENT_POSITIONS'], true);
        $defaultCat = self::defaultCategoryForDomain($targetDomain);
        $formatLabel = static fn (array $row): string => trim((string) $row['display_name'])
            . (!empty($row['account_number_masked']) ? ' (' . (string) $row['account_number_masked'] . ')' : '');

        if ($isNumeric && strlen($rawDigits) >= 4) {
            $parsedRaw = SwedishBankHintDetector::extractSwedishClearingAndAccount($trimmedRaw);
            $strippedRawDigits = $parsedRaw !== null ? $parsedRaw['account_digits'] : $rawDigits;

            // 1A. Blind Index-matchning för clearing-strippat kontonummer (t.ex. 9553-6328575 -> 6328575)
            $sourcesToTry = [];
            if (trim($sourceName) !== '') {
                $sourcesToTry[strtoupper(trim($sourceName))] = trim($sourceName);
            }
            foreach ($eligible as $row) {
                $inst = trim((string) ($row['institution'] ?? ''));
                if ($inst !== '') {
                    $sourcesToTry[strtoupper($inst)] = $inst;
                }
            }
            $candidateNumbers = array_values(array_unique([$strippedRawDigits, $rawDigits]));
            $aliasStmt = $this->db()->prepare(
                'SELECT account_id FROM account_import_aliases WHERE family_id = :fid AND alias_bidx = :bidx LIMIT 1'
            );
            $acctBidxStmt = $this->db()->prepare(
                'SELECT id FROM accounts WHERE family_id = :fid AND account_number_bidx = :bidx AND is_active = 1 LIMIT 1'
            );

            foreach ($candidateNumbers as $num) {
                if (strlen($num) < 5) {
                    continue;
                }
                foreach ($sourcesToTry as $src) {
                    try {
                        $tryBidx = $this->crypto->computeBlindIndex($familyId, $src, $num);
                    } catch (\Throwable) {
                        continue;
                    }
                    $aliasStmt->execute([':fid' => $familyId, ':bidx' => $tryBidx]);
                    $aid = $aliasStmt->fetchColumn();
                    if ($aid !== false && isset($eligibleById[(int) $aid])) {
                        $hit = $eligibleById[(int) $aid];
                        return [
                            'id'     => (int) $hit['id'],
                            'label'  => $formatLabel($hit),
                            'reason' => 'Exakt kontonummermatchning (med/utan clearingnummer)',
                        ];
                    }
                    $acctBidxStmt->execute([':fid' => $familyId, ':bidx' => $tryBidx]);
                    $aid2 = $acctBidxStmt->fetchColumn();
                    if ($aid2 !== false && isset($eligibleById[(int) $aid2])) {
                        $hit = $eligibleById[(int) $aid2];
                        return [
                            'id'     => (int) $hit['id'],
                            'label'  => $formatLabel($hit),
                            'reason' => 'Exakt kontonummermatchning (med/utan clearingnummer)',
                        ];
                    }
                }
            }

            // 1B. Omvänd matchning via lokal dekryptering av account_number_enc (t.ex. lagrat 9553-6328575 vs inkommande 6328575)
            $decMatches = [];
            foreach ($eligible as $row) {
                $enc = (string) ($row['account_number_enc'] ?? '');
                if ($enc === '') {
                    continue;
                }
                try {
                    $decrypted = $this->crypto->decryptAccountNumber($familyId, $enc);
                } catch (\Throwable) {
                    continue;
                }
                $decDigits = preg_replace('/\D+/', '', $decrypted) ?? '';
                if ($decDigits === '') {
                    continue;
                }
                $parsedDec = SwedishBankHintDetector::extractSwedishClearingAndAccount($decrypted);
                $strippedDec = $parsedDec !== null ? $parsedDec['account_digits'] : $decDigits;

                if ($strippedDec === $strippedRawDigits || $decDigits === $rawDigits || $decDigits === $strippedRawDigits || $strippedDec === $rawDigits) {
                    $decMatches[] = $row;
                }
            }
            if (count($decMatches) === 1) {
                $hit = $decMatches[0];
                return [
                    'id'     => (int) $hit['id'],
                    'label'  => $formatLabel($hit),
                    'reason' => 'Matchade kontonummer (clearingnummer normaliserat)',
                ];
            }

            // 2. Unik fallback på sista 4 siffrorna (t.ex. ****8575 / ****-8575)
            $last4 = substr($rawDigits, -4);
            $last4Matches = [];
            $last4InvMatches = [];
            foreach ($eligible as $row) {
                $maskedDigits = preg_replace('/\D+/', '', (string) ($row['account_number_masked'] ?? '')) ?? '';
                if (strlen($maskedDigits) >= 4 && substr($maskedDigits, -4) === $last4) {
                    $last4Matches[] = $row;
                    $cat = strtoupper((string) ($row['account_category'] ?? ''));
                    if ($cat === 'INVESTMENT' || $cat === 'PENSION') {
                        $last4InvMatches[] = $row;
                    }
                }
            }
            if ($isInvDomain && count($last4InvMatches) === 1) {
                $hit = $last4InvMatches[0];
                return [
                    'id'     => (int) $hit['id'],
                    'label'  => $formatLabel($hit),
                    'reason' => 'Unik matchning på sista 4 siffrorna (****' . $last4 . ')',
                ];
            }
            if (count($last4Matches) === 1) {
                $hit = $last4Matches[0];
                return [
                    'id'     => (int) $hit['id'],
                    'label'  => $formatLabel($hit),
                    'reason' => 'Unik matchning på sista 4 siffrorna (****' . $last4 . ')',
                ];
            }
        }

        // 3. Exakt normaliserad namnmatchning mot `display_name` (t.ex. "Bilspar" -> "Bilspar (****6216)")
        $normalizeText = static function (string $s): string {
            $collapsed = preg_replace('/\s+/u', ' ', trim($s)) ?? trim($s);
            return mb_strtolower($collapsed, 'UTF-8');
        };
        $normRawName = $normalizeText($trimmedRaw);
        $normSrcInst = $normalizeText($sourceName);
        if ($normRawName !== '') {
            $sameInstAndCatMatches = [];
            $sameInstMatches = [];
            $sameCatMatches = [];
            $allNameMatches = [];

            foreach ($eligible as $row) {
                $normDisp = $normalizeText((string) ($row['display_name'] ?? ''));
                if ($normDisp === '' || $normDisp !== $normRawName) {
                    continue;
                }
                $allNameMatches[] = $row;
                $rowInst = $normalizeText((string) ($row['institution'] ?? ''));
                $rowCat = strtoupper((string) ($row['account_category'] ?? ''));
                $instMatch = ($normSrcInst !== '' && $rowInst !== '' && $rowInst === $normSrcInst);
                $catMatch = $isInvDomain
                    ? in_array($rowCat, ['INVESTMENT', 'PENSION'], true)
                    : ($rowCat === $defaultCat);

                if ($instMatch && $catMatch) {
                    $sameInstAndCatMatches[] = $row;
                }
                if ($instMatch) {
                    $sameInstMatches[] = $row;
                }
                if ($catMatch) {
                    $sameCatMatches[] = $row;
                }
            }

            $hit = null;
            if (count($sameInstAndCatMatches) === 1) {
                $hit = $sameInstAndCatMatches[0];
            } elseif (count($sameInstMatches) === 1) {
                $hit = $sameInstMatches[0];
            } elseif (count($sameCatMatches) === 1) {
                $hit = $sameCatMatches[0];
            } elseif (count($allNameMatches) === 1) {
                $hit = $allNameMatches[0];
            }

            if ($hit !== null) {
                $lbl = $formatLabel($hit);
                return [
                    'id'     => (int) $hit['id'],
                    'label'  => $lbl,
                    'reason' => "Förslag: matchar befintligt kontonamn '{$lbl}'",
                ];
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadFamilyAccountsForUi(int $familyId, ?int $userId = null, bool $isAdmin = true): array
    {
        $hasOwner = $this->visibility->hasOwnerColumn();
        $visibleIds = $this->visibility->getVisibleAccountIds($familyId, $userId, 'include', false);
        if ($visibleIds === []) {
            return [];
        }
        $ownerSel = $hasOwner ? ', owner_user_id' : ', NULL AS owner_user_id';
        $ph = implode(',', array_fill(0, count($visibleIds), '?'));
        $stmt = $this->db()->prepare(
            "SELECT id, account_category, institution, display_name, account_number_masked{$ownerSel}
             FROM accounts
             WHERE family_id = ? AND is_active = 1 AND id IN ({$ph})
             ORDER BY display_name ASC"
        );
        $stmt->execute(array_merge([$familyId], $visibleIds));
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $cat = strtoupper((string) $r['account_category']);
            $ownerId = $r['owner_user_id'] !== null ? (int) $r['owner_user_id'] : null;
            // Exponera aldrig annans PENSION-konto (inte ens via fullmakt) som importmål
            if ($cat === 'PENSION' && $userId !== null && $ownerId !== $userId) {
                continue;
            }
            if (!$isAdmin && $cat !== 'PENSION') {
                continue;
            }
            $out[] = [
                'id'                    => (int) $r['id'],
                'account_category'      => $cat,
                'owner_user_id'         => $ownerId,
                'is_owner'              => $cat === 'PENSION' && $userId !== null && $ownerId === $userId,
                'institution'           => (string) $r['institution'],
                'display_name'          => (string) $r['display_name'],
                'account_number_masked' => $r['account_number_masked'] !== null ? (string) $r['account_number_masked'] : null,
            ];
        }
        return $out;
    }

    private function isOtherMembersPensionAccount(int $familyId, int $userId, int $accountId): bool
    {
        if (!$this->visibility->hasOwnerColumn()) {
            return false;
        }
        $stmt = $this->db()->prepare('SELECT account_category, owner_user_id FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1');
        $stmt->execute([':aid' => $accountId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return false;
        }
        return strtoupper((string) $row['account_category']) === 'PENSION' && (int) ($row['owner_user_id'] ?? 0) !== $userId;
    }

    private function assertImportTargetAccountAllowed(TenantContext $ctx, int $accountId, string $notFoundMsg): void
    {
        $familyId = $ctx->requireFamilyId();
        $hasOwner = $this->visibility->hasOwnerColumn();
        $ownerSel = $hasOwner ? ', owner_user_id' : ', NULL AS owner_user_id';
        $chk = $this->db()->prepare("SELECT id, account_category{$ownerSel} FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1");
        $chk->execute([':aid' => $accountId, ':fid' => $familyId]);
        $row = $chk->fetch();
        if (!is_array($row)) {
            throw new InvalidArgumentException($notFoundMsg);
        }
        $cat = strtoupper((string) $row['account_category']);
        $ownerId = $row['owner_user_id'] !== null ? (int) $row['owner_user_id'] : 0;
        if ($cat === 'PENSION' && $ownerId !== $ctx->userId) {
            throw new RuntimeException('Du kan inte importera till en annan familjemedlems privata pensionskonto.', 403);
        }
        if (!$ctx->isFamilyAdmin() && $cat !== 'PENSION') {
            throw new RuntimeException('Som familjemedlem kan du endast importera till dina egna privata pensionskonton.', 403);
        }
    }

    private function assertMemberOwnsPensionAccount(TenantContext $ctx, int $accountId): void
    {
        $familyId = $ctx->requireFamilyId();
        $hasOwner = $this->visibility->hasOwnerColumn();
        $ownerSel = $hasOwner ? ', owner_user_id' : ', NULL AS owner_user_id';
        $chk = $this->db()->prepare("SELECT account_category{$ownerSel} FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1");
        $chk->execute([':aid' => $accountId, ':fid' => $familyId]);
        $row = $chk->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('Åtkomst nekad till målkontot.', 403);
        }
        $cat = strtoupper((string) $row['account_category']);
        $ownerId = $row['owner_user_id'] !== null ? (int) $row['owner_user_id'] : 0;
        if ($cat !== 'PENSION' || $ownerId !== $ctx->userId) {
            throw new RuntimeException('Som familjemedlem kan du endast importera till dina egna privata pensionskonton.', 403);
        }
    }

    // =========================================================================
    // SPÅR 2: Generell, självlärande dokumentmall-pipeline (5 kanoniska domäner)
    // =========================================================================

    /**
     * Bearbetar PDF-dokument (inkl. `Microsoft: Print To PDF` & `Skia/PDF`) eller skärmdump
     * (PNG, JPG, WebP) genom den generella dokumentmall-pipelinen:
     *   1. Läser validerad MIME-typ + PDF /Title-metadata i minnet och raderar originalfilen OMEDELBART (`unlink()`).
     *   2. Försöker lokal signaturmatchning mot verifierade mallar i `import_profiles`:
     *        - Träff -> `extract_document_rows` (snabb/prisvärd modell) med `blueprint_json`.
     *        - Nytt/tvetydigt -> `analyze_document_template` (stark multimodal modell).
     *   3. Lagrar källdokumentets bytes ENBART krypterat per tenant i `import_staging_sessions.source_document_enc`
     *      medan sessionen är `AWAITING_CONFIRMATION` (nollställs till `NULL` vid commit/cancel/expiry).
     *   4. Kör deterministiska `bcmath`-kontroller (`verifyRunningBalances` / `verifyPensionSnapshot`).
     *   5. Pausar ALLTID i Universal Pre-Import Gate (`status = 'NEEDS_CONFIRMATION'`).
     *
     * @return array<string, mixed>
     */
    public function processAiDocumentUpload(
        TenantContext $ctx,
        string $tmpFilePath,
        string $originalFilename,
        ?int $requestedProfileId = null,
        bool $forceNewTemplateAnalysis = false
    ): array {
        $familyId = $ctx->requireFamilyId();
        $fileData = AiDocumentExtractor::readAndDeleteUploadedFile($tmpFilePath, $originalFilename);
        $fileBase64 = $fileData['file_base64'];
        $mimeType = $fileData['mime_type'];
        $fileKind = $fileData['file_kind'];
        $filenameClean = $fileData['filename_clean'];
        $fileHashSha256 = $fileData['file_hash_sha256'];
        $pdfTitle = $fileData['pdf_title'];

        $client = $this->aiClient ?? new MindStudioClient($this->injectedPdo);
        $docExtractor = new AiDocumentExtractor($client);

        $candidates = $this->templateService->findCandidateBlueprints($familyId);
        $matchedProfile = null;
        $matchReason = null;

        if (!$forceNewTemplateAnalysis || ($requestedProfileId !== null && $requestedProfileId > 0)) {
            $matchedProfile = $this->templateService->tryLocalSignatureMatch(
                $candidates,
                $pdfTitle,
                $filenameClean,
                $requestedProfileId
            );
            if ($matchedProfile !== null) {
                $matchReason = (string) ($matchedProfile['match_reason'] ?? 'LOCAL_SIGNATURE');
            }
        }

        if ($matchedProfile !== null) {
            $extracted = $docExtractor->extractWithBlueprint(
                $ctx,
                $fileBase64,
                $mimeType,
                $fileKind,
                $filenameClean,
                $fileHashSha256,
                $matchedProfile['blueprint']
            );
            $blueprint = $matchedProfile['blueprint'];
            $blueprintSource = 'MATCHED_PROFILE';
            $matchedProfileId = (int) ($matchedProfile['id'] ?? 0) ?: null;
            $matchedProfileName = (string) ($matchedProfile['template_name'] ?? $blueprint['template_name']);
            $matchedProfileIsGlobal = !empty($matchedProfile['is_global']);
        } else {
            $catalog = $this->templateService->buildCompactCatalogForAi($candidates);
            $extracted = $docExtractor->analyzeAndExtractDocument(
                $ctx,
                $fileBase64,
                $mimeType,
                $fileKind,
                $filenameClean,
                $fileHashSha256,
                $catalog,
                null,
                ''
            );
            $blueprint = is_array($extracted['blueprint'] ?? null)
                ? $extracted['blueprint']
                : DocumentTemplateService::sanitizeBlueprint([], (string) $extracted['source_name'], (string) $extracted['target_domain']);
            $blueprintSource = 'NEW_PROPOSED';
            $matchedProfileId = null;
            $matchedProfileName = null;
            $matchedProfileIsGlobal = false;

            // Om AI kände igen en befintlig verifierad mall (via matched_profile_id), verifiera tenant-/global-tillgång
            $aiMatchedId = isset($extracted['matched_profile_id']) && is_numeric($extracted['matched_profile_id'])
                ? (int) $extracted['matched_profile_id']
                : 0;
            if ($aiMatchedId > 0) {
                foreach ($candidates as $cand) {
                    if ((int) ($cand['id'] ?? 0) === $aiMatchedId) {
                        $matchedProfileId = $aiMatchedId;
                        $matchedProfileName = (string) ($cand['template_name'] ?? $cand['source_name']);
                        $matchedProfileIsGlobal = !empty($cand['is_global']);
                        $blueprint = $cand['blueprint'];
                        $blueprintSource = 'AI_MATCHED_PROFILE';
                        $matchReason = 'AI_CATALOG_MATCH';
                        break;
                    }
                }
            }
        }

        // Komprimera & kryptera källdokumentets bytes per tenant för ev. iterativ mallförfining
        // (minskar MySQL-paketstorlek kraftigt; nollställs vid commit/cancel/expiry)
        $sourceDocumentEnc = $this->encryptStagingSourceDocument(
            $familyId,
            $fileBase64,
            $mimeType,
            $fileKind,
            $filenameClean,
            $pdfTitle
        );
        unset($fileBase64);

        $sourceName = (string) $extracted['source_name'];
        $targetDomain = (string) $extracted['target_domain'];
        $suggestedCategory = (string) $extracted['suggested_account_category'];
        $docAcctId = $extracted['document_account_identifier'] !== null ? (string) $extracted['document_account_identifier'] : null;
        $docAcctName = $extracted['document_account_name'] !== null ? (string) $extracted['document_account_name'] : null;
        $rows = is_array($extracted['rows'] ?? null) ? $extracted['rows'] : [];
        $pensionAccounts = is_array($extracted['pension_accounts'] ?? null) ? $extracted['pension_accounts'] : [];
        $documentTotalSek = $extracted['document_total_sek'] ?? null;
        $closingBalanceSek = $extracted['closing_balance_sek'] ?? null;
        $closingBalanceDate = $extracted['closing_balance_date'] ?? $extracted['snapshot_date'] ?? null;
        $balanceCheck = is_array($extracted['balance_check'] ?? null)
            ? $extracted['balance_check']
            : ($targetDomain === 'PENSION_SNAPSHOT'
                ? AiDocumentExtractor::verifyPensionSnapshot($pensionAccounts, $documentTotalSek)
                : AiDocumentExtractor::verifyRunningBalances($rows, $targetDomain));
        $confidencePct = (int) ($extracted['confidence_pct'] ?? 0);
        $uncertainties = is_array($extracted['uncertainties'] ?? null) ? $extracted['uncertainties'] : [];

        if ($targetDomain === 'PENSION_SNAPSHOT') {
            $acctEval = $this->evaluatePensionDocumentAccounts($familyId, $sourceName, $pensionAccounts, $ctx->userId, $ctx->isFamilyAdmin());
            $parseStats = self::computePensionAccountStats($pensionAccounts);
        } else {
            $acctEval = $this->evaluateAiDocumentAccounts($familyId, $sourceName, $rows, $docAcctId, $docAcctName, $suggestedCategory, $ctx->userId);
            $parseStats = self::computeAiRowStats($rows);
        }

        $gateReasons = $this->buildDocumentGateReasons(
            $blueprintSource,
            $matchedProfileName,
            $targetDomain,
            $balanceCheck,
            $confidencePct,
            $uncertainties,
            $acctEval['unknown_accounts'],
            $acctEval['needs_default_account'],
            $parseStats['invalid_count']
        );

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', time() + (self::STAGING_TTL_HOURS * 3600));

        $proposedMeta = [
            'extraction_mode'            => 'AI_DOCUMENT',
            'blueprint_source'           => $blueprintSource,
            'blueprint'                  => $blueprint,
            'matched_profile_id'         => $matchedProfileId,
            'matched_profile_name'       => $matchedProfileName,
            'matched_profile_is_global'  => $matchedProfileIsGlobal,
            'match_reason'               => $matchReason,
            'ai_workflow_used'           => (string) ($extracted['ai_workflow_used'] ?? 'analyze_document_template'),
            'source_name'                => $sourceName,
            'target_domain'              => $targetDomain,
            'suggested_account_category' => $suggestedCategory,
            'document_account_name'      => $docAcctName,
            'snapshot_date'              => $extracted['snapshot_date'],
            'pension_category'           => $extracted['pension_category'] ?? null,
            'document_total_sek'         => $documentTotalSek,
            'closing_balance_sek'        => $closingBalanceSek,
            'closing_balance_date'       => $closingBalanceDate,
            'invert_amount_sign'         => false,
            'confidence_pct'             => $confidencePct,
            'uncertainties'              => $uncertainties,
            'summary'                    => (string) ($extracted['summary'] ?? ''),
            'requires_format_step'       => true,
            'requires_account_step'      => ($acctEval['unknown_accounts'] !== [] || $acctEval['needs_default_account']),
            'ai_usage'                   => $extracted['usage'] ?? null,
        ];

        $encryptedPayload = $this->crypto->encryptJsonPayload($familyId, [
            'extraction_mode'             => 'AI_DOCUMENT',
            'file_kind'                   => $fileKind,
            'mime_type'                   => $mimeType,
            'file_hash_sha256'            => $fileHashSha256,
            'original_filename_clean'     => $filenameClean,
            'pdf_title'                   => $pdfTitle,
            'document_account_identifier' => $docAcctId,
            'document_account_name'       => $docAcctName,
            'document_total_sek'          => $documentTotalSek,
            'closing_balance_sek'         => $closingBalanceSek,
            'closing_balance_date'        => $closingBalanceDate,
            'rows'                        => $rows,
            'pension_accounts'            => $pensionAccounts,
            'bidx_to_raw'                 => $acctEval['bidx_to_raw'],
        ], 'import_staging');

        $sessionId = $this->insertDocumentStagingSession(
            $tokenHash,
            $familyId,
            $ctx->userId,
            $filenameClean,
            $fileKind,
            $matchedProfileId,
            $proposedMeta,
            $encryptedPayload,
            $sourceDocumentEnc,
            $gateReasons,
            $expiresAt
        );
        unset($sourceDocumentEnc);

        return $this->buildAiDocumentGateResponse(
            $ctx,
            $sessionId,
            $rawToken,
            $filenameClean,
            $fileKind,
            $mimeType,
            $proposedMeta,
            $rows,
            $pensionAccounts,
            $balanceCheck,
            $parseStats,
            $acctEval,
            $gateReasons,
            $expiresAt,
            !is_file($tmpFilePath),
            (string) ($extracted['billing_cost_usd'] ?? '0.000000')
        );
    }

    /**
     * Interaktiv mallförfining (`action = 'refine_template'`):
     * Dekrypterar `source_document_enc` i minnet, anropar `analyze_document_template`
     * med användarens redigerade mall + svensk `user_feedback`, kör om alla deterministiska
     * `bcmath`-kontroller och uppdaterar staging-sessionen.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function refineDocumentTemplate(
        TenantContext $ctx,
        string $stagingToken,
        array $input
    ): array {
        $familyId = $ctx->requireFamilyId();
        $session = $this->loadActiveSession($familyId, $stagingToken);
        $proposedMeta = is_array($session['proposed_profile_json']) ? $session['proposed_profile_json'] : [];

        if (($proposedMeta['extraction_mode'] ?? '') !== 'AI_DOCUMENT') {
            throw new RuntimeException('Mallförfining är endast tillgänglig för dokumentimporter (PDF/skärmdump).', 422);
        }

        $existingDomain = strtoupper((string) ($proposedMeta['target_domain'] ?? 'BANK_TRANSACTIONS'));
        if (!$ctx->isFamilyAdmin() && $existingDomain !== 'PENSION_SNAPSHOT') {
            throw new RuntimeException('Endast Familjeadministratör kan förfina dokumentmallar utanför pensionsöversikt.', 403);
        }

        $sourceDocEnc = isset($session['source_document_enc']) && is_string($session['source_document_enc'])
            ? $session['source_document_enc']
            : '';
        if ($sourceDocEnc === '') {
            throw new RuntimeException('Källdokumentet finns inte längre i staging-sessionen — ladda upp filen på nytt för att förfina mallen.', 422);
        }

        $sourceDoc = $this->decryptStagingSourceDocument($familyId, $sourceDocEnc);
        $fileBase64 = (string) ($sourceDoc['file_base64'] ?? '');
        $mimeType = (string) ($sourceDoc['mime_type'] ?? 'application/pdf');
        $fileKind = (string) ($sourceDoc['file_kind'] ?? $session['file_kind'] ?? 'PDF_AI');
        $filenameClean = (string) ($sourceDoc['filename_clean'] ?? $session['original_filename_clean'] ?? 'dokument');
        $pdfTitle = isset($sourceDoc['pdf_title']) && is_string($sourceDoc['pdf_title']) ? $sourceDoc['pdf_title'] : null;

        if ($fileBase64 === '') {
            throw new RuntimeException('Källdokumentets innehåll saknas i staging-sessionen.', 422);
        }

        $oldPayload = $this->crypto->decryptJsonPayload($familyId, (string) $session['payload_enc'], 'import_staging');
        $fileHashSha256 = (string) ($oldPayload['file_hash_sha256'] ?? '');

        $baseBlueprint = is_array($proposedMeta['blueprint'] ?? null)
            ? $proposedMeta['blueprint']
            : DocumentTemplateService::sanitizeBlueprint(
                [],
                (string) ($proposedMeta['source_name'] ?? 'Okänd källa'),
                $existingDomain
            );
        $userBlueprintEdits = is_array($input['blueprint'] ?? null) ? $input['blueprint'] : [];
        $previousBlueprint = DocumentTemplateService::mergeAndSanitizeBlueprint($baseBlueprint, $userBlueprintEdits);

        $userFeedback = mb_substr(PiiScrubber::scrubString(trim((string) ($input['user_feedback'] ?? ''))), 0, 1500, 'UTF-8');

        $candidates = $this->templateService->findCandidateBlueprints($familyId);
        $catalog = $this->templateService->buildCompactCatalogForAi($candidates);

        $client = $this->aiClient ?? new MindStudioClient($this->injectedPdo);
        $docExtractor = new AiDocumentExtractor($client);

        $extracted = $docExtractor->analyzeAndExtractDocument(
            $ctx,
            $fileBase64,
            $mimeType,
            $fileKind,
            $filenameClean,
            $fileHashSha256,
            $catalog,
            $previousBlueprint,
            $userFeedback
        );
        unset($fileBase64, $sourceDoc);

        $refinedBlueprint = is_array($extracted['blueprint'] ?? null)
            ? DocumentTemplateService::sanitizeBlueprint($extracted['blueprint'], $previousBlueprint['source_name'], $previousBlueprint['target_domain'])
            : $previousBlueprint;

        // Bevara användarens explicita måldomän/källa/mallnamn om AI utelämnade dem
        $sourceName = (string) ($extracted['source_name'] ?: $refinedBlueprint['source_name']);
        $targetDomain = (string) ($extracted['target_domain'] ?: $refinedBlueprint['target_domain']);
        $suggestedCategory = (string) ($extracted['suggested_account_category'] ?? $refinedBlueprint['suggested_account_category'] ?? 'LIQUID_BANK');
        $docAcctId = $extracted['document_account_identifier'] !== null ? (string) $extracted['document_account_identifier'] : null;
        $docAcctName = $extracted['document_account_name'] !== null ? (string) $extracted['document_account_name'] : null;
        $rows = is_array($extracted['rows'] ?? null) ? $extracted['rows'] : [];
        $pensionAccounts = is_array($extracted['pension_accounts'] ?? null) ? $extracted['pension_accounts'] : [];
        $documentTotalSek = $extracted['document_total_sek'] ?? null;
        $closingBalanceSek = $extracted['closing_balance_sek'] ?? null;
        $closingBalanceDate = $extracted['closing_balance_date'] ?? $extracted['snapshot_date'] ?? null;
        $balanceCheck = is_array($extracted['balance_check'] ?? null)
            ? $extracted['balance_check']
            : ($targetDomain === 'PENSION_SNAPSHOT'
                ? AiDocumentExtractor::verifyPensionSnapshot($pensionAccounts, $documentTotalSek)
                : AiDocumentExtractor::verifyRunningBalances($rows, $targetDomain));
        $confidencePct = (int) ($extracted['confidence_pct'] ?? 0);
        $uncertainties = is_array($extracted['uncertainties'] ?? null) ? $extracted['uncertainties'] : [];

        if ($targetDomain === 'PENSION_SNAPSHOT') {
            $acctEval = $this->evaluatePensionDocumentAccounts($familyId, $sourceName, $pensionAccounts, $ctx->userId, $ctx->isFamilyAdmin());
            $parseStats = self::computePensionAccountStats($pensionAccounts);
        } else {
            $acctEval = $this->evaluateAiDocumentAccounts($familyId, $sourceName, $rows, $docAcctId, $docAcctName, $suggestedCategory, $ctx->userId);
            $parseStats = self::computeAiRowStats($rows);
        }

        $matchedProfileId = isset($proposedMeta['matched_profile_id']) && (int) $proposedMeta['matched_profile_id'] > 0
            ? (int) $proposedMeta['matched_profile_id']
            : null;
        $matchedProfileName = $proposedMeta['matched_profile_name'] ?? null;
        $matchedProfileIsGlobal = !empty($proposedMeta['matched_profile_is_global']);
        $blueprintSource = 'REFINED';

        $gateReasons = $this->buildDocumentGateReasons(
            $blueprintSource,
            is_string($matchedProfileName) ? $matchedProfileName : null,
            $targetDomain,
            $balanceCheck,
            $confidencePct,
            $uncertainties,
            $acctEval['unknown_accounts'],
            $acctEval['needs_default_account'],
            $parseStats['invalid_count']
        );

        $proposedMeta['blueprint_source'] = $blueprintSource;
        $proposedMeta['blueprint'] = $refinedBlueprint;
        $proposedMeta['ai_workflow_used'] = 'analyze_document_template';
        $proposedMeta['source_name'] = $sourceName;
        $proposedMeta['target_domain'] = $targetDomain;
        $proposedMeta['suggested_account_category'] = $suggestedCategory;
        $proposedMeta['document_account_name'] = $docAcctName;
        $proposedMeta['snapshot_date'] = $extracted['snapshot_date'];
        $proposedMeta['pension_category'] = $extracted['pension_category'] ?? null;
        $proposedMeta['document_total_sek'] = $documentTotalSek;
        $proposedMeta['closing_balance_sek'] = $closingBalanceSek;
        $proposedMeta['closing_balance_date'] = $closingBalanceDate;
        $proposedMeta['invert_amount_sign'] = false;
        $proposedMeta['confidence_pct'] = $confidencePct;
        $proposedMeta['uncertainties'] = $uncertainties;
        $proposedMeta['summary'] = (string) ($extracted['summary'] ?? '');
        $proposedMeta['requires_account_step'] = ($acctEval['unknown_accounts'] !== [] || $acctEval['needs_default_account']);
        $proposedMeta['ai_usage'] = $extracted['usage'] ?? null;
        $proposedMeta['last_user_feedback'] = $userFeedback;

        $encryptedPayload = $this->crypto->encryptJsonPayload($familyId, [
            'extraction_mode'             => 'AI_DOCUMENT',
            'file_kind'                   => $fileKind,
            'mime_type'                   => $mimeType,
            'file_hash_sha256'            => $fileHashSha256,
            'original_filename_clean'     => $filenameClean,
            'pdf_title'                   => $pdfTitle,
            'document_account_identifier' => $docAcctId,
            'document_account_name'       => $docAcctName,
            'document_total_sek'          => $documentTotalSek,
            'closing_balance_sek'         => $closingBalanceSek,
            'closing_balance_date'        => $closingBalanceDate,
            'rows'                        => $rows,
            'pension_accounts'            => $pensionAccounts,
            'bidx_to_raw'                 => $acctEval['bidx_to_raw'],
        ], 'import_staging');

        $this->updateDocumentStagingSession(
            (int) $session['id'],
            $familyId,
            $matchedProfileId,
            $proposedMeta,
            $encryptedPayload,
            $gateReasons
        );

        return $this->buildAiDocumentGateResponse(
            $ctx,
            (int) $session['id'],
            $stagingToken,
            $filenameClean,
            $fileKind,
            $mimeType,
            $proposedMeta,
            $rows,
            $pensionAccounts,
            $balanceCheck,
            $parseStats,
            $acctEval,
            $gateReasons,
            (string) $session['expires_at'],
            true,
            (string) ($extracted['billing_cost_usd'] ?? '0.000000')
        );
    }

    /**
     * Live-omräkning & deterministisk `bcmath`-kontroll för redigerade rader eller pensionskonton.
     *
     * @param array<string, mixed> $proposedMeta
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function previewAiDocumentSession(
        int $familyId,
        array $proposedMeta,
        array $payload,
        array $input,
        ?int $currentUserId = null,
        bool $isAdmin = true
    ): array {
        $sourceName = isset($input['source_name']) && trim((string) $input['source_name']) !== ''
            ? mb_substr(PiiScrubber::scrubString(trim((string) $input['source_name'])), 0, 80)
            : (string) ($proposedMeta['source_name'] ?? 'Okänd källa');

        $rawDomain = strtoupper(trim((string) ($input['target_domain'] ?? $proposedMeta['target_domain'] ?? 'BANK_TRANSACTIONS')));
        $targetDomain = in_array($rawDomain, AiDocumentExtractor::ALLOWED_DOMAINS, true) ? $rawDomain : 'BANK_TRANSACTIONS';

        $snapshotDateRaw = isset($input['snapshot_date']) && is_scalar($input['snapshot_date'])
            ? trim((string) $input['snapshot_date'])
            : (string) ($proposedMeta['snapshot_date'] ?? '');
        $snapshotDate = $snapshotDateRaw !== '' ? BankRowNormalizer::normalizeDate($snapshotDateRaw) : null;

        $blueprintSource = (string) ($proposedMeta['blueprint_source'] ?? 'NEW_PROPOSED');
        $matchedProfileName = isset($proposedMeta['matched_profile_name']) && is_string($proposedMeta['matched_profile_name'])
            ? $proposedMeta['matched_profile_name']
            : null;
        $confidencePct = (int) ($proposedMeta['confidence_pct'] ?? 0);

        if ($targetDomain === 'PENSION_SNAPSHOT') {
            $rawDocTotal = array_key_exists('document_total_sek', $input)
                ? (is_scalar($input['document_total_sek']) ? trim((string) $input['document_total_sek']) : '')
                : (string) ($payload['document_total_sek'] ?? $proposedMeta['document_total_sek'] ?? '');
            $documentTotalSek = $rawDocTotal !== '' ? BankRowNormalizer::normalizeAmount($rawDocTotal) : null;

            $origAccounts = is_array($payload['pension_accounts'] ?? null) ? $payload['pension_accounts'] : [];
            $inputAccounts = isset($input['pension_accounts']) && is_array($input['pension_accounts'])
                ? $input['pension_accounts']
                : $origAccounts;
            $restoredAccounts = $this->restorePensionAccountIdentifiers($inputAccounts, $origAccounts);
            $pensionAccounts = AiDocumentExtractor::sanitizePensionAccounts(
                $restoredAccounts,
                $snapshotDate,
                isset($proposedMeta['pension_category']) && is_string($proposedMeta['pension_category']) ? $proposedMeta['pension_category'] : null
            );
            $balanceCheck = AiDocumentExtractor::verifyPensionSnapshot($pensionAccounts, $documentTotalSek);
            $parseStats = self::computePensionAccountStats($pensionAccounts);
            $acctEval = $this->evaluatePensionDocumentAccounts($familyId, $sourceName, $pensionAccounts, $currentUserId, $isAdmin);

            $gateReasons = $this->buildDocumentGateReasons(
                $blueprintSource,
                $matchedProfileName,
                $targetDomain,
                $balanceCheck,
                $confidencePct,
                [],
                $acctEval['unknown_accounts'],
                $acctEval['needs_default_account'],
                $parseStats['invalid_count']
            );

            return [
                'extraction_mode'       => 'AI_DOCUMENT',
                'source_name'           => $sourceName,
                'target_domain'         => $targetDomain,
                'snapshot_date'         => $snapshotDate,
                'document_total_sek'    => $documentTotalSek,
                'pension_accounts'      => $this->buildPensionAccountsForClient($pensionAccounts, $acctEval['known_accounts'], $acctEval['resolution_map'], $acctEval['bidx_by_row_no']),
                'rows'                  => [],
                'balance_check'         => $balanceCheck,
                'parse_stats'           => $parseStats,
                'gate_reasons'          => $gateReasons,
                'known_accounts'        => $acctEval['known_accounts'],
                'known_accounts_count'  => count($acctEval['known_accounts']),
                'unknown_accounts'      => $this->stripPensionUnknownIdentifiers($acctEval['unknown_accounts'], $currentUserId),
                'ignored_accounts'      => $acctEval['ignored_accounts'],
                'needs_default_account' => $acctEval['needs_default_account'],
            ];
        }

        $invertSign = !empty($input['invert_amount_sign']);
        $suggestedCategory = (string) ($proposedMeta['suggested_account_category'] ?? 'LIQUID_BANK');
        $docAcctId = isset($payload['document_account_identifier']) && is_string($payload['document_account_identifier'])
            ? $payload['document_account_identifier']
            : null;
        $docAcctName = isset($payload['document_account_name']) && is_string($payload['document_account_name'])
            ? $payload['document_account_name']
            : null;

        $rawInputRows = isset($input['rows']) && is_array($input['rows'])
            ? $input['rows']
            : (is_array($payload['rows'] ?? null) ? $payload['rows'] : []);

        $mergedInputRows = $this->restoreAiRowAccountIdentifiers($rawInputRows, is_array($payload['rows'] ?? null) ? $payload['rows'] : []);
        $effectiveRows = AiDocumentExtractor::sanitizeRows($mergedInputRows, $targetDomain, $snapshotDate, $invertSign);
        $balanceCheck = AiDocumentExtractor::verifyRunningBalances($effectiveRows, $targetDomain);
        $parseStats = self::computeAiRowStats($effectiveRows);
        $acctEval = $this->evaluateAiDocumentAccounts($familyId, $sourceName, $effectiveRows, $docAcctId, $docAcctName, $suggestedCategory, $currentUserId);

        $gateReasons = $this->buildDocumentGateReasons(
            $blueprintSource,
            $matchedProfileName,
            $targetDomain,
            $balanceCheck,
            $confidencePct,
            [],
            $acctEval['unknown_accounts'],
            $acctEval['needs_default_account'],
            $parseStats['invalid_count']
        );

        $baseRowsForUi = $invertSign
            ? AiDocumentExtractor::sanitizeRows($mergedInputRows, $targetDomain, $snapshotDate, false)
            : $effectiveRows;
        foreach ($baseRowsForUi as $i => &$rowUi) {
            $rowUi['effective_amount'] = $effectiveRows[$i]['amount'] ?? $rowUi['amount'];
        }
        unset($rowUi);

        return [
            'extraction_mode'       => 'AI_DOCUMENT',
            'source_name'           => $sourceName,
            'target_domain'         => $targetDomain,
            'snapshot_date'         => $snapshotDate,
            'invert_amount_sign'    => $invertSign,
            'rows'                  => $this->maskAiRowsForClient($baseRowsForUi),
            'pension_accounts'      => [],
            'balance_check'         => $balanceCheck,
            'parse_stats'           => $parseStats,
            'gate_reasons'          => $gateReasons,
            'known_accounts'        => $acctEval['known_accounts'],
            'known_accounts_count'  => count($acctEval['known_accounts']),
            'unknown_accounts'      => $this->stripAiAccountRawIdentifiers($acctEval['unknown_accounts'], $currentUserId),
            'ignored_accounts'      => $acctEval['ignored_accounts'],
            'needs_default_account' => $acctEval['needs_default_account'],
        ];
    }

    /**
     * Bekräftar en Spår 2 dokument-staging-session:
     *   - Om `save_blueprint = true`: sanitiserar (0 PII!) och sparar verifierad mall i `import_profiles`
     *     och länkar `import_batches.import_profile_id`.
     *   - För `PENSION_SNAPSHOT`: committar via `dispatchMinPensionSnapshot()` (saldon, fondpositioner,
     *     `daily_prices`, `pension_account_plans` utan att skriva över manuella uttagsplaner).
     *   - För övriga 4 domäner: committar via `CanonicalImportDispatcher::dispatch()`.
     *   - Nollställer alltid `payload_enc = ''` och `source_document_enc = NULL`.
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed> $proposedMeta
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $confirmPayload
     * @return array<string, mixed>
     */
    private function confirmAiDocumentSession(
        TenantContext $ctx,
        array $session,
        array $proposedMeta,
        array $payload,
        array $confirmPayload
    ): array {
        $familyId = $ctx->requireFamilyId();

        $sourceName = isset($confirmPayload['source_name']) && trim((string) $confirmPayload['source_name']) !== ''
            ? mb_substr(PiiScrubber::scrubString(trim((string) $confirmPayload['source_name'])), 0, 80)
            : (string) ($proposedMeta['source_name'] ?? 'Okänd källa');

        $rawDomain = strtoupper(trim((string) ($confirmPayload['target_domain'] ?? $proposedMeta['target_domain'] ?? 'BANK_TRANSACTIONS')));
        $targetDomain = in_array($rawDomain, AiDocumentExtractor::ALLOWED_DOMAINS, true) ? $rawDomain : 'BANK_TRANSACTIONS';

        $snapshotDateRaw = isset($confirmPayload['snapshot_date']) && is_scalar($confirmPayload['snapshot_date'])
            ? trim((string) $confirmPayload['snapshot_date'])
            : (string) ($proposedMeta['snapshot_date'] ?? '');
        $snapshotDate = $snapshotDateRaw !== '' ? BankRowNormalizer::normalizeDate($snapshotDateRaw) : null;

        $fileKind = (string) ($payload['file_kind'] ?? $session['file_kind'] ?? 'PDF_AI');
        $matchedProfileId = isset($proposedMeta['matched_profile_id']) && (int) $proposedMeta['matched_profile_id'] > 0
            ? (int) $proposedMeta['matched_profile_id']
            : (isset($session['matched_profile_id']) && (int) $session['matched_profile_id'] > 0 ? (int) $session['matched_profile_id'] : null);

        // Förbered & (valfritt) spara verifierad PII-fri dokumentmall i import_profiles
        $canSaveBlueprint = $ctx->isFamilyAdmin() || $targetDomain === 'PENSION_SNAPSHOT';
        $saveBlueprint = !empty($confirmPayload['save_blueprint']) && $canSaveBlueprint;
        $linkedProfileId = $matchedProfileId;
        $profileSaved = false;

        $saveBlueprintNow = function () use ($ctx, $proposedMeta, $confirmPayload, $sourceName, $targetDomain, $fileKind, $matchedProfileId, &$linkedProfileId, &$profileSaved, $saveBlueprint): void {
            if (!$saveBlueprint) {
                return;
            }
            $baseBp = is_array($proposedMeta['blueprint'] ?? null) ? $proposedMeta['blueprint'] : [];
            $bpEdits = is_array($confirmPayload['blueprint'] ?? null) ? $confirmPayload['blueprint'] : [];
            $bpEdits['source_name'] = $bpEdits['source_name'] ?? $sourceName;
            $bpEdits['target_domain'] = $bpEdits['target_domain'] ?? $targetDomain;
            $finalBp = DocumentTemplateService::mergeAndSanitizeBlueprint($baseBp, $bpEdits);

            $saved = $this->templateService->saveVerifiedBlueprint(
                $ctx,
                $finalBp,
                in_array($fileKind, DocumentTemplateService::DOCUMENT_FILE_KINDS, true) ? $fileKind : 'PDF_AI',
                false,
                $matchedProfileId
            );
            if (!empty($saved['id'])) {
                $linkedProfileId = (int) $saved['id'];
                $profileSaved = true;
            }
        };

        if ($targetDomain === 'PENSION_SNAPSHOT') {
            $origAccounts = is_array($payload['pension_accounts'] ?? null) ? $payload['pension_accounts'] : [];
            $inputAccounts = isset($confirmPayload['pension_accounts']) && is_array($confirmPayload['pension_accounts'])
                ? $confirmPayload['pension_accounts']
                : $origAccounts;
            $restoredAccounts = $this->restorePensionAccountIdentifiers($inputAccounts, $origAccounts);
            $pensionAccounts = AiDocumentExtractor::sanitizePensionAccounts(
                $restoredAccounts,
                $snapshotDate,
                isset($proposedMeta['pension_category']) && is_string($proposedMeta['pension_category']) ? $proposedMeta['pension_category'] : null
            );
            $validAccounts = array_values(array_filter($pensionAccounts, static fn (array $a): bool => !empty($a['is_valid'])));
            if ($validAccounts === []) {
                throw new RuntimeException('Inga giltiga pensionskonton att importera. Kontrollera bolagsnamn, värdedatum och kapital.');
            }

            $rawDocTotal = array_key_exists('document_total_sek', $confirmPayload)
                ? (is_scalar($confirmPayload['document_total_sek']) ? trim((string) $confirmPayload['document_total_sek']) : '')
                : (string) ($payload['document_total_sek'] ?? $proposedMeta['document_total_sek'] ?? '');
            $documentTotalSek = $rawDocTotal !== '' ? BankRowNormalizer::normalizeAmount($rawDocTotal) : null;
            $balanceCheck = AiDocumentExtractor::verifyPensionSnapshot($pensionAccounts, $documentTotalSek);

            $acctEval = $this->evaluatePensionDocumentAccounts($familyId, $sourceName, $pensionAccounts, $ctx->userId, $ctx->isFamilyAdmin());
            $rawAcctByBidx = $acctEval['detected_by_bidx'];
            $accountDecisions = is_array($confirmPayload['account_decisions'] ?? null) ? $confirmPayload['account_decisions'] : [];
            $explicitResMap = [];

            // Verkställ kontobeslut per konto (använd respektive försäkrings riktiga bolagsnamn som sourceName!)
            foreach ($accountDecisions as $mapKey => $decision) {
                if (!is_array($decision)) {
                    continue;
                }
                $matchedEntry = null;
                $matchedBidx = null;
                $candKey = trim((string) ($decision['account_key'] ?? ''));
                $candBidx = trim((string) ($decision['bidx'] ?? ''));
                foreach ($rawAcctByBidx as $b => $entry) {
                    if (($candBidx !== '' && $b === $candBidx)
                        || ($candKey !== '' && ($entry['account_key'] ?? '') === $candKey)
                        || (string) $mapKey === $b
                        || (string) $mapKey === (string) ($entry['account_key'] ?? '')
                    ) {
                        $matchedBidx = (string) $b;
                        $matchedEntry = $entry;
                        break;
                    }
                }
                if ($matchedEntry === null || $matchedBidx === null) {
                    continue;
                }
                $entryInst = trim((string) ($matchedEntry['institution'] ?? $sourceName));
                if ($entryInst === '') {
                    $entryInst = $sourceName;
                }
                $singleRes = $this->applyAccountDecisions($ctx, $familyId, $entryInst, [$matchedBidx => $decision], [$matchedBidx => $matchedEntry]);
                foreach ($singleRes as $rk => $aid) {
                    $explicitResMap[$rk] = $aid;
                }
            }

            $finalResMap = array_merge($acctEval['resolution_map'], $explicitResMap);
            $resolvedEntries = [];
            $skippedIgnored = 0;
            $unresolved = [];

            foreach ($pensionAccounts as $acc) {
                if (empty($acc['is_valid'])) {
                    continue;
                }
                $rowNo = (int) ($acc['row_no'] ?? 0);
                $bidx = (string) ($acctEval['bidx_by_row_no'][$rowNo] ?? '');
                $acctKey = CanonicalImportDispatcher::computeStableAccountKey($familyId, (string) ($acc['account_identifier'] ?? ''));
                $mappedId = null;
                if ($bidx !== '' && array_key_exists($bidx, $finalResMap)) {
                    $mappedId = (int) $finalResMap[$bidx];
                } elseif (array_key_exists($acctKey, $finalResMap)) {
                    $mappedId = (int) $finalResMap[$acctKey];
                }

                if ($mappedId === 0) {
                    $skippedIgnored++;
                    continue;
                }
                if ($mappedId === null || $mappedId < 0) {
                    $unresolved[] = trim(((string) ($acc['institution'] ?? '')) . ' ' . ((string) ($acc['product_name'] ?? '')));
                    continue;
                }
                if (!$this->visibility->canManageAccount($familyId, $ctx->userId, $ctx->actorRole(), $mappedId)) {
                    throw new RuntimeException('Endast kontots ägare får importera data till detta pensionskonto.', 403);
                }

                $acc['target_account_id'] = $mappedId;
                $acc['policy_number'] = (string) ($acc['account_identifier'] ?? '');
                $resolvedEntries[] = $acc;
            }

            if ($unresolved !== []) {
                throw new RuntimeException(
                    'Följande pensionskonton saknar beslut i Steg B: ' . implode(', ', array_slice($unresolved, 0, 5)) . '.',
                    422
                );
            }

            $saveBlueprintNow();

            $receipt = $this->dispatcher->dispatchMinPensionSnapshot($ctx, $resolvedEntries, [
                'filename'                 => (string) $session['original_filename_clean'],
                'file_hash_sha256'         => $payload['file_hash_sha256'] ?? null,
                'source_name'              => $sourceName,
                'import_profile_id'        => $linkedProfileId,
                'pension_category'         => (string) ($proposedMeta['pension_category'] ?? 'OCCUPATIONAL'),
                'skipped_ignored_accounts' => $skippedIgnored,
            ]);

            if ($linkedProfileId !== null && $linkedProfileId > 0) {
                try {
                    $this->matcher->touchLastUsed($linkedProfileId);
                } catch (\Throwable $e) {
                    Response::logError($e);
                }
            }

            $this->finalizeStagingSession((int) $session['id'], $familyId, 'COMMITTED');

            $receipt['status'] = (string) ($receipt['status'] ?? 'COMMITTED');
            $receipt['extraction_mode'] = 'AI_DOCUMENT';
            $receipt['source_name'] = $sourceName;
            $receipt['profile_saved'] = $profileSaved;
            $receipt['import_profile_id'] = $linkedProfileId;
            $receipt['balance_check'] = $balanceCheck;
            return $receipt;
        }

        // Övriga 4 kanoniska måldomäner
        $invertSign = !empty($confirmPayload['invert_amount_sign']);
        $suggestedCategory = (string) ($proposedMeta['suggested_account_category'] ?? 'LIQUID_BANK');
        $docAcctId = isset($payload['document_account_identifier']) && is_string($payload['document_account_identifier'])
            ? $payload['document_account_identifier']
            : null;
        $docAcctName = isset($payload['document_account_name']) && is_string($payload['document_account_name'])
            ? $payload['document_account_name']
            : null;

        $rawInputRows = isset($confirmPayload['rows']) && is_array($confirmPayload['rows'])
            ? $confirmPayload['rows']
            : (is_array($payload['rows'] ?? null) ? $payload['rows'] : []);

        $mergedInputRows = $this->restoreAiRowAccountIdentifiers($rawInputRows, is_array($payload['rows'] ?? null) ? $payload['rows'] : []);
        $sanitizedRows = AiDocumentExtractor::sanitizeRows($mergedInputRows, $targetDomain, $snapshotDate, $invertSign);
        $validRows = array_values(array_filter($sanitizedRows, static fn (array $r): bool => !empty($r['is_valid'])));

        if ($validRows === []) {
            throw new RuntimeException('Inga giltiga rader att importera. Kontrollera datum och belopp.');
        }

        $balanceCheck = AiDocumentExtractor::verifyRunningBalances($sanitizedRows, $targetDomain);

        $fallbackAcctId = isset($confirmPayload['default_account_id']) && (int) $confirmPayload['default_account_id'] > 0
            ? (int) $confirmPayload['default_account_id']
            : null;
        if ($fallbackAcctId !== null) {
            $this->assertImportTargetAccountAllowed($ctx, $fallbackAcctId, 'Valt målkonto tillhör inte din familj.');
        }

        $acctEval = $this->evaluateAiDocumentAccounts($familyId, $sourceName, $sanitizedRows, $docAcctId, $docAcctName, $suggestedCategory, $ctx->userId);
        $rawAcctByBidx = $acctEval['detected_by_bidx'];
        if (isset($payload['bidx_to_raw']) && is_array($payload['bidx_to_raw'])) {
            foreach ($payload['bidx_to_raw'] as $bidx => $rawId) {
                if (!isset($rawAcctByBidx[$bidx]) && is_string($rawId) && $rawId !== '') {
                    $rawAcctByBidx[$bidx] = [
                        'bidx'           => (string) $bidx,
                        'raw_identifier' => $rawId,
                        'label_masked'   => $this->crypto->formatAccountIdentifierLabel($rawId),
                        'row_count'      => 0,
                    ];
                }
            }
        }

        $accountDecisions = is_array($confirmPayload['account_decisions'] ?? null) ? $confirmPayload['account_decisions'] : [];
        $explicitResolutionMap = $this->applyAccountDecisions($ctx, $familyId, $sourceName, $accountDecisions, $rawAcctByBidx);
        $finalResMap = array_merge($acctEval['resolution_map'], $explicitResolutionMap);

        $finalParse = $this->buildCanonicalParseFromAiRows(
            $familyId,
            $sourceName,
            $targetDomain,
            $sanitizedRows,
            $docAcctId,
            $finalResMap,
            $fallbackAcctId
        );

        if (!$ctx->isFamilyAdmin()) {
            foreach ($finalResMap as $mappedAid) {
                if ((int) $mappedAid > 0) {
                    $this->assertMemberOwnsPensionAccount($ctx, (int) $mappedAid);
                }
            }
        }

        $hasRoutedRow = false;
        foreach ($finalParse['rows'] as $fr) {
            if (empty($fr['ignored']) && !empty($fr['valid']) && !empty($fr['account_id']) && (int) $fr['account_id'] > 0) {
                $hasRoutedRow = true;
                break;
            }
        }
        if (!$hasRoutedRow && $finalParse['ignored_count'] === 0) {
            throw new RuntimeException('Kunde inte koppla raderna till något konto. Välj ett målkonto i Steg B.');
        }

        $saveBlueprintNow();

        $effectiveProfile = [
            'id'                 => $linkedProfileId,
            'source_name'        => $sourceName,
            'target_domain'      => $targetDomain,
            'default_account_id' => $fallbackAcctId,
        ];

        $batchSourceType = $targetDomain === 'ACCOUNT_BALANCES'
            ? 'ACCOUNT_BALANCES'
            : ($fileKind === 'OCR_VISION' ? 'VISION_OCR' : 'AI_DOCUMENT');

        $rawClosingOverride = $confirmPayload['closing_balance_sek']
            ?? $confirmPayload['closing_balance']
            ?? $confirmPayload['ending_balance']
            ?? ($payload['closing_balance_sek'] ?? $proposedMeta['closing_balance_sek'] ?? null);
        $closingBalanceSek = (is_scalar($rawClosingOverride) && trim((string) $rawClosingOverride) !== '')
            ? BankRowNormalizer::normalizeAmount((string) $rawClosingOverride)
            : null;
        $rawClosingDateOverride = $confirmPayload['closing_balance_date']
            ?? ($payload['closing_balance_date'] ?? $proposedMeta['closing_balance_date'] ?? $snapshotDate);
        $closingBalanceDate = (is_scalar($rawClosingDateOverride) && trim((string) $rawClosingDateOverride) !== '')
            ? BankRowNormalizer::normalizeDate((string) $rawClosingDateOverride)
            : null;

        $receipt = $this->dispatcher->dispatch($ctx, $finalParse, $effectiveProfile, [
            'filename'             => (string) $session['original_filename_clean'],
            'file_hash_sha256'     => $payload['file_hash_sha256'] ?? null,
            'account_id'           => $fallbackAcctId,
            'import_profile_id'    => $linkedProfileId,
            'source_type'          => $batchSourceType,
            'invert_amount_sign'   => $invertSign,
            'closing_balance_sek'  => $closingBalanceSek,
            'closing_balance_date' => $closingBalanceDate,
        ]);

        if ($linkedProfileId !== null && $linkedProfileId > 0) {
            try {
                $this->matcher->touchLastUsed($linkedProfileId);
            } catch (\Throwable $e) {
                Response::logError($e);
            }
        }

        $this->finalizeStagingSession((int) $session['id'], $familyId, 'COMMITTED');

        $receipt['status'] = (string) ($receipt['status'] ?? 'COMMITTED');
        $receipt['extraction_mode'] = 'AI_DOCUMENT';
        $receipt['source_name'] = $sourceName;
        $receipt['profile_saved'] = $profileSaved;
        $receipt['import_profile_id'] = $linkedProfileId;
        $receipt['balance_check'] = $balanceCheck;

        return $receipt;
    }

    /**
     * Utvärderar pensionskonton för Steg B med Blind Index per riktigt pensionsbolag
     * (`institution` + `account_identifier`) och fallback till källnamn (t.ex. `minPension`).
     *
     * @param list<array<string, mixed>> $pensionAccounts
     * @return array{
     *   resolution_map: array<string, int>,
     *   bidx_by_row_no: array<int, string>,
     *   known_accounts: list<array<string, mixed>>,
     *   unknown_accounts: list<array<string, mixed>>,
     *   ignored_accounts: list<array<string, mixed>>,
     *   needs_default_account: bool,
     *   detected_by_bidx: array<string, array<string, mixed>>,
     *   bidx_to_raw: array<string, string>
     * }
     */
    private function evaluatePensionDocumentAccounts(
        int $familyId,
        string $sourceName,
        array $pensionAccounts,
        ?int $currentUserId,
        bool $isAdmin
    ): array {
        $detected = [];
        $bidxByRowNo = [];
        $bidxToRaw = [];
        $resolutionMap = [];
        $known = [];
        $unknown = [];
        $ignored = [];

        $hasOwnerCol = $this->visibility->hasOwnerColumn();
        $ownerSel = $hasOwnerCol ? ', owner_user_id' : ', NULL AS owner_user_id';

        $ignoredStmt = $this->db()->prepare(
            'SELECT id FROM ignored_external_accounts WHERE family_id = :fid AND account_number_bidx = :bidx LIMIT 1'
        );
        $aliasStmt = $this->db()->prepare(
            'SELECT account_id FROM account_import_aliases WHERE family_id = :fid AND alias_bidx = :bidx LIMIT 1'
        );
        $acctByBidxStmt = $this->db()->prepare(
            "SELECT id, display_name, account_number_masked, account_category{$ownerSel}
             FROM accounts
             WHERE family_id = :fid AND account_number_bidx = :bidx AND is_active = 1
             LIMIT 1"
        );
        $acctByIdStmt = $this->db()->prepare(
            "SELECT id, display_name, account_number_masked, account_category{$ownerSel}
             FROM accounts
             WHERE id = :id AND family_id = :fid AND is_active = 1
             LIMIT 1"
        );

        foreach ($pensionAccounts as $idx => $acc) {
            if (!is_array($acc)) {
                continue;
            }
            $rowNo = (int) ($acc['row_no'] ?? ($idx + 1));
            $inst = trim((string) ($acc['institution'] ?? ''));
            if ($inst === '') {
                $inst = $sourceName !== '' ? $sourceName : 'Pensionsbolag';
            }
            $prod = trim((string) ($acc['product_name'] ?? 'Pension'));
            $rawId = trim((string) ($acc['account_identifier'] ?? ''));
            if ($rawId === '') {
                $rawId = sprintf('PENSION:%d', $rowNo);
            }

            $primaryBidx = $this->crypto->buildSourceAccountBlindIndex($familyId, $inst, $rawId);
            $sourceFallbackBidx = strcasecmp($inst, $sourceName) !== 0 && $sourceName !== ''
                ? $this->crypto->buildSourceAccountBlindIndex($familyId, $sourceName, $rawId)
                : $primaryBidx;
            $minPensionFallbackBidx = strcasecmp($inst, 'minPension') !== 0 && strcasecmp($sourceName, 'minPension') !== 0
                ? $this->crypto->buildSourceAccountBlindIndex($familyId, 'minPension', $rawId)
                : null;

            $acctKey = CanonicalImportDispatcher::computeStableAccountKey($familyId, $rawId);
            $masked = $this->crypto->formatAccountIdentifierLabel($rawId);
            $fundsCount = is_array($acc['funds'] ?? null) ? count($acc['funds']) : 0;
            $rowCount = max(1, $fundsCount);

            $bidxByRowNo[$rowNo] = $primaryBidx;
            $bidxToRaw[$primaryBidx] = $rawId;

            if (isset($detected[$primaryBidx])) {
                $detected[$primaryBidx]['row_count'] += $rowCount;
                continue;
            }

            $entry = [
                'bidx'           => $primaryBidx,
                'account_key'    => $acctKey,
                'label_masked'   => $masked,
                'raw_identifier' => $rawId,
                'row_count'      => $rowCount,
                'institution'    => $inst,
                'product_name'   => $prod,
                'pension_meta'   => [
                    'pension_category'             => (string) ($acc['pension_category'] ?? 'OCCUPATIONAL'),
                    'pension_subtype'              => (string) ($acc['pension_subtype'] ?? 'TRADITIONAL'),
                    'capital_sek'                  => (string) ($acc['capital_sek'] ?? '0.00'),
                    'value_date'                   => (string) ($acc['value_date'] ?? ''),
                    'funds_count'                  => $fundsCount,
                    'agreed_payout_start_month'    => $acc['agreed_payout_start_month'] ?? null,
                    'agreed_payout_duration_type'  => (string) ($acc['agreed_payout_duration_type'] ?? 'LIFETIME'),
                    'agreed_payout_duration_years' => $acc['agreed_payout_duration_years'] ?? null,
                    'earned_monthly_pension_sek'   => $acc['earned_monthly_pension_sek'] ?? null,
                ],
            ];
            $detected[$primaryBidx] = $entry;

            $candidateBidxs = array_values(array_unique(array_filter([
                $primaryBidx,
                $sourceFallbackBidx,
                $minPensionFallbackBidx,
            ])));

            $isIgnored = false;
            foreach ($candidateBidxs as $tryBidx) {
                $ignoredStmt->execute([':fid' => $familyId, ':bidx' => $tryBidx]);
                if ($ignoredStmt->fetch() !== false) {
                    $isIgnored = true;
                    break;
                }
            }
            if ($isIgnored) {
                $resolutionMap[$primaryBidx] = 0;
                $resolutionMap[$acctKey] = 0;
                $ignored[] = [
                    'bidx'         => $primaryBidx,
                    'label_masked' => $masked,
                    'institution'  => $inst,
                    'product_name' => $prod,
                    'row_count'    => $rowCount,
                ];
                continue;
            }

            $matchedRow = false;
            foreach ($candidateBidxs as $tryBidx) {
                $aliasStmt->execute([':fid' => $familyId, ':bidx' => $tryBidx]);
                $aliasAid = $aliasStmt->fetchColumn();
                if ($aliasAid !== false) {
                    $acctByIdStmt->execute([':id' => (int) $aliasAid, ':fid' => $familyId]);
                    $matchedRow = $acctByIdStmt->fetch();
                    if (is_array($matchedRow)) {
                        break;
                    }
                }
                $acctByBidxStmt->execute([':fid' => $familyId, ':bidx' => $tryBidx]);
                $matchedRow = $acctByBidxStmt->fetch();
                if (is_array($matchedRow)) {
                    break;
                }
            }

            if (is_array($matchedRow)) {
                $matchedCat = strtoupper((string) ($matchedRow['account_category'] ?? ''));
                $matchedOwnerId = $matchedRow['owner_user_id'] !== null ? (int) $matchedRow['owner_user_id'] : 0;
                if ($matchedCat === 'PENSION' && $currentUserId !== null && $matchedOwnerId !== $currentUserId) {
                    throw new RuntimeException('Dokumentet innehåller ett privat pensionskonto som tillhör en annan familjemedlem och kan inte importeras av dig.', 403);
                }
                $resolutionMap[$primaryBidx] = (int) $matchedRow['id'];
                $resolutionMap[$acctKey] = (int) $matchedRow['id'];
                $known[] = [
                    'bidx'             => $primaryBidx,
                    'account_key'      => $acctKey,
                    'account_id'       => (int) $matchedRow['id'],
                    'account_category' => $matchedCat,
                    'display_name'     => (string) $matchedRow['display_name'],
                    'row_count'        => $rowCount,
                ];
                continue;
            }

            $smartMatch = $this->findSuggestedExistingAccount(
                $familyId,
                $inst,
                $rawId,
                'ACCOUNT_BALANCES',
                $currentUserId,
                $isAdmin
            );
            $suggestedName = ($inst !== '' && stripos($prod, $inst) === false)
                ? trim($inst . ' ' . $prod)
                : $prod;

            $entry['display_label'] = $masked;
            $entry['suggested_account_category'] = 'PENSION';
            $entry['suggested_institution'] = $inst;
            $entry['suggested_display_name'] = mb_substr($suggestedName, 0, 120);
            $entry['suggested_action'] = $smartMatch !== null ? 'LINK_EXISTING' : 'CREATE_NEW';
            $entry['suggested_target_account_id'] = $smartMatch !== null ? (int) $smartMatch['id'] : null;
            $entry['suggested_match_label'] = $smartMatch !== null ? (string) $smartMatch['label'] : null;
            $entry['suggested_match_reason'] = $smartMatch !== null ? (string) $smartMatch['reason'] : null;
            $unknown[] = $entry;
        }

        return [
            'resolution_map'        => $resolutionMap,
            'bidx_by_row_no'        => $bidxByRowNo,
            'known_accounts'        => $known,
            'unknown_accounts'      => $unknown,
            'ignored_accounts'      => $ignored,
            'needs_default_account' => false,
            'detected_by_bidx'      => $detected,
            'bidx_to_raw'           => $bidxToRaw,
        ];
    }

    /**
     * @param array<string, mixed> $proposedMeta
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $pensionAccounts
     * @param array<string, mixed> $balanceCheck
     * @param array<string, int> $parseStats
     * @param array<string, mixed> $acctEval
     * @param list<string> $gateReasons
     * @return array<string, mixed>
     */
    private function buildAiDocumentGateResponse(
        TenantContext $ctx,
        int $sessionId,
        string $stagingToken,
        string $filenameClean,
        string $fileKind,
        string $mimeType,
        array $proposedMeta,
        array $rows,
        array $pensionAccounts,
        array $balanceCheck,
        array $parseStats,
        array $acctEval,
        array $gateReasons,
        string $expiresAt,
        bool $sourceDeleted,
        string $billingCostUsd
    ): array {
        $familyId = $ctx->requireFamilyId();
        $targetDomain = (string) ($proposedMeta['target_domain'] ?? 'BANK_TRANSACTIONS');
        $blueprintSource = (string) ($proposedMeta['blueprint_source'] ?? 'NEW_PROPOSED');
        $canSaveBlueprint = $ctx->isFamilyAdmin() || $targetDomain === 'PENSION_SNAPSHOT';
        $defaultSaveBlueprint = $canSaveBlueprint && in_array($blueprintSource, ['NEW_PROPOSED', 'REFINED'], true);

        $unknownForUi = $targetDomain === 'PENSION_SNAPSHOT'
            ? $this->stripPensionUnknownIdentifiers($acctEval['unknown_accounts'], $ctx->userId)
            : $this->stripAiAccountRawIdentifiers($acctEval['unknown_accounts'], $ctx->userId);

        $clientPensionAccounts = $targetDomain === 'PENSION_SNAPSHOT'
            ? $this->buildPensionAccountsForClient(
                $pensionAccounts,
                $acctEval['known_accounts'],
                $acctEval['resolution_map'],
                $acctEval['bidx_by_row_no'] ?? []
            )
            : [];

        return [
            'status'                     => 'NEEDS_CONFIRMATION',
            'extraction_mode'            => 'AI_DOCUMENT',
            'staging_session_id'         => $sessionId,
            'staging_token'              => $stagingToken,
            'can_confirm'                => true,
            'can_refine'                 => $canSaveBlueprint,
            'can_save_blueprint'         => $canSaveBlueprint,
            'default_save_blueprint'     => $defaultSaveBlueprint,
            'member_pension_only_mode'   => !$ctx->isFamilyAdmin(),
            'current_user_id'            => $ctx->userId,
            'family_members'             => $this->visibility->listActiveFamilyMembers($familyId),
            'rb_message'                 => $ctx->isFamilyAdmin()
                ? null
                : 'Som familjemedlem kan du importera, förfina mallar för och skapa dina egna privata pensionskonton (PENSION). Delade familjekonton kräver Familjeadministratör.',
            'filename'                   => $filenameClean,
            'file_kind'                  => $fileKind,
            'mime_type'                  => $mimeType,
            'source_deleted'             => $sourceDeleted,
            'ai_used'                    => true,
            'ai_workflow_used'           => (string) ($proposedMeta['ai_workflow_used'] ?? 'analyze_document_template'),
            'billing_cost_usd'           => $billingCostUsd,
            'blueprint_source'           => $blueprintSource,
            'blueprint'                  => $proposedMeta['blueprint'] ?? null,
            'matched_profile_id'         => $proposedMeta['matched_profile_id'] ?? null,
            'matched_profile_name'       => $proposedMeta['matched_profile_name'] ?? null,
            'matched_profile_is_global'  => !empty($proposedMeta['matched_profile_is_global']),
            'match_reason'               => $proposedMeta['match_reason'] ?? null,
            'source_name'                => (string) ($proposedMeta['source_name'] ?? 'Okänd källa'),
            'target_domain'              => $targetDomain,
            'suggested_account_category' => (string) ($proposedMeta['suggested_account_category'] ?? 'LIQUID_BANK'),
            'document_account_name'      => $proposedMeta['document_account_name'] ?? null,
            'snapshot_date'              => $proposedMeta['snapshot_date'] ?? null,
            'pension_category'           => $proposedMeta['pension_category'] ?? null,
            'document_total_sek'         => $proposedMeta['document_total_sek'] ?? null,
            'invert_amount_sign'         => false,
            'confidence_pct'             => (int) ($proposedMeta['confidence_pct'] ?? 0),
            'uncertainties'              => is_array($proposedMeta['uncertainties'] ?? null) ? $proposedMeta['uncertainties'] : [],
            'summary'                    => (string) ($proposedMeta['summary'] ?? ''),
            'gate_reasons'               => $gateReasons,
            'requires_format_step'       => true,
            'requires_account_step'      => ($acctEval['unknown_accounts'] !== [] || $acctEval['needs_default_account']),
            'needs_default_account'      => $acctEval['needs_default_account'],
            'rows'                       => $this->maskAiRowsForClient($rows),
            'pension_accounts'           => $clientPensionAccounts,
            'balance_check'              => $balanceCheck,
            'parse_stats'                => $parseStats,
            'known_accounts'             => $acctEval['known_accounts'],
            'known_accounts_count'       => count($acctEval['known_accounts']),
            'unknown_accounts'           => $unknownForUi,
            'ignored_accounts'           => $acctEval['ignored_accounts'],
            'family_accounts'            => $this->loadFamilyAccountsForUi($familyId, $ctx->userId, $ctx->isFamilyAdmin()),
            'expires_at'                 => $expiresAt,
        ];
    }

    /**
     * @param list<string> $uncertainties
     * @param list<array<string, mixed>> $unknownAccounts
     * @param array<string, mixed> $balanceCheck
     * @return list<string>
     */
    private function buildDocumentGateReasons(
        string $blueprintSource,
        ?string $matchedProfileName,
        string $targetDomain,
        array $balanceCheck,
        int $confidencePct,
        array $uncertainties,
        array $unknownAccounts,
        bool $needsDefaultAccount,
        int $invalidCount
    ): array {
        $autoConfThreshold = Config::isLoaded()
            ? max(50, min(100, (int) Config::get('mindstudio.import_auto_confidence', 90)))
            : 90;

        $reasons = [];
        if (in_array($blueprintSource, ['MATCHED_PROFILE', 'AI_MATCHED_PROFILE'], true) && $matchedProfileName) {
            $reasons[] = sprintf('Matchade verifierad mall "%s" — AI-extraherat dokument kräver ändå snabb granskning före import.', $matchedProfileName);
        } elseif ($blueprintSource === 'REFINED') {
            $reasons[] = 'Mallen uppdaterades enligt din återkoppling — granska resultatet och spara mallen vid bekräftelse.';
        } else {
            $reasons[] = 'Nytt dokumentformat — en PII-fri dokumentmall föreslås. Granska regler och resultat innan import.';
        }

        if (($balanceCheck['status'] ?? '') === 'MISMATCH') {
            $label = $targetDomain === 'PENSION_SNAPSHOT' ? 'Kontrollsummeavvikelse' : 'Saldoavvikelse';
            $reasons[] = (string) ($balanceCheck['message'] ?? $label . ' upptäckt — kontrollera raderna eller förfina mallen.');
        }
        if ($confidencePct > 0 && $confidencePct < $autoConfThreshold) {
            $reasons[] = sprintf(
                'AI-konfidens %d %% ligger under gränsen (%d %%) — granska resultatet noga.',
                $confidencePct,
                $autoConfThreshold
            );
        }
        foreach ($uncertainties as $u) {
            $reasons[] = 'AI-osäkerhet: ' . $u;
        }
        if ($unknownAccounts !== []) {
            $reasons[] = sprintf(
                '%d nya eller okända konton hittades i dokumentet och kräver beslut i Steg B.',
                count($unknownAccounts)
            );
        }
        if ($needsDefaultAccount) {
            $reasons[] = 'Dokumentet saknar kontonummer — välj vilket målkonto det tillhör i Steg B.';
        }
        if ($invalidCount > 0) {
            $reasons[] = sprintf('%d post(er) saknar giltiga fält — rätta, ta bort eller förfina mallen.', $invalidCount);
        }

        return array_values(array_unique($reasons));
    }

    /**
     * @param array<string, mixed> $proposedMeta
     * @param list<string> $gateReasons
     */
    private function insertDocumentStagingSession(
        string $tokenHash,
        int $familyId,
        int $userId,
        string $filenameClean,
        string $fileKind,
        ?int $matchedProfileId,
        array $proposedMeta,
        string $encryptedPayload,
        string $sourceDocumentEnc,
        array $gateReasons,
        string $expiresAt
    ): int {
        $hasMatched = CorporateActionEngine::hasColumn($this->db(), 'import_staging_sessions', 'matched_profile_id');
        $hasSourceDoc = CorporateActionEngine::hasColumn($this->db(), 'import_staging_sessions', 'source_document_enc');

        $cols = ['token_hash', 'family_id', 'created_by_user_id', 'original_filename_clean', 'file_kind'];
        $vals = [':th', ':fid', ':uid', ':fname', ':fk'];
        $params = [
            ':th'      => $tokenHash,
            ':fid'     => $familyId,
            ':uid'     => $userId,
            ':fname'   => $filenameClean,
            ':fk'      => $fileKind,
        ];

        if ($hasMatched) {
            $cols[] = 'matched_profile_id';
            $vals[] = ':mpid';
            $params[':mpid'] = $matchedProfileId;
        }
        $cols[] = 'proposed_profile_json';
        $vals[] = ':pjson';
        $params[':pjson'] = json_encode($proposedMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $cols[] = 'payload_enc';
        $vals[] = ':penc';
        $params[':penc'] = $encryptedPayload;

        if ($hasSourceDoc) {
            $cols[] = 'source_document_enc';
            $vals[] = ':sdoc';
            $params[':sdoc'] = $sourceDocumentEnc;
        }

        $cols[] = 'gate_reasons_json';
        $vals[] = ':reasons';
        $params[':reasons'] = json_encode($gateReasons, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';

        $cols[] = 'status';
        $vals[] = "'AWAITING_CONFIRMATION'";

        $cols[] = 'expires_at';
        $vals[] = ':exp';
        $params[':exp'] = $expiresAt;

        $sql = sprintf(
            'INSERT INTO import_staging_sessions (%s) VALUES (%s)',
            implode(', ', $cols),
            implode(', ', $vals)
        );
        $pdo = $this->db();
        $pdo->prepare($sql)->execute($params);
        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $proposedMeta
     * @param list<string> $gateReasons
     */
    private function updateDocumentStagingSession(
        int $sessionId,
        int $familyId,
        ?int $matchedProfileId,
        array $proposedMeta,
        string $encryptedPayload,
        array $gateReasons
    ): void {
        $hasMatched = CorporateActionEngine::hasColumn($this->db(), 'import_staging_sessions', 'matched_profile_id');
        $sets = [
            'proposed_profile_json = :pjson',
            'payload_enc = :penc',
            'gate_reasons_json = :reasons',
        ];
        $params = [
            ':pjson'   => json_encode($proposedMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            ':penc'    => $encryptedPayload,
            ':reasons' => json_encode($gateReasons, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
            ':id'      => $sessionId,
            ':fid'     => $familyId,
        ];
        if ($hasMatched) {
            $sets[] = 'matched_profile_id = :mpid';
            $params[':mpid'] = $matchedProfileId;
        }

        $this->db()->prepare(
            'UPDATE import_staging_sessions SET ' . implode(', ', $sets) . ' WHERE id = :id AND family_id = :fid'
        )->execute($params);
    }

    /**
     * Markerar en staging-session som COMMITTED/CANCELLED och nollställer alltid både
     * `payload_enc` och `source_document_enc = NULL`.
     */
    private function finalizeStagingSession(int $sessionId, int $familyId, string $status): void
    {
        $safeStatus = in_array($status, ['COMMITTED', 'CANCELLED', 'EXPIRED'], true) ? $status : 'CANCELLED';
        $hasSourceDoc = CorporateActionEngine::hasColumn($this->db(), 'import_staging_sessions', 'source_document_enc');
        try {
            $sql = $hasSourceDoc
                ? "UPDATE import_staging_sessions SET status = :st, payload_enc = '', source_document_enc = NULL WHERE id = :id AND family_id = :fid"
                : "UPDATE import_staging_sessions SET status = :st, payload_enc = '' WHERE id = :id AND family_id = :fid";
            $this->db()->prepare($sql)->execute([
                ':st'  => $safeStatus,
                ':id'  => $sessionId,
                ':fid' => $familyId,
            ]);
        } catch (\Throwable $e) {
            Response::logError($e);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{
     *   resolution_map: array<string, int>,
     *   known_accounts: list<array<string, mixed>>,
     *   unknown_accounts: list<array<string, mixed>>,
     *   ignored_accounts: list<array<string, mixed>>,
     *   needs_default_account: bool,
     *   detected_by_bidx: array<string, array<string, mixed>>,
     *   bidx_to_raw: array<string, string>
     * }
     */
    private function evaluateAiDocumentAccounts(
        int $familyId,
        string $sourceName,
        array $rows,
        ?string $docAcctId,
        ?string $docAcctName,
        string $suggestedCategory,
        ?int $currentUserId = null
    ): array {
        $detected = [];
        $bidxToRaw = [];
        foreach ($rows as $r) {
            $rawId = isset($r['account_identifier']) && is_string($r['account_identifier']) && trim($r['account_identifier']) !== ''
                ? trim($r['account_identifier'])
                : ($docAcctId !== null && trim($docAcctId) !== '' ? trim($docAcctId) : '');
            if ($rawId === '') {
                continue;
            }
            $bidx = $this->crypto->buildSourceAccountBlindIndex($familyId, $sourceName, $rawId);
            $bidxToRaw[$bidx] = $rawId;
            if (!isset($detected[$bidx])) {
                $detected[$bidx] = [
                    'bidx'           => $bidx,
                    'label_masked'   => $this->crypto->formatAccountIdentifierLabel($rawId),
                    'raw_identifier' => $rawId,
                    'row_count'      => 1,
                ];
            } else {
                $detected[$bidx]['row_count']++;
            }
        }

        if ($detected === [] && $docAcctId !== null && trim($docAcctId) !== '') {
            $rawId = trim($docAcctId);
            $bidx = $this->crypto->buildSourceAccountBlindIndex($familyId, $sourceName, $rawId);
            $bidxToRaw[$bidx] = $rawId;
            $detected[$bidx] = [
                'bidx'           => $bidx,
                'label_masked'   => $this->crypto->formatAccountIdentifierLabel($rawId),
                'raw_identifier' => $rawId,
                'row_count'      => count($rows),
            ];
        }

        $eval = $this->evaluateAccounts(
            $familyId,
            $sourceName,
            array_values($detected),
            ['profile_json' => ['account_source' => ['mode' => $detected === [] ? 'NONE' : 'COLUMN']]],
            null,
            $currentUserId
        );

        $ignoredList = [];
        foreach ($eval['resolution_map'] as $bidx => $acctId) {
            if ($acctId === 0 && isset($detected[$bidx])) {
                $ignoredList[] = [
                    'bidx'         => $bidx,
                    'label_masked' => (string) $detected[$bidx]['label_masked'],
                    'row_count'    => (int) $detected[$bidx]['row_count'],
                ];
            }
        }

        $enrichedUnknown = [];
        foreach ($eval['unknown_accounts'] as $ua) {
            $isPensionHint = self::looksLikePensionAccountName((string) ($docAcctName ?? ''))
                || self::looksLikePensionAccountName((string) ($ua['raw_identifier'] ?? ''))
                || self::looksLikePensionAccountName((string) ($ua['label_masked'] ?? ''));
            $enrichedUnknown[] = array_merge($ua, [
                'suggested_display_name'     => $docAcctName !== null && $docAcctName !== '' ? $docAcctName : ($sourceName . ' ' . $ua['label_masked']),
                'suggested_institution'      => $sourceName,
                'suggested_account_category' => $isPensionHint ? 'PENSION' : $suggestedCategory,
            ]);
        }

        return [
            'resolution_map'        => $eval['resolution_map'],
            'known_accounts'        => $eval['known_accounts'],
            'unknown_accounts'      => $enrichedUnknown,
            'ignored_accounts'      => $ignoredList,
            'needs_default_account' => ($detected === []),
            'detected_by_bidx'      => $detected,
            'bidx_to_raw'           => $bidxToRaw,
        ];
    }

    /**
     * Verkställer kontobeslut (LINK_EXISTING / CREATE_NEW / IGNORE_PERMANENT) och returnerar explicit upplösningskarta.
     *
     * @param array<string, mixed> $accountDecisions
     * @param array<string, array<string, mixed>> $rawAcctByBidx
     * @return array<string, int>
     */
    private function applyAccountDecisions(
        TenantContext $ctx,
        int $familyId,
        string $sourceName,
        array $accountDecisions,
        array $rawAcctByBidx
    ): array {
        $explicitResolutionMap = [];

        $byAccountKey = [];
        $byLabelLower = [];
        $labelCounts = [];
        foreach ($rawAcctByBidx as $rk => $da) {
            $ak = (string) ($da['account_key'] ?? '');
            if ($ak !== '') {
                $byAccountKey[$ak] = (string) $rk;
            }
            $lbl = mb_strtolower(trim((string) ($da['label_masked'] ?? '')), 'UTF-8');
            if ($lbl !== '') {
                $labelCounts[$lbl] = ($labelCounts[$lbl] ?? 0) + 1;
                $byLabelLower[$lbl] = (string) $rk;
            }
        }

        foreach ($accountDecisions as $mapKey => $decision) {
            if (!is_array($decision)) {
                continue;
            }
            $resolvedKey = null;
            $candAcctKey = trim((string) ($decision['account_key'] ?? $decision['external_ref'] ?? $decision['source_ref'] ?? ''));
            $candBidx = trim((string) ($decision['bidx'] ?? ''));
            $mapKeyStr = (string) $mapKey;

            if ($candAcctKey !== '' && isset($byAccountKey[$candAcctKey])) {
                $resolvedKey = $byAccountKey[$candAcctKey];
            } elseif (isset($byAccountKey[$mapKeyStr])) {
                $resolvedKey = $byAccountKey[$mapKeyStr];
            } elseif ($candBidx !== '' && isset($rawAcctByBidx[$candBidx])) {
                $resolvedKey = $candBidx;
            } elseif (isset($rawAcctByBidx[$mapKeyStr])) {
                $resolvedKey = $mapKeyStr;
            } else {
                $candLabel = trim((string) ($decision['label_masked'] ?? $decision['display_label'] ?? ''));
                if ($candLabel !== '') {
                    $lblKey = mb_strtolower($candLabel, 'UTF-8');
                    if (($labelCounts[$lblKey] ?? 0) === 1 && isset($byLabelLower[$lblKey])) {
                        $resolvedKey = $byLabelLower[$lblKey];
                    }
                }
            }
            if ($resolvedKey === null) {
                continue;
            }
            $action = strtoupper(trim((string) ($decision['action'] ?? $decision['decision'] ?? '')));
            $rawId = (string) $rawAcctByBidx[$resolvedKey]['raw_identifier'];
            $maskedLabel = (string) $rawAcctByBidx[$resolvedKey]['label_masked'];
            $resolvedAcctKey = (string) ($rawAcctByBidx[$resolvedKey]['account_key'] ?? '');
            $bidx = $resolvedKey;

            if (in_array($action, ['LINK_EXISTING', 'MAP_EXISTING', 'LINK_EXISTING_ACCOUNT'], true)) {
                $targetId = (int) ($decision['target_account_id'] ?? $decision['account_id'] ?? $decision['existing_account_id'] ?? 0);
                if ($targetId <= 0) {
                    throw new InvalidArgumentException('Välj ett befintligt målkonto för kontot "' . $maskedLabel . '" i Steg B.');
                }
                $this->assertImportTargetAccountAllowed($ctx, $targetId, 'Målkontot för koppling tillhör inte din familj.');
                $this->upsertAccountAlias($familyId, $targetId, $sourceName, (string) $bidx, $maskedLabel, 'LINK_EXISTING');
                $explicitResolutionMap[(string) $bidx] = $targetId;
                if ($resolvedAcctKey !== '') {
                    $explicitResolutionMap[$resolvedAcctKey] = $targetId;
                }
            } elseif ($action === 'CREATE_NEW' || $action === 'ADD_FAMILY_ACCOUNT') {
                $displayName = trim((string) ($decision['display_name'] ?? $decision['new_account_name'] ?? ''));
                if ($displayName === '') {
                    $shortInstFallback = self::deriveShortInstitutionName($sourceName);
                    $displayName = str_starts_with($maskedLabel, '****') && $shortInstFallback !== ''
                        ? ($shortInstFallback . ' ' . $maskedLabel)
                        : $maskedLabel;
                }
                $cat = strtoupper(trim((string) ($decision['account_category'] ?? 'LIQUID_BANK')));
                if (!in_array($cat, ImportFormatAnalyzer::VALID_ACCOUNT_CATEGORIES, true)) {
                    $cat = 'LIQUID_BANK';
                }
                $ownerUserId = null;
                if ($cat === 'PENSION') {
                    if (!$this->visibility->hasOwnerColumn()) {
                        throw new RuntimeException('Databasschemat saknar stöd för pensionskonton (owner_user_id). Kör Fas 2.2-migreringen.', 500);
                    }
                    $reqOwner = $decision['owner_user_id'] ?? null;
                    $hasReqOwner = $reqOwner !== null && $reqOwner !== '';
                    if ($ctx->isFamilyAdmin()) {
                        $ownerUserId = $hasReqOwner ? (int) $reqOwner : $ctx->userId;
                    } else {
                        if ($hasReqOwner && (int) $reqOwner !== $ctx->userId) {
                            throw new RuntimeException('Som familjemedlem kan du endast skapa pensionskonton åt dig själv.', 403);
                        }
                        $ownerUserId = $ctx->userId;
                    }
                    $this->visibility->assertActiveFamilyMember($familyId, $ownerUserId);
                } elseif (!$ctx->isFamilyAdmin()) {
                    throw new RuntimeException('Som familjemedlem kan du endast skapa egna privata pensionskonton (PENSION).', 403);
                }
                $shortInstFallback = self::deriveShortInstitutionName($sourceName);
                $inst = trim((string) ($decision['institution'] ?? $shortInstFallback));
                if ($inst === '') {
                    $inst = $shortInstFallback !== '' ? $shortInstFallback : 'Övrigt';
                }

                $encNum = $this->crypto->isNumericAccountIdentifier($rawId)
                    ? $this->crypto->encryptAccountNumber($familyId, $rawId)
                    : null;
                // Håll samma PDO-instans över INSERT + lastInsertId() så MySQL SELECT 1 inte nollställer insert-ID
                $pdo = $this->db();
                if ($this->visibility->hasOwnerColumn()) {
                    $pdo->prepare(
                        'INSERT INTO accounts (
                            family_id, account_category, owner_user_id, institution, display_name,
                            account_number_enc, account_number_bidx, account_number_masked,
                            currency, opening_balance_sek, include_in_net_worth, is_active
                         ) VALUES (
                            :fid, :cat, :owner_uid, :inst, :name,
                            :enc, :bidx, :masked,
                            \'SEK\', 0.00, 1, 1
                         )'
                    )->execute([
                        ':fid'       => $familyId,
                        ':cat'       => $cat,
                        ':owner_uid' => $ownerUserId,
                        ':inst'      => mb_substr($inst, 0, 80),
                        ':name'      => mb_substr($displayName, 0, 120),
                        ':enc'       => $encNum,
                        ':bidx'      => (string) $bidx,
                        ':masked'    => $maskedLabel,
                    ]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO accounts (
                            family_id, account_category, institution, display_name,
                            account_number_enc, account_number_bidx, account_number_masked,
                            currency, opening_balance_sek, include_in_net_worth, is_active
                         ) VALUES (
                            :fid, :cat, :inst, :name,
                            :enc, :bidx, :masked,
                            \'SEK\', 0.00, 1, 1
                         )'
                    )->execute([
                        ':fid'    => $familyId,
                        ':cat'    => $cat,
                        ':inst'   => mb_substr($inst, 0, 80),
                        ':name'   => mb_substr($displayName, 0, 120),
                        ':enc'    => $encNum,
                        ':bidx'   => (string) $bidx,
                        ':masked' => $maskedLabel,
                    ]);
                }
                $newAcctId = (int) $pdo->lastInsertId();
                if ($newAcctId <= 0) {
                    Response::logError(new RuntimeException(sprintf(
                        'lastInsertId() returnerade %d efter INSERT INTO accounts (decision=CREATE_NEW, category=%s, label=%s).',
                        $newAcctId,
                        $cat,
                        mb_substr($maskedLabel, 0, 40)
                    )));
                    throw new RuntimeException('Kunde inte skapa nytt konto "' . $displayName . '" (giltigt konto-ID saknas).', 500);
                }
                $this->upsertAccountAlias($familyId, $newAcctId, $sourceName, (string) $bidx, $maskedLabel, 'CREATE_NEW');
                $explicitResolutionMap[(string) $bidx] = $newAcctId;
                if ($resolvedAcctKey !== '') {
                    $explicitResolutionMap[$resolvedAcctKey] = $newAcctId;
                }
            } elseif ($action === 'IGNORE_PERMANENT' || $action === 'IGNORE') {
                $reason = mb_substr(trim((string) ($decision['reason'] ?? 'Ignorerat via importgate')), 0, 160);
                $chkIgn = $this->db()->prepare(
                    'SELECT id FROM ignored_external_accounts WHERE family_id = :fid AND account_number_bidx = :bidx LIMIT 1'
                );
                $chkIgn->execute([':fid' => $familyId, ':bidx' => (string) $bidx]);
                if ($chkIgn->fetchColumn() === false) {
                    $this->db()->prepare(
                        'INSERT INTO ignored_external_accounts (
                            family_id, institution, account_number_bidx, label_masked, reason, created_by_user_id
                         ) VALUES (
                            :fid, :inst, :bidx, :lbl, :reason, :uid
                         )'
                    )->execute([
                        ':fid'    => $familyId,
                        ':inst'   => mb_substr($sourceName, 0, 80),
                        ':bidx'   => (string) $bidx,
                        ':lbl'    => $maskedLabel,
                        ':reason' => $reason !== '' ? $reason : null,
                        ':uid'    => $ctx->userId,
                    ]);
                }
                $explicitResolutionMap[(string) $bidx] = 0;
                if ($resolvedAcctKey !== '') {
                    $explicitResolutionMap[$resolvedAcctKey] = 0;
                }
            }
        }

        return $explicitResolutionMap;
    }

    /**
     * @param list<array<string, mixed>> $sanitizedRows
     * @param array<string, int> $resolutionMap
     * @return array<string, mixed>
     */
    private function buildCanonicalParseFromAiRows(
        int $familyId,
        string $sourceName,
        string $targetDomain,
        array $sanitizedRows,
        ?string $docAcctId,
        array $resolutionMap,
        ?int $fallbackAcctId
    ): array {
        $canonicalRows = [];
        $validCount = 0;
        $invalidCount = 0;
        $ignoredCount = 0;

        foreach ($sanitizedRows as $r) {
            $rawId = isset($r['account_identifier']) && is_string($r['account_identifier']) && trim($r['account_identifier']) !== ''
                ? trim($r['account_identifier'])
                : ($docAcctId !== null && trim($docAcctId) !== '' ? trim($docAcctId) : '');

            $acctBidx = null;
            $resolvedAcctId = $fallbackAcctId;
            $isIgnored = false;
            if ($rawId !== '') {
                $acctBidx = $this->crypto->buildSourceAccountBlindIndex($familyId, $sourceName, $rawId);
                if (array_key_exists($acctBidx, $resolutionMap)) {
                    $mapped = (int) $resolutionMap[$acctBidx];
                    if ($mapped === 0) {
                        $isIgnored = true;
                    } elseif ($mapped > 0) {
                        $resolvedAcctId = $mapped;
                    }
                }
            }

            if ($isIgnored) {
                $ignoredCount++;
                $canonicalRows[] = [
                    'row_index' => (int) ($r['row_no'] ?? 0),
                    'valid'     => false,
                    'ignored'   => true,
                    'raw_row'   => [],
                ];
                continue;
            }

            $isValid = !empty($r['is_valid']);
            if ($isValid) {
                $validCount++;
            } else {
                $invalidCount++;
            }

            $scrubbedRawRow = [
                'row_no'      => (int) ($r['row_no'] ?? 0),
                'date'        => $r['date'],
                'description' => PiiScrubber::scrubString((string) ($r['description'] ?? '')),
                'amount'      => $r['amount'],
                'balance'     => $r['balance'],
                'source'      => $sourceName,
                'extraction'  => 'AI_DOCUMENT',
            ];

            if ($targetDomain === 'BANK_TRANSACTIONS') {
                $canonicalRows[] = [
                    'row_index'           => (int) ($r['row_no'] ?? 0),
                    'valid'               => $isValid,
                    'ignored'             => false,
                    'account_id'          => $resolvedAcctId,
                    'account_bidx'        => $acctBidx,
                    'booking_date'        => $r['date'],
                    'value_date'          => $r['value_date'],
                    'description_clean'   => (string) ($r['description'] ?: 'Utan beskrivning'),
                    'amount_sek'          => $r['amount'],
                    'running_balance_sek' => $r['balance'],
                    'error_message'       => $isValid ? null : implode(' ', $r['validation_errors'] ?? []),
                    'raw_row'             => $scrubbedRawRow,
                ];
            } elseif ($targetDomain === 'ACCOUNT_BALANCES') {
                $canonicalRows[] = [
                    'row_index'     => (int) ($r['row_no'] ?? 0),
                    'valid'         => $isValid,
                    'ignored'       => false,
                    'account_id'    => $resolvedAcctId,
                    'account_bidx'  => $acctBidx,
                    'snapshot_date' => $r['date'],
                    'balance_sek'   => $r['balance'],
                    'note'          => (string) ($r['description'] ?? ''),
                    'error_message' => $isValid ? null : implode(' ', $r['validation_errors'] ?? []),
                    'raw_row'       => $scrubbedRawRow,
                ];
            } elseif ($targetDomain === 'INVESTMENT_TRANSACTIONS') {
                $bCode = CanonicalImportDispatcher::normalizeCanonicalBehaviorCode((string) ($r['canonical_behavior_code'] ?? 'OTHER'));
                $canonicalRows[] = [
                    'row_index'               => (int) ($r['row_no'] ?? 0),
                    'valid'                   => $isValid,
                    'ignored'                 => false,
                    'account_id'              => $resolvedAcctId,
                    'account_bidx'            => $acctBidx,
                    'transaction_date'        => $r['date'],
                    'settlement_date'         => $r['value_date'],
                    'broker_type_raw'         => (string) ($r['broker_type_raw'] ?? $bCode),
                    'canonical_behavior_code' => $bCode,
                    'instrument_name'         => (string) ($r['instrument_name'] ?: ($r['description'] ?: $bCode)),
                    'isin'                    => $r['isin'],
                    'quantity'                => $r['quantity'] ?? '0.000000',
                    'price_native'            => $r['price_native'],
                    'amount_sek'              => $r['amount'] ?? '0.00',
                    'fee_sek'                 => $r['fee_sek'] ?? '0.00',
                    'currency'                => $r['currency'] ?? 'SEK',
                    'fx_rate'                 => $r['fx_rate'] ?? '1.000000',
                    'error_message'           => $isValid ? null : implode(' ', $r['validation_errors'] ?? []),
                    'raw_row'                 => $scrubbedRawRow,
                ];
            } else {
                $canonicalRows[] = [
                    'row_index'           => (int) ($r['row_no'] ?? 0),
                    'valid'               => $isValid,
                    'ignored'             => false,
                    'account_id'          => $resolvedAcctId,
                    'account_bidx'        => $acctBidx,
                    'snapshot_date'       => $r['date'] ?? date('Y-m-d'),
                    'instrument_name'     => (string) ($r['instrument_name'] ?: ($r['description'] ?: 'Okänt innehav')),
                    'isin'                => $r['isin'],
                    'asset_type'          => (string) ($r['asset_type'] ?? 'OTHER'),
                    'quantity'            => $r['quantity'] ?? '1.000000',
                    'avg_cost_sek'        => $r['avg_cost_sek'] ?? '0.000000',
                    'market_price_native' => $r['price_native'] ?? '0.000000',
                    'market_value_sek'    => $r['amount'] ?? '0.00',
                    'currency'            => $r['currency'] ?? 'SEK',
                    'error_message'       => $isValid ? null : implode(' ', $r['validation_errors'] ?? []),
                    'raw_row'             => $scrubbedRawRow,
                ];
            }
        }

        $nonIgn = $validCount + $invalidCount;
        return [
            'rows'                      => $canonicalRows,
            'valid_count'               => $validCount,
            'invalid_count'             => $invalidCount,
            'ignored_count'             => $ignoredCount,
            'total_data_rows'           => count($sanitizedRows),
            'validity_pct'              => $nonIgn > 0 ? (int) round(($validCount / $nonIgn) * 100) : 0,
            'unknown_transaction_types' => [],
        ];
    }

    /**
     * @param array<mixed> $editedRows
     * @param array<mixed> $originalRows
     * @return array<mixed>
     */
    private function restoreAiRowAccountIdentifiers(array $editedRows, array $originalRows): array
    {
        $origByRowNo = [];
        foreach ($originalRows as $or) {
            if (is_array($or) && isset($or['row_no'])) {
                $origByRowNo[(int) $or['row_no']] = $or['account_identifier'] ?? null;
            }
        }

        $restored = [];
        foreach ($editedRows as $er) {
            if (!is_array($er)) {
                continue;
            }
            $rowNo = isset($er['row_no']) ? (int) $er['row_no'] : 0;
            $hasRaw = isset($er['account_identifier']) && is_string($er['account_identifier']) && trim($er['account_identifier']) !== '';
            if (!$hasRaw && $rowNo > 0 && array_key_exists($rowNo, $origByRowNo)) {
                $er['account_identifier'] = $origByRowNo[$rowNo];
            }
            $restored[] = $er;
        }
        return $restored;
    }

    /**
     * @param array<mixed> $editedAccounts
     * @param array<mixed> $originalAccounts
     * @return array<mixed>
     */
    private function restorePensionAccountIdentifiers(array $editedAccounts, array $originalAccounts): array
    {
        $origByRowNo = [];
        foreach ($originalAccounts as $oa) {
            if (is_array($oa) && isset($oa['row_no'])) {
                $origByRowNo[(int) $oa['row_no']] = $oa['account_identifier'] ?? null;
            }
        }

        $restored = [];
        foreach ($editedAccounts as $ea) {
            if (!is_array($ea)) {
                continue;
            }
            $rowNo = isset($ea['row_no']) ? (int) $ea['row_no'] : 0;
            $hasRaw = isset($ea['account_identifier']) && is_string($ea['account_identifier']) && trim($ea['account_identifier']) !== '';
            if (!$hasRaw && $rowNo > 0 && array_key_exists($rowNo, $origByRowNo)) {
                $ea['account_identifier'] = $origByRowNo[$rowNo];
            }
            $restored[] = $ea;
        }
        return $restored;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function maskAiRowsForClient(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $rawId = isset($r['account_identifier']) && is_string($r['account_identifier']) ? $r['account_identifier'] : '';
            $r['account_identifier_masked'] = $rawId !== '' ? $this->crypto->formatAccountIdentifierLabel($rawId) : null;
            unset($r['account_identifier']);
            $out[] = $r;
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $pensionAccounts
     * @param list<array<string, mixed>> $knownAccounts
     * @param array<string, int> $resolutionMap
     * @param array<int, string> $bidxByRowNo
     * @return list<array<string, mixed>>
     */
    private function buildPensionAccountsForClient(
        array $pensionAccounts,
        array $knownAccounts,
        array $resolutionMap,
        array $bidxByRowNo
    ): array {
        $knownNameById = [];
        foreach ($knownAccounts as $ka) {
            $knownNameById[(int) ($ka['account_id'] ?? 0)] = (string) ($ka['display_name'] ?? '');
        }

        $out = [];
        foreach ($pensionAccounts as $idx => $acc) {
            $rowNo = (int) ($acc['row_no'] ?? ($idx + 1));
            $rawId = (string) ($acc['account_identifier'] ?? '');
            $masked = $rawId !== '' ? $this->crypto->formatAccountIdentifierLabel($rawId) : '—';
            $bidx = (string) ($bidxByRowNo[$rowNo] ?? '');
            $mappedId = ($bidx !== '' && array_key_exists($bidx, $resolutionMap)) ? (int) $resolutionMap[$bidx] : null;
            $status = $mappedId === 0 ? 'IGNORED' : ($mappedId !== null && $mappedId > 0 ? 'MATCHED' : 'NEW');
            $funds = is_array($acc['funds'] ?? null) ? $acc['funds'] : [];

            $out[] = [
                'row_no'                       => $rowNo,
                'bidx'                         => $bidx,
                'institution'                  => (string) ($acc['institution'] ?? ''),
                'product_name'                 => (string) ($acc['product_name'] ?? ''),
                'account_identifier_masked'    => $masked,
                'policy_masked'                => $masked,
                'pension_category'             => (string) ($acc['pension_category'] ?? 'OCCUPATIONAL'),
                'pension_subtype'              => (string) ($acc['pension_subtype'] ?? 'TRADITIONAL'),
                'capital_sek'                  => $acc['capital_sek'] ?? null,
                'value_date'                   => (string) ($acc['value_date'] ?? ''),
                'agreed_payout_start_month'    => $acc['agreed_payout_start_month'] ?? null,
                'agreed_payout_duration_type'  => (string) ($acc['agreed_payout_duration_type'] ?? 'LIFETIME'),
                'agreed_payout_duration_years' => $acc['agreed_payout_duration_years'] ?? null,
                'earned_monthly_pension_sek'   => $acc['earned_monthly_pension_sek'] ?? null,
                'funds'                        => $funds,
                'funds_count'                  => count($funds),
                'validation_errors'            => is_array($acc['validation_errors'] ?? null) ? $acc['validation_errors'] : [],
                'is_valid'                     => !empty($acc['is_valid']),
                'match_status'                 => $status,
                'matched_account_id'           => ($mappedId !== null && $mappedId > 0) ? $mappedId : null,
                'matched_account_name'         => ($mappedId !== null && $mappedId > 0) ? ($knownNameById[$mappedId] ?? null) : null,
            ];
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $accounts
     * @return list<array<string, mixed>>
     */
    private function stripAiAccountRawIdentifiers(array $accounts, ?int $defaultOwnerUserId = null): array
    {
        return array_map(static fn (array $a): array => [
            'bidx'                       => (string) $a['bidx'],
            'label_masked'               => (string) $a['label_masked'],
            'row_count'                  => (int) $a['row_count'],
            'suggested_display_name'     => (string) ($a['suggested_display_name'] ?? ''),
            'suggested_institution'      => (string) ($a['suggested_institution'] ?? ''),
            'suggested_account_category' => (string) ($a['suggested_account_category'] ?? 'LIQUID_BANK'),
            'suggested_owner_user_id'    => $defaultOwnerUserId,
        ], $accounts);
    }

    /**
     * @param list<array<string, mixed>> $accounts
     * @return list<array<string, mixed>>
     */
    private function stripPensionUnknownIdentifiers(array $accounts, ?int $defaultOwnerUserId = null): array
    {
        return array_map(static fn (array $a): array => [
            'bidx'                        => (string) $a['bidx'],
            'account_key'                 => (string) ($a['account_key'] ?? ''),
            'display_label'               => (string) ($a['display_label'] ?? $a['label_masked']),
            'label_masked'                => (string) $a['label_masked'],
            'row_count'                   => (int) $a['row_count'],
            'suggested_display_name'      => (string) ($a['suggested_display_name'] ?? ''),
            'suggested_institution'       => (string) ($a['suggested_institution'] ?? ''),
            'suggested_account_category'  => 'PENSION',
            'suggested_owner_user_id'     => $defaultOwnerUserId,
            'suggested_action'            => (string) ($a['suggested_action'] ?? 'CREATE_NEW'),
            'suggested_target_account_id' => isset($a['suggested_target_account_id']) && $a['suggested_target_account_id'] !== null
                ? (int) $a['suggested_target_account_id']
                : null,
            'suggested_match_label'       => isset($a['suggested_match_label']) ? (string) $a['suggested_match_label'] : null,
            'suggested_match_reason'      => isset($a['suggested_match_reason']) ? (string) $a['suggested_match_reason'] : null,
            'pension_meta'                => $a['pension_meta'] ?? null,
        ], $accounts);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{valid_count: int, invalid_count: int, ignored_count: int, total_data_rows: int, validity_pct: int}
     */
    private static function computeAiRowStats(array $rows): array
    {
        $total = count($rows);
        $valid = 0;
        $invalid = 0;
        foreach ($rows as $r) {
            if (!empty($r['is_valid'])) {
                $valid++;
            } else {
                $invalid++;
            }
        }
        return [
            'valid_count'     => $valid,
            'invalid_count'   => $invalid,
            'ignored_count'   => 0,
            'total_data_rows' => $total,
            'validity_pct'    => $total > 0 ? (int) round(($valid / $total) * 100) : 0,
        ];
    }

    /**
     * Komprimerar källdokumentets råbytes med zlib (nivå 6) före AES-256-GCM-kryptering
     * så att lagring i `import_staging_sessions.source_document_enc` inte slår i MySQL `max_allowed_packet`.
     */
    private function encryptStagingSourceDocument(
        int $familyId,
        string $fileBase64,
        string $mimeType,
        string $fileKind,
        string $filenameClean,
        ?string $pdfTitle
    ): string {
        $rawBytes = base64_decode($fileBase64, true);
        if ($rawBytes !== false && function_exists('gzcompress')) {
            $compressed = @gzcompress($rawBytes, 6);
            if ($compressed !== false) {
                return $this->crypto->encryptJsonPayload($familyId, [
                    'encoding'       => 'zlib_base64',
                    'file_gz_base64' => base64_encode($compressed),
                    'raw_size_bytes' => strlen($rawBytes),
                    'mime_type'      => $mimeType,
                    'file_kind'      => $fileKind,
                    'filename_clean' => $filenameClean,
                    'pdf_title'      => $pdfTitle,
                ], 'import_staging_source_doc');
            }
        }

        return $this->crypto->encryptJsonPayload($familyId, [
            'encoding'       => 'base64',
            'file_base64'    => $fileBase64,
            'mime_type'      => $mimeType,
            'file_kind'      => $fileKind,
            'filename_clean' => $filenameClean,
            'pdf_title'      => $pdfTitle,
        ], 'import_staging_source_doc');
    }

    /**
     * Dekrypterar och dekomprimerar `source_document_enc` (bakåtkompatibel med okomprimerade base64-sessioner).
     *
     * @return array<string, mixed>
     */
    private function decryptStagingSourceDocument(int $familyId, string $sourceDocEnc): array
    {
        $sourceDoc = $this->crypto->decryptJsonPayload($familyId, $sourceDocEnc, 'import_staging_source_doc');
        if (isset($sourceDoc['file_gz_base64']) && is_string($sourceDoc['file_gz_base64']) && $sourceDoc['file_gz_base64'] !== '') {
            $gzBytes = base64_decode($sourceDoc['file_gz_base64'], true);
            $rawBytes = ($gzBytes !== false && function_exists('gzuncompress'))
                ? @gzuncompress($gzBytes)
                : false;
            if ($rawBytes === false || $rawBytes === '') {
                throw new RuntimeException('Kunde inte dekomprimera det lagrade källdokumentet — ladda upp filen på nytt.', 422);
            }
            $sourceDoc['file_base64'] = base64_encode($rawBytes);
        }
        return $sourceDoc;
    }

    /**
     * @param list<array<string, mixed>> $pensionAccounts
     * @return array{valid_count: int, invalid_count: int, ignored_count: int, total_data_rows: int, validity_pct: int}
     */
    private static function computePensionAccountStats(array $pensionAccounts): array
    {
        return self::computeAiRowStats($pensionAccounts);
    }
}
