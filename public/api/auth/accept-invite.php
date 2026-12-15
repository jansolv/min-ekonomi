<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;

$method = Response::requireMethod(['GET', 'POST']);
$pdo = Database::connection();

if ($method === 'GET') {
    $token = trim((string) ($_GET['token'] ?? ''));
    if ($token === '') {
        Response::error('Inbjudningstoken saknas.', 400, 'MISSING_TOKEN');
    }

    $tokenHash = hash('sha256', $token);
    $stmt = $pdo->prepare(
        'SELECT i.id, i.family_id, i.email, i.role, i.expires_at, i.accepted_at, i.revoked_at,
                f.name AS family_name, f.is_active AS family_active,
                u.id AS existing_user_id, u.display_name AS existing_display_name
         FROM invitations i
         INNER JOIN families f ON f.id = i.family_id
         LEFT JOIN users u ON u.email = i.email
         WHERE i.token_hash = :hash
         LIMIT 1'
    );
    $stmt->execute([':hash' => $tokenHash]);
    $invite = $stmt->fetch();

    if (!is_array($invite)) {
        Response::error('Inbjudningslänken är ogiltig.', 404, 'INVITATION_NOT_FOUND');
    }
    if ($invite['revoked_at'] !== null) {
        Response::error('Denna inbjudan har återkallats.', 410, 'INVITATION_REVOKED');
    }
    if ($invite['accepted_at'] !== null) {
        Response::error('Denna inbjudan har redan accepterats. Logga in via Magic Link istället.', 410, 'INVITATION_ACCEPTED');
    }
    if (strtotime((string) $invite['expires_at']) < time()) {
        Response::error('Inbjudningslänken har löpt ut. Be administratören skicka en ny inbjudan.', 410, 'INVITATION_EXPIRED');
    }
    if ((int) $invite['family_active'] !== 1) {
        Response::error('Familjen för denna inbjudan är inaktiverad.', 403, 'FAMILY_INACTIVE');
    }

    Response::ok([
        'family_name'           => (string) $invite['family_name'],
        'role'                  => (string) $invite['role'],
        'email_masked'          => Auth::maskEmail((string) $invite['email']),
        'expires_at'            => (string) $invite['expires_at'],
        'user_exists'           => $invite['existing_user_id'] !== null,
        'existing_display_name' => (string) ($invite['existing_display_name'] ?? ''),
    ]);
}

// POST: acceptera inbjudan och starta session
$body = Response::readJsonBody();
$token = trim((string) ($body['token'] ?? ''));
$displayName = trim((string) ($body['display_name'] ?? ''));

if ($token === '') {
    Response::error('Inbjudningstoken saknas.', 400, 'MISSING_TOKEN');
}
if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 120) {
    Response::error('Ange ditt namn (2–120 tecken).', 400, 'INVALID_DISPLAY_NAME');
}

$tokenHash = hash('sha256', $token);

try {
    $result = Database::transaction(static function (PDO $tx) use ($tokenHash, $displayName): array {
        $stmt = $tx->prepare(
            'SELECT i.id AS invitation_id, i.family_id, i.email, i.role, i.expires_at, i.accepted_at, i.revoked_at,
                    f.name AS family_name, f.is_active AS family_active
             FROM invitations i
             INNER JOIN families f ON f.id = i.family_id
             WHERE i.token_hash = :hash
             LIMIT 1
             FOR UPDATE'
        );
        $stmt->execute([':hash' => $tokenHash]);
        $invite = $stmt->fetch();

        if (!is_array($invite)) {
            throw new RuntimeException('Inbjudningslänken är ogiltig.');
        }
        if ($invite['revoked_at'] !== null) {
            throw new RuntimeException('Denna inbjudan har återkallats.');
        }
        if ($invite['accepted_at'] !== null) {
            throw new RuntimeException('Denna inbjudan har redan accepterats.');
        }
        if (strtotime((string) $invite['expires_at']) < time()) {
            throw new RuntimeException('Inbjudningslänken har löpt ut.');
        }
        if ((int) $invite['family_active'] !== 1) {
            throw new RuntimeException('Familjen för denna inbjudan är inaktiverad.');
        }

        $email = mb_strtolower(trim((string) $invite['email']));
        $familyId = (int) $invite['family_id'];
        $role = (string) $invite['role'];

        $uStmt = $tx->prepare(
            'SELECT id AS user_id, email, display_name, is_system_admin, is_active, session_idle_timeout_minutes
             FROM users
             WHERE email = :email
             LIMIT 1
             FOR UPDATE'
        );
        $uStmt->execute([':email' => $email]);
        $userRow = $uStmt->fetch();

        if (is_array($userRow)) {
            if ((int) $userRow['is_active'] !== 1) {
                throw new RuntimeException('Användarkontot är inaktiverat.');
            }
            $userId = (int) $userRow['user_id'];
            if (trim((string) $userRow['display_name']) === '') {
                $tx->prepare('UPDATE users SET display_name = :name, last_login_at = NOW() WHERE id = :id')
                    ->execute([':name' => $displayName, ':id' => $userId]);
                $userRow['display_name'] = $displayName;
            } else {
                $tx->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id')
                    ->execute([':id' => $userId]);
            }
        } else {
            $tx->prepare(
                'INSERT INTO users (email, display_name, is_system_admin, is_active, last_login_at)
                 VALUES (:email, :name, 0, 1, NOW())'
            )->execute([
                ':email' => $email,
                ':name'  => $displayName,
            ]);
            $userId = (int) $tx->lastInsertId();
            $userRow = [
                'user_id'                      => $userId,
                'email'                        => $email,
                'display_name'                 => $displayName,
                'is_system_admin'              => 0,
                'is_active'                    => 1,
                'session_idle_timeout_minutes' => 120,
            ];
        }

        $tx->prepare(
            'INSERT INTO family_memberships (family_id, user_id, role, is_active, joined_at)
             VALUES (:fid, :uid, :role, 1, NOW())
             ON DUPLICATE KEY UPDATE role = VALUES(role), is_active = 1'
        )->execute([
            ':fid'  => $familyId,
            ':uid'  => $userId,
            ':role' => $role,
        ]);

        $tx->prepare(
            'UPDATE invitations
             SET accepted_at = NOW(), accepted_by_user_id = :uid
             WHERE id = :id'
        )->execute([
            ':uid' => $userId,
            ':id'  => (int) $invite['invitation_id'],
        ]);

        return [
            'user_row'      => $userRow,
            'family_id'     => $familyId,
            'invitation_id' => (int) $invite['invitation_id'],
            'role'          => $role,
        ];
    });
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 400, 'INVITATION_ACCEPT_FAILED');
}

$ctx = Auth::establishSessionForUser($result['user_row'], $result['family_id']);

Auth::auditLog(
    $result['family_id'],
    $ctx->userId,
    $result['role'],
    'INVITATION_ACCEPTED',
    'invitation',
    (string) $result['invitation_id'],
    ['role' => $result['role']]
);

Response::ok([
    'authenticated' => true,
    'user'          => $ctx->toPublicArray(),
    'csrf_token'    => $ctx->csrfToken,
]);
