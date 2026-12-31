<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantGuard;
use MinEkonomi\Services\Budget\CategoryService;

Response::requireMethod('POST');
$ctx = TenantGuard::requireFamilyAdmin(true);
$body = Response::readJsonBody();

$type = strtolower(trim((string) ($body['type'] ?? '')));
$orderedIds = $body['ordered_ids'] ?? null;
$rawGroupId = $body['group_id'] ?? $body['category_group_id'] ?? null;
$groupId = ($rawGroupId !== null && $rawGroupId !== '' && ctype_digit((string) $rawGroupId))
    ? (int) $rawGroupId
    : null;

if (!is_array($orderedIds)) {
    Response::error('Fältet ordered_ids måste vara en lista med ID:n.', 400, 'VALIDATION_ERROR');
}

try {
    $service = new CategoryService();
    $result = $service->reorder($ctx, $type, $orderedIds, $groupId);
    Response::ok($result);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400, 'VALIDATION_ERROR');
} catch (RuntimeException $e) {
    $status = $e->getCode() === 403 ? 403 : 404;
    Response::error($e->getMessage(), $status, 'CATEGORY_REORDER_ERROR');
}
