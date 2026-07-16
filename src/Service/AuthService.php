<?php

declare(strict_types=1);

namespace App\Service;

use App\Core\Database;

/**
 * AuthService — Portal admin authentication (username/password).
 *
 * Handles login, logout, and session management for portal administrators.
 * These are NOT org admins (who use Discord OAuth) — they are site-level
 * admin accounts stored in the `portal_admins` table.
 *
 * Session namespace: $_SESSION['portal_admin'] (isolated from future org admin sessions).
 */
class AuthService
{
    private ?Database $db;

    /** Reason the last attemptLogin() call was blocked (for flash messaging). */
    private ?string $lastBlockReason = null;

    public function __construct(?Database $db = null)
    {
        $this->db = $db;
    }

    /**
     * Get the Database instance (lazy-loaded if not injected).
     */
    private function db(): Database
    {
        return $this->db ??= Database::getInstance();
    }

    /**
     * Get the reason the last login attempt was blocked.
     *
     * @return string|null 'rate_limited', 'invalid', 'inactive', or null
     */
    public function getLastBlockReason(): ?string
    {
        return $this->lastBlockReason;
    }

    /**
     * Attempt to log in a portal admin with username and password.
     *
     * On success, sets $_SESSION['portal_admin'] with id, username, role, display_name.
     * Implements brute-force protection via the login_attempts table: counts
     * recent failed attempts per username AND per IP address and rejects the
     * login (without checking the password) if either exceeds the threshold.
     * When $remember is true, creates a persistent login cookie + DB token.
     *
     * @param string $username Username from login form
     * @param string $password Plaintext password from login form
     * @param bool   $remember Whether to create a remember-me token
     * @return bool True on success, false on invalid credentials or rate limit
     */
    public function attemptLogin(string $username, string $password, bool $remember = false): bool
    {
        $this->lastBlockReason = null;
        $username = trim($username);
        $ip = $this->clientIp();

        if ($username === '' || $password === '') {
            return false;
        }

        // --- Rate limiting (brute-force protection) ---
        if (!$this->checkRateLimit($username, $ip)) {
            $this->lastBlockReason = 'rate_limited';
            // Still log the blocked attempt for audit (as a failure)
            $this->logAttempt($username, $ip, false);
            return false;
        }

        $pdo = $this->db()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT id, username, password_hash, email, display_name, role, is_active
             FROM portal_admins
             WHERE username = :username'
        );
        $stmt->execute([':username' => $username]);
        $admin = $stmt->fetch();

        if (!$admin) {
            $this->logAttempt($username, $ip, false);
            $this->lastBlockReason = 'invalid';
            return false;
        }

        // Check if account is active
        if (!$admin['is_active']) {
            $this->logAttempt($username, $ip, false);
            $this->lastBlockReason = 'inactive';
            return false;
        }

        // Verify password
        if (!$this->verifyPassword($password, $admin['password_hash'])) {
            $this->logAttempt($username, $ip, false);
            $this->lastBlockReason = 'invalid';
            return false;
        }

        // Regenerate session ID to prevent fixation
        session_regenerate_id(true);

        // Set session data
        $_SESSION['portal_admin'] = [
            'id'           => (int)$admin['id'],
            'username'     => $admin['username'],
            'role'         => $admin['role'],
            'display_name' => $admin['display_name'] ?? $admin['username'],
            'email'        => $admin['email'] ?? null,
        ];

        // Update last login timestamp
        $this->updateLastLogin((int)$admin['id']);

        // Log the successful attempt (kept for audit; not cleared)
        $this->logAttempt($username, $ip, true);

        // Create persistent login token if remember me was requested
        if ($remember) {
            $this->createRememberToken((int)$admin['id']);
        }

