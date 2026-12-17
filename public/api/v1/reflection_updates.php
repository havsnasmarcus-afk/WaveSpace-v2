<?php
declare(strict_types=1);
/**
 * GET /api/v1/reflection-updates/{update_id} – called by Writy's SERVER after "Update in WaveSpace".
 *   Authorization: Bearer <WAVESPACE_API_KEY>
 *   200 {update_id, reflection_id, status: awaiting_confirmation|applied|rejected|conflict|superseded|expired, …} · 401 · 404
 */
define('WS_NO_SESSION', true);
require_once __DIR__ . '/../_boot.php';

header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    v1_error(405, 'method_not_allowed', 'Use GET.');
}
api_key_auth();
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => ReflectionService::MAX_ID]]);
try {
    if (!$id) {
        throw new ApiProblem(404, 'not_found', 'Update request not found.');
    }
    json_out(ReflectionService::updateStatus(db(), $id));
} catch (ApiProblem $p) {
    v1_error($p->status, $p->errorCode, $p->getMessage(), $p->extra);
}
