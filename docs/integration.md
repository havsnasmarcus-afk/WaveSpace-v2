# WaveSpace ↔ Writy integration – WaveSpace's side (Assignment 3)

The **contract shared with Writy** (endpoints, fields, errors, decisions) is [`WRITY_API.md`](WRITY_API.md), v1.2.
This file describes how WaveSpace implements it, how failures are handled, and how it is tested.

| Direction | What | Endpoint | Code |
|---|---|---|---|
| Writy → WaveSpace | import a reflection | `GET /api/v1/reflections/{id}` | `public/api/v1/reflections.php` → `ReflectionService::fetchForWrity` |
| Writy → WaveSpace | propose an update | `PATCH /api/v1/reflections/{id}` | same file → `ReflectionService::requestUpdate` |
| Writy → WaveSpace | outcome of a proposal | `GET /api/v1/reflection-updates/{id}` | `public/api/v1/reflection_updates.php` → `updateStatus` |
| WaveSpace → Writy | import status | `GET {WRITY}/api/v1/imports/{transfer_id}` | `WrityClient::importStatus` |
| WaveSpace → Writy | shared previews, per beach | `GET {WRITY}/api/v1/stories?limit=&beach_id=` | `WrityClient::latest` |

User stories in `SPEC.md`: **US7** stories, **US8** open/close locker, **US9** reflection → Writy, **US10** update from Writy.

## 1. Flows

```text
 "Save to Writy" (US9)
 My locker ──save──▶ reflections (version 1) ──▶ writy_transfers (token hash, 30 min, single use)
          ◀─redirect_url─  {WRITY}/?page=import&…token…        Writy moves the token into its session, cleans the URL,
                                                               user logs in / confirms
                           ◀── GET /api/v1/reflections/{id} ── Writy's server (key + X-Transfer-Token)
                           ── 200, token used (atomic) ──────▶ private story + provenance + transfer mapping (1 transaction)
 user chooses: "Continue writing in Writy"  or  "Back to WaveSpace"
 My locker (on return OR on any later visit) ── GET {WRITY}/api/v1/imports/{transfer_id} ──▶ imported → "Continue writing in Writy →"

 "Update in WaveSpace" (US10)
 Writy story ── PATCH /api/v1/reflections/{id} (key, Idempotency-Key, transfer_id, expected_version) ──▶ reflection_updates
            ◀── 202 {update_id, confirm_url} ──   (nothing changed yet)
 browser ──▶ account.html?update=… : owner (logged in) sees current vs proposed → Update / Keep current version
            version still = expected? → applied (version+1)  : conflict (nothing overwritten)
 browser ──▶ back to Writy (&wavespace_update=…) ── GET /api/v1/reflection-updates/{id} ──▶ confirmed result
```

Rules
- **One reflection per session.** Saving again updates it (version + 1) until it is imported. After that, WaveSpace edits are
  refused. Text only comes back through an owner-confirmed update. There is never automatic sync.
- Writy only receives title, text, times, version and beach. No e-mail, name, PIN or payment data.
- A reflection is imported at most once and into one Writy account. A retry uses a fresh transfer that Writy maps to the same story.
- Previews on WaveSpace: only stories from WaveSpace that the author published **and** shared. They are public on WaveSpace (also for guests).

## 2. Data

| Table | Purpose |
|---|---|
| `locker_sessions` | open/close times. Partial unique index: one open session per locker |
| `reflections` | one per session (`session_id` unique), `version` for optimistic locking |
| `writy_transfers` | SHA-256 of the token, `expires_at` (30 min), `used_at`, Writy status + continue link. Unique "imported" per reflection |
| `reflection_updates` | proposals from Writy: text, `base_version`, `Idempotency-Key` (unique per reflection), status, 30 min |
| `writy_story_cache` | previews per beach, reused for at most 60 s (never shown when older) |
| `mock_writy_*` | the stand-in Writy only |

## 3. Failure handling ("a failing partner never breaks WaveSpace")

| Situation | What the user sees | Data |
|---|---|---|
| Writy asleep / slow (> 10 s) on "Save to Writy" | "Writy is waking up, try again in a moment. Your reflection is saved in WaveSpace." (503, after one timeout only) | saved before Writy is called |
| User never comes back from Writy | next visit to My locker re-checks quietly and shows "In Writy" | – |
| Writy's fetch failed / its DB failed after fetching (token may be used) | Writy: "Save to Writy again"; My locker shows "Not confirmed by Writy" + **Save to Writy again →** → fresh transfer, same story | – |
| Import link older than 30 min | Writy: "expired, click Save to Writy again" (410) | reflection unchanged |
| Writy down, previews fetched < 60 s ago | those previews (the normal cache) | `writy_story_cache` |
| Writy down longer | "Writy is waking up, try again in a moment." – old previews are never shown (an author may have withdrawn one) | – |
| Writy sends junk / foreign links / HTML / > 1 MB | rejected, same friendly message | – |
| Misconfigured `WRITY_API_URL` (not https) | same friendly message, logged, never a 500 | – |
| WaveSpace asleep during "Update in WaveSpace" | Writy: "your writing is safe in Writy, try again" | nothing changed |
| Booking, payment, PIN, open/close | always work. They never call Writy. | – |

## 4. Security

