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
$pdo = Database::connection();

if ($method === 'GET') {
    $ctx = TenantGuard::requireFamilyContext(false);
    $familyId = $ctx->requireFamilyId();

    $mStmt = $pdo->prepare(
        'SELECT fm.id AS membership_id, fm.user_id, fm.role, fm.is_active, fm.joined_at,
                u.email, u.display_name, u.last_login_at
         FROM family_memberships fm
         INNER JOIN users u ON u.id = fm.user_id
         WHERE fm.family_id = :fid
         ORDER BY fm.is_active DESC, FIELD(fm.role, \'FAMILY_ADMIN\', \'FAMILY_MEMBER\'), u.display_name ASC'
    );
    $mStmt->execute([':fid' => $familyId]);

    $members = array_map(static fn (array $r): array => [
        'membership_id' => (int) $r['membership_id'],
        'user_id'       => (int) $r['user_id'],
        'email'         => (string) $r['email'],
        'display_name'  => (string) $r['display_name'],
        'role'          => (string) $r['role'],
        'is_active'     => (int) $r['is_active'] === 1,
        'joined_at'     => (string) $r['joined_at'],
        'last_login_at' => $r['last_login_at'] !== null ? (string) $r['last_login_at'] : null,
    ], $mStmt->fetchAll());

    $invitations = [];
    if ($ctx->isFamilyAdmin()) {
        $iStmt = $pdo->prepare(
            'SELECT id, email, role, expires_at, accepted_at, revoked_at, created_at
             FROM invitations
             WHERE family_id = :fid
             ORDER BY created_at DESC
             LIMIT 50'
        );
        $iStmt->execute([':fid' => $familyId]);
        $now = time();
        $invitations = array_map(static function (array $r) use ($now): array {
            if ($r['revoked_at'] !== null) {
                $status = 'REVOKED';
            } elseif ($r['accepted_at'] !== null) {
                $status = 'ACCEPTED';
            } elseif (strtotime((string) $r['expires_at']) < $now) {
                $status = 'EXPIRED';
            } else {
                $status = 'PENDING';
            }

            return [
                'id'          => (int) $r['id'],
                'email'       => (string) $r['email'],
                'role'        => (string) $r['role'],
                'status'      => $status,
                'expires_at'  => (string) $r['expires_at'],
                'accepted_at' => $r['accepted_at'] !== null ? (string) $r['accepted_at'] : null,
                'created_at'  => (string) $r['created_at'],
            ];
        }, $iStmt->fetchAll());
    }

    Response::ok([
        'family_name' => $ctx->activeFamilyName,
        'can_manage'  => $ctx->isFamilyAdmin(),
        'members'     => $members,
        'invitations' => $invitations,
    ]);
}

$ctx = TenantGuard::requireFamilyAdmin(true);
$familyId = $ctx->requireFamilyId();
$body = Response::readJsonBody();

if ($method === 'DELETE') {
    $inviteId = (int) ($body['id'] ?? 0);
    if ($inviteId <= 0) {
        Response::error('Ogiltigt inbjudnings-ID.', 400, 'INVALID_INVITATION_ID');
    }

    $stmt = $pdo->prepare('SELECT id, family_id, accepted_at FROM invitations WHERE id = :id AND family_id = :fid LIMIT 1');
    $stmt->execute([':id' => $inviteId, ':fid' => $familyId]);
    $invite = $stmt->fetch();

    if (!is_array($invite)) {
        Response::error('Inbjudan hittades inte i din familj.', 404, 'INVITATION_NOT_FOUND');
    }
    if ($invite['accepted_at'] !== null) {
        Response::error('En redan accepterad inbjudan kan inte återkallas.', 409, 'ALREADY_ACCEPTED');
    }

    $pdo->prepare('UPDATE invitations SET revoked_at = NOW() WHERE id = :id AND family_id = :fid')
        ->execute([':id' => $inviteId, ':fid' => $familyId]);

    Auth::auditLog(
        $familyId,
        $ctx->userId,
        $ctx->actorRole(),
        'FAMILY_INVITATION_REVOKED',
        'invitation',
        (string) $inviteId
    );

    Response::ok(['revoked' => true, 'id' => $inviteId]);
}

// POST: bjud in ny FAMILY_MEMBER eller FAMILY_ADMIN till den egna familjen
$email = mb_strtolower(trim((string) ($body['email'] ?? '')));
$role = strtoupper(trim((string) ($body['role'] ?? TenantContext::ROLE_FAMILY_MEMBER)));

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    Response::error('Ange en giltig e-postadress.', 400, 'INVALID_EMAIL');
}
if (!in_array($role, [TenantContext::ROLE_FAMILY_ADMIN, TenantContext::ROLE_FAMILY_MEMBER], true)) {
    Response::error('Ogiltig roll (ange FAMILY_MEMBER eller FAMILY_ADMIN).', 400, 'INVALID_ROLE');
}

// Kontrollera om användaren redan är aktiv medlem i familjen
$existingStmt = $pdo->prepare(
    'SELECT fm.id FROM family_memberships fm
     INNER JOIN users u ON u.id = fm.user_id
     WHERE fm.family_id = :fid AND u.email = :email AND fm.is_active = 1
     LIMIT 1'
);
$existingStmt->execute([':fid' => $familyId, ':email' => $email]);
if ($existingStmt->fetch() !== false) {
    Response::error('Denna e-postadress är redan medlem i familjen.', 409, 'ALREADY_MEMBER');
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
$familyName = (string) ($ctx->activeFamilyName ?? 'Familjen');

try {
    $mailer = new Mailer();
    $mailer->sendInvitation($email, $familyName, $roleLabel, $inviteUrl, $ttlHours);
} catch (Throwable $e) {
    $pdo->prepare('DELETE FROM invitations WHERE id = :id AND family_id = :fid')
        ->execute([':id' => $invitationId, ':fid' => $familyId]);
    Response::logError($e);
    Response::error('Kunde inte skicka inbjudningsmail via SMTP.', 502, 'SMTP_SEND_FAILED');
}

Auth::auditLog(
    $familyId,
    $ctx->userId,
    $ctx->actorRole(),
    'FAMILY_INVITATION_SENT',
    'invitation',
    (string) $invitationId,
    ['role' => $role, 'email_masked' => Auth::maskEmail($email)]
);

Response::ok([
    'invitation' => [
        'id'         => $invitationId,
        'email'      => $email,
        'role'       => $role,
        'status'     => 'PENDING',
        'expires_at' => $expiresAt,
        'created_at' => date('Y-m-d H:i:s'),
    ],
], [], 201);
