<?php
declare(strict_types=1);
/**
 * GET /api/v1/reflections/{id}   – called by Writy's SERVER during "Save to Writy" (docs/integration.md)
 *   Authorization: Bearer <WAVESPACE_API_KEY>
 *   X-Transfer-Token: <one-time token from the redirect>
 * 200 reflection JSON · 401 bad/missing key · 403 token not for this reflection · 404 not found · 409 used · 410 expired
 */
define('WS_NO_SESSION', true);
require_once __DIR__ . '/../_boot.php';

header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    v1_error(405, 'method_not_allowed', 'Use GET.');
}
api_key_auth();

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false || $id === null) {
    v1_error(404, 'not_found', 'Reflection not found.');
}
try {
    json_out(ReflectionService::fetchForWrity(db(), $id, request_header('X-Transfer-Token')));
} catch (ApiProblem $p) {
    v1_error($p->status, $p->errorCode, $p->getMessage());
}
