<?php

declare(strict_types=1);

namespace App\Service;

/**
 * DiscordOAuthService — Discord OAuth for org admins.
 *
 * Separate from AuthService (portal admin username/password).
 * Handles the Discord OAuth2 flow: authorization URL, code exchange,
 * user info + guilds fetch, and session management.
 *
 * Session namespace: $_SESSION['discord_user'] (separate from $_SESSION['portal_admin']).
 *
 * Flow:
 *   1. getAuthorizationUrl() → redirect user to Discord consent screen
 *   2. Discord calls back /callback?code=...&state=...
 *   3. handleCallback() validates state, exchanges code for access token
 *   4. fetchUserInfo() + fetchUserGuilds() retrieve Discord data
 *   5. setSession() persists data in $_SESSION['discord_user']
 */
class DiscordOAuthService
{
    private const string DISCORD_API_BASE = 'https://discord.com/api/v10';
    private const string DISCORD_OAUTH_AUTHORIZE = 'https://discord.com/oauth2/authorize';
    private const string DISCORD_OAUTH_TOKEN = 'https://discord.com/api/v10/oauth2/token';

    /** Discord permission bit for MANAGE_GUILD (0x20 = 32). */
    private const int PERMISSION_MANAGE_GUILD = 0x20;

    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;

    /** Last OAuth error captured from Discord (for diagnostics). */
    private ?string $lastError = null;

    private ?\App\Core\Database $db = null;

    public function __construct()
    {
        $this->clientId     = $_ENV['DISCORD_CLIENT_ID'] ?? '';
        $this->clientSecret = $_ENV['DISCORD_CLIENT_SECRET'] ?? '';
        $this->redirectUri  = $_ENV['DISCORD_REDIRECT_URI'] ?? '';
    }

    /**
     * Get the Database instance (lazy-loaded).
     */
    private function db(): \App\Core\Database
    {
        return $this->db ??= \App\Core\Database::getInstance();
    }

    /**
     * Get the last OAuth error captured from Discord (for dev-mode messaging).
     *
     * @return string|null Error description, or null if none captured.
     */
    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Append a debug line to the OAuth debug log file (development aid).
     */
    private function debugLog(string $message): void
    {
        $logDir = __DIR__ . '/../../storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $line = sprintf('[%s] %s%s', date('Y-m-d H:i:s'), $message, PHP_EOL);
        @file_put_contents($logDir . '/oauth_debug.log', $line, FILE_APPEND);
    }

    /**
     * Generate the Discord OAuth2 authorization URL.
     *
     * Creates a random state token, saves it in $_SESSION['oauth_state'],
     * and builds the full URL for the user to be redirected to.
     *
     * @param bool        $sso   If true, SSO mode: scope = 'identify' only
     *                          (container fetches roles via bot, not Discord API).
     *                          The state is managed by the caller via
     *                          $_SESSION['sso_oauth_states'] map.
     * @param string|null $state If provided (SSO mode), use this state token
     *                            instead of generating a new one. The caller
     *                            manages the state→slug binding map.
     * @return string The Discord authorization URL
     */
    public function getAuthorizationUrl(bool $sso = false, ?string $state = null): string
    {
        if ($sso) {
            // SSO mode: caller manages the state map; use provided state or generate
            $state ??= bin2hex(random_bytes(16));
            if ($state !== null && !isset($_SESSION['sso_oauth_states'][$state])) {
                // Fallback single-value storage for backward compat
                $_SESSION['sso_oauth_state'] = $state;
            }

            $params = [
                'client_id'     => $this->clientId,
                'redirect_uri'  => $this->redirectUri,
                'response_type' => 'code',
                'scope'         => 'identify',
                'state'         => $state,
            ];
        } else {
            // Normal mode: generate state, store in single-value session key
            $state = bin2hex(random_bytes(16));
            $_SESSION['oauth_state'] = $state;

            $params = [
                'client_id'     => $this->clientId,
                'redirect_uri'  => $this->redirectUri,
                'response_type' => 'code',
                'scope'         => 'identify guilds',
                'state'         => $state,
            ];
        }

        return self::DISCORD_OAUTH_AUTHORIZE . '?' . http_build_query($params);
    }

