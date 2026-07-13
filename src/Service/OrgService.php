<?php

declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use PDO;

/**
 * OrgService — Business logic for organization management.
 *
 * Handles CRUD operations on the `orgs` table, org admin membership,
 * status transitions, bot_secret rotation, and provisioning state updates.
 *
 * Used by both portal admins (full access to all orgs) and Discord org admins
 * (filtered access to orgs they administer).
 */
class OrgService
{
    private ?Database $db;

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
     * Get all organizations (for portal admin).
     *
     * @return array<int, array>
     */
    public function getAllOrgs(): array
    {
        $sql = 'SELECT id, slug, name, discord_guild_id, discord_owner_id,
                       bot_secret, status, provisioning_state, container_name,
                       internal_host, internal_port, vhost_domain, db_name,
                       config, created_at, updated_at
                FROM orgs
                ORDER BY created_at DESC';

        return $this->db()->getConnection()->query($sql)->fetchAll();
    }

    /**
     * Get organizations where the given Discord user is an admin.
     *
     * @param int $discordId Discord user ID
     * @return array<int, array>
     */
    public function getOrgsByAdminDiscordId(int $discordId): array
    {
        $sql = 'SELECT o.id, o.slug, o.name, o.discord_guild_id, o.discord_owner_id,
                       o.bot_secret, o.status, o.provisioning_state, o.container_name,
                       o.internal_host, o.internal_port, o.vhost_domain, o.db_name,
                       o.config, o.created_at, o.updated_at
                FROM orgs o
                INNER JOIN org_admins oa ON oa.org_id = o.id
                WHERE oa.discord_id = :discord_id
                ORDER BY o.created_at DESC';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':discord_id' => $discordId]);

        return $stmt->fetchAll();
    }

    /**
     * Get a single organization by ID.
     *
     * @param int $id Org ID
     * @return array|null Org data or null if not found
     */
    public function getOrgById(int $id): ?array
    {
        $sql = 'SELECT id, slug, name, discord_guild_id, discord_owner_id,
                       bot_secret, status, provisioning_state, container_name,
                       internal_host, internal_port, vhost_domain, db_name,
                       config, created_at, updated_at
                FROM orgs
                WHERE id = :id';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':id' => $id]);

        $row = $stmt->fetch();

        return $row !== false ? $row : null;
    }

    /**
     * Get a single organization by slug.
     *
     * @param string $slug Org slug
     * @return array|null Org data or null if not found
     */
    public function getOrgBySlug(string $slug): ?array
    {
        $sql = 'SELECT id, slug, name, discord_guild_id, discord_owner_id,
                       bot_secret, status, provisioning_state, container_name,
                       internal_host, internal_port, vhost_domain, db_name,
                       config, created_at, updated_at
                FROM orgs
                WHERE slug = :slug';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':slug' => $slug]);

        $row = $stmt->fetch();

        return $row !== false ? $row : null;
    }

    /**
     * Get a single organization by Discord guild ID.
     *
     * @param int $guildId Discord guild ID
     * @return array|null Org data or null if not found
     */
    public function getOrgByGuildId(int $guildId): ?array
    {
        $sql = 'SELECT id, slug, name, discord_guild_id, discord_owner_id,
                       bot_secret, status, provisioning_state, container_name,
                       internal_host, internal_port, vhost_domain, db_name,
                       config, created_at, updated_at
                FROM orgs
                WHERE discord_guild_id = :guild_id';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':guild_id' => $guildId]);

        $row = $stmt->fetch();

        return $row !== false ? $row : null;
    }

