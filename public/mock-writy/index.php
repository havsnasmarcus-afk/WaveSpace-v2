<?php
declare(strict_types=1);
/**
 * DEMO STAND-IN for Writy's web pages – active only while WRITY_API_URL is not set.
 * It plays Writy's side of contract v1.1 (docs/WRITY_API.md) for real, over HTTP, so it doubles as a
 * reference implementation for the Writy team:
 *   ?page=import&transfer_id=&reflection_id=&token=&return_url=
 *        token is moved into the session at once and the URL is cleaned (no token in history/logs/referrers),
 *        the user confirms, Writy's SERVER fetches GET /api/v1/reflections/{id}, a private story is saved
 *        (one per reflection), then the user chooses: continue writing here, or back to WaveSpace.
 *   ?page=story&id=   the story: edit, publish, share a preview on WaveSpace (consent), "Update in WaveSpace".
 */
define('WS_NO_SESSION', true);
require_once __DIR__ . '/../api/_boot.php';

const IMPORT_INTENT_MAX = 30 * 60;   // same as WaveSpace's token lifetime

function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** Only links back into WaveSpace are followed (fixed destination, no open redirect). */
function safe_return(string $url): string
{
    $home = ws_public_url() . '/account.html';
    return strpos($url, ws_public_url() . '/') === 0 ? $url : $home;
}

function demo_session(): void
{
    $https = strpos(ws_public_url(), 'https://') === 0;
    session_name('writy_demo');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/mock-writy/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    $save = (string) session_save_path();
    if ($save === '' || !is_writable($save)) {
        session_save_path(sys_get_temp_dir());
    }
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function check_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        page('Expired', '<h1>Page expired</h1><p>Please go back and try again.</p>');
    }
}

function go(array $query): void
{
    header('Location: ?' . http_build_query($query), true, 303);
    exit;
}

