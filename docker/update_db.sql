-- =============================================================================
-- update_db.sql — Migrazioni schema per DB esistenti (opzionale)
-- =============================================================================
-- Questo file viene eseguito dall'entrypoint del container ad ogni riavvio,
-- MA solo se il contenuto è cambiato (tracking via hash SHA256 nella tabella
-- _applied_db_updates). Se il file contiene solo commenti/whitespace, viene
-- saltato automaticamente.
--
-- Come usarlo:
--   1. Copia qui il SQL della migrazione (es. da /migration/xxx.sql)
--   2. Ricostruisci l'immagine: docker build -t dsc-instance:base portal/docker/
--   3. Riavvia il container: docker restart dsc-{slug}
--   4. L'entrypoint esegue il SQL e registra l'hash — non verrà ri-eseguito
--      finché il contenuto non cambia di nuovo.
--
-- Per applicare PIÙ migrazioni cumulative: appendi il nuovo SQL in fondo a
-- questo file. L'hash cambierà e l'intero file verrà ri-eseguito. Assicurati
-- che le istruzioni siano idempotenti (es. ALTER TABLE ... IF EXISTS).
-- =============================================================================

-- Star Comms net reuse: archive UID column on discord_event_squads.
-- Allows squads to restore a previously-archived Star Comms net (preserving
-- PTT/config) instead of creating a new one on event publish.
ALTER TABLE discord_event_squads
    ADD COLUMN IF NOT EXISTS starcomms_archive_uid VARCHAR(64) DEFAULT NULL;

CREATE INDEX IF NOT EXISTS idx_discord_event_squads_starcomms_archive_uid
    ON discord_event_squads (starcomms_archive_uid)
    WHERE starcomms_archive_uid IS NOT NULL;

-- ---------------------------------------------------------------------------
-- Sposta db_backups + 13 tabelle archive_* nello schema dedicato `archive`.
-- Idempotente: controlla information_schema prima di spostare. ALTER TABLE
-- ... SET SCHEMA sposta automaticamente indici e FK nello schema di dest.
-- La FK created_by su users(id) resta valida come FK cross-schema.
-- ---------------------------------------------------------------------------
CREATE SCHEMA IF NOT EXISTS archive;

DO $$
DECLARE
    t TEXT;
    tables_to_move TEXT[] := ARRAY[
        'db_backups',
        'archive_bank_transactions',
        'archive_operations',
        'archive_asset_logs',
        'archive_assets',
        'archive_user_credits',
        'archive_users_vehicles',
        'archive_discord_events',
        'archive_discord_event_squads',
        'archive_discord_event_squad_members',
        'archive_discord_event_signups',
        'archive_discord_event_assignments',
        'archive_notifications',
        'archive_system_logs'
    ];
    tbl_schema TEXT;
BEGIN
    FOREACH t IN ARRAY tables_to_move LOOP
        SELECT table_schema INTO tbl_schema
        FROM information_schema.tables
        WHERE table_name = t
          AND table_schema IN ('public', 'archive')
        LIMIT 1;

        IF tbl_schema = 'public' THEN
            EXECUTE format('ALTER TABLE public.%I SET SCHEMA archive', t);
            RAISE NOTICE 'Spostata tabella % nello schema archive', t;
        ELSIF tbl_schema = 'archive' THEN
            RAISE NOTICE 'Tabella % già nello schema archive — skip', t;
        ELSE
            RAISE NOTICE 'Tabella % non trovata — skip', t;
        END IF;
    END LOOP;
END $$;

-- ---------------------------------------------------------------------------
-- Event sharing: add columns to discord_events + create collab_relay_nets.
-- ---------------------------------------------------------------------------
ALTER TABLE discord_events ADD COLUMN IF NOT EXISTS collab_share_id INTEGER DEFAULT NULL;
ALTER TABLE discord_events ADD COLUMN IF NOT EXISTS is_shared_copy SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE discord_events ADD COLUMN IF NOT EXISTS collab_last_sync TIMESTAMPTZ;

COMMENT ON COLUMN discord_events.collab_share_id IS 'References portal collab_event_shares.id (app-enforced, no FK since cross-DB). NULL = not shared.';
COMMENT ON COLUMN discord_events.is_shared_copy IS '1 = this event was created from a shared event invite. 0 = original or non-shared.';
COMMENT ON COLUMN discord_events.collab_last_sync IS 'Last time event_data was pulled from portal (for metadata sync tracking). NULL = never synced.';

CREATE TABLE IF NOT EXISTS collab_relay_nets (
    id                      SERIAL       PRIMARY KEY,
    event_id                INTEGER      NOT NULL,
    partner_org_id          INTEGER      NOT NULL,
    partner_squad_name      TEXT         NOT NULL,
    starcomms_net_uid       VARCHAR(64),
    created_at              TIMESTAMPTZ  NOT NULL DEFAULT NOW(),

    CONSTRAINT collab_relay_nets_unique
        UNIQUE (event_id, partner_org_id, partner_squad_name),
    CONSTRAINT collab_relay_nets_event_fk
        FOREIGN KEY (event_id) REFERENCES discord_events(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_collab_relay_nets_event ON collab_relay_nets (event_id);
CREATE INDEX IF NOT EXISTS idx_collab_relay_nets_org   ON collab_relay_nets (partner_org_id);

-- ---------------------------------------------------------------------------
-- Star Comms sharing: add share_starcomms flag to collab_settings (portal DB).
-- Self-declaration: container gates the checkbox on isNetGenerationActive().
-- NOTE: this migration targets the PORTAL collab_db, not the container DB.
--   sudo -u postgres psql -d collab_db -c "ALTER TABLE collab_settings
--   ADD COLUMN IF NOT EXISTS share_starcomms BOOLEAN NOT NULL DEFAULT false;"
-- Applied separately via portal/migration/collab_add_share_starcomms.sql.

-- ---------------------------------------------------------------------------
-- Event sharing: per-category shareable flag.
-- When false (default), events in this category cannot be shared cross-org.
-- Admins opt-in categories for sharing via /admin/events.
-- ---------------------------------------------------------------------------
ALTER TABLE discord_events_category
    ADD COLUMN IF NOT EXISTS shareable BOOLEAN NOT NULL DEFAULT false;

-- ---------------------------------------------------------------------------
-- Star Comms relay launcher URLs: add uri_link_id + launcher_url columns
-- to collab_relay_nets (host-side local tracking of minted URI launch links).
-- The host mints a Star Comms launcher link per partner net so partner-org
-- members can reach the host's shard. NULL = not minted (host lacks URI scopes).
-- ---------------------------------------------------------------------------
ALTER TABLE collab_relay_nets ADD COLUMN IF NOT EXISTS uri_link_id  VARCHAR(64);
ALTER TABLE collab_relay_nets ADD COLUMN IF NOT EXISTS launcher_url TEXT;
ALTER TABLE collab_relay_nets ADD COLUMN IF NOT EXISTS direct_uri TEXT;

COMMENT ON COLUMN collab_relay_nets.uri_link_id IS 'Star Comms URI link id (uri_...) for the launcher, if minted. NULL = not minted or scope missing.';
COMMENT ON COLUMN collab_relay_nets.launcher_url IS 'Full launcher URL (https://star-comms.org/launch?...) for partner guest access. NULL = not minted.';
COMMENT ON COLUMN collab_relay_nets.direct_uri IS 'Direct starcomms:// protocol URI (opens desktop client immediately). NULL = not minted; fall back to launcher_url (web launcher page).';