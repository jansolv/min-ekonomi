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
use MinEkonomi\Services\AI\MindStudioClient;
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

    private PDO $pdo;
    private CryptoService $crypto;
    private TabularFileExtractor $extractor;
    private ImportProfileMatcher $matcher;
    private ImportFormatAnalyzer $analyzer;
    private CanonicalImportDispatcher $dispatcher;

    public function __construct(
        ?PDO $pdo = null,
        ?CryptoService $crypto = null,
        ?MindStudioClient $aiClient = null
    ) {
        $this->pdo = $pdo ?? Database::connection();
        $this->crypto = $crypto ?? new CryptoService();
        $this->extractor = new TabularFileExtractor();
        $this->matcher = new ImportProfileMatcher($this->pdo);
        $this->analyzer = new ImportFormatAnalyzer($this->pdo, $aiClient);
        $this->dispatcher = new CanonicalImportDispatcher($this->pdo, $this->crypto);
    }

    /**
     * Tar emot en uppladdad temporär fil, raderar alltid originalfilen i try ... finally,
     * och antingen auto-committar (alla gate-villkor gröna) eller skapar en krypterad staging-session.
     *
     * @return array<string, mixed>
     */
    public function processUpload(
        TenantContext $ctx,
        string $tmpFilePath,
        string $originalFilename
    ): array {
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

        if ($match['match_type'] === 'EXACT' && is_array($match['profile'])) {
            $profile = $match['profile'];
            $confidencePct = 100;
            if (!$profile['is_verified']) {
                $requiresFormatConfirmation = true;
                $gateReasons[] = 'Formatprofilen är ännu inte verifierad av en familjeadministratör.';
            }
        } else {
            $requiresFormatConfirmation = true;
            if ($match['match_type'] === 'SCHEMA_DRIFT') {
                $hintSrc = (string) ($match['existing_profile_hint']['source_name'] ?? 'befintlig profil');
                $gateReasons[] = sprintf(
                    'SCHEMA_DRIFT: Formatet liknar "%s" (%d %% rubriköverlapp), men kolumnerna har ändrats.',
                    $hintSrc,
                    $match['overlap_pct']
                );
            } else {
                $gateReasons[] = 'Nytt filformat upptäckt (ingen tidigare sparad formatprofil matchade).';
            }

            $analysis = $this->analyzer->analyze($ctx, $extracted, $match['existing_profile_hint']);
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

        // Konto-gate + minnesparsning
        $sourceName = (string) ($profile['source_name'] ?? 'Okänd källa');
        $fallbackAcctId = isset($profile['default_account_id']) && (int) $profile['default_account_id'] > 0
            ? (int) $profile['default_account_id']
            : null;
        $preParse = $this->dispatcher->parseWithProfile($familyId, $extracted, $profile, [], $fallbackAcctId);
        $acctEval = $this->evaluateAccounts($familyId, $sourceName, $preParse['detected_accounts'], $profile, $fallbackAcctId);

        // Parsa om med upplösta konton (inkl. ignorerade konton)
        $resolvedParse = $this->dispatcher->parseWithProfile(
            $familyId,
            $extracted,
            $profile,
            $acctEval['resolution_map'],
            $acctEval['default_account_id']
        );

        // Kontrollera samtliga Format-gate-villkor
        if ($resolvedParse['unknown_transaction_types'] !== []) {
            $requiresFormatConfirmation = true;
            $gateReasons[] = sprintf(
                'Filen innehåller %d okända transaktionstyper: %s.',
                count($resolvedParse['unknown_transaction_types']),
                implode(', ', array_slice($resolvedParse['unknown_transaction_types'], 0, 5))
            );
        }

        if ($resolvedParse['total_data_rows'] === 0 || ($resolvedParse['validity_pct'] < 95 && ($resolvedParse['valid_count'] + $resolvedParse['invalid_count']) > 0)) {
            $requiresFormatConfirmation = true;
            $gateReasons[] = sprintf(
                'Parsningstestet gav %d %% giltiga rader (kräver minst 95 %% för direktimport).',
                $resolvedParse['validity_pct']
            );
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
            && $match['match_type'] === 'EXACT'
            && !empty($profile['is_verified'])
            && $acctEval['unknown_accounts'] === []
            && !$acctEval['needs_default_account']
            && $resolvedParse['unknown_transaction_types'] === []
            && $resolvedParse['validity_pct'] >= 95
            && $resolvedParse['total_data_rows'] > 0;

        if ($autoImportAllowed) {
            $receipt = $this->dispatcher->dispatch($ctx, $resolvedParse, $profile, [
                'filename'         => $extracted['filename_clean'],
                'file_hash_sha256' => $extracted['file_hash_sha256'],
                'account_id'       => $acctEval['default_account_id'],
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
            'profile'                    => $profile,
            'match_type'                 => $match['match_type'],
            'confidence_pct'             => $confidencePct,
            'uncertainties'              => $uncertainties,
            'suggested_account_category' => $suggestedAccountCategory,
            'requires_format_step'       => $requiresFormatConfirmation,
            'requires_account_step'      => ($acctEval['unknown_accounts'] !== [] || $acctEval['needs_default_account']),
            'unknown_transaction_types'  => $resolvedParse['unknown_transaction_types'],
            'ai_error'                   => $aiError,
            'ai_usage'                   => $aiUsage,
        ];

        $encryptedPayload = $this->crypto->encryptJsonPayload($familyId, [
            'extracted'         => $extracted,
            'detected_accounts' => $resolvedParse['detected_accounts'],
        ], 'import_staging');

        $this->pdo->prepare(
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

        $sessionId = (int) $this->pdo->lastInsertId();

        return [
            'status'                     => 'NEEDS_CONFIRMATION',
            'staging_session_id'         => $sessionId,
            'staging_token'              => $rawToken,
            'can_confirm'                => $ctx->isFamilyAdmin(),
            'rb_message'                 => $ctx->isFamilyAdmin()
                ? null
                : 'Filen kräver ny formatprofil eller nytt konto och väntar nu på bekräftelse av Familjeadministratör.',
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
                'valid_count'     => $resolvedParse['valid_count'],
                'invalid_count'   => $resolvedParse['invalid_count'],
                'ignored_count'   => $resolvedParse['ignored_count'],
                'total_data_rows' => $resolvedParse['total_data_rows'],
                'validity_pct'    => $resolvedParse['validity_pct'],
            ],
            'unknown_transaction_types'  => $resolvedParse['unknown_transaction_types'],
            'unknown_accounts'           => $this->stripRawIdentifiers($acctEval['unknown_accounts']),
            'known_accounts_count'       => count($acctEval['known_accounts']),
            'ignored_rows_count'         => $resolvedParse['ignored_count'],
            'family_accounts'            => $this->loadFamilyAccountsForUi($familyId),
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
        $extracted = $payload['extracted'];
        $proposedMeta = is_array($session['proposed_profile_json']) ? $session['proposed_profile_json'] : [];
        $baseProfile = is_array($proposedMeta['profile'] ?? null) ? $proposedMeta['profile'] : [];

        $mergedProfile = $this->mergeAdjustedProfile($baseProfile, $adjustedProfile, $extracted);
        $sourceName = (string) ($mergedProfile['source_name'] ?? 'Okänd källa');
        $fallbackAcctId = isset($mergedProfile['default_account_id']) && (int) $mergedProfile['default_account_id'] > 0
            ? (int) $mergedProfile['default_account_id']
            : null;
        $overrideSnapDate = isset($adjustedProfile['snapshot_date']) ? (string) $adjustedProfile['snapshot_date'] : null;

        $preParse = $this->dispatcher->parseWithProfile($familyId, $extracted, $mergedProfile, [], $fallbackAcctId, $overrideSnapDate);
        $acctEval = $this->evaluateAccounts($familyId, $sourceName, $preParse['detected_accounts'], $mergedProfile, $fallbackAcctId);
        $parsed = $this->dispatcher->parseWithProfile($familyId, $extracted, $mergedProfile, $acctEval['resolution_map'], $acctEval['default_account_id'], $overrideSnapDate);

        $headerIdx = (int) ($mergedProfile['profile_json']['header_row_index'] ?? 0);

        return [
            'profile'                   => $mergedProfile,
            'available_headers'         => ImportProfileMatcher::extractHeadersAtRow($extracted['rows'], $headerIdx),
            'preview_rows'              => $this->buildPreviewRows($parsed['rows']),
            'parse_stats'               => [
                'valid_count'     => $parsed['valid_count'],
                'invalid_count'   => $parsed['invalid_count'],
                'ignored_count'   => $parsed['ignored_count'],
                'total_data_rows' => $parsed['total_data_rows'],
                'validity_pct'    => $parsed['validity_pct'],
            ],
            'unknown_transaction_types' => $parsed['unknown_transaction_types'],
            'unknown_accounts'          => $this->stripRawIdentifiers($acctEval['unknown_accounts']),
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
        if (!$ctx->isFamilyAdmin()) {
            throw new RuntimeException('Endast Familjeadministratör kan bekräfta nya formatprofiler eller kontobeslut.');
        }

        $familyId = $ctx->requireFamilyId();
        $session = $this->loadActiveSession($familyId, $stagingToken);
        $payload = $this->crypto->decryptJsonPayload($familyId, (string) $session['payload_enc'], 'import_staging');
        $extracted = $payload['extracted'];
        $proposedMeta = is_array($session['proposed_profile_json']) ? $session['proposed_profile_json'] : [];
        $baseProfile = is_array($proposedMeta['profile'] ?? null) ? $proposedMeta['profile'] : [];

        $adjustedProfile = is_array($confirmPayload['profile'] ?? null) ? $confirmPayload['profile'] : [];
        $profile = $this->mergeAdjustedProfile($baseProfile, $adjustedProfile, $extracted);
        $sourceName = (string) ($profile['source_name'] ?? 'Okänd källa');
        $overrideSnapDate = isset($confirmPayload['snapshot_date']) ? (string) $confirmPayload['snapshot_date'] : null;

        // Spara ev. transaktionstypsmappningar från UI
        $txTypeMappings = is_array($confirmPayload['transaction_type_mappings'] ?? null)
            ? $confirmPayload['transaction_type_mappings']
            : [];
        if ($txTypeMappings !== []) {
            $this->persistTransactionTypeMappings($familyId, $sourceName, $txTypeMappings);
            $existingMap = is_array($profile['profile_json']['value_mappings']['transaction_type'] ?? null)
                ? $profile['profile_json']['value_mappings']['transaction_type']
                : [];
            $profile['profile_json']['value_mappings']['transaction_type'] = array_merge($existingMap, $txTypeMappings);
        }

        $fallbackAcctId = isset($confirmPayload['default_account_id']) && (int) $confirmPayload['default_account_id'] > 0
            ? (int) $confirmPayload['default_account_id']
            : (isset($profile['default_account_id']) && (int) $profile['default_account_id'] > 0 ? (int) $profile['default_account_id'] : null);

        if ($fallbackAcctId !== null) {
            $chk = $this->pdo->prepare('SELECT id FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1');
            $chk->execute([':aid' => $fallbackAcctId, ':fid' => $familyId]);
            if ($chk->fetch() === false) {
                throw new InvalidArgumentException('Valt målkonto tillhör inte din familj.');
            }
        }

        // Hämta råa kontoidentifierare från den krypterade staging-sessionen
        $preParse = $this->dispatcher->parseWithProfile($familyId, $extracted, $profile, [], $fallbackAcctId, $overrideSnapDate);
        $rawAcctByBidx = [];
        foreach ($preParse['detected_accounts'] as $da) {
            $rawAcctByBidx[$da['bidx']] = $da;
        }

        // Verkställ kontobeslut (LINK_EXISTING / CREATE_NEW / IGNORE_PERMANENT)
        $accountDecisions = is_array($confirmPayload['account_decisions'] ?? null) ? $confirmPayload['account_decisions'] : [];
        $explicitResolutionMap = [];

        foreach ($accountDecisions as $bidx => $decision) {
            if (!is_array($decision) || !isset($rawAcctByBidx[$bidx])) {
                continue;
            }
            $action = strtoupper(trim((string) ($decision['action'] ?? '')));
            $rawId = (string) $rawAcctByBidx[$bidx]['raw_identifier'];
            $maskedLabel = (string) $rawAcctByBidx[$bidx]['label_masked'];

            if ($action === 'LINK_EXISTING' || $action === 'LINK_EXISTING_ACCOUNT') {
                $targetId = (int) ($decision['target_account_id'] ?? 0);
                $chk = $this->pdo->prepare('SELECT id FROM accounts WHERE id = :aid AND family_id = :fid LIMIT 1');
                $chk->execute([':aid' => $targetId, ':fid' => $familyId]);
                if ($chk->fetch() === false) {
                    throw new InvalidArgumentException('Målkontot för koppling tillhör inte din familj.');
                }
                $this->upsertAccountAlias($familyId, $targetId, $sourceName, $bidx, $maskedLabel);
                $explicitResolutionMap[$bidx] = $targetId;
            } elseif ($action === 'CREATE_NEW' || $action === 'ADD_FAMILY_ACCOUNT') {
                $displayName = trim((string) ($decision['display_name'] ?? ''));
                if ($displayName === '') {
                    $displayName = $sourceName . ' ' . $maskedLabel;
                }
                $cat = strtoupper(trim((string) ($decision['account_category'] ?? 'LIQUID_BANK')));
                if (!in_array($cat, ImportFormatAnalyzer::VALID_ACCOUNT_CATEGORIES, true)) {
                    $cat = 'LIQUID_BANK';
                }
                $inst = trim((string) ($decision['institution'] ?? $sourceName));
                if ($inst === '') {
                    $inst = $sourceName;
                }

                $encNum = $this->crypto->isNumericAccountIdentifier($rawId)
                    ? $this->crypto->encryptAccountNumber($familyId, $rawId)
                    : null;
                $this->pdo->prepare(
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
                    ':bidx'   => $bidx,
                    ':masked' => $maskedLabel,
                ]);
                $newAcctId = (int) $this->pdo->lastInsertId();
                $this->upsertAccountAlias($familyId, $newAcctId, $sourceName, $bidx, $maskedLabel);
                $explicitResolutionMap[$bidx] = $newAcctId;
            } elseif ($action === 'IGNORE_PERMANENT') {
                $reason = mb_substr(trim((string) ($decision['reason'] ?? 'Ignorerat via importgate')), 0, 160);
                $chkIgn = $this->pdo->prepare(
                    'SELECT id FROM ignored_external_accounts WHERE family_id = :fid AND account_number_bidx = :bidx LIMIT 1'
                );
                $chkIgn->execute([':fid' => $familyId, ':bidx' => $bidx]);
                if ($chkIgn->fetchColumn() === false) {
                    $this->pdo->prepare(
                        'INSERT INTO ignored_external_accounts (
                            family_id, institution, account_number_bidx, label_masked, reason, created_by_user_id
                         ) VALUES (
                            :fid, :inst, :bidx, :lbl, :reason, :uid
                         )'
                    )->execute([
                        ':fid'    => $familyId,
                        ':inst'   => mb_substr($sourceName, 0, 80),
                        ':bidx'   => $bidx,
                        ':lbl'    => $maskedLabel,
                        ':reason' => $reason !== '' ? $reason : null,
                        ':uid'    => $ctx->userId,
                    ]);
                }
                $explicitResolutionMap[$bidx] = 0;
            }
        }

        // Spara formatprofil om begärt
        $saveProfile = !empty($confirmPayload['save_profile']);
        $saveDefaultAccount = !empty($confirmPayload['save_default_account']);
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

        if ($saveProfile) {
            $saved = $this->matcher->saveProfile($ctx, [
                'source_name'        => $sourceName,
                'file_kind'          => (string) $extracted['file_kind'],
                'target_domain'      => (string) $profile['target_domain'],
                'format_fingerprint' => $profile['format_fingerprint'],
                'profile_json'       => $profile['profile_json'],
                'default_account_id' => $saveDefaultAccount ? $fallbackAcctId : null,
                'is_verified'        => true,
            ], false);
            if (!empty($saved['id'])) {
                $profile['id'] = (int) $saved['id'];
            }
        }

        // Utvärdera slutlig kontoresolution
        $acctEval = $this->evaluateAccounts($familyId, $sourceName, $preParse['detected_accounts'], $profile, $fallbackAcctId);
        $finalResMap = array_merge($acctEval['resolution_map'], $explicitResolutionMap);

        $finalParse = $this->dispatcher->parseWithProfile(
            $familyId,
            $extracted,
            $profile,
            $finalResMap,
            $fallbackAcctId ?? $acctEval['default_account_id'],
            $overrideSnapDate
        );

        $receipt = $this->dispatcher->dispatch($ctx, $finalParse, $profile, [
            'filename'         => (string) $session['original_filename_clean'],
            'file_hash_sha256' => $extracted['file_hash_sha256'] ?? null,
            'account_id'       => $fallbackAcctId ?? $acctEval['default_account_id'],
        ]);

        if (!empty($profile['id'])) {
            try {
                $this->matcher->touchLastUsed((int) $profile['id']);
            } catch (\Throwable $e) {
                Response::logError($e);
            }
        }

        // Markera staging-session som COMMITTED och töm krypterad payload
        try {
            $this->pdo->prepare(
                "UPDATE import_staging_sessions
                 SET status = 'COMMITTED', payload_enc = ''
                 WHERE id = :id AND family_id = :fid"
            )->execute([':id' => (int) $session['id'], ':fid' => $familyId]);
        } catch (\Throwable $e) {
            Response::logError($e);
        }

        $receipt['status'] = (string) ($receipt['status'] ?? 'COMMITTED');
        $receipt['source_name'] = (string) $sourceName;
        $receipt['profile_saved'] = (bool) $saveProfile;
        $receipt['import_profile_id'] = !empty($profile['id']) ? (int) $profile['id'] : null;

        return $receipt;
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelStagingSession(TenantContext $ctx, string $stagingToken): array
    {
        $familyId = $ctx->requireFamilyId();
        $session = $this->loadActiveSession($familyId, $stagingToken);

        $this->pdo->prepare(
            "UPDATE import_staging_sessions
             SET status = 'CANCELLED', payload_enc = ''
             WHERE id = :id AND family_id = :fid"
        )->execute([':id' => (int) $session['id'], ':fid' => $familyId]);

        return [
            'status'             => 'CANCELLED',
            'staging_session_id' => (int) $session['id'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPendingStagingSessions(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, original_filename_clean, file_kind, proposed_profile_json, gate_reasons_json,
                    status, expires_at, created_at
             FROM import_staging_sessions
             WHERE family_id = :fid AND status = 'AWAITING_CONFIRMATION'
               AND expires_at >= CURRENT_TIMESTAMP
             ORDER BY created_at DESC"
        );
        $stmt->execute([':fid' => $familyId]);

        return array_map(static function (array $r): array {
            $prop = is_string($r['proposed_profile_json']) ? json_decode($r['proposed_profile_json'], true) : null;
            $reasons = is_string($r['gate_reasons_json']) ? json_decode($r['gate_reasons_json'], true) : [];
            return [
                'id'            => (int) $r['id'],
                'filename'      => (string) $r['original_filename_clean'],
                'file_kind'     => (string) $r['file_kind'],
                'source_name'   => (string) ($prop['profile']['source_name'] ?? 'Okänd källa'),
                'target_domain' => (string) ($prop['profile']['target_domain'] ?? ''),
                'gate_reasons'  => is_array($reasons) ? $reasons : [],
                'expires_at'    => (string) $r['expires_at'],
                'created_at'    => (string) $r['created_at'],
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
    private function evaluateAccounts(
        int $familyId,
        string $sourceName,
        array $detectedAccounts,
        array $profile,
        ?int $fallbackAcctId
    ): array {
        $resolutionMap = [];
        $known = [];
        $unknown = [];

        $ignoredStmt = $this->pdo->prepare(
            'SELECT id, label_masked FROM ignored_external_accounts WHERE family_id = :fid AND account_number_bidx = :bidx LIMIT 1'
        );
        $aliasStmt = $this->pdo->prepare(
            'SELECT account_id FROM account_import_aliases WHERE family_id = :fid AND alias_bidx = :bidx LIMIT 1'
        );
        $acctByBidxStmt = $this->pdo->prepare(
            'SELECT id, display_name, account_number_masked, account_category FROM accounts WHERE family_id = :fid AND account_number_bidx = :bidx AND is_active = 1 LIMIT 1'
        );
        $legacyAliasStmt = $this->pdo->prepare(
            "SELECT canonical_field FROM column_header_aliases WHERE family_id = :fid AND source_profile = 'AVANZA_ACCOUNT_ALIAS' AND source_header = :bidx AND is_active = 1 LIMIT 1"
        );
        $acctByIdStmt = $this->pdo->prepare(
            'SELECT id, display_name, account_number_masked, account_category FROM accounts WHERE id = :id AND family_id = :fid AND is_active = 1 LIMIT 1'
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
                $resolutionMap[$bidx] = (int) $acctRow['id'];
                $known[] = [
                    'bidx'         => $bidx,
                    'account_id'   => (int) $acctRow['id'],
                    'display_name' => (string) $acctRow['display_name'],
                    'row_count'    => $da['row_count'],
                ];
            } else {
                $unknown[] = $da;
            }
        }

        $mode = strtoupper((string) ($profile['profile_json']['account_source']['mode'] ?? 'NONE'));
        $needsDefault = ($detectedAccounts === [] && $mode === 'NONE' && $fallbackAcctId === null);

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
        $stmt = $this->pdo->prepare(
            'SELECT id, family_id, original_filename_clean, file_kind, proposed_profile_json,
                    payload_enc, gate_reasons_json, status, expires_at
             FROM import_staging_sessions
             WHERE token_hash = :th AND family_id = :fid
             LIMIT 1'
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
                if (is_string($v) && trim($v) !== '') {
                    $cleanMap[(string) $k] = trim($v);
                }
            }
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
        $profile['profile_json'] = $pJson;
        return $profile;
    }

    private function upsertAccountAlias(int $familyId, int $accountId, string $sourceName, string $aliasBidx, string $labelMasked): void
    {
        $chk = $this->pdo->prepare(
            'SELECT id FROM account_import_aliases WHERE family_id = :fid AND source_name = :src AND alias_bidx = :bidx LIMIT 1'
        );
        $chk->execute([':fid' => $familyId, ':src' => $sourceName, ':bidx' => $aliasBidx]);
        $existingId = $chk->fetchColumn();
        if ($existingId !== false) {
            $this->pdo->prepare(
                'UPDATE account_import_aliases SET account_id = :aid, alias_label_masked = :lbl WHERE id = :id AND family_id = :fid'
            )->execute([':aid' => $accountId, ':lbl' => $labelMasked, ':id' => (int) $existingId, ':fid' => $familyId]);
            return;
        }

        $this->pdo->prepare(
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
     * @param array<string, string> $mappings
     */
    private function persistTransactionTypeMappings(int $familyId, string $sourceName, array $mappings): void
    {
        $inst = strtoupper(trim($sourceName));
        foreach ($mappings as $rawType => $code) {
            $rt = trim((string) $rawType);
            $cc = strtoupper(trim((string) $code));
            if ($rt === '' || !in_array($cc, ImportFormatAnalyzer::CANONICAL_BEHAVIOR_CODES, true)) {
                continue;
            }
            $scopeKey = sprintf('family:%d:%s:%s', $familyId, $inst, mb_strtolower($rt, 'UTF-8'));
            $chk = $this->pdo->prepare('SELECT id FROM transaction_type_mappings WHERE scope_key = :sk LIMIT 1');
            $chk->execute([':sk' => mb_substr($scopeKey, 0, 160)]);
            if ($chk->fetchColumn() !== false) {
                $this->pdo->prepare('UPDATE transaction_type_mappings SET canonical_behavior_code = :cc WHERE scope_key = :sk')
                    ->execute([':cc' => $cc, ':sk' => mb_substr($scopeKey, 0, 160)]);
            } else {
                $this->pdo->prepare(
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
    private function stripRawIdentifiers(array $accounts): array
    {
        return array_map(static fn (array $a): array => [
            'bidx'         => (string) $a['bidx'],
            'label_masked' => (string) $a['label_masked'],
            'row_count'    => (int) $a['row_count'],
        ], $accounts);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadFamilyAccountsForUi(int $familyId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, account_category, institution, display_name, account_number_masked
             FROM accounts
             WHERE family_id = :fid AND is_active = 1
             ORDER BY display_name ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        return array_map(static fn (array $r): array => [
            'id'                    => (int) $r['id'],
            'account_category'      => (string) $r['account_category'],
            'institution'           => (string) $r['institution'],
            'display_name'          => (string) $r['display_name'],
            'account_number_masked' => $r['account_number_masked'] !== null ? (string) $r['account_number_masked'] : null,
        ], $stmt->fetchAll());
    }
}