/** Writy's server calling WaveSpace (key for calls TO WaveSpace = WAVESPACE_API_KEY). */
function call_wavespace(string $method, string $path, array $headers = [], ?array $json = null): array
{
    $headers = array_merge(['Accept: application/json', 'Authorization: Bearer ' . getenv('WAVESPACE_API_KEY')], $headers);
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $json === null ? '' : json_encode($json),
        'timeout' => WrityClient::TIMEOUT, 'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    $body = @file_get_contents(ws_public_url() . $path, false, $ctx, 0, WrityClient::MAX_BYTES);
    // PHP 8.4+: http_get_last_response_headers(). PHP 8.3 (Render) only fills $http_response_header when the
    // variable is written in the function itself – get_defined_vars() does NOT see it there.
    $hdrs = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    $status = 0;
    foreach ($hdrs as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return ['status' => $body === false ? 0 : $status, 'data' => json_decode((string) $body, true)];
}

function page(string $title, string $body): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="referrer" content="no-referrer"><title>' . h($title) . ' · Writy (demo)</title><style>'
        . ':root{--ink:#122443;--muted:#465672;--blue:#1755c7;--blue-dark:#1244a1;--line:#d6e0f0;--surface:#fff;--wash:#f3f7fd;--red:#9c2635;font:100%/1.5 "Segoe UI",system-ui,sans-serif}'
        . '*{box-sizing:border-box}body{margin:0;background:var(--wash);color:var(--ink)}a{color:var(--blue)}:focus-visible{outline:3px solid #264fc3;outline-offset:3px}'
        . '.bar{background:var(--surface);border-bottom:1px solid var(--line)}.shell{max-width:57rem;width:calc(100% - 2rem);margin-inline:auto}'
        . '.bar .shell{display:flex;justify-content:space-between;align-items:center;gap:.5rem;padding:.8rem 0}.wordmark{font-size:1.45rem;font-weight:750;color:var(--ink);text-decoration:none}'
        . '.demo{font-size:.8rem;font-weight:650;color:var(--blue-dark);background:#e8f0fd;border-radius:.35rem;padding:.15rem .5rem}'
        . 'h1{margin:clamp(1.5rem,5vw,3.5rem) 0 1rem;font-size:clamp(1.9rem,5vw,3rem);line-height:1.08;letter-spacing:-.035em}'
        . '.paper{display:grid;gap:.55rem;padding:clamp(1rem,4vw,2.4rem);border:1px solid var(--line);border-radius:1.2rem;background:var(--surface);box-shadow:0 .8rem 2.5rem #20417110;margin-bottom:1rem}'
        . '.paper h2{margin:0 0 .3rem;font-size:clamp(1.3rem,4vw,1.9rem)}.muted{color:var(--muted)}label{color:var(--muted);font-weight:650;font-size:.9rem}'
        . '.title{width:100%;border:0;border-bottom:1px solid var(--line);padding:.35rem 0 .6rem;font:inherit;font-size:clamp(1.45rem,4vw,2.25rem);font-weight:700;color:var(--ink)}'
        . 'textarea{width:100%;min-height:15rem;border:0;resize:vertical;font:inherit;font-size:1.07rem;line-height:1.7;color:var(--ink)}'
        . '.actions{display:flex;flex-wrap:wrap;justify-content:flex-end;align-items:center;gap:.65rem;margin:.6rem 0 1rem}'
        . '.button{display:inline-flex;justify-content:center;align-items:center;min-height:2.75rem;padding:.6rem 1rem;border:1px solid var(--blue);border-radius:.55rem;background:var(--blue);color:#fff;font:inherit;font-weight:650;text-decoration:none;cursor:pointer}'
        . '.button:hover{background:var(--blue-dark)}.button-outline{background:var(--surface);color:var(--blue);border-color:var(--line)}.button-outline:hover{background:#e7effc}'
        . '.note{border:1px solid var(--line);background:#fff;border-radius:.8rem;padding:.8rem 1rem;margin:1rem 0}.note.ok{border-color:#b9d7c2;background:#eef8f1}.note.bad{border-color:#e6b7bd;color:var(--red)}'
        . 'button:disabled{opacity:.55;cursor:not-allowed}'
        . '@media(max-width:40rem){.actions .button{flex:1 1 100%}}'
        . '</style></head><body><header class="bar"><div class="shell"><a class="wordmark" href="?page=story">Writy</a>'
        . '<span class="demo">Demo stand-in · signed in as Demo writer</span></div></header><main class="shell">' . $body . '</main></body></html>';
    exit;
}

if (!writy_is_mock()) {
    http_response_code(404);
    page('Not available', '<h1>Not available</h1><p>The Writy stand-in is switched off because the real Writy is configured.</p>');
}
demo_session();
$p = (string) ($_GET['page'] ?? 'import');

