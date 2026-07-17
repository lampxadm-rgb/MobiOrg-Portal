#!/usr/bin/env php
<?php

/**
 * CLI tool: provision an org asynchronously (called by ProvisioningService::provisionAsync()).
 *
 * This script is launched via nohup in a background shell script. It
 * bootstraps the portal autoloader + environment, calls
 * ProvisioningService::provision($orgId), and exits with 0 on success or 1
 * on failure. The wrapper script (/tmp/dsc-provision-{slug}.sh) captures
 * stdout/stderr to the log file and writes the status file.
 *
 * Usage:
 *   php bin/provision_org.php {orgId}
 *
 * Exit codes:
 *   0 — provisioning succeeded
 *   1 — provisioning failed (error message in stdout)
 */

declare(strict_types=1);

// Bootstrap autoloader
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

// Load helpers (load_env, env(), csrf_field, trans, etc.)
require_once __DIR__ . '/../src/Core/helpers.php';

// Load environment
load_env(__DIR__ . '/../.env');

// Set timezone (must match the web app)
$appTimezone = $_ENV['APP_TIMEZONE'] ?? 'Europe/Rome';
date_default_timezone_set($appTimezone);

// Validate arguments
if ($argc < 2) {
    fwrite(STDERR, "Usage: php bin/provision_org.php {orgId}\n");
    exit(1);
}

$orgId = (int)$argv[1];
if ($orgId <= 0) {
    fwrite(STDERR, "Error: Invalid org ID (must be a positive integer)\n");
    exit(1);
}

use App\Service\OrgService;
use App\Service\ProvisioningService;

// Run provisioning
try {
    $orgService = new OrgService();
    $provisioningService = new ProvisioningService($orgService);

    echo "--- Calling ProvisioningService::provision({$orgId}) ---\n";
    $result = $provisioningService->provision($orgId);

    echo "\n--- Provisioning result ---\n";
    echo "Success: " . ($result['success'] ? 'true' : 'false') . "\n";
    echo "Message: " . $result['message'] . "\n";

    if (!empty($result['steps'])) {
        echo "\nSteps:\n";
        foreach ($result['steps'] as $step) {
            $status = $step['success'] ? 'OK' : 'FAIL';
            echo "  [{$status}] {$step['step']}: {$step['message']}\n";
        }
    }

    if ($result['success']) {
        exit(0);
    } else {
        exit(1);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "Exception: " . $e->getMessage() . "\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n");
    exit(1);
}