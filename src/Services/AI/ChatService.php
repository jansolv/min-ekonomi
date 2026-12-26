<?php

declare(strict_types=1);

namespace MinEkonomi\Services\AI;

use InvalidArgumentException;
use MinEkonomi\Core\CryptoService;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Services\Accounts\AccountVisibilityService;
use MinEkonomi\Services\Investments\CorporateActionEngine;
use PDO;
use Throwable;

/**
 * Hanterar krypterade AI-chattkonversationer (AES-256-GCM per familj),
 * 8-meddelandens historikfönster, bolagskontext (`context_family_asset_id`),
 * MindStudio `finance_chat`-anrop och defensiv sanitisering av inline-diagram.
 */
final class ChatService
{
    public const ALLOWED_MODEL_MODES = ['fast', 'standard', 'deep'];
    public const ALLOWED_CHART_TYPES = ['bar', 'horizontal_bar', 'line', 'area', 'donut'];
    public const ALLOWED_CHART_UNITS = ['SEK', '%', 'antal'];
    public const ALLOWED_CHART_SORTS = ['asc', 'desc', 'none'];
    public const HISTORY_WINDOW = 8;
    public const MAX_CHARTS = 4;
    public const MAX_FOLLOW_UPS = 4;
    public const MAX_MESSAGE_CHARS = 4000;

    private ?PDO $injectedPdo;
    private CryptoService $crypto;
    private MindStudioClient $aiClient;
    private ChatContextBuilder $contextBuilder;

