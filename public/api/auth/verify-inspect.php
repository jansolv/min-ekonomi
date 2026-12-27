<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Skanningsskyddad inspektion av Magic Link (v2.3.5).
 * POST /api/auth/verify-inspect.php  (JSON: { token, is_standalone, client_mode })
 * GET  /api/auth/verify-inspect.php?token=...&is_standalone=0|1
 *
 * Förbrukar ALDRIG token och skapar ALDRIG session.
 */

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;

$method = Response::requireMethod(['GET', 'POST']);

try {
    if ($method === 'GET') {
        $rawToken = trim((string) ($_GET['token'] ?? ''));
        $viewerIsStandalone = false;
        if (array_key_exists('is_standalone', $_GET)) {
            $viewerIsStandalone = filter_var($_GET['is_standalone'], FILTER_VALIDATE_BOOLEAN);
        } elseif (isset($_GET['client_mode']) && is_string($_GET['client_mode'])) {
            $viewerIsStandalone = strtolower(trim($_GET['client_mode'])) === 'pwa';
        }
    } else {
        $body = Response::readJsonBody();
        $rawToken = trim((string) ($body['token'] ?? ''));
        $viewerIsStandalone = false;
        if (array_key_exists('is_standalone', $body)) {
            $viewerIsStandalone = filter_var($body['is_standalone'], FILTER_VALIDATE_BOOLEAN);
        } elseif (isset($body['client_mode']) && is_string($body['client_mode'])) {
            $viewerIsStandalone = strtolower(trim($body['client_mode'])) === 'pwa';
        }
    }

    Response::ok(Auth::inspectMagicLink($rawToken, $viewerIsStandalone));
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 400, 'MAGIC_LINK_INSPECT_ERROR');
} catch (Throwable $e) {
    Response::handleException($e);
}
