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
    private AiUsageLogger $usageLogger;

    /** @var callable|null Valfritt test-transport för deterministisk verifiering utan nätverk */
    private $transport;

    public function __construct(?PDO $pdo = null, ?callable $transport = null)
    {
        $this->usageLogger = new AiUsageLogger($pdo);
        $this->transport = $transport;
    }

    /**
     * Anropar MindStudio-flödet `categorize_batch` för en batch om max 30 transaktioner.
     *
     * @param list<array<string, mixed>> $transactions
     * @param list<array<string, mixed>> $categories
     * @param list<array<string, mixed>> $examples
     * @return array{
     *   suggestions: list<array{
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
        if ($transactions === []) {
            return [
                'suggestions' => [],
                'model_name'  => 'none',
                'usage'       => ['tokens_in' => 0, 'tokens_out' => 0, 'cost_usd' => '0.000000', 'cost_sek' => '0.00'],
            ];
        }

        // Tvätta all data strikt från kontonummer/kortnummer/IBAN innan payload byggs
        $scrubbedTx = array_map(static function (array $tx): array {
            return [
                'id'               => (int) $tx['id'],
                'booking_date'     => (string) ($tx['booking_date'] ?? ''),
                'description'      => PiiScrubber::scrubString((string) ($tx['description_clean'] ?? '')),
                'amount_sek'       => (string) ($tx['amount_sek'] ?? '0.00'),
                'account_label'    => PiiScrubber::scrubString((string) ($tx['account_display_name'] ?? '')),
            ];
        }, $transactions);

        $scrubbedCategories = array_map(static function (array $cat): array {
            return [
                'id'         => (int) $cat['id'],
                'group_name' => PiiScrubber::scrubString((string) ($cat['group_name'] ?? '')),
                'name'       => PiiScrubber::scrubString((string) ($cat['name'] ?? '')),
                'flow_type'  => (string) ($cat['flow_type'] ?? 'EXPENSE'),
            ];
        }, $categories);

        $scrubbedExamples = PiiScrubber::scrubArray($examples);

        $workflow = Config::isLoaded()
            ? (string) Config::get('mindstudio.workflows.categorize_batch', 'categorize_transactions.flow')
            : 'categorize_transactions.flow';
        $appId = Config::isLoaded() ? (string) Config::get('mindstudio.app_id', '') : '';

        $payload = [
            'appId'     => $appId,
            'workflow'  => $workflow,
            'variables' => [
                'transactions' => $scrubbedTx,
                'categories'   => $scrubbedCategories,
                'examples'     => $scrubbedExamples,
            ],
        ];

        $startedAt = microtime(true);
        try {
            $response = $this->postJson('/apps/run', $payload);
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

            $modelName = (string) ($response['model'] ?? $response['model_name'] ?? 'mindstudio-fast');
            $tokensIn = (int) ($response['usage']['tokensIn'] ?? $response['usage']['tokens_in'] ?? 0);
            $tokensOut = (int) ($response['usage']['tokensOut'] ?? $response['usage']['tokens_out'] ?? 0);
            $costUsd = (string) ($response['usage']['costUsd'] ?? $response['usage']['cost_usd'] ?? '0.000000');

            $logged = $this->usageLogger->log(
                $ctx->requireFamilyId(),
                $ctx->userId,
                'CATEGORIZE_BATCH',
                $modelName,
                $tokensIn,
                $tokensOut,
                $costUsd,
                $latencyMs,
                'SUCCESS',
                null
            );

            $rawResults = $response['result']['suggestions']
                ?? $response['suggestions']
                ?? $response['output']['suggestions']
                ?? [];

            $suggestions = [];
            if (is_array($rawResults)) {
                foreach ($rawResults as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $txId = (int) ($item['bank_transaction_id'] ?? $item['id'] ?? 0);
                    $catId = (int) ($item['category_id'] ?? 0);
                    $conf = max(0, min(100, (int) ($item['confidence_pct'] ?? $item['confidence'] ?? 0)));
                    $reason = mb_substr(PiiScrubber::scrubString((string) ($item['reason'] ?? '')), 0, 255);
                    if ($txId > 0 && $catId > 0) {
                        $suggestions[] = [
                            'bank_transaction_id' => $txId,
                            'category_id'         => $catId,
                            'confidence_pct'      => $conf,
                            'reason'              => $reason,
                        ];
                    }
                }
            }

            return [
                'suggestions' => $suggestions,
                'model_name'  => $modelName,
                'usage'       => $logged,
            ];
        } catch (Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->usageLogger->log(
                $ctx->requireFamilyId(),
                $ctx->userId,
                'CATEGORIZE_BATCH',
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
            return is_array($res) ? $res : [];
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
            if ($httpCode < 200 || $httpCode >= 300) {
                $errMsg = is_array($decoded) && isset($decoded['error']['message'])
                    ? (string) $decoded['error']['message']
                    : ('HTTP ' . $httpCode);
                throw new RuntimeException('MindStudio API-fel: ' . $errMsg);
            }

            return is_array($decoded) ? $decoded : [];
        } finally {
            curl_close($ch);
        }
    }
}