- Separate keys per direction, only in Render environment variables: `WAVESPACE_API_KEY` (incoming), `WRITY_API_KEY`
  (outgoing), plus `WRITY_API_URL` and `WAVESPACE_URL`. The first incoming key was published in the first brief (public repo history), so it was
  replaced with a fresh one for v1.2 (17 Dec 2026). Rotating = changing `WAVESPACE_API_KEY` on Render and telling Writy, no code change.
- Logs never contain reflection text: Apache logs only method + path; the API error log uses `ws_safe_log_message()`,
  which drops PostgreSQL's `DETAIL: Failing row contains (…)` and caps the line at 300 characters (ConfigTest).
- Incoming key compared with `hash_equals`, checked **before** anything else, so a wrong key never uses up a token.
- Input limits (contract §B0): IDs and versions must be positive 32-bit integers (checked before any SQL, so a huge id is a
  404/422, never a database error), title ≤ 200, body ≤ 20 000 characters, request body ≤ 256 KB (413).
- Tokens: `random_bytes(32)`, stored as SHA-256, 30 min, single use (check-and-use in one `UPDATE`); a new transfer cancels older ones.
  They travel in a header (`X-Transfer-Token`), never in our logs. Writy moves the token from its URL into its session. JSON responses send `Referrer-Policy: no-referrer`.
- An update from Writy needs: the key, a `transfer_id` that really imported this reflection, the right version, **and** the
  owner's confirmation while logged in to WaveSpace (CSRF-protected). Another account gets 403.
- Outgoing calls: HTTPS only (http just for localhost tests), 10 s timeout, ≤ 1 MB, no redirects followed, every answer validated.
- `return_url`s: ours only accepted by Writy on our host; Writy's only accepted by us on Writy's host (no open redirects).
- All external text escaped with `esc()`, HTML stripped, links limited to http(s).

## 5. The stand-in Writy (`public/mock-writy/`)

While `WRITY_API_URL` is unset, `/mock-writy/` plays Writy, following `WRITY_API.md` v1.2 over real HTTP:
- token moved into its own session and a clean URL
- CSRF on its forms
- import with dedupe and transfer mapping in one transaction
- the "continue / back" choice after import
- publish, plus a separate "share on WaveSpace" consent
- "Update in WaveSpace"

It switches itself off (404) as soon as `WRITY_API_URL` is set. One demo-only shortcut: it clears WaveSpace's preview cache when
sharing changes, so the demo updates at once. With the real Writy, a change shows within 60 s.

## 6. Versioning

`/api/v1/…`: within v1 only additive changes; clients ignore unknown fields; breaking → `/api/v2/…`.
v1.1 added `version`, `updated_at`, the PATCH and the reflection-updates endpoint. Contract changes are made together in
`WRITY_API.md`, this file, the tests and `public/mock-writy/`.

## 7. Tests and results (15 Dec 2026)

Run: `composer test`. With HTTP tests: start the local server (see `tests/ReflectionApiHttpTest.php`), then
`WS_API_BASE=http://127.0.0.1:8099 WS_API_KEY=testkey composer test`.

| Requirement | Test(s) | Result |
|---|---|---|
| Open/close only by owner, no double changes | `LockerSessionTest` (9 tests) | ✅ |
| Import API: valid, no personal data, version | `ReflectionTest::testValidRequest…`, `ReflectionUpdateTest::testImportResponseCarriesTheVersion`, HTTP `testValidThenReused` | ✅ |
| Wrong / missing key → 401 (token not used up) | HTTP `testMissingKeyGives401`, `testWrongKeyGives401AndDoesNotBurnTheToken`, PATCH without key | ✅ |
| Token: 30 min, expired 410, reused 409, other user 403, unknown 404 | `ReflectionTest` | ✅ |
| No duplicates, one account | `testImportedReflectionIsLockedSoNoDuplicateIsCreated`; stand-in dedupe + transfer mapping (browser test) | ✅ |
| Update: nothing changes before confirmation | `ReflectionUpdateTest::testProposalChangesNothingUntilTheOwnerConfirms` | ✅ |
| Update: owner applies / rejects / double click | `testOwnerAppliesAndVersionGoesUp`, `testOwnerCanReject` | ✅ |
| Update: other account cannot see or decide | `testAnotherUserCanNeitherSeeNorDecide` | ✅ |
| Update: version conflicts, idempotent retries, superseded, expired, wrong transfer, validation | 7 more `ReflectionUpdateTest` tests + HTTP `testUpdateInWaveSpaceOverHttp` | ✅ |
| Writy slow / down / junk / previews > 60 s / not https | `WrityClientTest` (23 tests), `testWrityBeingDownNeverLosesTheReflection` | ✅ |
| Regression booking + payment | `LockerTest`, `BookingFlowTest`, `StaffTest`, `PricingTest` | ✅ |
| **Total** | `composer test` with HTTP tests | **99 tests, 243 assertions, all passing** |
| Against the real Writy | `WRITY_API_URL` + `WRITY_API_KEY` on Render, joint tests in `WRITY_API.md` §E | ⏳ when Writy's side is live |

Browser end-to-end (headless Chrome, 1280 px and 375 px, stand-in Writy):
1. close locker → write → Save to Writy
2. the import URL has no token after the redirect
3. import → choose "stay in Writy"
4. My locker later shows "In Writy" by itself
5. private and published-but-not-shared stories are **not** on the map; shared ones are; withdrawn ones disappear
6. edit in Writy → Update in WaveSpace → confirmation screen → applied → back in Writy: "WaveSpace confirmed"

No JavaScript errors, no horizontal scroll.
