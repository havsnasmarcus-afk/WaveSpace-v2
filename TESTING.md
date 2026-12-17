# Testing – WaveSpace

Two kinds of evidence: **automated** PHPUnit tests for the business logic and critical flows, and a
**manual** checklist run in the browser on desktop and phone width before every submission/demo.

## 1. Automated tests

### Run
```bash
# one-time setup (macOS)
brew install php composer postgresql@16
brew services start postgresql@16
createdb wavespace_test
psql -d wavespace_test -f schema.sql          # seeds 6 beaches, lockers, admin account

composer install
composer test:unit                            # pure logic, no database needed
composer test                                 # everything (needs wavespace_test)
```
`phpunit.xml` sets `WS_DB_DSN` to the local `wavespace_test` database, and `config/db.php` then ignores
`config/db.local.php` – so the tests can never touch the real FEUP database. Every database test runs in a
transaction that is rolled back, so the test database stays clean.

### What is covered
| File | Type | Covers (SPEC.md) |
|---|---|---|
| `tests/PricingTest.php` | unit, no DB | term discounts 1/3/12 months; card validation – Luhn, expiry, CVC, simulated decline (US2) |
| `tests/LockerTest.php` | DB | booking occupies a locker + 4-digit PIN; fully booked; revoke frees locker and removes PIN; cancel renewal keeps access; expired cancelled sub frees locker; other users cannot revoke (US1–US4) |
| `tests/BookingFlowTest.php` | DB, critical flows | browse → book → PIN + paid payment + map count −1; cancel → period ends → locker released; auto-renew charges and extends; DB rejects two active subscriptions on one locker (US1–US4) |
| `tests/StaffTest.php` | DB | NIF check digit; duplicate NIF; only admins grant admin; cannot deactivate yourself; create beach + add lockers; rented locker cannot be deleted (US6) |
| `tests/ConfigTest.php` | unit, no DB | Render `DATABASE_URL` parsing: internal/external host, SSL, encoded passwords |
| `tests/WrityClientTest.php` | unit, fake Writy | Writy integration (US7/US9): contract fields, API key + limit + beach sent, other beaches filtered, invalid stories skipped, HTML/`javascript:` links removed, 401 / 500 / non-JSON / timeout reported, fresh cache (60 s), no expired previews when Writy is down; import status: imported + continue link, 404 = pending, foreign continue link rejected, unknown status, timeout (10 s); HTTPS only, Writy-host check |
| `tests/LockerSessionTest.php` | DB | open/close locker (US8): owner only, revoked locker, close without open, double clicks change nothing, DB refuses two open sessions, history with reflections |
| `tests/ReflectionTest.php` | DB | reflections + `GET /api/v1/reflections/{id}` logic (US9): validation, closed session only, one per session, other user's session, valid fetch without personal data, token hashed, 409 reused, 410 expired / replaced, 403 other user's token / bad token, 404, token valid 30 min, no edit after import, Writy down keeps the reflection |
| `tests/ReflectionUpdateTest.php` | DB | "Update in WaveSpace" (US10): nothing changes before the owner confirms, apply (version + 1, double click safe), reject, other account cannot see/decide, version conflict (before and after the proposal), idempotent retry, superseded, expired, only the importing transfer may propose, validation, 404 |
| `tests/ReflectionApiHttpTest.php` | HTTP (local server) | the real endpoint: 401 missing / wrong key (token not burnt), 200 then 409, 404; PATCH → 202, retry → 200 same proposal, status endpoint, 409 `version_conflict`, 405 – skipped unless `WS_API_BASE` + `WS_API_KEY` are set |

### Latest run
2026-11-22 · macOS · PHP 8.6.0 · PostgreSQL 16 · PHPUnit 9.6.39 · local `wavespace_test` seeded from `schema.sql`

```
Pricing
 ✔ Monthly term has no discount
 ✔ Three month term is ten percent off
 ✔ Yearly term is twenty five percent off
 ✔ Valid card with spaces is accepted
 ✔ Card failing luhn check is rejected
 ✔ Expired card is rejected
 ✔ Bad cvc is rejected
 ✔ Simulated decline card

Locker
 ✔ Booking occupies locker and issues four digit pin
 ✔ Fully booked throws
 ✔ Revoke disables pin and frees locker
 ✔ Cancel renewal keeps access active
 ✔ Expired cancelled subscription frees locker
 ✔ Other user cannot revoke
 ✔ Card validation

Booking Flow
 ✔ Browse book and receive pin
 ✔ Cancel renewal then period ends
 ✔ Auto renew charges and extends
 ✔ Database rejects second active subscription on same locker

Staff
 ✔ Nif validation
 ✔ Create staff and reject duplicate nif
 ✔ Only admin can grant admin
 ✔ Cannot deactivate yourself
 ✔ Create beach with lockers and add more
 ✔ Rented locker cannot be deleted

Time: 00:01.651, Memory: 6.00 MB
OK (25 tests, 54 assertions)
```

