<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../src/LockerService.php';
require_once __DIR__ . '/../src/StaffService.php';
require_once __DIR__ . '/../src/WrityClient.php';
require_once __DIR__ . '/../src/LockerSessionService.php';
require_once __DIR__ . '/../src/ReflectionService.php';

/**
 * Session setup for a SHARED host such as gnomo.fe.up.pt/~user/:
 *  - own cookie name + cookie path, so we never clash with other students' PHPSESSID cookies on the same domain
 *  - fall back to a writable session folder if the default one is not writable
 */
function ws_start_session(): void
{
    // Server-to-server endpoints (api/v1/*) and the Writy stand-in never use WaveSpace's login session
    if (session_status() !== PHP_SESSION_NONE || defined('WS_NO_SESSION')) {
        return;
    }
    $save = (string) session_save_path();
    if (strpos($save, ';') !== false) {
        $save = substr($save, (int) strrpos($save, ';') + 1);
    }
    if ($save === '' || !is_dir($save) || !is_writable($save)) {
        $fallback = sys_get_temp_dir() . '/wavespace_sessions';
        if (!is_dir($fallback)) {
            @mkdir($fallback, 0700, true);
        }
        if (is_dir($fallback) && is_writable($fallback)) {
            session_save_path($fallback);
        }
    }
    // api scripts live in <site>/api/, so the site base path is two levels up from the script
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/'));
    $base   = rtrim(dirname(dirname($script)), '/') . '/';
    // Behind Render's proxy HTTPS ends at the proxy, which says so in X-Forwarded-Proto
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    session_name('wavespace_sid');
    ini_set('session.use_strict_mode', '1');
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => $base,
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    } else {
        session_set_cookie_params(0, $base . '; samesite=Lax', '', $secure, true); // PHP 7.2 and older
    }
    session_start();
}
ws_start_session();

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    // A deactivated staff account is logged out on its very next request
    $st = db()->prepare('SELECT id, email, full_name, role FROM users WHERE id = :id AND active');
    $st->execute([':id' => $_SESSION['user_id']]);
    return $st->fetch() ?: null;
}

/** Public base URL of this WaveSpace site (WAVESPACE_URL, or derived from the request behind Render's proxy). */
function ws_public_url(): string
{
    $env = rtrim((string) getenv('WAVESPACE_URL'), '/');
    if ($env !== '') {
        return $env;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    // Not X-Forwarded-Host: a client could set it and make us send our API key elsewhere. Render only routes
    // requests whose Host is our own domain. Set WAVESPACE_URL on Render to remove any doubt.
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    return ($https ? 'https' : 'http') . '://' . preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', $host);
}

/** True while WRITY_API_URL is not set: the built-in stand-in under /mock-writy/ plays Writy. */
function writy_is_mock(): bool
{
    return trim((string) getenv('WRITY_API_URL')) === '';
}

/** Key WaveSpace sends to Writy. In mock mode the stand-in accepts our own incoming key. */
function writy_outgoing_key(): string
{
    return (string) (getenv('WRITY_API_KEY') ?: (writy_is_mock() ? getenv('WAVESPACE_API_KEY') : '')) ?: '';
}

function writy_client(): WrityClient
{
    $base = writy_is_mock() ? ws_public_url() . '/mock-writy' : (string) getenv('WRITY_API_URL');
    try {
        return new WrityClient($base, writy_outgoing_key(), new DbStoryCache(db()));
    } catch (InvalidArgumentException $e) {
        error_log('WaveSpace: ' . $e->getMessage());       // misconfigured: behave like "Writy unavailable", never a 500
        throw new WrityUnavailable('Writy is not configured correctly.');
    }
}
