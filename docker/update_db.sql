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

-- ---------------------------------------------------------------------------
-- Star Comms per-event net isolation: tag + per-event leader net UID.
-- When another event is simultaneously active with the same squad names, the
-- second event gets a tag (auto-generated from its title, e.g. "OP-STORM") and
-- its local nets are named "[TAG] SquadName" to avoid collisions. The per-event
-- leader net UID is set when the permanent leader net is in use by another
-- active event. Both columns are cleared after archive + safety delay.
-- ---------------------------------------------------------------------------
ALTER TABLE discord_events
    ADD COLUMN IF NOT EXISTS starcomms_event_tag      VARCHAR(64) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS starcomms_leader_net_uid VARCHAR(64) DEFAULT NULL;

COMMENT ON COLUMN discord_events.starcomms_event_tag IS 'Auto-generated tag from event title (e.g. "OP-STORM"). When set, local nets are prefixed [TAG] to isolate from other active events. NULL = no conflict, use base names.';
COMMENT ON COLUMN discord_events.starcomms_leader_net_uid IS 'Per-event leader net UID (e.g. for "[TAG] HEADQR"). NULL = use permanent leader net (system_settings.starcomms_leader_net_uid). Cleared after archive.';

-- ===========================================================================
-- SCW (Star Citizen Wiki) tables — added for existing containers that were
-- created before the UEX→SCW migration. In new containers these tables are
-- created by setup_db.sql; in existing containers they must be added here.
-- All statements are idempotent (IF NOT EXISTS).
-- ===========================================================================

CREATE TABLE IF NOT EXISTS public.scw_vehicles (
    id integer NOT NULL,
    uuid uuid NOT NULL,
    name character varying(255) NOT NULL,
    slug character varying(255),
    game_name character varying(255),
    class_name character varying(255),
    manufacturer_code character varying(16),
    manufacturer_name character varying(128),
    chassis_id integer,
    size_class integer,
    career character varying(64),
    role character varying(128),
    is_spaceship boolean DEFAULT false,
    is_vehicle boolean DEFAULT false,
    is_gravlev boolean DEFAULT false,
    is_power_suit boolean DEFAULT false,
    cargo_capacity numeric,
    crew_min integer,
    crew_max integer,
    health numeric,
    shield_hp numeric,
    speed_scm numeric,
    speed_max numeric,
    pledge_price numeric,
    msrp numeric,
    pledge_url text,
    photo_url text,
    raw_json jsonb,
    updated_at timestamp with time zone DEFAULT now()
);

CREATE TABLE IF NOT EXISTS public.scw_items (
    id integer NOT NULL,
    uuid uuid NOT NULL,
    name character varying(255) NOT NULL,
    slug character varying(255),
    class_name character varying(255),
    type character varying(64),
    sub_type character varying(64),
    classification character varying(128),
    classification_label character varying(128),
    manufacturer_code character varying(16),
    manufacturer_name character varying(128),
    size integer,
    mass numeric,
    rarity character varying(32),
    description text,
    photo_url text,
    raw_json jsonb,
    updated_at timestamp with time zone DEFAULT now()
);

CREATE TABLE IF NOT EXISTS public.scw_commodities (
    id integer NOT NULL,
    uuid uuid NOT NULL,
    name character varying(255) NOT NULL,
    slug character varying(255),
    key character varying(128),
    display_name character varying(255),
    description text,
    commodity_groups jsonb,
    is_mineable boolean DEFAULT false,
    kind character varying(64),
    density_g_per_cc numeric,
    photo_url text,
    raw_json jsonb,
    updated_at timestamp with time zone DEFAULT now()
);

CREATE TABLE IF NOT EXISTS public.scw_locations (
    id integer NOT NULL,
    uuid uuid NOT NULL,
    name character varying(255) NOT NULL,
    slug character varying(255),
    type_name character varying(64),
    classification character varying(64),
    parent_name character varying(128),
    parent_type character varying(64),
    star_system_name character varying(128),
    designation character varying(255),
    description text,
    photo_url text,
    radar_contact_type character varying(64),
    amenities jsonb DEFAULT '[]'::jsonb,
    raw_json jsonb,
    updated_at timestamp with time zone DEFAULT now()
);

