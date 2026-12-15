<?php
declare(strict_types=1);
/**
 * DEMO STAND-IN for Writy's web pages – active only while WRITY_API_URL is not set.
 * Plays Writy's side of "Save to Writy" for real: the import page calls WaveSpace's
 * GET /api/v1/reflections/{id} over HTTP with the API key + one-time token, exactly like Writy will.
 *   ?page=import&transfer_id=&reflection_id=&token=&return_url=   confirm the import (POST does it)
 *   ?page=story&id=                                                 the imported story (+ publish toggle)
 */
define('WS_NO_SESSION', true);
require_once __DIR__ . '/../api/_boot.php';

function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** Only links back into WaveSpace are followed. */
function safe_return(string $url): string
{
    $home = ws_public_url() . '/account.html';
    return strpos($url, ws_public_url() . '/') === 0 ? $url : $home;
}

function page(string $title, string $body): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . h($title) . ' · Writy (demo)</title><style>'
        . ':root{--ink:#122443;--muted:#465672;--blue:#1755c7;--blue-dark:#1244a1;--line:#d6e0f0;--surface:#fff;--wash:#f3f7fd;--red:#9c2635;font:100%/1.5 "Segoe UI",system-ui,sans-serif}'
        . '*{box-sizing:border-box}body{margin:0;background:var(--wash);color:var(--ink)}a{color:var(--blue)}:focus-visible{outline:3px solid #264fc3;outline-offset:3px}'
        . '.bar{background:var(--surface);border-bottom:1px solid var(--line)}.shell{max-width:57rem;width:calc(100% - 2rem);margin-inline:auto}'
        . '.bar .shell{display:flex;justify-content:space-between;align-items:center;padding:.8rem 0}.wordmark{font-size:1.45rem;font-weight:750;color:var(--ink);text-decoration:none}'
        . '.demo{font-size:.8rem;font-weight:650;color:var(--blue-dark);background:#e8f0fd;border-radius:.35rem;padding:.15rem .5rem}'
        . 'h1{margin:clamp(1.5rem,5vw,3.5rem) 0 1rem;font-size:clamp(1.9rem,5vw,3rem);line-height:1.08;letter-spacing:-.035em}'
        . '.paper{padding:clamp(1rem,4vw,2.4rem);border:1px solid var(--line);border-radius:1.2rem;background:var(--surface);box-shadow:0 .8rem 2.5rem #20417110}'
        . '.paper h2{margin:0 0 .6rem;font-size:clamp(1.45rem,4vw,2.1rem)}.body{white-space:pre-wrap;font-size:1.07rem;line-height:1.7;overflow-wrap:anywhere}.muted{color:var(--muted)}'
        . '.actions{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:.65rem;margin:1rem 0 3rem}'
        . '.button{display:inline-flex;justify-content:center;align-items:center;min-height:2.75rem;padding:.6rem 1rem;border:1px solid var(--blue);border-radius:.55rem;background:var(--blue);color:#fff;font:inherit;font-weight:650;text-decoration:none;cursor:pointer}'
        . '.button:hover{background:var(--blue-dark)}.button-outline{background:var(--surface);color:var(--blue);border-color:var(--line)}.button-outline:hover{background:#e7effc}'
        . '.error{border-color:#e6b7bd;color:var(--red)}@media(max-width:40rem){.actions .button{flex:1 1 100%}}'
        . '</style></head><body><header class="bar"><div class="shell"><a class="wordmark" href="?page=import">Writy</a>'
        . '<span class="demo">Demo stand-in · signed in as Demo writer</span></div></header><main class="shell">' . $body . '</main></body></html>';
    exit;
}

if (!writy_is_mock()) {
    http_response_code(404);
    page('Not available', '<h1>Not available</h1><p>The Writy stand-in is switched off because the real Writy is configured.</p>');
}

$p = (string) ($_GET['page'] ?? 'import');

