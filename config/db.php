<?php
declare(strict_types=1);

/** Thrown when PHP cannot open the PostgreSQL connection (wrong host/user/password, server unreachable, driver missing). */
final class DbConnectException extends RuntimeException
{
}

/**
 * Database configuration (PostgreSQL via PDO).
 * Real credentials live in config/db.local.php (copy db.local.example.php). Never share that file.
 * Fallbacks for local development: env vars WS_DB_DSN / WS_DB_USER / WS_DB_PASS.
 *
 * 'schema'  tables live in their own schema so they cannot clash with other tables in a shared database.
 *           Use '' to skip and use your account's default schema instead.
 * 'debug'   true = API errors also include the raw database message (handy while setting up; switch off afterwards).
 */
function ws_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = [
            'dsn'    => getenv('WS_DB_DSN') ?: 'pgsql:host=localhost;port=5432;dbname=wavespace',
            'user'   => getenv('WS_DB_USER') ?: (getenv('USER') ?: 'postgres'),
            'pass'   => getenv('WS_DB_PASS') ?: '',
            'schema' => 'wavespace',
            'debug'  => false,
        ];
        // Hosted (Render etc.): one DATABASE_URL like postgresql://user:pass@host:5432/dbname
        $url = getenv('DATABASE_URL');
        if (getenv('WS_DB_DSN') === false && $url) {
            $cfg = array_merge($cfg, ws_parse_database_url($url));
        }
        $local = __DIR__ . '/db.local.php';
        // When WS_DB_DSN or DATABASE_URL is set, the env vars win: tests and hosted deploys never read db.local.php.
        if (getenv('WS_DB_DSN') === false && !$url && is_file($local)) {
            $over = require $local;
            if (is_array($over)) {
                $cfg = array_merge($cfg, $over);
            }
        }
    }
    return $cfg;
}

/** Turns postgresql://user:pass@host:port/db?sslmode=require into PDO settings. */
function ws_parse_database_url(string $url): array
{
    $p = parse_url($url);
    if ($p === false || !isset($p['host'], $p['path']) || !in_array($p['scheme'] ?? '', ['postgres', 'postgresql'], true)) {
        throw new RuntimeException('DATABASE_URL is not a valid postgres:// URL.');
    }
    parse_str($p['query'] ?? '', $q);
    $dsn = 'pgsql:host=' . $p['host'] . ';port=' . ($p['port'] ?? 5432) . ';dbname=' . ltrim($p['path'], '/');
    // External hostnames (contain a dot) need TLS; Render's internal hostnames do not
    $ssl = $q['sslmode'] ?? (strpos($p['host'], '.') !== false ? 'require' : '');
    if ($ssl !== '') {
        $dsn .= ';sslmode=' . $ssl;
    }
    return ['dsn' => $dsn, 'user' => rawurldecode($p['user'] ?? ''), 'pass' => rawurldecode($p['pass'] ?? '')];
}

/**
 * Error text that is safe for the server log: never user content.
 * PostgreSQL adds "DETAIL: Failing row contains (…)" / "Key (…)=(…)" with the row's values (which could be a
 * reflection or a proposal from Writy), so everything from DETAIL on is dropped, and the line is capped.
 */
function ws_safe_log_message(string $message): string
{
    $message = preg_replace('/\s*(DETAIL|HINT|CONTEXT):.*$/s', '', $message) ?? '';
    $message = preg_replace('/\s+/', ' ', $message) ?? '';
    return mb_substr(trim($message), 0, 300);
}

function ws_debug(): bool
{
    return (bool) (ws_config()['debug'] ?? false);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $cfg    = ws_config();
    $schema = (string) ($cfg['schema'] ?? '');
    if ($schema !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema)) {
        throw new RuntimeException('Invalid schema name in db config.');
    }
    if (!extension_loaded('pdo_pgsql')) {
        throw new DbConnectException('The PHP extension pdo_pgsql is not available on this server.');
    }
    $dsn = (string) $cfg['dsn'];
    if (stripos($dsn, 'connect_timeout') === false) {
        $dsn .= ';connect_timeout=8'; // fail fast instead of hanging when the server is unreachable
    }
    try {
        $conn = new PDO($dsn, (string) $cfg['user'], (string) $cfg['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        throw new DbConnectException($e->getMessage(), 0, $e);
    }
    if ($schema !== '') {
        // Only our own schema: never fall back to "public", which is shared with other users on a school server
        $conn->exec('SET search_path TO ' . $schema);
    }
    $pdo = $conn;
    return $pdo;
}
