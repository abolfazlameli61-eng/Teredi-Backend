<?php

declare(strict_types=1);

use App\Core\DiagnosticLogger;
use App\Core\Database;
use App\Core\RateLimiter;
use App\Core\Env;
use App\Core\Response;
use App\Core\Router;

require dirname(__DIR__) . '/vendor/autoload.php';
Env::load(dirname(__DIR__) . '/.env');
date_default_timezone_set(Env::get('APP_TIMEZONE', 'UTC') ?? 'UTC');

$requestId = bin2hex(random_bytes(12));
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$diagnostics = new DiagnosticLogger(
    dirname(__DIR__) . '/storage/logs',
    $requestId,
    strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
    $requestPath,
    hrtime(true),
    (int) (Env::get('DIAGNOSTICS_SLOW_REQUEST_MS', '1500') ?? '1500')
);
$diagnostics->register();

header('X-Request-Id: ' . $requestId);
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('Strict-Transport-Security: max-age=31536000');

$maintenanceMarker = dirname(__DIR__) . '/storage/browser-migrations.active';
if (is_file($maintenanceMarker)) {
    Response::error('MAINTENANCE', 'Database upgrade in progress. Please retry shortly.', 503);
    exit;
}

$origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
$allowedOrigins = array_values(array_filter(array_map(
    'trim',
    explode(',', Env::get('CORS_ALLOWED_ORIGINS', '') ?? '')
)));
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept');
    header('Access-Control-Max-Age: 600');
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'OPTIONS') {
    if ($origin === '' || !in_array($origin, $allowedOrigins, true)) {
        http_response_code(403);
        exit;
    }
    http_response_code(204);
    exit;
}

$apiPrefix = rtrim(Env::get('API_PREFIX', '/api/v1') ?? '/api/v1', '/');
if ($apiPrefix === '' || !str_starts_with($requestPath, $apiPrefix . '/') && $requestPath !== $apiPrefix) {
    Response::error('NOT_FOUND', 'Endpoint not found', 404, ['request_id' => $requestId]);
    exit;
}

$requestPath = substr($requestPath, strlen($apiPrefix)) ?: '/';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($requestPath !== '/health' && !RateLimiter::enforce(
    Database::connection(),
    $method,
    $requestPath,
    (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
    $diagnostics
)) {
    exit;
}
$router = new Router();
$registerRoutes = require dirname(__DIR__) . '/routes/api.php';
$registerRoutes($router);

try {
    $router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $requestPath);
} catch (Throwable $exception) {
    $diagnostics->logException($exception, 'UNHANDLED_API_EXCEPTION');
    Response::error('INTERNAL_ERROR', 'Internal server error', 500, ['request_id' => $requestId]);
}
