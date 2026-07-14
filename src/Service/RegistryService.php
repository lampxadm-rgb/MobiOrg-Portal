<?php

declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use PDO;

/**
 * RegistryService — Bot registry API business logic.
 *
 * Provides the data backing for the Registry API endpoints consumed by the
 * single multi-guild bot:
 *  - Full routing table ({guild_id → {slug, site_url, bot_secret, config}})
 *  - Single-org lookup by guild_id
 *  - Per-guild config update (deep merge into the JSONB `config` column)
 *
 * Only active + fully-provisioned orgs are exposed to the bot — the bot must
 * never route events to an org whose instance is not ready.
 */
class RegistryService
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
     * Build the full routing dict for the bot.
     *
     * Reads the `routing_cache` view (already filters status=active,
     * provisioning_state=active, discord_guild_id IS NOT NULL) and returns:
     *
     *   {guild_id => {slug, site_url, bot_secret, config}}
     *
     * @return array<string, array>
     */
    public function getRoutingTable(): array
    {
        $sql = 'SELECT discord_guild_id, slug, vhost_domain, internal_host,
                       internal_port, bot_secret, config
                FROM routing_cache
                ORDER BY discord_guild_id';

        $rows = $this->db()->getConnection()->query($sql)->fetchAll();

        $table = [];
        foreach ($rows as $row) {
            $guildId = (string)$row['discord_guild_id'];
            $table[$guildId] = [
                'slug'          => $row['slug'],
                'site_url'      => $this->buildSiteUrl(
                    $row['vhost_domain'],
                    $row['internal_host'],
                    (int)$row['internal_port']
                ),
                'bot_secret'    => $row['bot_secret'],
                'internal_host' => $row['internal_host'],
                'config'        => $this->decodeConfig($row['config']),
            ];
        }

        return $table;
    }

    /**
     * Get a single org by its Discord guild ID.
     *
     * Returns an associative array with guild_id, slug, site_url, bot_secret,
     * config (decoded), status, and provisioning_state — or null if the org
     * does not exist or is not active/fully-provisioned.
     *
     * @return array<string, mixed>|null
     */
    public function getOrgByGuildId(int $guildId): ?array
    {
        $sql = 'SELECT discord_guild_id, slug, vhost_domain, internal_host,
                       internal_port, bot_secret, config, status,
                       provisioning_state
                FROM orgs
                WHERE discord_guild_id = :guild_id
                  AND status = :status
                  AND provisioning_state = :provisioning
                LIMIT 1';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([
            ':guild_id'      => $guildId,
            ':status'        => 'active',
            ':provisioning'  => 'active',
        ]);

        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'guild_id'           => (string)$row['discord_guild_id'],
            'slug'               => $row['slug'],
            'site_url'           => $this->buildSiteUrl(
                $row['vhost_domain'],
                $row['internal_host'],
                (int)$row['internal_port']
            ),
            'bot_secret'         => $row['bot_secret'],
            'internal_host'      => $row['internal_host'],
            'config'             => $this->decodeConfig($row['config']),
            'status'             => $row['status'],
            'provisioning_state' => $row['provisioning_state'],
        ];
    }

    /**
     * Update the per-guild config of an org via deep merge.
     *
     * Reads the existing config, deep-merges the new values (keys not present
     * in the new config are preserved), and persists the merged JSONB.
     *
     * @param int   $guildId   Discord guild ID (matches discord_guild_id column)
     * @param array $newConfig  New config values to merge in (associative)
     *
     * @return array<string,mixed>|null The merged config (decoded), or null if
     *                                  the org was not found / not active.
     */
    public function updateOrgConfig(int $guildId, array $newConfig): ?array
    {
        // Fetch existing config + verify the org is active and provisioned.
        $sql = 'SELECT config FROM orgs
                WHERE discord_guild_id = :guild_id
                  AND status = :status
                  AND provisioning_state = :provisioning
                LIMIT 1';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([
            ':guild_id'     => $guildId,
            ':status'       => 'active',
            ':provisioning' => 'active',
        ]);

        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        $existingConfig = $this->decodeConfig($row['config']);
        $mergedConfig   = $this->arrayMergeRecursive($existingConfig, $newConfig);

        $encoded = json_encode(
            $mergedConfig,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        $update = 'UPDATE orgs
                   SET config = :config
                   WHERE discord_guild_id = :guild_id';
        $updateStmt = $this->db()->getConnection()->prepare($update);
        $updateStmt->execute([
            ':config'   => $encoded,
            ':guild_id' => $guildId,
        ]);

        return $mergedConfig;
    }

    /**
     * Check whether an active + fully-provisioned org exists for the guild.
     */
    public function orgExistsAndActive(int $guildId): bool
    {
        $sql = 'SELECT 1 FROM orgs
                WHERE discord_guild_id = :guild_id
                  AND status = :status
                  AND provisioning_state = :provisioning
                LIMIT 1';

        $stmt = $this->db()->getConnection()->prepare($sql);
        $stmt->execute([
            ':guild_id'     => $guildId,
            ':status'       => 'active',
            ':provisioning' => 'active',
        ]);

        return $stmt->fetch() !== false;
    }

    /**
     * Build the public site URL for an org instance.
     *
     * In production: https://{vhost_domain}.
     * Fallback (vhost_domain empty): https://{slug}.{BASE_DOMAIN}.
     * In development (APP_ENV=development with an internal_host): the
     * internal http://{internal_host}:{internal_port} URL is used so the bot
     * can reach the container directly.
     *
     * @param string|null $vhostDomain
     * @param string|null $internalHost
     * @param int         $internalPort
     */
    private function buildSiteUrl(?string $vhostDomain, ?string $internalHost, int $internalPort): string
    {
        $isDev = (($_ENV['APP_ENV'] ?? 'production') === 'development')
            && !empty($internalHost);

        if ($isDev) {
            return 'http://' . $internalHost . ':' . $internalPort;
        }

        $domain = $vhostDomain ?: (($_ENV['BASE_DOMAIN'] ?? ''));
        if ($domain === '') {
            return '';
        }

        return 'https://' . $domain;
    }

    /**
     * Decode a JSONB config value to an associative array.
     *
     * @param mixed $config Raw value from the DB (string JSON or already decoded).
     * @return array<string,mixed>
     */
    private function decodeConfig(mixed $config): array
    {
        if (is_array($config)) {
            return $config;
        }

        if (is_string($config) && $config !== '') {
            $decoded = json_decode($config, true);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /**
     * Deep-merge two associative arrays.
     *
     * For string keys present in both arrays, the value from `$new` wins.
     * When both values are arrays, they are merged recursively (so nested
     * keys are preserved). Integer keys are appended like array_merge, but
     * the configs here are purely associative.
     *
     * @param array<string,mixed> $base Existing config.
     * @param array<string,mixed> $new  New values to overlay.
     * @return array<string,mixed>
     */
    private function arrayMergeRecursive(array $base, array $new): array
    {
        $result = $base;

        foreach ($new as $key => $value) {
            if (is_array($value) && isset($result[$key]) && is_array($result[$key])) {
                $result[$key] = $this->arrayMergeRecursive($result[$key], $value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}