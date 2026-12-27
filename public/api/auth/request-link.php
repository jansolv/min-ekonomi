<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Response;

Response::requireMethod('POST');

$body = Response::readJsonBody();
$email = trim((string) ($body['email'] ?? ''));

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    Response::error('Ange en giltig e-postadress.', 400, 'INVALID_EMAIL');
}

$isStandalone = false;
if (array_key_exists('is_standalone', $body)) {
    $isStandalone = filter_var($body['is_standalone'], FILTER_VALIDATE_BOOLEAN);
} elseif (isset($body['client_mode']) && is_string($body['client_mode'])) {
    $isStandalone = strtolower(trim($body['client_mode'])) === 'pwa';
}

try {
    $result = Auth::requestMagicLink($email, null, $isStandalone);
} catch (RuntimeException $e) {
    $status = $e->getCode() === 429 ? 429 : 400;
    Response::error($e->getMessage(), $status, $status === 429 ? 'RATE_LIMITED' : 'MAGIC_LINK_ERROR');
} catch (Throwable $e) {
    Response::handleException($e);
}

Response::ok([
    'message'              => 'Om e-postadressen är registrerad har vi skickat en inloggningslänk. Kontrollera din inkorg.',
    'poll_token'           => $result['poll_token'],
    'control_code'         => $result['control_code'],
    'verification_code'    => $result['verification_code'],
    'request_device_label' => $result['request_device_label'],
    'device_name'          => $result['device_name'],
    'requested_from_pwa'   => $result['requested_from_pwa'],
    'expires_in'           => $result['expires_in'],
    'ttl_minutes'          => $result['ttl_minutes'],
]);
