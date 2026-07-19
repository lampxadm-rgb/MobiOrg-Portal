<?php

/**
 * UEX Daily Sync Cron — Portal
 *
 * Fetches all UEX data from the UEX API into the portal's uex_db,
 * then propagates to all active org containers via docker exec psql.
 *
 * Usage (crontab):
 *   0 4 * * * php /var/www/dsc_new/portal/cron/uex_sync.php
 *
 * Logs to: /var/log/dsc-portal-uex-sync.log
 */

declare(strict_types=1);

// --- Bootstrap portal environment ---
$portalRoot = dirname(__DIR__);

require_once $portalRoot . '/vendor/autoload.php';
require_once $portalRoot . '/src/Core/helpers.php';

// Load .env
load_env($portalRoot . '/.env');

// Timezone
$appTimezone = $_ENV['APP_TIMEZONE'] ?? 'Europe/Rome';
date_default_timezone_set($appTimezone);

// Error reporting
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// --- Log helper ---
function uexLog(string $message, string $level = 'INFO'): void
{
    $line = sprintf('[%s] [UEX-CRON] [%s] %s', date('Y-m-d H:i:s'), $level, $message);
    echo $line . "\n";
    @error_log($line . "\n", 3, '/var/log/dsc-portal-uex-sync.log');
}

// --- Main ---
uexLog('UEX daily sync started');

// commentare le 2 righe dopo aver sistemato il sync con If-None-Match If-Modified-Since
uexLog('UEX daily sync interruptad by exit(0) row in uex_sync.php:46. Remove it to make it works');
exit(0);

try {
    @set_time_limit(900); // 15 minutes max

    // 1. Sync all endpoints from UEX API → portal uex_db
    uexLog('Phase 1: Fetching data from UEX API');

    $uexService = new \App\Service\UexService();
    $syncResult = $uexService->syncAll();

    $totalImported = $syncResult['total_imported'];
    uexLog("Phase 1 complete: {$totalImported} total records imported");

    // Log per-endpoint results
    foreach ($syncResult['results'] as $endpoint => $result) {
        $status = $result['success'] ? 'OK' : 'FAILED';
        uexLog("  - {$endpoint}: {$status} ({$result['imported']} records) — {$result['message']}");
    }

    // 2. Propagate to all active containers
    uexLog('Phase 2: Propagating to containers');

    $propagationResults = $uexService->propagateToContainers();

    $successCount = 0;
    $failCount = 0;

    foreach ($propagationResults as $slug => $result) {
        if ($result['success']) {
            $successCount++;
            uexLog("  - {$slug}: OK ({$result['tables']} tables) — {$result['message']}");
        } else {
            $failCount++;
            uexLog("  - {$slug}: FAILED — {$result['message']}", 'ERROR');
        }
    }

    uexLog("Phase 2 complete: {$successCount} succeeded, {$failCount} failed");

    // Summary
    uexLog("UEX daily sync finished: {$totalImported} records imported, {$successCount}/" . ($successCount + $failCount) . " containers updated");

} catch (\Throwable $e) {
    uexLog('FATAL ERROR: ' . $e->getMessage(), 'ERROR');
    uexLog('Trace: ' . $e->getTraceAsString(), 'ERROR');
    exit(1);
}

exit(0);