    /**
     * Handle the OAuth callback: validate state CSRF, exchange code for token.
     *
     * @param string $code  The authorization code from Discord
     * @param string $state The state token from Discord
     * @param bool   $sso   If true, validate against the SSO state map
     *                      ($_SESSION['sso_oauth_states'][$state]) instead of
     *                      the single-value $_SESSION['oauth_state'].
     * @return string|null The access token on success, null on failure
     */
    public function handleCallback(string $code, string $state, bool $sso = false): ?string
    {
        if ($sso) {
            // SSO mode: check the state→slug map first, fall back to single-value
            $sessionState = $_SESSION['sso_oauth_states'][$state]['state'] ?? '';
            if ($sessionState === '') {
                // Single-value fallback
                $sessionState = $_SESSION['sso_oauth_state'] ?? '';
                unset($_SESSION['sso_oauth_state']);
            }
            // Note: the state map entry is consumed by the caller (discordCallback)
        } else {
            // Normal mode: single-value state
            $sessionState = $_SESSION['oauth_state'] ?? '';
            unset($_SESSION['oauth_state']);
        }

        if ($state === '' || $sessionState === '' || !hash_equals($sessionState, $state)) {
            $this->lastError = 'state_mismatch';
            $this->debugLog('handleCallback: state mismatch — session="'
                . $sessionState . '" callback="' . $state . '"');
            return null;
        }

        if ($code === '') {
            // Discord may return ?error=... alongside a missing code
            $errCode = $_GET['error'] ?? '';
            $errDesc = $_GET['error_description'] ?? '';
            $this->lastError = $errCode !== '' ? $errCode : 'missing_code';
            $this->debugLog('handleCallback: missing authorization code — error="'
                . $errCode . '" desc="' . $errDesc . '"');
            return null;
        }

        return $this->exchangeCode($code);
    }

    /**
     * Exchange the authorization code for an access token.
     *
     * @param string $code Authorization code from Discord
     * @return string|null Access token on success, null on failure
     */
    private function exchangeCode(string $code): ?string
    {
        // Detect the misconfigured-secret placeholder so we can report it clearly.
        if ($this->clientSecret === '' || $this->clientSecret === 'changeme') {
            $this->lastError = 'invalid_client';
            $this->debugLog('exchangeCode: DISCORD_CLIENT_SECRET is missing or is the placeholder "'
                . $this->clientSecret . '" — set the real secret in portal/.env');
            return null;
        }

        $data = [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $this->redirectUri,
        ];

        $response = $this->apiRequest(self::DISCORD_OAUTH_TOKEN, $data, null, 'POST');

        if ($response === null || !isset($response['access_token'])) {
            $errCode = is_array($response) ? (string)($response['error'] ?? '') : '';
            $errDesc = is_array($response) ? (string)($response['error_description'] ?? '') : '';
            $this->lastError = $errCode !== '' ? $errCode : 'token_exchange_failed';
            $this->debugLog('exchangeCode: token exchange failed — error="'
                . $errCode . '" desc="' . $errDesc . '" response="'
                . (is_array($response) ? json_encode($response) : 'null') . '"');
            return null;
        }

        return $response['access_token'];
    }

    /**
     * Fetch the Discord user info for the authenticated user.
     *
     * @param string $accessToken OAuth access token
     * @return array{ id: string, username: string, discriminator: string, avatar: string, global_name: string }
     */
    public function fetchUserInfo(string $accessToken): array
    {
        $data = $this->apiRequest(
            self::DISCORD_API_BASE . '/users/@me',
            [],
            $accessToken,
            'GET'
        );

        if ($data === null) {
            return [
                'id'            => '',
                'username'      => '',
                'discriminator' => '',
                'avatar'        => '',
                'global_name'   => '',
            ];
        }

        return [
            'id'            => (string)($data['id'] ?? ''),
            'username'      => (string)($data['username'] ?? ''),
            'discriminator' => (string)($data['discriminator'] ?? '0'),
            'avatar'        => (string)($data['avatar'] ?? ''),
            'global_name'   => (string)($data['global_name'] ?? $data['username'] ?? ''),
        ];
    }

