<?php

declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use PDO;

/**
 * SsoService — One-time token bridge for cross-domain Discord OAuth SSO.
 *
 * When a user on a container site ({slug}.dsc.mywire.org) clicks "Login with
 * Discord", the container redirects to the portal. The portal completes the
 * Discord OAuth, calls createToken() to store a one-time token, then renders
 * an auto-submitting POST form back to the container's /sso/callback.
 *
 * The container calls consumeToken() via the Registry API to validate the token
 * and receive the Discord user identity.
 *
 * Security layers:
 *   - Layer 1: org_slug is bound via the OAuth state map (session), not user input
 *   - Layer 2: token's org_slug is verified at consume time (NOT NULL, immutable)
 *   - Layer 3: consume request must include per-org bot_secret + REGISTRY_API_KEY
 *
 * Tokens are one-time-use (consumed_at set on first consume), expire in 60s,
 * and are hashed with sha256 before storage.
 */
class SsoService
{
    private ?Database $db;

    /** Token validity window in seconds. */
    private const int TOKEN_TTL = 60;

    public function __construct(?Database $db = null)
    {
        $this->db = $db;
    }

    private function db(): Database
    {
        return $this->db ??= Database::getInstance();
    }

    /**
     * Create a one-time SSO token bound to an org.
     *
     * @param array  $discordUser Discord user data {id, username, global_name, avatar, discriminator}
     * @param string $orgSlug     The org slug (bound at creation — Layer 2)
     * @param string $returnTo    Where the container should redirect after login
     * @return string The plaintext token (sent to the container via POST form)
     */
    public function createToken(array $discordUser, string $orgSlug, string $returnTo): string
    {
        $token   = bin2hex(random_bytes(32)); // 64-char plaintext
        $hashed  = hash('sha256', $token);

        // Use PostgreSQL NOW() + interval for expires_at so both values share
        // the same clock/timezone. PHP's time() uses UTC while PostgreSQL may
        // use Europe/Rome — mixing them causes expires_at to be in the past.
        $pdo = $this->db()->getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO sso_tokens
                (token_hash, discord_id, discord_username, discord_global_name,
                 discord_avatar, discriminator, org_slug, return_to, expires_at)
             VALUES
                (:hash, :did, :dname, :dgname, :davatar, :ddisc, :slug, :ret,
                 NOW() + INTERVAL \'' . self::TOKEN_TTL . ' seconds\')'
        );
        $stmt->execute([
            ':hash'   => $hashed,
            ':did'    => (string)($discordUser['id'] ?? ''),
            ':dname'  => (string)($discordUser['username'] ?? ''),
            ':dgname' => (string)($discordUser['global_name'] ?? ''),
            ':davatar'=> (string)($discordUser['avatar'] ?? ''),
            ':ddisc'  => (string)($discordUser['discriminator'] ?? ''),
            ':slug'   => $orgSlug,
            ':ret'    => $returnTo !== '' ? $returnTo : '/',
        ]);

        return $token;
    }

    /**
     * Consume a one-time SSO token, verifying org_slug match (Layer 2).
     *
     * The token is consumed atomically: only the first caller receives the
     * user data; subsequent attempts (even with the same token) fail.
     *
     * @param string $token   The plaintext token from the POST body
     * @param string $orgSlug The org slug from the consume request (must match token's org_slug)
     * @return array|null Discord user data {discord_id, username, global_name, avatar, discriminator, return_to} or null on failure
     */
    public function consumeToken(string $token, string $orgSlug): ?array
    {
        if ($token === '' || $orgSlug === '') {
            return null;
        }

        $hashed = hash('sha256', $token);
        $pdo    = $this->db()->getConnection();

        // Atomic consume: UPDATE ... WHERE consumed_at IS NULL AND expires_at > NOW()
        // and org_slug matches — returns the row only if the UPDATE affected 1 row.
        $stmt = $pdo->prepare(
            'UPDATE sso_tokens
             SET consumed_at = NOW()
             WHERE token_hash = :hash
               AND org_slug = :slug
               AND consumed_at IS NULL
               AND expires_at > NOW()'
        );
        $stmt->execute([':hash' => $hashed, ':slug' => $orgSlug]);

        if ($stmt->rowCount() === 0) {
            // Token not found, already consumed, expired, or org_slug mismatch
            return null;
        }

        // Fetch the consumed token's data
        $stmt = $pdo->prepare(
            'SELECT discord_id, discord_username, discord_global_name,
                    discord_avatar, discriminator, org_slug, return_to
             FROM sso_tokens
             WHERE token_hash = :hash'
        );
        $stmt->execute([':hash' => $hashed]);
        $row = $stmt->fetch();

        if (!$row) {
            return null;
        }

        return [
            'discord_id'    => $row['discord_id'],
            'username'      => $row['discord_username'],
            'global_name'   => $row['discord_global_name'],
            'avatar'        => $row['discord_avatar'],
            'discriminator' => $row['discriminator'],
            'org_slug'      => $row['org_slug'],
            'return_to'     => $row['return_to'],
        ];
    }

    /**
     * Delete expired or consumed tokens older than 10 minutes.
     *
     * @return int Number of rows deleted
     */
    public function cleanExpiredTokens(): int
    {
        $pdo = $this->db()->getConnection();
        $stmt = $pdo->prepare(
            "DELETE FROM sso_tokens
             WHERE expires_at < NOW() - INTERVAL '10 minutes'
                OR (consumed_at IS NOT NULL AND consumed_at < NOW() - INTERVAL '10 minutes')"
        );
        $stmt->execute();
        return $stmt->rowCount();
    }
}