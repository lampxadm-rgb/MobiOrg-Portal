#!/usr/bin/env php
<?php

/**
 * CLI tool: generate VAPID keypairs for Web Push notifications.
 *
 * Usage:
 *   php bin/generate_vapid_keys.php                  # Print keys to stdout
 *   php bin/generate_vapid_keys.php --write=.env     # Update an existing .env file
 *   php bin/generate_vapid_keys.php --write=portal/.env
 *
 * When --write is used, the script replaces VAPID_PUBLIC_KEY= and VAPID_PRIVATE_KEY=
 * lines in the target file (or appends them if missing). Existing non-empty values
 * are overwritten only if --force is also passed.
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

use App\Util\VapidKeyGenerator;

// --- Parse CLI args ---
$writePath = null;
$force = false;

$argv = $_SERVER['argv'] ?? [];
for ($i = 1; $i < count($argv); $i++) {
    $arg = $argv[$i];
    if (str_starts_with($arg, '--write=')) {
        $writePath = substr($arg, 8);
    } elseif ($arg === '--write' && isset($argv[$i + 1])) {
        $writePath = $argv[++$i];
    } elseif ($arg === '--force') {
        $force = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        printUsage();
        exit(0);
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n");
        printUsage();
        exit(1);
    }
}

function printUsage(): void
{
    echo "Usage: php bin/generate_vapid_keys.php [options]\n";
    echo "\n";
    echo "Options:\n";
    echo "  --write=<path>  Update the .env file at <path> with the generated keys.\n";
    echo "                  Replaces VAPID_PUBLIC_KEY=/VAPID_PRIVATE_KEY= lines,\n";
    echo "                  or appends them if missing.\n";
    echo "  --force         Overwrite existing non-empty VAPID keys in the .env file.\n";
    echo "                  (Without --force, non-empty existing keys are preserved.)\n";
    echo "  --help, -h      Show this help message.\n";
    echo "\n";
    echo "Without --write, keys are printed to stdout for manual copy/paste.\n";
}

// --- Generate keys ---
try {
    $keys = VapidKeyGenerator::generate();
} catch (\RuntimeException $e) {
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}

$publicKey = $keys['publicKey'];
$privateKey = $keys['privateKey'];

// --- Mode: print to stdout ---
if ($writePath === null) {
    echo "VAPID Keys Generated!\n";
    echo "---------------------\n";
    echo "Add these lines to your .env file:\n\n";
    echo "VAPID_PUBLIC_KEY=" . $publicKey . "\n";
    echo "VAPID_PRIVATE_KEY=" . $privateKey . "\n";
    exit(0);
}

// --- Mode: write to .env file ---
$writePath = realpath($writePath) ?: $writePath;

if (!file_exists($writePath)) {
    fwrite(STDERR, "Error: File not found: {$writePath}\n");
    exit(1);
}

$lines = file($writePath, FILE_IGNORE_NEW_LINES);
if ($lines === false) {
    fwrite(STDERR, "Error: Could not read file: {$writePath}\n");
    exit(1);
}

$publicKeyFound = false;
$privateKeyFound = false;
$existingPublicNotEmpty = false;
$existingPrivateNotEmpty = false;

foreach ($lines as &$line) {
    if (str_starts_with($line, 'VAPID_PUBLIC_KEY=')) {
        $existingVal = trim(substr($line, strlen('VAPID_PUBLIC_KEY=')));
        $publicKeyFound = true;
        if ($existingVal !== '') {
            $existingPublicNotEmpty = true;
            if (!$force) {
                $publicKey = $existingVal; // preserve existing
            }
        }
        $line = 'VAPID_PUBLIC_KEY=' . $publicKey;
    } elseif (str_starts_with($line, 'VAPID_PRIVATE_KEY=')) {
        $existingVal = trim(substr($line, strlen('VAPID_PRIVATE_KEY=')));
        $privateKeyFound = true;
        if ($existingVal !== '') {
            $existingPrivateNotEmpty = true;
            if (!$force) {
                $privateKey = $existingVal; // preserve existing
            }
        }
        $line = 'VAPID_PRIVATE_KEY=' . $privateKey;
    }
}
unset($line);

// Append if not found
if (!$publicKeyFound) {
    $lines[] = 'VAPID_PUBLIC_KEY=' . $publicKey;
}
if (!$privateKeyFound) {
    $lines[] = 'VAPID_PRIVATE_KEY=' . $privateKey;
}

$content = implode("\n", $lines) . "\n";
$bytes = file_put_contents($writePath, $content);

if ($bytes === false) {
    fwrite(STDERR, "Error: Could not write to file: {$writePath}\n");
    exit(1);
}

if ($existingPublicNotEmpty || $existingPrivateNotEmpty) {
    if ($force) {
        echo "VAPID keys overwritten in: {$writePath}\n";
    } else {
        echo "VAPID keys already present in: {$writePath} (preserved existing; use --force to overwrite)\n";
    }
} else {
    echo "VAPID keys written to: {$writePath}\n";
}
echo "  VAPID_PUBLIC_KEY=" . $publicKey . "\n";
echo "  VAPID_PRIVATE_KEY=" . $privateKey . "\n";
exit(0);