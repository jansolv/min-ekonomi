<?php

declare(strict_types=1);

namespace MinEkonomi\Services\AI;

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\DecimalMath;
use PDO;
use Throwable;

/**
 * Loggar varje AI-anrop med tokens, kostnad i USD och deterministiskt omräknad kostnad i SEK
 * (via fx_rates eller konfigurerad fallback_usd_sek_rate) i ai_usage_logs (NFR-5).
 */
final class AiUsageLogger
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Hämtar aktuell USD/SEK-kurs från fx_rates eller fallback från config.
     */
    public function resolveUsdToSekRate(): string
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT rate FROM fx_rates
                 WHERE base_currency = 'USD' AND quote_currency = 'SEK'
                 ORDER BY rate_date DESC
                 LIMIT 1"
            );
            $stmt->execute();
            $rate = $stmt->fetchColumn();
            if ($rate !== false && is_numeric($rate) && (float) $rate > 0) {
                return DecimalMath::normalize((string) $rate, 6);
            }
        } catch (Throwable) {
            // Använd fallback om fx_rates ännu är tom eller saknas i test
        }

        $fallback = Config::isLoaded()
            ? Config::get('mindstudio.fallback_usd_sek_rate', 10.50)
            : 10.50;

        return DecimalMath::normalize((string) $fallback, 6);
    }

    /**
     * @return array{id: int, cost_usd: string, cost_sek: string, fx_usd_sek: string}
     */
    public function log(
        int $familyId,
        ?int $userId,
        string $workflowType,
        ?string $modelName,
        int $tokensIn,
        int $tokensOut,
        string|int|float $costUsd,
        ?int $latencyMs = null,
        string $status = 'SUCCESS',
        ?string $errorCode = null
    ): array {
        $fxRate = $this->resolveUsdToSekRate();
        $normUsd = DecimalMath::normalize($costUsd, 6);
        $costSek = DecimalMath::mul($normUsd, $fxRate, 2);

        $allowedTypes = [
            'CATEGORIZE_BATCH',
            'VISION_OCR',
            'CHAT_SIMPLE',
            'CHAT_DEEP',
            'REPORT_ANALYSIS',
            'NEWS_SWEEP',
        ];
        $wf = strtoupper(trim($workflowType));
        if (!in_array($wf, $allowedTypes, true)) {
            $wf = 'CATEGORIZE_BATCH';
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO ai_usage_logs (
                family_id, user_id, workflow_type, model_name,
                tokens_in, tokens_out, cost_usd, cost_sek, fx_usd_sek,
                latency_ms, status, error_code
             ) VALUES (
                :fid, :uid, :wf, :model,
                :tin, :tout, :cusd, :csek, :fx,
                :lat, :status, :err
             )'
        );
        $stmt->execute([
            ':fid'    => $familyId,
            ':uid'    => $userId,
            ':wf'     => $wf,
            ':model'  => $modelName !== null ? mb_substr($modelName, 0, 80) : null,
            ':tin'    => max(0, $tokensIn),
            ':tout'   => max(0, $tokensOut),
            ':cusd'   => $normUsd,
            ':csek'   => $costSek,
            ':fx'     => $fxRate,
            ':lat'    => $latencyMs,
            ':status' => strtoupper($status) === 'ERROR' ? 'ERROR' : 'SUCCESS',
            ':err'    => $errorCode !== null ? mb_substr($errorCode, 0, 64) : null,
        ]);

        return [
            'id'         => (int) $this->pdo->lastInsertId(),
            'cost_usd'   => $normUsd,
            'cost_sek'   => $costSek,
            'fx_usd_sek' => $fxRate,
        ];
    }
}
