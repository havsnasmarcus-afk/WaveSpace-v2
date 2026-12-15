-- Assignment 3: surf sessions (simulated locker open/close), reflections, transfers to Writy, Writy story cache.
-- Run once on an existing database:  psql "<External Database URL>" -f migrations/002_sessions_reflections.sql
-- Times are TIMESTAMPTZ so the API can return exact ISO 8601 / UTC values.
BEGIN;
SET search_path TO wavespace;

-- One row per time the locker is opened. The locker is open while closed_at IS NULL.
CREATE TABLE IF NOT EXISTS locker_sessions (
    id              SERIAL PRIMARY KEY,
    subscription_id INTEGER NOT NULL REFERENCES subscriptions(id) ON DELETE CASCADE,
    user_id         INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    opened_at       TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    closed_at       TIMESTAMPTZ,
    CHECK (closed_at IS NULL OR closed_at >= opened_at)
);
-- Double clicks / two tabs can never open the same locker twice
CREATE UNIQUE INDEX IF NOT EXISTS uq_open_session_per_subscription ON locker_sessions (subscription_id) WHERE closed_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_sessions_user ON locker_sessions (user_id);

-- "How was your session?" – at most one reflection per session (further writing continues in Writy)
CREATE TABLE IF NOT EXISTS reflections (
    id         SERIAL PRIMARY KEY,
    session_id INTEGER NOT NULL UNIQUE REFERENCES locker_sessions(id) ON DELETE CASCADE,
    user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    title      VARCHAR(200) NOT NULL,
    body       TEXT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- One-time transfer tokens for "Save to Writy". Only the SHA-256 hash of the token is stored.
CREATE TABLE IF NOT EXISTS writy_transfers (
    id            SERIAL PRIMARY KEY,
    reflection_id INTEGER NOT NULL REFERENCES reflections(id) ON DELETE CASCADE,
    user_id       INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash    CHAR(64) NOT NULL UNIQUE,
    created_at    TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    expires_at    TIMESTAMPTZ NOT NULL,
    used_at       TIMESTAMPTZ,
    writy_status  VARCHAR(10) NOT NULL DEFAULT 'pending' CHECK (writy_status IN ('pending', 'imported', 'failed')),
    continue_url  TEXT,
    checked_at    TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS idx_transfers_reflection ON writy_transfers (reflection_id);
-- A reflection can be imported into Writy only once (no duplicate stories)
CREATE UNIQUE INDEX IF NOT EXISTS uq_imported_per_reflection ON writy_transfers (reflection_id) WHERE writy_status = 'imported';

-- Last good answer from Writy's stories API (Render's disk is wiped when the service sleeps, so not a file)
CREATE TABLE IF NOT EXISTS writy_story_cache (
    id        SERIAL PRIMARY KEY,
    cache_key VARCHAR(60) NOT NULL UNIQUE,
    payload   JSONB NOT NULL,
    saved_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Demo stand-in for Writy (used only while WRITY_API_URL is not set): what the mock "imported"
CREATE TABLE IF NOT EXISTS mock_writy_stories (
    id            SERIAL PRIMARY KEY,
    transfer_id   INTEGER UNIQUE REFERENCES writy_transfers(id) ON DELETE CASCADE,
    reflection_id INTEGER UNIQUE REFERENCES reflections(id) ON DELETE CASCADE,  -- Writy-side dedupe: one story per reflection
    title         VARCHAR(200) NOT NULL,
    body          TEXT NOT NULL,
    author        VARCHAR(80) NOT NULL DEFAULT 'Demo writer',
    beach_id      INTEGER REFERENCES locations(id) ON DELETE SET NULL,
    is_public     BOOLEAN NOT NULL DEFAULT FALSE,
    created_at    TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

COMMIT;
