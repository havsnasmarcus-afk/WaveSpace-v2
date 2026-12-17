<?php
declare(strict_types=1);
require_once __DIR__ . '/_boot.php';

// Public stories from Writy (SPEC US7), optionally about one beach. WaveSpace's server calls Writy, never the browser.
api_method('GET');
$beach = filter_var($_GET['beach_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => ReflectionService::MAX_ID]]) ?: null;

try {
    json_out(writy_client()->latest((int) ($_GET['limit'] ?? 12), $beach) + ['provider' => 'Writy', 'mock' => writy_is_mock()]);
} catch (WrityUnavailable $e) {
    json_out(['error' => 'Writy is waking up, try again in a moment.', 'errors' => [], 'code' => 'writy_unavailable'], 503);
}