CREATE TABLE IF NOT EXISTS public.scw_manufacturers (
    code character varying(16) NOT NULL,
    name character varying(128) NOT NULL,
    uuid uuid,
    logo_url text
);

CREATE TABLE IF NOT EXISTS public.scw_vehicle_loaners (
    vehicle_uuid uuid NOT NULL,
    loaner_uuid uuid NOT NULL
);

-- Sequences (idempotent — CREATE SEQUENCE IF NOT EXISTS)
CREATE SEQUENCE IF NOT EXISTS public.scw_vehicles_id_seq
    AS integer START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1;
CREATE SEQUENCE IF NOT EXISTS public.scw_items_id_seq
    AS integer START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1;
CREATE SEQUENCE IF NOT EXISTS public.scw_commodities_id_seq
    AS integer START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1;
CREATE SEQUENCE IF NOT EXISTS public.scw_locations_id_seq
    AS integer START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1;

-- Link sequences to table columns (idempotent — safe to repeat)
ALTER TABLE public.scw_vehicles ALTER COLUMN id SET DEFAULT nextval('public.scw_vehicles_id_seq'::regclass);
ALTER TABLE public.scw_items ALTER COLUMN id SET DEFAULT nextval('public.scw_items_id_seq'::regclass);
ALTER TABLE public.scw_commodities ALTER COLUMN id SET DEFAULT nextval('public.scw_commodities_id_seq'::regclass);
ALTER TABLE public.scw_locations ALTER COLUMN id SET DEFAULT nextval('public.scw_locations_id_seq'::regclass);