    /**
     * Register a new organization.
     *
     * Creates the org row with a generated bot_secret, container_name,
     * vhost_domain, and db_name. Also inserts the owner into org_admins.
     * All in a single transaction.
     *
     * Expected $data keys:
     *   - slug (string, validated)
     *   - name (string)
     *   - discord_guild_id (int|null)
     *   - discord_owner_id (int|null)
     *   - bot_secret (string, optional — generated if not provided)
     *
     * @param array $data Org data
     * @return int The new org ID
     * @throws \InvalidArgumentException If slug is invalid or already exists
     * @throws \RuntimeException On DB failure
     */
    public function registerOrg(array $data): int
    {
        $slug = trim((string)($data['slug'] ?? ''));
        $name = trim((string)($data['name'] ?? ''));
        $guildId = $data['discord_guild_id'] ?? null;
        $ownerId = $data['discord_owner_id'] ?? null;
        $botSecret = $data['bot_secret'] ?? bin2hex(random_bytes(32));

        if ($slug === '' || !$this->validateSlug($slug)) {
            throw new \InvalidArgumentException('Invalid slug.');
        }

        if ($this->slugExists($slug)) {
            throw new \InvalidArgumentException('Slug already exists.');
        }

        if ($name === '') {
            throw new \InvalidArgumentException('Name is required.');
        }

        if ($guildId !== null && $guildId !== '' && $this->guildIdExists((int)$guildId)) {
            throw new \InvalidArgumentException('Guild ID already registered.');
        }

        $baseDomain = $_ENV['BASE_DOMAIN'] ?? '';
        $containerName = 'dsc-' . $slug;
        $vhostDomain = $slug . '.' . $baseDomain;
        $dbName = 'dsc_org_' . $slug;

        $pdo = $this->db()->getConnection();

        try {
            $pdo->beginTransaction();

            $sql = 'INSERT INTO orgs
                        (slug, name, discord_guild_id, discord_owner_id, bot_secret,
                     status, provisioning_state, container_name, vhost_domain, db_name, timezone)
                VALUES
                    (:slug, :name, :guild_id, :owner_id, :bot_secret,
                     :status, :provisioning_state, :container_name, :vhost_domain, :db_name, :timezone)';

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':slug'               => $slug,
            ':name'               => $name,
            ':guild_id'           => ($guildId !== null && $guildId !== '') ? (int)$guildId : null,
            ':owner_id'           => ($ownerId !== null && $ownerId !== '') ? (int)$ownerId : null,
            ':bot_secret'         => $botSecret,
            ':status'             => 'pending',
            ':provisioning_state' => 'queued',
            ':container_name'     => $containerName,
            ':vhost_domain'       => $vhostDomain,
            ':db_name'             => $dbName,
            ':timezone'           => $data['timezone'] ?? 'Europe/Rome',
        ]);

        $orgId = (int)$pdo->lastInsertId('orgs_id_seq');

            // Add the owner as an org admin (if we have their Discord ID)
            if ($ownerId !== null && $ownerId !== '') {
                $ownerName = $data['owner_discord_name'] ?? '';
                $this->addOrgAdminInternal($pdo, $orgId, (int)$ownerId, $ownerName, 'owner');
            }

            $pdo->commit();

