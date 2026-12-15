<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use MinEkonomi\Core\AppVersion;
use MinEkonomi\Core\Config;
use MinEkonomi\Core\Database;
use MinEkonomi\Core\Response;

Response::requireMethod('GET');

$dbOk = Database::ping();

Response::ok([
    'status'    => $dbOk ? 'ok' : 'degraded',
    'app'       => (string) Config::get('app.name', 'Min Ekonomi'),
    'version'   => AppVersion::current(),
    'database'  => $dbOk ? 'connected' : 'unavailable',
    'timestamp' => date('c'),
], [], $dbOk ? 200 : 503);
