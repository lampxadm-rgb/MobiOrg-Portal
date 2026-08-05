<?php

/**
 * Star Citizen Wiki (SCW) Daily Sync Cron — Portal
 *
 * Fetches all Star Citizen universe data from the star-citizen.wiki API
 * into the portal's scw_db, then propagates to all active org containers
 * via docker exec psql.
 *
 * Usage (crontab):
 *   0 4 * * * php /var/www/dsc_new/portal/cron/scw_sync.php
 *
 * Logs to: /var/log/dsc-portal-scw-sync.log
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
function scwLog(string $message, string $level = 'INFO'): void
{
    $line = sprintf('[%s] [SCW-CRON] [%s] %s', date('Y-m-d H:i:s'), $level, $message);
    echo $line . "\n";
    @error_log($line . "\n", 3, '/var/log/dsc-portal-scw-sync.log');
}

// --- Main ---
scwLog('Star Citizen Wiki daily sync started');

try {
    @set_time_limit(900); // 15 minutes max

    // 1. Sync all endpoints from wiki API → portal scw_db
    //    The version gate skips the full fetch+upsert cycle when the SC live
    //    version is unchanged since the last sync (daily cron optimisation).
    scwLog('Phase 1: Fetching data from star-citizen.wiki API');

    $scwService = new \App\Service\ScwService();
    $syncResult = $scwService->syncAll();

    // Version-gated skip: SC live version unchanged → no data changed.
    if (!empty($syncResult['skipped'])) {
        $current = $syncResult['current_version'] ?? '?';
        $stored = $syncResult['stored_version'] ?? '?';
        scwLog("Phase 1 skipped: SC live version unchanged (current: {$current}, stored: {$stored}) — no fetch needed");
        scwLog("SCW daily sync finished: skipped (version unchanged), 0 records imported, 0 containers updated");
        exit(0);
    }

    $totalImported = $syncResult['total_imported'];
    scwLog("Phase 1 complete: {$totalImported} total records imported");

    // Log per-endpoint results
    foreach ($syncResult['results'] as $endpoint => $result) {
        $status = $result['success'] ? 'OK' : 'FAILED';
        scwLog("  - {$endpoint}: {$status} ({$result['imported']} records) — {$result['message']}");
    }

    // 2. Propagate to all active containers
    scwLog('Phase 2: Propagating to containers');

    $propagationResults = $scwService->propagateToContainers();

    $successCount = 0;
    $failCount = 0;

    foreach ($propagationResults as $slug => $result) {
        if ($result['success']) {
            $successCount++;
            scwLog("  - {$slug}: OK ({$result['tables']} tables) — {$result['message']}");
        } else {
            $failCount++;
            scwLog("  - {$slug}: FAILED — {$result['message']}", 'ERROR');
        }
    }

    scwLog("Phase 2 complete: {$successCount} succeeded, {$failCount} failed");

    // Summary
    scwLog("SCW daily sync finished: {$totalImported} records imported, {$successCount}/" . ($successCount + $failCount) . " containers updated");

} catch (\Throwable $e) {
    scwLog('FATAL ERROR: ' . $e->getMessage(), 'ERROR');
    scwLog('Trace: ' . $e->getTraceAsString(), 'ERROR');
    exit(1);
}

exit(0);