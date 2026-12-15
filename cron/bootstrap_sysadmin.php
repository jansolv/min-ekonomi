#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Engångsskript för att skapa/säkerställa första SYSTEM_ADMIN-användaren.
 * Får ENDAST köras via CLI (SSH/Terminal i Miss Hosting cPanel).
 *
 * Exempel:
 *   php cron/bootstrap_sysadmin.php
 *   php cron/bootstrap_sysadmin.php --name="Jan Administratör"
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use MinEkonomi\Core\Auth;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;

if (!Config::isLoaded()) {
    fwrite(STDERR, "FEL: config/.env.php saknas. Kopiera config/.env.example.php först.\n");
    exit(1);
}

$emailArg = null;
$nameArg = 'Systemadministratör';

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--email=')) {
        $emailArg = substr($arg, 8);
    } elseif (str_starts_with($arg, '--name=')) {
        $nameArg = substr($arg, 7);
    }
}

$email = mb_strtolower(trim((string) ($emailArg ?? Config::require('app.initial_system_admin_email'))));
$displayName = trim($nameArg) !== '' ? trim($nameArg) : 'Systemadministratör';

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "FEL: Ogiltig e-postadress för initial SYSTEM_ADMIN: {$email}\n");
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
    echo "OK: Befintlig användare ({$email}, ID {$userId}) är nu aktiv SYSTEM_ADMIN.\n";
} else {
    $pdo->prepare(
        'INSERT INTO users (email, display_name, is_system_admin, is_active)
         VALUES (:email, :name, 1, 1)'
    )->execute([
        ':email' => $email,
        ':name'  => $displayName,
    ]);
    $userId = (int) $pdo->lastInsertId();
    echo "OK: Skapade SYSTEM_ADMIN ({$email}, ID {$userId}).\n";
}

Auth::auditLog(null, $userId, 'SYSTEM', 'SYSTEM_ADMIN_BOOTSTRAPPED', 'user', (string) $userId);
echo "Du kan nu logga in via Magic Link på " . rtrim((string) Config::get('app.url', ''), '/') . "/login\n";
