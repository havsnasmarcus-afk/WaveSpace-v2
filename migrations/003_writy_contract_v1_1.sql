-- Assignment 3, contract v1.1 agreed with the Writy team (docs/WRITY_API.md):
--  * reflections get a version number (needed for "Update in WaveSpace" without silent overwrites)
--  * reflection_updates: changes proposed by Writy that the WaveSpace owner must confirm (or reject)
--  * stand-in Writy: consent-based previews (published + shared), WaveSpace origin, all transfer ids of an import
-- Run once on an existing database:  psql "<External Database URL>" -f migrations/003_writy_contract_v1_1.sql
-- Safe to run twice.
BEGIN;
SET search_path TO wavespace;

ALTER TABLE reflections ADD COLUMN IF NOT EXISTS version INTEGER NOT NULL DEFAULT 1;
DO $$ BEGIN
    ALTER TABLE reflections ADD CONSTRAINT chk_reflection_version CHECK (version >= 1);
EXCEPTION WHEN duplicate_object THEN NULL;
END $$;

-- "Update in WaveSpace": Writy proposes, the owner decides in WaveSpace. Nothing changes before confirmation.
CREATE TABLE IF NOT EXISTS reflection_updates (
    id              SERIAL PRIMARY KEY,
    reflection_id   INTEGER NOT NULL REFERENCES reflections(id) ON DELETE CASCADE,
    transfer_id     INTEGER NOT NULL REFERENCES writy_transfers(id) ON DELETE CASCADE,
    title           VARCHAR(200) NOT NULL,
    body            TEXT NOT NULL,
    base_version    INTEGER NOT NULL,
    idempotency_key VARCHAR(100) NOT NULL,
    return_url      TEXT,
    status          VARCHAR(25) NOT NULL DEFAULT 'awaiting_confirmation'
                    CHECK (status IN ('awaiting_confirmation', 'applied', 'rejected', 'conflict', 'superseded')),
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    expires_at      TIMESTAMPTZ NOT NULL,
    decided_at      TIMESTAMPTZ,
    applied_version INTEGER,
    UNIQUE (reflection_id, idempotency_key)           -- a retried request never creates a second proposal
);
CREATE INDEX IF NOT EXISTS idx_updates_reflection ON reflection_updates (reflection_id);

-- ---- stand-in Writy only ---------------------------------------------------------------------------
ALTER TABLE mock_writy_stories ADD COLUMN IF NOT EXISTS origin VARCHAR(20) NOT NULL DEFAULT 'writy';
ALTER TABLE mock_writy_stories ADD COLUMN IF NOT EXISTS published BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE mock_writy_stories ADD COLUMN IF NOT EXISTS share_on_wavespace BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE mock_writy_stories ADD COLUMN IF NOT EXISTS wavespace_version INTEGER;
ALTER TABLE mock_writy_stories ADD COLUMN IF NOT EXISTS original_created_at TIMESTAMPTZ;
ALTER TABLE mock_writy_stories ADD COLUMN IF NOT EXISTS updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW();
DO $$ BEGIN
    -- old "is_public" meant published AND visible on WaveSpace; all existing rows came from (or stand for) WaveSpace
    IF EXISTS (SELECT 1 FROM information_schema.columns
               WHERE table_schema = 'wavespace' AND table_name = 'mock_writy_stories' AND column_name = 'is_public') THEN
        UPDATE mock_writy_stories SET origin = 'wavespace', published = is_public, share_on_wavespace = is_public,
                                      original_created_at = COALESCE(original_created_at, created_at);
        ALTER TABLE mock_writy_stories DROP COLUMN is_public;
    END IF;
END $$;
DO $$ BEGIN
    ALTER TABLE mock_writy_stories ADD CONSTRAINT chk_share_needs_published CHECK (NOT share_on_wavespace OR published);
EXCEPTION WHEN duplicate_object THEN NULL;
END $$;
-- every WaveSpace transfer that led to a story (a retry with a fresh token maps to the same story)
CREATE TABLE IF NOT EXISTS mock_writy_transfers (
    id          SERIAL PRIMARY KEY,
    transfer_id INTEGER NOT NULL UNIQUE,
    story_id    INTEGER NOT NULL REFERENCES mock_writy_stories(id) ON DELETE CASCADE
);
INSERT INTO mock_writy_transfers (transfer_id, story_id)
SELECT transfer_id, id FROM mock_writy_stories WHERE transfer_id IS NOT NULL
ON CONFLICT (transfer_id) DO NOTHING;

COMMIT;
