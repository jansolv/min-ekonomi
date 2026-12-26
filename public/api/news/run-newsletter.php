<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\News\NewsSweepException;
use MinEkonomi\Services\News\WeeklyNewsletterService;

Response::requireMethod('POST');

if (function_exists('set_time_limit')) {
    @set_time_limit(240);
}

$ctx = TenantGuard::requireFamilyAdmin(true);
$familyId = $ctx->requireFamilyId();
$body = Response::readJsonBody();

$previewOnly = filter_var($body['preview_only'] ?? $body['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
$sendEmail = filter_var($body['send_email'] ?? false, FILTER_VALIDATE_BOOLEAN);
$sendTestToSelf = filter_var($body['send_test_to_self'] ?? false, FILTER_VALIDATE_BOOLEAN);
$forceExtra = filter_var($body['force_extra'] ?? false, FILTER_VALIDATE_BOOLEAN);
$newsletterId = isset($body['newsletter_id']) && is_numeric($body['newsletter_id']) ? (int) $body['newsletter_id'] : 0;
$recipientUserIds = is_array($body['recipient_user_ids'] ?? null) ? $body['recipient_user_ids'] : null;

$service = new WeeklyNewsletterService();

try {
    $genResult = null;
    if ($newsletterId <= 0) {
        $genResult = $service->generateNewsletter($familyId, $ctx->userId, $forceExtra);
        $newsletterId = (int) $genResult['newsletter_id'];
    }

    $sendResult = null;
    if (!$previewOnly && ($sendEmail || $sendTestToSelf)) {
        $testAddr = $sendTestToSelf ? $ctx->email : null;
        $sendResult = $service->sendNewsletter($familyId, $newsletterId, $recipientUserIds, $testAddr);
    }

    Response::ok([
        'newsletter_id' => $newsletterId,
        'generated'     => $genResult,
        'sent'          => $sendResult,
        'preview_only'  => $previewOnly,
    ]);
} catch (NewsSweepException $e) {
    Response::error($e->getMessage(), $e->getHttpStatus(), $e->getErrorCode());
} catch (Throwable $e) {
    Response::error('Veckobrevet kunde inte genereras eller skickas: ' . $e->getMessage(), 502, 'NEWSLETTER_RUN_ERROR');
}
