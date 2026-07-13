<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Middleware — Session, CSRF, and API key validation.
 *
 * Called by the router before dispatching requests.
 */
class Middleware
{
    /**
     * Start a secure session and generate CSRF token if missing.
     */
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            $secure = (isset($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

            session_set_cookie_params([
                'secure'   => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }

        // Generate CSRF token if not present
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        // Language switch via ?lang= query param
        if (isset($_GET['lang'])) {
            $lang = $_GET['lang'];
            if (in_array($lang, ['en', 'it'], true)) {
                $_SESSION['lang'] = $lang;
            }
        }
    }

    /**
     * Run global middleware: session + CSRF validation + Remember Me check.
     */
    public static function run(): void
    {
        self::startSession();

        // CSRF validation for all POST requests except /api/registry/*
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

            if (!str_starts_with($uri, '/api/registry/')) {
                self::requireCsrfValid();
            }
        }

        // Remember Me: if not authenticated, try to restore the session from a
        // persistent cookie. Two separate cookies/tokens — one for portal admins
        // (remember_admin), one for Discord OAuth users (remember_discord).
        // Only attempt if neither session namespace is set.
        if (!isset($_SESSION['portal_admin']) && !isset($_SESSION['discord_user'])) {
            $auth = new \App\Service\AuthService();
            if (!$auth->checkRememberMe()) {
                $discord = new \App\Service\DiscordOAuthService();
                $discord->checkRememberMe();
            }
        }
    }

    /**
     * Validate CSRF token from POST field or X-CSRF-Token header.
     * Dies with 403 on failure.
     */
    public static function requireCsrfValid(): void
    {
        $headerToken = '';

        // Check X-CSRF-Token header (case-insensitive)
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                if (strtolower($k) === 'x-csrf-token') {
                    $headerToken = $v;
                    break;
                }
            }
        }
        if ($headerToken === '') {
            $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        }

        $token = $_POST['csrf_token'] ?? $headerToken;

        if (empty($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
            http_response_code(403);
            die('CSRF token validation failed.');
        }
    }

    /**
     * Validate the X-REGISTRY-KEY header and localhost check for bot API.
     * Dies with 401 on failure.
     */
    public static function requireRegistryKey(): void
    {
        $expectedKey = $_ENV['REGISTRY_API_KEY'] ?? '';

        // 1. Check X-REGISTRY-KEY header
        $providedKey = $_SERVER['HTTP_X_REGISTRY_KEY'] ?? '';

        if ($expectedKey === '' || $providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => trans('api.errors.invalid_key')]);
            exit;
        }

        // 2. Localhost / allowed hosts check
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
        $allowedHosts = ['127.0.0.1', '::1'];

        // REGISTRY_ALLOWED_HOST può contenere multipli valori separati da virgola
        // (es. "172.18.0.1" o "172.18.0.0/16" per la rete dsc-net dei container Docker)
        $registryAllowedHosts = $_ENV['REGISTRY_ALLOWED_HOST'] ?? '';
        if ($registryAllowedHosts !== '') {
            foreach (explode(',', $registryAllowedHosts) as $host) {
                $host = trim($host);
                if ($host === '') {
                    continue;
                }
                // Se contiene '/', è un CIDR range (es. 172.18.0.0/16)
                if (str_contains($host, '/')) {
                    if (self::ipInCidr($remoteAddr, $host)) {
                        $allowedHosts[] = $remoteAddr;
                        break;
                    }
                } else {
                    // Se è un nome DNS, risolvi con gethostbyname (come DISCORD_BOT_HOST)
                    if (!filter_var($host, FILTER_VALIDATE_IP)) {
                        $resolved = @gethostbyname($host);
                        if ($resolved && $resolved !== $host) {
                            $host = $resolved;
                        }
                    }
                    $allowedHosts[] = $host;
                }
            }
        }

        if (!in_array($remoteAddr, $allowedHosts, true)) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => trans('api.errors.unauthorized')]);
            exit;
        }
    }

    /**
     * Check if an IP address is within a CIDR range.
     * Supports IPv4 only (sufficient for Docker networks).
     */
    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$subnet, $maskBits] = explode('/', $cidr, 2);
        $maskBits = (int)$maskBits;
        if ($maskBits < 0 || $maskBits > 32) {
            return false;
        }
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);
        if ($ipLong === false || $subnetLong === false) {
            return false;
        }
        $mask = $maskBits === 0 ? 0 : ~((1 << (32 - $maskBits)) - 1);
        return ($ipLong & $mask) === ($subnetLong & $mask);
    }
}