    public function __construct(
        ?PDO $pdo = null,
        ?CryptoService $crypto = null,
        ?MindStudioClient $aiClient = null
    ) {
        $this->injectedPdo = $pdo;
        $this->crypto = $crypto ?? new CryptoService();
        $this->aiClient = $aiClient ?? new MindStudioClient($pdo);
        $this->contextBuilder = new ChatContextBuilder($pdo);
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

    /**
     * Skickar en fråga till `finance_chat`, sparar både fråga och svar krypterat i DB
     * och returnerar det sanitiserade svaret inkl. uppmätt AI-kostnad och `context_asset`.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function sendMessage(TenantContext $ctx, array $input): array
    {
        $familyId = $ctx->requireFamilyId();
        $userId = $ctx->userId;

        $userMessageRaw = trim((string) ($input['user_message'] ?? $input['message'] ?? ''));
        if ($userMessageRaw === '') {
            throw new InvalidArgumentException('Skriv en fråga innan du skickar.');
        }
        if (mb_strlen($userMessageRaw, 'UTF-8') > self::MAX_MESSAGE_CHARS) {
            throw new InvalidArgumentException(sprintf('Frågan får vara högst %d tecken.', self::MAX_MESSAGE_CHARS));
        }

        $modelMode = strtolower(trim((string) ($input['model_mode'] ?? 'standard')));
        if (!in_array($modelMode, self::ALLOWED_MODEL_MODES, true)) {
            $modelMode = 'standard';
        }

        // Parse valfritt context_asset_id / context_family_asset_id / clear_context_asset
        $hasContextParam = array_key_exists('context_asset_id', $input) || array_key_exists('context_family_asset_id', $input);
        $rawContextAsset = $input['context_asset_id'] ?? $input['context_family_asset_id'] ?? null;
        $clearContext = !empty($input['clear_context_asset']) || ($hasContextParam && ($rawContextAsset === null || $rawContextAsset === '' || (is_numeric($rawContextAsset) && (int) $rawContextAsset <= 0)));
        $requestedAssetId = (!$clearContext && is_numeric($rawContextAsset) && (int) $rawContextAsset > 0)
            ? (int) $rawContextAsset
            : null;

        // Validera alltid att begärt bolag tillhör aktiv familj och är synligt för användaren
        $requestedContextAsset = null;
        if ($requestedAssetId !== null) {
            $requestedContextAsset = $this->resolveOwnedContextAsset($familyId, $requestedAssetId, $userId);
            if ($requestedContextAsset === null) {
                throw new ChatException('CONTEXT_ASSET_NOT_FOUND', 'Valt värdepapper hittades inte i din familj eller kräver pensionsfullmakt.', 404);
            }
        }

        $sessionId = isset($input['session_id']) && is_numeric($input['session_id']) && (int) $input['session_id'] > 0
            ? (int) $input['session_id']
            : null;

        $effectiveContextAssetId = $requestedAssetId;
        if ($sessionId !== null) {
            $session = $this->findOwnedSession($familyId, $userId, $sessionId);
            if ($session === null) {
                throw new ChatException('CHAT_SESSION_NOT_FOUND', 'Chattkonversationen hittades inte eller tillhör inte dig.', 404);
            }
            if (!$clearContext && !$hasContextParam) {
                $existingAssetId = isset($session['context_family_asset_id']) && $session['context_family_asset_id'] !== null
                    ? (int) $session['context_family_asset_id']
                    : null;
                $effectiveContextAssetId = ($existingAssetId !== null && $existingAssetId > 0) ? $existingAssetId : null;
            }
        } else {
            $title = self::deriveSessionTitle($userMessageRaw);
            $session = $this->createSessionRow($familyId, $userId, $title, $modelMode, $effectiveContextAssetId);
            $sessionId = (int) $session['id'];
        }

        // Ladda de senaste 8 meddelandena (dekrypterade och PII-tvättade)
        $history = $this->loadRecentHistoryForAi($familyId, $sessionId, self::HISTORY_WINDOW);

        // Bygg deterministisk, PII-tvättad familjekontext (inkl. ai_base_context, investments, pension & focused_asset)
        $contextFilters = is_array($input['context_filters'] ?? null) ? $input['context_filters'] : [];
        $familyContext = $this->contextBuilder->build($familyId, $contextFilters, $effectiveContextAssetId, $userId);

        // Anropa MindStudio `finance_chat` (contextAlreadyScrubbed = true bevarar publika ISIN & rapporttabeller)
        $aiRes = $this->aiClient->financeChat(
            $ctx,
            $modelMode,
            $familyContext,
            $history,
            $userMessageRaw,
            true
        );

        // Hämta alltid frisk PDO efter MindStudio-anrop (skyddar mot MySQL server has gone away)
        $db = $this->db();

        $sanitized = self::sanitizeChatResult($aiRes['chat_result'] ?? []);
        $usage = is_array($aiRes['usage'] ?? null) ? $aiRes['usage'] : [];
        $costUsd = DecimalMath::normalize((string) ($usage['cost_usd'] ?? '0.000000'), 6);
        $costSek = DecimalMath::normalize((string) ($usage['cost_sek'] ?? '0.00'), 2);
        $modelUsed = (string) ($aiRes['model_name'] ?? 'mindstudio:finance_chat');
        $tokensIn = max(0, (int) ($aiRes['tokens_in'] ?? 0));
        $tokensOut = max(0, (int) ($aiRes['tokens_out'] ?? 0));

        // Kryptera både fråga och svar per familj (AES-256-GCM)
        $userContentEnc = $this->crypto->encryptString($familyId, $userMessageRaw, 'chat_message');
        $assistantContentEnc = $this->crypto->encryptString($familyId, $sanitized['answer_markdown'], 'chat_message');
        $chartsJson = json_encode($sanitized['charts'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        $followUpJson = json_encode($sanitized['follow_up_suggestions'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';

        $db->prepare(
            "INSERT INTO chat_messages (
                family_id, chat_session_id, role, content, charts_json, follow_up_json,
                model_used, model_mode, tokens_in, tokens_out, cost_usd, cost_sek
             ) VALUES (
                :fid, :sid, 'USER', :content, NULL, NULL,
                NULL, :mmode, 0, 0, 0.000000, 0.00
             )"
        )->execute([
            ':fid'     => $familyId,
            ':sid'     => $sessionId,
            ':content' => $userContentEnc,
            ':mmode'   => $modelMode,
        ]);
        $userMsgId = (int) $db->lastInsertId();

        $db->prepare(
            "INSERT INTO chat_messages (
                family_id, chat_session_id, role, content, charts_json, follow_up_json,
                model_used, model_mode, tokens_in, tokens_out, cost_usd, cost_sek
             ) VALUES (
                :fid, :sid, 'ASSISTANT', :content, :charts, :followups,
                :model, :mmode, :tin, :tout, :cusd, :csek
             )"
        )->execute([
            ':fid'       => $familyId,
            ':sid'       => $sessionId,
            ':content'   => $assistantContentEnc,
            ':charts'    => $chartsJson,
            ':followups' => $followUpJson,
            ':model'     => mb_substr($modelUsed, 0, 80),
            ':mmode'     => $modelMode,
            ':tin'       => $tokensIn,
            ':tout'      => $tokensOut,
            ':cusd'      => $costUsd,
            ':csek'      => $costSek,
        ]);
        $assistantMsgId = (int) $db->lastInsertId();

        // Uppdatera sessionssummeringar, titel & ev. ändrad context_family_asset_id
        $newTotalUsd = DecimalMath::add((string) ($session['total_cost_usd'] ?? '0.000000'), $costUsd, 6);
        $newTotalSek = DecimalMath::add((string) ($session['total_cost_sek'] ?? '0.00'), $costSek, 2);
        $newTitle = ((string) ($session['title'] ?? 'Ny chatt') === 'Ny chatt')
            ? self::deriveSessionTitle($userMessageRaw)
            : (string) $session['title'];
        $now = date('Y-m-d H:i:s');

        $hasCtxCol = CorporateActionEngine::hasColumn($db, 'chat_sessions', 'context_family_asset_id');
        if ($hasCtxCol) {
            $db->prepare(
                'UPDATE chat_sessions
                 SET title = :title,
                     model_mode = :mmode,
                     context_family_asset_id = :caid,
                     total_cost_usd = :tusd,
                     total_cost_sek = :tsek,
                     last_message_at = :lmsg,
                     updated_at = :upd
                 WHERE id = :sid AND family_id = :fid AND user_id = :uid'
            )->execute([
                ':title' => $newTitle,
                ':mmode' => $modelMode,
                ':caid'  => $effectiveContextAssetId,
                ':tusd'  => $newTotalUsd,
                ':tsek'  => $newTotalSek,
                ':lmsg'  => $now,
                ':upd'   => $now,
                ':sid'   => $sessionId,
                ':fid'   => $familyId,
                ':uid'   => $userId,
            ]);
        } else {
            $db->prepare(
                'UPDATE chat_sessions
                 SET title = :title,
                     model_mode = :mmode,
                     total_cost_usd = :tusd,
                     total_cost_sek = :tsek,
                     last_message_at = :lmsg,
                     updated_at = :upd
                 WHERE id = :sid AND family_id = :fid AND user_id = :uid'
            )->execute([
                ':title' => $newTitle,
                ':mmode' => $modelMode,
                ':tusd'  => $newTotalUsd,
                ':tsek'  => $newTotalSek,
                ':lmsg'  => $now,
                ':upd'   => $now,
                ':sid'   => $sessionId,
                ':fid'   => $familyId,
                ':uid'   => $userId,
            ]);
        }

        $contextAssetObj = $requestedContextAsset ?? (
            $effectiveContextAssetId !== null
                ? $this->resolveOwnedContextAsset($familyId, $effectiveContextAssetId, $userId)
                : null
        );

        return [
            'session' => [
                'id'                      => $sessionId,
                'title'                   => $newTitle,
                'model_mode'              => $modelMode,
                'context_family_asset_id' => $effectiveContextAssetId,
                'context_asset'           => $contextAssetObj,
                'total_cost_usd'          => $newTotalUsd,
                'total_cost_sek'          => $newTotalSek,
                'last_message_at'         => $now,
            ],
            'user_message' => [
                'id'         => $userMsgId,
                'role'       => 'USER',
                'content'    => $userMessageRaw,
                'model_mode' => $modelMode,
                'created_at' => $now,
            ],
            'assistant_message' => [
                'id'                    => $assistantMsgId,
                'role'                  => 'ASSISTANT',
                'content'               => $sanitized['answer_markdown'],
                'charts'                => $sanitized['charts'],
                'follow_up_suggestions' => $sanitized['follow_up_suggestions'],
                'model_used'            => $modelUsed,
                'model_mode'            => $modelMode,
                'tokens_in'             => $tokensIn,
                'tokens_out'            => $tokensOut,
                'cost_usd'              => $costUsd,
                'cost_sek'              => $costSek,
                'fx_usd_sek'            => (string) ($usage['fx_usd_sek'] ?? '10.500000'),
                'created_at'            => $now,
            ],
        ];
    }

    /**
     * Listar inloggad användares chattkonversationer i aktiv familj + dekrypterade meddelanden för aktiv session.
     *
     * @return array{sessions: list<array<string, mixed>>, active_session: array<string, mixed>|null, messages: list<array<string, mixed>>}
     */
    public function listHistory(TenantContext $ctx, ?int $sessionId = null): array
    {
        $familyId = $ctx->requireFamilyId();
        $userId = $ctx->userId;
        $db = $this->db();

        $hasCtxCol = CorporateActionEngine::hasColumn($db, 'chat_sessions', 'context_family_asset_id');
        if ($hasCtxCol && CorporateActionEngine::hasTable($db, 'family_assets')) {
            $stmt = $db->prepare(
                'SELECT cs.id, cs.title, cs.model_mode, cs.context_family_asset_id,
                        cs.total_cost_usd, cs.total_cost_sek, cs.last_message_at, cs.created_at,
                        fa.name AS ctx_asset_name, fa.ticker AS ctx_asset_ticker, fa.status AS ctx_asset_status
                 FROM chat_sessions cs
                 LEFT JOIN family_assets fa ON fa.id = cs.context_family_asset_id AND fa.family_id = cs.family_id
                 WHERE cs.family_id = :fid AND cs.user_id = :uid
                 ORDER BY COALESCE(cs.last_message_at, cs.created_at) DESC, cs.id DESC
                 LIMIT 50'
            );
        } else {
            $stmt = $db->prepare(
                'SELECT id, title, model_mode, NULL AS context_family_asset_id,
                        total_cost_usd, total_cost_sek, last_message_at, created_at,
                        NULL AS ctx_asset_name, NULL AS ctx_asset_ticker, NULL AS ctx_asset_status
                 FROM chat_sessions
                 WHERE family_id = :fid AND user_id = :uid
                 ORDER BY COALESCE(last_message_at, created_at) DESC, id DESC
                 LIMIT 50'
            );
        }
        $stmt->execute([':fid' => $familyId, ':uid' => $userId]);

        $sessions = array_map(static function (array $r): array {
            $caid = $r['context_family_asset_id'] !== null ? (int) $r['context_family_asset_id'] : null;
            $ctxAsset = ($caid !== null && $caid > 0 && $r['ctx_asset_name'] !== null) ? [
                'id'     => $caid,
                'name'   => (string) $r['ctx_asset_name'],
                'ticker' => $r['ctx_asset_ticker'] !== null ? (string) $r['ctx_asset_ticker'] : null,
                'status' => (string) ($r['ctx_asset_status'] ?? 'ACTIVE'),
            ] : null;

            return [
                'id'                      => (int) $r['id'],
                'title'                   => (string) $r['title'],
                'model_mode'              => (string) $r['model_mode'],
                'context_family_asset_id' => $ctxAsset !== null ? $caid : null,
                'context_asset'           => $ctxAsset,
                'total_cost_usd'          => DecimalMath::normalize((string) $r['total_cost_usd'], 6),
                'total_cost_sek'          => DecimalMath::normalize((string) $r['total_cost_sek'], 2),
                'last_message_at'         => $r['last_message_at'] !== null ? (string) $r['last_message_at'] : null,
                'created_at'              => (string) $r['created_at'],
            ];
        }, $stmt->fetchAll());

        $activeSession = null;
        if ($sessionId !== null && $sessionId > 0) {
            foreach ($sessions as $s) {
                if ($s['id'] === $sessionId) {
                    $activeSession = $s;
                    break;
                }
            }
            if ($activeSession === null) {
                throw new ChatException('CHAT_SESSION_NOT_FOUND', 'Chattkonversationen hittades inte eller tillhör inte dig.', 404);
            }
        } elseif ($sessions !== []) {
            $activeSession = $sessions[0];
        }

        $messages = [];
        if ($activeSession !== null) {
            $mStmt = $db->prepare(
                'SELECT id, role, content, charts_json, follow_up_json, model_used, model_mode,
                        tokens_in, tokens_out, cost_usd, cost_sek, created_at
                 FROM chat_messages
                 WHERE family_id = :fid AND chat_session_id = :sid
                 ORDER BY id ASC'
            );
            $mStmt->execute([':fid' => $familyId, ':sid' => $activeSession['id']]);
            foreach ($mStmt->fetchAll() as $m) {
                $charts = is_string($m['charts_json']) ? json_decode($m['charts_json'], true) : [];
                $followUps = is_string($m['follow_up_json']) ? json_decode($m['follow_up_json'], true) : [];
                $messages[] = [
                    'id'                    => (int) $m['id'],
                    'role'                  => (string) $m['role'],
                    'content'               => $this->decryptMessageSafe($familyId, (string) $m['content']),
                    'charts'                => is_array($charts) ? $charts : [],
                    'follow_up_suggestions' => is_array($followUps) ? $followUps : [],
                    'model_used'            => $m['model_used'] !== null ? (string) $m['model_used'] : null,
                    'model_mode'            => $m['model_mode'] !== null ? (string) $m['model_mode'] : 'standard',
                    'tokens_in'             => (int) $m['tokens_in'],
                    'tokens_out'            => (int) $m['tokens_out'],
                    'cost_usd'              => DecimalMath::normalize((string) $m['cost_usd'], 6),
                    'cost_sek'              => DecimalMath::normalize((string) $m['cost_sek'], 2),
                    'created_at'            => (string) $m['created_at'],
                ];
            }
        }

        return [
            'sessions'       => $sessions,
            'active_session' => $activeSession,
            'messages'       => $messages,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function createSession(TenantContext $ctx, string $modelMode = 'standard', ?int $contextAssetId = null): array
    {
        $familyId = $ctx->requireFamilyId();
        $safeMode = in_array(strtolower(trim($modelMode)), self::ALLOWED_MODEL_MODES, true)
            ? strtolower(trim($modelMode))
            : 'standard';

        $contextAssetObj = null;
        $validAssetId = null;
        if ($contextAssetId !== null && $contextAssetId > 0) {
            $contextAssetObj = $this->resolveOwnedContextAsset($familyId, $contextAssetId, $ctx->userId);
            if ($contextAssetObj === null) {
                throw new ChatException('CONTEXT_ASSET_NOT_FOUND', 'Valt värdepapper hittades inte i din familj eller kräver pensionsfullmakt.', 404);
            }
            $validAssetId = $contextAssetId;
        }

        $row = $this->createSessionRow($familyId, $ctx->userId, 'Ny chatt', $safeMode, $validAssetId);
        $row['context_asset'] = $contextAssetObj;
        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteSession(TenantContext $ctx, ?int $sessionId = null, bool $deleteAll = false): array
    {
        $familyId = $ctx->requireFamilyId();
        $userId = $ctx->userId;
        $db = $this->db();

        if ($deleteAll) {
            $delMsg = $db->prepare(
                'DELETE FROM chat_messages
                 WHERE family_id = :fid AND chat_session_id IN (
                     SELECT id FROM chat_sessions WHERE family_id = :fid2 AND user_id = :uid
                 )'
            );
            $delMsg->execute([':fid' => $familyId, ':fid2' => $familyId, ':uid' => $userId]);

            $delSess = $db->prepare('DELETE FROM chat_sessions WHERE family_id = :fid AND user_id = :uid');
            $delSess->execute([':fid' => $familyId, ':uid' => $userId]);

            return ['deleted_sessions' => $delSess->rowCount()];
        }

        if ($sessionId === null || $sessionId <= 0) {
            throw new InvalidArgumentException('session_id saknas.');
        }

        $owned = $this->findOwnedSession($familyId, $userId, $sessionId);
        if ($owned === null) {
            throw new ChatException('CHAT_SESSION_NOT_FOUND', 'Chattkonversationen hittades inte eller tillhör inte dig.', 404);
        }

        $db->prepare('DELETE FROM chat_messages WHERE family_id = :fid AND chat_session_id = :sid')
            ->execute([':fid' => $familyId, ':sid' => $sessionId]);
        $db->prepare('DELETE FROM chat_sessions WHERE id = :sid AND family_id = :fid AND user_id = :uid')
            ->execute([':sid' => $sessionId, ':fid' => $familyId, ':uid' => $userId]);

        return ['deleted_sessions' => 1, 'session_id' => $sessionId];
    }

    /**
     * Defensiv sanitisering av MindStudio `result.chat_result`.
     * Filtrerar tyst bort diagram som bryter mot kontraktet och rensar ogiltiga `[[CHART:i]]`-markörer.
     *
     * @param array<string, mixed> $raw
     * @return array{
     *   answer_markdown: string,
     *   follow_up_suggestions: list<string>,
     *   charts: list<array<string, mixed>>
     * }
     */
    public static function sanitizeChatResult(array $raw): array
    {
        $answer = trim((string) ($raw['answer_markdown'] ?? $raw['answer'] ?? ''));
        if ($answer === '') {
            $answer = 'Kunde inte tolka svaret från AI. Försök omformulera din fråga.';
        }

        $followUps = [];
        if (isset($raw['follow_up_suggestions']) && is_array($raw['follow_up_suggestions'])) {
            foreach ($raw['follow_up_suggestions'] as $s) {
                if (!is_scalar($s)) {
                    continue;
                }
                $clean = trim(strip_tags((string) $s));
                if ($clean !== '') {
                    $followUps[] = mb_substr($clean, 0, 140, 'UTF-8');
                }
                if (count($followUps) >= self::MAX_FOLLOW_UPS) {
                    break;
                }
            }
        }

        $charts = [];
        if (isset($raw['charts']) && is_array($raw['charts'])) {
            foreach ($raw['charts'] as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $valid = self::sanitizeSingleChart($c);
                if ($valid !== null) {
                    $charts[] = $valid;
                }
                if (count($charts) >= self::MAX_CHARTS) {
                    break;
                }
            }
        }

        // Bevara giltiga [[CHART:i]]-markörer och rensa ogiltiga index
        $chartCount = count($charts);
        $answer = preg_replace_callback(
            '/\[\[CHART:(\d+)\]\]/',
            static function (array $m) use ($chartCount): string {
                $idx = (int) $m[1];
                return ($idx >= 0 && $idx < $chartCount) ? $m[0] : '';
            },
            $answer
        ) ?? $answer;
        $answer = trim(preg_replace("/\n{3,}/", "\n\n", $answer) ?? $answer);

        return [
            'answer_markdown'       => $answer,
            'follow_up_suggestions' => $followUps,
            'charts'                => $charts,
        ];
    }

    /**
     * @param array<string, mixed> $chart
     * @return array<string, mixed>|null
     */
    private static function sanitizeSingleChart(array $chart): ?array
    {
        $type = strtolower(trim((string) ($chart['type'] ?? '')));
        if (!in_array($type, self::ALLOWED_CHART_TYPES, true)) {
            return null;
        }

        $unit = trim((string) ($chart['unit'] ?? 'SEK'));
        if (!in_array($unit, self::ALLOWED_CHART_UNITS, true)) {
            return null;
        }

        $title = mb_substr(trim(strip_tags((string) ($chart['title'] ?? ''))), 0, 120, 'UTF-8');
        if ($title === '') {
            $title = 'Diagram';
        }

        if (!isset($chart['categories']) || !is_array($chart['categories'])) {
            return null;
        }
        $categories = [];
        foreach ($chart['categories'] as $cat) {
            if (!is_scalar($cat)) {
                return null;
            }
            $categories[] = mb_substr(trim(strip_tags((string) $cat)), 0, 60, 'UTF-8');
        }
        $catCount = count($categories);
        if ($catCount === 0) {
            return null;
        }

        if (!isset($chart['series']) || !is_array($chart['series'])) {
            return null;
        }
        $seriesOut = [];
        foreach ($chart['series'] as $s) {
            if (!is_array($s) || !isset($s['data']) || !is_array($s['data'])) {
                return null;
            }
            if (count($s['data']) !== $catCount) {
                return null;
            }
            $cleanData = [];
            foreach ($s['data'] as $val) {
                if (!is_int($val) && !is_float($val) && !(is_string($val) && is_numeric($val))) {
                    return null;
                }
                $f = (float) $val;
                if (!is_finite($f)) {
                    return null;
                }
                if ($type === 'donut' && $f < 0) {
                    return null;
                }
                $cleanData[] = $f;
            }
            $seriesOut[] = [
                'name' => mb_substr(trim(strip_tags((string) ($s['name'] ?? 'Värde'))), 0, 60, 'UTF-8'),
                'data' => $cleanData,
            ];
        }

        if ($seriesOut === []) {
            return null;
        }
        if ($type === 'donut' && count($seriesOut) !== 1) {
            return null;
        }

        $stacked = !empty($chart['stacked']) && $type !== 'donut';
        $rawSort = strtolower(trim((string) ($chart['sort'] ?? 'none')));
        $sort = in_array($rawSort, self::ALLOWED_CHART_SORTS, true) ? $rawSort : 'none';

        return [
            'type'       => $type,
            'title'      => $title,
            'unit'       => $unit,
            'stacked'    => $stacked,
            'sort'       => $sort,
            'categories' => $categories,
            'series'     => $seriesOut,
        ];
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    private function loadRecentHistoryForAi(int $familyId, int $sessionId, int $limit): array
    {
        $limit = max(1, min(20, $limit));
        $stmt = $this->db()->prepare(
            "SELECT role, content
             FROM chat_messages
             WHERE family_id = :fid AND chat_session_id = :sid
             ORDER BY id DESC
             LIMIT {$limit}"
        );
        $stmt->execute([':fid' => $familyId, ':sid' => $sessionId]);
        $rows = array_reverse($stmt->fetchAll());

        $out = [];
        foreach ($rows as $r) {
            $plain = $this->decryptMessageSafe($familyId, (string) $r['content']);
            $out[] = [
                'role'    => (string) $r['role'],
                'content' => PiiScrubber::scrubString($plain),
            ];
        }
        return $out;
    }

    private function decryptMessageSafe(int $familyId, string $stored): string
    {
        try {
            return $this->crypto->decryptString($familyId, $stored, 'chat_message');
        } catch (Throwable) {
            return '[Kunde inte dekryptera meddelandet]';
        }
    }

    /**
     * @return ?array{id: int, name: string, ticker: ?string, status: string}
     */
    private function resolveOwnedContextAsset(int $familyId, int $assetId, ?int $userId = null): ?array
    {
        $db = $this->db();
        if (!CorporateActionEngine::hasTable($db, 'family_assets')) {
            return null;
        }
        $stmt = $db->prepare(
            'SELECT id, name, ticker, status
             FROM family_assets
             WHERE id = :aid AND family_id = :fid
             LIMIT 1'
        );
        $stmt->execute([':aid' => $assetId, ':fid' => $familyId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        if (!(new AccountVisibilityService($db))->canViewAsset($familyId, $userId, (int) $row['id'])) {
            return null;
        }
        return [
            'id'     => (int) $row['id'],
            'name'   => (string) $row['name'],
            'ticker' => $row['ticker'] !== null ? (string) $row['ticker'] : null,
            'status' => (string) ($row['status'] ?? 'ACTIVE'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findOwnedSession(int $familyId, int $userId, int $sessionId): ?array
    {
        $db = $this->db();
        $hasCtxCol = CorporateActionEngine::hasColumn($db, 'chat_sessions', 'context_family_asset_id');
        $ctxSelect = $hasCtxCol ? 'context_family_asset_id' : 'NULL AS context_family_asset_id';
        $stmt = $db->prepare(
            "SELECT id, title, model_mode, {$ctxSelect}, total_cost_usd, total_cost_sek, last_message_at, created_at
             FROM chat_sessions
             WHERE id = :sid AND family_id = :fid AND user_id = :uid
             LIMIT 1"
        );
        $stmt->execute([':sid' => $sessionId, ':fid' => $familyId, ':uid' => $userId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function createSessionRow(
        int $familyId,
        int $userId,
        string $title,
        string $modelMode,
        ?int $contextAssetId = null
    ): array {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $hasCtxCol = CorporateActionEngine::hasColumn($db, 'chat_sessions', 'context_family_asset_id');

        if ($hasCtxCol) {
            $db->prepare(
                'INSERT INTO chat_sessions (
                    family_id, user_id, context_family_asset_id, title, model_mode,
                    total_cost_usd, total_cost_sek, last_message_at, created_at, updated_at
                 ) VALUES (
                    :fid, :uid, :caid, :title, :mmode,
                    0.000000, 0.00, :lmsg, :cat, :uat
                 )'
            )->execute([
                ':fid'   => $familyId,
                ':uid'   => $userId,
                ':caid'  => $contextAssetId,
                ':title' => $title,
                ':mmode' => $modelMode,
                ':lmsg'  => $now,
                ':cat'   => $now,
                ':uat'   => $now,
            ]);
        } else {
            $db->prepare(
                'INSERT INTO chat_sessions (
                    family_id, user_id, title, model_mode, total_cost_usd, total_cost_sek, last_message_at, created_at, updated_at
                 ) VALUES (
                    :fid, :uid, :title, :mmode, 0.000000, 0.00, :lmsg, :cat, :uat
                 )'
            )->execute([
                ':fid'   => $familyId,
                ':uid'   => $userId,
                ':title' => $title,
                ':mmode' => $modelMode,
                ':lmsg'  => $now,
                ':cat'   => $now,
                ':uat'   => $now,
            ]);
        }

        return [
            'id'                      => (int) $db->lastInsertId(),
            'title'                   => $title,
            'model_mode'              => $modelMode,
            'context_family_asset_id' => $contextAssetId,
            'total_cost_usd'          => '0.000000',
            'total_cost_sek'          => '0.00',
            'last_message_at'         => $now,
            'created_at'              => $now,
        ];
    }

    private static function deriveSessionTitle(string $firstMessage): string
    {
        $clean = PiiScrubber::scrubString(trim(preg_replace('/\s+/u', ' ', $firstMessage) ?? $firstMessage));
        if (mb_strlen($clean, 'UTF-8') > 60) {
            return mb_substr($clean, 0, 57, 'UTF-8') . '…';
        }
        return $clean !== '' ? $clean : 'Ny chatt';
    }
}
