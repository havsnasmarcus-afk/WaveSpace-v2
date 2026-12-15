# WaveSpace ↔ Writy integration (Assignment 3)

WaveSpace (surf-locker rental, https://wavespace-v2.onrender.com) and Writy (writing community,
https://writingdemo.onrender.com) use each other's REST APIs. Both run on Render (PHP + PostgreSQL).

| Direction | What | Endpoint |
|---|---|---|
| Writy → WaveSpace | Writy imports a surfer's reflection | `GET /api/v1/reflections/{id}` (WaveSpace) |
| WaveSpace → Writy | Did the import happen? Where to continue writing? | `GET /api/v1/imports/{transfer_id}` (Writy) |
| WaveSpace → Writy | Public stories, optionally about one beach | `GET /api/v1/stories?limit=&beach_id=` (Writy) |

User stories: **US7** stories, **US8** open/close locker, **US9** reflection → Writy (`SPEC.md`).

---

## 1. The user flow

```text
 My locker (WaveSpace)                       WaveSpace server                       Writy
 ─────────────────────                       ────────────────                       ─────
 [Open locker]  ───────────────────────────▶ locker_sessions row (opened_at)
 [Close locker – I've finished surfing] ───▶ closed_at set
 "How was your session?"  title + text
 [Save]  ──────────────────────────────────▶ reflections row (only WaveSpace)
 [Save to Writy] ──────────────────────────▶ 1. save reflection (always first)
                                             2. writy_transfers row: random token,
                                                stored as SHA-256, valid 10 min, single use
 ◀──────────── redirect_url ───────────────  3. {WRITY}/?page=import&source=wavespace&transfer_id=…
                                                   &reflection_id=…&token=…&return_url=…
 browser opens Writy's import page ─────────────────────────────────────────────────▶ user is logged in on Writy,
                                                                                       confirms the import
                                             ◀── 4. GET /api/v1/reflections/{id} ─── Writy's SERVER
                                                    Authorization: Bearer <key>
                                                    X-Transfer-Token: <token>
                                             ──▶ 200 JSON, token burnt ─────────────▶ saves a PRIVATE story
 ◀──────────────────────────────────────────────── redirect to return_url ──────────
 account.html?sub=…&writy=check&reflection=…
 (page asks its own server) ───────────────▶ 5. GET {WRITY}/api/v1/imports/{transfer_id} ─▶
                                             ◀── {status:"imported", continue_url} ──
 history shows "Continue writing in Writy →"   (no "Save to Writy" any more → no duplicates)
```

Rules
- **One reflection per session.** Saving again updates it – until it is imported. After that WaveSpace refuses edits
  and only offers *Continue writing in Writy →*. Edits made in Writy are **not** synced back.
- The browser never talks to Writy's API and never sees an API key. Only the user's own redirect to Writy's page
  carries the one-time token (10 minutes, single use, useless without WaveSpace's API key).
- Writy shows imported reflections as private stories. If the writer publishes one, it comes back to WaveSpace
  through the stories endpoint and appears on the beach it was written about (map panel + Stories page).

## 2. WaveSpace API – `GET /api/v1/reflections/{id}`

Called **server-to-server** by Writy.

| Header | Value |
|---|---|
| `Authorization` | `Bearer <WAVESPACE_API_KEY>` (shared secret, set as env var on both sides) |
| `X-Transfer-Token` | the `token` from the import URL (64 hex characters) |

**200 OK**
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
- Times are ISO 8601 in UTC. `beach` may be `null`. Unknown fields must be ignored (additive changes allowed in v1).
- **Never** returned: e-mail, name, password, PIN, card data, payments. (Tested: `ReflectionTest::testValidRequestReturnsTheReflectionWithoutPersonalData`.)
- The token is marked **used** in the same SQL statement that checks it (`UPDATE … WHERE used_at IS NULL AND expires_at > NOW()`),
  so two parallel requests can never both succeed.

**Errors** – always `{"error": {"code": "...", "message": "..."}}`

| Status | `code` | When |
|---|---|---|
| 401 | `unauthorized` | API key missing or wrong (checked first, with `hash_equals`; the token is not touched) |
| 403 | `token_mismatch` | token missing, unknown, or belongs to another reflection / another user |
| 404 | `not_found` | no reflection with this id |
| 405 | `method_not_allowed` | anything but GET |
| 409 | `token_used` | token already used (Writy should then just open the story it already created) |
| 410 | `token_expired` | older than 10 minutes, or replaced by a newer "Save to Writy" |

## 3. Writy API used by WaveSpace

Every call: from PHP (`src/WrityClient.php`), header `Authorization: Bearer <WRITY_API_KEY>`, **10 s timeout**,
no redirects followed, answer validated before use, all text stripped of HTML, only http(s) links kept.

### `GET {WRITY_API_URL}/api/v1/imports/{transfer_id}`
```json
{ "transfer_id": 15, "status": "imported", "story_id": 42, "continue_url": "https://writingdemo.onrender.com/?page=story&id=42" }
```
- `status` ∈ `pending | imported | failed`; **404 = not imported (yet)**.
- `continue_url` is only accepted if it points to Writy's own host; otherwise WaveSpace links to Writy's start page.
- Writy keeps **one story per `reflection_id`** (dedupe), so retrying never creates a second story.

### `GET {WRITY_API_URL}/api/v1/stories?limit=12&beach_id=3`
```json
{ "data": [ { "id": 42, "title": "…", "excerpt": "…", "author": { "name": "Rita S." },
              "created_at": "2026-12-12T08:00:00Z", "url": "https://writingdemo.onrender.com/?page=story&id=42",
              "beach_id": 3 } ] }
```
- Only **public** stories. `beach_id` = WaveSpace's beach id (it travelled to Writy inside the reflection).
- WaveSpace caches the answer in the database (`writy_story_cache`, 60 s) and re-checks `beach_id` itself.

## 4. Failure handling ("a failing partner never breaks WaveSpace")

| Situation | What the user sees | Data |
|---|---|---|
| Writy asleep / slow (> 10 s) on "Save to Writy" | "Writy is waking up, try again in a moment. Your reflection is saved in WaveSpace." (HTTP 503) | reflection saved before Writy is called |
| Writy down, stories seen before | saved stories + notice | served from `writy_story_cache` |
| Writy down, no stories cached | "Writy is waking up, try again in a moment." | – |
| Writy answers with HTML / wrong JSON / refuses key | same friendly message, nothing half-rendered | – |
| Import link older than 10 min | Writy shows "expired, start again in WaveSpace" (410) | reflection unchanged |
| Booking, payment, PIN, open/close | always work – they never call Writy | – |

## 5. Security

- Keys only in environment variables (Render → Environment), never in git:
  `WAVESPACE_API_KEY` (incoming calls), `WRITY_API_KEY` (our calls to Writy), `WRITY_API_URL`, `WAVESPACE_URL`.
- Transfer tokens: `random_bytes(32)`, stored only as SHA-256, 10 min, single use, a new one cancels older ones.
- Owner checks in SQL (`WHERE user_id = :me`) for open/close, reflections and transfers; CSRF on every POST from the browser.
- `return_url` / "Back to WaveSpace" only accepted on WaveSpace's own host (no open redirect); `WAVESPACE_URL` fixes our
  public URL so a forged `Host` header cannot change it.
- All external text escaped with `esc()` on output; links limited to http(s).

## 6. Versioning

- Version in the path: `/api/v1/…`. In v1 we may **add** fields; clients ignore unknown fields.
- Removing/renaming a field or changing a meaning → `/api/v2/…`, v1 kept running until both teams switched.
- Changes are made together: this file, the tests (`tests/*Test.php`) and the mock (`public/mock-writy/`).

## 7. Without the real Writy: the mock

If `WRITY_API_URL` is **not** set, WaveSpace uses a built-in stand-in at `/mock-writy/` (clearly labelled
"Demo stand-in"). It implements exactly the contract above – the import page (which calls our real
`/api/v1/reflections/{id}` over HTTP), `/api/v1/imports/{id}` and `/api/v1/stories` – and stores its stories in the
`mock_writy_stories` table. Setting `WRITY_API_URL` + `WRITY_API_KEY` switches to the real Writy, no code change.
In mock mode the mock is disabled (404) as soon as `WRITY_API_URL` is set.

## 8. Tests and results

Run: `composer test` (unit + database). HTTP tests: start the local server (see `tests/ReflectionApiHttpTest.php`), then
`WS_API_BASE=http://127.0.0.1:8099 WS_API_KEY=testkey composer test`.

| Requirement | Test(s) | Result 15 Dec 2026 |
|---|---|---|
| Open/close only by owner | `LockerSessionTest::testOnlyTheOwnerCanOpen`, `…CanClose`, `testRevokedLockerCannotBeOpened` | ✅ |
| No double state changes | `testDoubleClickOnOpenDoesNotCreateASecondSession`, `testDoubleClickOnCloseKeepsTheFirstCloseTime`, `testDatabaseRefusesTwoOpenSessionsForOneLocker` | ✅ |
| API valid request, no personal data | `ReflectionTest::testValidRequestReturnsTheReflectionWithoutPersonalData`, HTTP `testValidThenReused` | ✅ |
| Wrong / missing key → 401 | HTTP `testMissingKeyGives401`, `testWrongKeyGives401AndDoesNotBurnTheToken` | ✅ |
| Expired token → 410 | `testExpiredTokenGives410`, `testNewTransferCancelsTheOldLink` | ✅ |
| Reused token → 409 | `testReusedTokenGives409`, HTTP `testValidThenReused` | ✅ |
| Another user's reflection → 403 | `testTokenForAnotherUsersReflectionGives403`, `testCannotWriteOnAnotherUsersSession`, `testCannotStartATransferForSomeoneElsesReflection` | ✅ |
| Not found → 404 | `testUnknownReflectionGives404`, HTTP `testNotFoundAndBadId` | ✅ |
| No duplicates after import | `testImportedReflectionIsLockedSoNoDuplicateIsCreated`; manual: "Save to Writy" again → `continue_url` | ✅ |
| Writy slow / unavailable | `WrityClientTest` (timeout, HTTP 503, wrong key, HTML answer, stale cache), `testWrityBeingDownNeverLosesTheReflection`; manual: unreachable Writy → 503 friendly message after 10 s, reflection kept | ✅ |
| Contract validation (Writy → us) | `WrityClientTest::testContinueLinkToAnotherSiteIsRejected`, `testUnknownImportStatusBreaksTheContract`, story cleaning tests | ✅ |
| Regression booking + payment | `LockerTest`, `BookingFlowTest`, `StaffTest`, `PricingTest` | ✅ |
| **Total** | `composer test` with HTTP tests | **77 tests, 178 assertions, all passing** |
| Against the real Writy | same flow with `WRITY_API_URL` set on Render | ⏳ when Writy's endpoints are live |

End-to-end in a real browser (headless Chrome, desktop 1280 px and phone 375 px, mock mode): open → close →
"How was your session?" → Save to Writy → Writy import page → story → back to WaveSpace → "In Writy" +
"Continue writing in Writy →". No JavaScript errors, no horizontal scroll at 375 px.