-- Primary keys (use DO block for idempotency — ADD CONSTRAINT doesn't support IF NOT EXISTS)
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_vehicles_pkey') THEN
        ALTER TABLE public.scw_vehicles ADD CONSTRAINT scw_vehicles_pkey PRIMARY KEY (id);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_vehicles_uuid_key') THEN
        ALTER TABLE public.scw_vehicles ADD CONSTRAINT scw_vehicles_uuid_key UNIQUE (uuid);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_items_pkey') THEN
        ALTER TABLE public.scw_items ADD CONSTRAINT scw_items_pkey PRIMARY KEY (id);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_items_uuid_key') THEN
        ALTER TABLE public.scw_items ADD CONSTRAINT scw_items_uuid_key UNIQUE (uuid);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_commodities_pkey') THEN
        ALTER TABLE public.scw_commodities ADD CONSTRAINT scw_commodities_pkey PRIMARY KEY (id);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_commodities_uuid_key') THEN
        ALTER TABLE public.scw_commodities ADD CONSTRAINT scw_commodities_uuid_key UNIQUE (uuid);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_locations_pkey') THEN
        ALTER TABLE public.scw_locations ADD CONSTRAINT scw_locations_pkey PRIMARY KEY (id);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_locations_uuid_key') THEN
        ALTER TABLE public.scw_locations ADD CONSTRAINT scw_locations_uuid_key UNIQUE (uuid);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_manufacturers_pkey') THEN
        ALTER TABLE public.scw_manufacturers ADD CONSTRAINT scw_manufacturers_pkey PRIMARY KEY (code);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_vehicle_loaners_pkey') THEN
        ALTER TABLE public.scw_vehicle_loaners ADD CONSTRAINT scw_vehicle_loaners_pkey PRIMARY KEY (vehicle_uuid, loaner_uuid);
    END IF;
END $$;

-- Indexes (idempotent)
CREATE INDEX IF NOT EXISTS scw_items_classification_idx ON public.scw_items USING btree (classification);
CREATE INDEX IF NOT EXISTS scw_items_name_idx ON public.scw_items USING btree (name);
CREATE INDEX IF NOT EXISTS scw_items_type_idx ON public.scw_items USING btree (type);
CREATE INDEX IF NOT EXISTS scw_locations_name_idx ON public.scw_locations USING btree (name);
CREATE INDEX IF NOT EXISTS scw_locations_type_idx ON public.scw_locations USING btree (type_name);

-- scw_locations: add amenities/classification/radar_contact_type columns (2026-08-13)
-- Needed for context-aware location filtering (events=Hangar, assets=Commodity Trading)
ALTER TABLE public.scw_locations ADD COLUMN IF NOT EXISTS classification VARCHAR(64);
ALTER TABLE public.scw_locations ADD COLUMN IF NOT EXISTS radar_contact_type VARCHAR(64);
ALTER TABLE public.scw_locations ADD COLUMN IF NOT EXISTS amenities JSONB DEFAULT '[]'::jsonb;
CREATE INDEX IF NOT EXISTS scw_locations_amenities_idx ON public.scw_locations USING GIN (amenities);

-- scw_meta — key-value store for SCW sync metadata (version-gated sync)
CREATE TABLE IF NOT EXISTS public.scw_meta (
    key         VARCHAR(64) PRIMARY KEY,
    value       TEXT NOT NULL,
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
INSERT INTO public.scw_meta (key, value)
VALUES ('last_sync_version', '')
ON CONFLICT (key) DO NOTHING;

-- FK: users_vehicles.vehicle → scw_vehicles(id)
-- This FK exists in setup_db.sql but may be missing in pre-SCW containers.
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'users_vehicles_vehicle_fkey'
          AND conrelid = 'public.users_vehicles'::regclass
    ) THEN
        ALTER TABLE public.users_vehicles
            ADD CONSTRAINT users_vehicles_vehicle_fkey
            FOREIGN KEY (vehicle) REFERENCES public.scw_vehicles(id);
    END IF;
END $$;

-- ===========================================================================
-- Ship-Matrix sync: concept vehicles + production status
-- ===========================================================================
-- Makes scw_vehicles.uuid nullable (concept vehicles from ship-matrix have no UUID)
-- Adds shipmatrix_id, production_status, production_note columns
-- Creates scw_shipmatrix_vehicles table for raw ship-matrix data

ALTER TABLE public.scw_vehicles ALTER COLUMN uuid DROP NOT NULL;

ALTER TABLE public.scw_vehicles ADD COLUMN IF NOT EXISTS shipmatrix_id INTEGER;
ALTER TABLE public.scw_vehicles ADD COLUMN IF NOT EXISTS production_status VARCHAR(32);
ALTER TABLE public.scw_vehicles ADD COLUMN IF NOT EXISTS production_note VARCHAR(128);

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'scw_vehicles_shipmatrix_id_key') THEN
        ALTER TABLE public.scw_vehicles ADD CONSTRAINT scw_vehicles_shipmatrix_id_key UNIQUE (shipmatrix_id);
    END IF;
END $$;

