#!/usr/bin/env php
<?php

/**
 * CLI tool: propagate Star Citizen Wiki (SCW) data from the portal's scw_db
 * to the dev site's local dsc_db database.
 *
 * The dev site (/var/www/dsc_new/html) runs directly on the host — NOT in a
 * Docker container — so ScwService::propagateToContainer() (which uses
 * `docker exec psql`) does not work. This script uses the new
 * ScwService::propagateToDirectDb() method, which executes the generated
 * upsert SQL directly via a PDO connection.
 *
 * Usage:
 *   sudo php portal/bin/propagate_scw_to_dev.php
 *   php portal/bin/propagate_scw_to_dev.php
 *
 * Exit codes:
 *   0 — propagation succeeded
 *   1 — propagation failed (error message in stdout)
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Bootstrap: autoloader
// ---------------------------------------------------------------------------
$autoloadPaths = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../../vendor/autoload.php',
];
$loaded = false;
foreach ($autoloadPaths as $path) {
    if (file_exists($path)) {
        require_once $path;
        $loaded = true;
        break;
    }
}
if (!$loaded) {
    fwrite(STDERR, "Error: Could not find composer autoloader.\n");
    fwrite(STDERR, "Run 'composer install' or 'composer dump-autoload' first.\n");
    exit(1);
}

// Load helpers (load_env, env(), trans, etc.)
require_once __DIR__ . '/../src/Core/helpers.php';

// ---------------------------------------------------------------------------
// Load portal .env (source SCW_DB credentials)
// ---------------------------------------------------------------------------
$portalEnvPath = __DIR__ . '/../.env';
if (!file_exists($portalEnvPath)) {
    fwrite(STDERR, "Error: Portal .env file not found at {$portalEnvPath}\n");
    exit(1);
}
load_env($portalEnvPath);

// ---------------------------------------------------------------------------
// Load dev site .env (target dsc_db credentials)
// ---------------------------------------------------------------------------
// Resolve the html/.env path relative to the workspace root.
// portal/bin/propagate_scw_to_dev.php → ../../html/.env
$devEnvPath = dirname(__DIR__, 2) . '/html/.env';
if (!file_exists($devEnvPath)) {
    fwrite(STDERR, "Error: Dev site .env file not found at {$devEnvPath}\n");
    exit(1);
}

// Parse the dev .env WITHOUT using load_env() — we need to extract the
// DB credentials into local variables. The portal's load_env() sets $_ENV
// but won't override existing keys ("Don't override existing env vars").
// The portal .env already defines DB_HOST, DB_PORT, DB_NAME, DB_USER,
// DB_PASSWORD (for portal_db), so we must NOT let load_env() overwrite them.
// Instead, parse the dev .env directly to read the dev DB credentials.
$devDbConfig = parseEnvForDbCredentials($devEnvPath);

// ---------------------------------------------------------------------------
// Validate dev DB credentials
// ---------------------------------------------------------------------------
$requiredKeys = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];
$missing = [];
foreach ($requiredKeys as $key) {
    if (!isset($devDbConfig[$key]) || $devDbConfig[$key] === '') {
        $missing[] = $key;
    }
}
if (!empty($missing)) {
    fwrite(STDERR, "Error: Missing dev DB credentials in {$devEnvPath}: " . implode(', ', $missing) . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Set timezone (must match the web app)
// ---------------------------------------------------------------------------
$appTimezone = $_ENV['APP_TIMEZONE'] ?? 'Europe/Rome';
date_default_timezone_set($appTimezone);

// ---------------------------------------------------------------------------
// Create PDO connection to the dev dsc_db
// ---------------------------------------------------------------------------
use App\Service\ScwService;
use App\Core\ScwDatabase;

// Ensure ScwDatabase picks up the portal SCW_DB_* vars from $_ENV.
// load_env() already set them above. ScwDatabase::getInstance() reads:
//   SCW_DB_HOST (fallback DB_HOST), SCW_DB_PORT (fallback DB_PORT),
//   SCW_DB_NAME, SCW_DB_USER (fallback DB_USER), SCW_DB_PASSWORD (fallback DB_PASSWORD)
// The portal .env sets SCW_DB_NAME=scw_db, DB_USER=portal, DB_PASSWORD=..., DB_HOST=/var/run/postgresql

fwrite(STDOUT, "=== SCW Data Propagation: portal scw_db → dev {$devDbConfig['DB_NAME']} ===\n\n");

// Build DSN for the dev database
$devDsn = sprintf(
    'pgsql:host=%s;port=%s;dbname=%s',
    $devDbConfig['DB_HOST'],
    $devDbConfig['DB_PORT'],
    $devDbConfig['DB_NAME']
);

$devDbOptions = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $devDb = new PDO($devDsn, $devDbConfig['DB_USER'], $devDbConfig['DB_PASSWORD'], $devDbOptions);
    $devDb->exec("SET NAMES 'UTF8'");
    fwrite(STDOUT, "Connected to target DB: {$devDbConfig['DB_NAME']}@{$devDbConfig['DB_HOST']}:{$devDbConfig['DB_PORT']} (user: {$devDbConfig['DB_USER']})\n");
} catch (\PDOException $e) {
    fwrite(STDERR, "Error: Failed to connect to dev DB ({$devDbConfig['DB_NAME']}): " . $e->getMessage() . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Verify source SCW_DB connection works (indirectly via ScwService constructor)
// ---------------------------------------------------------------------------
try {
    // ScwService constructor connects to scw_db via ScwDatabase singleton
    $scwService = new ScwService();
    $stats = $scwService->getSystemStats();
    fwrite(STDOUT, "Connected to source DB: scw_db\n");
    fwrite(STDOUT, "Source row counts:\n");
    fwrite(STDOUT, sprintf("  scw_vehicles:         %s\n", $stats['vehicles']));
    fwrite(STDOUT, sprintf("  scw_items:            %s\n", $stats['items']));
    fwrite(STDOUT, sprintf("  scw_commodities:      %s\n", $stats['commodities']));
    fwrite(STDOUT, sprintf("  scw_locations:         %s\n", $stats['locations']));
    fwrite(STDOUT, sprintf("  scw_manufacturers:    %s\n", $stats['manufacturers']));
    fwrite(STDOUT, sprintf("  scw_vehicles w/loaners: %s\n", $stats['loaners']));
    fwrite(STDOUT, "\n");
} catch (\Throwable $e) {
    fwrite(STDERR, "Error: Failed to connect to source scw_db: " . $e->getMessage() . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Run propagation
// ---------------------------------------------------------------------------
fwrite(STDOUT, "Propagating data...\n\n");

try {
    $result = $scwService->propagateToDirectDb($devDb, 'dev');

    fwrite(STDOUT, "--- Propagation result ---\n");
    fwrite(STDOUT, "Success: " . ($result['success'] ? 'true' : 'false') . "\n");
    fwrite(STDOUT, "Tables propagated: " . $result['tables'] . "\n");
    fwrite(STDOUT, "Message: " . $result['message'] . "\n");

    // Show post-propagation row counts in the target DB
    fwrite(STDOUT, "\n--- Target DB row counts (after propagation) ---\n");
    $checkTables = [
        'scw_vehicles'              => 'scw_vehicles',
        'scw_shipmatrix_vehicles'   => 'scw_shipmatrix_vehicles',
        'scw_items'                 => 'scw_items',
        'scw_commodities'           => 'scw_commodities',
        'scw_locations'             => 'scw_locations',
        'scw_manufacturers'         => 'scw_manufacturers',
    ];
    foreach ($checkTables as $table => $label) {
        try {
            $count = (int)$devDb->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
            fwrite(STDOUT, sprintf("  %-22s %d rows\n", $label . ':', $count));
        } catch (\Throwable $e) {
            fwrite(STDOUT, sprintf("  %-22s ERROR: %s\n", $label . ':', $e->getMessage()));
        }
    }

    if ($result['success']) {
        fwrite(STDOUT, "\n✅ Propagation completed successfully.\n");
        exit(0);
    } else {
        fwrite(STDOUT, "\n❌ Propagation completed with errors.\n");
        exit(1);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "\nException during propagation: " . $e->getMessage() . "\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Helper: parse an .env file and extract only DB_* credentials.
//
// We use a dedicated parser (not load_env) because the portal .env has
// already been loaded with its own DB_* vars. load_env() won't override
// existing keys, so we need separate extraction. This also handles the
// tricky password containing '$' characters correctly by reading the raw
// value without PHP string interpolation.
//
// @param string $path Absolute path to the .env file
// @return array<string, string> Keys: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD
// ---------------------------------------------------------------------------
function parseEnvForDbCredentials(string $path): array
{
    $result = [];
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return $result;
    }

    $dbKeys = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];

    foreach ($lines as $line) {
        $line = trim($line);

        // Skip comments and empty lines
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        // Split on first '=' only (values may contain '=')
        if (!str_contains($line, '=')) {
            continue;
        }
        $parts = explode('=', $line, 2);
        $key = trim($parts[0]);
        $value = trim($parts[1]);

        // Strip surrounding quotes (single or double) if present.
        // IMPORTANT: only strip if the value is fully wrapped (matching pair).
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }

        if (in_array($key, $dbKeys, true)) {
            $result[$key] = $value;
        }
    }

    return $result;
}