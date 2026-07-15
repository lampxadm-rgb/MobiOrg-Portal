<?php

declare(strict_types=1);

/**
 * Token Cleanup Cron — physically deletes all expired registration tokens.
 *
 * Run daily via system cron, e.g.:
 *   0 3 * * * php /var/www/dsc_new/portal/cron/token_cleanup.php
 *
 * This is the ONLY place expired-token cleanup happens — it does NOT run on
 * page load. Expired tokens remain visible in the admin UI until this cron
 * runs and physically deletes them.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Core/helpers.php';

load_env(__DIR__ . '/../.env');

// Set PHP timezone to match the portal .env (must match PostgreSQL session timezone)
date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Europe/Rome');

use App\Service\RegistrationTokenService;

try {
    $service = new RegistrationTokenService();
    $count   = $service->purgeExpired();

    $timestamp = date('Y-m-d H:i:s');
    if ($count > 0) {
        echo "[{$timestamp}] Deleted {$count} expired registration token(s).\n";
    } else {
        echo "[{$timestamp}] No expired tokens to delete.\n";
    }
} catch (\Throwable $e) {
    $timestamp = date('Y-m-d H:i:s');
    error_log("[{$timestamp}] Token cleanup failed: " . $e->getMessage());
    echo "[{$timestamp}] Token cleanup failed: " . $e->getMessage() . "\n";
    exit(1);
}