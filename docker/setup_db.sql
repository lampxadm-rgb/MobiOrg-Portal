
CREATE SCHEMA archive;

ALTER SCHEMA archive OWNER TO dscu;

CREATE TYPE public.credit_source_type AS ENUM (
    'EVENT_CREDIT',
    'DONATION_CREDIT',
    'ASSET_PURCHASE',
    'MANUAL_ADJUSTMENT',
    'OTHER',
    'EVENT_USE_CREDIT'
);

ALTER TYPE public.credit_source_type OWNER TO dscu;

CREATE TYPE public.credit_status AS ENUM (
    'PENDING',
    'CONFIRMED'
);

ALTER TYPE public.credit_status OWNER TO dscu;

CREATE FUNCTION public.trg_set_updated_at() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$;

ALTER FUNCTION public.trg_set_updated_at() OWNER TO dscu;

CREATE FUNCTION public.update_asset_log_timestamp() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$;

ALTER FUNCTION public.update_asset_log_timestamp() OWNER TO dscu;

CREATE FUNCTION public.update_asset_timestamp() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
   NEW.updated_at = NOW();
   RETURN NEW;
END;
$$;

ALTER FUNCTION public.update_asset_timestamp() OWNER TO dscu;

SET default_tablespace = '';

SET default_table_access_method = heap;