### Latest run – Assignment 3 (2026-12-15)
macOS · PHP 8.6 · PostgreSQL 16 · PHPUnit 9.6 · fresh `wavespace_test` from `schema.sql` · local server in mock mode for the HTTP tests

```
WS_API_BASE=http://127.0.0.1:8099 WS_API_KEY=testkey composer test
OK (98 tests, 238 assertions)          ← after contract v1.2
composer test   (no server)
OK, 90 tests run, 5 HTTP tests skipped
```
Pricing 8 · Config 4 · WrityClient 23 · Locker 7 · BookingFlow 4 · Staff 6 · LockerSession 9 · Reflection 16 · ReflectionUpdate 13 · ReflectionApiHttp 5.
Booking and payment tests (regression) unchanged and green.

## 2. Manual test checklist

Run on the **live URL**. Desktop = Chrome full width; Phone = DevTools device toolbar, iPhone SE (375 px).
Mark ✅ / ❌ and note the bug if it fails.

| # | Screen | Steps | Expected | Desktop | Phone |
|---|---|---|---|---|---|
| 1 | Map | Open home page | Pins on all 6 beaches with free counts; side list loads (skeleton while loading) | | |✅
| 2 | Map | Click Supertubos | Shows "Fully booked", no Book button | | |✅
| 3 | Map | Click Carcavelos | Capacity, free per size, prices; Book button | | |✅
| 4 | Auth | Book while logged out | Asked to log in / register first | | |✅
| 5 | Auth | Register with bad e-mail / 5-char password | Clear field errors, nothing saved | | |❌ 
| 6 | Auth | Register valid account | Logged in, header shows name | | |✅
| 7 | Auth | Log out, log in with wrong password | Error message, not logged in | | |✅ 
| 8 | Book | Choose longboard, 3 months | Price shows −10 % | | |✅ 
| 9 | Book | Pay with `4000 0000 0000 0002` | "Payment declined", no locker taken | | |✅ 
| 10 | Book | Pay with expired date / short CVC | Field errors | | |✅ 
| 11 | Book | Pay with `4242 4242 4242 4242` | Redirect to My locker, PIN visible; map free count dropped by 1 | | |✅
| 12 | My locker | New code | Different 4-digit code shown | | |✅
| 13 | My locker | Cancel auto-renewal | Status says access until renewal date; PIN still visible | | ✅|
| 14 | My locker | Renew now | New payment in history, renewal date +1 term | | |✅ 
| 15 | My locker | Update billing with invalid / valid card | Error / new last-4 shown | | |✅ 
| 16 | My locker | Send support request (empty, then filled) | Error / confirmation | | |✅ 
| 17 | My locker | Simulate failed payment → confirm | PIN gone, status revoked; locker free again on map | | |✅ 
| 18 | Staff | Log in as customer, open `staff.html` | No Staff tab; page shows "staff only" | | |✅ 
| 19 | Staff | Log in as admin → Overview | KPIs and charts show; numbers reflect the booking above | | |✅ 
| 20 | Staff | Lockers map → add 2 lockers to a beach | Counts update on map and on customer map | | |✅ 
| 21 | Staff | New beach → click map, fill form | New pin appears for customers | | |✅ 
| 22 | Staff | Team → add staff with invalid NIF | Error; valid NIF saves | | |✅ 
| 23 | All | Stop DB / wrong password in config (local only) | Friendly error, no PHP error page | | |✅ 
| 24 | Stories | Click **Stories** in the header (desktop + phone) | Story cards with beach chip, author, date; "Read on Writy" opens Writy in a new tab | | |
| 25 | Stories | Writy asleep / integration off | Friendly message or "saved stories" notice, no broken layout; Map/Book still work | | |
| 26 | Map | Click a beach | "Stories from <beach>" shows only stories about that beach, or "No stories … yet" | | |
| 27 | My locker | **Open locker**, then click it again / refresh | "Locker #X is open · Opened <time>"; still one session | | |
| 28 | My locker | **Close locker – I've finished surfing** | "How was your session?" editor in Writy style, cursor in Title; Skip closes it | | |
| 29 | My locker | Save empty, then title + text → **Save** | errors next to the form; then saved, shown under "Surf sessions" | | |
| 30 | My locker | **Save to Writy** → Import → Back to WaveSpace | Writy import page (address bar without token) → choice "Continue writing / Back to WaveSpace"; back: "In Writy" + "Continue writing in Writy →", no "Save to Writy" button | | |
| 31 | My locker | Open the old import link again (back button) | Writy shows "already used" / "nothing to import"; no second story | | |
| 32 | My locker | Phone width 375 px: steps 27–30 | no horizontal scroll, buttons full width, readable | | |
| 33 | Writy | Import, then stay in Writy; later open My locker | session shows "In Writy" without clicking anything | | |
| 34 | Writy → Map | Publish only / then "Share preview on WaveSpace" / then "Stop sharing" | not on map / on map (that beach only) / gone again | | |
| 35 | Writy → My locker | Edit text in Writy → **Update in WaveSpace** | WaveSpace shows current vs new text; nothing changed yet | | |
| 36 | My locker | **Update in WaveSpace** / **Keep current version**, then **Back to Writy** | text replaced / unchanged; Writy shows the confirmed result | | |
| 37 | Writy → Map | Shared story → **Make private** → **Publish** again | not on the map until "Share preview on WaveSpace" is clicked again | | |
| 38 | Writy → My locker | Import fails after the token was used (e.g. WaveSpace asleep) | Writy: "Save to Writy again", no retry button; My locker: "Not confirmed by Writy" + **Save to Writy again →** works | | |

