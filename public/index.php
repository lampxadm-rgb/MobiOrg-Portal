<?php

declare(strict_types=1);

/**
 * Portal — Single Entry Point / Front Controller / Router
 *
 * All requests are routed through this file via .htaccess.
 * Pattern: route table (static + dynamic) with centralized auth + CSRF guards.
 */

// --- Autoload ---
require_once __DIR__ . '/../vendor/autoload.php';

// --- Helpers (must be loaded before load_env() call) ---
require_once __DIR__ . '/../src/Core/helpers.php';

// --- Environment ---
load_env(__DIR__ . '/../.env');

// --- Timezone (PHP + PostgreSQL must use the same timezone) ---
// Set PHP's default timezone from APP_TIMEZONE env var (default: Europe/Rome).
// This must run before any date/time function and before Database connects
// (the Database singleton sets the PG session timezone to match).
$appTimezone = $_ENV['APP_TIMEZONE'] ?? 'Europe/Rome';
date_default_timezone_set($appTimezone);

// Error reporting
if (($_ENV['APP_ENV'] ?? 'production') === 'development') {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
}

// --- Session + Middleware ---
App\Core\Middleware::startSession();

// --- Language switching via ?lang= query param (Bug 2 fix) ---
// Must run BEFORE Translator::init() so the chosen locale is active this request.
if (isset($_GET['lang']) && in_array($_GET['lang'], ['en', 'it'], true)) {
    $_SESSION['lang'] = $_GET['lang'];
}

// --- Translator ---
App\Core\Translator::init();

// --- Remember Me: restore session from persistent cookie if not authenticated ---
// Two separate tokens: remember_admin (portal admin) and remember_discord (OAuth).
// Only attempt if neither session namespace is set.
if (!isset($_SESSION['portal_admin']) && !isset($_SESSION['discord_user'])) {
    $rememberAuth = new \App\Service\AuthService();
    if (!$rememberAuth->checkRememberMe()) {
        $rememberDiscord = new \App\Service\DiscordOAuthService();
        $rememberDiscord->checkRememberMe();
    }
}

// --- DI Container ---
$container = new App\Core\Container();

// Register OrgService (singleton — shared across controllers)
$container->singleton(\App\Service\OrgService::class, function ($c) {
    return new \App\Service\OrgService();
});

// Register RegistryService (singleton — shared by the Registry API)
$container->singleton(\App\Service\RegistryService::class, function ($c) {
    return new \App\Service\RegistryService();
});

// Register ProvisioningService (singleton — shared, OrgService injected)
$container->singleton(\App\Service\ProvisioningService::class, function ($c) {
    return new \App\Service\ProvisioningService(
        $c->get(\App\Service\OrgService::class)
    );
});

// Register RegistryController (Api) with RegistryService injected
$container->singleton(\App\Controller\Api\RegistryController::class, function ($c) {
    return new \App\Controller\Api\RegistryController(
        $c->get(\App\Service\RegistryService::class)
    );
});

// Register CollabService (collaboration system — backed by collab_db)
$container->singleton(\App\Service\CollabService::class, function ($c) {
    return new \App\Service\CollabService(
        null,
        null,
        $c->get(\App\Service\OrgService::class)
    );
});

// Register CollabController (Api) with CollabService injected
$container->singleton(\App\Controller\Api\CollabController::class, function ($c) {
    return new \App\Controller\Api\CollabController(
        $c->get(\App\Service\CollabService::class)
    );
});

// Register RegistrationTokenService (singleton — token generation/validation)
$container->singleton(\App\Service\RegistrationTokenService::class, function ($c) {
    return new \App\Service\RegistrationTokenService();
});

// Register RegistrationTokenController with RegistrationTokenService injected
$container->singleton(\App\Controller\RegistrationTokenController::class, function ($c) {
    return new \App\Controller\RegistrationTokenController();
});

