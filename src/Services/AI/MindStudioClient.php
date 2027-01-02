<?php

declare(strict_types=1);

namespace MinEkonomi\Services\AI;

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\PiiScrubber;
use MinEkonomi\Core\TenantContext;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Ren PHP cURL-klient mot MindStudio API v2 (0 vendor/-beroenden).
 *
 * - Kör alltid PiiScrubber på samtliga transaktioner och exempel innan externt anrop.
 * - Loggar alltid tokens och kostnad (USD + SEK) i ai_usage_logs via AiUsageLogger.
 */
final class MindStudioClient
{
    public const DEFAULT_MODEL_FALLBACK = 'mindstudio';

    private ?PDO $injectedPdo;
    private AiUsageLogger $usageLogger;

    /** @var callable|null Valfritt test-transport för deterministisk verifiering utan nätverk */
    private $transport;

    public function __construct(?PDO $pdo = null, ?callable $transport = null)
    {
        $this->injectedPdo = $pdo;
        $this->usageLogger = new AiUsageLogger($pdo);
        $this->transport = $transport;
    }

    private function db(): PDO
    {
        return Database::resolveLive($this->injectedPdo);
    }

    /**
     * Löser App-ID per funktion med automatisk fallback-kedja:
     *  - report:     report_app_id -> app_id
     *  - news:       news_app_id -> app_id
     *  - entity:     entity_app_id -> news_app_id -> app_id
     *  - newsletter: newsletter_app_id -> news_app_id -> app_id
     *  - default:    app_id
     */
    public static function resolveAppId(string $purpose = 'default'): string
    {
        if (!Config::isLoaded()) {
            return '';
        }

        $chain = match (strtolower(trim($purpose))) {
            'report'     => ['mindstudio.report_app_id', 'mindstudio.app_id'],
            'news'       => ['mindstudio.news_app_id', 'mindstudio.app_id'],
            'entity'     => ['mindstudio.entity_app_id', 'mindstudio.news_app_id', 'mindstudio.app_id'],
            'newsletter' => ['mindstudio.newsletter_app_id', 'mindstudio.news_app_id', 'mindstudio.app_id'],
            default      => ['mindstudio.app_id'],
        };

        foreach ($chain as $key) {
            $val = trim((string) Config::get($key, ''));
            if ($val !== '' && !str_contains($val, 'BYT_UT_MOT')) {
                return $val;
            }
        }

        return '';
    }

    /**
     * Löser workflow-namn från mindstudio.workflows.<key> (Single Source of Truth)
     * med tyst bakåtkompatibel fallback till äldre platta toppnycklar i befintliga .env.php.
     */
    public static function resolveWorkflowName(string $key, string $default): string
    {
        if (!Config::isLoaded()) {
            return $default;
        }

        // 1. Kanonisk plats: mindstudio.workflows.<key>
        $nested = trim((string) Config::get('mindstudio.workflows.' . $key, ''));
        if ($nested !== '') {
            return $nested;
        }

        // 2. Bakåtkompatibel fallback till äldre platta toppnycklar
        $legacyAliases = [
            'analyze_import_format'     => 'analyze_import_workflow',
            'extract_document_rows'     => 'extract_document_workflow',
            'analyze_document_template' => 'analyze_document_template_workflow',
            'finance_chat'              => 'chat_workflow',
            'quarterly_report'          => 'report_workflow',
            'report_rewrite'            => 'report_rewrite_workflow',
            'entity_discovery'          => 'entity_workflow',
            'daily_news_sweep'          => 'news_workflow',
            'weekly_newsletter'         => 'newsletter_workflow',
            'single_asset_analysis'     => 'single_asset_workflow',
            'optimize_pension_plan'     => 'optimize_pension_workflow',
        ];
        if (isset($legacyAliases[$key])) {
            $legacy = trim((string) Config::get('mindstudio.' . $legacyAliases[$key], ''));
            if ($legacy !== '') {
                return $legacy;
            }
        }

        // 3. Fallback till mindstudio.<key> eller default
        $direct = trim((string) Config::get('mindstudio.' . $key, ''));
        return $direct !== '' ? $direct : $default;
    }

    public static function resolveTimeoutSeconds(bool $longRunning = false): int
    {
        if (!Config::isLoaded()) {
            return $longRunning ? 180 : 60;
        }
        if ($longRunning) {
            return max(30, (int) Config::get('mindstudio.long_timeout_seconds', 180));
        }
        return max(5, (int) Config::get('mindstudio.timeout_seconds', 60));
    }

    /**
     * Extraherar tokens och slutgiltig modell ur MindStudio API v2-svar.
     * Summerar `tokensSent`/`tokensReceived` över samtliga steg i `thread.posts[*].chatMessage._debugInfo`
     * och fångar SISTA `resolvedModelId` (svarsmodellen istället för ev. routermodell).
     *
     * @param array<string, mixed> $decoded
     * @return array{tokens_in: int, tokens_out: int, model_name: string}
     */
    public static function extractUsageMetadata(array $decoded, string $fallbackModel = self::DEFAULT_MODEL_FALLBACK): array
    {
        $tokensIn = 0;
        $tokensOut = 0;
        $modelName = '';

        // 1. Direkt usage-objekt på toppnivå
        if (isset($decoded['usage']) && is_array($decoded['usage'])) {
            $u = $decoded['usage'];
            $tokensIn += max(0, (int) ($u['tokensIn'] ?? $u['tokens_in'] ?? $u['prompt_tokens'] ?? $u['promptTokens'] ?? $u['input_tokens'] ?? $u['inputTokens'] ?? $u['tokensSent'] ?? 0));
            $tokensOut += max(0, (int) ($u['tokensOut'] ?? $u['tokens_out'] ?? $u['completion_tokens'] ?? $u['completionTokens'] ?? $u['output_tokens'] ?? $u['outputTokens'] ?? $u['tokensReceived'] ?? 0));
            if (is_string($u['model'] ?? null) && trim($u['model']) !== '') {
                $modelName = trim($u['model']);
            }
        }

        // 2. Top-level modellmetadata
        if ($modelName === '') {
            foreach (['resolvedModelId', 'model', 'modelName', 'model_name'] as $mk) {
                if (isset($decoded[$mk]) && is_string($decoded[$mk]) && trim($decoded[$mk]) !== '') {
                    $modelName = trim($decoded[$mk]);
                    break;
                }
            }
        }

        // 3. Flerstegs thread.posts[*].chatMessage._debugInfo (MindStudio v2)
        $thread = is_array($decoded['thread'] ?? null) ? $decoded['thread'] : null;
        if ($thread !== null) {
            if ($modelName === '' && is_string($thread['model'] ?? null) && trim($thread['model']) !== '') {
                $modelName = trim($thread['model']);
            }
            if ($tokensIn === 0 && $tokensOut === 0 && isset($thread['usage']) && is_array($thread['usage'])) {
                $tu = $thread['usage'];
                $tokensIn += max(0, (int) ($tu['tokensIn'] ?? $tu['tokens_in'] ?? $tu['prompt_tokens'] ?? $tu['promptTokens'] ?? $tu['input_tokens'] ?? $tu['inputTokens'] ?? $tu['tokensSent'] ?? 0));
                $tokensOut += max(0, (int) ($tu['tokensOut'] ?? $tu['tokens_out'] ?? $tu['completion_tokens'] ?? $tu['completionTokens'] ?? $tu['output_tokens'] ?? $tu['outputTokens'] ?? $tu['tokensReceived'] ?? 0));
            }
            $posts = is_array($thread['posts'] ?? null) ? $thread['posts'] : [];
            if ($posts !== []) {
                $sumPostTokens = ($tokensIn === 0 && $tokensOut === 0);
                $lastPostModel = '';
                foreach ($posts as $post) {
                    if (!is_array($post)) {
                        continue;
                    }
                    $chatMsg = is_array($post['chatMessage'] ?? null) ? $post['chatMessage'] : null;
                    $debugInfo = ($chatMsg !== null && is_array($chatMsg['_debugInfo'] ?? null))
                        ? $chatMsg['_debugInfo']
                        : (is_array($post['_debugInfo'] ?? null) ? $post['_debugInfo'] : null);

                    if ($debugInfo !== null) {
                        if ($sumPostTokens) {
                            $tokensIn += max(0, (int) ($debugInfo['tokensSent'] ?? $debugInfo['prompt_tokens'] ?? $debugInfo['promptTokens'] ?? $debugInfo['input_tokens'] ?? 0));
                            $tokensOut += max(0, (int) ($debugInfo['tokensReceived'] ?? $debugInfo['completion_tokens'] ?? $debugInfo['completionTokens'] ?? $debugInfo['output_tokens'] ?? 0));
                        }
                        foreach (['resolvedModelId', 'modelId', 'model', 'modelName'] as $dk) {
                            if (isset($debugInfo[$dk]) && is_string($debugInfo[$dk]) && trim($debugInfo[$dk]) !== '') {
                                $lastPostModel = trim($debugInfo[$dk]);
                                break;
                            }
                        }
                        continue;
                    }

                    $pu = is_array($post['usage'] ?? null)
                        ? $post['usage']
                        : (is_array($post['tokenUsage'] ?? null) ? $post['tokenUsage'] : null);
                    if ($sumPostTokens && $pu !== null) {
                        $tokensIn += max(0, (int) ($pu['tokensSent'] ?? $pu['prompt_tokens'] ?? $pu['promptTokens'] ?? $pu['input_tokens'] ?? 0));
                        $tokensOut += max(0, (int) ($pu['tokensReceived'] ?? $pu['completion_tokens'] ?? $pu['completionTokens'] ?? $pu['output_tokens'] ?? 0));
                    }
                    if (is_string($post['model'] ?? null) && trim($post['model']) !== '') {
                        $lastPostModel = trim($post['model']);
                    }
                }
                if ($lastPostModel !== '') {
                    $modelName = $lastPostModel;
                }
            }
        }

        if ($modelName === '') {
            $modelName = $fallbackModel !== '' ? $fallbackModel : self::DEFAULT_MODEL_FALLBACK;
        }
        if (mb_strlen($modelName, 'UTF-8') > 80) {
            $modelName = mb_substr($modelName, 0, 80, 'UTF-8');
        }

        return [
            'tokens_in'  => $tokensIn,
            'tokens_out' => $tokensOut,
            'model_name' => $modelName,
        ];
    }

