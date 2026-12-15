<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Core\TenantGuard;

$method = Response::requireMethod(['GET', 'POST', 'PATCH']);
$ctx = TenantGuard::requireSystemAdmin(true);
$pdo = Database::connection();

if ($method === 'GET') {
    $stmt = $pdo->query(
        "SELECT f.id, f.name, f.slug, f.currency, f.is_active, f.created_at,
                (SELECT COUNT(*) FROM family_memberships fm WHERE fm.family_id = f.id AND fm.is_active = 1) AS member_count,
                (SELECT COUNT(*) FROM invitations i
                 WHERE i.family_id = f.id AND i.accepted_at IS NULL AND i.revoked_at IS NULL AND i.expires_at > NOW()) AS pending_invitations,
                (SELECT COALESCE(SUM(a.cost_sek), 0.00) FROM ai_usage_logs a
                 WHERE a.family_id = f.id AND a.created_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00')) AS ai_cost_month_sek,
                (SELECT COALESCE(SUM(a.cost_usd), 0.000000) FROM ai_usage_logs a
                 WHERE a.family_id = f.id AND a.created_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00')) AS ai_cost_month_usd
         FROM families f
         ORDER BY f.is_active DESC, f.created_at DESC"
    );

    $families = array_map(static fn (array $row): array => [
        'id'                  => (int) $row['id'],
        'name'                => (string) $row['name'],
        'slug'                => (string) $row['slug'],
        'currency'            => (string) $row['currency'],
        'is_active'           => (int) $row['is_active'] === 1,
        'member_count'        => (int) $row['member_count'],
        'pending_invitations' => (int) $row['pending_invitations'],
        'ai_cost_month_sek'   => (string) $row['ai_cost_month_sek'],
        'ai_cost_month_usd'   => (string) $row['ai_cost_month_usd'],
        'created_at'          => (string) $row['created_at'],
    ], $stmt->fetchAll());

    Response::ok(['families' => $families]);
}

if ($method === 'POST') {
    $body = Response::readJsonBody();
    $name = trim((string) ($body['name'] ?? ''));

    if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
        Response::error('Familjenamn måste vara 2–120 tecken.', 400, 'INVALID_FAMILY_NAME');
    }

    $slugBase = slugifySwedish($name);
    $slug = $slugBase;
    $suffix = 2;

    $checkStmt = $pdo->prepare('SELECT id FROM families WHERE slug = :slug LIMIT 1');
    while (true) {
        $checkStmt->execute([':slug' => $slug]);
        if ($checkStmt->fetch() === false) {
            break;
        }
        $slug = $slugBase . '-' . $suffix;
        $suffix++;
    }

    $insert = $pdo->prepare(
        "INSERT INTO families (name, slug, currency, is_active, created_by_user_id)
         VALUES (:name, :slug, 'SEK', 1, :creator)"
    );
    $insert->execute([
        ':name'    => $name,
        ':slug'    => $slug,
        ':creator' => $ctx->userId,
    ]);

    $familyId = (int) $pdo->lastInsertId();

    Auth::auditLog(
        $familyId,
        $ctx->userId,
        TenantContext::ROLE_SYSTEM_ADMIN,
        'SYSADMIN_FAMILY_CREATED',
        'family',
        (string) $familyId,
        ['name' => $name, 'slug' => $slug]
    );

    Response::ok([
        'family' => [
            'id'                  => $familyId,
            'name'                => $name,
            'slug'                => $slug,
            'currency'            => 'SEK',
            'is_active'           => true,
            'member_count'        => 0,
            'pending_invitations' => 0,
            'ai_cost_month_sek'   => '0.00',
            'ai_cost_month_usd'   => '0.000000',
            'created_at'          => date('Y-m-d H:i:s'),
        ],
    ], [], 201);
}

// PATCH: aktivera/inaktivera eller byt namn på familj
$body = Response::readJsonBody();
$familyId = (int) ($body['id'] ?? 0);

if ($familyId <= 0) {
    Response::error('Ogiltigt familje-ID.', 400, 'INVALID_FAMILY_ID');
}

$existingStmt = $pdo->prepare('SELECT id, name, slug, currency, is_active, created_at FROM families WHERE id = :id LIMIT 1');
$existingStmt->execute([':id' => $familyId]);
$existing = $existingStmt->fetch();

if (!is_array($existing)) {
    Response::error('Familjen hittades inte.', 404, 'FAMILY_NOT_FOUND');
}

$newName = isset($body['name']) ? trim((string) $body['name']) : (string) $existing['name'];
if (mb_strlen($newName) < 2 || mb_strlen($newName) > 120) {
    Response::error('Familjenamn måste vara 2–120 tecken.', 400, 'INVALID_FAMILY_NAME');
}

$newActive = array_key_exists('is_active', $body) ? ((bool) $body['is_active'] ? 1 : 0) : (int) $existing['is_active'];

$pdo->prepare('UPDATE families SET name = :name, is_active = :active WHERE id = :id')
    ->execute([
        ':name'   => $newName,
        ':active' => $newActive,
        ':id'     => $familyId,
    ]);

Auth::auditLog(
    $familyId,
    $ctx->userId,
    TenantContext::ROLE_SYSTEM_ADMIN,
    'SYSADMIN_FAMILY_UPDATED',
    'family',
    (string) $familyId,
    ['name' => $newName, 'is_active' => $newActive === 1]
);

Response::ok([
    'family' => [
        'id'        => $familyId,
        'name'      => $newName,
        'slug'      => (string) $existing['slug'],
        'currency'  => (string) $existing['currency'],
        'is_active' => $newActive === 1,
    ],
]);

function slugifySwedish(string $text): string
{
    $lower = mb_strtolower($text, 'UTF-8');
    $replaced = str_replace(['å', 'ä', 'ö', 'é', 'ü'], ['a', 'a', 'o', 'e', 'u'], $lower);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $replaced) ?? 'familj';
    $slug = trim($slug, '-');
    return $slug !== '' ? substr($slug, 0, 100) : 'familj';
}
