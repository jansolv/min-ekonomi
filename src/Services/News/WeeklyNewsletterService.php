<?php

declare(strict_types=1);

namespace MinEkonomi\Services\News;

use DateTimeImmutable;
use DateTimeZone;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\Mailer;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\AI\MindStudioClient;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use MinEkonomi\Services\Investments\PortfolioOverviewService;
use PDO;
use Throwable;

/**
 * Multi-tenant Fredags-veckobrev & On-demand enskild bolagsanalys (Fas 2.1c).
 * - Inställningar & mottagare lagras per familj i family_newsletter_settings.
 * - Outlook-säker tabellbaserad HTML utan position:absolute / position:relative / transform.
 * - Använder Min Ekonomis inbyggda Mailer::send($email, $subject, $textBody, $htmlBody) (0 vendor/).
 * - Cachar aldrig en död PDO över MindStudio-anrop; publika bolagsdata skickas utan siffermaskering.
 */
final class WeeklyNewsletterService
{
    public const DEFAULT_NEWSLETTER_WORKFLOW = 'WeeklyNewsletter.flow';
    public const DEFAULT_SINGLE_ASSET_WORKFLOW = 'single_asset_analysis.flow';

    /** @var list<string> */
    private const ENVELOPE_KEYS = [
        'newsletter_json',
        'newsletter',
        'weekly_newsletter',
        'output',
        'result',
        'data',
        'json',
        'text',
        'response',
    ];

    /** @var array<int, string> */
    private const MONTHS_SV = [
        1  => 'jan', 2  => 'feb', 3  => 'mar', 4  => 'apr',
        5  => 'maj', 6  => 'jun', 7  => 'jul', 8  => 'aug',
        9  => 'sep', 10 => 'okt', 11 => 'nov', 12 => 'dec',
    ];

    private ?PDO $injectedPdo;
    private MindStudioClient $mindStudio;
    /** @var callable|null */
    private $mailSender;

