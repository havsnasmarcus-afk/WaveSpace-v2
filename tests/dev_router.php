<?php
declare(strict_types=1);
/**
 * Router for PHP's built-in server: same pretty URLs as the .htaccess files on Apache/Render.
 *   PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8099 -t public tests/dev_router.php
 * (several workers: the Writy stand-in calls WaveSpace's own API over HTTP)
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$routes = [
    '#^/api/v1/reflections/(\d+)/?$#'      => ['/api/v1/reflections.php', 'id'],
    '#^/api/v1/reflection-updates/(\d+)/?$#' => ['/api/v1/reflection_updates.php', 'id'],
    '#^/mock-writy/api/v1/imports/(\d+)/?$#' => ['/mock-writy/api.php', 'id', ['route' => 'imports']],
    '#^/mock-writy/api/v1/stories/?$#'     => ['/mock-writy/api.php', null, ['route' => 'stories']],
];
foreach ($routes as $re => $target) {
    if (preg_match($re, $path, $m)) {
        if ($target[1] !== null) {
            $_GET[$target[1]] = $m[1];
        }
        $_GET += $target[2] ?? [];
        $_SERVER['SCRIPT_NAME'] = $target[0];
        chdir(dirname(__DIR__ . '/../public' . $target[0]));
        require __DIR__ . '/../public' . $target[0];
        return true;
    }
}
if ($path === '/mock-writy/' || $path === '/mock-writy') {
    $_SERVER['SCRIPT_NAME'] = '/mock-writy/index.php';
    require __DIR__ . '/../public/mock-writy/index.php';
    return true;
}
return false; // static files and other .php files: served normally
