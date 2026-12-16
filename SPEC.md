# SPEC – WaveSpace (smart surf-locker rental)

Based on the user stories of Assignment 1. This file is the source of truth for what the MVP must do;
`CLAUDE.md` says how to build it. Each criterion is marked with the test that checks it
(**[A]** automated PHPUnit test, **[M]** manual check in `TESTING.md`).

## 1. Product
- **Audience:** local surfers and coastal commuters with no storage close to the beach.
- **Problem:** carrying boards every day is a hassle, surf shops have short opening hours, and there is no
  secure 24/7 storage next to the best spots.
- **Solution:** a web platform to find a beach, rent a locker on a monthly subscription, and open it 24/7
  with a 4-digit code.

## 2. MVP scope
**In:** accounts (register/login/logout) · beach map with real-time availability · booking + simulated card
payment · 4-digit access code · subscription management · support request · staff dashboard and inventory.

**Out (later):** real payment provider, real lock hardware, e-mail/SMS notifications, profile editing,
password reset, multiple languages, reviews.

## 3. User stories and acceptance criteria

### US1 – Find a locker (Must)
*As a surfer, I want to see available lockers per beach so that I can pick one close to my surf spot.*
- Map shows a pin for every beach; the pin shows how many lockers are free right now. [M]
- Selecting a beach shows total capacity and free units per size (shortboard / longboard) and the monthly price. [A `BookingFlowTest::testBrowseBookAndReceivePin`] [M]
- A beach (or size) with no free lockers shows **"Fully booked"** and cannot be booked. [A `LockerTest::testFullyBookedThrows`] [M]

### US2 – Subscribe and pay (Must)
*As a customer, I want to subscribe with my card so that my locker is reserved immediately.*
- Booking requires being logged in; a visitor can register or log in inside the flow. [M]
- Terms: 1 month (list price), 3 months (−10 %), 12 months (−25 %). [A `PricingTest`]
- Card is validated (Luhn, future MM/YY, 3–4 digit CVC). `4242 4242 4242 4242` succeeds,
  `4000 0000 0000 0002` is declined with a clear message. [A `PricingTest`, `LockerTest::testCardValidation`] [M]
- On success: the locker goes Available → Occupied, a subscription and a *paid* payment are stored,
  and the user lands on "My locker". [A `BookingFlowTest::testBrowseBookAndReceivePin`]
- Two people can never get the same locker (row lock + DB unique index). [A `BookingFlowTest::testDatabaseRejectsSecondActiveSubscriptionOnSameLocker`]

### US3 – Access code (Must)
*As a subscriber, I want to see my locker's PIN online so that I can open it at any time.*
- "My locker" shows the beach, locker number and a 4-digit PIN **only** while the subscription is active. [A `LockerTest::testBookingOccupiesLockerAndIssuesFourDigitPin`] [M]
- The user can generate a new code. [M]
- **Simulated failed payment:** a demo button immediately revokes the PIN, ends access and frees the locker. [A `LockerTest::testRevokeDisablesPinAndFreesLocker`] [M]
- Nobody can act on another user's subscription. [A `LockerTest::testOtherUserCannotRevoke`]

### US4 – Manage subscription (Should)
*As a subscriber, I want to manage my plan online so that I can stop renewal or change my card.*
- One-click cancel auto-renewal; access stays active until the renewal date, then the locker is released. [A `LockerTest::testCancelRenewalKeepsAccessActive`, `BookingFlowTest::testCancelRenewalThenPeriodEnds`]
- Renew now: pay the next term early – adds a payment, extends the renewal date by one term and switches auto-renewal back on. [M]
- On the renewal date an auto-renewing subscription is charged again and extended by one term. [A `BookingFlowTest::testAutoRenewChargesAndExtends`]
- Update the billing card (validated, only last 4 digits stored). [M]
- Payment history lists every charge with date, amount and status. [M]
- Send a support request (topic + message) linked to the locker. [M]

### US5 – Staff dashboard (Should)
*As an operator, I want to see occupancy and revenue so that I can track the business.*
- Only `staff`/`admin` accounts see the Staff tab; the API returns 403 for anyone else. [M]
- Overview: occupancy % overall and per beach, MRR, active subscribers, revenue last 30 days vs previous 30,
  new subscriptions, failed payments, pending cancellations, support requests. [M]