if ($p === 'import') {
    $q = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
    $transferId = (int) ($q['transfer_id'] ?? 0);
    $reflectionId = (int) ($q['reflection_id'] ?? 0);
    $token = (string) ($q['token'] ?? '');
    $return = safe_return((string) ($q['return_url'] ?? ''));

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Writy's SERVER fetches the reflection from WaveSpace: API key + one-time token
        try {
            $res = WrityClient::httpGet(ws_public_url() . "/api/v1/reflections/$reflectionId", [
                'Accept: application/json', 'Authorization: Bearer ' . getenv('WAVESPACE_API_KEY'), 'X-Transfer-Token: ' . $token,
            ], WrityClient::TIMEOUT);
        } catch (WrityUnavailable $e) {
            $res = ['status' => 0, 'body' => ''];
        }
        $data = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($data)) {
            $code = is_array($data) ? ($data['error']['code'] ?? '') : '';
            $msg = is_array($data) ? ($data['error']['message'] ?? '') : 'WaveSpace did not answer.';
            page('Import failed', '<h1>Import failed</h1><div class="paper error"><p><strong>WaveSpace answered HTTP ' . h($res['status']) . ' ' . h($code)
                . '</strong></p><p>' . h($msg) . '</p></div><div class="actions"><a class="button button-outline" href="' . h($return) . '">Back to WaveSpace</a></div>');
        }
        // Writy-side dedupe: one story per WaveSpace reflection
        $st = db()->prepare('INSERT INTO mock_writy_stories (transfer_id, reflection_id, title, body, beach_id)
                             VALUES (:t, :r, :ti, :b, :beach)
                             ON CONFLICT (reflection_id) DO UPDATE SET reflection_id = EXCLUDED.reflection_id RETURNING id');
        $st->execute([':t' => $data['transfer_id'] ?? $transferId, ':r' => $data['id'], ':ti' => $data['title'], ':b' => $data['body'],
                      ':beach' => $data['beach']['id'] ?? null]);
        $storyId = (int) $st->fetchColumn();
        header('Location: ?' . http_build_query(['page' => 'story', 'id' => $storyId, 'imported' => 1, 'return_url' => $return]), true, 303);
        exit;
    }

    page('Import from WaveSpace', '<h1>Import from WaveSpace</h1><div class="paper"><h2>Save your surf reflection as a private story?</h2>'
        . '<p class="muted">WaveSpace will send the title, text, date and beach of this reflection. Nothing else.</p>'
        . '<p class="muted">Transfer #' . h($transferId) . ' · reflection #' . h($reflectionId) . '</p></div>'
        . '<form method="post" class="actions"><input type="hidden" name="transfer_id" value="' . h($transferId) . '">'
        . '<input type="hidden" name="reflection_id" value="' . h($reflectionId) . '"><input type="hidden" name="token" value="' . h($token) . '">'
        . '<input type="hidden" name="return_url" value="' . h($return) . '">'
        . '<a class="button button-outline" href="' . h($return) . '">Cancel</a><button class="button" type="submit">Import as private story</button></form>');
}

if ($p === 'story') {
    $id = (int) ($_GET['id'] ?? 0);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        db()->prepare('UPDATE mock_writy_stories SET is_public = NOT is_public WHERE id = :id')->execute([':id' => $id]);
        header('Location: ?' . http_build_query(['page' => 'story', 'id' => $id, 'return_url' => $_POST['return_url'] ?? '']), true, 303);
        exit;
    }
    $st = db()->prepare('SELECT m.*, l.name AS beach FROM mock_writy_stories m LEFT JOIN locations l ON l.id = m.beach_id WHERE m.id = :id');
    $st->execute([':id' => $id]);
    $s = $st->fetch();
    if (!$s) {
        http_response_code(404);
        page('Story not found', '<h1>Story not found</h1>');
    }
    $return = safe_return((string) ($_GET['return_url'] ?? ''));
    $public = (bool) $s['is_public'];
    page($s['title'], (isset($_GET['imported']) ? '<p class="demo" style="display:inline-block;margin-top:1.5rem">Imported from WaveSpace</p>' : '')
        . '<h1>Your writing space</h1><article class="paper"><h2>' . h($s['title']) . '</h2>'
        . '<p class="muted">' . ($public ? 'Public' : 'Private') . ($s['beach'] ? ' · ' . h($s['beach']) : '') . '</p>'
        . '<div class="body">' . h($s['body']) . '</div></article>'
        . '<form method="post" class="actions"><input type="hidden" name="return_url" value="' . h($return) . '">'
        . '<a class="button button-outline" href="' . h($return) . '">Back to WaveSpace</a>'
        . '<button class="button" type="submit">' . ($public ? 'Make private' : 'Publish') . '</button></form>');
}

http_response_code(404);
page('Not found', '<h1>Not found</h1>');
