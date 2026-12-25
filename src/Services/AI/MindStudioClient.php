<?php

declare(strict_types=1);

namespace MinEkonomi\Services\AI;

use MinEkonomi\Core\Config;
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
    private ?PDO $pdo;
    private AiUsageLogger $usageLogger;

    /** @var callable|null Valfritt test-transport för deterministisk verifiering utan nätverk */
    private $transport;

    public function __construct(?PDO $pdo = null, ?callable $transport = null)
    {
        $this->pdo = $pdo;
        $this->usageLogger = new AiUsageLogger($pdo);
        $this->transport = $transport;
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

        $workflow = Config::isLoaded()
            ? (string) Config::get('mindstudio.workflows.categorize_batch', 'categorize_batch')
            : 'categorize_batch';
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

        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload);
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

            $modelName = (string) ($response['model'] ?? $response['model_name'] ?? ('mindstudio:' . $workflow));
            $tokensIn = (int) ($response['usage']['tokensIn'] ?? $response['usage']['tokens_in'] ?? 0);
            $tokensOut = (int) ($response['usage']['tokensOut'] ?? $response['usage']['tokens_out'] ?? 0);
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

        $workflow = Config::isLoaded()
            ? (string) Config::get(
                'mindstudio.analyze_import_workflow',
                Config::get('mindstudio.workflows.analyze_import_format', 'analyze_import_format')
            )
            : 'analyze_import_format';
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

        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload);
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

            $modelName = (string) ($response['model'] ?? $response['model_name'] ?? ('mindstudio:' . $workflow));
            $tokensIn = (int) ($response['usage']['tokensIn'] ?? $response['usage']['tokens_in'] ?? 0);
            $tokensOut = (int) ($response['usage']['tokensOut'] ?? $response['usage']['tokens_out'] ?? 0);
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
     * Anropar MindStudio-flödet `extract_document_rows` (Spår 2) för att extrahera
     * normaliserade rader ur PDF-dokument eller skärmdumpar (PNG, JPG, WebP).
     *
     * @param array<string, mixed> $schemaContext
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
        array $schemaContext
    ): array {
        $familyId = $ctx->requireFamilyId();

        $schemaJson = json_encode($schemaContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($schemaJson === false) {
            throw new RuntimeException('Kunde inte JSON-koda schemakontext till MindStudio extract_document_rows.');
        }

        $workflow = Config::isLoaded()
            ? (string) Config::get(
                'mindstudio.extract_document_workflow',
                Config::get('mindstudio.workflows.extract_document_rows', 'extract_document_rows')
            )
            : 'extract_document_rows';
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
            ],
        ];

        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload);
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

            $modelName = (string) ($response['model'] ?? $response['model_name'] ?? ('mindstudio:' . $workflow));
            $tokensIn = (int) ($response['usage']['tokensIn'] ?? $response['usage']['tokens_in'] ?? 0);
            $tokensOut = (int) ($response['usage']['tokensOut'] ?? $response['usage']['tokens_out'] ?? 0);
            $rawCost = $response['billingCost']
                ?? $response['usage']['costUsd']
                ?? $response['usage']['cost_usd']
                ?? '0.000000';
            $costUsd = AiUsageLogger::parseBillingCostUsd($rawCost);

            $docResult = $this->extractJsonObjectFromResult($response, 'extracted_document_result');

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
        string $userMessage
    ): array {
        $familyId = $ctx->requireFamilyId();

        $allowedModes = ['fast', 'standard', 'deep'];
        $safeMode = strtolower(trim($modelMode));
        if (!in_array($safeMode, $allowedModes, true)) {
            $safeMode = 'standard';
        }

        $scrubbedContext = PiiScrubber::scrubArray($familyContext);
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

        $workflow = Config::isLoaded()
            ? (string) Config::get(
                'mindstudio.chat_workflow',
                Config::get('mindstudio.workflows.finance_chat', 'finance_chat')
            )
            : 'finance_chat';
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

        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload);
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

            $modelName = (string) ($response['model'] ?? $response['model_name'] ?? ('mindstudio:' . $workflow));
            $tokensIn = (int) ($response['usage']['tokensIn'] ?? $response['usage']['tokens_in'] ?? 0);
            $tokensOut = (int) ($response['usage']['tokensOut'] ?? $response['usage']['tokens_out'] ?? 0);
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

        if ($this->pdo !== null) {
            $stmt = $this->pdo->prepare('SELECT id FROM categories WHERE family_id = :fid');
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

    public function isConfigured(): bool
    {
        if ($this->transport !== null) {
            return true;
        }
        if (!Config::isLoaded()) {
            return false;
        }
        $apiKey = (string) Config::get('mindstudio.api_key', '');
        $appId = (string) Config::get('mindstudio.app_id', '');
        return $apiKey !== ''
            && !str_contains($apiKey, 'BYT_UT_MOT')
            && $appId !== ''
            && !str_contains($appId, 'BYT_UT_MOT');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function postJson(string $path, array $payload): array
    {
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

        if (!$this->isConfigured()) {
            throw new RuntimeException('MindStudio API-nyckel eller App-ID är inte konfigurerad i config/.env.php.');
        }

        $baseUrl = rtrim((string) Config::get('mindstudio.api_base_url', 'https://api.mindstudio.ai/developer/v2'), '/');
        $apiKey = (string) Config::get('mindstudio.api_key', '');
        $timeout = max(5, (int) Config::get('mindstudio.timeout_seconds', 60));

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new RuntimeException('Kunde inte JSON-koda MindStudio-payload.');
        }

        $ch = curl_init($baseUrl . $path);
        if ($ch === false) {
            throw new RuntimeException('Kunde inte initiera cURL för MindStudio.');
        }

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
            $curlErr = curl_error($ch);

            if ($raw === false) {
                throw new RuntimeException('MindStudio-anrop misslyckades: ' . $curlErr);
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
                throw new RuntimeException('MindStudio API-fel: ' . $errMsg);
            }

            if (!is_array($decoded)) {
                throw new RuntimeException('Ogiltigt JSON-svar från MindStudio API.');
            }

            return $decoded;
        } finally {
            curl_close($ch);
        }
    }
}