### US6 – Manage inventory and team (Could – built after the core)
*As an admin, I want to manage beaches, lockers and staff so that the network can grow without SQL.*
- Create a beach on the map with prices and starting locker counts; add lockers; edit a beach. [A `StaffTest::testCreateBeachWithLockersAndAddMore`]
- A locker that has ever been rented cannot be deleted. [A `StaffTest::testRentedLockerCannotBeDeleted`]
- Create/edit staff with a valid Portuguese NIF (check digit), unique e-mail and NIF. [A `StaffTest::testNifValidation`, `testCreateStaffAndRejectDuplicateNif`]
- Only admins can grant the admin role; nobody can deactivate or demote themselves; inactive accounts cannot log in. [A `StaffTest::testOnlyAdminCanGrantAdmin`, `testCannotDeactivateYourself`]

### US7 – Stories from Writy (Assignment 3 – integration)
*As a surfer, I want to read stories from the Writy writing community inside WaveSpace so that I get to know the
beaches and the people who surf them.*
- A **Stories** tab in the header, for everyone (no login). [M]
- Stories come from Writy's REST API, called by WaveSpace's server with an API key; the browser never calls Writy. Contract: `docs/WRITY_API.md` (v1.2). [A `WrityClientTest::testSendsApiKeyAndLimit`, `testValidStoryFollowsTheContract`]
- Each story shows title, author, date, a short excerpt, the WaveSpace beach it is about (if tagged) and a "Read on Writy" link. [M]
- Bad data from Writy is cleaned or skipped: no HTML, no `javascript:` links, stories without id/title hidden. [A `testStoriesWithoutIdOrTitleAreSkipped`, `testHtmlIsStrippedAndLongTextShortened`, `testDangerousLinksAndBadFieldsAreDropped`]
- Only stories that came from WaveSpace, are published in Writy **and** that the author chose to share on WaveSpace (consent, can be withdrawn) are shown. Previews are public; never full texts or private stories. [M]
- Each beach on the map shows up to 3 stories written about that beach (`beach_id`). [A `testStoryAboutAnotherBeachIsNeverShownOnThisBeach`] [M]
- If Writy is down, slow (> 10 s), refuses the key or breaks the format, WaveSpace shows a friendly message – never previews older than 60 s (an author may have withdrawn one) – and the rest of WaveSpace keeps working. [A `testExpiredPreviewsAreNotShownWhenWrityIsDown`, `testExpiredPreviewsAreReplacedByLiveOnes`, `testTimeoutWithoutCacheIsReported`, `testWrongApiKeyIsReported`, `testNonJsonAnswerBreaksTheContract`] [M]

### US8 – Open and close my locker (Assignment 3)
*As a surfer, I want to open my locker from my phone and close it when I'm done, so that I can start and end a surf session.*
- "Open locker" on an active locker stores the open time and shows "Locker #X is open" with the time. [A `LockerSessionTest::testOwnerCanOpenAndClose`] [M]
- "Close locker – I've finished surfing" ends the session. [A same] [M]
- Only the owner can open/close; revoked lockers cannot be opened. [A `testOnlyTheOwnerCanOpen`, `testOnlyTheOwnerCanClose`, `testRevokedLockerCannotBeOpened`]
- Double clicks and page refreshes never change the state twice (one open session per locker, enforced by a partial unique index). [A `testDoubleClickOnOpenDoesNotCreateASecondSession`, `testDoubleClickOnCloseKeepsTheFirstCloseTime`, `testDatabaseRefusesTwoOpenSessionsForOneLocker`]

### US9 – Reflect on my session and continue in Writy (Assignment 3 – integration)
*As a surfer, I want to write down how my session was and keep writing it in Writy.*
- After closing, "How was your session?" asks for a title and text, styled like Writy's editor; it can be skipped. [M]
- One reflection per session. "Save" keeps it in WaveSpace only; saving again updates it. [A `ReflectionTest::testOneReflectionPerSessionSavingAgainUpdatesIt`, `testOnlyAfterTheLockerIsClosed`, `testTitleAndBodyAreRequired`]
- "Save to Writy" saves in WaveSpace first, then sends the user to Writy's import page with a one-time token (random, 30 min, single use). [A `testTokenIsStoredOnlyAsAHash`, `testTokenIsValidForThirtyMinutes`, `testNewTransferCancelsTheOldLink`] [M]
- If the import failed after Writy may have used the token, the session shows "Not confirmed by Writy" and **Save to Writy again →**, which starts a fresh transfer (a token is never reused). [M]
- After importing, the user chooses on Writy: continue writing there, or back to WaveSpace. If they stay in Writy, My locker finds out by itself on the next visit. [M]
- Writy's server fetches it from `GET /api/v1/reflections/{id}` with our API key + the token: 401 bad key, 403 token not for this reflection, 404, 409 reused, 410 expired; no personal data in the answer. [A `ReflectionTest`, `ReflectionApiHttpTest`]
- Back in WaveSpace, our server asks Writy whether the import happened; then the session shows "Continue writing in Writy →" instead of "Save to Writy" – never a second copy. Edits in Writy are not synced back. [A `testImportedReflectionIsLockedSoNoDuplicateIsCreated`, `WrityClientTest::testImportedReturnsContinueLink`] [M]
- If Writy is asleep: "Writy is waking up, try again in a moment" – the reflection stays saved. [A `testWrityBeingDownNeverLosesTheReflection`, `testSlowWrityDuringImportCheckIsReported`] [M]
- Saved reflections are shown next to their session in "Surf sessions" on My locker. [A `LockerSessionTest::testHistoryListsSessionsWithTheirReflection`] [M]

