<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Mailer;
use MinEkonomi\Core\Response;
use MinEkonomi\Core\TenantContext;
use MinEkonomi\Core\TenantGuard;

$method = Response::requireMethod(['GET', 'POST', 'DELETE']);
$ctx = TenantGuard::requireSystemAdmin(true);
$pdo = Database::connection();

if ($method === 'GET') {
    $familyFilter = isset($_GET['family_id']) && ctype_digit((string) $_GET['family_id'])
        ? (int) $_GET['family_id']
        : null;

    $sql = 'SELECT i.id, i.family_id, f.name AS family_name, i.email, i.role,
                   i.expires_at, i.accepted_at, i.revoked_at, i.created_at
            FROM invitations i
            INNER JOIN families f ON f.id = i.family_id';
    $params = [];

    if ($familyFilter !== null) {
        $sql .= ' WHERE i.family_id = :fid';
        $params[':fid'] = $familyFilter;
    }

    $sql .= ' ORDER BY i.created_at DESC LIMIT 100';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $now = time();
    $invitations = array_map(static function (array $row) use ($now): array {
        if ($row['revoked_at'] !== null) {
            $status = 'REVOKED';
        } elseif ($row['accepted_at'] !== null) {
            $status = 'ACCEPTED';
        } elseif (strtotime((string) $row['expires_at']) < $now) {
            $status = 'EXPIRED';
        } else {
            $status = 'PENDING';
        }

        return [
            'id'          => (int) $row['id'],
            'family_id'   => (int) $row['family_id'],
            'family_name' => (string) $row['family_name'],
            'email'       => (string) $row['email'],
            'role'        => (string) $row['role'],
            'status'      => $status,
            'expires_at'  => (string) $row['expires_at'],
            'accepted_at' => $row['accepted_at'] !== null ? (string) $row['accepted_at'] : null,
            'revoked_at'  => $row['revoked_at'] !== null ? (string) $row['revoked_at'] : null,
            'created_at'  => (string) $row['created_at'],
        ];
    }, $stmt->fetchAll());

    Response::ok(['invitations' => $invitations]);
}

if ($method === 'DELETE') {
    $body = Response::readJsonBody();
    $inviteId = (int) ($body['id'] ?? 0);
    if ($inviteId <= 0) {
        Response::error('Ogiltigt inbjudnings-ID.', 400, 'INVALID_INVITATION_ID');
    }

    $stmt = $pdo->prepare(
        'SELECT id, family_id, accepted_at, revoked_at FROM invitations WHERE id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $inviteId]);
    $invite = $stmt->fetch();

    if (!is_array($invite)) {
        Response::error('Inbjudan hittades inte.', 404, 'INVITATION_NOT_FOUND');
    }
    if ($invite['accepted_at'] !== null) {
        Response::error('En redan accepterad inbjudan kan inte återkallas.', 409, 'ALREADY_ACCEPTED');
    }

    $pdo->prepare('UPDATE invitations SET revoked_at = NOW() WHERE id = :id')
        ->execute([':id' => $inviteId]);

    Auth::auditLog(
        (int) $invite['family_id'],
        $ctx->userId,
        TenantContext::ROLE_SYSTEM_ADMIN,
        'SYSADMIN_INVITATION_REVOKED',
        'invitation',
        (string) $inviteId
    );

    Response::ok(['revoked' => true, 'id' => $inviteId]);
}

// POST: skapa och skicka inbjudan (standard: första FAMILY_ADMIN för en familj)
$body = Response::readJsonBody();
$familyId = (int) ($body['family_id'] ?? 0);
$email = mb_strtolower(trim((string) ($body['email'] ?? '')));
$role = strtoupper(trim((string) ($body['role'] ?? TenantContext::ROLE_FAMILY_ADMIN)));

if ($familyId <= 0) {
    Response::error('Välj en giltig familj.', 400, 'INVALID_FAMILY_ID');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    Response::error('Ange en giltig e-postadress.', 400, 'INVALID_EMAIL');
}
if (!in_array($role, [TenantContext::ROLE_FAMILY_ADMIN, TenantContext::ROLE_FAMILY_MEMBER], true)) {
    Response::error('Ogiltig familjeroll.', 400, 'INVALID_ROLE');
}

$fStmt = $pdo->prepare('SELECT id, name, is_active FROM families WHERE id = :id LIMIT 1');
$fStmt->execute([':id' => $familyId]);
$family = $fStmt->fetch();

if (!is_array($family)) {
    Response::error('Familjen hittades inte.', 404, 'FAMILY_NOT_FOUND');
}
if ((int) $family['is_active'] !== 1) {
    Response::error('Kan inte skicka inbjudan till en inaktiverad familj.', 409, 'FAMILY_INACTIVE');
}

$ttlHours = max(1, min(336, (int) Config::get('security.invitation_ttl_hours', 72)));
$rawToken = bin2hex(random_bytes(32));
$tokenHash = hash('sha256', $rawToken);
$expiresAt = date('Y-m-d H:i:s', time() + ($ttlHours * 3600));

$insert = $pdo->prepare(
    'INSERT INTO invitations (family_id, email, role, token_hash, invited_by_user_id, expires_at)
     VALUES (:fid, :email, :role, :hash, :by, :exp)'
);
$insert->execute([
    ':fid'   => $familyId,
    ':email' => $email,
    ':role'  => $role,
    ':hash'  => $tokenHash,
    ':by'    => $ctx->userId,
    ':exp'   => $expiresAt,
]);
$invitationId = (int) $pdo->lastInsertId();

$baseUrl = rtrim((string) Config::require('app.url'), '/');
$inviteUrl = $baseUrl . '/invite?token=' . urlencode($rawToken);
$roleLabel = $role === TenantContext::ROLE_FAMILY_ADMIN ? 'Familjeadministratör' : 'Familjemedlem';

try {
    $mailer = new Mailer();
    $mailer->sendInvitation($email, (string) $family['name'], $roleLabel, $inviteUrl, $ttlHours);
} catch (Throwable $e) {
    // Rulla tillbaka inbjudan om e-postleveransen misslyckades
    $pdo->prepare('DELETE FROM invitations WHERE id = :id')->execute([':id' => $invitationId]);
    Response::logError($e);
    Response::error(
        'Kunde inte skicka inbjudningsmail via SMTP. Kontrollera SMTP-inställningarna i config/.env.php.',
        502,
        'SMTP_SEND_FAILED'
    );
}

Auth::auditLog(
    $familyId,
    $ctx->userId,
    TenantContext::ROLE_SYSTEM_ADMIN,
    'SYSADMIN_INVITATION_SENT',
    'invitation',
    (string) $invitationId,
    ['role' => $role, 'email_masked' => Auth::maskEmail($email)]
);

Response::ok([
    'invitation' => [
        'id'          => $invitationId,
        'family_id'   => $familyId,
        'family_name' => (string) $family['name'],
        'email'       => $email,
        'role'        => $role,
        'status'      => 'PENDING',
        'expires_at'  => $expiresAt,
        'created_at'  => date('Y-m-d H:i:s'),
    ],
], [], 201);