// ================================================================== import ("Save to Writy")
if ($p === 'import') {
    // 1. arrive with the token in the URL → keep it in the session only and clean the URL straight away
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['token'])) {
        $_SESSION['import'] = [
            'transfer_id'   => (int) ($_GET['transfer_id'] ?? 0),
            'reflection_id' => (int) ($_GET['reflection_id'] ?? 0),
            'token'         => (string) $_GET['token'],
            'return_url'    => safe_return((string) ($_GET['return_url'] ?? '')),
            'at'            => time(),
        ];
        go(['page' => 'import']);
    }
    $in = $_SESSION['import'] ?? null;
    if (!$in || time() - $in['at'] > IMPORT_INTENT_MAX) {
        unset($_SESSION['import']);
        page('Import', '<h1>Nothing to import</h1><div class="note">This import link has expired or was already used. '
            . 'Your reflection is still saved in WaveSpace – click "Save to Writy" there again.</div>'
            . '<div class="actions"><a class="button" href="' . h(ws_public_url() . '/account.html') . '">Back to WaveSpace</a></div>');
    }
    $return = $in['return_url'];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        if (($_POST['do'] ?? '') === 'cancel') {
            unset($_SESSION['import']);
            header('Location: ' . $return, true, 303);
            exit;
        }
        // 2. Writy's SERVER fetches the reflection: API key + one-time token (header, never a URL)
        $res = call_wavespace('GET', '/api/v1/reflections/' . $in['reflection_id'], ['X-Transfer-Token: ' . $in['token']]);
        $d = $res['data'];
        $valid = $res['status'] === 200 && is_array($d) && (int) ($d['id'] ?? 0) === $in['reflection_id']
            && (int) ($d['transfer_id'] ?? 0) === $in['transfer_id'] && is_string($d['title'] ?? null) && is_string($d['body'] ?? null);
        $pdo = db();
        $existing = $pdo->prepare('SELECT id FROM mock_writy_stories WHERE reflection_id = :r');
        $existing->execute([':r' => $in['reflection_id']]);
        $storyId = $existing->fetchColumn();

        if (!$valid) {
            $code = is_array($d) ? (string) ($d['error']['code'] ?? '') : '';
            if ($code === 'token_used' && $storyId !== false) {    // answer was lost the first time, story exists: fine
                unset($_SESSION['import']);
                go(['page' => 'story', 'id' => $storyId, 'imported' => 1]);
            }
            // contract v1.1: never retry with this token – it may already be used. The user starts a FRESH transfer.
            unset($_SESSION['import']);
            $msg = [
                'token_expired' => 'This link has expired.',
                'token_used'    => 'This link was already used.',
            ][$code] ?? ($res['status'] === 0 ? 'WaveSpace did not answer in time.' : 'Could not import from WaveSpace right now.');
            page('Import failed', '<h1>Import failed</h1><div class="note bad"><p><strong>' . h($msg) . '</strong></p>'
                . '<p>Your reflection is still saved in WaveSpace. Go back and click <strong>Save to Writy</strong> again to start a fresh transfer.</p>'
                . '<p class="muted">WaveSpace answered HTTP ' . h($res['status']) . ' ' . h($code) . '</p></div>'
                . '<div class="actions"><a class="button" href="' . h($return) . '">Back to WaveSpace</a></div>');
        }
        // 3. story + provenance + transfer mapping in ONE transaction; one story per reflection (dedupe)
        $pdo->beginTransaction();
        if ($storyId === false) {
            $st = $pdo->prepare("INSERT INTO mock_writy_stories (transfer_id, reflection_id, title, body, beach_id, origin,
                                        published, share_on_wavespace, wavespace_version, original_created_at)
                                 VALUES (:t, :r, :ti, :b, :beach, 'wavespace', FALSE, FALSE, :v, :c)
                                 ON CONFLICT (reflection_id) DO UPDATE SET reflection_id = EXCLUDED.reflection_id RETURNING id");
            $st->execute([':t' => $d['transfer_id'], ':r' => $d['id'], ':ti' => mb_substr($d['title'], 0, 200), ':b' => $d['body'],
                          ':beach' => $d['beach']['id'] ?? null, ':v' => $d['version'] ?? 1, ':c' => $d['created_at'] ?? null]);
            $storyId = $st->fetchColumn();
        }
        $pdo->prepare('INSERT INTO mock_writy_transfers (transfer_id, story_id) VALUES (:t, :s) ON CONFLICT (transfer_id) DO NOTHING')
            ->execute([':t' => $d['transfer_id'], ':s' => $storyId]);
        $pdo->commit();
        unset($_SESSION['import']);
        $_SESSION['return_url'] = $return;
        go(['page' => 'story', 'id' => $storyId, 'imported' => 1]);
    }

    page('Import from WaveSpace', '<h1>Import from WaveSpace</h1><div class="paper"><h2>Save your surf reflection as a private story?</h2>'
        . '<p class="muted">WaveSpace will send the title, text, date and beach of this reflection. Nothing else. '
        . 'It stays private until you choose to publish it.</p>'
        . '<p class="muted">Transfer #' . h($in['transfer_id']) . ' · reflection #' . h($in['reflection_id']) . '</p></div>'
        . '<form method="post" class="actions">' . csrf_field()
        . '<button class="button button-outline" name="do" value="cancel">Cancel</button>'
        . '<button class="button" name="do" value="import">Import as private story</button></form>');
}

