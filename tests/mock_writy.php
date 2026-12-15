<?php
declare(strict_types=1);
/**
 * Stand-in for Writy's stories API (contract: docs/WRITY_API.md), for local demos and manual failure tests.
 *   php -S 127.0.0.1:8098 tests/mock_writy.php
 *   WRITY_STORIES_URL="http://127.0.0.1:8098/api/v1/stories" WRITY_API_KEY=dev-key php -S 127.0.0.1:8099 -t public
 * Simulate problems by adding ?mode=slow | down | html | badkey to WRITY_STORIES_URL.
 */
$mode = $_GET['mode'] ?? '';
if ($mode === 'slow') { sleep(12); }                       // longer than WaveSpace's 8 s timeout
if ($mode === 'down') { http_response_code(503); echo 'Service Unavailable'; exit; }
if ($mode === 'html') { header('Content-Type: text/html'); echo '<!doctype html><title>Writy</title>'; exit; }
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer dev-key' || $mode === 'badkey') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['code' => 'unauthorized', 'message' => 'Invalid API key']]);
    exit;
}
$stories = [
    ['id' => 101, 'title' => 'Dawn patrol at Carcavelos', 'excerpt' => 'Glassy waist-high waves and the city still asleep. Left the board in the locker and walked to work with salt in my hair.',
     'author' => ['display_name' => 'Rita S.'], 'created_at' => '2026-12-12T07:40:00Z', 'updated_at' => '2026-12-12T07:40:00Z',
     'url' => 'https://writingdemo.onrender.com/?page=story&id=101', 'beach_id' => 3],
    ['id' => 102, 'title' => 'The day Supertubos humbled me', 'body' => '<p>I paddled out thinking I was ready. <b>I was not.</b> A story about respect, fear and the long swim back.</p>',
     'author' => ['display_name' => 'João M.'], 'created_at' => '2026-12-09T16:05:00Z', 'updated_at' => '2026-12-10T10:00:00Z',
     'url' => 'https://writingdemo.onrender.com/?page=story&id=102', 'beach_id' => 2],
    ['id' => 103, 'title' => 'Learning to wait', 'excerpt' => 'Surfing taught me more about patience than any book. Notes from a winter of flat days in Ericeira.',
     'author' => ['display_name' => 'Ana P.'], 'created_at' => '2026-12-05T19:20:00Z', 'updated_at' => '2026-12-05T19:20:00Z',
     'url' => 'https://writingdemo.onrender.com/?page=story&id=103', 'beach_id' => 1],
    ['id' => 104, 'title' => 'Letter to my first longboard', 'excerpt' => 'Nine feet of yellowed foam and every mistake I ever made.',
     'author' => ['display_name' => 'Tomás R.'], 'created_at' => '2026-11-28T11:00:00Z', 'updated_at' => '2026-11-28T11:00:00Z',
     'url' => 'https://writingdemo.onrender.com/?page=story&id=104', 'beach_id' => null],
];
$limit = max(1, min(30, (int) ($_GET['limit'] ?? 12)));
header('Content-Type: application/json');
echo json_encode(['data' => array_slice($stories, 0, $limit), 'meta' => ['api_version' => '1', 'count' => min($limit, count($stories))]]);