### US10 – Update my reflection from Writy (Assignment 3 – integration, explicit only)
*As a surfer who kept writing in Writy, I want to choose to copy the new text back to my WaveSpace reflection.*
- "Update in WaveSpace" in Writy only **proposes** the change (`PATCH /api/v1/reflections/{id}`); nothing changes until I confirm it in WaveSpace while logged in. [A `ReflectionUpdateTest::testProposalChangesNothingUntilTheOwnerConfirms`] [M]
- WaveSpace shows the current and the proposed text side by side: "Update in WaveSpace" or "Keep current version"; then a link back to Writy, which shows the confirmed result. [A `testOwnerAppliesAndVersionGoesUp`, `testOwnerCanReject`] [M]
- Never a silent overwrite: if the reflection changed since Writy read it, the update is refused as a conflict. [A `testStaleVersionIsAConflictNotAnOverwrite`, `testChangeBetweenProposalAndConfirmationIsAConflict`]
- Only the owner can see or decide; only the transfer that imported the reflection may propose; retries with the same Idempotency-Key never create a second proposal; proposals expire after 30 min. [A `testAnotherUserCanNeitherSeeNorDecide`, `testOnlyTheImportingTransferMayPropose`, `testRetryWithSameIdempotencyKeyReturnsTheSameProposal`, `testExpiredProposalCannotBeApplied`]
- No automatic sync and no change of visibility. [M]

## 4. Data model (see `schema.sql`)
| Table | Primary key | Foreign keys | Purpose |
|---|---|---|---|
| `users` | `id` | – | customers, staff and admins (`role`), unique e-mail, optional unique NIF |
| `locations` | `id` | – | beaches with coordinates and monthly prices (cents) per board size |
| `lockers` | `id` | `location_id → locations` (CASCADE) | one physical locker, size, `available`/`occupied`; label unique per beach |
| `subscriptions` | `id` | `user_id → users` (CASCADE), `locker_id → lockers` (RESTRICT) | rental: status, PIN, term, prices, renewal date, auto-renew, card last 4 |
| `payments` | `id` | `subscription_id → subscriptions` (CASCADE) | every charge, `paid`/`failed` |
| `support_requests` | `id` | `user_id → users` (CASCADE), `subscription_id → subscriptions` (SET NULL) | help form messages |
| `locker_sessions` | `id` | `subscription_id → subscriptions` (CASCADE), `user_id → users` (CASCADE) | open/close times; one open session per locker |
| `reflections` | `id` | `session_id → locker_sessions` (CASCADE, unique), `user_id → users` (CASCADE) | one reflection per session, `version` against silent overwrites |
| `reflection_updates` | `id` | `reflection_id → reflections` (CASCADE), `transfer_id → writy_transfers` (CASCADE) | changes proposed by Writy, waiting for the owner; unique Idempotency-Key per reflection |
| `writy_transfers` | `id` | `reflection_id → reflections` (CASCADE), `user_id → users` (CASCADE) | one-time tokens (SHA-256), expiry, use, Writy import status |
| `writy_story_cache` | `id` | – | last good answer from Writy's stories API (fallback) |
| `mock_writy_stories`, `mock_writy_transfers` | `id` | `reflection_id` (CASCADE), `beach_id → locations` (SET NULL), `story_id` (CASCADE) | only for the demo stand-in of Writy |

Key invariants enforced by the database: PIN present ⇔ status `active`; at most one `active`
subscription per locker (partial unique index); prices > 0; term ∈ {1, 3, 12}.

## 5. Non-functional
- Works on a 375 px wide phone and on desktop. Text contrast ≥ 4.5:1. Keyboard usable.
- All errors shown to the user in plain language; the API never returns an HTML error page.
- Publicly reachable at the FEUP address and usable by other applications through the JSON API.
