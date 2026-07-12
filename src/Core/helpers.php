<?php

declare(strict_types=1);

/**
 * Global helper functions for the Portal application.
 */

use App\Core\Translator;

if (!function_exists('trans')) {
    /**
     * Translate a key via the Translator.
     *
     * @param string $key    Dot-notation key
     * @param array  $params Replacement params
     */
    function trans(string $key, array $params = []): string
    {
        return Translator::trans($key, $params);
    }
}

if (!function_exists('csrf_token')) {
    /**
     * Get the current CSRF token from session.
     */
    function csrf_token(): string
    {
        return $_SESSION['csrf_token'] ?? '';
    }
}

if (!function_exists('csrf_field')) {
    /**
     * Generate a hidden input field with the CSRF token.
     */
    function csrf_field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
    }
}

if (!function_exists('env')) {
    /**
     * Get an environment variable with a default.
     */
    function env(string $key, mixed $default = null): mixed
    {
        return $_ENV[$key] ?? $default;
    }
}

if (!function_exists('load_env')) {
    /**
     * Load .env file into $_ENV and $_SERVER.
     * Simple parser — no external dependency (vlucas/phpdotenv not used).
     */
    function load_env(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);

            // Skip comments and empty lines
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            // Skip lines without = (invalid)
            if (!str_contains($line, '=')) {
                continue;
            }

            // Split on first = only (values may contain =)
            $parts = explode('=', $line, 2);
            $key = trim($parts[0]);
            $value = trim($parts[1]);

            // Remove surrounding quotes if present
            if ((str_starts_with($value, '"') && str_ends_with($value, '"'))
                || (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $value = substr($value, 1, -1);
            }

            // Don't override existing env vars
            if (!isset($_ENV[$key])) {
                $_ENV[$key] = $value;
            }
            if (!isset($_SERVER[$key])) {
                $_SERVER[$key] = $value;
            }
        }
    }
}