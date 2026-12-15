#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Engångsskript för att skapa/säkerställa första SYSTEM_ADMIN-användaren.
 * Får ENDAST köras via SSH/Terminal eller cPanel Cron (aldrig via HTTP/webbanrop).
 *
 * Exempel:
 *   /usr/local/bin/php -q /home/cpaneluser/min-ekonomi/cron/bootstrap_sysadmin.php >> /home/cpaneluser/min-ekonomi/storage/logs/cron_bootstrap.log 2>&1
 *   php /home/cpaneluser/min-ekonomi/cron/bootstrap_sysadmin.php --name="Jan Administratör"
 */

if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST'])) {
    http_response_code(403);
    exit("Forbidden: Cron/CLI only.\n");
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;

$writeOut = static function (string $message): void {
    $line = sprintf("[%s] %s\n", date('Y-m-d H:i:s'), $message);
    if (defined('STDOUT')) {
        fwrite(STDOUT, $line);
    } else {
        echo $line;
    }
};

$writeErr = static function (string $message): void {
    $line = sprintf("[%s] FEL: %s\n", date('Y-m-d H:i:s'), $message);
    if (defined('STDERR')) {
        fwrite(STDERR, $line);
    } else {
        file_put_contents('php://stderr', $line);
    }
};

if (!Config::isLoaded()) {
    $writeErr('config/.env.php saknas. Kopiera config/.env.example.php först.');
    exit(1);
}

$emailArg = null;
$nameArg = 'Systemadministratör';
$cliArgs = (isset($argv) && is_array($argv)) ? array_slice($argv, 1) : [];

foreach ($cliArgs as $arg) {
    if (!is_string($arg)) {
        continue;
    }
    if (str_starts_with($arg, '--email=')) {
        $emailArg = substr($arg, 8);
    } elseif (str_starts_with($arg, '--name=')) {
        $nameArg = substr($arg, 7);
    }
}

try {
    $email = mb_strtolower(trim((string) ($emailArg ?? Config::require('app.initial_system_admin_email'))));
    $displayName = trim($nameArg) !== '' ? trim($nameArg) : 'Systemadministratör';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $writeErr('Ogiltig e-postadress för initial SYSTEM_ADMIN: ' . $email);
        exit(1);
    }

    $pdo = Database::connection();

    $stmt = $pdo->prepare('SELECT id, display_name, is_system_admin, is_active FROM users WHERE email = :email LIMIT 1');
    $stmt->execute([':email' => $email]);
    $existing = $stmt->fetch();

    if (is_array($existing)) {
        $userId = (int) $existing['id'];
        $pdo->prepare('UPDATE users SET is_system_admin = 1, is_active = 1 WHERE id = :id')
            ->execute([':id' => $userId]);
        $writeOut(sprintf('OK: Befintlig användare (%s, ID %d) är nu aktiv SYSTEM_ADMIN.', $email, $userId));
    } else {
        $pdo->prepare(
            'INSERT INTO users (email, display_name, is_system_admin, is_active)
             VALUES (:email, :name, 1, 1)'
        )->execute([
            ':email' => $email,
            ':name'  => $displayName,
        ]);
        $userId = (int) $pdo->lastInsertId();
        $writeOut(sprintf('OK: Skapade SYSTEM_ADMIN (%s, ID %d).', $email, $userId));
    }

    Auth::auditLog(null, $userId, 'SYSTEM', 'SYSTEM_ADMIN_BOOTSTRAPPED', 'user', (string) $userId);
    $loginUrl = rtrim((string) Config::get('app.url', ''), '/') . '/login';
    $writeOut('Inloggning via Magic Link klar på: ' . $loginUrl);
} catch (Throwable $e) {
    $writeErr('Bootstrap av SYSTEM_ADMIN misslyckades: ' . $e->getMessage());
    exit(1);
}