Tested by: Marcus Walter Date:22/11-26 URL: https://gnomo.fe.up.pt/~up202608623/

## 2b. Integration tests – WaveSpace ↔ Writy (Assignment 3)

Risk-based: what can go wrong when WaveSpace depends on another system (and Writy on us), and how each case is tested.
Contract: `docs/WRITY_API.md` v1.2 (our side: `docs/integration.md`). Without `WRITY_API_URL` the built-in stand-in `public/mock-writy/` plays Writy, over real HTTP.

| # | Risk | How it is tested | Expected | Result 2026-12-15 (local, mock Writy) |
|---|---|---|---|---|
| I1 | Someone without our key reads reflections | HTTP test, no / wrong `Authorization` | 401 `unauthorized`, token NOT burnt | ✅ |
| I2 | Stolen / guessed / other user's token | `ReflectionTest` 403 tests | 403 `token_mismatch` | ✅ |
| I3 | Link replayed (back button, double click) | same token twice | 200 then 409 `token_used`; Writy keeps one story | ✅ |
| I4 | Old link | `expires_at` in the past / newer transfer | 410 `token_expired` | ✅ |
| I5 | Personal data leaks to Writy | JSON checked for e-mail, name, card, PIN | none present | ✅ |
| I6 | Duplicate story in Writy | Save to Writy again after import | `continue_url`, no new transfer; edits refused | ✅ |
| I7 | Writy asleep / unreachable during "Save to Writy" | `WRITY_API_URL` = unreachable host | 503 "Writy is waking up…" after **10 s**, reflection saved | ✅ 10 s (was 20 s before fix) |
| I8 | Writy answers with junk / phishing link | `WrityClientTest` (HTML, unknown status, foreign `continue_url`) | rejected, nothing half-rendered | ✅ |
| I9 | Stories: Writy down | `WrityClientTest` stale cache; unreachable host | cached stories from DB, or friendly 503 | ✅ |
| I10 | Stories about the wrong beach | `beach_id` filter test + map panel | only that beach's stories | ✅ |
| I11 | Full flow in a browser | headless Chrome 1280 px + 375 px: open → close → write → Save to Writy → import → back | "Continue writing in Writy →", no JS errors, no horizontal scroll | ✅ |
| I12 | Regression: rest of WaveSpace | `composer test` | all green | ✅ 95 tests |
| I13 | Token leaks via URL / referrer | browser test: import page URL after arrival; `Referrer-Policy: no-referrer` | token gone from the address bar | ✅ |
| I14 | Lost response / retry | `token_used` with existing story → treated as success; new transfer mapped to the same story | one story | ✅ (stand-in) |
| I15 | Partner changes user data without consent | PATCH with valid key only | proposal stored, reflection unchanged until owner confirms | ✅ |
| I16 | Silent overwrite | old `expected_version` / change before confirmation | 409 `version_conflict` / status `conflict` | ✅ |
| I17 | Retried update creates duplicates | same Idempotency-Key twice / different body | same proposal / 422 | ✅ |
| I18 | Previews without consent | published-not-shared, private, withdrawn | not on WaveSpace | ✅ (browser test) |
| I19 | Withdrawn previews shown from cache | cache older than 60 s + Writy down | friendly 503, no old previews | ✅ |
| I20 | Against the REAL Writy | `WRITY_API_URL` + keys on Render, joint tests in `WRITY_API.md` §E | same as above | ⏳ when Writy's side is live |

## 3. UX/UI review with the LLM

Prompt used for each screen (with a screenshot at desktop and 375 px):
> "Review this screen for visual hierarchy, colour contrast (WCAG AA), spacing, consistency with the other
> screens, accessibility (labels, focus, screen readers) and behaviour on a phone-sized screen. List concrete
> problems in order of impact and propose the CSS/HTML change for each."

| Screen | Problems found by the LLM | What I changed | Compared with Assignment 1 mockup |
|---|---|---|---|
| Map | | | |
| Book | | | |
| My locker | | | |
| Staff | | | |
