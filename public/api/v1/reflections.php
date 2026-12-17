<?php
declare(strict_types=1);
/**
 * Called by Writy's SERVER (docs/WRITY_API.md, contract v1.2). Authorization: Bearer <WAVESPACE_API_KEY>
 *
 * GET   /api/v1/reflections/{id}   "Save to Writy" import. Header X-Transfer-Token: <one-time token>
 *       200 reflection · 401 key · 403 token not for this reflection · 404 · 409 used · 410 expired
 * PATCH /api/v1/reflections/{id}   "Update in WaveSpace": PROPOSES new text; the WaveSpace owner must confirm it.
 *       Header Idempotency-Key. Body {transfer_id, title, body, expected_version, return_url?}
 *       202 {update_id, status, confirm_url, …} (200 when the same request is retried)
 *       401 key · 403 not_linked · 404 · 409 version_conflict {current_version} · 413 too_large · 422 invalid / idempotency_key_reused
 */
define('WS_NO_SESSION', true);
require_once __DIR__ . '/../_boot.php';

header('X-Content-Type-Options: nosniff');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'PATCH'], true)) {
    header('Allow: GET, PATCH');
    v1_error(405, 'method_not_allowed', 'Use GET or PATCH.');
}
api_key_auth();

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => ReflectionService::MAX_ID]]);
if ($id === false || $id === null) {
    v1_error(404, 'not_found', 'Reflection not found.');
}
try {
    if ($method === 'GET') {
        json_out(ReflectionService::fetchForWrity(db(), $id, request_header('X-Transfer-Token')));
    }
    $raw = (string) file_get_contents('php://input', false, null, 0, ReflectionService::MAX_REQUEST_BYTES + 1);
    if (strlen($raw) > ReflectionService::MAX_REQUEST_BYTES) {
        v1_error(413, 'too_large', 'Request body is larger than ' . ReflectionService::MAX_REQUEST_BYTES . ' bytes.');
    }
    $in = json_decode($raw, true);
    if (!is_array($in)) {
        v1_error(400, 'bad_request', 'Send a JSON object.');
    }
    // the owner is sent back here after deciding – only to Writy itself (no open redirect)
    $return = is_string($in['return_url'] ?? null) ? $in['return_url'] : null;
    try {
        if ($return !== null && !writy_client()->isWrityUrl($return)) {
            v1_error(422, 'invalid', 'return_url must be a page on Writy.');
        }
    } catch (WrityUnavailable $e) {
        $return = null;
    }
    $r = ReflectionService::requestUpdate(db(), $id, $in, request_header('Idempotency-Key'), $return);
    $u = $r['update'];
    json_out($u + ['confirm_url' => ws_public_url() . '/account.html?' . http_build_query(['update' => $u['update_id']])],
             $r['created'] ? 202 : 200);
} catch (ApiProblem $p) {
    v1_error($p->status, $p->errorCode, $p->getMessage(), $p->extra);
}
