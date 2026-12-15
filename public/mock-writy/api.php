<?php
declare(strict_types=1);
/**
 * DEMO STAND-IN for Writy's REST API – active only while WRITY_API_URL is not set.
 * Implements exactly what WaveSpace expects from the real Writy (docs/integration.md):
 *   GET /mock-writy/api/v1/imports/{transfer_id}   → import status + continuation link
 *   GET /mock-writy/api/v1/stories?limit=&beach_id= → previews of WaveSpace-origin stories that are published
 *                                                     AND shared on WaveSpace by their author (consent)
 */
define('WS_NO_SESSION', true);
require_once __DIR__ . '/../api/_boot.php';

if (!writy_is_mock()) {
    v1_error(404, 'not_found', 'The Writy stand-in is switched off because the real Writy is configured.');
}
$expected = writy_outgoing_key();
$sent = preg_match('/^Bearer\s+(\S+)$/i', request_header('Authorization'), $m) ? $m[1] : '';
if ($expected === '' || !hash_equals($expected, $sent)) {
    v1_error(401, 'unauthorized', 'Missing or invalid API key.');
}

$route = (string) ($_GET['route'] ?? '');
$base  = ws_public_url() . '/mock-writy';

if ($route === 'imports') {
    // any transfer that led to the story (a retry with a fresh token maps to the same story)
    $st = db()->prepare('SELECT story_id FROM mock_writy_transfers WHERE transfer_id = :t');
    $st->execute([':t' => (int) ($_GET['id'] ?? 0)]);
    $storyId = $st->fetchColumn();
    if ($storyId === false) {
        v1_error(404, 'not_found', 'No import for this transfer.');
    }
    json_out(['transfer_id' => (int) $_GET['id'], 'status' => 'imported', 'story_id' => (int) $storyId,
              'continue_url' => "$base/?page=story&id=$storyId"]);
}

if ($route === 'stories') {
    $limit = max(1, min(30, (int) ($_GET['limit'] ?? 12)));
    $beach = (int) ($_GET['beach_id'] ?? 0);
    $st = db()->prepare("SELECT id, title, body, author, beach_id,
                                to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                                to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS updated_at
                         FROM mock_writy_stories
                         WHERE origin = 'wavespace' AND published AND share_on_wavespace AND (:b = 0 OR beach_id = :b2)
                         ORDER BY created_at DESC, id DESC LIMIT :l");
    $st->bindValue(':b', $beach, PDO::PARAM_INT);
    $st->bindValue(':b2', $beach, PDO::PARAM_INT);
    $st->bindValue(':l', $limit, PDO::PARAM_INT);
    $st->execute();
    $data = array_map(static fn(array $s): array => [
        'id' => (int) $s['id'], 'title' => $s['title'], 'excerpt' => mb_substr($s['body'], 0, 280),  // never the full body
        'author' => ['name' => $s['author']], 'created_at' => $s['created_at'], 'updated_at' => $s['updated_at'],
        'url' => "$base/?page=story&id={$s['id']}", 'beach_id' => $s['beach_id'] === null ? null : (int) $s['beach_id'],
    ], $st->fetchAll());
    json_out(['data' => $data, 'meta' => ['api_version' => '1', 'count' => count($data), 'mock' => true]]);
}

v1_error(404, 'not_found', 'Unknown endpoint.');