    public function __construct(
        ?PDO $pdo = null,
        ?MindStudioClient $mindStudio = null,
        ?callable $mailSender = null
    ) {
        $this->injectedPdo = $pdo;
        $this->mindStudio = $mindStudio ?? new MindStudioClient($pdo);
        $this->mailSender = $mailSender;
    }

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
        } catch (Throwable $e) {
            if (Database::isConnectionLostException($e)) {
                $this->injectedPdo = Database::reconnect();
            }
        }
        return $this->injectedPdo;
    }

    // ==================== INSTÄLLNINGAR & MOTTAGARE PER FAMILJ ====================

    /**
     * @return array{
     *   family_id: int,
     *   news_sweep_enabled: bool,
     *   newsletter_enabled: bool,
     *   recipient_mode: string,
     *   recipient_user_ids: list<int>,
     *   ai_base_context: ?string,
     *   updated_at: ?string,
     *   members: list<array{id: int, display_name: string, email: string, role: string}>
     * }
     */
    public function getSettings(int $familyId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT news_sweep_enabled, newsletter_enabled, recipient_mode, recipient_user_ids_json, ai_base_context, updated_at
             FROM family_newsletter_settings
             WHERE family_id = :fid
             LIMIT 1'
        );
        $stmt->execute([':fid' => $familyId]);
        $row = $stmt->fetch();

        $recipientIds = [];
        if (is_array($row) && is_string($row['recipient_user_ids_json'] ?? null) && trim($row['recipient_user_ids_json']) !== '') {
            $decoded = json_decode($row['recipient_user_ids_json'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $uid) {
                    if (is_numeric($uid) && (int) $uid > 0) {
                        $recipientIds[] = (int) $uid;
                    }
                }
                $recipientIds = array_values(array_unique($recipientIds));
            }
        }

        $mode = is_array($row) ? strtoupper(trim((string) ($row['recipient_mode'] ?? 'ALL_ACTIVE'))) : 'ALL_ACTIVE';
        if ($mode !== 'SELECTED') {
            $mode = 'ALL_ACTIVE';
        }

        return [
            'family_id'          => $familyId,
            'news_sweep_enabled' => is_array($row) && ((int) ($row['news_sweep_enabled'] ?? 0)) === 1,
            'newsletter_enabled' => is_array($row) && ((int) ($row['newsletter_enabled'] ?? 0)) === 1,
            'recipient_mode'     => $mode,
            'recipient_user_ids' => $recipientIds,
            'ai_base_context'    => is_array($row) && $row['ai_base_context'] !== null ? (string) $row['ai_base_context'] : null,
            'updated_at'         => is_array($row) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
            'members'            => $this->listActiveFamilyMembers($familyId),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSettings(int $familyId, array $data, int $userId): array
    {
        $current = $this->getSettings($familyId);
        $newsSweepEnabled = array_key_exists('news_sweep_enabled', $data)
            ? ((bool) $data['news_sweep_enabled'] ? 1 : 0)
            : ($current['news_sweep_enabled'] ? 1 : 0);
        $newsletterEnabled = array_key_exists('newsletter_enabled', $data)
            ? ((bool) $data['newsletter_enabled'] ? 1 : 0)
            : ($current['newsletter_enabled'] ? 1 : 0);

        $mode = array_key_exists('recipient_mode', $data)
            ? strtoupper(trim((string) $data['recipient_mode']))
            : $current['recipient_mode'];
        if ($mode !== 'ALL_ACTIVE' && $mode !== 'SELECTED') {
            throw new NewsSweepException('INVALID_RECIPIENT_MODE', 'Ogiltigt mottagarläge (ALL_ACTIVE eller SELECTED).', 422);
        }

        $memberIds = [];
        foreach ($current['members'] as $m) {
            $memberIds[(int) $m['id']] = true;
        }

        $rawIds = array_key_exists('recipient_user_ids', $data) && is_array($data['recipient_user_ids'])
            ? $data['recipient_user_ids']
            : $current['recipient_user_ids'];
        $cleanIds = [];
        foreach ($rawIds as $uid) {
            if (is_numeric($uid)) {
                $intId = (int) $uid;
                if ($intId > 0 && isset($memberIds[$intId])) {
                    $cleanIds[] = $intId;
                }
            }
        }
        $cleanIds = array_values(array_unique($cleanIds));

        if ($mode === 'SELECTED' && $cleanIds === []) {
            throw new NewsSweepException('NO_RECIPIENTS_SELECTED', 'Välj minst en aktiv familjemedlem när läget "Utvalda medlemmar" används.', 422);
        }

        $idsJson = json_encode($mode === 'ALL_ACTIVE' ? [] : $cleanIds);
        $now = date('Y-m-d H:i:s');
        $db = $this->db();

        $chk = $db->prepare('SELECT id FROM family_newsletter_settings WHERE family_id = :fid LIMIT 1');
        $chk->execute([':fid' => $familyId]);
        $existingId = $chk->fetchColumn();

        if ($existingId !== false) {
            $db->prepare(
                'UPDATE family_newsletter_settings
                 SET news_sweep_enabled = :ns, newsletter_enabled = :nl, recipient_mode = :rm,
                     recipient_user_ids_json = :ids, updated_by_user_id = :uid, updated_at = :uat
                 WHERE family_id = :fid'
            )->execute([
                ':ns'  => $newsSweepEnabled,
                ':nl'  => $newsletterEnabled,
                ':rm'  => $mode,
                ':ids' => $idsJson,
                ':uid' => $userId > 0 ? $userId : null,
                ':uat' => $now,
                ':fid' => $familyId,
            ]);
        } else {
            $db->prepare(
                'INSERT INTO family_newsletter_settings
                   (family_id, news_sweep_enabled, newsletter_enabled, recipient_mode, recipient_user_ids_json, updated_by_user_id, updated_at)
                 VALUES
                   (:fid, :ns, :nl, :rm, :ids, :uid, :uat)'
            )->execute([
                ':fid' => $familyId,
                ':ns'  => $newsSweepEnabled,
                ':nl'  => $newsletterEnabled,
                ':rm'  => $mode,
                ':ids' => $idsJson,
                ':uid' => $userId > 0 ? $userId : null,
                ':uat' => $now,
            ]);
        }

        return $this->getSettings($familyId);
    }

    /**
     * @return list<array{id: int, display_name: string, email: string, role: string}>
     */
    public function listActiveFamilyMembers(int $familyId): array
    {
        $db = $this->db();
        $stmt = $db->prepare(
            'SELECT u.id, u.display_name, u.email, fm.role
             FROM family_memberships fm
             INNER JOIN users u ON u.id = fm.user_id
             WHERE fm.family_id = :fid AND fm.is_active = 1 AND u.is_active = 1
             ORDER BY u.display_name ASC, u.id ASC'
        );
        $stmt->execute([':fid' => $familyId]);
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $email = trim((string) ($r['email'] ?? ''));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $out[] = [
                'id'           => (int) $r['id'],
                'display_name' => trim((string) ($r['display_name'] ?? 'Medlem')),
                'email'        => $email,
                'role'         => strtoupper(trim((string) ($r['role'] ?? 'FAMILY_MEMBER'))),
            ];
        }
        return $out;
    }

    /**
     * @param ?list<mixed> $explicitUserIds
     * @return list<array{id: int, display_name: string, email: string, role: string}>
     */
    public function resolveRecipients(int $familyId, ?array $explicitUserIds = null): array
    {
        $members = $this->listActiveFamilyMembers($familyId);
        if ($members === []) {
            throw new NewsSweepException('NO_ACTIVE_USERS', 'Det finns inga aktiva familjemedlemmar med giltig e-postadress.', 422);
        }

        if ($explicitUserIds !== null) {
            $wanted = [];
            foreach ($explicitUserIds as $uid) {
                if (is_numeric($uid) && (int) $uid > 0) {
                    $wanted[(int) $uid] = true;
                }
            }
            $selected = array_values(array_filter($members, static fn (array $u): bool => isset($wanted[$u['id']])));
            if ($selected === []) {
                throw new NewsSweepException('NO_RECIPIENTS_SELECTED', 'Inga giltiga familjemedlemmar valdes för utskicket.', 422);
            }
            return $selected;
        }

        $settings = $this->getSettings($familyId);
        if ($settings['recipient_mode'] === 'SELECTED') {
            $wanted = array_flip($settings['recipient_user_ids']);
            $selected = array_values(array_filter($members, static fn (array $u): bool => isset($wanted[$u['id']])));
            if ($selected === []) {
                throw new NewsSweepException('NO_DEFAULT_RECIPIENTS', 'Inga aktiva familjemedlemmar matchar valda mottagare.', 422);
            }
            return $selected;
        }

        return $members;
    }

    // ==================== VECKOBREV: ARKIV, GENERERING & UTSKICK ====================

    public function hasRegularNewsletterBeenSentForWeek(int $familyId, string $yearWeek): bool
    {
        $stmt = $this->db()->prepare(
            'SELECT sent_at FROM weekly_newsletters WHERE family_id = :fid AND year_week = :yw LIMIT 1'
        );
        $stmt->execute([':fid' => $familyId, ':yw' => $yearWeek]);
        $sentAt = $stmt->fetchColumn();
        return $sentAt !== false && $sentAt !== null && trim((string) $sentAt) !== '';
    }

    /**
     * @return array{items: list<array<string, mixed>>, selected: ?array<string, mixed>}
     */
    public function listNewsletters(int $familyId, ?string $yearWeek = null): array
    {
        $db = $this->db();
        $stmt = $db->prepare(
            'SELECT id, year_week, newsletter_date, macro_summary, macro_sentiment,
                    asset_cards_json, html_body, sent_at, created_at, updated_at
             FROM weekly_newsletters
             WHERE family_id = :fid
             ORDER BY newsletter_date DESC, id DESC
             LIMIT 52'
        );
        $stmt->execute([':fid' => $familyId]);
        $rows = $stmt->fetchAll() ?: [];

        $items = [];
        $selected = null;
        foreach ($rows as $r) {
            $decoded = is_string($r['asset_cards_json'] ?? null) ? json_decode($r['asset_cards_json'], true) : null;
            $cards = is_array($decoded) && isset($decoded['cards']) && is_array($decoded['cards']) ? $decoded['cards'] : [];
            $ps = is_array($decoded) && isset($decoded['portfolio_summary']) && is_array($decoded['portfolio_summary']) ? $decoded['portfolio_summary'] : [];
            $yw = (string) $r['year_week'];

            $summary = [
                'id'              => (int) $r['id'],
                'year_week'       => $yw,
                'newsletter_date' => (string) $r['newsletter_date'],
                'macro_sentiment' => (string) ($r['macro_sentiment'] ?? 'NEUTRAL'),
                'cards_count'     => count($cards),
                'sent_at'         => $r['sent_at'] !== null ? (string) $r['sent_at'] : null,
                'created_at'      => (string) ($r['created_at'] ?? ''),
            ];
            $items[] = $summary;

            $wantThis = ($yearWeek !== null && trim($yearWeek) !== '')
                ? strcasecmp($yw, trim($yearWeek)) === 0
                : ($selected === null);

            if ($wantThis) {
                $selected = array_merge($summary, [
                    'macro_summary'     => (string) ($r['macro_summary'] ?? ''),
                    'portfolio_summary' => $ps,
                    'cards'             => $cards,
                    'html_body'         => (string) ($r['html_body'] ?? ''),
                ]);
            }
        }

        return ['items' => $items, 'selected' => $selected];
    }

    /**
     * @return array<string, mixed>
     */
    public function generateNewsletter(
        int $familyId,
        ?int $triggeredByUserId = null,
        bool $isExtra = false,
        ?string $overrideYearWeek = null
    ): array {
        $stockholmTz = new DateTimeZone('Europe/Stockholm');
        $nowStockholm = new DateTimeImmutable('now', $stockholmTz);
        $newsletterDate = $nowStockholm->format('Y-m-d');
        $baseYearWeek = $overrideYearWeek !== null && trim($overrideYearWeek) !== ''
            ? trim($overrideYearWeek)
            : $nowStockholm->format('o-\WW');

        $targetYearWeek = $this->allocateYearWeek($familyId, $baseYearWeek, $isExtra);
        $isExtraEdition = ($targetYearWeek !== $baseYearWeek) || $isExtra;
        $weekLabel = $isExtraEdition ? "{$baseYearWeek} (Extra utskick)" : $baseYearWeek;

        $familyName = $this->loadFamilyName($familyId);
        $portfolioSummary = $this->buildPortfolioSummary($familyId, $newsletterDate);
        $assetsPayload = $this->buildAssetsPayload($familyId);
        $previousNewsletterJson = $this->loadPreviousNewsletterJson($familyId);

        $variables = [
            'week_label'               => $weekLabel,
            'portfolio_summary_json'   => $this->encodeJson($portfolioSummary),
            'assets_payload_json'      => $this->encodeJson($assetsPayload),
            'previous_newsletter_json' => $previousNewsletterJson,
        ];

        $workflow = MindStudioClient::resolveWorkflowName('weekly_newsletter', self::DEFAULT_NEWSLETTER_WORKFLOW);
        $msResp = $this->mindStudio->runWorkflow(
            $familyId,
            $triggeredByUserId !== null && $triggeredByUserId > 0 ? $triggeredByUserId : null,
            'newsletter',
            $workflow,
            'WEEKLY_NEWSLETTER',
            $variables,
            true,
            false
        );

        $aiParsed = $this->extractNewsletterPayload($msResp['result']);
        $macroSummary = $aiParsed['macro_summary'] !== ''
            ? $aiParsed['macro_summary']
            : 'Veckans portfölj- och makrosammanfattning kunde inte genereras i detalj.';
        $macroSentiment = $aiParsed['macro_sentiment'];
        $mergedCards = $this->mergeCardsWithNarratives($assetsPayload, $aiParsed['narratives']);

        $assetCardsWrapper = [
            'portfolio_return_1w' => $portfolioSummary['portfolio_return_1w'],
            'omxspi_return_1w'    => $portfolioSummary['omxspi_return_1w'],
            'macro_sentiment'     => $macroSentiment,
            'portfolio_summary'   => $portfolioSummary,
            'cards'               => $mergedCards,
        ];

        $subject = $this->buildSubject($familyName, $targetYearWeek, $newsletterDate, $isExtraEdition);
        $htmlBody = $this->renderEmailHtml([
            'family_name'       => $familyName,
            'year_week'         => $targetYearWeek,
            'week_label'        => $weekLabel,
            'newsletter_date'   => $newsletterDate,
            'subject'           => $subject,
            'macro_summary'     => $macroSummary,
            'macro_sentiment'   => $macroSentiment,
            'portfolio_summary' => $portfolioSummary,
            'cards'             => $mergedCards,
        ]);

        $encodedCardsJson = $this->encodeJson($assetCardsWrapper);
        $newsletterId = $this->persistNewsletterRow(
            $familyId,
            $targetYearWeek,
            $newsletterDate,
            $macroSummary,
            $macroSentiment,
            $encodedCardsJson,
            $htmlBody
        );

        // Spara korresponderande per-bolagskort i asset_analyses (WEEKLY_NEWSLETTER)
        $analysisTs = $nowStockholm->format('Y-m-d H:i:s');
        $db = $this->db();
        $insAnalysis = $db->prepare(
            "INSERT INTO asset_analyses
               (family_id, family_asset_id, analysis_date, source, card_json, created_by_user_id, created_at)
             VALUES
               (:fid, :aid, :adt, 'WEEKLY_NEWSLETTER', :cjson, :uid, :cat)"
        );
        foreach ($mergedCards as $card) {
            $aid = isset($card['asset_id']) ? (int) $card['asset_id'] : 0;
            if ($aid <= 0) {
                continue;
            }
            $cardWithMeta = array_merge($card, [
                'source'          => 'WEEKLY_NEWSLETTER',
                'year_week'       => $targetYearWeek,
                'newsletter_date' => $newsletterDate,
            ]);
            $insAnalysis->execute([
                ':fid'   => $familyId,
                ':aid'   => $aid,
                ':adt'   => $analysisTs,
                ':cjson' => $this->encodeJson($cardWithMeta),
                ':uid'   => $triggeredByUserId !== null && $triggeredByUserId > 0 ? $triggeredByUserId : null,
                ':cat'   => $analysisTs,
            ]);
        }

        $usage = is_array($msResp['usage'] ?? null) ? $msResp['usage'] : [];
        return [
            'newsletter_id'   => $newsletterId,
            'year_week'       => $targetYearWeek,
            'newsletter_date' => $newsletterDate,
            'subject'         => $subject,
            'macro_summary'   => $macroSummary,
            'macro_sentiment' => $macroSentiment,
            'cards_count'     => count($mergedCards),
            'cards'           => $mergedCards,
            'cost_usd'        => (string) ($usage['cost_usd'] ?? $msResp['cost_usd'] ?? '0.000000'),
            'cost_sek'        => (string) ($usage['cost_sek'] ?? '0.00'),
            'model_name'      => (string) ($msResp['model_name'] ?? ''),
            'html_preview'    => $htmlBody,
        ];
    }

    /**
     * @param ?list<mixed> $recipientUserIds
     * @return array<string, mixed>
     */
    public function sendNewsletter(
        int $familyId,
        int $newsletterId,
        ?array $recipientUserIds = null,
        ?string $testEmail = null
    ): array {
        if ($newsletterId <= 0) {
            throw new NewsSweepException('INVALID_NEWSLETTER_ID', 'Ogiltigt veckobrevs-ID.', 422);
        }

        $db = $this->db();
        $stmt = $db->prepare(
            'SELECT id, year_week, newsletter_date, macro_summary, macro_sentiment, asset_cards_json, html_body, sent_at
             FROM weekly_newsletters
             WHERE id = :nid AND family_id = :fid
             LIMIT 1'
        );
        $stmt->execute([':nid' => $newsletterId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new NewsSweepException('NEWSLETTER_NOT_FOUND', 'Vald veckobrevsutgåva hittades inte i din familj.', 404);
        }

        $familyName = $this->loadFamilyName($familyId);
        $yearWeek = (string) $row['year_week'];
        $newsletterDate = (string) $row['newsletter_date'];
        $isExtra = str_contains(strtoupper($yearWeek), '-E');
        $subject = $this->buildSubject($familyName, $yearWeek, $newsletterDate, $isExtra);
        if ($testEmail !== null && trim($testEmail) !== '') {
            $subject = '[TEST] ' . $subject;
        }

        $htmlBody = (string) ($row['html_body'] ?? '');
        if ($htmlBody === '') {
            $decoded = is_string($row['asset_cards_json'] ?? null) ? json_decode($row['asset_cards_json'], true) : [];
            $htmlBody = $this->renderEmailHtml([
                'family_name'       => $familyName,
                'year_week'         => $yearWeek,
                'week_label'        => $yearWeek,
                'newsletter_date'   => $newsletterDate,
                'subject'           => $subject,
                'macro_summary'     => (string) ($row['macro_summary'] ?? ''),
                'macro_sentiment'   => (string) ($row['macro_sentiment'] ?? 'NEUTRAL'),
                'portfolio_summary' => is_array($decoded['portfolio_summary'] ?? null) ? $decoded['portfolio_summary'] : [],
                'cards'             => is_array($decoded['cards'] ?? null) ? $decoded['cards'] : [],
            ]);
        }

        $plainBody = $this->buildPlainTextFallback($subject, (string) ($row['macro_summary'] ?? ''), (string) ($row['asset_cards_json'] ?? ''));

        if ($testEmail !== null && trim($testEmail) !== '') {
            $recipients = [['id' => 0, 'display_name' => 'Test', 'email' => trim($testEmail), 'role' => 'TEST']];
        } else {
            $recipients = $this->resolveRecipients($familyId, $recipientUserIds);
        }

        $sent = [];
        $failed = [];
        $mailer = null;

        foreach ($recipients as $rcpt) {
            try {
                if ($this->mailSender !== null) {
                    ($this->mailSender)($rcpt['email'], $subject, $plainBody, $htmlBody);
                } else {
                    if ($mailer === null) {
                        $mailer = new Mailer();
                    }
                    // OBS: Min Ekonomis Mailer::send tar ($toEmail, $subject, $textBody, $htmlBody)
                    $mailer->send($rcpt['email'], $subject, $plainBody, $htmlBody);
                }
                $sent[] = [
                    'id'           => $rcpt['id'],
                    'display_name' => $rcpt['display_name'],
                    'email'        => $rcpt['email'],
                ];
            } catch (Throwable $e) {
                $failed[] = [
                    'id'      => $rcpt['id'],
                    'email'   => $rcpt['email'],
                    'message' => $e->getMessage(),
                ];
            }
        }

        if ($testEmail === null && $sent !== []) {
            $db->prepare('UPDATE weekly_newsletters SET sent_at = :sat, updated_at = :uat WHERE id = :nid AND family_id = :fid')
                ->execute([
                    ':sat' => date('Y-m-d H:i:s'),
                    ':uat' => date('Y-m-d H:i:s'),
                    ':nid' => $newsletterId,
                    ':fid' => $familyId,
                ]);
        }

        return [
            'newsletter_id' => $newsletterId,
            'year_week'     => $yearWeek,
            'subject'       => $subject,
            'is_test'       => $testEmail !== null,
            'sent_count'    => count($sent),
            'failed_count'  => count($failed),
            'sent'          => $sent,
            'failed'        => $failed,
        ];
    }

    // ==================== ON-DEMAND ENSKILD BOLAGSANALYS ====================

    /**
     * @return array<string, mixed>
     */
    public function refreshSingleAssetAnalysis(TenantContext $ctx, int $assetId): array
    {
        $familyId = $ctx->requireFamilyId();
        if ($assetId <= 0) {
            throw new NewsSweepException('INVALID_ASSET_ID', 'Ange ett giltigt family_asset_id.', 422);
        }
        if (!(new AccountVisibilityService($this->db()))->canViewAsset($familyId, $ctx->userId, $assetId)) {
            throw new NewsSweepException('FORBIDDEN', 'Åtkomst nekad till detta värdepapper.', 403);
        }

        $assetPayload = $this->buildSingleAssetPayload($familyId, $assetId);
        if ($assetPayload === null) {
            throw new NewsSweepException('ASSET_NOT_FOUND', 'Tillgången hittades inte i din familj eller saknar stöd för bolagsanalys.', 404);
        }
        $rootAssetId = (int) $assetPayload['asset_id'];
        $prevText = $this->loadLatestPreviousAnalysisSummary($familyId, $rootAssetId);

        $workflow = MindStudioClient::resolveWorkflowName('single_asset_analysis', self::DEFAULT_SINGLE_ASSET_WORKFLOW);
        $msResp = $this->mindStudio->runWorkflow(
            $familyId,
            $ctx->userId > 0 ? $ctx->userId : null,
            'newsletter',
            $workflow,
            'SINGLE_ASSET_ANALYSIS',
            [
                'asset_payload_json'     => $this->encodeJson($assetPayload),
                'previous_analysis_text' => $prevText,
            ],
            true,
            false
        );

        $aiParsed = $this->extractSingleAssetAnalysisPayload($msResp['result']);
        $stockholmTz = new DateTimeZone('Europe/Stockholm');
        $nowStockholm = new DateTimeImmutable('now', $stockholmTz);
        $analysisDate = $nowStockholm->format('Y-m-d');
        $analysisTs = $nowStockholm->format('Y-m-d H:i:s');

        $card = $this->buildSingleAssetCard($assetPayload, $aiParsed, $analysisDate, 'ON_DEMAND');
        $card['created_at'] = $analysisTs;

        $db = $this->db();
        $db->prepare(
            "INSERT INTO asset_analyses
               (family_id, family_asset_id, analysis_date, source, card_json, created_by_user_id, created_at)
             VALUES
               (:fid, :aid, :adt, 'ON_DEMAND', :cjson, :uid, :cat)"
        )->execute([
            ':fid'   => $familyId,
            ':aid'   => $rootAssetId,
            ':adt'   => $analysisTs,
            ':cjson' => $this->encodeJson($card),
            ':uid'   => $ctx->userId > 0 ? $ctx->userId : null,
            ':cat'   => $analysisTs,
        ]);
        $analysisId = (int) $db->lastInsertId();

        $usage = is_array($msResp['usage'] ?? null) ? $msResp['usage'] : [];
        return [
            'analysis_id' => $analysisId,
            'asset_id'    => $rootAssetId,
            'asset_name'  => (string) $assetPayload['name'],
            'analysis'    => [
                'id'               => $analysisId,
                'analysis_date'    => $analysisTs,
                'source'           => 'ON_DEMAND',
                'year_week'        => '',
                'sentiment'        => (string) $card['sentiment'],
                'signal_strength'  => $card['signal_strength'],
                'signal_direction' => $card['signal_direction'],
                'signal_label'     => (string) $card['signal_label'],
                'signal_arrow'     => (string) $card['signal_arrow'],
                'summary'          => (string) $card['conclusion'],
                'raw_card'         => $card,
            ],
            'cost_usd'   => (string) ($usage['cost_usd'] ?? $msResp['cost_usd'] ?? '0.000000'),
            'cost_sek'   => (string) ($usage['cost_sek'] ?? '0.00'),
            'model_name' => (string) ($msResp['model_name'] ?? ''),
            'message'    => sprintf('Analys uppdaterad (%s)!', $analysisDate),
        ];
    }

    // ==================== DETERMINISTISK DATAUPPSAMLING ====================

    /**
     * @return array<string, mixed>
     */
    public function buildPortfolioSummary(int $familyId, ?string $asOfDate = null): array
    {
        $db = $this->db();
        $date = $asOfDate ?? date('Y-m-d');
        $totalValueSek = '0.00';
        try {
            $overview = (new PortfolioOverviewService($db))->getOverview($familyId, null, false, 'ACTIVE', null, 'exclude');
            $totalValueSek = (string) ($overview['kpis']['total_portfolio_value_sek'] ?? '0.00');
        } catch (Throwable) {
            $totalValueSek = '0.00';
        }

        $port1w = null;
        $port1m = null;
        if (CorporateActionEngine::hasTable($db, 'investment_performance_snapshots')) {
            try {
                $stmt = $db->prepare(
                    'SELECT snapshot_date, twr_index
                     FROM investment_performance_snapshots
                     WHERE family_id = :fid AND account_id IS NULL AND snapshot_date <= :dt
                     ORDER BY snapshot_date ASC'
                );
                $stmt->execute([':fid' => $familyId, ':dt' => $date]);
                $snaps = $stmt->fetchAll() ?: [];
                $port1w = $this->computeSeriesLookbackPct($snaps, 'snapshot_date', 'twr_index', 7);
                $port1m = $this->computeSeriesLookbackPct($snaps, 'snapshot_date', 'twr_index', 30);
            } catch (Throwable) {
                $port1w = null;
                $port1m = null;
            }
        }

        $omx1w = null;
        $omx1m = null;
        if (CorporateActionEngine::hasTable($db, 'global_assets') && CorporateActionEngine::hasTable($db, 'daily_prices')) {
            try {
                $gStmt = $db->query("SELECT id FROM global_assets WHERE ticker = 'OMXSPI' OR asset_type = 'BENCHMARK' LIMIT 1");
                $gid = $gStmt !== false ? $gStmt->fetchColumn() : false;
                if ($gid !== false && (int) $gid > 0) {
                    $pStmt = $db->prepare(
                        'SELECT price_date, close_price FROM daily_prices WHERE global_asset_id = :gid AND price_date <= :dt ORDER BY price_date ASC'
                    );
                    $pStmt->execute([':gid' => (int) $gid, ':dt' => $date]);
                    $pRows = $pStmt->fetchAll() ?: [];
                    $omx1w = $this->computeSeriesLookbackPct($pRows, 'price_date', 'close_price', 7);
                    $omx1m = $this->computeSeriesLookbackPct($pRows, 'price_date', 'close_price', 30);
                }
            } catch (Throwable) {
                $omx1w = null;
                $omx1m = null;
            }
        }

        $alpha1w = ($port1w !== null && $omx1w !== null)
            ? (float) DecimalMath::sub((string) $port1w, (string) $omx1w, 2)
            : null;
        $alpha1m = ($port1m !== null && $omx1m !== null)
            ? (float) DecimalMath::sub((string) $port1m, (string) $omx1m, 2)
            : null;

        return [
            'as_of_date'             => $date,
            'total_value_sek'        => (float) $totalValueSek,
            'portfolio_return_1w'    => $port1w,
            'portfolio_return_1m'    => $port1m,
            'omxspi_return_1w'       => $omx1w,
            'omxspi_return_1m'       => $omx1m,
            'alpha_1w_pp'            => $alpha1w,
            'alpha_1m_pp'            => $alpha1m,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function buildAssetsPayload(int $familyId, ?int $onlyAssetId = null): array
    {
        $db = $this->db();
        $sql = "SELECT fa.id, fa.global_asset_id, fa.ticker, fa.name, fa.asset_type, fa.status,
                       fa.currency, fa.country, s.name AS sector_name
                FROM family_assets fa
                LEFT JOIN sectors s ON s.id = fa.sector_id
                WHERE fa.family_id = :fid AND fa.parent_asset_id IS NULL";
        $params = [':fid' => $familyId];
        if ($onlyAssetId !== null) {
            $sql .= ' AND fa.id = :aid';
            $params[':aid'] = $onlyAssetId;
        } else {
            $sql .= " AND fa.status IN ('ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST') AND fa.asset_type IN ('STOCK', 'ETF', 'FUND')";
        }
        $sql .= " ORDER BY CASE fa.status WHEN 'ACTIVE' THEN 1 WHEN 'INDIRECT_HOLDING' THEN 2 WHEN 'WATCHLIST' THEN 3 ELSE 4 END ASC, fa.name ASC";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $assets = $stmt->fetchAll() ?: [];
        if ($onlyAssetId === null && $assets !== []) {
            $hiddenPrivate = array_flip((new AccountVisibilityService($db))->getHiddenPrivatePensionAssetIds($familyId, null));
            if ($hiddenPrivate !== []) {
                $assets = array_values(array_filter(
                    $assets,
                    static fn (array $row): bool => !isset($hiddenPrivate[(int) $row['id']])
                ));
            }
        }
        if ($assets === []) {
            return [];
        }

        $cutoff7d = date('Y-m-d H:i:s', time() - 7 * 86400);
        $hasReports = CorporateActionEngine::hasTable($db, 'reports');
        $hasNews = CorporateActionEngine::hasTable($db, 'asset_news') && CorporateActionEngine::hasTable($db, 'asset_news_links');

        $macroNews = [];
        if ($hasNews) {
            $mStmt = $db->prepare(
                'SELECT n.published_at, n.headline, n.impact_analysis, n.news_summary, n.overall_sentiment
                 FROM asset_news n
                 INNER JOIN asset_news_links l ON l.news_id = n.id AND l.family_id = n.family_id
                 WHERE n.family_id = :fid AND l.family_asset_id IS NULL AND n.published_at >= :cutoff
                 ORDER BY n.published_at DESC LIMIT 8'
            );
            $mStmt->execute([':fid' => $familyId, ':cutoff' => $cutoff7d]);
            foreach ($mStmt->fetchAll() ?: [] as $m) {
                $macroNews[] = [
                    'date'      => substr((string) $m['published_at'], 0, 10),
                    'headline'  => (string) $m['headline'],
                    'impact'    => (string) ($m['impact_analysis'] ?: $m['news_summary'] ?: ''),
                    'sentiment' => (string) ($m['overall_sentiment'] ?: 'NEUTRAL'),
                ];
            }
        }

        $payload = [];
        foreach ($assets as $a) {
            $aid = (int) $a['id'];
            $gid = $a['global_asset_id'] !== null ? (int) $a['global_asset_id'] : null;

            $curPrice = null;
            $chg1w = null;
            $chg1m = null;
            $rsi14 = null;
            $range52w = null;

            if ($gid !== null && $gid > 0) {
                $pStmt = $db->prepare(
                    'SELECT price_date, close_price, rsi_14, change_1v_pct, change_1m_pct
                     FROM daily_prices
                     WHERE global_asset_id = :gid
                     ORDER BY price_date DESC LIMIT 260'
                );
                $pStmt->execute([':gid' => $gid]);
                $pRows = $pStmt->fetchAll() ?: [];
                if ($pRows !== []) {
                    $latest = $pRows[0];
                    $curPrice = is_numeric($latest['close_price']) ? round((float) $latest['close_price'], 4) : null;
                    $rsi14 = $latest['rsi_14'] !== null ? round((float) $latest['rsi_14'], 2) : null;
                    $chg1w = $latest['change_1v_pct'] !== null ? round((float) $latest['change_1v_pct'], 2) : null;
                    $chg1m = $latest['change_1m_pct'] !== null ? round((float) $latest['change_1m_pct'], 2) : null;
                    $lows = [];
                    foreach ($pRows as $pr) {
                        if (is_numeric($pr['close_price']) && (float) $pr['close_price'] > 0) {
                            $lows[] = (float) $pr['close_price'];
                        }
                    }
                    if (count($lows) >= 2) {
                        $range52w = ['low' => round(min($lows), 2), 'high' => round(max($lows), 2)];
                    }
                }
            }

            $valuation = null;
            $valuationBasis = '';
            $currentZone = 'UNKNOWN';
            if ($hasReports) {
                $rStmt = $db->prepare(
                    "SELECT report_year, report_quarter, valuation_currency,
                            neg_min, neg_max, neutral_min, neutral_max, pos_min, pos_max
                     FROM reports
                     WHERE family_id = :fid AND family_asset_id = :aid AND neg_min IS NOT NULL AND pos_max IS NOT NULL
                     ORDER BY report_year DESC,
                              CASE report_quarter WHEN 'Q4' THEN 4 WHEN 'Q3' THEN 3 WHEN 'Q2' THEN 2 ELSE 1 END DESC
                     LIMIT 1"
                );
                $rStmt->execute([':fid' => $familyId, ':aid' => $aid]);
                $rep = $rStmt->fetch();
                if (is_array($rep) && (float) $rep['pos_max'] > 0) {
                    $valuation = [
                        'negMin'   => (float) $rep['neg_min'],
                        'negMax'   => (float) $rep['neg_max'],
                        'neuMax'   => (float) $rep['neutral_max'],
                        'posMax'   => (float) $rep['pos_max'],
                        'currency' => (string) ($rep['valuation_currency'] ?: $a['currency'] ?: 'SEK'),
                    ];
                    $valuationBasis = (string) $rep['report_quarter'] . ' ' . (int) $rep['report_year'];
                    if ($curPrice !== null) {
                        $currentZone = $curPrice < $valuation['negMax']
                            ? 'NEGATIVE'
                            : ($curPrice >= $valuation['neuMax'] ? 'POSITIVE' : 'NEUTRAL');
                    }
                }
            }

            $recentNews = [];
            if ($hasNews) {
                $nStmt = $db->prepare(
                    'SELECT n.published_at, n.headline, n.news_summary, n.overall_sentiment, l.asset_impact_sentiment, l.asset_impact_note
                     FROM asset_news n
                     INNER JOIN asset_news_links l ON l.news_id = n.id AND l.family_id = n.family_id
                     WHERE n.family_id = :fid AND l.family_asset_id = :aid AND n.published_at >= :cutoff
                     ORDER BY n.published_at DESC LIMIT 8'
                );
                $nStmt->execute([':fid' => $familyId, ':aid' => $aid, ':cutoff' => $cutoff7d]);
                foreach ($nStmt->fetchAll() ?: [] as $n) {
                    $recentNews[] = [
                        'date'      => substr((string) $n['published_at'], 0, 10),
                        'headline'  => (string) $n['headline'],
                        'summary'   => (string) ($n['asset_impact_note'] ?: $n['news_summary'] ?: ''),
                        'sentiment' => (string) ($n['asset_impact_sentiment'] ?: $n['overall_sentiment'] ?: 'NEUTRAL'),
                    ];
                }
            }

            $payload[] = [
                'asset_id'            => $aid,
                'ticker'              => (string) ($a['ticker'] ?? ''),
                'name'                => (string) $a['name'],
                'asset_type'          => strtoupper((string) $a['asset_type']),
                'asset_status'        => strtoupper((string) $a['status']),
                'sector'              => (string) ($a['sector_name'] ?? 'Övrigt'),
                'instrument_currency' => strtoupper((string) ($a['currency'] ?: 'SEK')),
                'current_price'       => $curPrice,
                'price_1w'            => null,
                'change_1w_pct'       => $chg1w,
                'price_1m'            => null,
                'change_1m_pct'       => $chg1m,
                'rsi_14'              => $rsi14,
                'valuation'           => $valuation,
                'valuation_basis'     => $valuationBasis,
                'current_zone'        => $currentZone,
                'range_52w'           => $range52w,
                'recent_news_7d'      => $recentNews,
                'macro_news_7d'       => $macroNews,
            ];
        }

        return $payload;
    }

    /**
     * @return ?array<string, mixed>
     */
    public function buildSingleAssetPayload(int $familyId, int $assetId): ?array
    {
        $list = $this->buildAssetsPayload($familyId, $assetId);
        return $list[0] ?? null;
    }

    /**
     * @param array<string, mixed> $assetPayload
     * @param array<string, mixed> $aiParsed
     * @return array<string, mixed>
     */
    public function buildSingleAssetCard(array $assetPayload, array $aiParsed, string $analysisDate, string $source): array
    {
        $sentiment = DailyNewsSweepService::normalizeSentiment($aiParsed['overall_sentiment'] ?? $aiParsed['sentiment'] ?? 'NEUTRAL');
        $signalLabel = trim((string) ($aiParsed['signal_label'] ?? match ($sentiment) {
            'POSITIVE' => 'Positiv',
            'NEGATIVE' => 'Negativ',
            default    => 'Neutral',
        }));
        $signalArrow = trim((string) ($aiParsed['signal_arrow'] ?? match ($sentiment) {
            'POSITIVE' => '↗',
            'NEGATIVE' => '↘',
            default    => '→',
        }));
        $conclusion = trim((string) ($aiParsed['conclusion'] ?? $aiParsed['summary'] ?? $aiParsed['narrative'] ?? ''));
        if ($conclusion === '') {
            $conclusion = 'Inga väsentliga förändringar sedan föregående analys.';
        }

        return [
            'asset_id'                 => (int) $assetPayload['asset_id'],
            'ticker'                   => (string) ($assetPayload['ticker'] ?? ''),
            'name'                     => (string) ($assetPayload['name'] ?? ''),
            'asset_type'               => (string) ($assetPayload['asset_type'] ?? 'STOCK'),
            'asset_status'             => (string) ($assetPayload['asset_status'] ?? 'ACTIVE'),
            'currency'                 => (string) ($assetPayload['instrument_currency'] ?? 'SEK'),
            'current_price'            => $assetPayload['current_price'],
            'change_1w_pct'            => $assetPayload['change_1w_pct'],
            'change_1m_pct'            => $assetPayload['change_1m_pct'],
            'rsi_14'                   => $assetPayload['rsi_14'],
            'valuation'                => $assetPayload['valuation'],
            'valuation_basis'          => (string) ($assetPayload['valuation_basis'] ?? ''),
            'range_52w'                => $assetPayload['range_52w'],
            'source'                   => $source,
            'analysis_date'            => $analysisDate,
            'sentiment'                => $sentiment,
            'signal_strength'          => $aiParsed['signal_strength'] ?? null,
            'signal_direction'         => $aiParsed['signal_direction'] ?? $sentiment,
            'signal_label'             => $signalLabel,
            'signal_arrow'             => $signalArrow,
            'quiet_week_carry_forward' => !empty($aiParsed['quiet_week_carry_forward']),
            'conclusion'               => $conclusion,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function extractSingleAssetAnalysisPayload(mixed $rawResult, int $depth = 0): array
    {
        if ($depth > 4 || $rawResult === null) {
            throw new NewsSweepException('INVALID_ASSET_ANALYSIS', 'MindStudio returnerade ingen giltig bolagsanalys.', 502);
        }
        if (is_string($rawResult)) {
            $parsed = EntityDiscoveryService::parseJsonTolerant($rawResult);
            if (!is_array($parsed)) {
                throw new NewsSweepException('INVALID_ASSET_ANALYSIS', 'Kunde inte tolka JSON från enskild bolagsanalys.', 502);
            }
            return $this->extractSingleAssetAnalysisPayload($parsed, $depth + 1);
        }
        if (!is_array($rawResult)) {
            throw new NewsSweepException('INVALID_ASSET_ANALYSIS', 'Oväntat format från enskild bolagsanalys.', 502);
        }

        $lower = [];
        foreach ($rawResult as $k => $v) {
            if (is_string($k)) {
                $lower[strtolower(trim($k))] = $v;
            }
        }
        if (isset($lower['conclusion']) || isset($lower['overall_sentiment']) || isset($lower['signal_direction']) || isset($lower['summary'])) {
            return $lower;
        }
        foreach (array_merge(['analysis_json', 'analysis', 'asset_analysis', 'card'], self::ENVELOPE_KEYS) as $ek) {
            if (array_key_exists($ek, $lower)) {
                return $this->extractSingleAssetAnalysisPayload($lower[$ek], $depth + 1);
            }
        }
        if (count($rawResult) === 1) {
            return $this->extractSingleAssetAnalysisPayload(reset($rawResult), $depth + 1);
        }
        return $lower;
    }

    /**
     * @return array{macro_summary: string, macro_sentiment: string, narratives: list<array<string, mixed>>}
     */
    public function extractNewsletterPayload(mixed $rawResult, int $depth = 0): array
    {
        $decoded = $this->unwrapNewsletterObject($rawResult, $depth);
        if (!is_array($decoded)) {
            throw new NewsSweepException('INVALID_NEWSLETTER_JSON', 'MindStudio returnerade ingen giltig JSON-struktur för veckobrevet.', 502);
        }

        $lower = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k)) {
                $lower[strtolower(trim($k))] = $v;
            }
        }

        $macroSummary = trim((string) (
            $lower['macro_summary']
            ?? $lower['portfolio_summary']
            ?? $lower['intro']
            ?? $lower['summary']
            ?? ''
        ));
        $macroSentiment = DailyNewsSweepService::normalizeSentiment(
            $lower['macro_sentiment'] ?? $lower['overall_sentiment'] ?? $lower['sentiment'] ?? 'NEUTRAL'
        );

        $rawNarratives = $lower['asset_narratives'] ?? $lower['asset_cards'] ?? $lower['cards'] ?? $lower['assets'] ?? [];
        if (is_string($rawNarratives)) {
            $parsedNar = EntityDiscoveryService::parseJsonTolerant($rawNarratives);
            $rawNarratives = is_array($parsedNar) ? $parsedNar : [];
        }
        $narratives = [];
        if (is_array($rawNarratives)) {
            foreach ($rawNarratives as $item) {
                if (is_array($item)) {
                    $narratives[] = $item;
                }
            }
        }

        return [
            'macro_summary'   => $macroSummary,
            'macro_sentiment' => $macroSentiment,
            'narratives'      => $narratives,
        ];
    }

    // ==================== OUTLOOK-SÄKER E-POST-HTML (MIN EKONOMI) ====================

    /**
     * Renderar 100 % tabellbaserad HTML utan position:absolute, position:relative eller transform:.
     *
     * @param array<string, mixed> $data
     */
    public function renderEmailHtml(array $data): string
    {
        $appUrl = Config::isLoaded() ? rtrim((string) Config::get('app.url', ''), '/') : '';
        $newsArchiveUrl = $this->esc($appUrl !== '' ? "{$appUrl}/news?tab=newsletters" : '/news?tab=newsletters');
        $familyName = $this->esc((string) ($data['family_name'] ?? 'Familjeportföljen'));
        $safeSubject = $this->esc((string) ($data['subject'] ?? 'Veckobrev'));
        $safeWeekLabel = $this->esc((string) ($data['week_label'] ?? ''));
        $safeDateSv = $this->esc($this->formatDateSv((string) ($data['newsletter_date'] ?? '')));
        $safeMacro = nl2br($this->esc((string) ($data['macro_summary'] ?? '')));
        $macroBadge = $this->renderEmailTaxonomyBadge((string) ($data['macro_sentiment'] ?? 'NEUTRAL'));

        $ps = is_array($data['portfolio_summary'] ?? null) ? $data['portfolio_summary'] : [];
        $valText = isset($ps['total_value_sek']) && is_numeric($ps['total_value_sek'])
            ? $this->formatSvNumber((float) $ps['total_value_sek'], 0) . ' kr'
            : '–';
        $ret1W = isset($ps['portfolio_return_1w']) && is_numeric($ps['portfolio_return_1w'])
            ? $this->formatSvPercent((float) $ps['portfolio_return_1w'], 1)
            : '–';
        $ret1M = isset($ps['portfolio_return_1m']) && is_numeric($ps['portfolio_return_1m'])
            ? $this->formatSvPercent((float) $ps['portfolio_return_1m'], 1)
            : '–';
        $omx1W = isset($ps['omxspi_return_1w']) && is_numeric($ps['omxspi_return_1w'])
            ? $this->formatSvPercent((float) $ps['omxspi_return_1w'], 1)
            : '–';
        $omx1M = isset($ps['omxspi_return_1m']) && is_numeric($ps['omxspi_return_1m'])
            ? $this->formatSvPercent((float) $ps['omxspi_return_1m'], 1)
            : '–';

        $cardsHtml = '';
        $cards = is_array($data['cards'] ?? null) ? $data['cards'] : [];
        foreach ($cards as $card) {
            if (is_array($card)) {
                $cardsHtml .= $this->renderEmailAssetCard($card, $appUrl);
            }
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="sv">
<head>
  <meta charset="UTF-8">
  <title>{$safeSubject}</title>
</head>
<body style="margin:0;padding:0;background-color:#F8FAFC;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#0F172A;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#F8FAFC;padding:20px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:660px;margin:0 auto;">
          <tr>
            <td style="background-color:#0F766E;border-radius:12px 12px 0 0;padding:22px 24px;color:#FFFFFF;">
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                <tr>
                  <td style="vertical-align:middle;">
                    <div style="font-size:11px;font-weight:600;letter-spacing:0.08em;text-transform:uppercase;color:#CCFBF1;">MIN EKONOMI · {$familyName}</div>
                    <h1 style="margin:4px 0 0 0;font-size:21px;line-height:1.25;font-weight:700;color:#FFFFFF;">Veckobrev {$safeWeekLabel}</h1>
                    <div style="margin-top:4px;font-size:12px;color:#E2F8F5;">{$safeDateSv}</div>
                  </td>
                  <td align="right" style="vertical-align:middle;">
                    <a href="{$newsArchiveUrl}" style="display:inline-block;padding:8px 14px;background-color:#FFFFFF;color:#0F766E;text-decoration:none;font-size:12px;font-weight:600;border-radius:8px;white-space:nowrap;">Öppna i appen →</a>
                  </td>
                </tr>
              </table>
            </td>
          </tr>
          <tr>
            <td style="background-color:#FFFFFF;border-left:1px solid #E2E8F0;border-right:1px solid #E2E8F0;border-bottom:1px solid #E2E8F0;border-radius:0 0 12px 12px;padding:20px 24px;">
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-bottom:16px;background-color:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;">
                <tr>
                  <td style="padding:12px 14px;width:34%;border-right:1px solid #E2E8F0;vertical-align:top;">
                    <div style="font-size:10px;text-transform:uppercase;letter-spacing:0.06em;color:#64748B;font-weight:600;">Portföljvärde</div>
                    <div style="margin-top:4px;font-size:16px;font-weight:700;color:#0F172A;font-variant-numeric:tabular-nums;">{$valText}</div>
                  </td>
                  <td style="padding:12px 14px;width:33%;border-right:1px solid #E2E8F0;vertical-align:top;">
                    <div style="font-size:10px;text-transform:uppercase;letter-spacing:0.06em;color:#64748B;font-weight:600;">Portfölj (1V / 1M)</div>
                    <div style="margin-top:4px;font-size:14px;font-weight:700;color:#0F172A;font-variant-numeric:tabular-nums;">{$ret1W} / {$ret1M}</div>
                  </td>
                  <td style="padding:12px 14px;width:33%;vertical-align:top;">
                    <div style="font-size:10px;text-transform:uppercase;letter-spacing:0.06em;color:#64748B;font-weight:600;">OMXSPI (1V / 1M)</div>
                    <div style="margin-top:4px;font-size:14px;font-weight:700;color:#0F172A;font-variant-numeric:tabular-nums;">{$omx1W} / {$omx1M}</div>
                  </td>
                </tr>
              </table>
              <div style="margin-bottom:8px;">
                <span style="font-size:14px;font-weight:700;color:#0F172A;vertical-align:middle;margin-right:8px;">Portfölj- &amp; makrosammanfattning</span>
                {$macroBadge}
              </div>
              <p style="margin:0;font-size:13.5px;line-height:1.65;color:#334155;">{$safeMacro}</p>
            </td>
          </tr>
          <tr><td style="height:14px;font-size:1px;line-height:1px;">&nbsp;</td></tr>
          {$cardsHtml}
          <tr>
            <td style="padding:18px 8px 6px 8px;text-align:center;font-size:11px;line-height:1.6;color:#64748B;">
              Min Ekonomi · Familjeekonomi &amp; Investeringar · {$familyName}<br>
              <a href="{$newsArchiveUrl}" style="color:#0F766E;text-decoration:underline;">Visa samtliga veckobrev och nyhetsflödet i webbappen</a>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    /**
     * @param array<string, mixed> $card
     */
    private function renderEmailAssetCard(array $card, string $appUrl): string
    {
        $name = $this->esc((string) ($card['name'] ?? 'Innehav'));
        $currency = $this->esc((string) ($card['currency'] ?? 'SEK'));
        $assetId = isset($card['asset_id']) && is_numeric($card['asset_id']) ? (int) $card['asset_id'] : null;
        $currPrice = is_numeric($card['current_price'] ?? null)
            ? $this->formatSvNumber((float) $card['current_price'], 2) . ' ' . $currency
            : '–';
        $chg1W = is_numeric($card['change_1w_pct'] ?? null) ? $this->formatSvPercent((float) $card['change_1w_pct'], 1) : '–';
        $chg1M = is_numeric($card['change_1m_pct'] ?? null) ? $this->formatSvPercent((float) $card['change_1m_pct'], 1) : '–';
        $rsi = is_numeric($card['rsi_14'] ?? null) ? $this->formatSvNumber((float) $card['rsi_14'], 1) : '–';

        $sentiment = (string) ($card['sentiment'] ?? 'NEUTRAL');
        $signalLabel = trim((string) ($card['signal_label'] ?? 'Neutral'));
        $signalArrow = trim((string) ($card['signal_arrow'] ?? '→'));
        $signalBadge = $this->renderEmailTaxonomyBadge($sentiment, trim($signalLabel . ' ' . $signalArrow));
        $gaugeHtml = $this->renderEmailGaugeHtml($card);
        $conclusion = nl2br($this->esc((string) ($card['conclusion'] ?? 'Ingen sammanfattande bedömning angiven.')));
        $assetUrl = $assetId !== null
            ? $this->esc(($appUrl !== '' ? $appUrl : '') . '/investments/asset/' . $assetId)
            : '';
        $assetLinkHtml = $assetUrl !== ''
            ? '<a href="' . $assetUrl . '" style="font-size:12px;font-weight:600;color:#0F766E;text-decoration:none;">Öppna värdepapper →</a>'
            : '';

        return <<<HTML
          <tr>
            <td style="padding-bottom:12px;">
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#FFFFFF;border:1px solid #E2E8F0;border-radius:12px;">
                <tr>
                  <td style="padding:18px 20px;">
                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border-bottom:1px solid #F1F5F9;padding-bottom:10px;margin-bottom:10px;">
                      <tr>
                        <td style="vertical-align:top;">
                          <div style="font-size:15px;font-weight:700;color:#0F172A;">{$name} ({$currency})</div>
                          <div style="margin-top:4px;font-size:12px;color:#475569;">Kurs: <strong>{$currPrice}</strong> | 1V: {$chg1W} | 1M: {$chg1M} | RSI(14): <strong>{$rsi}</strong></div>
                        </td>
                        <td align="right" style="vertical-align:top;padding-left:10px;">{$signalBadge}</td>
                      </tr>
                    </table>
                    {$gaugeHtml}
                    <p style="margin:10px 0 0 0;font-size:13px;line-height:1.6;color:#334155;">{$conclusion}</p>
                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-top:10px;padding-top:8px;border-top:1px solid #F1F5F9;">
                      <tr>
                        <td align="right">{$assetLinkHtml}</td>
                      </tr>
                    </table>
                  </td>
                </tr>
              </table>
            </td>
          </tr>
HTML;
    }

    /**
     * @param array<string, mixed> $card
     */
    private function renderEmailGaugeHtml(array $card): string
    {
        $price = is_numeric($card['current_price'] ?? null) ? (float) $card['current_price'] : null;
        $val = is_array($card['valuation'] ?? null) ? $card['valuation'] : null;
        $r52 = is_array($card['range_52w'] ?? null) ? $card['range_52w'] : null;
        $currency = $this->esc((string) ($val['currency'] ?? $card['currency'] ?? 'SEK'));

        if ($val !== null && isset($val['negMin'], $val['negMax'], $val['neuMax'], $val['posMax'])) {
            $min = (float) $val['negMin'];
            $negMax = (float) $val['negMax'];
            $neuMax = (float) $val['neuMax'];
            $max = (float) $val['posMax'];
            $span = max(0.0001, $max - $min);
            $wNeg = max(5, min(90, (int) round((($negMax - $min) / $span) * 100)));
            $wNeu = max(5, min(90 - $wNeg, (int) round((($neuMax - $negMax) / $span) * 100)));
            $wPos = max(5, 100 - $wNeg - $wNeu);
            $rawPct = $price !== null ? (($price - $min) / $span) * 100.0 : 50.0;
            $pct = max(2.0, min(98.0, $rawPct));
            $markerPct = 4;
            $leftPct = round(($pct / 100.0) * (100 - $markerPct), 1);
            $rightPct = round(100.0 - $markerPct - $leftPct, 1);

            $minLbl = $this->formatSvNumber($min, 0);
            $negLbl = $this->formatSvNumber($negMax, 0);
            $neuLbl = $this->formatSvNumber($neuMax, 0);
            $maxLbl = $this->formatSvNumber($max, 0);

            return <<<HTML
              <table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation" bgcolor="#F8FAFC" style="border-collapse:collapse;background-color:#F8FAFC;border:1px solid #E2E8F0;">
                <tr>
                  <td style="padding:10px 12px;">
                    <table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation" style="font-size:10.5px;margin-bottom:4px;">
                      <tr>
                        <td style="color:#BE123C;font-weight:600;">Negativ ({$minLbl}–{$negLbl})</td>
                        <td align="center" style="color:#1D4ED8;font-weight:600;">Neutral ({$negLbl}–{$neuLbl})</td>
                        <td align="right" style="color:#047857;font-weight:600;">Positiv ({$neuLbl}–{$maxLbl} {$currency})</td>
                      </tr>
                    </table>
                    <table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation" style="border-collapse:collapse;table-layout:fixed;">
                      <tr>
                        <td width="{$leftPct}%" style="font-size:1px;line-height:1px;">&nbsp;</td>
                        <td width="{$markerPct}%" align="center" style="font-size:12px;line-height:12px;color:#0F172A;font-weight:bold;">&#9660;</td>
                        <td width="{$rightPct}%" style="font-size:1px;line-height:1px;">&nbsp;</td>
                      </tr>
                    </table>
                    <table width="100%" height="10" cellpadding="0" cellspacing="0" border="0" role="presentation" style="border-collapse:collapse;table-layout:fixed;height:10px;">
                      <tr>
                        <td width="{$wNeg}%" height="10" bgcolor="#FDA4AF" style="font-size:1px;line-height:10px;background-color:#FDA4AF;">&nbsp;</td>
                        <td width="{$wNeu}%" height="10" bgcolor="#93C5FD" style="font-size:1px;line-height:10px;background-color:#93C5FD;">&nbsp;</td>
                        <td width="{$wPos}%" height="10" bgcolor="#6EE7B7" style="font-size:1px;line-height:10px;background-color:#6EE7B7;">&nbsp;</td>
                      </tr>
                    </table>
                  </td>
                </tr>
              </table>
HTML;
        }

        if ($r52 !== null && isset($r52['low'], $r52['high']) && (float) $r52['high'] > (float) $r52['low']) {
            $low = (float) $r52['low'];
            $high = (float) $r52['high'];
            $rawPct = $price !== null ? (($price - $low) / ($high - $low)) * 100.0 : 50.0;
            $pct = max(2.0, min(98.0, $rawPct));
            $markerPct = 4;
            $leftPct = round(($pct / 100.0) * (100 - $markerPct), 1);
            $rightPct = round(100.0 - $markerPct - $leftPct, 1);
            $lowLbl = $this->formatSvNumber($low, 2);
            $highLbl = $this->formatSvNumber($high, 2);

            return <<<HTML
              <table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation" bgcolor="#F8FAFC" style="border-collapse:collapse;background-color:#F8FAFC;border:1px solid #E2E8F0;">
                <tr>
                  <td style="padding:10px 12px;">
                    <table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation" style="font-size:10.5px;color:#475569;margin-bottom:4px;">
                      <tr>
                        <td><strong>52V Lägsta:</strong> {$lowLbl} {$currency}</td>
                        <td align="right"><strong>52V Högsta:</strong> {$highLbl} {$currency}</td>
                      </tr>
                    </table>
                    <table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation" style="border-collapse:collapse;table-layout:fixed;">
                      <tr>
                        <td width="{$leftPct}%" style="font-size:1px;line-height:1px;">&nbsp;</td>
                        <td width="{$markerPct}%" align="center" style="font-size:12px;line-height:12px;color:#0F172A;font-weight:bold;">&#9660;</td>
                        <td width="{$rightPct}%" style="font-size:1px;line-height:1px;">&nbsp;</td>
                      </tr>
                    </table>
                    <table width="100%" height="10" cellpadding="0" cellspacing="0" border="0" role="presentation" style="border-collapse:collapse;table-layout:fixed;height:10px;">
                      <tr>
                        <td width="100%" height="10" bgcolor="#CBD5E1" style="font-size:1px;line-height:10px;background-color:#CBD5E1;">&nbsp;</td>
                      </tr>
                    </table>
                  </td>
                </tr>
              </table>
HTML;
        }

        return '<div style="background-color:#F8FAFC;border:1px dashed #CBD5E1;padding:8px 12px;font-size:11.5px;color:#64748B;">Värderingsspann eller 52V-intervall saknas ännu.</div>';
    }

    // ==================== INTERNA HJÄLPARE ====================

    /**
     * @param list<array<string, mixed>> $assetsPayload
     * @param list<array<string, mixed>> $narratives
     * @return list<array<string, mixed>>
     */
    private function mergeCardsWithNarratives(array $assetsPayload, array $narratives): array
    {
        $byId = [];
        $byTicker = [];
        foreach ($narratives as $n) {
            $nl = [];
            foreach ($n as $k => $v) {
                if (is_string($k)) {
                    $nl[strtolower(trim($k))] = $v;
                }
            }
            if (isset($nl['asset_id']) && is_numeric($nl['asset_id'])) {
                $byId[(int) $nl['asset_id']] = $nl;
            }
            if (isset($nl['ticker']) && is_string($nl['ticker']) && trim($nl['ticker']) !== '') {
                $byTicker[strtoupper(trim($nl['ticker']))] = $nl;
            }
        }

        $cards = [];
        $today = date('Y-m-d');
        foreach ($assetsPayload as $asset) {
            $aid = (int) $asset['asset_id'];
            $tk = strtoupper(trim((string) ($asset['ticker'] ?? '')));
            $nar = $byId[$aid] ?? ($tk !== '' ? ($byTicker[$tk] ?? []) : []);
            $cards[] = $this->buildSingleAssetCard($asset, $nar, $today, 'WEEKLY_NEWSLETTER');
        }
        return $cards;
    }

    private function allocateYearWeek(int $familyId, string $baseYearWeek, bool $isExtra): string
    {
        if (!$isExtra && !$this->yearWeekExists($familyId, $baseYearWeek)) {
            return substr($baseYearWeek, 0, 16);
        }
        if (!$isExtra && $this->yearWeekExists($familyId, $baseYearWeek) && !$this->hasRegularNewsletterBeenSentForWeek($familyId, $baseYearWeek)) {
            return substr($baseYearWeek, 0, 16);
        }
        for ($n = 1; $n <= 99; $n++) {
            $candidate = substr("{$baseYearWeek}-E{$n}", 0, 16);
            if (!$this->yearWeekExists($familyId, $candidate)) {
                return $candidate;
            }
        }
        throw new NewsSweepException('YEAR_WEEK_EXHAUSTED', 'Kunde inte skapa unikt utgåve-ID för extra veckobrev.', 409);
    }

    private function yearWeekExists(int $familyId, string $yearWeek): bool
    {
        $stmt = $this->db()->prepare('SELECT id FROM weekly_newsletters WHERE family_id = :fid AND year_week = :yw LIMIT 1');
        $stmt->execute([':fid' => $familyId, ':yw' => $yearWeek]);
        return $stmt->fetchColumn() !== false;
    }

    private function persistNewsletterRow(
        int $familyId,
        string $yearWeek,
        string $newsletterDate,
        string $macroSummary,
        string $macroSentiment,
        string $assetCardsJson,
        string $htmlBody
    ): int {
        $db = $this->db();
        $chk = $db->prepare('SELECT id FROM weekly_newsletters WHERE family_id = :fid AND year_week = :yw LIMIT 1');
        $chk->execute([':fid' => $familyId, ':yw' => $yearWeek]);
        $existingId = $chk->fetchColumn();
        $now = date('Y-m-d H:i:s');

        if ($existingId !== false && (int) $existingId > 0) {
            $db->prepare(
                'UPDATE weekly_newsletters
                 SET newsletter_date = :dt, macro_summary = :ms, macro_sentiment = :msent,
                     asset_cards_json = :cards, html_body = :html, updated_at = :uat
                 WHERE id = :nid AND family_id = :fid'
            )->execute([
                ':dt'    => $newsletterDate,
                ':ms'    => $macroSummary,
                ':msent' => $macroSentiment,
                ':cards' => $assetCardsJson,
                ':html'  => $htmlBody,
                ':uat'   => $now,
                ':nid'   => (int) $existingId,
                ':fid'   => $familyId,
            ]);
            return (int) $existingId;
        }

        $db->prepare(
            'INSERT INTO weekly_newsletters
               (family_id, year_week, newsletter_date, macro_summary, macro_sentiment, asset_cards_json, html_body, sent_at, created_at, updated_at)
             VALUES
               (:fid, :yw, :dt, :ms, :msent, :cards, :html, NULL, :cat, :uat)'
        )->execute([
            ':fid'   => $familyId,
            ':yw'    => $yearWeek,
            ':dt'    => $newsletterDate,
            ':ms'    => $macroSummary,
            ':msent' => $macroSentiment,
            ':cards' => $assetCardsJson,
            ':html'  => $htmlBody,
            ':cat'   => $now,
            ':uat'   => $now,
        ]);
        return (int) $db->lastInsertId();
    }

    private function loadFamilyName(int $familyId): string
    {
        $stmt = $this->db()->prepare('SELECT name FROM families WHERE id = :fid LIMIT 1');
        $stmt->execute([':fid' => $familyId]);
        $name = $stmt->fetchColumn();
        return is_string($name) && trim($name) !== '' ? trim($name) : 'Familjeportföljen';
    }

    private function loadPreviousNewsletterJson(int $familyId): string
    {
        $stmt = $this->db()->prepare(
            'SELECT asset_cards_json FROM weekly_newsletters WHERE family_id = :fid ORDER BY newsletter_date DESC, id DESC LIMIT 1'
        );
        $stmt->execute([':fid' => $familyId]);
        $raw = $stmt->fetchColumn();
        return is_string($raw) && trim($raw) !== '' ? trim($raw) : 'Ingen tidigare utgåva';
    }

    private function loadLatestPreviousAnalysisSummary(int $familyId, int $assetId): string
    {
        if (!CorporateActionEngine::hasTable($this->db(), 'asset_analyses')) {
            return 'Ingen tidigare analys';
        }
        $stmt = $this->db()->prepare(
            'SELECT card_json FROM asset_analyses WHERE family_id = :fid AND family_asset_id = :aid ORDER BY analysis_date DESC, id DESC LIMIT 1'
        );
        $stmt->execute([':fid' => $familyId, ':aid' => $assetId]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw) || trim($raw) === '') {
            return 'Ingen tidigare analys';
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['conclusion']) && trim((string) $decoded['conclusion']) !== '') {
            return trim((string) $decoded['conclusion']);
        }
        return 'Ingen tidigare analys';
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function computeSeriesLookbackPct(array $rows, string $dateKey, string $valKey, int $daysBack): ?float
    {
        $count = count($rows);
        if ($count < 2) {
            return null;
        }
        $last = $rows[$count - 1];
        $lastDate = (string) ($last[$dateKey] ?? '');
        $lastVal = (string) ($last[$valKey] ?? '0');
        if ($lastDate === '' || DecimalMath::compare($lastVal, '0', 6) <= 0) {
            return null;
        }
        $targetDate = date('Y-m-d', strtotime($lastDate . " -{$daysBack} days") ?: (time() - $daysBack * 86400));
        $ref = null;
        for ($i = $count - 2; $i >= 0; $i--) {
            if ((string) ($rows[$i][$dateKey] ?? '') <= $targetDate) {
                $ref = (string) ($rows[$i][$valKey] ?? '0');
                break;
            }
        }
        if ($ref === null || DecimalMath::compare($ref, '0', 6) <= 0) {
            return null;
        }
        $pct = DecimalMath::percent(DecimalMath::sub($lastVal, $ref, 6), $ref, 2);
        return $pct !== null ? (float) $pct : null;
    }

    /**
     * @return ?array<string, mixed>
     */
    private function unwrapNewsletterObject(mixed $raw, int $depth = 0): ?array
    {
        if ($depth > 4 || $raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $parsed = EntityDiscoveryService::parseJsonTolerant($raw);
            return is_array($parsed) ? $this->unwrapNewsletterObject($parsed, $depth + 1) : null;
        }
        if (!is_array($raw)) {
            return null;
        }
        $lower = [];
        foreach ($raw as $k => $v) {
            if (is_string($k)) {
                $lower[strtolower(trim($k))] = $v;
            }
        }
        if (isset($lower['macro_summary']) || isset($lower['asset_narratives']) || isset($lower['asset_cards'])) {
            return $raw;
        }
        foreach (self::ENVELOPE_KEYS as $ek) {
            if (array_key_exists($ek, $lower)) {
                $inner = $this->unwrapNewsletterObject($lower[$ek], $depth + 1);
                if (is_array($inner)) {
                    return $inner;
                }
            }
        }
        if (count($raw) === 1) {
            return $this->unwrapNewsletterObject(reset($raw), $depth + 1);
        }
        return $raw;
    }

    private function buildSubject(string $familyName, string $yearWeek, string $newsletterDate, bool $isExtra): string
    {
        $dateSv = $this->formatDateSv($newsletterDate);
        $prefix = $isExtra ? 'Min Ekonomi – Extra veckobrev' : 'Min Ekonomi – Veckobrev';
        return "{$prefix} {$yearWeek} ({$familyName}, {$dateSv})";
    }

    private function buildPlainTextFallback(string $subject, string $macroSummary, string $assetCardsJson): string
    {
        $lines = [$subject, str_repeat('=', 48), '', $macroSummary, ''];
        $decoded = json_decode($assetCardsJson, true);
        $cards = (is_array($decoded) && isset($decoded['cards']) && is_array($decoded['cards'])) ? $decoded['cards'] : [];
        foreach ($cards as $c) {
            if (!is_array($c)) {
                continue;
            }
            $lines[] = (string) ($c['name'] ?? 'Innehav') . ' — ' . (string) ($c['signal_label'] ?? 'Neutral') . ' ' . (string) ($c['signal_arrow'] ?? '→');
            $lines[] = trim((string) ($c['conclusion'] ?? ''));
            $lines[] = '';
        }
        return implode("\n", $lines);
    }

    private function renderEmailTaxonomyBadge(string $sentiment, ?string $customLabel = null): string
    {
        $s = strtoupper(trim($sentiment));
        if ($s === 'POSITIVE') {
            $bg = '#ECFDF5'; $bd = '#A7F3D0'; $fg = '#047857'; $lbl = $customLabel ?: 'Positiv';
        } elseif ($s === 'NEGATIVE') {
            $bg = '#FFF1F2'; $bd = '#FECDD3'; $fg = '#BE123C'; $lbl = $customLabel ?: 'Negativ';
        } else {
            $bg = '#EFF6FF'; $bd = '#BFDBFE'; $fg = '#1D4ED8'; $lbl = $customLabel ?: 'Neutral';
        }
        return '<span style="display:inline-block;padding:3px 9px;border-radius:999px;background-color:' . $bg . ';border:1px solid ' . $bd . ';color:' . $fg . ';font-size:11px;font-weight:600;white-space:nowrap;">' . $this->esc($lbl) . '</span>';
    }

    private function formatSvNumber(float $val, int $decimals): string
    {
        return number_format($val, $decimals, ',', ' ');
    }

    private function formatSvPercent(float $val, int $decimals = 1): string
    {
        $sign = $val > 0 ? '+' : '';
        return $sign . number_format($val, $decimals, ',', ' ') . ' %';
    }

    private function formatDateSv(string $iso): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m)) {
            return $iso;
        }
        return ((int) $m[3]) . ' ' . (self::MONTHS_SV[(int) $m[2]] ?? $m[2]) . ' ' . $m[1];
    }

    private function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function encodeJson(mixed $data): string
    {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded !== false ? $encoded : '{}';
    }
}