        return true;
    }

    /**
     * Check the brute-force rate limit for a username + IP combination.
     *
     * Counts failed attempts in the configured time window for BOTH the
     * username and the IP address. If either count exceeds the threshold,
     * the login is blocked.
     *
     * @param string $username Username being attempted
     * @param string $ip       Client IP address
     * @return bool True if the login may proceed, false if rate-limited
     */
    private function checkRateLimit(string $username, string $ip): bool
    {
        $windowMinutes = (int)($_ENV['LOGIN_RATE_LIMIT_WINDOW_MINUTES'] ?? 15);
        if ($windowMinutes <= 0) {
            $windowMinutes = 15;
        }
        $maxFailures = (int)($_ENV['LOGIN_RATE_LIMIT_MAX_FAILURES'] ?? 10);
        if ($maxFailures <= 0) {
            $maxFailures = 10;
        }

        $pdo = $this->db()->getConnection();

        // Count failures for this username in the window
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) AS cnt
             FROM login_attempts
             WHERE username = :username
               AND success = false
               AND attempted_at >= NOW() - (:minutes || \' minutes\')::interval'
        );
        $stmt->execute([':username' => $username, ':minutes' => (string)$windowMinutes]);
        $userFailures = (int)$stmt->fetchColumn();

        if ($userFailures >= $maxFailures) {
            return false;
        }

        // Count failures for this IP in the window
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) AS cnt
             FROM login_attempts
             WHERE ip_address = :ip
               AND success = false
               AND attempted_at >= NOW() - (:minutes || \' minutes\')::interval'
        );
        $stmt->execute([':ip' => $ip, ':minutes' => (string)$windowMinutes]);
        $ipFailures = (int)$stmt->fetchColumn();

        return $ipFailures < $maxFailures;
    }

    /**
     * Record a login attempt in the login_attempts audit table.
     *
     * @param string $username Username submitted
     * @param string $ip       Client IP address
     * @param bool   $success  Whether the attempt succeeded
     */
    private function logAttempt(string $username, string $ip, bool $success): void
    {
        try {
            $pdo = $this->db()->getConnection();
            $stmt = $pdo->prepare(
                'INSERT INTO login_attempts (username, ip_address, success)
                 VALUES (:username, :ip, :success)'
            );
            $stmt->execute([
                ':username' => $username,
                ':ip'       => $ip,
                ':success'  => $success,
            ]);
        } catch (\Throwable $e) {
            // Audit logging must never break the login flow
            error_log('AuthService::logAttempt failed: ' . $e->getMessage());
        }
    }

    /**
     * Get the client IP address (REMOTE_ADDR, fallback for trusted proxies).
     *
     * @return string IP address or '0.0.0.0' if unavailable
     */
    private function clientIp(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if ($ip === '') {
            // Fallback for reverse proxies (use first hop only)
            $fwd = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
            if ($fwd !== '') {
                $first = trim(explode(',', $fwd)[0]);
                if ($first !== '') {
                    $ip = $first;
                }
            }
        }
        return $ip !== '' ? $ip : '0.0.0.0';
    }

    /**
     * Log out the current portal admin — clear remember token, then destroy session.
     */
    public function logout(): void
    {
        $this->clearRememberToken();

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires'  => time() - 42000,
                    'path'     => $params['path'],
                    'domain'   => $params['domain'],
                    'secure'   => $params['secure'],
                    'httponly' => $params['httponly'],
                    'samesite' => $params['samesite'] ?? 'Lax',
                ]
            );
        }

        session_destroy();
    }

    /**
     * Check if a portal admin is currently authenticated.
     */
    public function isAuthenticated(): bool
    {
        return isset($_SESSION['portal_admin']['id']);
    }

    /**
     * Get the current authenticated admin's data from session.
     *
     * @return array|null Admin data array or null if not authenticated
     */
    public function getCurrentAdmin(): ?array
    {
        return $_SESSION['portal_admin'] ?? null;
    }

    /**
     * Get the current authenticated admin's ID.
     */
    public function getCurrentAdminId(): ?int
    {
        return $_SESSION['portal_admin']['id'] ?? null;
    }

    /**
     * Update the current admin's password.
     * Requires the current password to be verified first.
     *
     * @param int    $adminId          Admin ID
     * @param string $currentPassword  Plaintext current password (for verification)
     * @param string $newPassword      Plaintext new password
     * @return bool True on success, false if current password doesn't match
     */
    public function updatePassword(int $adminId, string $currentPassword, string $newPassword): bool
    {
        $pdo = $this->db()->getConnection();

        $stmt = $pdo->prepare('SELECT password_hash FROM portal_admins WHERE id = :id');
        $stmt->execute([':id' => $adminId]);
        $hash = $stmt->fetchColumn();

        if ($hash === false || !$this->verifyPassword($currentPassword, $hash)) {
            return false;
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare('UPDATE portal_admins SET password_hash = :hash WHERE id = :id');
        $stmt->execute([':hash' => $newHash, ':id' => $adminId]);

        return true;
    }

    /**
     * Update the current admin's username.
     * Checks for uniqueness (case-insensitive) before updating.
     * Also updates the session data.
     *
     * @param int    $adminId     Admin ID
     * @param string $newUsername New username
     * @return bool True on success
     * @throws \RuntimeException if username is taken by another admin or invalid
     */
    public function updateUsername(int $adminId, string $newUsername): bool
    {
        $newUsername = trim($newUsername);

        if (mb_strlen($newUsername) < 3 || mb_strlen($newUsername) > 50
            || !preg_match('/^[A-Za-z0-9_]+$/', $newUsername)
        ) {
            throw new \RuntimeException(trans('auth.username_invalid'));
        }

        $pdo = $this->db()->getConnection();

        $stmt = $pdo->prepare(
            'SELECT id FROM portal_admins WHERE LOWER(username) = LOWER(:username) AND id != :id'
        );
        $stmt->execute([':username' => $newUsername, ':id' => $adminId]);
        if ($stmt->fetch() !== false) {
            throw new \RuntimeException(trans('auth.username_taken'));
        }

        $oldUsername = $_SESSION['portal_admin']['username'] ?? '';
        $oldDisplayName = $_SESSION['portal_admin']['display_name'] ?? null;

        $stmt = $pdo->prepare('UPDATE portal_admins SET username = :username WHERE id = :id');
        $stmt->execute([':username' => $newUsername, ':id' => $adminId]);

        $_SESSION['portal_admin']['username'] = $newUsername;
        if ($oldDisplayName === null || $oldDisplayName === $oldUsername) {
            $_SESSION['portal_admin']['display_name'] = $newUsername;
        }

        return true;
    }

    /**
     * Require authentication — redirect to /login if not authenticated.
     * Defense-in-depth: the router already enforces this via requireAuthOrRedirect().
     */
    public function requireAuth(): void
    {
        if (!$this->isAuthenticated()) {
            $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'] ?? '/';
            header('Location: /login');
            exit;
        }
    }

    /**
     * Update the last_login_at timestamp for an admin.
     *
     * @param int $adminId Portal admin ID
     */
    public function updateLastLogin(int $adminId): void
    {
        $pdo = $this->db()->getConnection();
        $stmt = $pdo->prepare(
            'UPDATE portal_admins SET last_login_at = NOW() WHERE id = :id'
        );
        $stmt->execute([':id' => $adminId]);
    }

    /**
     * Verify a plaintext password against a hash.
     *
     * @param string $password Plaintext password
     * @param string $hash     Hash from database (password_hash format)
     * @return bool True if password matches hash
     */
    public function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    // =========================================================================
    // Remember Me — persistent login for portal admins
    // =========================================================================

    /**
     * Check if a remember-me cookie is present and valid.
     *
     * If valid, re-creates the portal_admin session from the portal_admins
     * table (so role/is_active are always current) and returns true.
     * If invalid or expired, clears the cookie.
     *
     * @return bool True if the session was restored from a remember token
     */
    public function checkRememberMe(): bool
    {
        if ($this->isAuthenticated()) {
            return true;
        }

        if (empty($_COOKIE['remember_admin'])) {
            return false;
        }

        $parts = explode(':', $_COOKIE['remember_admin']);
        if (count($parts) !== 2) {
            $this->clearRememberToken();
            return false;
        }

        [$selector, $token] = $parts;

        $pdo = $this->db()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT user_id, token, expires_at FROM remember_tokens
             WHERE selector = :selector AND user_type = :type'
        );
        $stmt->execute([':selector' => $selector, ':type' => 'admin']);
        $row = $stmt->fetch();

        if (!$row || !hash_equals($row['token'], hash('sha256', $token))) {
            $this->clearRememberToken();
            return false;
        }

        if (strtotime($row['expires_at']) <= time()) {
            $this->clearRememberToken();
            return false;
        }

        // Re-fetch admin data from DB to ensure role/is_active are current
        $adminId = (int)$row['user_id'];
        $stmt = $pdo->prepare(
            'SELECT id, username, email, display_name, role, is_active
             FROM portal_admins WHERE id = :id'
        );
        $stmt->execute([':id' => $adminId]);
        $admin = $stmt->fetch();

        if (!$admin || !$admin['is_active']) {
            // Admin was deleted or disabled since the token was created
            $this->clearRememberToken();
            return false;
        }

        // Regenerate session ID to prevent fixation
        session_regenerate_id(true);

        $_SESSION['portal_admin'] = [
            'id'           => (int)$admin['id'],
            'username'     => $admin['username'],
            'role'         => $admin['role'],
            'display_name' => $admin['display_name'] ?? $admin['username'],
            'email'        => $admin['email'] ?? null,
        ];

        return true;
    }

    /**
     * Create a remember-me token (cookie + DB row) for a portal admin.
     *
     * Uses the selector/token pattern: selector is stored in plaintext (for
     * DB lookup), token is stored as a sha256 hash (so a DB leak doesn't
     * expose valid tokens). The plaintext selector:token is sent in the cookie.
     *
     * @param int $adminId Portal admin ID
     */
    public function createRememberToken(int $adminId): void
    {
        $selector = bin2hex(random_bytes(6));    // 12 chars
        $token    = bin2hex(random_bytes(32));   // 64 chars plaintext
        $hashed   = hash('sha256', $token);
        $expires  = date('Y-m-d H:i:s', time() + 86400 * 30); // 30 days

        $pdo = $this->db()->getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO remember_tokens (user_type, user_id, selector, token, expires_at)
             VALUES (:type, :uid, :selector, :token, :expires)'
        );
        $stmt->execute([
            ':type'     => 'admin',
            ':uid'      => (string)$adminId,
            ':selector' => $selector,
            ':token'    => $hashed,
            ':expires'  => $expires,
        ]);

        $this->setRememberCookie('remember_admin', $selector . ':' . $token);
    }

    /**
     * Clear the remember-me cookie and delete the associated DB token.
     */
    public function clearRememberToken(): void
    {
        if (empty($_COOKIE['remember_admin'])) {
            return;
        }

        $parts = explode(':', $_COOKIE['remember_admin']);
        if (count($parts) === 2) {
            $pdo = $this->db()->getConnection();
            $stmt = $pdo->prepare(
                'DELETE FROM remember_tokens WHERE selector = :selector AND user_type = :type'
            );
            $stmt->execute([':selector' => $parts[0], ':type' => 'admin']);
        }

        $this->clearRememberCookie('remember_admin');
    }

    /**
     * Set a secure remember-me cookie (30 days, httponly, samesite=Lax).
     */
    private function setRememberCookie(string $name, string $value): void
    {
        $secure = $this->isHttps();
        setcookie($name, $value, [
            'expires'  => time() + 86400 * 30,
            'path'     => '/',
            'secure'   => $secure,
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