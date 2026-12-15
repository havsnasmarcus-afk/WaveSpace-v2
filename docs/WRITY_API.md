# WaveSpace ↔ Writy – integration brief for the Writy team

This file explains what Writy needs to build so that WaveSpace and Writy can work together. It is written so
that a developer, or an AI coding assistant, can implement Writy's side from it directly.
WaveSpace's full internal contract is in `docs/integration.md` in the WaveSpace repo.

- **WaveSpace** is a surf-locker rental app: https://wavespace-v2.onrender.com (PHP + PostgreSQL on Render).
- **Writy** is a writing community: https://writingdemo.onrender.com (PHP + Apache on Render).

## What the user experiences

1. A surfer closes their locker in WaveSpace and writes "How was your session?" (a title and some text).
2. They click **Save to Writy**. WaveSpace saves the text and sends the browser to **Writy's import page**.
3. On Writy (the user is logged in), they confirm. Writy's **server** fetches the text from WaveSpace's API and saves it
   as a **private story** in the user's account. Then Writy sends the browser back to WaveSpace.
4. WaveSpace's server asks Writy whether the import worked. If it did, WaveSpace shows
   **"Continue writing in Writy →"**, which links to the story on Writy.
5. If the writer later makes the story **public**, WaveSpace shows it on the page of the beach where they surfed.

Edits made in Writy are **not** synced back to WaveSpace. That is intended.

## The keys

| Direction | Header sent | Key |
|---|---|---|
| Writy → WaveSpace | `Authorization: Bearer <key>` | `ws_48b12ebc326a317682cd7b2e9e234c52dbbf0ac9e305eba8` |
| WaveSpace → Writy | `Authorization: Bearer <key>` | **chosen by Writy – please send it to us** |

Store keys in environment variables (Render → Environment), for example `WAVESPACE_API_KEY` on Writy's side. Do not put them in code.
All API calls run **server-to-server** (PHP `curl` / `file_get_contents`), never from browser JavaScript.

---

## Part A – What Writy must build

### A1. Import page: `GET {WRITY_URL}/?page=import`

WaveSpace redirects the browser here with these query parameters:

| Parameter | Example | Meaning |
|---|---|---|
| `source` | `wavespace` | always `wavespace` |
| `transfer_id` | `15` | WaveSpace's id for this transfer (integer) |
| `reflection_id` | `21` | the id of the text to import (integer) |
| `token` | 64 hex characters | one-time token: valid **10 minutes**, works **once** |
| `return_url` | `https://wavespace-v2.onrender.com/account.html?sub=7&writy=check&reflection=21` | where to send the user afterwards |

The page/route name is only a suggestion. If Writy uses a different URL, tell us and we will change one line.

The page should behave like this:
1. If the user is not logged in, ask them to log in or register first, then come back to this page with the same parameters.
2. Show a confirmation: "Save your surf reflection from WaveSpace as a private story?" with **Import** and **Cancel** buttons.
   Keep the parameters in hidden form fields. Use your normal CSRF protection on the POST.
3. **On POST (Import):**
   1. **Dedupe first:** if this user already has a story with this `wavespace_reflection_id`, do **not** call WaveSpace again.
      Just redirect to `return_url`. (WaveSpace will then show "Continue writing in Writy".)
   2. Otherwise call WaveSpace's API (Part B below) with the key and the `token`.
   3. On **200**, create the story. Title = `title`, text = `body`, visibility = **private**, owner = the logged-in user.
      Also store `wavespace_reflection_id` = `id`, `wavespace_transfer_id` = `transfer_id`, and `beach_id` = `beach.id`
      (it may be `null`). You may also show `beach.name`, for example as a tag.
   4. Redirect (303) to `return_url`.
   5. On an error from WaveSpace, show a friendly message and a link back to `return_url`:
      - 409 `token_used`: the link was already used. If the story exists, just go back. Otherwise say "This link was already used".
      - 410 `token_expired`: "This link has expired. Click 'Save to Writy' again in WaveSpace."
      - 401 / 403 / 404, a timeout, or anything else: "Could not import from WaveSpace right now."
4. **Cancel** redirects to `return_url`.
5. **Security:** only redirect to `return_url` if it starts with `https://wavespace-v2.onrender.com/`.
   Otherwise redirect to Writy's home page. This prevents an open redirect.

Suggested database columns on Writy's stories table:
```sql
ALTER TABLE stories ADD COLUMN wavespace_reflection_id INTEGER UNIQUE;   -- dedupe: one story per reflection
ALTER TABLE stories ADD COLUMN wavespace_transfer_id   INTEGER;
ALTER TABLE stories ADD COLUMN beach_id                INTEGER;          -- WaveSpace beach id, may be NULL
```

### A2. `GET {WRITY_URL}/api/v1/imports/{transfer_id}` – did the import work?

WaveSpace's server calls this after the user returns. It sends `Authorization: Bearer <Writy's key>`.

**200**
```json
{
  "transfer_id": 15,
  "status": "imported",
  "story_id": 42,
  "continue_url": "https://writingdemo.onrender.com/?page=story&id=42"
}
```
- `status` is one of `pending`, `imported` or `failed`.
- `continue_url` is the page where the user keeps writing (your story or editor page). It **must be on Writy's own domain**,
  because WaveSpace ignores links to other sites.
- **404** = no story for this transfer (not imported yet), with body `{"error":{"code":"not_found","message":"..."}}`.
- **401** = missing or wrong key.
- Look up the story by `wavespace_transfer_id`.

### A3. `GET {WRITY_URL}/api/v1/stories?limit=12&beach_id=3` – public stories for WaveSpace

WaveSpace shows these on its **Stories** page and in each beach's panel on the map. It sends `Authorization: Bearer <Writy's key>`.