    /**
     * Generell runner för Fas 2.1-workflows (rapporter, entitetsupptäckt, nyheter, veckobrev, on-demand).
     * Stöder per-funktion App-ID-fallback, long_timeout_seconds och Database::reset()/reconnect().
     *
     * @param array<string, mixed> $variables
     * @return array{
     *   result: mixed,
     *   model_name: string,
     *   tokens_in: int,
     *   tokens_out: int,
     *   cost_usd: string,
     *   usage: array<string, mixed>
     * }
     */
    public function runWorkflow(
        int $familyId,
        ?int $userId,
        string $purpose,
        string $workflow,
        string $usageWorkflowType,
        array $variables,
        bool $longRunning = true,
        bool $scrubPii = true,
        int $minTimeoutSeconds = 0
    ): array {
        $appId = self::resolveAppId($purpose);
        $varsToSend = $scrubPii ? PiiScrubber::scrubArray($variables) : $variables;
        $payload = [
            'appId'              => $appId,
            'workflow'           => $workflow,
            'includeBillingCost' => true,
            'variables'          => $varsToSend,
        ];

        $timeout = max(self::resolveTimeoutSeconds($longRunning), $minTimeoutSeconds);
        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload, $timeout, $longRunning, $scrubPii);
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

            if (($response['success'] ?? null) !== true) {
                $errMsg = 'MindStudio returnerade success=false';
                if (isset($response['error']['message']) && is_string($response['error']['message'])) {
                    $errMsg = $response['error']['message'];
                } elseif (isset($response['error']) && is_string($response['error']) && $response['error'] !== '') {
                    $errMsg = $response['error'];
                } elseif (isset($response['message']) && is_string($response['message']) && $response['message'] !== '') {
                    $errMsg = $response['message'];
                }
                throw new RuntimeException('MindStudio API-fel: ' . $errMsg);
            }

            $meta = self::extractUsageMetadata($response, 'mindstudio:' . $workflow);
            $rawCost = $response['billingCost']
                ?? $response['cost']
                ?? ($response['thread']['billingCost'] ?? null)
                ?? ($response['usage']['costUsd'] ?? null)
                ?? ($response['usage']['cost_usd'] ?? '0.000000');
            $costUsd = AiUsageLogger::parseBillingCostUsd($rawCost);

            $logged = $this->usageLogger->log(
                $familyId,
                $userId,
                $usageWorkflowType,
                $meta['model_name'],
                $meta['tokens_in'],
                $meta['tokens_out'],
                $costUsd,
                $latencyMs,
                'SUCCESS',
                null
            );

