-- =============================================================================
-- UEX Database Schema — DSC Portal
-- =============================================================================
-- Creates the 13 UEX data tables in a dedicated uex_db database.
-- All tables use the uex_ prefix consistently.
--
-- Source: extracted from portal/docker/setup_db.sql (which mirrors the
-- container schema). Table names are IDENTICAL between portal uex_db and
-- container DBs — no mapping needed during propagation.
--
-- Usage:
--   createdb uex_db
--   psql -d uex_db -f setup_uex_db.sql
-- =============================================================================

-- 1. uex_star_systems
CREATE TABLE public.uex_star_systems (
    id integer NOT NULL,
    id_faction integer,
    id_jurisdiction integer,
    name character varying(128) NOT NULL,
    code character varying(16),
    is_available boolean DEFAULT false,
    is_available_live boolean DEFAULT false,
    is_visible boolean DEFAULT false,
    is_default boolean DEFAULT false,
    wiki character varying(255),
    date_added bigint,
    date_modified bigint,
    faction_name character varying(128),
    jurisdiction_name character varying(128)
);

-- 2. uex_planets
CREATE TABLE public.uex_planets (
    id integer NOT NULL,
    id_star_system integer,
    id_faction integer,
    id_jurisdiction integer,
    name character varying(128) NOT NULL,
    name_origin character varying(128),
    code character varying(16),
    is_available boolean DEFAULT false,
    is_available_live boolean DEFAULT false,
    is_visible boolean DEFAULT false,
    is_default boolean DEFAULT false,
    is_lagrange boolean DEFAULT false,
    date_added bigint,
    date_modified bigint,
    star_system_name character varying(128),
    faction_name character varying(128),
    jurisdiction_name character varying(128)
);

-- 3. uex_orbits
CREATE TABLE public.uex_orbits (
    id integer NOT NULL,
    id_star_system integer,
    id_faction integer,
    id_jurisdiction integer,
    name character varying(128) NOT NULL,
    name_origin character varying(128),
    code character varying(10),
    is_available boolean DEFAULT false,
    is_available_live boolean DEFAULT false,
    is_visible boolean DEFAULT false,
    is_default boolean DEFAULT false,
    is_lagrange boolean DEFAULT false,
    is_man_made boolean DEFAULT false,
    is_asteroid boolean DEFAULT false,
    is_planet boolean DEFAULT false,
    is_star boolean DEFAULT false,
    is_jump_point boolean DEFAULT false,
    date_added bigint,
    date_modified bigint,
    star_system_name character varying(128),
    faction_name character varying(128),
    jurisdiction_name character varying(128)
);

-- 4. uex_moons
CREATE TABLE public.uex_moons (
    id integer NOT NULL,
    id_star_system integer,
    id_planet integer,
    id_orbit integer,
    id_faction integer,
    id_jurisdiction integer,
    name character varying(128) NOT NULL,
    name_origin character varying(128),
    code character varying(16),
    is_available boolean DEFAULT false,
    is_available_live boolean DEFAULT false,
    is_visible boolean DEFAULT false,
    is_default boolean DEFAULT false,
    date_added bigint,
    date_modified bigint,
    star_system_name character varying(128),
    planet_name character varying(128),
    orbit_name character varying(128),
    faction_name character varying(128),
    jurisdiction_name character varying(128)
);

-- 5. uex_outposts
CREATE TABLE public.uex_outposts (
    id integer NOT NULL,
    id_star_system integer,
    id_planet integer,
    id_orbit integer,
    id_moon integer,
    id_faction integer,
    id_jurisdiction integer,
    name character varying(128) NOT NULL,
    nickname character varying(64),
    is_available boolean DEFAULT false,
    is_available_live boolean DEFAULT false,
    is_visible boolean DEFAULT false,
    is_default boolean DEFAULT false,
    is_monitored boolean DEFAULT false,
    is_armistice boolean DEFAULT false,
    is_landable boolean DEFAULT false,
    is_decommissioned boolean DEFAULT false,
    has_quantum_marker boolean DEFAULT false,
    has_trade_terminal boolean DEFAULT false,
    has_habitation boolean DEFAULT false,
    has_refinery boolean DEFAULT false,
    has_cargo_center boolean DEFAULT false,
    has_clinic boolean DEFAULT false,
    has_food boolean DEFAULT false,
    has_shops boolean DEFAULT false,
    has_refuel boolean DEFAULT false,
    has_repair boolean DEFAULT false,
    has_gravity boolean DEFAULT false,
    has_loading_dock boolean DEFAULT false,
    has_docking_port boolean DEFAULT false,
    has_freight_elevator boolean DEFAULT false,
    pad_types character varying(64),
    date_added bigint,
    date_modified bigint,
    star_system_name character varying(128),
    planet_name character varying(128),
    orbit_name character varying(128),
    moon_name character varying(128),
    faction_name character varying(128),
    jurisdiction_name character varying(128)
);

