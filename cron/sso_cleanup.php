#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * SSO Token Cleanup — deletes expired and consumed SSO tokens.
 *
 * Run daily via cron: 0 3 * * * /usr/bin/php /var/www/dsc_new/portal/cron/sso_cleanup.php
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Core/helpers.php';

load_env(__DIR__ . '/../.env');

// Set PHP timezone to match the portal .env (must match PostgreSQL session timezone)
date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Europe/Rome');

use App\Service\SsoService;

$ssoService = new SsoService();
$deleted = $ssoService->cleanExpiredTokens();

// Log result (to stderr so cron can capture it)
if ($deleted > 0) {
    error_log(sprintf('[sso_cleanup] Deleted %d expired SSO tokens.', $deleted));
}