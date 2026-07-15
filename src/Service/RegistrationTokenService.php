<?php

declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use PDO;

/**
 * RegistrationTokenService — Admin-generated registration tokens.
 *
 * Portal admins generate tokens bound to a specific Discord guild_id with an
 * expiry. Discord users must present a valid token to register their org.
 * The token is physically DELETED on consumption (no status column — active
 * vs expired is derived from expires_at vs NOW()).
 *
 * Lifecycle:
 *  1. Admin generates token (generateToken) → row created with expires_at.
 *  2. User registers (validateToken → consumeToken) → row physically DELETED.
 *  3. Admin deletes token (deleteToken) → row physically DELETED.
 *  4. Cron cleans expired tokens (purgeExpired) → rows physically DELETED.
 */
class RegistrationTokenService
{
    private ?Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db;
    }

    private function db(): Database
    {
        return $this->db ??= Database::getInstance();
    }

    /**
     * Generate a new registration token.
     *
     * @param int      $guildId      Discord guild ID the token is bound to
     * @param int      $durationHours Validity duration in hours
     * @param int      $adminId      Portal admin ID (from session)
     * @param string|null $notes     Optional admin note
     * @return array{token: string, expires_at: string, id: int}
     */
    public function generateToken(int $guildId, int $durationHours, int $adminId, ?string $notes = null): array
    {
        if ($guildId <= 0) {
            throw new \InvalidArgumentException('Invalid guild ID.');
        }
        if ($durationHours <= 0) {
            throw new \InvalidArgumentException('Duration must be greater than 0.');
        }

        $token     = bin2hex(random_bytes(32)); // 64-char hex
        $notesClean = trim((string)$notes);
        if ($notesClean === '') {
            $notesClean = null;
        }

        // Compute expires_at in SQL (NOW() + interval) to avoid PHP↔PG timezone mismatch.
        // Use a separate text parameter for the interval concatenation to avoid
        // PDO ambiguous parameter type errors (same param used as both int and text).
        $sql = 'INSERT INTO registration_tokens (token, guild_id, duration_hours, expires_at, created_by_admin_id, notes)
                VALUES (:token, :guild_id, :duration_hours,
                        NOW() + (:duration_text || \' hours\')::interval,
                        :admin_id, :notes)';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([
            ':token'         => $token,
            ':guild_id'      => $guildId,
            ':duration_hours'=> $durationHours,
            ':duration_text' => (string)$durationHours,
            ':admin_id'      => $adminId,
            ':notes'         => $notesClean,
        ]);

        $id = (int)$this->db()->lastInsertId('registration_tokens_id_seq');

        // Fetch the generated expires_at for the return value
        $row = $this->db()->getConnection()->query(
            "SELECT expires_at FROM registration_tokens WHERE id = {$id}"
        )->fetch();

        return [
            'token'      => $token,
            'expires_at' => $row ? $row['expires_at'] : '',
            'id'         => $id,
        ];
    }

    /**
     * Get all token rows (active + expired — consumed/deleted are gone).
     * Each row includes a derived `is_expired` boolean for the UI.
     *
     * @return array<int, array>
     */
    public function getAllTokens(): array
    {
        $sql = 'SELECT t.id, t.token, t.guild_id, t.duration_hours, t.expires_at,
                       t.created_by_admin_id, t.created_at, t.notes,
                       a.username AS created_by_username,
                       (t.expires_at < NOW()) AS is_expired,
                       EXTRACT(EPOCH FROM (t.expires_at - NOW())) AS time_left_seconds
                FROM registration_tokens t
                LEFT JOIN portal_admins a ON a.id = t.created_by_admin_id
                ORDER BY t.created_at DESC';

        return $this->db()->getConnection()->query($sql)->fetchAll();
    }

    /**
     * Get active token rows (expires_at > NOW()).
     *
     * @return array<int, array>
     */
    public function getActiveTokens(): array
    {
        $sql = 'SELECT t.id, t.token, t.guild_id, t.duration_hours, t.expires_at,
                       t.created_by_admin_id, t.created_at, t.notes,
                       a.username AS created_by_username,
                       EXTRACT(EPOCH FROM (t.expires_at - NOW())) AS time_left_seconds
                FROM registration_tokens t
                LEFT JOIN portal_admins a ON a.id = t.created_by_admin_id
                WHERE t.expires_at > NOW()
                ORDER BY t.created_at DESC';

        return $this->db()->getConnection()->query($sql)->fetchAll();
    }

    /**
     * Get expired token rows (expires_at < NOW() — still in DB until cron deletes them).
     *
     * @return array<int, array>
     */
    public function getExpiredTokens(): array
    {
        $sql = 'SELECT t.id, t.token, t.guild_id, t.duration_hours, t.expires_at,
                       t.created_by_admin_id, t.created_at, t.notes,
                       a.username AS created_by_username
                FROM registration_tokens t
                LEFT JOIN portal_admins a ON a.id = t.created_by_admin_id
                WHERE t.expires_at < NOW()
                ORDER BY t.expires_at DESC';

        return $this->db()->getConnection()->query($sql)->fetchAll();
    }

    /**
     * Validate a token (check it exists, is not expired, and matches the guild).
     * Does NOT consume the token.
     *
     * @param string $token  Plaintext token from the registration form
     * @param int    $guildId Discord guild ID from the selected guild
     * @return array|null Token row if valid, null otherwise
     */
    public function validateToken(string $token, int $guildId): ?array
    {
        $token = trim($token);
        if ($token === '' || $guildId <= 0) {
            return null;
        }

        $sql = 'SELECT id, token, guild_id, expires_at, created_at
                FROM registration_tokens
                WHERE token = :token AND guild_id = :guild_id AND expires_at > NOW()';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([
            ':token'   => $token,
            ':guild_id'=> $guildId,
        ]);

        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Consume a token (atomic physical DELETE).
     * Called after the org has been successfully registered.
     *
     * @param string $token  Plaintext token
     * @param int    $guildId Discord guild ID
     * @return bool True if a row was deleted (token consumed), false otherwise
     */
    public function consumeToken(string $token, int $guildId): bool
    {
        $token = trim($token);
        if ($token === '' || $guildId <= 0) {
            return false;
        }

        $sql = 'DELETE FROM registration_tokens
                WHERE token = :token AND guild_id = :guild_id AND expires_at > NOW()';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([
            ':token'   => $token,
            ':guild_id'=> $guildId,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Delete a token by ID (admin delete — physical DELETE).
     *
     * @param int $tokenId Token ID
     * @return bool True if a row was deleted, false otherwise
     */
    public function deleteToken(int $tokenId): bool
    {
        $sql = 'DELETE FROM registration_tokens WHERE id = :id';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':id' => $tokenId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Physically delete all expired tokens (expires_at < NOW()).
     * Called only by the daily cron — never on page load.
     *
     * @return int Number of deleted rows
     */
    public function purgeExpired(): int
    {
        $sql = 'DELETE FROM registration_tokens WHERE expires_at < NOW()';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute();

        return $stmt->rowCount();
    }
}