<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Autoloader.php';

use SMSHarbor\Server\Database\Connection;
use SMSHarbor\Server\Http\App;
use SMSHarbor\Server\Http\Request;
use SMSHarbor\Server\Http\Response;

$configPath = __DIR__ . '/../config/config.php';
if (!is_file($configPath)) {
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if (strpos($uri, '/api/') !== false) {
        Response::error(503, 'NOT_INSTALLED', 'SMSHarbor is not configured yet. Run install.php.');
        exit;
    }
    header('Location: install.php');
    exit;
}

$config = require $configPath;
$req = Request::fromGlobals();

if ($req->path === '/assets/dashboard.css') {
    header('Content-Type: text/css; charset=utf-8');
    readfile(__DIR__ . '/../../web-dashboard/assets/dashboard.css');
    exit;
}
if ($req->path === '/assets/dashboard.js') {
    header('Content-Type: application/javascript; charset=utf-8');
    readfile(__DIR__ . '/../../web-dashboard/assets/dashboard.js');
    exit;
}
if ($req->path === '/assets/qrcode.js') {
    header('Content-Type: application/javascript; charset=utf-8');
    readfile(__DIR__ . '/../../web-dashboard/assets/qrcode.js');
    exit;
}
if ($req->path === '/assets/fonts/Vazirmatn.woff2') {
    header('Content-Type: font/woff2');
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile(__DIR__ . '/../../web-dashboard/assets/fonts/Vazirmatn.woff2');
    exit;
}
if ($req->path === '/assets/icon.svg') {
    header('Content-Type: image/svg+xml; charset=utf-8');
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile(__DIR__ . '/../../web-dashboard/assets/icon.svg');
    exit;
}

if (strpos($req->path, '/api/v1') === 0) {
    try {
        $pdo = Connection::make($config['db']);
        $app = new App($pdo, $config);
        $app->handle($req);
    } catch (\Throwable $e) {
        Response::error(500, 'INTERNAL_ERROR', 'An internal server error occurred');
    }
    exit;
}

// Serve Web Dashboard
$pdo = Connection::make($config['db']);
require __DIR__ . '/../../web-dashboard/index.php';
