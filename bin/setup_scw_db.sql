-- =============================================================================
-- Star Citizen Wiki (scw) Database Schema — DSC Portal
-- =============================================================================
-- Creates the Star Citizen universe data tables in a dedicated scw_db database.
-- All tables use the scw_ prefix. Data is sourced from the star-citizen.wiki
-- API (https://api.star-citizen.wiki/api/*) — no authentication required.
--
-- Table names are IDENTICAL between portal scw_db and container DBs —
-- no mapping is needed during propagation.
--
-- Usage:
--   createdb scw_db
--   psql -d scw_db -f setup_scw_db.sql
-- =============================================================================

-- 1. scw_vehicles — ships, ground vehicles, power suits
--    uuid is nullable: concept vehicles from ship-matrix have no UUID
--    shipmatrix_id cross-references the /ship-matrix/vehicles endpoint
CREATE TABLE public.scw_vehicles (
    id              SERIAL PRIMARY KEY,
    uuid            UUID UNIQUE,
    name            VARCHAR(255) NOT NULL,
    slug            VARCHAR(255),
    game_name       VARCHAR(255),
    class_name      VARCHAR(255),
    manufacturer_code VARCHAR(16),
    manufacturer_name VARCHAR(128),
    chassis_id      INTEGER,
    size_class      INTEGER,
    career          VARCHAR(64),
    role            VARCHAR(128),
    is_spaceship    BOOLEAN DEFAULT false,
    is_vehicle      BOOLEAN DEFAULT false,
    is_gravlev      BOOLEAN DEFAULT false,
    is_power_suit   BOOLEAN DEFAULT false,
    cargo_capacity  NUMERIC,
    crew_min        INTEGER,
    crew_max        INTEGER,
    health          NUMERIC,
    shield_hp       NUMERIC,
    speed_scm       NUMERIC,
    speed_max       NUMERIC,
    pledge_price    NUMERIC,
    msrp            NUMERIC,
    pledge_url      TEXT,
    photo_url       TEXT,
    raw_json        JSONB,
    shipmatrix_id   INTEGER UNIQUE,
    production_status VARCHAR(32),
    production_note VARCHAR(128),
    updated_at      TIMESTAMPTZ DEFAULT NOW()
);

-- 1b. scw_shipmatrix_vehicles — raw data from /api/ship-matrix/vehicles
--     Includes concept/in-concept vehicles NOT in /api/vehicles.
--     No UUID (uses integer id). loaner_uuids reference /vehicles UUIDs.
CREATE TABLE public.scw_shipmatrix_vehicles (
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

CREATE INDEX scw_shipmatrix_vehicles_name_idx ON public.scw_shipmatrix_vehicles (name);
CREATE INDEX scw_shipmatrix_vehicles_chassis_idx ON public.scw_shipmatrix_vehicles (chassis_id);

-- 2. scw_items — all game items (weapons, armor, components, consumables)
CREATE TABLE public.scw_items (
    id              SERIAL PRIMARY KEY,
    uuid            UUID NOT NULL UNIQUE,
    name            VARCHAR(255) NOT NULL,
    slug            VARCHAR(255),
    class_name      VARCHAR(255),
    type            VARCHAR(64),
    sub_type        VARCHAR(64),
    classification  VARCHAR(128),
    classification_label VARCHAR(128),
    manufacturer_code VARCHAR(16),
    manufacturer_name VARCHAR(128),
    size            INTEGER,
    mass            NUMERIC,
    rarity          VARCHAR(32),
    description     TEXT,
    photo_url       TEXT,
    raw_json        JSONB,
    updated_at      TIMESTAMPTZ DEFAULT NOW()
);

CREATE INDEX scw_items_name_idx ON public.scw_items (name);
CREATE INDEX scw_items_type_idx ON public.scw_items (type);
CREATE INDEX scw_items_classification_idx ON public.scw_items (classification);

-- 3. scw_commodities — trade commodities
CREATE TABLE public.scw_commodities (
    id              SERIAL PRIMARY KEY,
    uuid            UUID NOT NULL UNIQUE,
    name            VARCHAR(255) NOT NULL,
    slug            VARCHAR(255),
    key             VARCHAR(128),
    display_name    VARCHAR(255),
    description     TEXT,
    commodity_groups JSONB,
    is_mineable     BOOLEAN DEFAULT false,
    kind            VARCHAR(64),
    density_g_per_cc NUMERIC,
    photo_url       TEXT,
    raw_json        JSONB,
    updated_at      TIMESTAMPTZ DEFAULT NOW()
);

-- 4. scw_locations — unified locations (cities, stations, outposts, landing zones)
--    Replaces the former uex_cities, uex_space_stations, uex_outposts tables.
CREATE TABLE public.scw_locations (
    id              SERIAL PRIMARY KEY,
    uuid            UUID NOT NULL UNIQUE,
    name            VARCHAR(255) NOT NULL,
    slug            VARCHAR(255),
    type_name       VARCHAR(64),
    classification  VARCHAR(64),
    parent_name     VARCHAR(128),
    parent_type     VARCHAR(64),
    star_system_name VARCHAR(128),
    designation     VARCHAR(255),
    description     TEXT,
    photo_url       TEXT,
    radar_contact_type VARCHAR(64),
    amenities       JSONB DEFAULT '[]'::jsonb,
    raw_json        JSONB,
    updated_at      TIMESTAMPTZ DEFAULT NOW()
);

CREATE INDEX scw_locations_name_idx ON public.scw_locations (name);
CREATE INDEX scw_locations_type_idx ON public.scw_locations (type_name);
CREATE INDEX scw_locations_amenities_idx ON public.scw_locations USING GIN (amenities);

-- 5. scw_manufacturers
CREATE TABLE public.scw_manufacturers (
    code            VARCHAR(16) PRIMARY KEY,
    name            VARCHAR(128) NOT NULL,
    uuid            UUID,
    logo_url        TEXT
);

-- 6. scw_meta — key-value store for sync metadata (e.g. last synced version)
--    The version-gated sync (cron) stores the last-synced Star Citizen live
--    version string here under key 'last_sync_version'. The daily cron probes
--    one record from the wiki API and skips the full fetch+propagate cycle
--    when the version is unchanged.
CREATE TABLE public.scw_meta (
    key         VARCHAR(64) PRIMARY KEY,
    value       TEXT NOT NULL,
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

INSERT INTO public.scw_meta (key, value)
VALUES ('last_sync_version', '')
ON CONFLICT (key) DO NOTHING;

-- 7. scw_vehicle_loaners — DEPRECATED loaner map (retained for backward compat)
--    Loaner relationships are now sourced directly from the Star Citizen Wiki
--    /api/vehicles endpoint, which includes a `loaner` array (of
--    {uuid,name,slug,link,version} objects) on each vehicle. This array is
--    preserved verbatim in scw_vehicles.raw_json (JSONB), so html reads
--    loaners via `scw_vehicles.raw_json->'loaner'` (see
--    UserVehicleService::getLoanerVehicleIds) — no separate table needed.
--    This table is no longer populated or propagated; it is retained only so
--    that existing scw_db instances and container schemas (setup_db.sql /
--    update_db.sql) do not need a DROP migration. It may be removed in a
--    future cleanup.
CREATE TABLE public.scw_vehicle_loaners (
    vehicle_uuid    UUID NOT NULL,
    loaner_uuid     UUID NOT NULL,
    PRIMARY KEY (vehicle_uuid, loaner_uuid)
);