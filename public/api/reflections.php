<?php
declare(strict_types=1);
require_once __DIR__ . '/_boot.php';

/**
 * Reflections after a session (SPEC US9) – used by "My locker".
 *   save           save in WaveSpace only
 *   send_to_writy  save in WaveSpace FIRST, then create a one-time transfer and return Writy's import URL
 *   check_writy    ask Writy (server-side) whether it imported the reflection; stores the continuation link
 *   update_preview / update_decide   "Update in WaveSpace" (US10): the owner sees Writy's proposed text and applies or rejects it
 */
api_method('POST');
api_csrf();
$user = api_user();
$uid = (int) $user['id'];
$b = json_body();
$action = (string) ($b['action'] ?? '');

const WRITY_WAKING = 'Writy is waking up, try again in a moment. Your reflection is saved in WaveSpace.';

/** Ask Writy about every transfer it already received. Returns the continuation link once imported. */
function writy_check(int $uid, int $reflectionId): ?string
{
    $client = writy_client();
    foreach (ReflectionService::sentTransfers(db(), $uid, $reflectionId) as $t) {
        if ($t['writy_status'] === 'imported') {
            return $t['continue_url'] ?: $client->baseUrl();
        }
        $s = $client->importStatus((int) $t['id']);           // may throw WrityUnavailable
        // imported but no safe link: still "imported" (so no duplicate is ever created) – link to Writy's home page
        $url = $s['status'] === 'imported' ? ($s['continue_url'] ?? $client->baseUrl()) : null;
        ReflectionService::recordWrityStatus(db(), (int) $t['id'], $s['status'], $url);
        if ($url !== null) {
            return $url;
        }
    }
    return null;
}

try {
    switch ($action) {
        case 'save':
        case 'send_to_writy':
            // Already in Writy? Then the only way forward is "Continue writing in Writy" (never a second copy)
            $existing = ReflectionService::idForSession(db(), $uid, (int) ($b['session_id'] ?? 0));
            $writyDown = false;
            if ($existing !== null) {
                try {
                    $continue = writy_check($uid, $existing);
                } catch (WrityUnavailable $e) {
                    $continue = null;   // cannot ask Writy now; save() below still refuses edits of imported ones
                    $writyDown = true;  // do not wait for a second timeout below
                }
                if ($continue !== null) {
                    json_out(['message' => 'This reflection is already in Writy – continue writing it there.',
                              'reflection' => ['id' => $existing], 'continue_url' => $continue]);
                }
            }
            $r = ReflectionService::save(db(), $uid, (int) ($b['session_id'] ?? 0), (string) ($b['title'] ?? ''), (string) ($b['body'] ?? ''));
            if ($r['errors']) {
                json_error('Please fix the highlighted problems.', 422, $r['errors']);
            }
            $reflection = $r['reflection'];
            if ($action === 'save') {
                json_out(['message' => 'Reflection saved.', 'reflection' => $reflection]);
            }
            // Never create a second story in Writy: if Writy already has it, continue there instead
            try {
                if ($writyDown) {
                    throw new WrityUnavailable('Writy did not answer in time.');
                }
                $continue = writy_check($uid, $reflection['id']);
            } catch (WrityUnavailable $e) {
                json_out(['error' => WRITY_WAKING, 'errors' => [], 'code' => 'writy_unavailable', 'reflection' => $reflection], 503);
            }
            if ($continue !== null) {
                json_out(['message' => 'This reflection is already in Writy.', 'reflection' => $reflection, 'continue_url' => $continue]);
            }
            $t = ReflectionService::createTransfer(db(), $uid, $reflection['id']);
            $session = LockerSessionService::find(db(), (int) ($b['session_id'] ?? 0));   // ownership checked by save()
            $subId = $session['subscription_id'] ?? 0;
            $return = ws_public_url() . '/account.html?' . http_build_query(['sub' => $subId, 'writy' => 'check', 'reflection' => $reflection['id']]);
            json_out([
                'message'      => 'Reflection saved. Opening Writy…',
                'reflection'   => $reflection,
                'redirect_url' => writy_client()->importPageUrl($t['transfer_id'], $reflection['id'], $t['token'], $return),
            ]);
            // no break: json_out exits
        case 'check_writy':
            $continue = writy_check($uid, (int) ($b['reflection_id'] ?? 0));
            json_out(['status' => $continue !== null ? 'imported' : 'not_imported', 'continue_url' => $continue]);
            // no break
        case 'update_preview':
            json_out(ReflectionService::previewUpdate(db(), $uid, (int) ($b['update_id'] ?? 0)));
            // no break
        case 'update_decide':
            $decision = (string) ($b['decision'] ?? '');
            if (!in_array($decision, ['apply', 'reject'], true)) {
                json_error('Choose apply or reject.', 400);
            }
            $u = ReflectionService::decideUpdate(db(), $uid, (int) ($b['update_id'] ?? 0), $decision === 'apply');
            $messages = [
                'applied'    => 'Your reflection in WaveSpace now has the text from Writy.',
                'rejected'   => 'Kept your current version. Nothing was changed.',
                'conflict'   => 'Not updated: the reflection changed in WaveSpace after Writy read it. Send the update again from Writy.',
                'expired'    => 'This update request has expired. Send it again from Writy.',
                'superseded' => 'A newer update from Writy replaced this one.',
            ];
            json_out(['message' => $messages[$u['status']] ?? 'Done.', 'update' => $u, 'return_url' => $u['return_url']]);
            // no break
        default:
            json_error('Unknown action.', 400);
    }
} catch (WrityUnavailable $e) {
    json_out(['error' => WRITY_WAKING, 'errors' => [], 'code' => 'writy_unavailable'], 503);
} catch (SessionDenied $e) {
    json_error($e->getMessage(), 403);
} catch (ApiProblem $e) {
    json_error($e->getMessage(), $e->status);
}
