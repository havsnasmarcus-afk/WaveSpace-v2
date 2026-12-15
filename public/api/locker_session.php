<?php
declare(strict_types=1);
require_once __DIR__ . '/_boot.php';

// Simulated locker open/close (SPEC US8). Only the owner; repeated clicks never change the state twice.
api_method('POST');
api_csrf();
$user = api_user();
$b = json_body();
$subId = filter_var($b['subscription_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$action = (string) ($b['action'] ?? '');

try {
    if ($action === 'open') {
        $r = LockerSessionService::open(db(), $subId, (int) $user['id']);
        json_out($r + ['message' => $r['changed'] ? 'Your locker is open.' : 'Your locker was already open.']);
    }
    if ($action === 'close') {
        $r = LockerSessionService::close(db(), $subId, (int) $user['id']);
        json_out($r + ['message' => $r['changed'] ? 'Locker closed. Hope you had a great session!' : 'Your locker was already closed.']);
    }
    json_error('Unknown action.', 400);
} catch (SessionDenied $e) {
    json_error($e->getMessage(), 403);
}