// Register BotService (singleton — manages the production bot container)
$container->singleton(\App\Service\BotService::class, function ($c) {
    return new \App\Service\BotService();
});

// Register ScwService (singleton — Star Citizen wiki data sync + propagation)
$container->singleton(\App\Service\ScwService::class, function ($c) {
    return new \App\Service\ScwService();
});

// Register ImageAdminController (factory — ProvisioningService + OrgService injected)
$container->singleton(\App\Controller\ImageAdminController::class, function ($c) {
    return new \App\Controller\ImageAdminController(
        $c->get(\App\Service\ProvisioningService::class),
        $c->get(\App\Service\OrgService::class)
    );
});

// --- Request Info ---
// parse_url() can return null for the path component on malformed REQUEST_URI
// (e.g. "//wp-includes/wlwmanifest.xml" — the leading "//" makes PHP parse it as
// schema-relative, so the host absorbs the first segment and the path is null).
// Scanner/probe traffic triggers this; without the null coalesce pathinfo() fatal-errors.
// Return a clean 404 for genuinely malformed URIs instead of routing them to "/".
$rawRequestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($rawRequestPath === null) {
    // Malformed URI (no parseable path): respond 404 without invoking the router.
    http_response_code(404);
    exit;
}
$requestUri    = $rawRequestPath;
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$routeKey      = $requestMethod . ' ' . $requestUri;

// --- Static asset exclusion (Bug 1 fix) ---
// Don't trigger flash/redirect for missing static files (favicon.ico, robots.txt,
// .css/.js/.png/.woff2, etc.). These sub-resource 404s used to set a flash in
// session that persisted and surfaced on the next page the user navigated to.
$assetExtensions = [
    'css', 'js', 'mjs', 'map', 'png', 'jpg', 'jpeg', 'gif', 'ico', 'svg',
    'webp', 'avif', 'woff', 'woff2', 'ttf', 'eot', 'otf', 'txt', 'webmanifest',
    'xml', 'json',
];
$pathInfo = pathinfo($requestUri);
if (isset($pathInfo['extension']) && in_array(strtolower($pathInfo['extension']), $assetExtensions, true)) {
    // If the file exists in public/, serve it directly.
    $realPath = realpath(__DIR__ . $requestUri);
    $publicDir = realpath(__DIR__);
    if ($realPath !== false && str_starts_with($realPath, $publicDir . '/') && is_file($realPath)) {
        // Best-effort content type; let the web server handle the rest.
        $ext = strtolower($pathInfo['extension']);
        $mime = [
            'css' => 'text/css', 'js' => 'application/javascript', 'mjs' => 'application/javascript',
            'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif', 'ico' => 'image/x-icon', 'svg' => 'image/svg+xml',
            'webp' => 'image/webp', 'avif' => 'image/avif',
            'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
            'eot' => 'application/vnd.ms-fontobject', 'otf' => 'font/otf',
            'txt' => 'text/plain', 'webmanifest' => 'application/manifest+json',
            'xml' => 'application/xml', 'json' => 'application/json', 'map' => 'application/json',
        ][$ext] ?? 'application/octet-stream';
        header('Content-Type: ' . $mime);
        readfile($realPath);
        exit;
    }
    // Missing asset: plain 404, no flash, no redirect.
    http_response_code(404);
    exit;
}

// --- Bot API port guard: only serve /api/registry/* on the configured local port ---
// Requests from the public internet (port 443) fall through to the 404 handler.
// PORTAL_REGISTRY_PORT defaults to 82 (the local vhost for bot→portal communication).
$skipRegistryRoutes = str_starts_with($requestUri, '/api/registry/')
    && (int)($_SERVER['SERVER_PORT'] ?? 0) !== (int)($_ENV['PORTAL_REGISTRY_PORT'] ?? 82);

// --- CSRF Guard (global, for all POST except /api/registry/*) ---
if ($requestMethod === 'POST' && !str_starts_with($requestUri, '/api/registry/')) {
    App\Core\Middleware::requireCsrfValid();
}

