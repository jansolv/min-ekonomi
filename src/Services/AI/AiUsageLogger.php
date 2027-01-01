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
    private ?PDO $injectedPdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->injectedPdo = $pdo;
    }

    /**
     * Hämtar alltid en levande PDO-anslutning (återansluter automatiskt vid MySQL 2006/2013).
     */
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
     * Hämtar aktuell USD/SEK-kurs från fx_rates eller fallback från config.
     */
    public function resolveUsdToSekRate(): string
    {
        try {
            $stmt = $this->db()->prepare(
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
     * Parsar MindStudio API v2 billingCost (t.ex. "$0.01125585", "$0.001425", " $ 0.001425 ")
     * eller numeriskt USD-värde till en normaliserad decimalsträng med 6 decimaler.
     */
    public static function parseBillingCostUsd(mixed $raw): string
    {
        if ($raw === null) {
            return '0.000000';
        }

        if (is_int($raw) || is_float($raw)) {
            if (is_float($raw) && !is_finite($raw)) {
                return '0.000000';
            }
            if ($raw < 0) {
                return '0.000000';
            }
            return DecimalMath::normalize($raw, 6);
        }

        if (!is_string($raw)) {
            return '0.000000';
        }

        $cleaned = str_ireplace(['$', 'USD', "\u{00A0}", "\u{202F}", ' '], '', trim($raw));
        if ($cleaned === '') {
            return '0.000000';
        }

        if (str_contains($cleaned, 'e') || str_contains($cleaned, 'E')) {
            if (!is_numeric($cleaned)) {
                return '0.000000';
            }
            $num = (float) $cleaned;
            if (!is_finite($num) || $num < 0) {
                return '0.000000';
            }
            $cleaned = sprintf('%.10F', $num);
        }

        if (preg_match('/^\d+(?:[.,]\d+)?$/', $cleaned) !== 1) {
            return '0.000000';
        }

        try {
            return DecimalMath::normalize($cleaned, 6);
        } catch (Throwable) {
            return '0.000000';
        }
    }

    /**
     * @return array{id: int, workflow_type: string, cost_usd: string, cost_sek: string, fx_usd_sek: string}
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
        ?string $errorCode = null,
        ?string $modelMode = null
    ): array {
        $fxRate = $this->resolveUsdToSekRate();
        $normUsd = self::parseBillingCostUsd($costUsd);
        $costSek = DecimalMath::mul($normUsd, $fxRate, 2);

        $allowedTypes = [
            'CATEGORIZE_BATCH',
            'ANALYZE_IMPORT_FORMAT',
            'IMPORT_TYPE_CLASSIFY',
            'EXTRACT_DOCUMENT_ROWS',
            'ANALYZE_DOCUMENT_TEMPLATE',
            'FINANCE_CHAT',
            'VISION_OCR',
            'CHAT_SIMPLE',
            'CHAT_DEEP',
            'REPORT_ANALYSIS',
            'NEWS_SWEEP',
            'QUARTERLY_REPORT',
            'REPORT_REWRITE',
            'ENTITY_DISCOVERY',
            'DAILY_NEWS_SWEEP',
            'WEEKLY_NEWSLETTER',
            'SINGLE_ASSET_ANALYSIS',
        ];
        $wf = strtoupper(trim($workflowType));
        if (!in_array($wf, $allowedTypes, true)) {
            $wf = 'CATEGORIZE_BATCH';
        }

        $safeMode = $modelMode !== null && trim($modelMode) !== ''
            ? mb_substr(strtolower(trim($modelMode)), 0, 20)
            : null;

        $db = $this->db();
        $runInsertWithMode = static function (PDO $conn) use ($familyId, $userId, $wf, $modelName, $safeMode, $tokensIn, $tokensOut, $normUsd, $costSek, $fxRate, $latencyMs, $status, $errorCode): int {
            $stmt = $conn->prepare(
                'INSERT INTO ai_usage_logs (
                    family_id, user_id, workflow_type, model_name, model_mode,
                    tokens_in, tokens_out, cost_usd, cost_sek, fx_usd_sek,
                    latency_ms, status, error_code
                 ) VALUES (
                    :fid, :uid, :wf, :model, :mmode,
                    :tin, :tout, :cusd, :csek, :fx,
                    :lat, :status, :err
                 )'
            );
            $stmt->execute([
                ':fid'    => $familyId,
                ':uid'    => $userId,
                ':wf'     => $wf,
                ':model'  => $modelName !== null ? mb_substr($modelName, 0, 80) : null,
                ':mmode'  => $safeMode,
                ':tin'    => max(0, $tokensIn),
                ':tout'   => max(0, $tokensOut),
                ':cusd'   => $normUsd,
                ':csek'   => $costSek,
                ':fx'     => $fxRate,
                ':lat'    => $latencyMs,
                ':status' => strtoupper($status) === 'ERROR' ? 'ERROR' : 'SUCCESS',
                ':err'    => $errorCode !== null ? mb_substr($errorCode, 0, 64) : null,
            ]);
            return (int) $conn->lastInsertId();
        };

        $insertId = 0;
        try {
            $insertId = $runInsertWithMode($db);
        } catch (Throwable $firstErr) {
            if (Database::isConnectionLostException($firstErr)) {
                $db = Database::reconnect();
                if ($this->injectedPdo !== null) {
                    $this->injectedPdo = $db;
                }
                $insertId = $runInsertWithMode($db);
            } else {
                // Fallback om kolumnen model_mode ännu inte migrerats i ett äldre schema
                $stmt = $db->prepare(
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
                $insertId = (int) $db->lastInsertId();
            }
        }

        return [
            'id'            => $insertId,
            'workflow_type' => $wf,
            'model_mode'    => $safeMode,
            'cost_usd'      => $normUsd,
            'cost_sek'      => $costSek,
            'fx_usd_sek'    => $fxRate,
        ];
    }
}
