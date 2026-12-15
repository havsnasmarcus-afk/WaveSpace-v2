<?php
declare(strict_types=1);
require_once __DIR__ . '/_boot.php';

// Stories from Writy (SPEC US7). Public read: no login needed. WaveSpace calls Writy server-to-server.
api_method('GET');

$client = WrityClient::fromEnv();
if ($client === null) {
    json_out(['error' => 'Stories from Writy are not connected yet.', 'errors' => [], 'code' => 'writy_unconfigured'], 503);
}

try {
    json_out($client->latest((int) ($_GET['limit'] ?? 12)) + ['provider' => 'Writy']);
} catch (WrityUnavailable $e) {
    json_out(['error' => 'Writy is not answering right now. ' . $e->getMessage(), 'errors' => [], 'code' => 'writy_unavailable'], 503);
}