    /**
     * Fetch the user's Discord guilds.
     *
     * @param string $accessToken OAuth access token
     * @return array List of all guilds the user is a member of
     */
    public function fetchUserGuilds(string $accessToken): array
    {
        $data = $this->apiRequest(
            self::DISCORD_API_BASE . '/users/@me/guilds',
            [],
            $accessToken,
            'GET'
        );

        if (!is_array($data)) {
            return [];
        }

        $guilds = [];
        foreach ($data as $guild) {
            $guilds[] = [
                'id'          => (string)($guild['id'] ?? ''),
                'name'        => (string)($guild['name'] ?? ''),
                'icon'        => (string)($guild['icon'] ?? ''),
                'owner'       => (bool)($guild['owner'] ?? false),
                'permissions' => (int)($guild['permissions'] ?? 0),
            ];
        }

        return $guilds;
    }

    /**
     * Filter guilds to those the user can manage (owner or MANAGE_GUILD permission).
     *
     * @param array $guilds Full list of guilds
     * @return array Guilds where the user is owner or has MANAGE_GUILD
     */
    public function filterManageableGuilds(array $guilds): array
    {
        return array_values(array_filter($guilds, function (array $guild): bool {
            if ($guild['owner'] ?? false) {
                return true;
            }

            return (($guild['permissions'] ?? 0) & self::PERMISSION_MANAGE_GUILD) !== 0;
        }));
    }

    /**
     * Check whether the user has at least one manageable guild.
     *
     * Used by AuthController::discordCallback() to reject users who do not own
     * or administer any Discord server — they cannot log in to the portal.
     *
     * @param array $guilds Full list of guilds from fetchUserGuilds()
     * @return bool True if at least one guild is manageable
     */
    public function hasManageableGuilds(array $guilds): bool
    {
        return count($this->filterManageableGuilds($guilds)) > 0;
    }

    /**
     * Save the Discord user data and manageable guilds in the session.
     *
     * Also creates a remember-me token so the Discord user stays logged in
     * across browser sessions (mirrors the /html project behavior where OAuth
     * login always creates a persistent token).
     *
     * @param array $userInfo User info from fetchUserInfo()
     * @param array $guilds   All user guilds (manageable ones are filtered)
     */
    public function setSession(array $userInfo, array $guilds): void
    {
        $manageable = $this->filterManageableGuilds($guilds);

        // Regenerate session ID to prevent fixation
        session_regenerate_id(true);

        $_SESSION['discord_user'] = [
            'id'            => $userInfo['id'],
            'username'      => $userInfo['username'],
            'discriminator' => $userInfo['discriminator'],
            'avatar'        => $userInfo['avatar'],
            'global_name'   => $userInfo['global_name'],
            'guilds'        => $manageable,
        ];

        // Create persistent login token (cookie + DB row)
        $this->createRememberToken($userInfo, $manageable);
    }

    /**
     * Clear the Discord user session and remember-me token.
     */
    public function clearSession(): void
    {
        $this->clearRememberToken();
        unset($_SESSION['discord_user']);
        unset($_SESSION['oauth_state']);
    }

    /**
     * Check if a Discord user is currently authenticated.
     */
    public function isAuthenticated(): bool
    {
        return isset($_SESSION['discord_user']['id'])
            && $_SESSION['discord_user']['id'] !== '';
    }

    /**
     * Get the current Discord user data from session.
     *
     * @return array|null User data or null if not authenticated
     */
    public function getCurrentUser(): ?array
    {
        return $_SESSION['discord_user'] ?? null;
    }