CREATE TABLE archive.archive_asset_logs (
    id bigint NOT NULL,
    asset_id bigint,
    initiator_id integer,
    initiator_role_context character varying(50) DEFAULT NULL::character varying,
    target_id integer,
    target_role_context character varying(50) DEFAULT NULL::character varying,
    action character varying(20) NOT NULL,
    quantity numeric(15,3) DEFAULT 1 NOT NULL,
    notes text,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    operation_id integer,
    status character varying(20) DEFAULT 'COMPLETED'::character varying,
    request_type character varying(50) DEFAULT NULL::character varying,
    is_offer boolean DEFAULT false,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_asset_logs OWNER TO dscu;

CREATE TABLE archive.archive_assets (
    id bigint NOT NULL,
    asset_type character varying(20) NOT NULL,
    reference_id integer NOT NULL,
    quantity numeric(15,3) DEFAULT 1 NOT NULL,
    quality integer DEFAULT 1000 NOT NULL,
    owner_id integer NOT NULL,
    role_context character varying(50) DEFAULT NULL::character varying,
    is_shared boolean DEFAULT false NOT NULL,
    notes text,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    location_type character varying(50) DEFAULT NULL::character varying,
    location_id integer,
    status character varying(20) DEFAULT 'STOCKED'::character varying,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_assets OWNER TO dscu;

CREATE TABLE archive.archive_bank_transactions (
    id bigint NOT NULL,
    transaction_type character varying(50) NOT NULL,
    initiator_user_id integer,
    amount bigint NOT NULL,
    sign character(1) NOT NULL,
    status character varying(20) DEFAULT 'PENDING'::character varying NOT NULL,
    target_user_id integer,
    target_role_context character varying(50),
    notes text,
    is_distributed boolean DEFAULT false,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    initiator_role_context character varying(50) DEFAULT NULL::character varying,
    operation_id integer,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_bank_transactions OWNER TO dscu;

CREATE TABLE archive.archive_discord_event_assignments (
    id integer NOT NULL,
    event_id integer NOT NULL,
    user_id integer NOT NULL,
    vehicle_id integer NOT NULL,
    location_id integer NOT NULL,
    location_type character varying(10) NOT NULL,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_discord_event_assignments OWNER TO dscu;

CREATE TABLE archive.archive_discord_event_signups (
    id integer NOT NULL,
    event_id integer NOT NULL,
    user_id integer NOT NULL,
    status character varying(20) DEFAULT 'accepted'::character varying NOT NULL,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    minutes_present integer DEFAULT 0,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_discord_event_signups OWNER TO dscu;

CREATE TABLE archive.archive_discord_event_squad_members (
    id integer NOT NULL,
    squad_id integer NOT NULL,
    user_id integer NOT NULL,
    set_id integer,
    is_leader smallint DEFAULT 0,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_discord_event_squad_members OWNER TO dscu;

CREATE TABLE archive.archive_discord_event_squads (
    id integer NOT NULL,
    event_id integer NOT NULL,
    name character varying(255) NOT NULL,
    published smallint DEFAULT 0,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_discord_event_squads OWNER TO dscu;

CREATE TABLE archive.archive_discord_events (
    id integer NOT NULL,
    discord_event_id character varying(64) DEFAULT NULL::character varying,
    discord_message_id character varying(64) DEFAULT NULL::character varying,
    discord_channel_id character varying(64) DEFAULT NULL::character varying,
    name character varying(255) NOT NULL,
    category integer NOT NULL,
    description text,
    image bytea,
    start_time timestamp without time zone NOT NULL,
    end_time timestamp without time zone,
    entity_type integer DEFAULT 3,
    creator_id integer NOT NULL,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    published_squads_data jsonb,
    published_assignments_data jsonb,
    useful_vehicle_ids jsonb,
    published_useful_vehicle_ids jsonb,
    attendance_checked smallint DEFAULT 0,
    sell_group smallint DEFAULT 0 NOT NULL,
    needs_sync smallint DEFAULT 0,
    equal smallint DEFAULT 0 NOT NULL,
    is_paid smallint DEFAULT 0,
    location_type character varying(50) DEFAULT NULL::character varying,
    location_id integer,
    operation_id integer,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_discord_events OWNER TO dscu;

CREATE TABLE archive.archive_notifications (
    id integer NOT NULL,
    user_id integer,
    message text NOT NULL,
    link text,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    read_at timestamp without time zone,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_notifications OWNER TO dscu;

CREATE TABLE archive.archive_operations (
    id integer NOT NULL,
    type character varying(50) NOT NULL,
    status character varying(50) DEFAULT 'PENDING'::character varying NOT NULL,
    created_by integer,
    description text,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    manager_role character varying(50) DEFAULT NULL::character varying,
    manager_user_id integer,
    source_operation_id integer,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_operations OWNER TO dscu;

CREATE TABLE archive.archive_system_logs (
    id integer NOT NULL,
    level character varying(20) NOT NULL,
    category character varying(50) NOT NULL,
    message text NOT NULL,
    context jsonb,
    user_id integer,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_system_logs OWNER TO dscu;

CREATE TABLE archive.archive_user_credits (
    id bigint NOT NULL,
    user_id integer NOT NULL,
    amount numeric(12,2) NOT NULL,
    source_type public.credit_source_type NOT NULL,
    source_id bigint,
    status public.credit_status DEFAULT 'PENDING'::public.credit_status NOT NULL,
    note text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    operation_id integer,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_user_credits OWNER TO dscu;

CREATE TABLE archive.archive_users_vehicles (
    id integer NOT NULL,
    user_id integer NOT NULL,
    vehicle integer NOT NULL,
    pledge smallint DEFAULT 0 NOT NULL,
    has_loaner character varying(255) DEFAULT NULL::character varying,
    loaner_source_id integer,
    backup_id bigint NOT NULL
);

ALTER TABLE archive.archive_users_vehicles OWNER TO dscu;

CREATE TABLE archive.db_backups (
    id bigint NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    created_by integer,
    operation_type character varying(50) NOT NULL,
    scope character varying(100) NOT NULL,
    notes text,
    row_count bigint DEFAULT 0 NOT NULL,
    status character varying(20) DEFAULT 'RUNNING'::character varying NOT NULL,
    is_annual boolean DEFAULT false NOT NULL
);

ALTER TABLE archive.db_backups OWNER TO dscu;

CREATE SEQUENCE archive.db_backups_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE archive.db_backups_id_seq OWNER TO dscu;

ALTER SEQUENCE archive.db_backups_id_seq OWNED BY archive.db_backups.id;

CREATE TABLE public.asset_logs (
    id bigint NOT NULL,
    asset_id bigint,
    initiator_id integer,
    initiator_role_context character varying(50) DEFAULT NULL::character varying,
    target_id integer,
    target_role_context character varying(50) DEFAULT NULL::character varying,
    action character varying(20) NOT NULL,
    quantity numeric(15,3) DEFAULT 1 NOT NULL,
    notes text,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    operation_id integer,
    status character varying(20) DEFAULT 'COMPLETED'::character varying,
    request_type character varying(50) DEFAULT NULL::character varying,
    is_offer boolean DEFAULT false,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE public.asset_logs OWNER TO dscu;

CREATE SEQUENCE public.asset_logs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.asset_logs_id_seq OWNER TO dscu;

ALTER SEQUENCE public.asset_logs_id_seq OWNED BY public.asset_logs.id;

CREATE TABLE public.asset_price (
    id integer NOT NULL,
    type character varying(20) NOT NULL,
    reference_id integer NOT NULL,
    auec integer,
    credits integer,
    payment_method character varying(20) DEFAULT 'none'::character varying NOT NULL,
    CONSTRAINT asset_price_payment_method_check CHECK (((payment_method)::text = ANY ((ARRAY['auec'::character varying, 'credits'::character varying, 'both'::character varying, 'none'::character varying])::text[])))
);

ALTER TABLE public.asset_price OWNER TO dscu;

CREATE SEQUENCE public.asset_prices_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.asset_prices_id_seq OWNER TO dscu;

ALTER SEQUENCE public.asset_prices_id_seq OWNED BY public.asset_price.id;

CREATE TABLE public.assets (
    id bigint NOT NULL,
    asset_type character varying(20) NOT NULL,
    reference_id integer NOT NULL,
    quantity numeric(15,3) DEFAULT 1 NOT NULL,
    quality integer DEFAULT 1000 NOT NULL,
    owner_id integer NOT NULL,
    role_context character varying(50) DEFAULT NULL::character varying,
    is_shared boolean DEFAULT false NOT NULL,
    notes text,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    location_type character varying(50) DEFAULT NULL::character varying,
    location_id integer,
    status character varying(20) DEFAULT 'STOCKED'::character varying
);

ALTER TABLE public.assets OWNER TO dscu;

CREATE SEQUENCE public.assets_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.assets_id_seq OWNER TO dscu;

ALTER SEQUENCE public.assets_id_seq OWNED BY public.assets.id;

CREATE TABLE public.bank_transactions (
    id bigint NOT NULL,
    transaction_type character varying(50) NOT NULL,
    initiator_user_id integer,
    amount bigint NOT NULL,
    sign character(1) NOT NULL,
    status character varying(20) DEFAULT 'PENDING'::character varying NOT NULL,
    target_user_id integer,
    target_role_context character varying(50),
    notes text,
    is_distributed boolean DEFAULT false,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    initiator_role_context character varying(50) DEFAULT NULL::character varying,
    operation_id integer
);

ALTER TABLE public.bank_transactions OWNER TO dscu;

CREATE SEQUENCE public.bank_transactions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.bank_transactions_id_seq OWNER TO dscu;

ALTER SEQUENCE public.bank_transactions_id_seq OWNED BY public.bank_transactions.id;

CREATE TABLE public.collab_relay_nets (
    id integer NOT NULL,
    event_id integer NOT NULL,
    partner_org_id integer NOT NULL,
    partner_squad_name text NOT NULL,
    starcomms_net_uid character varying(64),
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    direct_uri text,
    uri_link_id character varying(64),
    launcher_url text
);

ALTER TABLE public.collab_relay_nets OWNER TO dscu;

COMMENT ON COLUMN public.collab_relay_nets.direct_uri IS 'Direct starcomms:// protocol URI for the launcher (opens desktop client immediately). NULL = not minted; fall back to launcher_url (web launcher page).';

COMMENT ON COLUMN public.collab_relay_nets.uri_link_id IS 'Star Comms URI link id (uri_...) for the launcher, if minted. NULL = not minted or scope missing.';

COMMENT ON COLUMN public.collab_relay_nets.launcher_url IS 'Full launcher URL (https://star-comms.org/launch?...) for partner guest access. NULL = not minted.';

CREATE SEQUENCE public.collab_relay_nets_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.collab_relay_nets_id_seq OWNER TO dscu;

ALTER SEQUENCE public.collab_relay_nets_id_seq OWNED BY public.collab_relay_nets.id;

CREATE TABLE public.discord_event_assignments (
    id integer NOT NULL,
    event_id integer NOT NULL,
    user_id integer NOT NULL,
    vehicle_id integer NOT NULL,
    location_id integer NOT NULL,
    location_type character varying(10) NOT NULL
);

ALTER TABLE public.discord_event_assignments OWNER TO dscu;

CREATE SEQUENCE public.discord_event_assignments_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.discord_event_assignments_id_seq OWNER TO dscu;

ALTER SEQUENCE public.discord_event_assignments_id_seq OWNED BY public.discord_event_assignments.id;

CREATE TABLE public.discord_event_signups (
    id integer NOT NULL,
    event_id integer NOT NULL,
    user_id integer NOT NULL,
    status character varying(20) DEFAULT 'accepted'::character varying NOT NULL,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    minutes_present integer DEFAULT 0
);

ALTER TABLE public.discord_event_signups OWNER TO dscu;

CREATE SEQUENCE public.discord_event_signups_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.discord_event_signups_id_seq OWNER TO dscu;

ALTER SEQUENCE public.discord_event_signups_id_seq OWNED BY public.discord_event_signups.id;

CREATE TABLE public.discord_event_squad_members (
    id integer NOT NULL,
    squad_id integer NOT NULL,
    user_id integer NOT NULL,
    set_id integer,
    is_leader smallint DEFAULT 0,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE public.discord_event_squad_members OWNER TO dscu;

CREATE SEQUENCE public.discord_event_squad_members_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.discord_event_squad_members_id_seq OWNER TO dscu;

ALTER SEQUENCE public.discord_event_squad_members_id_seq OWNED BY public.discord_event_squad_members.id;

CREATE TABLE public.discord_event_squads (
    id integer NOT NULL,
    event_id integer NOT NULL,
    name character varying(255) NOT NULL,
    published smallint DEFAULT 0,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    starcomms_net_uid character varying(64) DEFAULT NULL::character varying,
    starcomms_archive_uid character varying(64) DEFAULT NULL::character varying
);

ALTER TABLE public.discord_event_squads OWNER TO dscu;

CREATE SEQUENCE public.discord_event_squads_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.discord_event_squads_id_seq OWNER TO dscu;

ALTER SEQUENCE public.discord_event_squads_id_seq OWNED BY public.discord_event_squads.id;

CREATE TABLE public.discord_events (
    id integer NOT NULL,
    discord_event_id character varying(64) DEFAULT NULL::character varying,
    discord_message_id character varying(64) DEFAULT NULL::character varying,
    discord_channel_id character varying(64) DEFAULT NULL::character varying,
    name character varying(255) NOT NULL,
    category integer NOT NULL,
    description text,
    image bytea,
    start_time timestamp without time zone NOT NULL,
    end_time timestamp without time zone,
    entity_type integer DEFAULT 3,
    creator_id integer NOT NULL,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    published_squads_data jsonb,
    published_assignments_data jsonb,
    useful_vehicle_ids jsonb,
    published_useful_vehicle_ids jsonb,
    attendance_checked smallint DEFAULT 0,
    sell_group smallint DEFAULT 0 NOT NULL,
    needs_sync smallint DEFAULT 0,
    equal smallint DEFAULT 0 NOT NULL,
    is_paid smallint DEFAULT 0,
    location_type character varying(50) DEFAULT NULL::character varying,
    location_id integer,
    operation_id integer,
    collab_share_id integer,
    is_shared_copy smallint DEFAULT 0 NOT NULL,
    collab_last_sync timestamp with time zone
);

ALTER TABLE public.discord_events OWNER TO dscu;

COMMENT ON COLUMN public.discord_events.collab_share_id IS 'References portal collab_event_shares.id (app-enforced, no FK since cross-DB). NULL = not shared.';

COMMENT ON COLUMN public.discord_events.is_shared_copy IS '1 = this event was created from a shared event invite. 0 = original or non-shared.';

COMMENT ON COLUMN public.discord_events.collab_last_sync IS 'Last time event_data was pulled from portal (for metadata sync tracking). NULL = never synced.';

CREATE TABLE public.discord_events_category (
    id integer NOT NULL,
    category character varying(32) NOT NULL,
    roles text,
    channel_id bigint NOT NULL,
    credits real,
    sell_group smallint DEFAULT 0 NOT NULL,
    percentage real,
    allow_join boolean DEFAULT true,
    allow_maybe boolean DEFAULT false,
    allow_decline boolean DEFAULT true,
    allow_remove boolean DEFAULT true,
    shareable boolean DEFAULT false NOT NULL
);

ALTER TABLE public.discord_events_category OWNER TO dscu;

CREATE SEQUENCE public.discord_events_category_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.discord_events_category_id_seq OWNER TO dscu;

ALTER SEQUENCE public.discord_events_category_id_seq OWNED BY public.discord_events_category.id;

CREATE SEQUENCE public.discord_events_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.discord_events_id_seq OWNER TO dscu;

ALTER SEQUENCE public.discord_events_id_seq OWNED BY public.discord_events.id;

CREATE TABLE public.loadouts_fps (
    id integer NOT NULL,
    set_name character varying(100) NOT NULL,
    undersuit_id integer,
    helmet_id integer,
    torso_id integer,
    arms_id integer,
    legs_id integer,
    backpack_id integer,
    weapon_ids jsonb DEFAULT '[]'::jsonb,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    creator_id integer
);

ALTER TABLE public.loadouts_fps OWNER TO dscu;

CREATE SEQUENCE public.loadouts_fps_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.loadouts_fps_id_seq OWNER TO dscu;

ALTER SEQUENCE public.loadouts_fps_id_seq OWNED BY public.loadouts_fps.id;

CREATE TABLE public.login_security (
    id integer NOT NULL,
    ip_address character varying(45) NOT NULL,
    attempt_count integer DEFAULT 0,
    locked_until timestamp without time zone,
    last_attempt timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE public.login_security OWNER TO dscu;

CREATE SEQUENCE public.login_security_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.login_security_id_seq OWNER TO dscu;

ALTER SEQUENCE public.login_security_id_seq OWNED BY public.login_security.id;

CREATE TABLE public.notifications (
    id integer NOT NULL,
    user_id integer,
    message text NOT NULL,
    link text,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    read_at timestamp without time zone
);

ALTER TABLE public.notifications OWNER TO dscu;

CREATE SEQUENCE public.notifications_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.notifications_id_seq OWNER TO dscu;

ALTER SEQUENCE public.notifications_id_seq OWNED BY public.notifications.id;

CREATE TABLE public.operations (
    id integer NOT NULL,
    type character varying(50) NOT NULL,
    status character varying(50) DEFAULT 'PENDING'::character varying NOT NULL,
    created_by integer,
    description text,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    manager_role character varying(50) DEFAULT NULL::character varying,
    manager_user_id integer,
    source_operation_id integer
);

ALTER TABLE public.operations OWNER TO dscu;

CREATE SEQUENCE public.operations_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.operations_id_seq OWNER TO dscu;

ALTER SEQUENCE public.operations_id_seq OWNED BY public.operations.id;

CREATE TABLE public.push_subscriptions (
    id integer NOT NULL,
    user_id integer,
    endpoint text NOT NULL,
    p256dh text NOT NULL,
    auth text NOT NULL,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE public.push_subscriptions OWNER TO dscu;

CREATE SEQUENCE public.push_subscriptions_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.push_subscriptions_id_seq OWNER TO dscu;

ALTER SEQUENCE public.push_subscriptions_id_seq OWNED BY public.push_subscriptions.id;

CREATE TABLE public.role_configurations (
    id integer NOT NULL,
    discord_role_id character varying(32) NOT NULL,
    system_role character varying(32) NOT NULL,
    discord_role_name character varying(100)
);

ALTER TABLE public.role_configurations OWNER TO dscu;

CREATE SEQUENCE public.role_configurations_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.role_configurations_id_seq OWNER TO dscu;

ALTER SEQUENCE public.role_configurations_id_seq OWNED BY public.role_configurations.id;

CREATE TABLE public.system_logs (
    id integer NOT NULL,
    level character varying(20) NOT NULL,
    category character varying(50) NOT NULL,
    message text NOT NULL,
    context jsonb,
    user_id integer,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE public.system_logs OWNER TO dscu;

CREATE SEQUENCE public.system_logs_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.system_logs_id_seq OWNER TO dscu;

ALTER SEQUENCE public.system_logs_id_seq OWNED BY public.system_logs.id;

CREATE TABLE public.system_settings (
    setting_key character varying(50) NOT NULL,
    setting_value text,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE public.system_settings OWNER TO dscu;

CREATE TABLE public.trade_prices (
    id integer NOT NULL,
    type character varying(20) NOT NULL,
    reference_id integer NOT NULL,
    auec integer
);

ALTER TABLE public.trade_prices OWNER TO dscu;

CREATE SEQUENCE public.trade_prices_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.trade_prices_id_seq OWNER TO dscu;

ALTER SEQUENCE public.trade_prices_id_seq OWNED BY public.trade_prices.id;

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

ALTER TABLE public.uex_cities OWNER TO dscu;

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

ALTER TABLE public.uex_commodities OWNER TO dscu;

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

ALTER TABLE public.uex_factions OWNER TO dscu;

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

ALTER TABLE public.uex_items OWNER TO dscu;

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

ALTER TABLE public.uex_items_category OWNER TO dscu;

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

ALTER TABLE public.uex_jurisdictions OWNER TO dscu;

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

ALTER TABLE public.uex_moons OWNER TO dscu;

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

ALTER TABLE public.uex_orbits OWNER TO dscu;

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

ALTER TABLE public.uex_outposts OWNER TO dscu;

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

ALTER TABLE public.uex_planets OWNER TO dscu;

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

ALTER TABLE public.uex_space_stations OWNER TO dscu;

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

ALTER TABLE public.uex_star_systems OWNER TO dscu;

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

ALTER TABLE public.uex_vehicles OWNER TO dscu;

CREATE TABLE public.units_loadouts (
    loadout_id integer NOT NULL,
    role_id character varying(32) NOT NULL
);

ALTER TABLE public.units_loadouts OWNER TO dscu;

CREATE TABLE public.user_credits (
    id bigint NOT NULL,
    user_id integer NOT NULL,
    amount numeric(12,2) NOT NULL,
    source_type public.credit_source_type NOT NULL,
    source_id bigint,
    status public.credit_status DEFAULT 'PENDING'::public.credit_status NOT NULL,
    note text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    operation_id integer
);

ALTER TABLE public.user_credits OWNER TO dscu;

CREATE SEQUENCE public.user_credits_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.user_credits_id_seq OWNER TO dscu;

ALTER SEQUENCE public.user_credits_id_seq OWNED BY public.user_credits.id;

CREATE TABLE public.user_sessions (
    id integer NOT NULL,
    user_id integer NOT NULL,
    selector character varying(24) NOT NULL,
    token character varying(64) NOT NULL,
    expires_at timestamp without time zone NOT NULL
);

ALTER TABLE public.user_sessions OWNER TO dscu;

CREATE SEQUENCE public.user_sessions_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.user_sessions_id_seq OWNER TO dscu;

ALTER SEQUENCE public.user_sessions_id_seq OWNED BY public.user_sessions.id;

CREATE TABLE public.users (
    id integer NOT NULL,
    username character varying(50) NOT NULL,
    password character varying(255),
    discord_id bigint NOT NULL,
    discord_name character varying(32) NOT NULL,
    display_name character varying(50),
    discord_nick character varying(32),
    discord_roles jsonb DEFAULT '[]'::jsonb,
    init_date timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    last_date timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    locked boolean DEFAULT false,
    theme_mode character varying(10) DEFAULT 'auto'::character varying
);

ALTER TABLE public.users OWNER TO postgres;

CREATE SEQUENCE public.users_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.users_id_seq OWNER TO postgres;

ALTER SEQUENCE public.users_id_seq OWNED BY public.users.id;

CREATE TABLE public.users_vehicles (
    id integer NOT NULL,
    user_id integer NOT NULL,
    vehicle integer NOT NULL,
    pledge smallint DEFAULT 0 NOT NULL,
    has_loaner character varying(255) DEFAULT NULL::character varying,
    loaner_source_id integer
);

ALTER TABLE public.users_vehicles OWNER TO dscu;

CREATE SEQUENCE public.users_vehicles_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.users_vehicles_id_seq OWNER TO dscu;

ALTER SEQUENCE public.users_vehicles_id_seq OWNED BY public.users_vehicles.id;

ALTER TABLE ONLY archive.db_backups ALTER COLUMN id SET DEFAULT nextval('archive.db_backups_id_seq'::regclass);

ALTER TABLE ONLY public.asset_logs ALTER COLUMN id SET DEFAULT nextval('public.asset_logs_id_seq'::regclass);

ALTER TABLE ONLY public.asset_price ALTER COLUMN id SET DEFAULT nextval('public.asset_prices_id_seq'::regclass);

ALTER TABLE ONLY public.assets ALTER COLUMN id SET DEFAULT nextval('public.assets_id_seq'::regclass);

ALTER TABLE ONLY public.bank_transactions ALTER COLUMN id SET DEFAULT nextval('public.bank_transactions_id_seq'::regclass);

ALTER TABLE ONLY public.collab_relay_nets ALTER COLUMN id SET DEFAULT nextval('public.collab_relay_nets_id_seq'::regclass);

ALTER TABLE ONLY public.discord_event_assignments ALTER COLUMN id SET DEFAULT nextval('public.discord_event_assignments_id_seq'::regclass);

ALTER TABLE ONLY public.discord_event_signups ALTER COLUMN id SET DEFAULT nextval('public.discord_event_signups_id_seq'::regclass);

ALTER TABLE ONLY public.discord_event_squad_members ALTER COLUMN id SET DEFAULT nextval('public.discord_event_squad_members_id_seq'::regclass);

ALTER TABLE ONLY public.discord_event_squads ALTER COLUMN id SET DEFAULT nextval('public.discord_event_squads_id_seq'::regclass);

ALTER TABLE ONLY public.discord_events ALTER COLUMN id SET DEFAULT nextval('public.discord_events_id_seq'::regclass);

ALTER TABLE ONLY public.discord_events_category ALTER COLUMN id SET DEFAULT nextval('public.discord_events_category_id_seq'::regclass);

ALTER TABLE ONLY public.loadouts_fps ALTER COLUMN id SET DEFAULT nextval('public.loadouts_fps_id_seq'::regclass);

ALTER TABLE ONLY public.login_security ALTER COLUMN id SET DEFAULT nextval('public.login_security_id_seq'::regclass);

ALTER TABLE ONLY public.notifications ALTER COLUMN id SET DEFAULT nextval('public.notifications_id_seq'::regclass);

ALTER TABLE ONLY public.operations ALTER COLUMN id SET DEFAULT nextval('public.operations_id_seq'::regclass);

ALTER TABLE ONLY public.push_subscriptions ALTER COLUMN id SET DEFAULT nextval('public.push_subscriptions_id_seq'::regclass);

ALTER TABLE ONLY public.role_configurations ALTER COLUMN id SET DEFAULT nextval('public.role_configurations_id_seq'::regclass);

ALTER TABLE ONLY public.system_logs ALTER COLUMN id SET DEFAULT nextval('public.system_logs_id_seq'::regclass);

ALTER TABLE ONLY public.trade_prices ALTER COLUMN id SET DEFAULT nextval('public.trade_prices_id_seq'::regclass);

ALTER TABLE ONLY public.user_credits ALTER COLUMN id SET DEFAULT nextval('public.user_credits_id_seq'::regclass);

ALTER TABLE ONLY public.user_sessions ALTER COLUMN id SET DEFAULT nextval('public.user_sessions_id_seq'::regclass);

ALTER TABLE ONLY public.users ALTER COLUMN id SET DEFAULT nextval('public.users_id_seq'::regclass);

ALTER TABLE ONLY public.users_vehicles ALTER COLUMN id SET DEFAULT nextval('public.users_vehicles_id_seq'::regclass);

ALTER TABLE ONLY archive.db_backups
    ADD CONSTRAINT db_backups_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.asset_logs
    ADD CONSTRAINT asset_logs_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.asset_price
    ADD CONSTRAINT asset_prices_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.asset_price
    ADD CONSTRAINT asset_prices_type_reference_id_key UNIQUE (type, reference_id);

ALTER TABLE ONLY public.assets
    ADD CONSTRAINT assets_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.bank_transactions
    ADD CONSTRAINT bank_transactions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_cities
    ADD CONSTRAINT cities_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.collab_relay_nets
    ADD CONSTRAINT collab_relay_nets_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.collab_relay_nets
    ADD CONSTRAINT collab_relay_nets_unique UNIQUE (event_id, partner_org_id, partner_squad_name);

ALTER TABLE ONLY public.uex_commodities
    ADD CONSTRAINT commodities_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.discord_event_assignments
    ADD CONSTRAINT discord_event_assignments_event_id_user_id_key UNIQUE (event_id, user_id);

ALTER TABLE ONLY public.discord_event_assignments
    ADD CONSTRAINT discord_event_assignments_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.discord_event_signups
    ADD CONSTRAINT discord_event_signups_event_id_user_id_key UNIQUE (event_id, user_id);

ALTER TABLE ONLY public.discord_event_signups
    ADD CONSTRAINT discord_event_signups_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.discord_event_squad_members
    ADD CONSTRAINT discord_event_squad_members_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.discord_event_squad_members
    ADD CONSTRAINT discord_event_squad_members_squad_id_user_id_key UNIQUE (squad_id, user_id);

ALTER TABLE ONLY public.discord_event_squads
    ADD CONSTRAINT discord_event_squads_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.discord_events_category
    ADD CONSTRAINT discord_events_category_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.discord_events
    ADD CONSTRAINT discord_events_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_items_category
    ADD CONSTRAINT items_category_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_items
    ADD CONSTRAINT items_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.loadouts_fps
    ADD CONSTRAINT loadouts_fps_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.login_security
    ADD CONSTRAINT login_security_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.notifications
    ADD CONSTRAINT notifications_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.operations
    ADD CONSTRAINT operations_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.push_subscriptions
    ADD CONSTRAINT push_subscriptions_endpoint_key UNIQUE (endpoint);

ALTER TABLE ONLY public.push_subscriptions
    ADD CONSTRAINT push_subscriptions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.role_configurations
    ADD CONSTRAINT role_configurations_discord_role_id_key UNIQUE (discord_role_id);

ALTER TABLE ONLY public.role_configurations
    ADD CONSTRAINT role_configurations_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_space_stations
    ADD CONSTRAINT space_stations_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.system_logs
    ADD CONSTRAINT system_logs_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.system_settings
    ADD CONSTRAINT system_settings_pkey PRIMARY KEY (setting_key);

ALTER TABLE ONLY public.trade_prices
    ADD CONSTRAINT trade_prices_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.trade_prices
    ADD CONSTRAINT trade_prices_type_reference_id_key UNIQUE (type, reference_id);

ALTER TABLE ONLY public.uex_factions
    ADD CONSTRAINT uex_factions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_jurisdictions
    ADD CONSTRAINT uex_jurisdictions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_moons
    ADD CONSTRAINT uex_moons_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_orbits
    ADD CONSTRAINT uex_orbits_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_outposts
    ADD CONSTRAINT uex_outposts_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_planets
    ADD CONSTRAINT uex_planets_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_star_systems
    ADD CONSTRAINT uex_star_systems_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.units_loadouts
    ADD CONSTRAINT units_loadouts_pkey PRIMARY KEY (loadout_id, role_id);

ALTER TABLE ONLY public.user_credits
    ADD CONSTRAINT user_credits_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.user_sessions
    ADD CONSTRAINT user_sessions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_discord_id_key UNIQUE (discord_id);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_username_key UNIQUE (username);

ALTER TABLE ONLY public.users_vehicles
    ADD CONSTRAINT users_vehicles_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.uex_vehicles
    ADD CONSTRAINT vehicles_pkey PRIMARY KEY (id);

CREATE INDEX idx_archive_asset_logs_backup ON archive.archive_asset_logs USING btree (backup_id);

CREATE INDEX idx_archive_assets_backup ON archive.archive_assets USING btree (backup_id);

CREATE INDEX idx_archive_bank_tx_backup ON archive.archive_bank_transactions USING btree (backup_id);

CREATE INDEX idx_archive_discord_events_backup ON archive.archive_discord_events USING btree (backup_id);

CREATE INDEX idx_archive_event_assignments_backup ON archive.archive_discord_event_assignments USING btree (backup_id);

CREATE INDEX idx_archive_event_signups_backup ON archive.archive_discord_event_signups USING btree (backup_id);

CREATE INDEX idx_archive_event_squad_members_backup ON archive.archive_discord_event_squad_members USING btree (backup_id);

CREATE INDEX idx_archive_event_squads_backup ON archive.archive_discord_event_squads USING btree (backup_id);

CREATE INDEX idx_archive_notifications_backup ON archive.archive_notifications USING btree (backup_id);

CREATE INDEX idx_archive_operations_backup ON archive.archive_operations USING btree (backup_id);

CREATE INDEX idx_archive_system_logs_backup ON archive.archive_system_logs USING btree (backup_id);

CREATE INDEX idx_archive_user_credits_backup ON archive.archive_user_credits USING btree (backup_id);

CREATE INDEX idx_archive_users_vehicles_backup ON archive.archive_users_vehicles USING btree (backup_id);

CREATE INDEX idx_db_backups_created_at ON archive.db_backups USING btree (created_at);

CREATE INDEX idx_db_backups_status ON archive.db_backups USING btree (status);

CREATE INDEX idx_asset_logs_workflow ON public.asset_logs USING btree (operation_id, request_type, is_offer, updated_at DESC) WHERE (request_type IS NOT NULL);

CREATE INDEX idx_bank_transactions_initiator_user ON public.bank_transactions USING btree (initiator_user_id);

CREATE INDEX idx_bank_transactions_status ON public.bank_transactions USING btree (status);

CREATE INDEX idx_bank_transactions_target_user ON public.bank_transactions USING btree (target_user_id);

CREATE INDEX idx_collab_relay_nets_event ON public.collab_relay_nets USING btree (event_id);

CREATE INDEX idx_collab_relay_nets_org ON public.collab_relay_nets USING btree (partner_org_id);

CREATE INDEX idx_discord_event_squads_starcomms_archive_uid ON public.discord_event_squads USING btree (starcomms_archive_uid) WHERE (starcomms_archive_uid IS NOT NULL);

CREATE INDEX idx_discord_event_squads_starcomms_net_uid ON public.discord_event_squads USING btree (starcomms_net_uid) WHERE (starcomms_net_uid IS NOT NULL);

CREATE INDEX idx_login_ip ON public.login_security USING btree (ip_address);

CREATE INDEX idx_logs_category ON public.system_logs USING btree (category);

CREATE INDEX idx_logs_created_at ON public.system_logs USING btree (created_at);

CREATE INDEX idx_logs_level ON public.system_logs USING btree (level);

CREATE INDEX idx_notifications_user_unread ON public.notifications USING btree (user_id) WHERE (read_at IS NULL);

CREATE INDEX idx_operations_source ON public.operations USING btree (source_operation_id) WHERE (source_operation_id IS NOT NULL);

CREATE INDEX idx_push_subs_user ON public.push_subscriptions USING btree (user_id);

CREATE INDEX idx_role_config_discord_id ON public.role_configurations USING btree (discord_role_id);

CREATE INDEX idx_sessions_selector ON public.user_sessions USING btree (selector);

CREATE INDEX idx_user_credits_operation_id ON public.user_credits USING btree (operation_id);

CREATE INDEX idx_user_credits_source ON public.user_credits USING btree (source_type, source_id);

CREATE INDEX idx_user_credits_status ON public.user_credits USING btree (status);

CREATE INDEX idx_user_credits_user_id ON public.user_credits USING btree (user_id);

CREATE INDEX idx_user_credits_user_status ON public.user_credits USING btree (user_id, status);

CREATE INDEX idx_users_discord_id ON public.users USING btree (discord_id);

CREATE INDEX items_name_idx ON public.uex_items USING btree (name);

CREATE TRIGGER trg_asset_logs_updated_at BEFORE UPDATE ON public.asset_logs FOR EACH ROW EXECUTE FUNCTION public.update_asset_log_timestamp();

CREATE TRIGGER trg_update_asset_timestamp BEFORE UPDATE ON public.assets FOR EACH ROW EXECUTE FUNCTION public.update_asset_timestamp();

CREATE TRIGGER trg_user_credits_updated_at BEFORE UPDATE ON public.user_credits FOR EACH ROW EXECUTE FUNCTION public.trg_set_updated_at();

ALTER TABLE ONLY archive.archive_asset_logs
    ADD CONSTRAINT archive_asset_logs_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_assets
    ADD CONSTRAINT archive_assets_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_bank_transactions
    ADD CONSTRAINT archive_bank_transactions_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_discord_event_assignments
    ADD CONSTRAINT archive_discord_event_assignments_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_discord_event_signups
    ADD CONSTRAINT archive_discord_event_signups_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_discord_event_squad_members
    ADD CONSTRAINT archive_discord_event_squad_members_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_discord_event_squads
    ADD CONSTRAINT archive_discord_event_squads_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_discord_events
    ADD CONSTRAINT archive_discord_events_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_notifications
    ADD CONSTRAINT archive_notifications_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_operations
    ADD CONSTRAINT archive_operations_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_system_logs
    ADD CONSTRAINT archive_system_logs_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_user_credits
    ADD CONSTRAINT archive_user_credits_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.archive_users_vehicles
    ADD CONSTRAINT archive_users_vehicles_backup_id_fkey FOREIGN KEY (backup_id) REFERENCES archive.db_backups(id) ON DELETE CASCADE;

ALTER TABLE ONLY archive.db_backups
    ADD CONSTRAINT db_backups_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.asset_logs
    ADD CONSTRAINT asset_logs_asset_id_fkey FOREIGN KEY (asset_id) REFERENCES public.assets(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.asset_logs
    ADD CONSTRAINT asset_logs_initiator_id_fkey FOREIGN KEY (initiator_id) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.asset_logs
    ADD CONSTRAINT asset_logs_target_id_fkey FOREIGN KEY (target_id) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.assets
    ADD CONSTRAINT assets_owner_id_fkey FOREIGN KEY (owner_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.bank_transactions
    ADD CONSTRAINT bank_transactions_initiator_user_id_fkey FOREIGN KEY (initiator_user_id) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.bank_transactions
    ADD CONSTRAINT bank_transactions_operation_id_fkey FOREIGN KEY (operation_id) REFERENCES public.operations(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.bank_transactions
    ADD CONSTRAINT bank_transactions_target_user_id_fkey FOREIGN KEY (target_user_id) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.collab_relay_nets
    ADD CONSTRAINT collab_relay_nets_event_fk FOREIGN KEY (event_id) REFERENCES public.discord_events(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.discord_event_assignments
    ADD CONSTRAINT discord_event_assignments_event_id_fkey FOREIGN KEY (event_id) REFERENCES public.discord_events(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.discord_event_signups
    ADD CONSTRAINT discord_event_signups_event_id_fkey FOREIGN KEY (event_id) REFERENCES public.discord_events(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.discord_event_squad_members
    ADD CONSTRAINT discord_event_squad_members_squad_id_fkey FOREIGN KEY (squad_id) REFERENCES public.discord_event_squads(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.discord_event_squads
    ADD CONSTRAINT discord_event_squads_event_id_fkey FOREIGN KEY (event_id) REFERENCES public.discord_events(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.discord_events
    ADD CONSTRAINT discord_events_operation_id_fkey FOREIGN KEY (operation_id) REFERENCES public.operations(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.asset_logs
    ADD CONSTRAINT fk_asset_logs_operation FOREIGN KEY (operation_id) REFERENCES public.operations(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.operations
    ADD CONSTRAINT fk_ops_manager_user FOREIGN KEY (manager_user_id) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.loadouts_fps
    ADD CONSTRAINT loadouts_fps_creator_id_fkey FOREIGN KEY (creator_id) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.notifications
    ADD CONSTRAINT notifications_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.operations
    ADD CONSTRAINT operations_created_by_fkey FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.operations
    ADD CONSTRAINT operations_source_operation_id_fkey FOREIGN KEY (source_operation_id) REFERENCES public.operations(id);

ALTER TABLE ONLY public.push_subscriptions
    ADD CONSTRAINT push_subscriptions_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.units_loadouts
    ADD CONSTRAINT units_loadouts_loadout_id_fkey FOREIGN KEY (loadout_id) REFERENCES public.loadouts_fps(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.user_credits
    ADD CONSTRAINT user_credits_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.user_sessions
    ADD CONSTRAINT user_sessions_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.users_vehicles
    ADD CONSTRAINT users_vehicles_loaner_source_id_fkey FOREIGN KEY (loaner_source_id) REFERENCES public.users_vehicles(id) ON UPDATE CASCADE ON DELETE CASCADE;

ALTER TABLE ONLY public.users_vehicles
    ADD CONSTRAINT users_vehicles_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON UPDATE CASCADE ON DELETE CASCADE;

ALTER TABLE ONLY public.users_vehicles
    ADD CONSTRAINT users_vehicles_vehicle_fkey FOREIGN KEY (vehicle) REFERENCES public.uex_vehicles(id) ON UPDATE CASCADE ON DELETE CASCADE;

