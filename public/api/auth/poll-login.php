<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Polla status för pågående Magic Link-inloggning (Min Lista-paritet).
 * POST /api/auth/poll-login.php
 */

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;

Response::requireMethod('POST');

$body = Response::readJsonBody();
$rawPollToken = isset($body['poll_token']) && is_string($body['poll_token']) ? trim($body['poll_token']) : '';

if (!preg_match('/^[a-f0-9]{64}$/i', $rawPollToken)) {
    Response::error('Ogiltig poll-token.', 400, 'INVALID_POLL_TOKEN');
}

try {
    $result = Auth::pollMagicLinkLogin($rawPollToken);
} catch (RuntimeException $e) {
    $status = $e->getCode() === 401 ? 401 : 400;
    Response::error($e->getMessage(), $status, $status === 401 ? 'POLL_UNAUTHORIZED' : 'POLL_FAILED');
} catch (Throwable $e) {
    Response::handleException($e);
}

Response::ok($result);