// --- Route Table (static) ---
$routes = [
    // --- HOME ---
    'GET /'        => [\App\Controller\HomeController::class, 'index'],

    // --- AUTH (portal admin username/password — secret URL) ---
    // Admin login routes are injected dynamically below from ADMIN_LOGIN_PATH.
    'GET /logout'          => [\App\Controller\AuthController::class, 'logout'],
    'POST /logout'         => [\App\Controller\AuthController::class, 'logout'],

    // --- AUTH (Discord OAuth for org admins) ---
    'GET /login'           => [\App\Controller\AuthController::class, 'discordLoginPage'],
    'GET /login/discord'   => [\App\Controller\AuthController::class, 'discordLogin'],
    'GET /callback'        => [\App\Controller\AuthController::class, 'discordCallback'],
    'POST /logout/discord' => [\App\Controller\AuthController::class, 'discordLogout'],

    // --- SSO (Cross-Domain Login for Container Sites) ---
    'GET /sso/login'        => [\App\Controller\AuthController::class, 'ssoLogin'],

    // --- Suspended org page (public — redirected to by suspended vhosts) ---
    'GET /suspended'        => [\App\Controller\OrgController::class, 'suspendedPage'],

    // --- API: Registry (bot → portal) ---
    'GET /api/registry/routing' => [\App\Controller\Api\RegistryController::class, 'routing'],
    'POST /api/registry/sso/consume' => [\App\Controller\Api\RegistryController::class, 'consumeSsoToken'],

    // --- API: Registry → Collab (container → portal, collaboration system) ---
    // These share the same /api/registry/ prefix so they inherit the port guard
    // (port 82 only) and requireRegistryKey() auth.
    'POST /api/registry/collab/requests' => [\App\Controller\Api\CollabController::class, 'createRequest'],
    'POST /api/registry/collab/events/share' => [\App\Controller\Api\CollabController::class, 'createEventShare'],
    'POST /api/registry/collab/trade/orders' => [\App\Controller\Api\CollabController::class, 'createTradeOrder'],

    // --- ORG MANAGEMENT ---
    'GET /orgs'         => [\App\Controller\OrgController::class, 'index'],
    'GET /org/register'  => [\App\Controller\OrgController::class, 'register'],
    'POST /org/register' => [\App\Controller\OrgController::class, 'store'],
    'GET /api/org/check-slug' => [\App\Controller\OrgController::class, 'checkSlug'],

    // --- REGISTRATION TOKENS (portal admin only) ---
    'GET /admin/tokens'          => [\App\Controller\RegistrationTokenController::class, 'index'],
    'POST /admin/tokens/generate'=> [\App\Controller\RegistrationTokenController::class, 'generate'],

    // --- ADMIN PROFILE (portal admin only) ---
    'GET /admin/profile'              => [\App\Controller\AuthController::class, 'profile'],
    'POST /admin/profile/password'    => [\App\Controller\AuthController::class, 'changePassword'],
    'POST /admin/profile/username'    => [\App\Controller\AuthController::class, 'changeUsername'],

    // --- BOT MANAGEMENT (portal admin only) ---
    'GET /bot'          => [\App\Controller\BotController::class, 'index'],
    'GET /bot/logs'     => [\App\Controller\BotController::class, 'logs'],
    'POST /bot/start'   => [\App\Controller\BotController::class, 'start'],
    'POST /bot/stop'    => [\App\Controller\BotController::class, 'stop'],
    'POST /bot/restart' => [\App\Controller\BotController::class, 'restart'],
    'POST /bot/rebuild'         => [\App\Controller\BotController::class, 'rebuild'],
    'GET /bot/rebuild-status'   => [\App\Controller\BotController::class, 'rebuildStatus'],

    // --- SCW (Star Citizen Wiki) DATA MANAGEMENT (portal admin only) ---
    'GET /admin/scw'              => [\App\Controller\ScwAdminController::class, 'index'],
    'POST /admin/scw/sync'        => [\App\Controller\ScwAdminController::class, 'sync'],
    'POST /admin/scw/sync-all'    => [\App\Controller\ScwAdminController::class, 'syncAll'],
    'POST /admin/scw/sync-amenities' => [\App\Controller\ScwAdminController::class, 'syncAmenities'],
    'POST /admin/scw/propagate'   => [\App\Controller\ScwAdminController::class, 'propagate'],
    'GET /admin/scw/status'       => [\App\Controller\ScwAdminController::class, 'status'],

    // --- BASE IMAGE MANAGEMENT (portal admin only) ---
    'GET /admin/image'                => [\App\Controller\ImageAdminController::class, 'index'],
    'POST /admin/image/rebuild'       => [\App\Controller\ImageAdminController::class, 'rebuild'],
    'GET /admin/image/rebuild-status' => [\App\Controller\ImageAdminController::class, 'rebuildStatus'],
    'POST /admin/image/apply'         => [\App\Controller\ImageAdminController::class, 'apply'],
    'GET /admin/image/apply-status'   => [\App\Controller\ImageAdminController::class, 'applyStatus'],
    'GET /admin/image/logs'           => [\App\Controller\ImageAdminController::class, 'logs'],
];

