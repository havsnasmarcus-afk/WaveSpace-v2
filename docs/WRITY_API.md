# WaveSpace ↔ Writy – integration contract v1.2

**Status:** v1.2. It includes Writy's "proposed contract refinements" (15 Dec 2026) and Writy's four follow-ups
(16 Dec 2026: no expired previews, fresh transfer after a failed fetch, privacy resets sharing), and the answers to
Writy's questions of 17 Dec 2026 (limits, idempotency retention, final statuses, e-mails in story text: §B0, §C).
WaveSpace has implemented its side. This document replaces all earlier versions.
It is written so that a developer, or an AI coding assistant, can implement Writy's side from it directly.

- **WaveSpace** is a surf-locker rental app: https://wavespace-v2.onrender.com
- **Writy** is a writing community: https://writingdemo.onrender.com

A complete stand-in for Writy's side runs at `https://wavespace-v2.onrender.com/mock-writy/` while WaveSpace is not yet
connected to the real Writy. It follows this document exactly and can be used as a reference implementation.

## 0. Decisions (answers to Writy's open questions)

| # | Question | Decision |
|---|---|---|
| 1 | Token consumption, lost responses | A token works **once** and is never retried. If a fetch fails and the token **may** have been used (timeout, lost response, Writy's save failed), Writy discards it and the user clicks "Save to Writy" again in WaveSpace, which issues a **fresh transfer** for the same reflection. Writy maps the new `transfer_id` to the existing story (§A1 step 5). |
| 2 | One reflection, several Writy accounts? | **No.** The first Writy account that imports a reflection owns it. Another account gets "already imported into another Writy account", and no link to that story. |
| 3 | Token lifetime | **30 minutes**, enough for registering on Writy and a Render cold start. |
| 4 | A2 authorization | The key identifies WaveSpace. Writy answers only about `transfer_id`s it received in a successful import. |
| 5 | Navigation after import | Writy offers **both** choices: "Continue writing in Writy" and "Back to WaveSpace". WaveSpace also re-checks the import status when the user next opens "My locker". |
| 6 | Previews, guests | WaveSpace previews are **public** (also for people who are not logged in). Writy asks the author for consent and says so. |
| 7 | Which stories are previewed | Only stories that **came from WaveSpace**, are **published** in Writy **and** that the author explicitly **shared on WaveSpace**. Ordinary Writy stories are excluded. |
| 8 | Cache | WaveSpace reuses previews for at most **60 s**. After that it never shows them again without asking Writy – also not when Writy is down (then a "waking up" message). A withdrawn preview disappears within 60 s. |
| 9 | "Update in WaveSpace" | Included, but Writy can only **propose**. The WaveSpace owner confirms it in WaveSpace. Version check, idempotent, no automatic sync (§C). |
| 10 | Cold starts | Every call has a 10 s timeout and no automatic retry loops. Show a friendly "waking up" message. Retrying means a **fresh transfer** for imports (decision 1); idempotent calls (A2, A3, C) may simply be repeated. Nothing is lost on either side. |
| 11 | Keys | **Fresh keys for both directions** (§1). WaveSpace's key from the first brief is retired and no longer accepted. |
| 12 | Private resets sharing | Making a story private **removes** its WaveSpace sharing permission. Republishing does **not** share it again; the author must opt in again. |

## 1. Credentials

- **Separate keys for each direction**, each a long random string, sent as `Authorization: Bearer <key>`:
  - `WAVESPACE_API_KEY`: what Writy sends **to WaveSpace**.
  - `WRITY_API_KEY`: what WaveSpace sends **to Writy**.
- Keys live **only** in environment variables (Render → Environment). They never go in this document, a repository,
  an AI prompt or the report. Both teams use **fresh keys** for v1.2 and exchange them privately.
  WaveSpace's key from the first brief is retired and no longer accepted.
- HTTPS only. Bounded requests: 10 s timeout, answers ≤ 1 MB. Never follow redirects with a key attached. Validate every answer before using it.

---

## A. "Save to Writy" (import)

### Flow
1. A surfer closes their locker in WaveSpace and writes "How was your session?". WaveSpace **saves it first**.
2. "Save to Writy": WaveSpace creates a transfer (random token, 30 min, single use, stored only as a hash) and sends the
   browser to Writy's import page.
3. Writy: login/registration if needed → confirm → Writy's **server** fetches the reflection → private story.
4. Writy offers "Continue writing in Writy" or "Back to WaveSpace" (`return_url`).
5. WaveSpace's server asks `GET /api/v1/imports/{transfer_id}`. Once the answer is `imported`, WaveSpace only shows
   "Continue writing in Writy →". It never offers to send a second copy.

### A1. Writy's import page: `GET https://writingdemo.onrender.com/?page=import`

Query parameters:

| Parameter | Meaning |
|---|---|
| `source` | always `wavespace` |
| `transfer_id` | WaveSpace's transfer id (integer) |
| `reflection_id` | WaveSpace's reflection id (integer) |
| `token` | 64 hex characters, valid 30 minutes, works once |
| `return_url` | WaveSpace page to send the user back to |

What Writy does:
1. **Remove the token from the URL at once.** Store `{transfer_id, reflection_id, token, return_url, time}` as an
   *import intent* in the **server-side session**, then redirect (303) to `/?page=import` without parameters.
   Send `Referrer-Policy: no-referrer` and never log the token.
2. If the user is not logged in, keep the intent through login or registration. The intent is bound to the session
   (and so to the account that logs in). Drop it after 30 minutes.
3. Show a confirmation ("Save your surf reflection from WaveSpace as a private story?") with **Import** and **Cancel** buttons,
   CSRF-protected. Cancel discards the intent and returns to `return_url`.
4. On Import, Writy's **server** calls B1 with the token (as a header). **Validate** the answer: `id` = `reflection_id`,
   `transfer_id` = `transfer_id`, and `title` and `body` are strings.
5. In **one database transaction**, save:
   - the **private** story (title = `title`, text = `body`, owner = the logged-in account; no writing credits for imported text);
   - provenance: `wavespace_reflection_id`, `wavespace_version` = `version`, `beach_id` = `beach.id` (may be null),
     the original `created_at` (kept separate from the import time);
   - the transfer mapping (`transfer_id` → story).

   **Dedupe:** if a story for this `wavespace_reflection_id` already exists,
   - for **this** account: do not create a second story; only add the new `transfer_id` mapping;
   - for **another** account: refuse ("already imported into another Writy account"), and never link to or reveal that story.
6. Delete the intent. Show the two choices: "Continue writing in Writy" / "Back to WaveSpace".
7. Errors from B1, shown with a friendly message and a link back to `return_url`:
   - `409 token_used` while this account already has the story (an earlier answer was lost): treat it as success.
   - `410 token_expired`: "This link has expired. Click 'Save to Writy' again in WaveSpace."
   - Timeout, or anything else: "Could not import from WaveSpace right now."
   - **In every failure case, discard the import intent and never retry with the same token** (it may already be used).
     Tell the user: "Your reflection is still saved in WaveSpace. Click 'Save to Writy' again to start a fresh transfer."
     WaveSpace shows "Save to Writy again →" for a reflection whose token was used but whose import Writy never confirmed.
8. **Fixed return destination:** only follow `return_url` if it starts with `https://wavespace-v2.onrender.com/`.
   Otherwise go to `https://wavespace-v2.onrender.com/account.html`.

Suggested storage (Writy's own design decides; it can live in separate partner tables):
```sql
-- story provenance (one story per WaveSpace reflection)
wavespace_reflection_id INTEGER UNIQUE, wavespace_version INTEGER, beach_id INTEGER NULL, original_created_at TIMESTAMPTZ
-- every transfer that led to that story
wavespace_transfers(transfer_id INTEGER PRIMARY KEY, story_id INTEGER REFERENCES stories ON DELETE CASCADE)
-- consent (§A3): published is Writy's own flag; sharing is separate
share_on_wavespace BOOLEAN NOT NULL DEFAULT FALSE
```

### A2. `GET {WRITY}/api/v1/imports/{transfer_id}` (Writy implements, WaveSpace calls)

`Authorization: Bearer <WRITY_API_KEY>`

```json
{ "transfer_id": 15, "status": "imported", "story_id": 42,
  "continue_url": "https://writingdemo.onrender.com/?page=story&id=42" }
```
- `status`:
  - `imported`: the story exists. Any `transfer_id` mapped to the story answers `imported`.
  - `pending`: Writy knows the transfer but has not finished.
  - `failed`: the import failed for good. WaveSpace lets the user try again.
- **404** `not_found`: Writy has no import for this transfer (not imported yet). WaveSpace treats it as "not yet".
- **401** `unauthorized`: missing or wrong key.
- `continue_url` must be on Writy's own domain and lead to the authenticated, owner-only editor or reader. Return nothing else.

### A3. `GET {WRITY}/api/v1/stories?limit=12&beach_id=3` (Writy implements, WaveSpace calls)

`Authorization: Bearer <WRITY_API_KEY>`. `limit` is 1–30 (default 12). `beach_id` is optional.

**Eligible stories only:**
- origin = WaveSpace, **and**
- currently published in Writy, **and**
- shared on WaveSpace by the author (consent), **and**
- not deleted.

Publishing in Writy alone is **not** consent. Ordinary Writy stories are never returned.

Consent text (suggested): *"Show a preview (title, first lines, my name) on WaveSpace's map and Stories page. Visible to
everyone, also people who are not logged in. I can withdraw it any time."* Making a story private or deleting it also withdraws the preview.
**Making a story private removes the sharing permission.** Republishing it later does **not** share it again; the author must
opt in again.

```json
{ "data": [ {
    "id": 42,
    "title": "Dawn patrol at Carcavelos",
    "excerpt": "Glassy waist-high waves and the city still asleep…",
    "author": { "name": "Rita S." },
    "created_at": "2026-12-12T08:00:00Z",
    "updated_at": "2026-12-12T09:30:00Z",
    "url": "https://writingdemo.onrender.com/?page=story&id=42",
    "beach_id": 3 } ] }
```
- `excerpt`: plain text, **at most 280 characters**. **Never the full body**, account data (e-mail addresses, passwords) or private stories.
  The e-mail rule is about **account information**. Text the author wrote in a story they chose to publish and share is passed on as written.
- `author.name`: the display name the author agreed to show.
- `url` opens Writy's (authenticated) community reader.
- Newest first.
- WaveSpace reuses an answer for at most 60 s and never shows older previews, not even when Writy is down.

---

## B. WaveSpace API (WaveSpace implements, Writy calls)

`Authorization: Bearer <WAVESPACE_API_KEY>`. Errors always look like `{"error": {"code": "...", "message": "...", …}}`.

### B0. Limits (all WaveSpace endpoints)

| What | Limit | Otherwise |
|---|---|---|
| `reflection_id`, `update_id`, `transfer_id`, `version` / `expected_version` | positive 32-bit integer (1 … 2 147 483 647) | 404 (in the path) / 422 `invalid` (in the body) |
| `title` | 1–200 characters (after trimming) | 422 `invalid` |
| `body` | 1–20 000 characters (after trimming) | 422 `invalid` |
| request body | 256 KB (262 144 bytes) | 413 `too_large` |
| `Idempotency-Key` | 8–100 characters: letters, digits, `_ . : -` | 422 `invalid` |

`transfer_id` is unique (database primary key); every "Save to Writy" creates a new one. Both `reflection_id` and
`transfer_id` are validated on every call, and a PATCH is accepted only for a `transfer_id` that imported that reflection.

### B1. `GET https://wavespace-v2.onrender.com/api/v1/reflections/{reflection_id}`

Header `X-Transfer-Token: <token>`.

```json
{
  "id": 21,
  "transfer_id": 15,
  "title": "Glassy dawn at the point",
  "body": "Offshore wind and three clean rides before the crowd showed up.",
  "created_at": "2026-12-15T11:19:52Z",
  "updated_at": "2026-12-15T11:19:52Z",
  "version": 1,
  "beach": { "id": 3, "name": "Carcavelos" },
  "session": { "opened_at": "2026-12-15T09:02:11Z", "closed_at": "2026-12-15T11:19:40Z" },
  "source": "wavespace"
}
```
- No personal data: no e-mail, name, PIN or payment data.
- `beach` may be null. Ignore unknown fields.
- The token is checked and used up in **one atomic step**, so two parallel calls can never both succeed.

| HTTP | `code` | Meaning |
|---|---|---|
| 401 | `unauthorized` | key missing or wrong (checked first; the token is not used up) |
| 403 | `token_mismatch` | token missing, unknown, or for another reflection |
| 404 | `not_found` | no such reflection |
| 405 | `method_not_allowed` | not GET/PATCH |
| 409 | `token_used` | already used |
| 410 | `token_expired` | older than 30 min, or replaced by a newer "Save to Writy" |

---

## C. "Update in WaveSpace" (optional, explicit, owner-confirmed)

After saving changes in Writy, the owner of a story that **came from WaveSpace** can choose **Update in WaveSpace**.
This is separate from saving, publishing and sharing. There is no automatic sync and no change of visibility.
**A key plus a reflection id can never change anything:** Writy only *proposes*, and the owner confirms in WaveSpace while logged in to WaveSpace.

### C1. `PATCH https://wavespace-v2.onrender.com/api/v1/reflections/{reflection_id}` (Writy's server)

Headers: `Authorization: Bearer <WAVESPACE_API_KEY>`, `Idempotency-Key: <8–100 chars: letters, digits, _ . : ->`, `Content-Type: application/json`

```json
{ "transfer_id": 15, "title": "Edited title", "body": "Edited text…", "expected_version": 1,
  "return_url": "https://writingdemo.onrender.com/?page=story&id=42" }
```
- `transfer_id`: a transfer through which this reflection was imported. This is the transfer-specific authorization.
- `expected_version`: the WaveSpace `version` the edit is based on (from B1, or from the last applied update).
- `return_url`: optional, must be on Writy's domain.
- **Same Idempotency-Key + same body** returns the same proposal (200). Use the same key when you retry after a timeout.
  This works **at any time, also after the owner approved or rejected it**: you get the same `update_id` with its current
  (final) status. It never creates a second proposal and never applies anything again.
- **Retention:** idempotency keys and update statuses are kept as long as the reflection exists in WaveSpace (they are
  deleted only together with the reflection).
- **Not sure whether it went through?** First check the existing proposal (C2 with the stored `update_id`, or the same
  PATCH with the **same** Idempotency-Key, which returns it). Only send a new proposal with a new key when you know the
  previous one is final.
- **Logging:** the proposed title and text are stored only in the `reflection_updates` table (needed to show the owner
  what changes). They are never written to API or error logs: the web server logs only the request line (method + path,
  no bodies, no headers), and WaveSpace's error log strips every database row detail.

**202 Accepted** (first time) / **200** (retry):
```json
{ "update_id": 7, "reflection_id": 21, "status": "awaiting_confirmation", "base_version": 1, "applied_version": null,
  "created_at": "…", "expires_at": "…(30 min)", "decided_at": null,
  "confirm_url": "https://wavespace-v2.onrender.com/account.html?update=7" }
```
Then **redirect the user's browser to `confirm_url`**. WaveSpace shows the current and the proposed text side by side, with
**Update in WaveSpace** / **Keep current version**. After the decision it links back to
`return_url` + `&wavespace_update={update_id}`.

| HTTP | `code` | Meaning |
|---|---|---|
| 401 | `unauthorized` | key |
| 403 | `not_linked` | this reflection was not imported with that `transfer_id` |
| 404 | `not_found` | no such reflection |
| 409 | `version_conflict` | `expected_version` is old. The body includes `"current_version": n`. Nothing was overwritten. |
| 413 | `too_large` | request body over 256 KB |
| 422 | `invalid` / `idempotency_key_reused` | bad fields, or the key was already used for different content |

### C2. `GET https://wavespace-v2.onrender.com/api/v1/reflection-updates/{update_id}` (Writy's server)

Returns the same object as above. `status` is one of:
- `awaiting_confirmation`
- `applied`: the update was confirmed. `applied_version` is the new WaveSpace version; store it as `wavespace_version`.
- `rejected`: the owner kept their version.
- `conflict`: WaveSpace changed in between; nothing was overwritten.
- `superseded`: a newer proposal replaced it.
- `expired`: the owner did not decide within 30 minutes.

**Final statuses are permanent:** `applied`, `rejected`, `conflict`, `superseded` and `expired` never change again.
An `applied` update **always** increases the WaveSpace version by exactly 1 (`applied_version = base_version + 1`).

Call it when the user comes back with `wavespace_update=…`, and report the **confirmed** result. Checking automatically on
return, or with an explicit **"Check update status"** button, are both fine: the status is kept, so it can be asked any time.
If WaveSpace is unavailable, the writing stays safe in Writy; say so and offer a retry.

---

## D. Versioning

The version is in the path (`/api/v1/…`). Within v1, fields may be **added**, never removed, renamed or given a new meaning.
Clients ignore unknown fields. A breaking change means `/api/v2/…`, with v1 kept until both teams have switched.
v1.1 only adds fields and endpoints to v1.0 (`version`, `updated_at`, C1, C2). v1.2 changes no fields, only behaviour
(caching, retries, sharing reset, keys).

## E. Joint tests (fictional data only)

| # | Test | Expected |
|---|---|---|
| 1 | Full import: close locker → write → Save to Writy → (register) → Import | private story; WaveSpace shows "Continue writing in Writy →" |
| 2 | Stay in Writy, open WaveSpace later | WaveSpace found out by itself: "In Writy" |
| 3 | Cancel on Writy's import page | nothing imported; reflection still in WaveSpace |
| 4 | Back button / import twice / two tabs | one story only |
| 5 | Lost response: Writy fails after B1 | Writy says "Save to Writy again"; WaveSpace offers "Save to Writy again →"; one story, the new transfer maps to it |
| 6 | Link older than 30 min | "expired", retry from WaveSpace works |
| 7 | Wrong key in each direction | 401, nothing changed |
| 8 | Reflection already imported by another Writy account | refused, that story not revealed |
| 9 | Published but not shared / shared / withdrawn / made private / deleted | only "shared" shows on WaveSpace (within 60 s) |
| 9b | Shared → made private → published again | **not** on WaveSpace until the author shares it again |
| 9c | Writy down for more than 60 s | WaveSpace shows "waking up", no old previews |
| 10 | Ordinary Writy story, even published | never on WaveSpace |
| 11 | Update in WaveSpace → confirm / keep / old version / retry same key | applied / unchanged / 409 / same proposal |
| 12 | One side asleep | friendly "waking up" message, nothing lost, retry works |

## F. What we need from Writy
1. Confirmation of v1.2 (or the changes you want).
2. The fresh API key WaveSpace should send (`WRITY_API_KEY`), exchanged privately. WaveSpace sends its fresh key the same way.
3. A message when A1–A3 (and C, if you build it) are live, so we can run section E together.