    /**
     * Get the list of guilds the current user can manage.
     *
     * @return array Manageable guilds from session, empty if not authenticated
     */
    public function getManageableGuilds(): array
    {
        return $_SESSION['discord_user']['guilds'] ?? [];
    }

    /**
     * Get the current Discord user's display name (global_name or username).
     */
    public function getCurrentDisplayName(): string
    {
        $user = $_SESSION['discord_user'] ?? null;
        if ($user === null) {
            return '';
        }

        return $user['global_name'] !== '' ? $user['global_name'] : $user['username'];
    }

    /**
     * Get the Discord avatar URL for the current user, or null.
     */
    public function getCurrentAvatarUrl(): ?string
    {
        $user = $_SESSION['discord_user'] ?? null;
        if ($user === null || $user['avatar'] === '' || $user['id'] === '') {
            return null;
        }

        return 'https://cdn.discordapp.com/avatars/'
            . $user['id'] . '/' . $user['avatar'] . '.png';
    }

    /**
     * Make an HTTP request to the Discord API using cURL.
     *
     * @param string      $url     API endpoint URL
     * @param array       $params  POST fields (for POST) or empty (for GET)
     * @param string|null $token   Bearer access token (null for token endpoint)
     * @param string      $method  HTTP method: 'GET' or 'POST'
     * @return array|null Decoded JSON response or null on failure
     */
    private function apiRequest(
        string $url,
        array $params = [],
        ?string $token = null,
        string $method = 'GET'
    ): ?array {
        if (!function_exists('curl_init')) {
            return $this->apiRequestStream($url, $params, $token, $method);
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $headers = [];

        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }

        if ($headers !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            $this->debugLog('apiRequest: cURL error (' . $method . ' ' . $url . '): ' . $curlErr);
            return null;
        }

        // Discord returns JSON error bodies (e.g. {"error":"invalid_client"})
        // even on 4xx. Decode so the caller can surface the real error.
        $decoded = json_decode((string)$response, true);

        if ($httpCode < 200 || $httpCode >= 300) {
            $errCode = is_array($decoded) ? (string)($decoded['error'] ?? '') : '';
            $errDesc = is_array($decoded) ? (string)($decoded['error_description'] ?? '') : '';
            $this->debugLog('apiRequest: HTTP ' . $httpCode . ' (' . $method . ' ' . $url
                . ') error="' . $errCode . '" desc="' . $errDesc
                . '" body="' . substr((string)$response, 0, 500) . '"');
            return is_array($decoded) ? $decoded : null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Fallback HTTP request using file_get_contents + stream context (when cURL is unavailable).
     */
    private function apiRequestStream(
        string $url,
        array $params,
        ?string $token,
        string $method
    ): ?array {
        $opts = [
            'http' => [
                'method' => $method,
                'timeout' => 15,
                'header'  => [],
            ],
        ];

        if ($token !== null) {
            $opts['http']['header'][] = 'Authorization: Bearer ' . $token;
        }

        if ($method === 'POST') {
            $opts['http']['header'][] = 'Content-Type: application/x-www-form-urlencoded';
            $opts['http']['content'] = http_build_query($params);
        }

        $context  = stream_context_create($opts);
        $response = @file_get_contents($url, false, $context);

        if ($response === false) {
            return null;
        }

        $decoded = json_decode($response, true);

        return is_array($decoded) ? $decoded : null;
    }

    // =========================================================================
    // Remember Me — persistent login for Discord OAuth users
    // =========================================================================

    /**
     * Check if a remember-me cookie is present and valid.
     *
     * If valid, re-creates the discord_user session from the stored JSON
     * snapshot and returns true. Discord users are not persisted in any
     * portal table, so we rely on the snapshot saved at token creation time.
     *
     * @return bool True if the session was restored from a remember token
     */
    public function checkRememberMe(): bool
    {
        if ($this->isAuthenticated()) {
            return true;
        }

        if (empty($_COOKIE['remember_discord'])) {
            return false;
        }

        $parts = explode(':', $_COOKIE['remember_discord']);
        if (count($parts) !== 2) {
            $this->clearRememberToken();
            return false;
        }

        [$selector, $token] = $parts;

        $pdo = $this->db()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT token, expires_at, user_data FROM remember_tokens
             WHERE selector = :selector AND user_type = :type'
        );
        $stmt->execute([':selector' => $selector, ':type' => 'discord']);
        $row = $stmt->fetch();

        if (!$row || !hash_equals($row['token'], hash('sha256', $token))) {
            $this->clearRememberToken();
            return false;
        }

        if (strtotime($row['expires_at']) <= time()) {
            $this->clearRememberToken();
            return false;
        }

        $userData = json_decode($row['user_data'] ?? '{}', true);
        if (!is_array($userData) || empty($userData['id'])) {
            $this->clearRememberToken();
            return false;
        }

        // Regenerate session ID to prevent fixation
        session_regenerate_id(true);

        $_SESSION['discord_user'] = $userData;

        return true;
    }

    /**
     * Create a remember-me token (cookie + DB row) for a Discord OAuth user.
     *
     * The full Discord user data (including manageable guilds) is stored as
     * JSONB in the `user_data` column — Discord users have no portal table
     * row, so the snapshot is needed to rebuild the session.
     *
     * @param array $userInfo   User info from fetchUserInfo()
     * @param array $manageable Manageable guilds (filtered)
     */
    public function createRememberToken(array $userInfo, array $manageable): void
    {
        $selector = bin2hex(random_bytes(6));    // 12 chars
        $token    = bin2hex(random_bytes(32));   // 64 chars plaintext
        $hashed   = hash('sha256', $token);
        $expires  = date('Y-m-d H:i:s', time() + 86400 * 30); // 30 days

        $sessionData = [
            'id'            => $userInfo['id'],
            'username'      => $userInfo['username'],
            'discriminator' => $userInfo['discriminator'],
            'avatar'        => $userInfo['avatar'],
            'global_name'   => $userInfo['global_name'],
            'guilds'        => $manageable,
        ];

        $pdo = $this->db()->getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO remember_tokens (user_type, user_id, selector, token, expires_at, user_data)
             VALUES (:type, :uid, :selector, :token, :expires, :data)'
        );
        $stmt->execute([
            ':type'     => 'discord',
            ':uid'      => $userInfo['id'],
            ':selector' => $selector,
            ':token'    => $hashed,
            ':expires'  => $expires,
            ':data'     => json_encode($sessionData),
        ]);

        $this->setRememberCookie('remember_discord', $selector . ':' . $token);
    }

    /**
     * Clear the remember-me cookie and delete the associated DB token.
     */
    public function clearRememberToken(): void
    {
        if (empty($_COOKIE['remember_discord'])) {
            return;
        }

        $parts = explode(':', $_COOKIE['remember_discord']);
        if (count($parts) === 2) {
            $pdo = $this->db()->getConnection();
            $stmt = $pdo->prepare(
                'DELETE FROM remember_tokens WHERE selector = :selector AND user_type = :type'
            );
            $stmt->execute([':selector' => $parts[0], ':type' => 'discord']);
        }

        $this->clearRememberCookie('remember_discord');
    }

    /**
     * Set a secure remember-me cookie (30 days, httponly, samesite=Lax).
     */
    private function setRememberCookie(string $name, string $value): void
    {
        setcookie($name, $value, [
            'expires'  => time() + 86400 * 30,
            'path'     => '/',
            'secure'   => $this->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Delete a remember-me cookie.
     */
    private function clearRememberCookie(string $name): void
    {
        setcookie($name, '', ['expires' => time() - 3600, 'path' => '/']);
        unset($_COOKIE[$name]);
    }

    /**
     * Determine if the current request is over HTTPS.
     */
    private function isHttps(): bool
    {
        return (isset($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    }
}