            return [
                'result'     => $response['result'] ?? ($response['output'] ?? null),
                'model_name' => $meta['model_name'],
                'tokens_in'  => $meta['tokens_in'],
                'tokens_out' => $meta['tokens_out'],
                'cost_usd'   => $costUsd,
                'usage'      => $logged,
            ];
        } catch (Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->usageLogger->log(
                $familyId,
                $userId,
                $usageWorkflowType,
                null,
                0,
                0,
                '0.000000',
                $latencyMs,
                'ERROR',
                mb_substr($e->getMessage(), 0, 64)
            );
            throw $e;
        }
    }

    /**
     * AI-pensionsoptimerare (v2.24.0): tar PII-tvättad pensionskontext och optimeringsregler,
     * returnerar strukturerat planförslag som sedan verifieras deterministiskt i PHP (bcmath).
     *
     * @param array<string, mixed> $variables
     * @return array{
     *   result: mixed,
     *   model_name: string,
     *   tokens_in: int,
     *   tokens_out: int,
     *   cost_usd: string,
     *   usage: array<string, mixed>
     * }
     */
    public function optimizePensionPlan(int $familyId, int $userId, array $variables): array
    {
        $workflow = self::resolveWorkflowName('optimize_pension_plan', 'optimize_pension_plan');
        if ($this->transport === null) {
            $apiKey = Config::isLoaded() ? trim((string) Config::get('mindstudio.api_key', '')) : '';
            $appId = self::resolveAppId('default');
            if ($apiKey === '' || str_contains($apiKey, 'BYT_UT_MOT') || $appId === '') {
                throw new RuntimeException(
                    'MindStudio-workflowet optimize_pension_plan är ännu inte konfigurerat i config/.env.php.',
                    503
                );
            }
        }

        return $this->runWorkflow(
            $familyId,
            $userId,
            'default',
            $workflow,
            'PENSION_OPTIMIZE',
            $variables,
            true,
            true,
            180
        );
    }

    public static function lastRunLogPath(): string
    {
        $logsDir = Config::isLoaded()
            ? (string) Config::get('storage.logs_path', dirname(__DIR__, 3) . '/storage/logs')
            : dirname(__DIR__, 3) . '/storage/logs';
        return rtrim($logsDir, '/\\') . DIRECTORY_SEPARATOR . 'mindstudio_last_run.json';
    }

    /**
     * Skriver senaste körning till storage/logs/mindstudio_last_run.json
     * Strikt tvättad via PiiScrubber + redaktering av API-nyckel.
     *
     * @param array<string, mixed> $variables
     */
    public function writeSanitizedDebugLog(
        string $appId,
        string $workflow,
        array $variables,
        int $httpStatus,
        int $durationMs,
        int $curlErrno,
        string $curlError,
        ?string $rawResponseBody,
        string $apiKey = '',
        bool $scrubPii = true
    ): void {
        try {
            $logPath = self::lastRunLogPath();
            $logDir = dirname($logPath);
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0750, true);
            }
            if (!is_dir($logDir)) {
                return;
            }

            $varsInput = $scrubPii ? PiiScrubber::scrubArray($variables) : $variables;
            if (isset($varsInput['file_base64']) && is_string($varsInput['file_base64']) && $varsInput['file_base64'] !== '') {
                $varsInput['file_base64'] = sprintf('[BASE64_OMITTED:%d bytes]', strlen($varsInput['file_base64']));
            }
            $scrubbedVars = $this->redactRecursive($varsInput, $apiKey, $scrubPii);
            $scrubbedBody = null;
            if ($rawResponseBody !== null) {
                $bodyInput = $scrubPii ? PiiScrubber::scrubString($rawResponseBody) : $rawResponseBody;
                $scrubbedBody = $this->redactSecret($bodyInput, $apiKey);
            }

            $entry = [
                'timestamp'         => gmdate('Y-m-d\TH:i:s\Z'),
                'endpoint'          => '/apps/run',
                'appId'             => $this->redactSecret($appId, $apiKey),
                'workflow'          => $workflow,
                'pii_scrubbed'      => $scrubPii,
                'request_variables' => $scrubbedVars,
                'http_status'       => $httpStatus,
                'duration_ms'       => max(0, $durationMs),
                'curl_errno'        => $curlErrno,
                'curl_error'        => $this->redactSecret(PiiScrubber::scrubString($curlError), $apiKey),
                'raw_response_body' => $scrubbedBody,
            ];

            $encoded = json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($encoded !== false) {
                @file_put_contents($logPath, $encoded . "\n", LOCK_EX);
            }
        } catch (Throwable) {
            // Debug-loggning får aldrig bryta ordinarie exekvering
        }
    }

    /**
     * @param mixed $value
     */
    private function redactRecursive(mixed $value, string $secret, bool $scrubPii = true): mixed
    {
        if (is_string($value)) {
            $cleaned = $scrubPii ? PiiScrubber::scrubString($value) : $value;
            return $this->redactSecret($cleaned, $secret);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->redactRecursive($v, $secret);
            }
            return $out;
        }
        return $value;
    }

    private function redactSecret(string $text, string $secret): string
    {
        if ($secret === '' || $text === '') {
            return $text;
        }
        return str_replace($secret, '[REDACTED]', $text);
    }

    /**
     * Anropar MindStudio-flödet `categorize_batch` för en batch om max `categorize_batch_size` (30) transaktioner.
     *
     * @param list<array<string, mixed>> $transactions
     * @param list<array<string, mixed>> $categories
     * @param list<array<string, mixed>> $examples
     * @return array{
     *   suggestions: list<array{
     *     tx_id: int,
     *     bank_transaction_id: int,
     *     category_id: int,
     *     confidence_pct: int,
     *     reason: string
     *   }>,
     *   model_name: string,
     *   usage: array<string, mixed>
     * }
     */
    public function categorizeBatch(
        TenantContext $ctx,
        array $transactions,
        array $categories,
        array $examples = []
    ): array {
        $familyId = $ctx->requireFamilyId();

        if ($transactions === []) {
            return [
                'suggestions' => [],
                'model_name'  => 'none',
                'usage'       => [
                    'workflow_type' => 'CATEGORIZE_BATCH',
                    'tokens_in'     => 0,
                    'tokens_out'    => 0,
                    'cost_usd'      => '0.000000',
                    'cost_sek'      => '0.00',
                ],
            ];
        }

        $batchSize = Config::isLoaded()
            ? max(1, min(50, (int) Config::get('mindstudio.categorize_batch_size', 30)))
            : 30;
        $batch = array_slice($transactions, 0, $batchSize);

        // Tvätta all data strikt från kontonummer/kortnummer/personnummer/IBAN innan payload byggs
        $scrubbedTx = [];
        $sentTxIds = [];
        foreach ($batch as $tx) {
            $txId = (int) ($tx['tx_id'] ?? $tx['id'] ?? 0);
            if ($txId > 0) {
                $sentTxIds[$txId] = true;
            }
            $scrubbedTx[] = [
                'tx_id'              => $txId,
                'booking_date'       => (string) ($tx['booking_date'] ?? ''),
                'amount_sek'         => (string) ($tx['amount_sek'] ?? '0.00'),
                'description_clean'  => PiiScrubber::scrubString((string) ($tx['description_clean'] ?? $tx['description'] ?? '')),
                'account_name'       => PiiScrubber::scrubString((string) ($tx['account_name'] ?? $tx['account_display_name'] ?? '')),
                'always_review_hint' => (bool) ($tx['always_review_hint'] ?? false),
            ];
        }

        $scrubbedCategories = array_map(static function (array $cat): array {
            return [
                'id'         => (int) $cat['id'],
                'group_name' => PiiScrubber::scrubString((string) ($cat['group_name'] ?? '')),
                'name'       => PiiScrubber::scrubString((string) ($cat['name'] ?? '')),
                'flow_type'  => (string) ($cat['flow_type'] ?? 'EXPENSE'),
            ];
        }, $categories);

        $scrubbedExamples = PiiScrubber::scrubArray($examples);

        $categoriesJson = json_encode($scrubbedCategories, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $examplesJson = json_encode($scrubbedExamples, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $transactionsJson = json_encode($scrubbedTx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($categoriesJson === false || $examplesJson === false || $transactionsJson === false) {
            throw new RuntimeException('Kunde inte JSON-koda indata till MindStudio categorize_batch.');
        }

        $workflow = self::resolveWorkflowName('categorize_batch', 'categorize_batch');
        $appId = Config::isLoaded() ? (string) Config::get('mindstudio.app_id', '') : '';

        $payload = [
            'appId'              => $appId,
            'workflow'           => $workflow,
            'includeBillingCost' => true,
            'variables'          => [
                'categories_json'   => $categoriesJson,
                'examples_json'     => $examplesJson,
                'transactions_json' => $transactionsJson,
            ],
        ];

        $timeout = self::resolveTimeoutSeconds(true);
        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload, $timeout, true, true);
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

            if (($response['success'] ?? null) !== true) {
                $errMsg = 'MindStudio returnerade success=false';
                if (isset($response['error']['message']) && is_string($response['error']['message'])) {
                    $errMsg = $response['error']['message'];
                } elseif (isset($response['error']) && is_string($response['error']) && $response['error'] !== '') {
                    $errMsg = $response['error'];
                } elseif (isset($response['message']) && is_string($response['message']) && $response['message'] !== '') {
                    $errMsg = $response['message'];
                }
                throw new RuntimeException('MindStudio API-fel: ' . $errMsg);
            }

            $meta = self::extractUsageMetadata($response, 'mindstudio:' . $workflow);
            $modelName = $meta['model_name'];
            $tokensIn = $meta['tokens_in'];
            $tokensOut = $meta['tokens_out'];
            $rawCost = $response['billingCost']
                ?? $response['usage']['costUsd']
                ?? $response['usage']['cost_usd']
                ?? '0.000000';
            $costUsd = AiUsageLogger::parseBillingCostUsd($rawCost);

            $rawResults = $this->extractSuggestionsFromResponse($response);
            $validCategoryIds = $this->loadValidCategoryIds($familyId, $scrubbedCategories);

            $logged = $this->usageLogger->log(
                $familyId,
                $ctx->userId,
                'categorize_batch',
                $modelName,
                $tokensIn,
                $tokensOut,
                $costUsd,
                $latencyMs,
                'SUCCESS',
                null
            );

            $suggestions = [];
            $seenTxIds = [];
            foreach ($rawResults as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $txId = (int) ($item['tx_id'] ?? $item['bank_transaction_id'] ?? $item['id'] ?? 0);
                $catId = (int) ($item['category_id'] ?? 0);
                if (
                    $txId <= 0
                    || $catId <= 0
                    || !isset($sentTxIds[$txId])
                    || !isset($validCategoryIds[$catId])
                    || isset($seenTxIds[$txId])
                ) {
                    continue;
                }

                $seenTxIds[$txId] = true;
                $conf = max(0, min(100, (int) round((float) ($item['confidence_pct'] ?? $item['confidence'] ?? 0))));
                $reason = mb_substr(PiiScrubber::scrubString(trim((string) ($item['reason'] ?? ''))), 0, 255);

                $suggestions[] = [
                    'tx_id'               => $txId,
                    'bank_transaction_id' => $txId,
                    'category_id'         => $catId,
                    'confidence_pct'      => $conf,
                    'reason'              => $reason,
                ];
            }

            return [
                'suggestions' => $suggestions,
                'model_name'  => $modelName,
                'usage'       => $logged,
            ];
        } catch (Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->usageLogger->log(
                $familyId,
                $ctx->userId,
                'categorize_batch',
                null,
                0,
                0,
                '0.000000',
                $latencyMs,
                'ERROR',
                mb_substr($e->getMessage(), 0, 64)
            );
            throw $e;
        }
    }

    /**
     * Anropar MindStudio-flödet `analyze_import_format` för att analysera ett okänt eller ändrat
     * importformat baserat på PII-tvättade strukturrader (max 15 rader).
     *
     * @param array<string, mixed> $fileMetadata
     * @param array<string, mixed> $schemaContext
     * @param list<array<string, mixed>> $scrubbedSampleRows
     * @return array{
     *   import_format_result: array<string, mixed>,
     *   model_name: string,
     *   usage: array<string, mixed>
     * }
     */
    public function analyzeImportFormat(
        TenantContext $ctx,
        array $fileMetadata,
        array $schemaContext,
        array $scrubbedSampleRows
    ): array {
        $familyId = $ctx->requireFamilyId();

        $metaJson = json_encode($fileMetadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $schemaJson = json_encode($schemaContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sampleJson = json_encode(array_slice($scrubbedSampleRows, 0, 15), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($metaJson === false || $schemaJson === false || $sampleJson === false) {
            throw new RuntimeException('Kunde inte JSON-koda indata till MindStudio analyze_import_format.');
        }

        $workflow = self::resolveWorkflowName('analyze_import_format', 'analyze_import_format');
        $appId = Config::isLoaded() ? (string) Config::get('mindstudio.app_id', '') : '';

        $payload = [
            'appId'              => $appId,
            'workflow'           => $workflow,
            'includeBillingCost' => true,
            'variables'          => [
                'file_metadata_json'  => $metaJson,
                'schema_context_json' => $schemaJson,
                'sample_rows_json'    => $sampleJson,
            ],
        ];

        $timeout = self::resolveTimeoutSeconds(true);
        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload, $timeout, true, true);
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

            if (($response['success'] ?? null) !== true) {
                $errMsg = 'MindStudio returnerade success=false';
                if (isset($response['error']['message']) && is_string($response['error']['message'])) {
                    $errMsg = $response['error']['message'];
                } elseif (isset($response['error']) && is_string($response['error']) && $response['error'] !== '') {
                    $errMsg = $response['error'];
                } elseif (isset($response['message']) && is_string($response['message']) && $response['message'] !== '') {
                    $errMsg = $response['message'];
                }
                throw new RuntimeException('MindStudio API-fel: ' . $errMsg);
            }

            $meta = self::extractUsageMetadata($response, 'mindstudio:' . $workflow);
            $modelName = $meta['model_name'];
            $tokensIn = $meta['tokens_in'];
            $tokensOut = $meta['tokens_out'];
            $rawCost = $response['billingCost']
                ?? $response['usage']['costUsd']
                ?? $response['usage']['cost_usd']
                ?? '0.000000';
            $costUsd = AiUsageLogger::parseBillingCostUsd($rawCost);

            $formatResult = $this->extractJsonObjectFromResult($response, 'import_format_result');

            $logged = $this->usageLogger->log(
                $familyId,
                $ctx->userId,
                'ANALYZE_IMPORT_FORMAT',
                $modelName,
                $tokensIn,
                $tokensOut,
                $costUsd,
                $latencyMs,
                'SUCCESS',
                null
            );

            return [
                'import_format_result' => $formatResult,
                'model_name'           => $modelName,
                'usage'                => $logged,
            ];
        } catch (Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->usageLogger->log(
                $familyId,
                $ctx->userId,
                'ANALYZE_IMPORT_FORMAT',
                null,
                0,
                0,
                '0.000000',
                $latencyMs,
                'ERROR',
                mb_substr($e->getMessage(), 0, 64)
            );
            throw $e;
        }
    }

    /**
     * Anropar MindStudio-flödet `extract_document_rows` (Spår 2 — känd mall) för att extrahera
     * normaliserade rader ur PDF-dokument eller skärmdumpar (PNG, JPG, WebP) med `blueprint_json`.
     *
     * @param array<string, mixed> $schemaContext
     * @param array<string, mixed>|null $blueprint
     * @return array{
     *   extracted_document_result: array<string, mixed>,
     *   model_name: string,
     *   usage: array<string, mixed>
     * }
     */
    public function extractDocumentRows(
        TenantContext $ctx,
        string $fileBase64,
        string $mimeType,
        string $filenameClean,
        array $schemaContext,
        ?array $blueprint = null
    ): array {
        $familyId = $ctx->requireFamilyId();

        $schemaJson = json_encode($schemaContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($schemaJson === false) {
            throw new RuntimeException('Kunde inte JSON-koda schemakontext till MindStudio extract_document_rows.');
        }

        $blueprintJson = '';
        if ($blueprint !== null) {
            $scrubbedBp = PiiScrubber::scrubArray($blueprint);
            $encodedBp = json_encode($scrubbedBp, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encodedBp !== false) {
                $blueprintJson = $encodedBp;
            }
        }

        $workflow = self::resolveWorkflowName('extract_document_rows', 'extract_document_rows');
        $appId = Config::isLoaded() ? (string) Config::get('mindstudio.app_id', '') : '';

        $payload = [
            'appId'              => $appId,
            'workflow'           => $workflow,
            'includeBillingCost' => true,
            'variables'          => [
                'file_base64'         => $fileBase64,
                'file_url'            => '',
                'mime_type'           => $mimeType,
                'filename_clean'      => $filenameClean,
                'schema_context_json' => $schemaJson,
                'blueprint_json'      => $blueprintJson,
            ],
        ];

        $timeout = self::resolveTimeoutSeconds(true);
        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload, $timeout, true, true);
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

            if (($response['success'] ?? null) !== true) {
                $errMsg = 'MindStudio returnerade success=false';
                if (isset($response['error']['message']) && is_string($response['error']['message'])) {
                    $errMsg = $response['error']['message'];
                } elseif (isset($response['error']) && is_string($response['error']) && $response['error'] !== '') {
                    $errMsg = $response['error'];
                } elseif (isset($response['message']) && is_string($response['message']) && $response['message'] !== '') {
                    $errMsg = $response['message'];
                }
                throw new RuntimeException('MindStudio API-fel: ' . $errMsg);
            }

            $meta = self::extractUsageMetadata($response, 'mindstudio:' . $workflow);
            $modelName = $meta['model_name'];
            $tokensIn = $meta['tokens_in'];
            $tokensOut = $meta['tokens_out'];
            $rawCost = $response['billingCost']
                ?? $response['usage']['costUsd']
                ?? $response['usage']['cost_usd']
                ?? '0.000000';
            $costUsd = AiUsageLogger::parseBillingCostUsd($rawCost);

            $docResult = $this->extractDocumentResultFlexible(
                $response,
                ['extracted_document_result', 'template_analysis_result', 'document_template_result'],
                $workflow,
                $payload
            );

            $logged = $this->usageLogger->log(
                $familyId,
                $ctx->userId,
                'EXTRACT_DOCUMENT_ROWS',
                $modelName,
                $tokensIn,
                $tokensOut,
                $costUsd,
                $latencyMs,
                'SUCCESS',
                null
            );

            return [
                'extracted_document_result' => $docResult,
                'model_name'                => $modelName,
                'usage'                     => $logged,
            ];
        } catch (Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->usageLogger->log(
                $familyId,
                $ctx->userId,
                'EXTRACT_DOCUMENT_ROWS',
                null,
                0,
                0,
                '0.000000',
                $latencyMs,
                'ERROR',
                mb_substr($e->getMessage(), 0, 64)
            );
            throw $e;
        }
    }

    /**
     * Anropar MindStudio-flödet `analyze_document_template` (stark multimodal modell)
     * för okända/nya dokument eller vid iterativ mallförfining (`user_feedback`).
     *
     * @param array<string, mixed> $schemaContext
     * @param list<array<string, mixed>> $existingBlueprints
     * @param array<string, mixed>|null $previousBlueprint
     * @return array{
     *   document_template_result: array<string, mixed>,
     *   model_name: string,
     *   usage: array<string, mixed>
     * }
     */
    public function analyzeDocumentTemplate(
        TenantContext $ctx,
        string $fileBase64,
        string $mimeType,
        string $filenameClean,
        array $schemaContext,
        array $existingBlueprints = [],
        ?array $previousBlueprint = null,
        string $userFeedback = ''
    ): array {
        $familyId = $ctx->requireFamilyId();

        $schemaJson = json_encode($schemaContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $existingJson = json_encode(PiiScrubber::scrubArray($existingBlueprints), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $prevJson = $previousBlueprint !== null
            ? json_encode(PiiScrubber::scrubArray($previousBlueprint), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : '';

        if ($schemaJson === false || $existingJson === false || $prevJson === false) {
            throw new RuntimeException('Kunde inte JSON-koda indata till MindStudio analyze_document_template.');
        }

        $safeFeedback = mb_substr(PiiScrubber::scrubString(trim($userFeedback)), 0, 1500, 'UTF-8');
        $workflow = self::resolveWorkflowName('analyze_document_template', 'analyze_document_template');
        $appId = Config::isLoaded() ? (string) Config::get('mindstudio.app_id', '') : '';

        $payload = [
            'appId'              => $appId,
            'workflow'           => $workflow,
            'includeBillingCost' => true,
            'variables'          => [
                'file_base64'              => $fileBase64,
                'file_url'                 => '',
                'mime_type'                => $mimeType,
                'filename_clean'           => $filenameClean,
                'schema_context_json'      => $schemaJson,
                'existing_blueprints_json' => $existingJson,
                'previous_blueprint_json'  => $prevJson,
                'user_feedback'            => $safeFeedback,
            ],
        ];

        $timeout = self::resolveTimeoutSeconds(true);
        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload, $timeout, true, true);
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

            if (($response['success'] ?? null) !== true) {
                $errMsg = 'MindStudio returnerade success=false';
                if (isset($response['error']['message']) && is_string($response['error']['message'])) {
                    $errMsg = $response['error']['message'];
                } elseif (isset($response['error']) && is_string($response['error']) && $response['error'] !== '') {
                    $errMsg = $response['error'];
                } elseif (isset($response['message']) && is_string($response['message']) && $response['message'] !== '') {
                    $errMsg = $response['message'];
                }
                throw new RuntimeException('MindStudio API-fel: ' . $errMsg);
            }

            $meta = self::extractUsageMetadata($response, 'mindstudio:' . $workflow);
            $modelName = $meta['model_name'];
            $tokensIn = $meta['tokens_in'];
            $tokensOut = $meta['tokens_out'];
            $rawCost = $response['billingCost']
                ?? $response['usage']['costUsd']
                ?? $response['usage']['cost_usd']
                ?? '0.000000';
            $costUsd = AiUsageLogger::parseBillingCostUsd($rawCost);

            $docResult = $this->extractDocumentResultFlexible(
                $response,
                ['template_analysis_result', 'document_template_result', 'extracted_document_result'],
                $workflow,
                $payload
            );

            $logged = $this->usageLogger->log(
                $familyId,
                $ctx->userId,
                'ANALYZE_DOCUMENT_TEMPLATE',
                $modelName,
                $tokensIn,
                $tokensOut,
                $costUsd,
                $latencyMs,
                'SUCCESS',
                null
            );

            return [
                'document_template_result' => $docResult,
                'model_name'               => $modelName,
                'usage'                    => $logged,
            ];
        } catch (Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->usageLogger->log(
                $familyId,
                $ctx->userId,
                'ANALYZE_DOCUMENT_TEMPLATE',
                null,
                0,
                0,
                '0.000000',
                $latencyMs,
                'ERROR',
                mb_substr($e->getMessage(), 0, 64)
            );
            throw $e;
        }
    }

    /**
     * Anropar MindStudio-flödet `finance_chat` (Fas 1.5) med deterministisk, PII-tvättad familjekontext
     * och max 8 föregående meddelanden.
     *
     * @param array<string, mixed> $familyContext
     * @param list<array{role: string, content: string}> $history
     * @return array{
     *   chat_result: array<string, mixed>,
     *   model_name: string,
     *   model_mode: string,
     *   tokens_in: int,
     *   tokens_out: int,
     *   usage: array<string, mixed>
     * }
     */
    public function financeChat(
        TenantContext $ctx,
        string $modelMode,
        array $familyContext,
        array $history,
        string $userMessage,
        bool $contextAlreadyScrubbed = false
    ): array {
        $familyId = $ctx->requireFamilyId();

        $allowedModes = ['fast', 'standard', 'deep'];
        $safeMode = strtolower(trim($modelMode));
        if (!in_array($safeMode, $allowedModes, true)) {
            $safeMode = 'standard';
        }

        // När ChatContextBuilder redan kört PiiScrubber::scrubArray() på privata delar
        // och scrubPublicFinanceArray() på publika finansdelar bevaras ISIN & rapporttabeller.
        $scrubbedContext = $contextAlreadyScrubbed
            ? PiiScrubber::scrubPublicFinanceArray($familyContext)
            : PiiScrubber::scrubArray($familyContext);
        $scrubbedHistory = [];
        foreach (array_slice($history, -8) as $h) {
            if (!is_array($h)) {
                continue;
            }
            $scrubbedHistory[] = [
                'role'    => strtoupper((string) ($h['role'] ?? 'USER')),
                'content' => PiiScrubber::scrubString((string) ($h['content'] ?? '')),
            ];
        }
        $scrubbedMessage = PiiScrubber::scrubString(trim($userMessage));

        $contextJson = json_encode($scrubbedContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $historyJson = json_encode($scrubbedHistory, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($contextJson === false || $historyJson === false) {
            throw new RuntimeException('Kunde inte JSON-koda chattkontext till MindStudio finance_chat.');
        }

        $workflow = self::resolveWorkflowName('finance_chat', 'finance_chat');
        $appId = Config::isLoaded() ? (string) Config::get('mindstudio.app_id', '') : '';

        $payload = [
            'appId'              => $appId,
            'workflow'           => $workflow,
            'includeBillingCost' => true,
            'variables'          => [
                'model_mode'          => $safeMode,
                'family_context_json' => $contextJson,
                'history_json'        => $historyJson,
                'user_message'        => $scrubbedMessage,
            ],
        ];

        $isLong = ($safeMode === 'deep');
        $timeout = self::resolveTimeoutSeconds($isLong);
        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload, $timeout, true, !$contextAlreadyScrubbed);
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

            if (($response['success'] ?? null) !== true) {
                $errMsg = 'MindStudio returnerade success=false';
                if (isset($response['error']['message']) && is_string($response['error']['message'])) {
                    $errMsg = $response['error']['message'];
                } elseif (isset($response['error']) && is_string($response['error']) && $response['error'] !== '') {
                    $errMsg = $response['error'];
                } elseif (isset($response['message']) && is_string($response['message']) && $response['message'] !== '') {
                    $errMsg = $response['message'];
                }
                throw new RuntimeException('MindStudio API-fel: ' . $errMsg);
            }

            $meta = self::extractUsageMetadata($response, 'mindstudio:' . $workflow);
            $modelName = $meta['model_name'];
            $tokensIn = $meta['tokens_in'];
            $tokensOut = $meta['tokens_out'];
            $rawCost = $response['billingCost']
                ?? $response['usage']['costUsd']
                ?? $response['usage']['cost_usd']
                ?? '0.000000';
            $costUsd = AiUsageLogger::parseBillingCostUsd($rawCost);

            $chatResult = $this->extractJsonObjectFromResult($response, 'chat_result');

            $logged = $this->usageLogger->log(
                $familyId,
                $ctx->userId,
                'FINANCE_CHAT',
                $modelName,
                $tokensIn,
                $tokensOut,
                $costUsd,
                $latencyMs,
                'SUCCESS',
                null,
                $safeMode
            );

            return [
                'chat_result' => $chatResult,
                'model_name'  => $modelName,
                'model_mode'  => $safeMode,
                'tokens_in'   => $tokensIn,
                'tokens_out'  => $tokensOut,
                'usage'       => $logged,
            ];
        } catch (Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->usageLogger->log(
                $familyId,
                $ctx->userId,
                'FINANCE_CHAT',
                null,
                0,
                0,
                '0.000000',
                $latencyMs,
                'ERROR',
                mb_substr($e->getMessage(), 0, 64),
                $safeMode
            );
            throw $e;
        }
    }

    /**
     * Flexibel uppackning av dokumentsvar från MindStudio:
     * stöder både färdigavkodade JSON-objekt och JSON-strängar (med ev. markdown-stängsel)
     * under `result.<preferredKey>`, `result.Output`/`result.output`, direkt under `result`,
     * samt motsvarande nycklar på toppnivån.
     *
     * @param array<string, mixed> $response
     * @param list<string> $preferredKeys
     * @param array<string, mixed> $requestPayload
     * @return array<string, mixed>
     */
    private function extractDocumentResultFlexible(
        array $response,
        array $preferredKeys,
        string $workflow = '',
        array $requestPayload = []
    ): array {
        $wfLabel = $workflow !== '' ? $workflow : 'document_workflow';
        $directMarkers = ['blueprint', 'extracted_document', 'rows', 'pension_accounts', 'target_domain'];

        // 1. Sök under `result`
        if (array_key_exists('result', $response)) {
            $resultNode = $response['result'];
            if (is_array($resultNode)) {
                foreach ($preferredKeys as $key) {
                    if (array_key_exists($key, $resultNode) && $resultNode[$key] !== null && $resultNode[$key] !== '') {
                        $sourcePath = 'result.' . $key;
                        $val = $resultNode[$key];
                        $decoded = is_string($val)
                            ? $this->decodeJsonObjectFlexible($val, $sourcePath, $wfLabel, $response, $requestPayload)
                            : $val;
                        if (is_array($decoded)) {
                            return $this->unwrapDocumentPayload($decoded, $preferredKeys, $sourcePath, $wfLabel, $response, $requestPayload);
                        }
                    }
                }

                foreach (['Output', 'output'] as $outKey) {
                    if (array_key_exists($outKey, $resultNode) && $resultNode[$outKey] !== null && $resultNode[$outKey] !== '') {
                        $sourcePath = 'result.' . $outKey;
                        $val = $resultNode[$outKey];
                        $decoded = is_string($val)
                            ? $this->decodeJsonObjectFlexible($val, $sourcePath, $wfLabel, $response, $requestPayload)
                            : $val;
                        if (is_array($decoded)) {
                            return $this->unwrapDocumentPayload($decoded, $preferredKeys, $sourcePath, $wfLabel, $response, $requestPayload);
                        }
                    }
                }

                foreach ($directMarkers as $marker) {
                    if (array_key_exists($marker, $resultNode)) {
                        return $this->unwrapDocumentPayload($resultNode, $preferredKeys, 'result', $wfLabel, $response, $requestPayload);
                    }
                }
            } elseif (is_string($resultNode) && trim($resultNode) !== '') {
                $decoded = $this->decodeJsonObjectFlexible($resultNode, 'result', $wfLabel, $response, $requestPayload);
                return $this->unwrapDocumentPayload($decoded, $preferredKeys, 'result', $wfLabel, $response, $requestPayload);
            }
        }

        // 2. Sök på toppnivån
        foreach ($preferredKeys as $key) {
            if (array_key_exists($key, $response) && $response[$key] !== null && $response[$key] !== '') {
                $val = $response[$key];
                $decoded = is_string($val)
                    ? $this->decodeJsonObjectFlexible($val, $key, $wfLabel, $response, $requestPayload)
                    : $val;
                if (is_array($decoded)) {
                    return $this->unwrapDocumentPayload($decoded, $preferredKeys, $key, $wfLabel, $response, $requestPayload);
                }
            }
        }

        foreach (['Output', 'output'] as $outKey) {
            if (array_key_exists($outKey, $response) && $response[$outKey] !== null && $response[$outKey] !== '') {
                $val = $response[$outKey];
                $decoded = is_string($val)
                    ? $this->decodeJsonObjectFlexible($val, $outKey, $wfLabel, $response, $requestPayload)
                    : $val;
                if (is_array($decoded)) {
                    return $this->unwrapDocumentPayload($decoded, $preferredKeys, $outKey, $wfLabel, $response, $requestPayload);
                }
            }
        }

        foreach ($directMarkers as $marker) {
            if (array_key_exists($marker, $response)) {
                return $this->unwrapDocumentPayload($response, $preferredKeys, 'top-level', $wfLabel, $response, $requestPayload);
            }
        }

        // 3. Saknar förväntad nyckel — logga PII-tvättad diagnostik & kasta tydligt svenskt fel
        $resultKeys = (isset($response['result']) && is_array($response['result']))
            ? array_keys($response['result'])
            : [];
        $topKeys = array_keys($response);
        $resultKeysStr = $resultKeys !== [] ? implode(', ', $resultKeys) : '(inga)';
        $topKeysStr = $topKeys !== [] ? implode(', ', $topKeys) : '(inga)';

        $msg = sprintf(
            'MindStudio-svaret (%s) saknar förväntad nyckel (%s). Hittade nycklar i result: %s. Toppnivå: %s.',
            $wfLabel,
            implode('/', $preferredKeys),
            $resultKeysStr,
            $topKeysStr
        );
        $this->dumpDocumentDiagnostic($wfLabel, $requestPayload, $response, $msg);
        throw new RuntimeException($msg);
    }

    /**
     * Packar upp ev. nästlad nyckel eller JSON-strängade `extracted_document`/`blueprint`.
     *
     * @param array<string, mixed> $candidate
     * @param list<string> $preferredKeys
     * @param array<string, mixed> $response
     * @param array<string, mixed> $requestPayload
     * @return array<string, mixed>
     */
    private function unwrapDocumentPayload(
        array $candidate,
        array $preferredKeys,
        string $sourcePath,
        string $workflow,
        array $response,
        array $requestPayload,
        int $depth = 0
    ): array {
        if ($depth >= 4) {
            return $candidate;
        }

        foreach ($preferredKeys as $key) {
            if (array_key_exists($key, $candidate) && $candidate[$key] !== null && $candidate[$key] !== '') {
                $nestedPath = $sourcePath . '.' . $key;
                $nestedVal = $candidate[$key];
                $decoded = is_string($nestedVal)
                    ? $this->decodeJsonObjectFlexible($nestedVal, $nestedPath, $workflow, $response, $requestPayload)
                    : $nestedVal;
                if (is_array($decoded)) {
                    return $this->unwrapDocumentPayload($decoded, $preferredKeys, $nestedPath, $workflow, $response, $requestPayload, $depth + 1);
                }
            }
        }

        foreach (['extracted_document', 'blueprint'] as $subKey) {
            if (isset($candidate[$subKey]) && is_string($candidate[$subKey]) && trim($candidate[$subKey]) !== '') {
                $candidate[$subKey] = $this->decodeJsonObjectFlexible(
                    $candidate[$subKey],
                    $sourcePath . '.' . $subKey,
                    $workflow,
                    $response,
                    $requestPayload
                );
            }
        }

        return $candidate;
    }

    /**
     * Avkodar en JSON-sträng (inkl. markdown-kodblock och ev. inledande/avslutande text).
     * Vid fel/avklippt JSON loggas PII-tvättad diagnostik till `app_errors.log` och
     * `mindstudio_last_run.json`, och ett tydligt svenskt RuntimeException kastas.
     *
     * @param array<string, mixed> $response
     * @param array<string, mixed> $requestPayload
     * @return array<string, mixed>
     */
    private function decodeJsonObjectFlexible(
        string $raw,
        string $sourcePath,
        string $workflow,
        array $response,
        array $requestPayload
    ): array {
        $clean = trim(preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw);
        $rawLen = strlen($clean);
        $unclosedFence = false;

        if (preg_match('/```(?:json)?\s*(.*?)\s*```/is', $clean, $m) === 1) {
            $clean = trim($m[1]);
        } elseif (preg_match('/^```(?:json)?\s*(.*)$/is', $clean, $m) === 1) {
            $clean = trim($m[1]);
            $unclosedFence = true;
        }

        $decoded = json_decode($clean, true);
        $jsonErr = json_last_error();
        $jsonErrMsg = json_last_error_msg();

        if (($jsonErr !== JSON_ERROR_NONE || !is_array($decoded)) && !$unclosedFence) {
            $firstBrace = strpos($clean, '{');
            $lastBrace = strrpos($clean, '}');
            if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
                $slice = substr($clean, $firstBrace, $lastBrace - $firstBrace + 1);
                $sliceDecoded = json_decode($slice, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($sliceDecoded)) {
                    return $sliceDecoded;
                }
            }
        }

        if ($jsonErr === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        $isTruncated = $unclosedFence || self::isLikelyTruncatedJson($clean);
        if ($isTruncated) {
            $msg = sprintf(
                "AI-svaret från MindStudio (%s -> %s) blev avklippt mitt i JSON-datan (%d tecken, %s). Öka 'Response Length' i MindStudio-workflowet eller prova med ett mindre dokument.",
                $workflow,
                $sourcePath,
                $rawLen,
                $jsonErrMsg
            );
        } else {
            $msg = sprintf(
                'Kunde inte JSON-avkoda svaret från MindStudio (%s -> %s): %s.',
                $workflow,
                $sourcePath,
                $jsonErrMsg
            );
        }

        $this->dumpDocumentDiagnostic($workflow, $requestPayload, $response, $msg);
        throw new RuntimeException($msg);
    }

    /**
     * Heuristik som avgör om en trasig JSON-sträng sannolikt är avklippt i slutet
     * (t.ex. p.g.a. för kort `Response Length` i MindStudio).
     */
    private static function isLikelyTruncatedJson(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }

        $firstChar = $trimmed[0];
        $lastChar = $trimmed[strlen($trimmed) - 1];
        if (($firstChar === '{' && $lastChar !== '}') || ($firstChar === '[' && $lastChar !== ']')) {
            return true;
        }

        $len = strlen($trimmed);
        $inString = false;
        $escape = false;
        $braces = 0;
        $brackets = 0;

        for ($i = 0; $i < $len; $i++) {
            $ch = $trimmed[$i];
            if ($inString) {
                if ($escape) {
                    $escape = false;
                } elseif ($ch === '\\') {
                    $escape = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{') {
                $braces++;
            } elseif ($ch === '}') {
                $braces--;
            } elseif ($ch === '[') {
                $brackets++;
            } elseif ($ch === ']') {
                $brackets--;
            }
        }

        return $inString || $braces > 0 || $brackets > 0;
    }

    /**
     * @param array<string, mixed> $requestPayload
     * @param array<string, mixed> $response
     */
    private function dumpDocumentDiagnostic(
        string $workflow,
        array $requestPayload,
        array $response,
        string $message
    ): void {
        $apiKey = Config::isLoaded() ? (string) Config::get('mindstudio.api_key', '') : '';
        $appId = (string) ($requestPayload['appId'] ?? '');
        $variables = is_array($requestPayload['variables'] ?? null) ? $requestPayload['variables'] : [];
        $rawBody = json_encode(
            $response,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        $this->writeSanitizedDebugLog(
            $appId,
            $workflow,
            $variables,
            200,
            0,
            0,
            $message,
            $rawBody !== false ? $rawBody : null,
            $apiKey,
            true
        );
        $this->logAppError($workflow, $message);
    }

    private function logAppError(string $context, string $message): void
    {
        try {
            $logsPath = Config::isLoaded()
                ? rtrim((string) Config::get('storage.logs_path', dirname(__DIR__, 3) . '/storage/logs'), '/\\')
                : dirname(__DIR__, 3) . '/storage/logs';

            if (!is_dir($logsPath)) {
                @mkdir($logsPath, 0750, true);
            }
            if (!is_dir($logsPath)) {
                return;
            }

            $htaccessPath = $logsPath . '/.htaccess';
            if (!is_file($htaccessPath)) {
                @file_put_contents($htaccessPath, "Require all denied\n", LOCK_EX);
            }

            $apiKey = Config::isLoaded() ? (string) Config::get('mindstudio.api_key', '') : '';
            $safeContext = PiiScrubber::scrubString($context);
            $safeMsg = $this->redactSecret(PiiScrubber::scrubString($message), $apiKey);
            $line = sprintf(
                "[%s] [MINDSTUDIO:%s] %s\n",
                date('Y-m-d H:i:s'),
                $safeContext,
                $safeMsg
            );
            @file_put_contents($logsPath . '/app_errors.log', $line, FILE_APPEND | LOCK_EX);
        } catch (Throwable) {
            // Loggningsfel får aldrig dölja ursprungsfelet
        }
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function extractJsonObjectFromResult(array $response, string $key): array
    {
        if (!isset($response['result']) || !is_array($response['result']) || !array_key_exists($key, $response['result'])) {
            throw new RuntimeException(sprintf('Saknar result.%s i svar från MindStudio.', $key));
        }

        $raw = $response['result'][$key];
        if (is_string($raw)) {
            $clean = trim($raw);
            if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $clean, $m) === 1) {
                $clean = trim($m[1]);
            }
            $decoded = json_decode($clean, true);
            if (!is_array($decoded)) {
                throw new RuntimeException(sprintf('Kunde inte JSON-avkoda result.%s från MindStudio.', $key));
            }
            $raw = $decoded;
        }

        if (!is_array($raw)) {
            throw new RuntimeException(sprintf('Ogiltigt format på result.%s från MindStudio.', $key));
        }

        return $raw;
    }

    /**
     * @param array<string, mixed> $response
     * @return list<mixed>
     */
    private function extractSuggestionsFromResponse(array $response): array
    {
        if (!isset($response['result']) || !is_array($response['result']) || !array_key_exists('categorization_result', $response['result'])) {
            throw new RuntimeException('Saknar result.categorization_result i svar från MindStudio.');
        }

        $raw = $response['result']['categorization_result'];
        if (is_string($raw)) {
            $clean = trim($raw);
            if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $clean, $m) === 1) {
                $clean = trim($m[1]);
            }
            $decoded = json_decode($clean, true);
            if (!is_array($decoded)) {
                throw new RuntimeException('Kunde inte JSON-avkoda result.categorization_result från MindStudio.');
            }
            $raw = $decoded;
        }

        if (!is_array($raw)) {
            throw new RuntimeException('Ogiltigt format på result.categorization_result från MindStudio.');
        }

        if (isset($raw['suggestions']) && is_array($raw['suggestions'])) {
            return array_values($raw['suggestions']);
        }

        if (array_is_list($raw)) {
            return $raw;
        }

        return [];
    }

    /**
     * @param list<array<string, mixed>> $fallbackCategories
     * @return array<int, true>
     */
    private function loadValidCategoryIds(int $familyId, array $fallbackCategories): array
    {
        $valid = [];

        if ($this->injectedPdo !== null) {
            $stmt = $this->db()->prepare('SELECT id FROM categories WHERE family_id = :fid');
            $stmt->execute([':fid' => $familyId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $valid[(int) $id] = true;
            }
            return $valid;
        }

        foreach ($fallbackCategories as $cat) {
            $id = (int) ($cat['id'] ?? 0);
            if ($id > 0) {
                $valid[$id] = true;
            }
        }
        return $valid;
    }

    public function isConfigured(string $purpose = 'default'): bool
    {
        if ($this->transport !== null) {
            return true;
        }
        if (!Config::isLoaded()) {
            return false;
        }
        $apiKey = (string) Config::get('mindstudio.api_key', '');
        $appId = self::resolveAppId($purpose);
        return $apiKey !== ''
            && !str_contains($apiKey, 'BYT_UT_MOT')
            && $appId !== ''
            && !str_contains($appId, 'BYT_UT_MOT');
    }

    /**
     * Klassificerar okända transaktionstyper mot de 10 fasta bokföringsprimitiverna.
     * Skickar ENBART anonymiserade typprofiler (0 kontonummer, 0 personnamn, 0 fritext).
     * Returnerar `null` om workflowet `classify_import_types` ännu inte är konfigurerat i `.env.php`
     * (så ImportTypeClassifier sömlöst faller tillbaka till lokal PHP-heuristik utan fel).
     *
     * @param list<array<string, mixed>> $unknownTypeProfiles
     * @param list<array<string, mixed>> $primitiveCatalog
     * @return array{classifications: list<array<string, mixed>>, model_name: string, usage: array<string, mixed>}|null
     */
    public function classifyImportTypes(
        TenantContext $ctx,
        array $unknownTypeProfiles,
        array $primitiveCatalog,
        ?string $institutionHint = null
    ): ?array {
        $familyId = $ctx->requireFamilyId();
        $configuredWf = Config::isLoaded()
            ? trim((string) Config::get('mindstudio.workflows.classify_import_types', ''))
            : '';

        if ($this->transport === null && $configuredWf === '') {
            return null;
        }

        $workflow = $configuredWf !== '' ? $configuredWf : 'classify_import_types';
        $scrubbedProfiles = [];
        foreach ($unknownTypeProfiles as $p) {
            if (!is_array($p)) {
                continue;
            }
            $scrubbedProfiles[] = [
                'raw_type'         => mb_substr(PiiScrubber::scrubString((string) ($p['raw_type'] ?? '')), 0, 120),
                'row_count'        => max(1, (int) ($p['row_count'] ?? 1)),
                'has_amount_pct'   => max(0, min(100, (int) ($p['has_amount_pct'] ?? 0))),
                'amount_sign'      => (string) ($p['amount_sign'] ?? 'none'),
                'has_quantity_pct' => max(0, min(100, (int) ($p['has_quantity_pct'] ?? 0))),
                'quantity_sign'    => (string) ($p['quantity_sign'] ?? 'none'),
                'has_isin_pct'     => max(0, min(100, (int) ($p['has_isin_pct'] ?? 0))),
                'has_price_pct'    => max(0, min(100, (int) ($p['has_price_pct'] ?? 0))),
                'institution_hint' => isset($p['institution_hint']) && $p['institution_hint'] !== null
                    ? mb_substr(PiiScrubber::scrubString((string) $p['institution_hint']), 0, 80)
                    : null,
            ];
        }

        $variables = [
            'institution_hint'   => $institutionHint !== null ? mb_substr(PiiScrubber::scrubString($institutionHint), 0, 80) : '',
            'unknown_types_json' => json_encode($scrubbedProfiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
            'primitives_json'    => json_encode($primitiveCatalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
        ];

        $run = $this->runWorkflow(
            $familyId,
            $ctx->userId,
            'default',
            $workflow,
            'IMPORT_TYPE_CLASSIFY',
            $variables,
            false,
            true
        );

        $rawResult = $run['result'];
        if (is_array($rawResult)) {
            $rawList = $rawResult['classifications']
                ?? $rawResult['type_classifications']
                ?? $rawResult['Output']
                ?? $rawResult['output']
                ?? $rawResult;
        } else {
            $rawList = $rawResult;
        }

        if (is_string($rawList)) {
            $clean = trim($rawList);
            if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $clean, $m) === 1) {
                $clean = trim($m[1]);
            }
            $decoded = json_decode($clean, true);
            $rawList = is_array($decoded) ? ($decoded['classifications'] ?? $decoded) : [];
        }

        if (!is_array($rawList)) {
            return ['classifications' => [], 'model_name' => $run['model_name'], 'usage' => $run['usage']];
        }

        if (isset($rawList['classifications']) && is_array($rawList['classifications'])) {
            $rawList = $rawList['classifications'];
        }

        return [
            'classifications' => array_values(array_filter($rawList, 'is_array')),
            'model_name'      => $run['model_name'],
            'usage'           => $run['usage'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function postJson(
        string $path,
        array $payload,
        ?int $timeoutSeconds = null,
        bool $reconnectDb = false,
        bool $scrubPii = true
    ): array {
        if ($this->transport !== null) {
            $res = ($this->transport)($path, $payload);
            if (!is_array($res)) {
                throw new RuntimeException('Ogiltigt JSON-svar från MindStudio API.');
            }
            return $res;
        }

        if (!extension_loaded('curl')) {
            throw new RuntimeException('PHP-tillägget curl krävs för MindStudioClient.');
        }

        $apiKey = (string) Config::get('mindstudio.api_key', '');
        $resolvedAppId = trim((string) ($payload['appId'] ?? ''));
        if ($apiKey === '' || str_contains($apiKey, 'BYT_UT_MOT') || $resolvedAppId === '' || str_contains($resolvedAppId, 'BYT_UT_MOT')) {
            throw new RuntimeException('MindStudio API-nyckel eller App-ID är inte konfigurerad i config/.env.php.');
        }

        $baseUrl = rtrim((string) Config::get('mindstudio.api_base_url', 'https://api.mindstudio.ai/developer/v2'), '/');
        $timeout = $timeoutSeconds !== null
            ? max(5, $timeoutSeconds)
            : max(5, (int) Config::get('mindstudio.timeout_seconds', 60));

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new RuntimeException('Kunde inte JSON-koda MindStudio-payload.');
        }

        $shouldReconnect = $reconnectDb || $timeout >= 90;
        if ($shouldReconnect && !Database::hasActiveTransaction()) {
            try {
                Database::reset();
            } catch (Throwable) {
                // Ignorera
            }
        }

        $ch = curl_init($baseUrl . $path);
        if ($ch === false) {
            if ($shouldReconnect) {
                try {
                    Database::reconnect();
                } catch (Throwable) {
                    // Ignorera
                }
            }
            throw new RuntimeException('Kunde inte initiera cURL för MindStudio.');
        }

        $startedAt = microtime(true);
        $raw = false;
        $httpCode = 0;
        $curlErrno = 0;
        $curlErr = '';

        try {
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $apiKey,
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
            ]);

            $raw = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErrno = curl_errno($ch);
            $curlErr = curl_error($ch);
        } finally {
            curl_close($ch);
            if ($shouldReconnect && !Database::hasActiveTransaction()) {
                try {
                    Database::reconnect();
                } catch (Throwable) {
                    // Ignorera om anslutning hanteras externt
                }
            }
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        $this->writeSanitizedDebugLog(
            $resolvedAppId,
            (string) ($payload['workflow'] ?? ''),
            is_array($payload['variables'] ?? null) ? $payload['variables'] : [],
            $httpCode,
            $durationMs,
            $curlErrno,
            $curlErr,
            is_string($raw) ? $raw : null,
            $apiKey,
            $scrubPii
        );

        if ($raw === false) {
            throw new RuntimeException('MindStudio-anrop misslyckades: ' . $this->redactSecret($curlErr, $apiKey));
        }

        $decoded = json_decode((string) $raw, true);
        if ($httpCode !== 200) {
            $errMsg = 'HTTP ' . $httpCode;
            if (is_array($decoded)) {
                if (isset($decoded['error']['message']) && is_string($decoded['error']['message'])) {
                    $errMsg = $decoded['error']['message'];
                } elseif (isset($decoded['error']) && is_string($decoded['error']) && $decoded['error'] !== '') {
                    $errMsg = $decoded['error'];
                } elseif (isset($decoded['message']) && is_string($decoded['message']) && $decoded['message'] !== '') {
                    $errMsg = $decoded['message'];
                }
            }
            throw new RuntimeException('MindStudio API-fel: ' . $this->redactSecret($errMsg, $apiKey));
        }

        if (!is_array($decoded)) {
            $rawStr = trim((string) $raw);
            $wfName = (string) ($payload['workflow'] ?? 'unknown');
            $jsonErrMsg = json_last_error_msg();
            $msg = self::isLikelyTruncatedJson($rawStr)
                ? sprintf(
                    "AI-svaret från MindStudio (%s) blev avklippt mitt i JSON-datan (%d tecken, %s). Öka 'Response Length' i MindStudio-workflowet eller prova med ett mindre dokument.",
                    $wfName,
                    strlen($rawStr),
                    $jsonErrMsg
                )
                : sprintf('Ogiltigt JSON-svar från MindStudio API (%s): %s.', $wfName, $jsonErrMsg);
            $this->logAppError($wfName, $msg);
            throw new RuntimeException($msg);
        }

        return $decoded;
    }
}
