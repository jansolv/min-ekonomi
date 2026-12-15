<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Central bootstrap (ren PHP 8.2+, 0 vendor/-beroenden).
 */

use MinEkonomi\Core\Config;
use MinEkonomi\Core\Response;

define('MIN_EKONOMI_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    $prefix = 'MinEkonomi\\';
    $prefixLen = strlen($prefix);

    if (strncmp($prefix, $class, $prefixLen) !== 0) {
        return;
    }

    $relativeClass = substr($class, $prefixLen);
    $file = __DIR__ . '/' . str_replace('\\', '/', $relativeClass) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});

// Identifiera faktiska HTTP-anrop (cPanel Cron kan köra som cgi-fcgi utan REQUEST_METHOD/HTTP_HOST)
$isWebRequest = !empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST']);

if (!defined('MIN_EKONOMI_SKIP_ENV_LOAD') || MIN_EKONOMI_SKIP_ENV_LOAD !== true) {
    $envFile = MIN_EKONOMI_ROOT . '/config/.env.php';
    if (is_file($envFile)) {
        Config::load($envFile);
    } elseif ($isWebRequest) {
        Response::error(
            'Applikationen är inte konfigurerad ännu (config/.env.php saknas).',
            503,
            'CONFIG_MISSING'
        );
    }
}

$timezone = Config::isLoaded() ? (string) Config::get('app.timezone', 'Europe/Stockholm') : 'Europe/Stockholm';
date_default_timezone_set($timezone);

if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

if ($isWebRequest) {
    set_exception_handler(static function (Throwable $e): void {
        Response::handleException($e);
    });

    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
}