// --- Route Table (dynamic, regex) ---
$dynamicRoutes = [
    // GET /api/registry/org/{guild_id}
    '#^GET /api/registry/org/(\d+)$#' => [
        \App\Controller\Api\RegistryController::class, 'getOrg',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/org/{guild_id}/config
    '#^POST /api/registry/org/(\d+)/config$#' => [
        \App\Controller\Api\RegistryController::class, 'updateConfig',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/settings/{org_id}
    '#^GET /api/registry/collab/settings/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'getSettings',
        fn($m) => [$m[1]],
    ],
    // PUT /api/registry/collab/settings/{org_id} (mapped as POST for PHP simplicity)
    '#^POST /api/registry/collab/settings/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'updateSettings',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/discovery/{org_id}
    '#^GET /api/registry/collab/discovery/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'discovery',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/resolve/{slug}
    '#^GET /api/registry/collab/resolve/([A-Za-z0-9_-]+)$#' => [
        \App\Controller\Api\CollabController::class, 'resolveBySlug',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/friends/{org_id}
    '#^GET /api/registry/collab/friends/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'listFriends',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/friends/{org_id}/invitable — orgs available to invite as a friend
    '#^GET /api/registry/collab/friends/(\d+)/invitable$#' => [
        \App\Controller\Api\CollabController::class, 'invitableOrgs',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/friends/{org_id} — invite
    '#^POST /api/registry/collab/friends/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'inviteFriend',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/friends/{org_id}/respond — accept/decline
    '#^POST /api/registry/collab/friends/(\d+)/respond$#' => [
        \App\Controller\Api\CollabController::class, 'respondToInvitation',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/friends/{org_id}/{friend_org_id}/remove
    '#^POST /api/registry/collab/friends/(\d+)/(\d+)/remove$#' => [
        \App\Controller\Api\CollabController::class, 'removeFriend',
        fn($m) => [$m[1], $m[2]],
    ],
    // GET /api/registry/collab/requests/incoming/{org_id}
    '#^GET /api/registry/collab/requests/incoming/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'listIncomingRequests',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/requests/outgoing/{org_id}
    '#^GET /api/registry/collab/requests/outgoing/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'listOutgoingRequests',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/requests/count/{org_id}
    '#^GET /api/registry/collab/requests/count/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'countPendingRequests',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/requests/{request_id}/respond
    '#^POST /api/registry/collab/requests/(\d+)/respond$#' => [
        \App\Controller\Api\CollabController::class, 'respondToRequest',
        fn($m) => [$m[1]],
    ],
    // ── Event Sharing ──
    // POST /api/registry/collab/events/{share_id}/update-data
    '#^POST /api/registry/collab/events/(\d+)/update-data$#' => [
        \App\Controller\Api\CollabController::class, 'updateEventShareData',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/cancel
    '#^POST /api/registry/collab/events/(\d+)/cancel$#' => [
        \App\Controller\Api\CollabController::class, 'cancelEventShare',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/cancel-org
    '#^POST /api/registry/collab/events/(\d+)/cancel-org$#' => [
        \App\Controller\Api\CollabController::class, 'cancelEventShareForOrg',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/events/by-event/{org_id}?original_event_ref=...
    '#^GET /api/registry/collab/events/by-event/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'getEventSharesForEvent',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/events/incoming/{org_id}
    '#^GET /api/registry/collab/events/incoming/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'listIncomingEventShares',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/events/outgoing/{org_id}
    '#^GET /api/registry/collab/events/outgoing/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'listOutgoingEventShares',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/events/count/{org_id}
    '#^GET /api/registry/collab/events/count/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'countPendingEventShares',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/events/accepted/{org_id}
    '#^GET /api/registry/collab/events/accepted/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'listAcceptedIncomingShares',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/accept
    '#^POST /api/registry/collab/events/(\d+)/accept$#' => [
        \App\Controller\Api\CollabController::class, 'acceptEventShare',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/decline
    '#^POST /api/registry/collab/events/(\d+)/decline$#' => [
        \App\Controller\Api\CollabController::class, 'declineEventShare',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/withdraw
    '#^POST /api/registry/collab/events/(\d+)/withdraw$#' => [
        \App\Controller\Api\CollabController::class, 'withdrawEventShare',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/participants
    '#^POST /api/registry/collab/events/(\d+)/participants$#' => [
        \App\Controller\Api\CollabController::class, 'updateEventShareParticipants',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/events/{share_id}/participants
    '#^GET /api/registry/collab/events/(\d+)/participants$#' => [
        \App\Controller\Api\CollabController::class, 'getEventShareParticipants',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/starcomms-members
    '#^POST /api/registry/collab/events/(\d+)/starcomms-members$#' => [
        \App\Controller\Api\CollabController::class, 'pushStarCommsMembers',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/events/{share_id}/starcomms-members
    '#^GET /api/registry/collab/events/(\d+)/starcomms-members$#' => [
        \App\Controller\Api\CollabController::class, 'getStarCommsMembers',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/starcomms-launchers
    // Host pushes launcher URLs minted for a partner org.
    '#^POST /api/registry/collab/events/(\d+)/starcomms-launchers$#' => [
        \App\Controller\Api\CollabController::class, 'pushStarCommsLaunchers',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/events/{share_id}/starcomms-launchers?org_id={org_id}
    // Partner fetches launcher URLs the host minted for it.
    '#^GET /api/registry/collab/events/(\d+)/starcomms-launchers$#' => [
        \App\Controller\Api\CollabController::class, 'getStarCommsLaunchers',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/claim-starcomms-host
    '#^POST /api/registry/collab/events/(\d+)/claim-starcomms-host$#' => [
        \App\Controller\Api\CollabController::class, 'claimStarCommsHost',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/release-starcomms-host (internal)
    '#^POST /api/registry/collab/events/(\d+)/release-starcomms-host$#' => [
        \App\Controller\Api\CollabController::class, 'releaseStarCommsHost',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/events/{share_id}/local-ref
    '#^POST /api/registry/collab/events/(\d+)/local-ref$#' => [
        \App\Controller\Api\CollabController::class, 'updateEventShareLocalRef',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/events/{share_id} — full share detail + participants.
    // IMPORTANT: must come AFTER the suffixed routes above (participants,
    // starcomms-members, claim-starcomms-host) so the bare (\d+)$ pattern
    // does not shadow them.
    '#^GET /api/registry/collab/events/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'getEventShareDetail',
        fn($m) => [$m[1]],
    ],

    // --- Cross-Org Merchant Trading ---

    // POST /api/registry/collab/trade/listings/{org_id} — push listings
    '#^POST /api/registry/collab/trade/listings/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'pushTradeListings',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/trade/listings/{org_id} — browse listings
    '#^GET /api/registry/collab/trade/listings/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'getTradeListings',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/trade/listing/{listing_id} — single listing
    '#^GET /api/registry/collab/trade/listing/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'getTradeListing',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/trade/orders/incoming/{org_id}
    '#^GET /api/registry/collab/trade/orders/incoming/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'listIncomingTradeOrders',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/trade/orders/outgoing/{org_id}
    '#^GET /api/registry/collab/trade/orders/outgoing/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'listOutgoingTradeOrders',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/trade/orders/{order_id}/status
    '#^POST /api/registry/collab/trade/orders/(\d+)/status$#' => [
        \App\Controller\Api\CollabController::class, 'updateTradeOrderStatus',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/trade/orders/{order_id}/confirm-receipt
    // Buyer confirms asset receipt (independent confirmation system).
    '#^POST /api/registry/collab/trade/orders/(\d+)/confirm-receipt$#' => [
        \App\Controller\Api\CollabController::class, 'confirmTradeOrderReceipt',
        fn($m) => [$m[1]],
    ],
    // POST /api/registry/collab/trade/orders/{order_id}/confirm-auec
    // Seller confirms aUEC receipt (independent confirmation system).
    '#^POST /api/registry/collab/trade/orders/(\d+)/confirm-auec$#' => [
        \App\Controller\Api\CollabController::class, 'confirmTradeOrderAuec',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/trade/orders/count/{org_id}
    '#^GET /api/registry/collab/trade/orders/count/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'countIncomingTradeOrders',
        fn($m) => [$m[1]],
    ],
    // GET /api/registry/collab/trade/orders/{order_id} — single order detail.
    // IMPORTANT: must come AFTER the suffixed routes above (status, count,
    // incoming, outgoing) so the bare (\d+)$ pattern does not shadow them.
    '#^GET /api/registry/collab/trade/orders/(\d+)$#' => [
        \App\Controller\Api\CollabController::class, 'getTradeOrder',
        fn($m) => [$m[1]],
    ],
    // GET /org/{id} — org detail
    '#^GET /org/(\d+)$#' => [
        \App\Controller\OrgController::class, 'show',
        fn($m) => [(int)$m[1]],
    ],
    // GET /org/{id}/logs — container logs (HTMX partial, portal admin only)
    '#^GET /org/(\d+)/logs$#' => [
        \App\Controller\OrgController::class, 'logs',
        fn($m) => [(int)$m[1]],
    ],
    // GET /org/{id}/bot-status — real-time bot presence (HTMX partial)
    '#^GET /org/(\d+)/bot-status$#' => [
        \App\Controller\OrgController::class, 'botStatus',
        fn($m) => [(int)$m[1]],
    ],
    // POST /org/{id}/suspend
    '#^POST /org/(\d+)/suspend$#' => [
        \App\Controller\OrgController::class, 'suspend',
        fn($m) => [(int)$m[1]],
    ],
    // POST /org/{id}/activate
    '#^POST /org/(\d+)/activate$#' => [
        \App\Controller\OrgController::class, 'activate',
        fn($m) => [(int)$m[1]],
    ],
    // POST /org/{id}/regenerate-secret
    '#^POST /org/(\d+)/regenerate-secret$#' => [
        \App\Controller\OrgController::class, 'regenerateSecret',
        fn($m) => [(int)$m[1]],
    ],
    // POST /org/{id}/reprovision
    '#^POST /org/(\d+)/reprovision$#' => [
        \App\Controller\OrgController::class, 'reprovision',
        fn($m) => [(int)$m[1]],
    ],
    // POST /org/{id}/provision
    '#^POST /org/(\d+)/provision$#' => [
        \App\Controller\OrgController::class, 'provision',
        fn($m) => [(int)$m[1]],
    ],
    // POST /org/{id}/restart
    '#^POST /org/(\d+)/restart$#' => [
        \App\Controller\OrgController::class, 'restart',
        fn($m) => [(int)$m[1]],
    ],
    // GET /org/{id}/provision-status — poll provisioning status (HTMX partial)
    '#^GET /org/(\d+)/provision-status$#' => [
        \App\Controller\OrgController::class, 'provisionStatus',
        fn($m) => [(int)$m[1]],
    ],
    // POST /org/{id}/deprovision
    '#^POST /org/(\d+)/deprovision$#' => [
        \App\Controller\OrgController::class, 'deprovision',
        fn($m) => [(int)$m[1]],
    ],
    // POST /org/{id}/delete
    '#^POST /org/(\d+)/delete$#' => [
        \App\Controller\OrgController::class, 'delete',
        fn($m) => [(int)$m[1]],
    ],
    // POST /org/{id}/admins/add — add an org admin (org admin or portal admin)
    '#^POST /org/(\d+)/admins/add$#' => [
        \App\Controller\OrgController::class, 'addAdmin',
        fn($m) => [(int)$m[1]],
    ],
    // POST /org/{id}/admins/{discordId}/remove — remove an org admin
    '#^POST /org/(\d+)/admins/(\d+)/remove$#' => [
        \App\Controller\OrgController::class, 'removeAdmin',
        fn($m) => [(int)$m[1], (int)$m[2]],
    ],
    // POST /admin/tokens/{id}/delete — delete a registration token
    '#^POST /admin/tokens/(\d+)/delete$#' => [
        \App\Controller\RegistrationTokenController::class, 'delete',
        fn($m) => [(int)$m[1]],
    ],
];

// --- Dynamic admin login routes (secret URL) ---
// The portal admin login is accessible ONLY via the path in ADMIN_LOGIN_PATH.
// It is NOT linked from any public page. Default fallback is a non-obvious path.
$adminLoginPath = $_ENV['ADMIN_LOGIN_PATH'] ?? '/portal-admin-7f3k9x2q';
if ($adminLoginPath !== '' && !str_starts_with($adminLoginPath, '/')) {
    $adminLoginPath = '/' . $adminLoginPath;
}
$adminLoginPath = rtrim($adminLoginPath, '/');
if ($adminLoginPath !== '' && $adminLoginPath !== '/') {
    $routes['GET '  . $adminLoginPath] = [\App\Controller\AuthController::class, 'login'];
    $routes['POST ' . $adminLoginPath] = [\App\Controller\AuthController::class, 'authenticate'];
}

// --- Public routes (no auth required) ---
$publicRoutes = [
    'GET /',
    'GET /login',
    'GET /logout',
    'POST /logout',
    // Discord OAuth (public — state CSRF is handled internally)
    'GET /login/discord',
    'GET /callback',
    'POST /logout/discord',
    // SSO (public — initiates/completes the cross-domain login flow)
    'GET /sso/login',
    // Suspended org page (public — no auth needed, it's a static info page)
    'GET /suspended',
];

// Add the secret admin login paths to the public routes whitelist
// (so the auth guard does not block the login page itself)
if ($adminLoginPath !== '' && $adminLoginPath !== '/') {
    $publicRoutes[] = 'GET '  . $adminLoginPath;
    $publicRoutes[] = 'POST ' . $adminLoginPath;
}

// Regex patterns for public dynamic routes
$publicRoutePatterns = [
    '#^GET /api/registry/#',
    '#^POST /api/registry/#',
];

/**
 * Centralized authentication guard.
 * Redirects unauthenticated users to /login (with return URL saved in session).
 * HTMX-aware: emits HX-Redirect header.
 */
function requireAuthOrRedirect(string $routeKey): void
{
    global $publicRoutes, $publicRoutePatterns;

    if (in_array($routeKey, $publicRoutes, true)) {
        return;
    }
    foreach ($publicRoutePatterns as $pattern) {
        if (preg_match($pattern, $routeKey)) {
            return;
        }
    }

    // Accept either portal admin session or Discord OAuth user session
    if (isset($_SESSION['portal_admin']) || isset($_SESSION['discord_user'])) {
        return;
    }

    $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'] ?? '/';
    $_SESSION['flash'] = [
        'type'    => 'info',
        'message' => trans('auth.login_required'),
    ];

    if (isset($_SERVER['HTTP_HX_REQUEST'])) {
        http_response_code(200);
        header('HX-Redirect: /login');
    } else {
        header('Location: /login');
    }
    exit;
}

// --- Route Dispatcher ---
try {
    // 1. Static route table
    if (!$skipRegistryRoutes && isset($routes[$routeKey])) {
        // API registry routes need key auth
        if (str_starts_with($requestUri, '/api/registry/')) {
            App\Core\Middleware::requireRegistryKey();
        }

        // Auth guard (skip for API registry — uses key auth)
        if (!str_starts_with($requestUri, '/api/registry/')) {
            requireAuthOrRedirect($routeKey);
        }

        [$controllerClass, $method] = $routes[$routeKey];

        $controller = $container->has($controllerClass)
            ? $container->get($controllerClass)
            : new $controllerClass();
        $controller->$method();
        exit;
    }

    // 2. Dynamic route table (regex)
    foreach ($dynamicRoutes as $pattern => $routeInfo) {
        if (!$skipRegistryRoutes && preg_match($pattern, $routeKey, $matches)) {
            // API registry routes need key auth
            if (str_starts_with($requestUri, '/api/registry/')) {
                App\Core\Middleware::requireRegistryKey();
            }

            // Auth guard (skip for API registry — uses key auth)
            if (!str_starts_with($requestUri, '/api/registry/')) {
                requireAuthOrRedirect($routeKey);
            }

            [$controllerClass, $method, $paramMap] = $routeInfo;
            $args = $paramMap($matches);

            $controller = $container->has($controllerClass)
                ? $container->get($controllerClass)
                : new $controllerClass();
            $controller->$method(...$args);
            exit;
        }
    }

    // 3. 404 Not Found
    //
    // Bug 1 fix: only set the "Page not found" flash for genuine page
    // navigation (HTML/HTMX requests). Sub-resource requests (X-Requested-With:
    // XMLHttpRequest, non-HTML Accept headers, partial content fetches) get a
    // plain 404 without writing a flash into the session — otherwise the flash
    // persists and surfaces on the next page the user visits.
    $isHtmlRequest = true;
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) &&
        strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        $isHtmlRequest = false;
    } elseif (stripos($accept, 'text/html') === false && $accept !== '' && stripos($accept, '*/*') === false) {
        $isHtmlRequest = false;
    }

    if (isset($_SESSION['portal_admin']) || isset($_SESSION['discord_user'])) {
        if ($isHtmlRequest) {
            $_SESSION['flash'] = [
                'type'    => 'warning',
                'message' => trans('common.page_not_found'),
            ];
            if (isset($_SERVER['HTTP_HX_REQUEST'])) {
                http_response_code(200);
                header('HX-Redirect: /');
            } else {
                header('Location: /');
            }
            exit;
        }
        // Non-HTML sub-resource: plain 404, no flash, no redirect.
        http_response_code(404);
        exit;
    }

    // Guest hitting a 404: treat like a protected route (only for HTML requests)
    if ($isHtmlRequest) {
        requireAuthOrRedirect($routeKey);
    }
    http_response_code(404);
    echo '404 Not Found';
} catch (Exception $e) {
    error_log('Router error: ' . $e->getMessage());
    http_response_code(500);
    echo 'Internal Server Error';
}