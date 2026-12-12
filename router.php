<?php
declare(strict_types=1);

$host = $_SERVER['HTTP_HOST'] ?? '';
$https = secureRequest();
if (PHP_SAPI === 'cli-server' && !preg_match('/\A(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]{1,5})?\z/i', $host)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Open the project at the local address shown by its launcher.';
    return true;
}

header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
if ($https) {
    header('Strict-Transport-Security: max-age=31536000');
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
if (!is_string($path) || !str_starts_with($path, '/api/')) {
    $page = $path === '/' ? '/index.html' : $path;
    if (is_string($page) && preg_match('/\A\/[a-z][a-z-]*\.html\z/', $page) && is_file(__DIR__ . '/public' . $page)) {
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD');
            http_response_code(405);
            return true;
        }
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data:; frame-src https://maps.google.com https://www.google.com; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'");
        if ($method === 'GET') {
            readfile(__DIR__ . '/public' . $page);
        }
        return true;
    }
    return false;
}

require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/session.php';
require __DIR__ . '/app/catalog.php';
require __DIR__ . '/app/cart.php';
require __DIR__ . '/app/accounts.php';
require __DIR__ . '/app/admin.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    if ($method !== 'GET' && isset($_SERVER['HTTP_ORIGIN'])) {
        $scheme = $https ? 'https' : 'http';
        if (strcasecmp($_SERVER['HTTP_ORIGIN'], "$scheme://$host") !== 0) {
            throw new ApiError(403, 'Open the application from its own address.');
        }
    }
    try {
        $db = database();
    } catch (PDOException $error) {
        error_log($error->getMessage());
        throw new ApiError(503, 'The database is temporarily unavailable.');
    }
    if ($path === '/api/health' && $method === 'GET') {
        try {
            $db->query('SELECT id FROM products LIMIT 1');
        } catch (PDOException $error) {
            error_log($error->getMessage());
            throw new ApiError(503, 'The catalog schema is starting. Please retry.');
        }
        $response = ['database' => 'connected'];
    } else {
        startSession($db);
        if ($method !== 'GET' && !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            throw new ApiError(403, 'Your session has expired. Refresh the page and try again.');
        }
        $user = sessionUser($db);
        $route = "$method $path";
        $response = accountRoute($db, $user, $route) ?? catalogRoute($db, $route)
            ?? cartRoute($db, $user, $route) ?? adminRoute($db, $user, $route)
            ?? throw new ApiError(404, 'API route not found.');
    }
} catch (ApiError $error) {
    http_response_code($error->status);
    $response = ['error' => $error->getMessage()];
} catch (Throwable $error) {
    error_log($error->getMessage());
    http_response_code(500);
    $response = ['error' => 'The server could not complete the request.'];
}

try {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
} catch (Throwable $error) {
    error_log($error->getMessage());
    http_response_code(503);
    $response = ['error' => 'The session could not be saved. Please retry.'];
}
echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);

function secureRequest(): bool
{
    return getenv('APP_REQUIRE_HTTPS') === '1'
        || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
}
