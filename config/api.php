<?php
declare(strict_types=1);
/** Shared helpers for the JSON API (public/api/*.php). */

// Never let PHP warnings/notices leak into the JSON body (they would break the browser's JSON.parse).
ini_set('display_errors', '0');
ob_start();

// Registered BEFORE loading the rest, so even a failure while loading config comes back as clean JSON.
set_exception_handler(function (Throwable $t): void {
    error_log('WaveSpace API error: ' . get_class($t) . ': ' . (function_exists('ws_safe_log_message') ? ws_safe_log_message($t->getMessage()) : 'while loading config'));   // never request bodies
    $code  = 'server';
    $msg   = 'Something went wrong on the server. Please try again in a moment.';
    $state = (string) $t->getCode();
    if ($t instanceof DbConnectException) {
        $code = 'db_connect';
        $msg  = getenv('DATABASE_URL')
            ? 'The server cannot connect to the database. Check the DATABASE_URL environment variable (same region? internal vs external URL?).'
            : 'The server cannot connect to the database. Set DATABASE_URL (hosted) or check config/db.local.php (gnomo).';
    } elseif ($t instanceof PDOException && in_array($state, ['42P01', '42703', '3F000'], true)) {
        $code = 'db_schema';
        $msg  = 'The database tables are missing or out of date. Run schema.sql on your database.';
    }
    json_out([
        'error'  => $msg,
        'errors' => [],
        'code'   => $code,
        // Raw message only when 'debug' => true in config/db.local.php
        'detail' => (function_exists('ws_debug') && ws_debug()) ? $t->getMessage() : null,
    ], 500);
});

require_once __DIR__ . '/app.php';

function json_out(array $data, int $status = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function json_error(string $message, int $status = 400, array $errors = []): void
{
    json_out(['error' => $message, 'errors' => array_values($errors)], $status);
}

function api_method(string ...$allowed): string
{
    $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($m, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        json_error('Method not allowed.', 405);
    }
    return $m;
}

function json_body(): array
{
    static $data = null;
    if ($data === null) {
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            $data = [];
        } else {
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                json_error('Invalid JSON body.', 400);
            }
        }
    }
    return $data;
}

/**
 * State-changing requests must carry the session's CSRF token, either in the X-CSRF-Token header
 * or (fallback for servers that strip custom headers) as "csrf" in the JSON body.
 */
function api_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if ($sent === '') {
        $sent = (string) (json_body()['csrf'] ?? '');
    }
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
        json_error('Your session expired. Please reload the page and try again.', 403);
    }
}

function api_user(): array
{
    $u = current_user();
    if (!$u) {
        json_error('Please log in to continue.', 401);
    }
    return $u;
}

function api_staff(): array
{
    $u = api_user();
    if (!StaffService::isStaff($u)) {
        json_error('This area is for WaveSpace staff only.', 403);
    }
    return $u;
}

// ---------------------------------------------------------------- public server-to-server API (api/v1)

/** v1 error format: {"error": {"code": "...", "message": "..."}} */
function v1_error(int $status, string $code, string $message, array $extra = []): void
{
    json_out(['error' => ['code' => $code, 'message' => $message] + $extra], $status);
}

/** The value of a request header, also when Apache/a rewrite moved it (REDIRECT_HTTP_…). */
function request_header(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    foreach ([$key, 'REDIRECT_' . $key] as $k) {
        if (!empty($_SERVER[$k])) {
            return (string) $_SERVER[$k];
        }
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $h => $v) {
            if (strcasecmp($h, $name) === 0) {
                return (string) $v;
            }
        }
    }
    return '';
}

/** Server-to-server authentication: Authorization: Bearer <WAVESPACE_API_KEY>, compared in constant time. */
function api_key_auth(): void
{
    $expected = (string) getenv('WAVESPACE_API_KEY');
    $sent = preg_match('/^Bearer\s+(\S+)$/i', request_header('Authorization'), $m) ? $m[1] : '';
    if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
        v1_error(401, 'unauthorized', 'Missing or invalid API key.');
    }
}
