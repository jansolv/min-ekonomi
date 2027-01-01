<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

use Throwable;

/**
 * Enhetliga JSON-svar, HTTP-säkerhetsheaders, indataparsning och strukturerad felhantering.
 */
final class Response
{
    public static function sendSecurityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Cache-Control: no-store, no-cache, must-revalidate, private');
        header('Pragma: no-cache');
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function json(array $payload, int $status = 200): never
    {
        self::sendSecurityHeaders();
        http_response_code($status);

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        echo $encoded !== false ? $encoded : '{"ok":false,"error":{"code":"JSON_ENCODE_ERROR","message":"Kunde inte serialisera svar."}}';
        exit;
    }

    /**
     * @param array<string, mixed> $meta
     */
    public static function ok(mixed $data = null, array $meta = [], int $status = 200): never
    {
        $payload = [
            'ok'   => true,
            'data' => $data,
        ];

        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        self::json($payload, $status);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function error(
        string $message,
        int $status = 400,
        string $code = 'BAD_REQUEST',
        array $details = [],
        ?string $errorId = null
    ): never {
        $error = [
            'code'    => $code,
            'message' => $message,
        ];

        if ($errorId !== null && $errorId !== '') {
            $error['error_id'] = $errorId;
        }

        if ($details !== []) {
            $error['details'] = $details;
        }

        self::json([
            'ok'    => false,
            'error' => $error,
        ], $status);
    }

    /**
     * Validerar HTTP-metod och returnerar den i versaler.
     *
     * @param string|list<string> $allowed
     */
    public static function requireMethod(string|array $allowed): string
    {
        $methods = is_array($allowed) ? $allowed : [$allowed];
        $methods = array_map(static fn (string $m): string => strtoupper($m), $methods);
        $current = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if (!in_array($current, $methods, true)) {
            if (!headers_sent()) {
                header('Allow: ' . implode(', ', $methods));
            }
            self::error('HTTP-metoden stöds inte för denna endpoint.', 405, 'METHOD_NOT_ALLOWED');
        }

        return $current;
    }

    /**
     * Läser och dekodar JSON-kropp från inkommande HTTP-request.
     *
     * @return array<string, mixed>
     */
    public static function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            self::error('Ogiltig JSON i förfrågan.', 400, 'INVALID_JSON');
        }

        return $decoded;
    }

    /**
     * Loggar ett PII-tvättat fel och returnerar ett säkert JSON-fel utan stacktrace i produktion.
     */
    public static function handleException(Throwable $e): never
    {
        $errorId = self::logError($e);

        $details = [];
        if (Config::isLoaded() && Config::isDebug()) {
            $details = [
                'exception' => $e::class,
                'detail'    => PiiScrubber::scrubString($e->getMessage()),
                'file'      => basename($e->getFile()),
                'line'      => $e->getLine(),
            ];
        }

        self::error(
            'Ett internt serverfel uppstod. Försök igen eller kontakta administratören.',
            500,
            'INTERNAL_SERVER_ERROR',
            $details,
            $errorId
        );
    }

    public static function logError(Throwable $e, ?string $errorId = null): string
    {
        try {
            $id = ($errorId !== null && $errorId !== '')
                ? $errorId
                : ('ERR-' . bin2hex(random_bytes(4)));
        } catch (Throwable) {
            $id = 'ERR-' . substr(md5(uniqid('', true)), 0, 8);
        }

        try {
            $logsPath = Config::isLoaded()
                ? rtrim((string) Config::get('storage.logs_path', dirname(__DIR__, 2) . '/storage/logs'), '/\\')
                : dirname(__DIR__, 2) . '/storage/logs';

            if (!is_dir($logsPath)) {
                @mkdir($logsPath, 0750, true);
            }

            $htaccessPath = $logsPath . '/.htaccess';
            if (!is_file($htaccessPath)) {
                @file_put_contents($htaccessPath, "Require all denied\n", LOCK_EX);
            }

            $scrubbedMsg = PiiScrubber::scrubString($e->getMessage());
            $pdoMeta = '';
            if ($e instanceof \PDOException) {
                $sqlState = isset($e->errorInfo[0]) ? (string) $e->errorInfo[0] : (string) $e->getCode();
                $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
                $pdoMeta = sprintf(' [PDO sqlstate=%s driver_code=%d]', $sqlState, $driverCode);
            }
            $line = sprintf(
                "[%s] [%s] %s: %s%s in %s:%d\n",
                date('Y-m-d H:i:s'),
                $id,
                $e::class,
                $scrubbedMsg,
                $pdoMeta,
                basename($e->getFile()),
                $e->getLine()
            );

            @file_put_contents($logsPath . '/app_errors.log', $line, FILE_APPEND | LOCK_EX);
        } catch (Throwable) {
            // Svälj loggningsfel för att inte maskera ursprungsfelet
        }

        return $id;
    }
}