CREATE TABLE IF NOT EXISTS public.scw_shipmatrix_vehicles (
    shipmatrix_id      INTEGER PRIMARY KEY,
    chassis_id         INTEGER,
    name               VARCHAR(255) NOT NULL,
    slug               VARCHAR(255),
    manufacturer_code  VARCHAR(16),
    manufacturer_name  VARCHAR(128),
    production_status  VARCHAR(32),
    production_note    VARCHAR(128),
    type               VARCHAR(64),
    size_class         VARCHAR(32),
    career             VARCHAR(64),
    crew_min           INTEGER,
    crew_max           INTEGER,
    cargo_capacity     NUMERIC,
    msrp               NUMERIC,
    pledge_url         TEXT,
    loaner_uuids       JSONB,
    raw_json           JSONB,
    updated_at         TIMESTAMPTZ DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS scw_shipmatrix_vehicles_name_idx
    ON public.scw_shipmatrix_vehicles (name);
CREATE INDEX IF NOT EXISTS scw_shipmatrix_vehicles_chassis_idx
    ON public.scw_shipmatrix_vehicles (chassis_id);

-- ---------------------------------------------------------------------------
-- Vehicle Loadout Library (Erkul.games URL model)
-- Lets users save/share Erkul DPS Calculator URLs as named loadouts per
-- vehicle model, and select one per user-vehicle instance.
-- See migration/vehicle_loadouts.sql + migration/vehicle_loadouts_erkul.sql.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS vehicle_loadouts (
    id          SERIAL PRIMARY KEY,
    vehicle_id  INTEGER NOT NULL REFERENCES scw_vehicles (id) ON DELETE CASCADE ON UPDATE CASCADE,
    user_id     INTEGER NOT NULL REFERENCES users (id)      ON DELETE CASCADE ON UPDATE CASCADE,
    name        VARCHAR(100) NOT NULL,
    erkul_url   TEXT         NOT NULL DEFAULT '',
    created_at  TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    updated_at  TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    UNIQUE (vehicle_id, user_id, name)
);

CREATE INDEX IF NOT EXISTS idx_vehicle_loadouts_vehicle
    ON vehicle_loadouts (vehicle_id);

CREATE TABLE IF NOT EXISTS users_vehicles_selected_loadout (
    user_vehicle_id INTEGER NOT NULL REFERENCES users_vehicles (id) ON DELETE CASCADE ON UPDATE CASCADE,
    loadout_id      INTEGER     REFERENCES vehicle_loadouts (id)    ON DELETE SET NULL,
    PRIMARY KEY (user_vehicle_id)
);

-- Migrate existing containers: replace overrides JSONB column with erkul_url.
-- Safe for fresh containers (column already created above with erkul_url).
-- For containers that have the old overrides column, this drops it and adds
-- the new erkul_url column. Existing override data is lost (system replaced).
ALTER TABLE vehicle_loadouts DROP COLUMN IF EXISTS overrides;

-- =========================================================================
-- Location type migration (2026-08-13)
-- Simplify LocationType enum from 3 values (city/station/outpost) to 2
-- (landing_zone/outpost). 'city' and 'station' both become 'landing_zone'.
-- Affects: discord_events, discord_event_assignments, assets.
-- Idempotent — safe to run multiple times.
-- =========================================================================

-- Widen discord_event_assignments.location_type from VARCHAR(10) to VARCHAR(50)
-- to accommodate 'landing_zone' (12 chars).
ALTER TABLE discord_event_assignments ALTER COLUMN location_type TYPE VARCHAR(50);

UPDATE discord_events SET location_type = 'landing_zone' WHERE location_type IN ('city', 'station');
UPDATE discord_event_assignments SET location_type = 'landing_zone' WHERE location_type IN ('city', 'station');
UPDATE assets SET location_type = 'landing_zone' WHERE location_type IN ('city', 'station');

-- =========================================================================
-- Organization members table (2026-08-19)
-- Stores the full Star Citizen org roster from the SC API
-- (GET /v1/live/organization_members/{SID}) and links members to website
-- users via users.sc_handle. Idempotent — safe to run multiple times.
-- =========================================================================

ALTER TABLE users ADD COLUMN IF NOT EXISTS sc_handle VARCHAR(64);

CREATE TABLE IF NOT EXISTS organization_members (
    id           SERIAL PRIMARY KEY,
    handle       VARCHAR(64) NOT NULL UNIQUE,
    display      VARCHAR(128),
    image        TEXT,
    rank         VARCHAR(64),
    roles        JSONB DEFAULT '[]'::jsonb,
    stars        INTEGER DEFAULT 0,
    user_id      INTEGER REFERENCES users(id) ON DELETE SET NULL,
    last_synced  TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    created_at   TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_organization_members_user_id ON organization_members(user_id);
CREATE INDEX IF NOT EXISTS idx_organization_members_handle  ON organization_members(handle);
ALTER TABLE vehicle_loadouts ADD COLUMN IF NOT EXISTS erkul_url TEXT NOT NULL DEFAULT '';