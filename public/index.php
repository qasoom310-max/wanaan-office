<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Several offices share one address (owner, 2026-12-10): office.wanaan-bh.com is Wanaan's,
// office.wanaan-bh.com/kaleem is Kaleem's, reached through a link named "kaleem" in the
// first office's public folder. Tell this office it lives under /kaleem, so its pages,
// links and forms stay inside it.
// It is the office when the link named by the address's first part leads to this folder.
$mount = explode('/', ltrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/'))[0];
if (preg_match('/^[a-z0-9-]+$/', $mount) === 1 && isset($_SERVER['DOCUMENT_ROOT'])
    && realpath($_SERVER['DOCUMENT_ROOT'].'/public/'.$mount) === realpath(__DIR__)) {
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/'.$mount.'/index.php';
}
unset($mount);

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
