<?php

declare(strict_types=1);

namespace MinEkonomi\Core;

use PDO;
use RuntimeException;

/**
 * Lösenordslös direktinloggning via Magic Link (med anti-prefetch GET-inspektion och
 * same-browser-cookie), privat sessionshantering i /storage/sessions,
 * server-side sessionstimeout (15–480 min), CSRF-token samt revisionsloggning (audit_logs).
 */
final class Auth
{
    public const MIN_IDLE_TIMEOUT = 15;
    public const MAX_IDLE_TIMEOUT = 480;
    public const LOGIN_CTX_COOKIE = 'minekonomi_login_ctx';
    public const MAGIC_LINK_RATE_WINDOW_SECONDS = 900;
    public const MAGIC_LINK_RATE_MAX_PER_EMAIL = 5;
    public const MAGIC_LINK_RATE_MAX_PER_IP = 15;

    private static bool $sessionStarted = false;

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        $forwardedProto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($forwardedProto === 'https') {
            return true;
        }

        return (bool) Config::get('security.session_cookie_secure', false);
    }

    public static function setLoginContextCookie(string $rawToken, int $ttlSeconds = 900): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie(self::LOGIN_CTX_COOKIE, $rawToken, [
            'expires'  => time() + max(60, $ttlSeconds),
            'path'     => '/',
            'domain'   => '',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function getLoginContextCookie(): ?string
    {
        $value = $_COOKIE[self::LOGIN_CTX_COOKIE] ?? null;
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        return $trimmed !== '' ? $trimmed : null;
    }

    public static function clearLoginContextCookie(): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie(self::LOGIN_CTX_COOKIE, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'domain'   => '',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function startSession(): void
    {
        if (self::$sessionStarted && session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (session_status() === PHP_SESSION_NONE) {
            $savePath = (string) Config::get('security.session_save_path', dirname(__DIR__, 2) . '/storage/sessions');
            if (!is_dir($savePath)) {
                @mkdir($savePath, 0700, true);
            }

            $cookieName = (string) Config::get('security.session_cookie_name', 'minekonomi_sid');
            $secure = (bool) Config::get('security.session_cookie_secure', true);

            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            ini_set('session.cookie_httponly', '1');
            ini_set('session.cookie_samesite', 'Lax');
            ini_set('session.gc_maxlifetime', (string) (self::MAX_IDLE_TIMEOUT * 60));

            session_save_path($savePath);
            session_name($cookieName);
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'domain'   => '',
                'secure'   => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);

            session_start();
        }

        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        self::$sessionStarted = true;
    }

    /**
     * Skapar en engångslänk (SHA-256-hashad i DB) för direktinloggning via Magic Link.
     * Sätter kortlivad HttpOnly-cookie för same-browser-detektion och tillämpar rate-limiting.
     * Returnerar alltid neutral metadata för att förhindra e-postenumerering.
     *
     * @param (callable(string, string, int): void)|null $mailSender Valfri e-postavsändare (t.ex. i CLI-tester)
     * @return array{sent: bool, ttl_minutes: int}
     */
    public static function requestMagicLink(string $email, ?callable $mailSender = null): array
    {
        $normalizedEmail = mb_strtolower(trim($email));
        $ttlMinutes = max(5, min(60, (int) Config::get('security.magic_link_ttl_minutes', 15)));
        $ttlSeconds = $ttlMinutes * 60;

        if (!filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'ttl_minutes' => $ttlMinutes];
        }

        $pdo = Database::connection();
        $nowStr = date('Y-m-d H:i:s');
        $sinceStr = date('Y-m-d H:i:s', time() - self::MAGIC_LINK_RATE_WINDOW_SECONDS);
        $clientIp = self::clientIp();

        // Rate-limiting per e-post och per IP (SQLite- & MySQL-portabel)
        $emailCountStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM login_tokens WHERE email = :email AND created_at >= :since'
        );
        $emailCountStmt->execute([
            ':email' => $normalizedEmail,
            ':since' => $sinceStr,
        ]);
        if ((int) $emailCountStmt->fetchColumn() >= self::MAGIC_LINK_RATE_MAX_PER_EMAIL) {
            throw new RuntimeException(
                'Du har begärt för många inloggningslänkar på kort tid. Vänta 15 minuter och försök igen.',
                429
            );
        }

        if ($clientIp !== null && $clientIp !== '') {
            $ipCountStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM login_tokens WHERE request_ip = :ip AND created_at >= :since'
            );
            $ipCountStmt->execute([
                ':ip'    => $clientIp,
                ':since' => $sinceStr,
            ]);
            if ((int) $ipCountStmt->fetchColumn() >= self::MAGIC_LINK_RATE_MAX_PER_IP) {
                throw new RuntimeException(
                    'Du har begärt för många inloggningslänkar på kort tid. Vänta 15 minuter och försök igen.',
                    429
                );
            }
        }

        // Sätt alltid kortlivad kontext-cookie även för okända adresser (anti-enumerering)
        $rawCtx = bin2hex(random_bytes(32));
        $challengeId = substr(hash('sha256', $rawCtx), 0, 32);
        self::setLoginContextCookie($rawCtx, $ttlSeconds);

        $stmt = $pdo->prepare('SELECT id, email, is_active FROM users WHERE email = :email LIMIT 1');
        $stmt->execute([':email' => $normalizedEmail]);
        $user = $stmt->fetch();

        if (!is_array($user) || (int) $user['is_active'] !== 1) {
            // Returnera utan att avslöja om kontot existerar
            return ['sent' => true, 'ttl_minutes' => $ttlMinutes];
        }

        $userId = (int) $user['id'];
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', time() + $ttlSeconds);

        // Städa utgångna tokens äldre än rate-limit-fönstret (bevarar rate-limit-historik)
        $pdo->prepare('DELETE FROM login_tokens WHERE expires_at < :cutoff')
            ->execute([':cutoff' => $sinceStr]);

        $insert = $pdo->prepare(
            'INSERT INTO login_tokens (user_id, email, token_hash, control_code, challenge_id, request_ip, user_agent, expires_at, created_at)
             VALUES (:user_id, :email, :token_hash, :control_code, :challenge_id, :ip, :ua, :expires_at, :created_at)'
        );
        $insert->execute([
            ':user_id'      => $userId,
            ':email'        => $normalizedEmail,
            ':token_hash'   => $tokenHash,
            ':control_code' => '00',
            ':challenge_id' => $challengeId,
            ':ip'           => $clientIp,
            ':ua'           => self::clientUserAgent(),
            ':expires_at'   => $expiresAt,
            ':created_at'   => $nowStr,
        ]);

        $baseUrl = rtrim((string) Config::require('app.url'), '/');
        $loginUrl = $baseUrl . '/login?token=' . urlencode($rawToken);

        if ($mailSender !== null) {
            $mailSender($normalizedEmail, $loginUrl, $ttlMinutes);
        } else {
            $mailer = new Mailer();
            $mailer->sendMagicLink($normalizedEmail, $loginUrl, $ttlMinutes);
        }

        self::auditLog(null, $userId, 'USER', 'AUTH_MAGIC_LINK_REQUESTED', 'user', (string) $userId, [
            'challenge_id' => $challengeId,
        ]);

        return ['sent' => true, 'ttl_minutes' => $ttlMinutes];
    }

    /**
     * Skanningsskyddad read-only-kontroll av Magic Link (förbrukar ALDRIG token).
     * Skyddar mot e-postklienters förhandsladdning / länkskannrar.
     *
     * @return array{valid: bool, status: string, message: string, same_browser: bool}
     */
    public static function inspectMagicLink(string $rawToken): array
    {
        $token = trim($rawToken);
        if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
            return [
                'valid'        => false,
                'status'       => 'invalid',
                'message'      => 'Inloggningslänken är ogiltig.',
                'same_browser' => false,
            ];
        }

        $tokenHash = hash('sha256', strtolower($token));
        $pdo = Database::connection();

        $stmt = $pdo->prepare(
            'SELECT lt.challenge_id, lt.expires_at, lt.consumed_at, u.is_active
             FROM login_tokens lt
             INNER JOIN users u ON u.id = lt.user_id
             WHERE lt.token_hash = :hash
             LIMIT 1'
        );
        $stmt->execute([':hash' => $tokenHash]);
        $row = $stmt->fetch();

        if (!is_array($row) || (int) $row['is_active'] !== 1) {
            return [
                'valid'        => false,
                'status'       => 'invalid',
                'message'      => 'Inloggningslänken är ogiltig eller kontot är inaktiverat.',
                'same_browser' => false,
            ];
        }

        if ($row['consumed_at'] !== null) {
            return [
                'valid'        => false,
                'status'       => 'consumed',
                'message'      => 'Denna inloggningslänk har redan använts.',
                'same_browser' => false,
            ];
        }

        if (strtotime((string) $row['expires_at']) < time()) {
            return [
                'valid'        => false,
                'status'       => 'expired',
                'message'      => 'Inloggningslänken har gått ut. Begär en ny länk för att logga in.',
                'same_browser' => false,
            ];
        }

        $cookieVal = self::getLoginContextCookie();
        $sameBrowser = false;
        if ($cookieVal !== null && is_string($row['challenge_id']) && strlen($row['challenge_id']) === 32) {
            $sameBrowser = hash_equals($row['challenge_id'], substr(hash('sha256', $cookieVal), 0, 32));
        }

        return [
            'valid'        => true,
            'status'       => 'pending',
            'message'      => 'Länken är giltig.',
            'same_browser' => $sameBrowser,
        ];
    }

    /**
     * Verifierar engångs Magic Link-token direkt utan kontrollkod och etablerar serververifierad session.
     */
    public static function verifyMagicLink(string $rawToken): TenantContext
    {
        $token = trim($rawToken);

        if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
            throw new RuntimeException('Ogiltig inloggningslänk.');
        }

        $tokenHash = hash('sha256', strtolower($token));
        $nowStr = date('Y-m-d H:i:s');

        $userRow = Database::transaction(static function (PDO $tx) use ($tokenHash, $nowStr): array {
            $isSqlite = $tx->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $lockClause = $isSqlite ? '' : ' FOR UPDATE';

            $stmt = $tx->prepare(
                'SELECT lt.id AS token_id, lt.user_id, lt.expires_at, lt.consumed_at,
                        u.email, u.display_name, u.is_system_admin, u.is_active, u.session_idle_timeout_minutes
                 FROM login_tokens lt
                 INNER JOIN users u ON u.id = lt.user_id
                 WHERE lt.token_hash = :hash
                 LIMIT 1' . $lockClause
            );
            $stmt->execute([':hash' => $tokenHash]);
            $row = $stmt->fetch();

            if (!is_array($row)) {
                throw new RuntimeException('Inloggningslänken är ogiltig eller har löpt ut.');
            }

            if ($row['consumed_at'] !== null) {
                throw new RuntimeException('Inloggningslänken har redan använts.');
            }

            if (strtotime((string) $row['expires_at']) < time()) {
                throw new RuntimeException('Inloggningslänken har löpt ut. Begär en ny länk.');
            }

            if ((int) $row['is_active'] !== 1) {
                throw new RuntimeException('Användarkontot är inaktiverat.');
            }

            $tx->prepare('UPDATE login_tokens SET consumed_at = :now WHERE id = :id')
                ->execute([':now' => $nowStr, ':id' => (int) $row['token_id']]);

            $tx->prepare('UPDATE users SET last_login_at = :now WHERE id = :uid')
                ->execute([':now' => $nowStr, ':uid' => (int) $row['user_id']]);

            return $row;
        });

        self::clearLoginContextCookie();
        $context = self::establishSessionForUser($userRow);

        self::auditLog(
            $context->activeFamilyId,
            $context->userId,
            $context->actorRole(),
            'AUTH_LOGIN_SUCCESS',
            'user',
            (string) $context->userId
        );

        return $context;
    }

    /**
     * Etablerar en ny serververifierad PHP-session och databasrad i user_sessions för en användare.
     *
     * @param array<string, mixed> $userRow
     */
    public static function establishSessionForUser(array $userRow, ?int $preferredFamilyId = null): TenantContext
    {
        self::startSession();
        session_regenerate_id(true);

        $userId = (int) $userRow['user_id'];
        $isSystemAdmin = (int) $userRow['is_system_admin'] === 1;
        $idleTimeout = self::clampIdleTimeout((int) ($userRow['session_idle_timeout_minutes'] ?? Config::get('security.session_idle_timeout_minutes', 120)));

        $membership = self::resolveActiveMembership($userId, $preferredFamilyId);
        $activeFamilyId = $membership !== null ? (int) $membership['family_id'] : null;
        $activeFamilyName = $membership !== null ? (string) $membership['family_name'] : null;
        $familyRole = $membership !== null ? (string) $membership['role'] : null;

        $csrfToken = bin2hex(random_bytes(32));

        $_SESSION = [
            'user_id'              => $userId,
            'is_system_admin'      => $isSystemAdmin,
            'active_family_id'     => $activeFamilyId,
            'family_role'          => $familyRole,
            'idle_timeout_minutes' => $idleTimeout,
            'csrf_token'           => $csrfToken,
            'last_activity_ts'     => time(),
        ];

        $sidHash = hash('sha256', session_id());
        $expiresAt = date('Y-m-d H:i:s', time() + ($idleTimeout * 60));

        $pdo = Database::connection();
        $nowStr = date('Y-m-d H:i:s');
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        if ($isSqlite) {
            $pdo->prepare('DELETE FROM user_sessions WHERE session_id_hash = :sid_hash')
                ->execute([':sid_hash' => $sidHash]);
            $stmt = $pdo->prepare(
                'INSERT INTO user_sessions (session_id_hash, user_id, active_family_id, ip_address, user_agent, idle_timeout_minutes, last_activity_at, expires_at, revoked_at)
                 VALUES (:sid_hash, :user_id, :family_id, :ip, :ua, :timeout, :now_ts, :expires_at, NULL)'
            );
            $stmt->execute([
                ':sid_hash'   => $sidHash,
                ':user_id'    => $userId,
                ':family_id'  => $activeFamilyId,
                ':ip'         => self::clientIp(),
                ':ua'         => self::clientUserAgent(),
                ':timeout'    => $idleTimeout,
                ':now_ts'     => $nowStr,
                ':expires_at' => $expiresAt,
            ]);
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO user_sessions (session_id_hash, user_id, active_family_id, ip_address, user_agent, idle_timeout_minutes, last_activity_at, expires_at)
                 VALUES (:sid_hash, :user_id, :family_id, :ip, :ua, :timeout, :now_ts, :expires_at)
                 ON DUPLICATE KEY UPDATE
                    active_family_id = VALUES(active_family_id),
                    idle_timeout_minutes = VALUES(idle_timeout_minutes),
                    last_activity_at = VALUES(last_activity_at),
                    expires_at = VALUES(expires_at),
                    revoked_at = NULL'
            );
            $stmt->execute([
                ':sid_hash'   => $sidHash,
                ':user_id'    => $userId,
                ':family_id'  => $activeFamilyId,
                ':ip'         => self::clientIp(),
                ':ua'         => self::clientUserAgent(),
                ':timeout'    => $idleTimeout,
                ':now_ts'     => $nowStr,
                ':expires_at' => $expiresAt,
            ]);
        }

        self::cleanupExpiredSessions($pdo);

        return new TenantContext(
            userId: $userId,
            email: (string) $userRow['email'],
            displayName: (string) ($userRow['display_name'] ?? ''),
            isSystemAdmin: $isSystemAdmin,
            activeFamilyId: $activeFamilyId,
            activeFamilyName: $activeFamilyName,
            familyRole: $familyRole,
            idleTimeoutMinutes: $idleTimeout,
            csrfToken: $csrfToken
        );
    }

    /**
     * Hämtar verifierad TenantContext från aktuell server-session (returnerar null om utloggad/utgången).
     */
    public static function currentContext(): ?TenantContext
    {
        self::startSession();

        if (empty($_SESSION['user_id'])) {
            return null;
        }

        $userId = (int) $_SESSION['user_id'];
        $sidHash = hash('sha256', session_id());
        $pdo = Database::connection();

        $stmt = $pdo->prepare(
            'SELECT s.id AS session_row_id, s.active_family_id, s.idle_timeout_minutes, s.expires_at, s.revoked_at,
                    u.email, u.display_name, u.is_system_admin, u.is_active
             FROM user_sessions s
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.session_id_hash = :sid_hash AND s.user_id = :uid
             LIMIT 1'
        );
        $stmt->execute([
            ':sid_hash' => $sidHash,
            ':uid'      => $userId,
        ]);
        $row = $stmt->fetch();

        if (!is_array($row) || $row['revoked_at'] !== null || (int) $row['is_active'] !== 1) {
            self::destroyLocalSession();
            return null;
        }

        if (strtotime((string) $row['expires_at']) < time()) {
            $pdo->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE id = :id')
                ->execute([':id' => (int) $row['session_row_id']]);
            self::destroyLocalSession();
            return null;
        }

        $idleTimeout = self::clampIdleTimeout((int) $row['idle_timeout_minutes']);
        $newExpires = date('Y-m-d H:i:s', time() + ($idleTimeout * 60));

        // Lös upp verifierat medlemskap för sessionens active_family_id (aldrig från klientparametrar)
        $activeFamilyId = $row['active_family_id'] !== null ? (int) $row['active_family_id'] : null;
        $activeFamilyName = null;
        $familyRole = null;

        if ($activeFamilyId !== null) {
            $mStmt = $pdo->prepare(
                'SELECT fm.role, f.name AS family_name
                 FROM family_memberships fm
                 INNER JOIN families f ON f.id = fm.family_id
                 WHERE fm.user_id = :uid AND fm.family_id = :fid AND fm.is_active = 1 AND f.is_active = 1
                 LIMIT 1'
            );
            $mStmt->execute([':uid' => $userId, ':fid' => $activeFamilyId]);
            $mRow = $mStmt->fetch();

            if (is_array($mRow)) {
                $familyRole = (string) $mRow['role'];
                $activeFamilyName = (string) $mRow['family_name'];
            } else {
                // Familjen har inaktiverats eller medlemskapet återkallats
                $activeFamilyId = null;
            }
        }

        // Förläng sessionens aktivitetstidpunkt
        $pdo->prepare(
            'UPDATE user_sessions
             SET last_activity_at = NOW(), expires_at = :expires_at, active_family_id = :fid
             WHERE id = :id'
        )->execute([
            ':expires_at' => $newExpires,
            ':fid'        => $activeFamilyId,
            ':id'         => (int) $row['session_row_id'],
        ]);

        $_SESSION['active_family_id'] = $activeFamilyId;
        $_SESSION['family_role'] = $familyRole;
        $_SESSION['is_system_admin'] = (int) $row['is_system_admin'] === 1;
        $_SESSION['idle_timeout_minutes'] = $idleTimeout;
        $_SESSION['last_activity_ts'] = time();

        return new TenantContext(
            userId: $userId,
            email: (string) $row['email'],
            displayName: (string) ($row['display_name'] ?? ''),
            isSystemAdmin: (int) $row['is_system_admin'] === 1,
            activeFamilyId: $activeFamilyId,
            activeFamilyName: $activeFamilyName,
            familyRole: $familyRole,
            idleTimeoutMinutes: $idleTimeout,
            csrfToken: (string) $_SESSION['csrf_token']
        );
    }

    /**
     * Uppdaterar inaktivitetstimeout (15–480 min) för inloggad användare och aktiv session.
     */
    public static function updateIdleTimeout(TenantContext $ctx, int $minutes): int
    {
        if ($minutes < self::MIN_IDLE_TIMEOUT || $minutes > self::MAX_IDLE_TIMEOUT) {
            throw new RuntimeException(sprintf(
                'Sessionstimeout måste vara mellan %d och %d minuter.',
                self::MIN_IDLE_TIMEOUT,
                self::MAX_IDLE_TIMEOUT
            ));
        }

        $pdo = Database::connection();
        $sidHash = hash('sha256', session_id());
        $newExpires = date('Y-m-d H:i:s', time() + ($minutes * 60));

        Database::transaction(static function (PDO $tx) use ($ctx, $minutes, $sidHash, $newExpires): void {
            $tx->prepare('UPDATE users SET session_idle_timeout_minutes = :m WHERE id = :uid')
                ->execute([':m' => $minutes, ':uid' => $ctx->userId]);

            $tx->prepare(
                'UPDATE user_sessions
                 SET idle_timeout_minutes = :m, expires_at = :exp
                 WHERE session_id_hash = :sid AND user_id = :uid'
            )->execute([
                ':m'   => $minutes,
                ':exp' => $newExpires,
                ':sid' => $sidHash,
                ':uid' => $ctx->userId,
            ]);
        });

        $_SESSION['idle_timeout_minutes'] = $minutes;

        self::auditLog(
            $ctx->activeFamilyId,
            $ctx->userId,
            $ctx->actorRole(),
            'AUTH_SESSION_TIMEOUT_UPDATED',
            'user',
            (string) $ctx->userId,
            ['idle_timeout_minutes' => $minutes]
        );

        return $minutes;
    }

    public static function logout(?TenantContext $ctx = null): void
    {
        self::startSession();
        $sidHash = hash('sha256', session_id());

        try {
            $pdo = Database::connection();
            $pdo->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE session_id_hash = :sid')
                ->execute([':sid' => $sidHash]);

            if ($ctx !== null) {
                self::auditLog(
                    $ctx->activeFamilyId,
                    $ctx->userId,
                    $ctx->actorRole(),
                    'AUTH_LOGOUT',
                    'user',
                    (string) $ctx->userId
                );
            }
        } catch (\Throwable) {
            // Slutför lokal sessionsradering även om DB-uppdatering misslyckas
        }

        self::destroyLocalSession();
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function auditLog(
        ?int $familyId,
        ?int $userId,
        string $actorRole,
        string $action,
        ?string $entityType = null,
        ?string $entityId = null,
        array $metadata = []
    ): void {
        try {
            $pdo = Database::connection();
            $metaJson = $metadata !== [] ? PiiScrubber::scrubToJson($metadata) : null;

            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs (family_id, user_id, actor_role, action, entity_type, entity_id, metadata_json, ip_address)
                 VALUES (:family_id, :user_id, :actor_role, :action, :entity_type, :entity_id, :meta, :ip)'
            );
            $stmt->execute([
                ':family_id'   => $familyId,
                ':user_id'     => $userId,
                ':actor_role'  => $actorRole,
                ':action'      => $action,
                ':entity_type' => $entityType,
                ':entity_id'   => $entityId,
                ':meta'        => $metaJson,
                ':ip'          => self::clientIp(),
            ]);
        } catch (\Throwable $e) {
            Response::logError($e);
        }
    }

    public static function clientIp(): ?string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return $ip !== '' ? substr($ip, 0, 45) : null;
    }

    public static function clientUserAgent(): ?string
    {
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        return $ua !== '' ? substr($ua, 0, 255) : null;
    }

    public static function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return '***';
        }
        $local = $parts[0];
        $domain = $parts[1];
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));
        return $visible . '***@' . $domain;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function resolveActiveMembership(int $userId, ?int $preferredFamilyId = null): ?array
    {
        $pdo = Database::connection();

        if ($preferredFamilyId !== null) {
            $stmt = $pdo->prepare(
                'SELECT fm.family_id, fm.role, f.name AS family_name
                 FROM family_memberships fm
                 INNER JOIN families f ON f.id = fm.family_id
                 WHERE fm.user_id = :uid AND fm.family_id = :fid AND fm.is_active = 1 AND f.is_active = 1
                 LIMIT 1'
            );
            $stmt->execute([':uid' => $userId, ':fid' => $preferredFamilyId]);
            $row = $stmt->fetch();
            if (is_array($row)) {
                return $row;
            }
        }

        $stmt = $pdo->prepare(
            'SELECT fm.family_id, fm.role, f.name AS family_name
             FROM family_memberships fm
             INNER JOIN families f ON f.id = fm.family_id
             WHERE fm.user_id = :uid AND fm.is_active = 1 AND f.is_active = 1
             ORDER BY fm.id ASC
             LIMIT 1'
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    private static function clampIdleTimeout(int $minutes): int
    {
        return max(self::MIN_IDLE_TIMEOUT, min(self::MAX_IDLE_TIMEOUT, $minutes));
    }

    private static function cleanupExpiredSessions(PDO $pdo): void
    {
        // Städa gamla utgångna/återkallade sessioner > 7 dagar med låg sannolikhet för minimal overhead
        if (random_int(1, 20) === 1) {
            $cutoff = date('Y-m-d H:i:s', time() - (7 * 86400));
            $pdo->prepare('DELETE FROM user_sessions WHERE expires_at < :cutoff')
                ->execute([':cutoff' => $cutoff]);
        }
    }

    private static function destroyLocalSession(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires'  => time() - 42000,
                    'path'     => $params['path'] ?: '/',
                    'domain'   => $params['domain'] ?: '',
                    'secure'   => (bool) $params['secure'],
                    'httponly' => (bool) $params['httponly'],
                    'samesite' => $params['samesite'] ?: 'Lax',
                ]
            );
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        self::$sessionStarted = false;
    }
}