-- 6. uex_factions
CREATE TABLE public.uex_factions (
    id integer NOT NULL,
    ids_star_systems text,
    ids_factions_friendly text,
    ids_factions_hostile text,
    name character varying(128) NOT NULL,
    wiki character varying(255),
    is_piracy boolean DEFAULT false,
    is_bounty_hunting boolean DEFAULT false,
    date_added bigint,
    date_modified bigint
);

-- 7. uex_jurisdictions
CREATE TABLE public.uex_jurisdictions (
    id integer NOT NULL,
    id_faction text,
    name character varying(128) NOT NULL,
    nickname character varying(64),
    is_available boolean DEFAULT false,
    is_available_live boolean DEFAULT false,
    is_visible boolean DEFAULT false,
    is_default boolean DEFAULT false,
    wiki character varying(255),
    date_added bigint,
    date_modified bigint,
    faction_name character varying(128)
);

-- 8. uex_cities
CREATE TABLE public.uex_cities (
    id integer NOT NULL,
    id_star_system integer,
    id_planet integer,
    id_orbit integer,
    id_moon integer,
    id_city integer,
    id_faction integer,
    id_jurisdiction integer,
    name character varying(128),
    nickname character varying(32),
    is_available boolean,
    is_available_live boolean,
    is_visible boolean,
    is_default boolean,
    is_monitored boolean,
    is_armistice boolean,
    is_landable boolean,
    is_decommissioned boolean,
    is_lagrange boolean,
    is_jump_point boolean,
    has_quantum_marker boolean,
    has_trade_terminal boolean,
    has_habitation boolean,
    has_refinery boolean,
    has_cargo_center boolean,
    has_clinic boolean,
    has_food boolean,
    has_shops boolean,
    has_refuel boolean,
    has_repair boolean,
    has_gravity boolean,
    has_loading_dock boolean,
    has_docking_port boolean,
    has_freight_elevator boolean,
    pad_types character varying(64),
    date_added bigint,
    date_modified bigint,
    star_system_name character varying(64),
    planet_name character varying(64),
    orbit_name character varying(64),
    moon_name character varying(64),
    city_name character varying(64),
    faction_name character varying(64),
    jurisdiction_name character varying(64)
);

-- 9. uex_space_stations
CREATE TABLE public.uex_space_stations (
    id integer NOT NULL,
    id_star_system integer,
    id_planet integer,
    id_orbit integer,
    id_moon integer,
    id_faction integer,
    id_jurisdiction integer,
    name character varying(128),
    code character varying(16),
    is_available boolean,
    is_available_live boolean,
    is_visible boolean,
    is_default boolean,
    is_monitored boolean,
    is_armistice boolean,
    is_landable boolean,
    is_decommissioned boolean,
    has_quantum_marker boolean,
    has_trade_terminal boolean,
    has_habitation boolean,
    has_refinery boolean,
    has_cargo_center boolean,
    has_clinic boolean,
    has_food boolean,
    has_shops boolean,
    has_refuel boolean,
    has_repair boolean,
    has_gravity boolean,
    has_loading_dock boolean,
    has_docking_port boolean,
    has_freight_elevator boolean,
    pad_types character varying(64),
    wiki character varying(255),
    date_added bigint,
    date_modified bigint,
    star_system_name character varying(64),
    planet_name character varying(64),
    orbit_name character varying(64),
    moon_name character varying(64),
    faction_name character varying(64),
    jurisdiction_name character varying(64)
);

-- 10. uex_vehicles
CREATE TABLE public.uex_vehicles (
    id integer NOT NULL,
    id_company integer,
    id_parent integer,
    ids_vehicles_loaners text,
    name character varying(255),
    name_full character varying(255),
    slug character varying(255),
    uuid character varying(64),
    scu double precision DEFAULT 0,
    crew character varying(50),
    mass double precision DEFAULT 0,
    width double precision DEFAULT 0,
    height double precision DEFAULT 0,
    length double precision DEFAULT 0,
    fuel_quantum double precision DEFAULT 0,
    fuel_hydrogen double precision DEFAULT 0,
    container_sizes character varying(255),
    is_addon boolean DEFAULT false,
    is_boarding boolean DEFAULT false,
    is_bomber boolean DEFAULT false,
    is_cargo boolean DEFAULT false,
    is_carrier boolean DEFAULT false,
    is_civilian boolean DEFAULT false,
    is_concept boolean DEFAULT false,
    is_construction boolean DEFAULT false,
    is_datarunner boolean DEFAULT false,
    is_docking boolean DEFAULT false,
    is_emp boolean DEFAULT false,
    is_exploration boolean DEFAULT false,
    is_ground_vehicle boolean DEFAULT false,
    is_hangar boolean DEFAULT false,
    is_industrial boolean DEFAULT false,
    is_interdiction boolean DEFAULT false,
    is_loading_dock boolean DEFAULT false,
    is_medical boolean DEFAULT false,
    is_military boolean DEFAULT false,
    is_mining boolean DEFAULT false,
    is_passenger boolean DEFAULT false,
    is_qed boolean DEFAULT false,
    is_racing boolean DEFAULT false,
    is_refinery boolean DEFAULT false,
    is_refuel boolean DEFAULT false,
    is_repair boolean DEFAULT false,
    is_research boolean DEFAULT false,
    is_salvage boolean DEFAULT false,
    is_scanning boolean DEFAULT false,
    is_science boolean DEFAULT false,
    is_showdown_winner boolean DEFAULT false,
    is_spaceship boolean DEFAULT false,
    is_starter boolean DEFAULT false,
    is_stealth boolean DEFAULT false,
    is_tractor_beam boolean DEFAULT false,
    is_quantum_capable boolean DEFAULT false,
    photo bytea,
    pad_type character varying(50),
    game_version character varying(50),
    date_added bigint,
    date_modified bigint,
    company_name character varying(255),
    url_photo character varying(255)
);