            return $orgId;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new \RuntimeException('Failed to register org: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Add an admin to an organization.
     *
     * @param int    $orgId       Org ID
     * @param int    $discordId   Discord user ID
     * @param string $discordName Discord display name
     * @param string $role        'owner' or 'admin' (default 'admin')
     */
    // DEPRECATED ?
    public function addOrgAdmin(int $orgId, int $discordId, string $discordName, string $role = 'admin'): void
    {
        $this->addOrgAdminInternal($this->db()->getConnection(), $orgId, $discordId, $discordName, $role);
    }

    /**
     * Internal: insert an org_admins row (used in and out of transactions).
     */
    private function addOrgAdminInternal(PDO $pdo, int $orgId, int $discordId, string $discordName, string $role = 'admin'): void
    {
        $sql = 'INSERT INTO org_admins (org_id, discord_id, discord_name, role)
                VALUES (:org_id, :discord_id, :discord_name, :role)
                ON CONFLICT (org_id, discord_id) DO UPDATE SET discord_name = EXCLUDED.discord_name';

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':org_id'       => $orgId,
            ':discord_id'   => $discordId,
            ':discord_name' => $discordName,
            ':role'         => $role,
        ]);
    }

    /**
     * Remove an admin from an organization.
     *
     * @param int $orgId     Org ID
     * @param int $discordId Discord user ID
     */
    public function removeOrgAdmin(int $orgId, int $discordId): void
    {
        $sql = 'DELETE FROM org_admins WHERE org_id = :org_id AND discord_id = :discord_id';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':org_id' => $orgId, ':discord_id' => $discordId]);
    }

    /**
     * Get all admins of an organization.
     *
     * @param int $orgId Org ID
     * @return array<int, array>
     */
    public function getOrgAdmins(int $orgId): array
    {
        $sql = 'SELECT id, org_id, discord_id, discord_name, role, created_at
                FROM org_admins
                WHERE org_id = :org_id
                ORDER BY role DESC, created_at ASC';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':org_id' => $orgId]);

        return $stmt->fetchAll();
    }

    /**
     * Suspend an organization (status = 'suspended').
     *
     * @param int $id Org ID
     */
    public function suspendOrg(int $id): void
    {
        $sql = 'UPDATE orgs SET status = :status WHERE id = :id';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':status' => 'suspended', ':id' => $id]);
    }

    /**
     * Activate an organization (status = 'active').
     *
     * @param int $id Org ID
     */
    public function activateOrg(int $id): void
    {
        $sql = 'UPDATE orgs SET status = :status WHERE id = :id';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':status' => 'active', ':id' => $id]);
    }

    /**
     * Regenerate the bot_secret for an organization.
     *
     * @param int $id Org ID
     * @return string The new bot_secret (64-char hex)
     */
    public function regenerateBotSecret(int $id): string
    {
        $newSecret = bin2hex(random_bytes(32));

        $sql = 'UPDATE orgs SET bot_secret = :bot_secret WHERE id = :id';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':bot_secret' => $newSecret, ':id' => $id]);

        return $newSecret;
    }

    /**
     * Update the provisioning state of an organization.
     *
     * @param int    $id    Org ID
     * @param string $state queued/provisioning/active/failed
     */
    public function updateProvisioningState(int $id, string $state): void
    {
        $sql = 'UPDATE orgs SET provisioning_state = :state WHERE id = :id';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':state' => $state, ':id' => $id]);
    }

    /**
     * Update container info (internal_host + internal_port).
     *
     * @param int    $id   Org ID
     * @param string $host Container hostname/IP on dsc-net
     * @param int    $port Apache internal port
     */
    public function updateContainerInfo(int $id, string $host, int $port): void
    {
        $sql = 'UPDATE orgs SET internal_host = :host, internal_port = :port WHERE id = :id';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':host' => $host, ':port' => $port, ':id' => $id]);
    }

    /**
     * Delete an organization (cascades to org_admins via FK).
     *
     * @param int $id Org ID
     */
    public function deleteOrg(int $id): void
    {
        $sql = 'DELETE FROM orgs WHERE id = :id';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':id' => $id]);
    }

    /**
     * Check if a slug is already in use.
     *
     * @param string $slug Org slug
     * @return bool True if slug exists
     */
    public function slugExists(string $slug): bool
    {
        $sql = 'SELECT 1 FROM orgs WHERE slug = :slug';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':slug' => $slug]);

        return $stmt->fetch() !== false;
    }

    /**
     * Check if a Discord guild ID is already registered to an org.
     *
     * @param int $guildId Discord guild ID
     * @return bool True if guild_id exists
     */
    public function guildIdExists(int $guildId): bool
    {
        $sql = 'SELECT 1 FROM orgs WHERE discord_guild_id = :guild_id';
        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([':guild_id' => $guildId]);

        return $stmt->fetch() !== false;
    }

    /**
     * Validate a slug against the allowed pattern.
     *
     * Pattern: lowercase letters, numbers, and hyphens.
     * Must start and end with a letter or number.
     * Length: 3-50 characters.
     *
     * Regex: ^[a-z0-9][a-z0-9-]{1,48}[a-z0-9]$
     *
     * @param string $slug Slug to validate
     * @return bool True if valid
     */
    public function validateSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{1,48}[a-z0-9]$/', $slug) === 1;
    }
}