// ================================================================== story
if ($p === 'story') {
    $pdo = db();
    $id = (int) ($_GET['id'] ?? 0);
    if ($id === 0) {
        $id = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM mock_writy_stories WHERE reflection_id IS NOT NULL')->fetchColumn();
    }
    $st = $pdo->prepare('SELECT m.*, l.name AS beach FROM mock_writy_stories m LEFT JOIN locations l ON l.id = m.beach_id WHERE m.id = :id');
    $st->execute([':id' => $id]);
    $s = $st->fetch();
    if (!$s) {
        http_response_code(404);
        page('Story not found', '<h1>Story not found</h1>');
    }
    $return = $_SESSION['return_url'] ?? ws_public_url() . '/account.html';
    $note = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $do = (string) ($_POST['do'] ?? '');
        if ($do === 'save' || $do === 'update_wavespace') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $body = trim((string) ($_POST['body'] ?? ''));
            if ($title !== '' && $body !== '') {
                $pdo->prepare('UPDATE mock_writy_stories SET title = :t, body = :b, updated_at = NOW() WHERE id = :id')
                    ->execute([':t' => mb_substr($title, 0, 200), ':b' => $body, ':id' => $id]);
                $s['title'] = $title;
                $s['body'] = $body;
            }
        }
        if ($do === 'publish') {
            // unpublishing also withdraws the WaveSpace preview
            $pdo->prepare('UPDATE mock_writy_stories SET published = NOT published, share_on_wavespace = FALSE, updated_at = NOW() WHERE id = :id')
                ->execute([':id' => $id]);
        }
        if ($do === 'share' && $s['published'] && $s['origin'] === 'wavespace') {
            $pdo->prepare('UPDATE mock_writy_stories SET share_on_wavespace = NOT share_on_wavespace, updated_at = NOW() WHERE id = :id')
                ->execute([':id' => $id]);
        }
        if ($do === 'publish' || $do === 'share') {
            // DEMO SHORTCUT (stand-in only): show the change on WaveSpace at once instead of after the 60 s cache.
            // The real Writy cannot do this – there a withdrawn preview disappears within 60 seconds.
            $pdo->exec('DELETE FROM writy_story_cache');
        }
        if ($do === 'update_wavespace' && $s['reflection_id']) {
            // explicit, separate from saving or publishing. Same text = same Idempotency-Key, so a retry is harmless.
            $tr = $pdo->prepare('SELECT MAX(transfer_id) FROM mock_writy_transfers WHERE story_id = :s');
            $tr->execute([':s' => $id]);
            $key = 'writy-demo-' . $id . '-' . substr(sha1($s['title'] . "\0" . $s['body'] . "\0" . $s['wavespace_version']), 0, 20);
            $res = call_wavespace('PATCH', '/api/v1/reflections/' . $s['reflection_id'], ['Idempotency-Key: ' . $key], [
                'transfer_id' => (int) $tr->fetchColumn(), 'title' => $s['title'], 'body' => $s['body'],
                'expected_version' => (int) $s['wavespace_version'],
                'return_url' => ws_public_url() . '/mock-writy/?' . http_build_query(['page' => 'story', 'id' => $id]),
            ]);
            if (in_array($res['status'], [200, 202], true) && is_string($res['data']['confirm_url'] ?? null)
                && strpos($res['data']['confirm_url'], ws_public_url() . '/') === 0) {
                header('Location: ' . $res['data']['confirm_url'], true, 303);   // the owner confirms in WaveSpace
                exit;
            }
            $code = (string) ($res['data']['error']['code'] ?? '');
            $msg = $code === 'version_conflict'
                ? 'WaveSpace has a newer version of this reflection, so nothing was overwritten. Your text is safe here in Writy.'
                : ($res['status'] === 0 ? 'WaveSpace is waking up – your writing is safe in Writy. Try again in a moment.'
                                        : 'WaveSpace could not take the update (HTTP ' . $res['status'] . ' ' . $code . '). Your writing is safe in Writy.');
            go(['page' => 'story', 'id' => $id, 'msg' => $msg]);
        }
        go(['page' => 'story', 'id' => $id, 'msg' => $do === 'save' ? 'Saved in Writy.' : '']);
    }

    // back from WaveSpace's confirmation screen: ask WaveSpace (server-side) what the owner decided
    if (isset($_GET['wavespace_update'])) {
        $res = call_wavespace('GET', '/api/v1/reflection-updates/' . (int) $_GET['wavespace_update']);
        $u = $res['status'] === 200 ? $res['data'] : null;
        if ($u && (int) $u['reflection_id'] === (int) $s['reflection_id'] && $u['status'] === 'applied') {
            $pdo->prepare('UPDATE mock_writy_stories SET wavespace_version = :v WHERE id = :id')->execute([':v' => $u['applied_version'], ':id' => $id]);
            $note = '<div class="note ok" role="status">WaveSpace confirmed: your reflection there now has this text.</div>';
        } else {
            $note = '<div class="note" role="status">WaveSpace says: ' . h($u['status'] ?? 'no answer yet') . '. Nothing changed in WaveSpace.</div>';
        }
    }
    if (!empty($_GET['msg'])) {
        $note = '<div class="note" role="status">' . h($_GET['msg']) . '</div>';
    }
    $st->execute([':id' => $id]);
    $s = $st->fetch();
    $fromWs = $s['origin'] === 'wavespace';
    $choice = isset($_GET['imported'])
        ? '<div class="note ok" role="status"><strong>Imported as a private story.</strong> Keep writing here, or go back to WaveSpace.'
          . '<div class="actions" style="justify-content:flex-start"><a class="button" href="#write">Continue writing in Writy</a>'
          . '<a class="button button-outline" href="' . h($return) . '">Back to WaveSpace</a></div></div>'
        : '';
    page($s['title'], $choice . $note . '<h1 id="write">Your writing space</h1>'
        . '<p class="muted">' . ($s['published'] ? 'Published in Writy' : 'Private') . ($s['beach'] ? ' · ' . h($s['beach']) : '')
        . ($fromWs ? ' · from WaveSpace' : '') . '</p>'
        . '<form method="post" class="paper">' . csrf_field()
        . '<label for="t">Title</label><input id="t" class="title" name="title" maxlength="200" value="' . h($s['title']) . '" required>'
        . '<label for="b">Your story</label><textarea id="b" name="body" required>' . h($s['body']) . '</textarea>'
        . '<div class="actions"><button class="button button-outline" name="do" value="save">Save in Writy</button>'
        . ($s['reflection_id'] ? '<button class="button button-outline" name="do" value="update_wavespace" title="Asks WaveSpace to replace your reflection there – you confirm it in WaveSpace">Update in WaveSpace</button>' : '')
        . '</div></form>'
        . '<form method="post" class="paper">' . csrf_field() . '<h2>Sharing</h2>'
        . '<div class="actions" style="justify-content:flex-start"><button class="button" name="do" value="publish">' . ($s['published'] ? 'Make private' : 'Publish in Writy') . '</button></div>'
        . ($fromWs ? '<p class="muted">Publishing in Writy does <strong>not</strong> share it with WaveSpace. That is a separate choice:</p>'
            . '<p>' . ($s['share_on_wavespace'] ? '<strong>Shared on WaveSpace.</strong> ' : '')
            . 'A preview (title, first lines, my name) appears on WaveSpace\'s map and Stories page. <strong>Visible to everyone</strong>, also people who are not logged in. You can withdraw it any time.</p>'
            . '<button class="button button-outline" name="do" value="share" style="justify-self:start"' . ($s['published'] ? '' : ' disabled') . '>'
            . ($s['share_on_wavespace'] ? 'Stop sharing on WaveSpace' : ($s['published'] ? 'Share preview on WaveSpace' : 'Share on WaveSpace (publish first)')) . '</button>'
            : '')
        . '</form><div class="actions"><a class="button button-outline" href="' . h($return) . '">Back to WaveSpace</a></div>');
}

http_response_code(404);
page('Not found', '<h1>Not found</h1>');