-- 11. uex_items
CREATE TABLE public.uex_items (
    id integer NOT NULL,
    id_parent integer,
    id_category integer,
    id_company integer,
    id_vehicle integer,
    name character varying(255) NOT NULL,
    section character varying(100),
    category character varying(100),
    company_name character varying(100),
    vehicle_name character varying(100),
    slug character varying(255),
    size character varying(50),
    uuid character(36),
    color character varying(50),
    color2 character varying(50),
    url_store character varying(255),
    is_exclusive_pledge boolean DEFAULT false,
    is_exclusive_subscriber boolean DEFAULT false,
    is_exclusive_concierge boolean DEFAULT false,
    is_commodity boolean DEFAULT false,
    is_harvestable boolean DEFAULT false,
    notification text,
    game_version character varying(20),
    date_added timestamp without time zone,
    date_modified timestamp without time zone,
    note text,
    price bigint,
    points double precision
);

-- 12. uex_items_category
CREATE TABLE public.uex_items_category (
    id integer NOT NULL,
    type character varying(50),
    section character varying(100),
    name character varying(100),
    is_game_related boolean DEFAULT false,
    is_mining boolean DEFAULT false,
    date_added timestamp without time zone,
    date_modified timestamp without time zone,
    allow_donation boolean DEFAULT false
);

-- 13. uex_commodities
CREATE TABLE public.uex_commodities (
    id integer NOT NULL,
    id_parent integer,
    name character varying(255) NOT NULL,
    code character varying(50) NOT NULL,
    slug character varying(255),
    kind character varying(50),
    weight_scu numeric(10,3),
    price_buy numeric(15,2) DEFAULT 0.00,
    price_sell numeric(15,2) DEFAULT 0.00,
    is_available boolean DEFAULT false,
    is_available_live boolean DEFAULT false,
    is_visible boolean DEFAULT false,
    is_extractable boolean DEFAULT false,
    is_mineral boolean DEFAULT false,
    is_raw boolean DEFAULT false,
    is_pure boolean DEFAULT false,
    is_refined boolean DEFAULT false,
    is_refinable boolean DEFAULT false,
    is_harvestable boolean DEFAULT false,
    is_buyable boolean DEFAULT false,
    is_sellable boolean DEFAULT false,
    is_temporary boolean DEFAULT false,
    is_illegal boolean DEFAULT false,
    is_volatile_qt boolean DEFAULT false,
    is_volatile_time boolean DEFAULT false,
    is_inert boolean DEFAULT false,
    is_explosive boolean DEFAULT false,
    is_fuel boolean DEFAULT false,
    is_buggy boolean DEFAULT false,
    wiki character varying(255),
    date_added bigint,
    date_modified bigint,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

-- =============================================================================
-- Primary Keys
-- =============================================================================
ALTER TABLE ONLY public.uex_star_systems
    ADD CONSTRAINT uex_star_systems_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_planets
    ADD CONSTRAINT uex_planets_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_orbits
    ADD CONSTRAINT uex_orbits_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_moons
    ADD CONSTRAINT uex_moons_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_outposts
    ADD CONSTRAINT uex_outposts_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_factions
    ADD CONSTRAINT uex_factions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_jurisdictions
    ADD CONSTRAINT uex_jurisdictions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_cities
    ADD CONSTRAINT uex_cities_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_space_stations
    ADD CONSTRAINT uex_space_stations_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_vehicles
    ADD CONSTRAINT uex_vehicles_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_items
    ADD CONSTRAINT uex_items_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_items_category
    ADD CONSTRAINT uex_items_category_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_commodities
    ADD CONSTRAINT uex_commodities_pkey PRIMARY KEY (id);

-- =============================================================================
-- Indexes
-- =============================================================================
CREATE INDEX uex_items_name_idx ON public.uex_items USING btree (name);