| Parameter | Meaning |
|---|---|
| `limit` | 1–30, default 12 |
| `beach_id` | optional: only stories about this WaveSpace beach |

**200**
```json
{
  "data": [
    {
      "id": 42,
      "title": "Dawn patrol at Carcavelos",
      "excerpt": "Glassy waist-high waves and the city still asleep…",
      "author": { "name": "Rita S." },
      "created_at": "2026-12-12T08:00:00Z",
      "updated_at": "2026-12-12T09:30:00Z",
      "url": "https://writingdemo.onrender.com/?page=story&id=42",
      "beach_id": 3
    }
  ]
}
```
- **Only public stories.** Never include private stories, e-mails or passwords.
- Newest first. Plain text only (WaveSpace strips HTML anyway). `excerpt` should be about 280 characters at most.
  If you only have `body`, send that instead and WaveSpace will shorten it.
- Times are ISO 8601. `beach_id` may be `null` for stories that are not about a WaveSpace beach.
- WaveSpace caches the answer for 60 seconds, so this endpoint is not called often.

All three endpoints: answer JSON with `Content-Type: application/json`. Errors use `{"error":{"code":"...","message":"..."}}`.

---

## Part B – WaveSpace's API that Writy calls

### `GET https://wavespace-v2.onrender.com/api/v1/reflections/{reflection_id}`

Headers:
```
Authorization: Bearer ws_48b12ebc326a317682cd7b2e9e234c52dbbf0ac9e305eba8
X-Transfer-Token: <token from the import URL>
Accept: application/json
```

**200**
```json
{
  "id": 21,
  "transfer_id": 15,
  "title": "Glassy dawn at the point",
  "body": "Offshore wind and three clean rides before the crowd showed up.",
  "created_at": "2026-12-15T11:19:52Z",
  "beach": { "id": 3, "name": "Carcavelos" },
  "session": { "opened_at": "2026-12-15T09:02:11Z", "closed_at": "2026-12-15T11:19:40Z" },
  "source": "wavespace"
}
```
- `beach` may be `null`. Ignore fields you don't know, because new fields may be added in v1.
- No personal data is ever included (no e-mail, name, payment info).
- After a successful 200 the token is **used up**. Calling again gives 409.

**Errors**: the body is always `{"error":{"code":"...","message":"..."}}`

| HTTP | `code` | Meaning |
|---|---|---|
| 401 | `unauthorized` | API key missing or wrong |
| 403 | `token_mismatch` | token missing, or not for this reflection |
| 404 | `not_found` | no such reflection |
| 409 | `token_used` | token already used |
| 410 | `token_expired` | older than 10 minutes, or replaced by a newer "Save to Writy" |

Example in PHP (Writy's side):
```php
$ctx = stream_context_create(['http' => [
    'method'        => 'GET',
    'header'        => "Authorization: Bearer " . getenv('WAVESPACE_API_KEY') . "\r\n"
                     . "X-Transfer-Token: " . $token . "\r\n"
                     . "Accept: application/json\r\n",
    'timeout'       => 10,
    'ignore_errors' => true,   // so 4xx bodies can be read
]]);
$body = @file_get_contents('https://wavespace-v2.onrender.com/api/v1/reflections/' . (int) $reflectionId, false, $ctx);
preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
$status = (int) ($m[1] ?? 0);          // 0 = timeout / no answer
$data   = json_decode((string) $body, true);
```

**Render free tier:** both apps sleep after about 15 minutes idle, and the first request can take around 50 seconds.
Use a timeout of about 10 s and show "WaveSpace is waking up, try again in a moment" when it fails. WaveSpace does the same for Writy.

---

## Part C – Versioning and testing together

- The version is in the path (`/api/v1/...`). In v1, fields may be **added** but never removed or renamed.
  A breaking change means `/api/v2/...`, and both teams switch before v1 is removed.
- WaveSpace has a stand-in for Writy that follows exactly this brief. It runs at
  `https://wavespace-v2.onrender.com/mock-writy/` until Writy's endpoints are live, and can be used as a reference.

Joint test checklist (to run once both sides are deployed):

| # | Test | Expected |
|---|---|---|
| 1 | Full flow: close locker → write → Save to Writy → Import → back | private story in Writy; WaveSpace shows "Continue writing in Writy →" |
| 2 | Press the browser's back button and import again | no second story (dedupe), user returns to WaveSpace |
| 3 | Wait more than 10 minutes on the import page, then Import | friendly "link expired" message |
| 4 | Writy calls WaveSpace with a wrong key | 401, nothing imported |
| 5 | WaveSpace calls `/api/v1/imports/{id}` with a wrong key | 401 |
| 6 | Make the imported story public in Writy | it appears on that beach in WaveSpace (map panel + Stories) |
| 7 | One app asleep | the other shows a friendly "waking up" message and keeps working |

## What we need back from Writy

1. Writy's **base URL** (is it `https://writingdemo.onrender.com`?).
2. The **API key** WaveSpace should send to Writy's endpoints.
3. Confirmation of the import page URL and parameters (or the URL Writy prefers).
4. A message when A1–A3 are live, so we can run the joint tests.
