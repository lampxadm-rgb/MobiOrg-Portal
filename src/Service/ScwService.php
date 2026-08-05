<?php

declare(strict_types=1);

namespace App\Service;

use App\Core\ScwDatabase;
use App\Service\OrgService;
use Exception;
use PDO;

/**
 * ScwService — Central Star Citizen data management for the portal.
 *
 * Fetches data from the star-citizen.wiki API (api.star-citizen.wiki) and
 * stores it in the dedicated scw_db database. Propagates data to all active
 * container DBs via `docker exec psql` (postgres peer auth inside the container).
 *
 * Table names are IDENTICAL between portal scw_db and container DBs —
 * all tables use the scw_ prefix. No table-name mapping is needed.
 *
 * Replaces the former UexService (UEX Corp API).
 */
class ScwService
{
    /** API base URL (no trailing slash) */
    private const API_BASE = 'https://api.star-citizen.wiki/api';

    /** Page size for paginated wiki endpoints */
    private const PAGE_SIZE = 100;

    private PDO $scwDb;
    private ?OrgService $orgService = null;

    /**
     * Endpoint definitions: key => [table, path, paginate].
     *
     * `paginate` = true means the endpoint returns paginated JSON with
     * `meta.last_page` — we loop all pages. `paginate` = false means
     * a single-page response with all items in `data`.
     */
    private array $endpoints = [
        'vehicles' => [
            'table' => 'scw_vehicles',
            'path'  => '/vehicles',
            'paginate' => true,
        ],
        'items' => [
            'table' => 'scw_items',
            'path'  => '/items',
            'paginate' => true,
        ],
        'commodities' => [
            'table' => 'scw_commodities',
            'path'  => '/commodities',
            'paginate' => true,
        ],
        'locations' => [
            'table' => 'scw_locations',
            'path'  => '/locations',
            'paginate' => true,
        ],
    ];

    public function __construct()
    {
        $this->scwDb = ScwDatabase::getInstance()->getConnection();
    }

    // =========================================================================
    // Read methods (for admin UI)
    // =========================================================================

    public function getSystemStats(): array
    {
        return [
            'vehicles'    => $this->scwDb->query("SELECT COUNT(*) FROM scw_vehicles")->fetchColumn(),
            'items'       => $this->scwDb->query("SELECT COUNT(*) FROM scw_items")->fetchColumn(),
            'commodities' => $this->scwDb->query("SELECT COUNT(*) FROM scw_commodities")->fetchColumn(),
            'locations'   => $this->scwDb->query("SELECT COUNT(*) FROM scw_locations")->fetchColumn(),
            'manufacturers' => $this->scwDb->query("SELECT COUNT(*) FROM scw_manufacturers")->fetchColumn(),
            'loaners'     => $this->scwDb->query("SELECT COUNT(*) FROM scw_vehicles WHERE jsonb_array_length(COALESCE(raw_json->'loaner', '[]'::jsonb)) > 0")->fetchColumn(),
        ];
    }

    /**
     * Get item categories (by type) for admin UI.
     */
    public function getItemTypes(): array
    {
        return $this->scwDb->query(
            "SELECT type, COUNT(*) AS cnt FROM scw_items GROUP BY type ORDER BY cnt DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    // =========================================================================
    // Sync: fetch from star-citizen.wiki API → upsert into portal scw_db
    // =========================================================================

    /**
     * Sync a single endpoint from the wiki API into portal scw_db.
     *
     * @param string $endpointKey Key in $endpoints array
     * @return array{imported: int, message: string}
     * @throws Exception
     */
    public function syncEndpoint(string $endpointKey): array
    {
        if (!isset($this->endpoints[$endpointKey])) {
            throw new Exception(trans('admin_scw.invalid_endpoint'));
        }

        $config = $this->endpoints[$endpointKey];
        $imported = 0;

        if (!empty($config['paginate'])) {
            $page = 1;
            do {
                $url = self::API_BASE . $config['path'] . '?page[number]=' . $page . '&page[size]=' . self::PAGE_SIZE;
                $fetched = $this->fetchAndUpsert($url, $config['table'], $endpointKey);
                $imported += $fetched['imported'];

                // Check if more pages exist
                $lastPage = $fetched['meta_last_page'] ?? 1;
                $page++;
            } while ($page <= $lastPage);
        } else {
            $url = self::API_BASE . $config['path'];
            $imported = $this->fetchAndUpsert($url, $config['table'], $endpointKey)['imported'];
        }

        return ['imported' => $imported, 'message' => sprintf(trans('admin_scw.import_success'), $imported)];
    }

    /**
     * Sync ALL endpoints from the wiki API into portal scw_db.
     *
     * When $force is false (default — used by the daily cron), the method
     * probes the wiki API for the current Star Citizen live version (the
     * `version` field on a single vehicle record) and compares it against
     * the last-synced version stored in scw_meta. If unchanged, the full
     * fetch+upsert cycle is skipped entirely — no data changed since the
     * last sync, so there is nothing to import or propagate.
     *
     * When $force is true (admin "Sync All" button), the version gate is
     * bypassed and a full sync always runs.
     *
     * After a successful full sync, the current API version is persisted
     * to scw_meta so the next cron run can detect whether the version has
     * changed since.
     *
     * @param bool $force Bypass the version gate and always sync
     * @return array{
     *     results: array<string, array{imported: int, success: bool, message: string}>,
     *     total_imported: int,
     *     skipped?: bool,
     *     reason?: string,
     *     current_version?: ?string,
     *     stored_version?: string
     * }
     */
    public function syncAll(bool $force = false): array
    {
        @set_time_limit(900);

        // --- Version gate (cron only) -----------------------------------
        if (!$force) {
            $storedVersion = $this->getStoredVersion();
            $apiVersion = $this->fetchApiVersion();

            // Fail-safe: if the probe failed (API down, network error), proceed
            // with the full sync rather than skipping — better to sync than to
            // miss an update due to a transient probe failure.
            if ($apiVersion !== null) {
                if ($storedVersion !== '' && $apiVersion === $storedVersion) {
                    return [
                        'results' => [],
                        'total_imported' => 0,
                        'skipped' => true,
                        'reason' => 'version_unchanged',
                        'current_version' => $apiVersion,
                        'stored_version' => $storedVersion,
                    ];
                }
            }
        }
        // --- End version gate ------------------------------------------

        $results = [];
        $totalImported = 0;

        foreach (array_keys($this->endpoints) as $endpointKey) {
            try {
                $result = $this->syncEndpoint($endpointKey);
                $results[$endpointKey] = [
                    'imported' => $result['imported'],
                    'success' => true,
                    'message' => $result['message'],
                ];
                $totalImported += $result['imported'];
            } catch (Exception $e) {
                $results[$endpointKey] = [
                    'imported' => 0,
                    'success' => false,
                    'message' => $e->getMessage(),
                ];
            }
        }

        // Persist the current API version after a successful full sync.
        $apiVersion = $this->fetchApiVersion();
        if ($apiVersion !== null) {
            $this->setStoredVersion($apiVersion);
        }

        return ['results' => $results, 'total_imported' => $totalImported];
    }

    // =========================================================================
    // Version-gated sync: probe + store the SC live version
    // =========================================================================

    /**
     * Probe the wiki API for the current Star Citizen live version.
     *
     * Fetches a single vehicle record (page 1, size 1) and reads the
     * `version` field, which all records share (e.g. "4.9.0-LIVE.12232306").
     * This version only changes when CIG pushes a new LIVE patch, which is
     * when the wiki data actually changes — so it is a reliable gate for
     * skipping unchanged syncs.
     *
     * @return string|null The version string, or null if the probe failed
     *                     (never throws — caller decides whether to skip)
     */
    public function fetchApiVersion(): ?string
    {
        try {
            $url = self::API_BASE . '/vehicles?page[number]=1&page[size]=1';
            $response = $this->httpGet($url);
            $data = json_decode($response, true);

            if (!$data || !isset($data['data']) || !is_array($data['data']) || empty($data['data'])) {
                return null;
            }

            $version = $data['data'][0]['version'] ?? null;
            return is_string($version) && $version !== '' ? $version : null;
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Read the last-synced SC live version from scw_meta.
     *
     * @return string The version string, or '' if no row exists (never synced)
     */
    public function getStoredVersion(): string
    {
        $stmt = $this->scwDb->prepare("SELECT value FROM scw_meta WHERE key = 'last_sync_version'");
        $stmt->execute();
        $value = $stmt->fetchColumn();
        return is_string($value) ? $value : '';
    }

    /**
     * Persist the SC live version to scw_meta after a successful sync.
     */
    public function setStoredVersion(string $version): void
    {
        $stmt = $this->scwDb->prepare(
            "INSERT INTO scw_meta (key, value) VALUES ('last_sync_version', :version)
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = NOW()"
        );
        $stmt->execute([':version' => $version]);
    }

    /**
     * Check whether the SC live version has changed since the last sync.
     *
     * @return bool|null true if changed (or never synced), false if unchanged,
     *                   null if the probe failed (indeterminate — do NOT skip)
     */
    public function hasVersionChanged(): ?bool
    {
        $storedVersion = $this->getStoredVersion();
        $apiVersion = $this->fetchApiVersion();

        if ($apiVersion === null) {
            return null;
        }

        if ($storedVersion === '' || $apiVersion !== $storedVersion) {
            return true;
        }

        return false;
    }

    /**
     * Get sync metadata for the admin UI: stored version, last sync
     * timestamp, and the current API version (probed live).
     *
     * @return array{stored_version: string, updated_at: ?string, api_version: ?string}
     */
    public function getLastSyncInfo(): array
    {
        $stmt = $this->scwDb->prepare(
            "SELECT value, updated_at FROM scw_meta WHERE key = 'last_sync_version'"
        );
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'stored_version' => is_array($row) ? (string)($row['value'] ?? '') : '',
            'updated_at' => is_array($row) && !empty($row['updated_at']) ? (string)$row['updated_at'] : null,
            'api_version' => $this->fetchApiVersion(),
        ];
    }

    /**
     * Fetch a URL from the wiki API and upsert all items into the target table.
     *
     * @return array{imported: int, meta_last_page: int}
     */
    private function fetchAndUpsert(string $url, string $table, string $endpointKey): array
    {
        $response = $this->httpGet($url);
        $data = json_decode($response, true);

        if (!$data || !isset($data['data']) || !is_array($data['data'])) {
            throw new Exception(trans('admin_scw.invalid_json') . " URL: $url");
        }

        $items = $data['data'];
        $lastPage = $data['meta']['last_page'] ?? 1;

        if (count($items) === 0) {
            return ['imported' => 0, 'meta_last_page' => $lastPage];
        }

        $imported = 0;
        foreach ($items as $item) {
            $row = $this->mapApiItem($item, $endpointKey);
            if ($row !== null && $this->upsertRow($table, $row)) {
                $imported++;
            }
        }

        return ['imported' => $imported, 'meta_last_page' => $lastPage];
    }

    /**
     * Map a raw API item to a row array matching the target table schema.
     *
     * @param array $item Raw JSON item from the wiki API
     * @param string $endpointKey Endpoint key (vehicles, items, commodities, locations)
     * @return array|null Row data keyed by column name, or null if item is invalid
     */
    private function mapApiItem(array $item, string $endpointKey): ?array
    {
        $uuid = $item['uuid'] ?? null;
        if (!$uuid) {
            return null;
        }

        // Common: store raw JSON + photo URL
        $row = [
            'uuid' => $uuid,
            'raw_json' => json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => date('c'),
        ];

        // Extract first image URL as photo_url
        if (!empty($item['images']) && is_array($item['images'])) {
            $img = $item['images'][0] ?? null;
            if (is_array($img) && !empty($img['thumbnail_url'])) {
                $row['photo_url'] = $img['thumbnail_url'];
            } elseif (is_array($img) && !empty($img['original_url'])) {
                $row['photo_url'] = $img['original_url'];
            }
        }

        switch ($endpointKey) {
            case 'vehicles':
                $row['name'] = $item['name'] ?? '';
                $row['slug'] = $item['slug'] ?? null;
                $row['game_name'] = $item['game_name'] ?? null;
                $row['class_name'] = $item['class_name'] ?? null;
                $row['manufacturer_code'] = $item['manufacturer']['code'] ?? null;
                $row['manufacturer_name'] = $item['manufacturer']['name'] ?? null;
                $row['chassis_id'] = $item['chassis_id'] ?? null;
                $row['size_class'] = $item['size_class'] ?? null;
                $row['career'] = $item['career'] ?? null;
                $row['role'] = $item['role'] ?? null;
                $row['is_spaceship'] = $item['is_spaceship'] ?? false;
                $row['is_vehicle'] = $item['is_vehicle'] ?? false;
                $row['is_gravlev'] = $item['is_gravlev'] ?? false;
                $row['is_power_suit'] = $item['is_power_suit'] ?? false;
                $row['cargo_capacity'] = $item['cargo_capacity'] ?? null;
                $row['crew_min'] = $item['crew']['min'] ?? null;
                $row['crew_max'] = $item['crew']['max'] ?? null;
                $row['health'] = $item['health'] ?? null;
                $row['shield_hp'] = $item['shield_hp'] ?? null;
                $row['speed_scm'] = $item['speed']['scm'] ?? null;
                $row['speed_max'] = $item['speed']['max'] ?? null;
                $row['pledge_price'] = $item['msrp'] ?? null;
                $row['msrp'] = $item['msrp'] ?? null;
                $row['pledge_url'] = $item['pledge_url'] ?? null;
                break;

            case 'items':
                $row['name'] = $item['name'] ?? '';
                $row['slug'] = $item['slug'] ?? null;
                $row['class_name'] = $item['class_name'] ?? null;
                $row['type'] = $item['type'] ?? null;
                $row['sub_type'] = $item['sub_type'] ?? null;
                $row['classification'] = $item['classification'] ?? null;
                $row['classification_label'] = $item['classification_label'] ?? null;
                $row['manufacturer_code'] = $item['manufacturer']['code'] ?? null;
                $row['manufacturer_name'] = $item['manufacturer']['name'] ?? null;
                $row['size'] = $item['size'] ?? null;
                $row['mass'] = $item['mass'] ?? null;
                $row['rarity'] = $item['rarity'] ?? null;
                // Description is a multi-lang object — extract English
                $desc = $item['description'] ?? null;
                $row['description'] = is_array($desc) ? ($desc['en_EN'] ?? null) : $desc;
                break;

            case 'commodities':
                $row['name'] = $item['name'] ?? '';
                $row['slug'] = $item['slug'] ?? null;
                $row['key'] = $item['key'] ?? null;
                $row['display_name'] = $item['display_name'] ?? null;
                $row['description'] = $item['description'] ?? null;
                $row['commodity_groups'] = json_encode($item['commodity_groups'] ?? [], JSON_UNESCAPED_UNICODE);
                $row['is_mineable'] = $item['is_mineable'] ?? false;
                $row['kind'] = $item['kind'] ?? null;
                $row['density_g_per_cc'] = $item['density_g_per_cc'] ?? null;
                break;

            case 'locations':
                $row['name'] = $item['name'] ?? '';
                $row['slug'] = $item['slug'] ?? null;
                $row['type_name'] = $item['type_name'] ?? null;
                $row['parent_name'] = $item['parent_name'] ?? null;
                $row['parent_type'] = $item['parent_type'] ?? null;
                $row['star_system_name'] = $item['star_system_name'] ?? null;
                $row['designation'] = $item['designation'] ?? null;
                // Description may be multi-lang
                $desc = $item['description'] ?? null;
                $row['description'] = is_array($desc) ? ($desc['en_EN'] ?? null) : $desc;
                break;
        }

        return $row;
    }

    /**
     * Upsert a single row into a table. Uses ON CONFLICT (uuid) DO UPDATE.
     *
     * The `id` SERIAL column is auto-assigned on first insert and preserved
     * on subsequent updates (uuid is the natural key).
     */
    private function upsertRow(string $table, array $row): bool
    {
        // Get column list for this table (cached via static)
        static $tableCols = [];
        if (!isset($tableCols[$table])) {
            $stmt = $this->scwDb->prepare(
                "SELECT column_name FROM information_schema.columns
                 WHERE table_name = :table ORDER BY ordinal_position"
            );
            $stmt->execute(['table' => $table]);
            $tableCols[$table] = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }

        $cols = $tableCols[$table];

        // Filter row to only existing columns
        $data = [];
        foreach ($cols as $col) {
            if (array_key_exists($col, $row)) {
                $data[$col] = $row[$col];
            }
        }

        if (empty($data) || !isset($data['uuid'])) {
            return false;
        }

        // Skip the `id` column from the INSERT (it's SERIAL auto-assigned)
        // but include it in the ON CONFLICT update exclusion.
        $insertCols = array_filter(array_keys($data), fn($c) => $c !== 'id');
        $placeholders = array_map(fn($c) => ":$c", $insertCols);
        $updateParts = [];
        foreach ($insertCols as $c) {
            if ($c === 'uuid') {
                continue;
            }
            $updateParts[] = "\"$c\" = EXCLUDED.\"$c\"";
        }

        $sql = sprintf(
            'INSERT INTO "%s" (%s) VALUES (%s) ON CONFLICT (uuid) DO UPDATE SET %s',
            $table,
            '"' . implode('", "', $insertCols) . '"',
            implode(', ', $placeholders),
            implode(', ', $updateParts)
        );

        $stmt = $this->scwDb->prepare($sql);
        foreach ($data as $k => $v) {
            if ($k === 'id') {
                continue;
            }
            if ($v === null) {
                $stmt->bindValue(":$k", null, PDO::PARAM_NULL);
            } elseif (is_bool($v)) {
                $stmt->bindValue(":$k", $v, PDO::PARAM_BOOL);
            } elseif (is_int($v)) {
                $stmt->bindValue(":$k", $v, PDO::PARAM_INT);
            } else {
                $stmt->bindValue(":$k", $v, PDO::PARAM_STR);
            }
        }

        return $stmt->execute();
    }

    /**
     * Perform an HTTP GET request and return the response body.
     *
     * @throws Exception on non-200 or empty response
     */
    private function httpGet(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'DSC-Portal/3.0');
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 120);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            throw new Exception(trans('admin_scw.api_error') . " HTTP $httpCode. $url");
        }

        return $response;
    }

    // =========================================================================
    // Propagation: push data from portal scw_db → container DBs
    // =========================================================================

    /**
     * Propagate SCW data to all active org containers.
     *
     * @return array<string, array{success: bool, message: string, tables: int}>
     */
    public function propagateToContainers(): array
    {
        $orgs = $this->orgService()->getAllOrgs();
        $results = [];

        foreach ($orgs as $org) {
            $slug = $org['slug'];
            $status = $org['status'] ?? '';
            $provisioningState = $org['provisioning_state'] ?? '';

            if ($status !== 'active' || $provisioningState !== 'active') {
                $results[$slug] = [
                    'success' => false,
                    'message' => trans('admin_scw.propagate_skipped'),
                    'tables' => 0,
                ];
                continue;
            }

            $orgConfig = json_decode($org['config'] ?? '{}', true) ?? [];
            if (!empty($orgConfig['is_static'])) {
                $results[$slug] = [
                    'success' => false,
                    'message' => trans('admin_scw.propagate_skipped'),
                    'tables' => 0,
                ];
                continue;
            }

            $results[$slug] = $this->propagateToContainer($slug);
        }

        return $results;
    }

    /**
     * Propagate SCW data to a single container's DB.
     *
     * For each SCW table, exports all rows from portal scw_db and pipes
     * INSERT ... ON CONFLICT (uuid) DO UPDATE SQL into the container's
     * PostgreSQL via `docker exec`.
     *
     * @param string $slug Org slug (determines container name + instance .env path)
     * @return array{success: bool, message: string, tables: int}
     */
    public function propagateToContainer(string $slug): array
    {
        $dbName = $this->getContainerDbName($slug);
        if ($dbName === null) {
            return [
                'success' => false,
                'message' => trans('admin_scw.propagate_no_db'),
                'tables' => 0,
            ];
        }

        $containerName = 'dsc-' . $slug;
        $tablesPropagated = 0;
        $errors = [];

        // Tables to propagate (scw_* tables). Loaners are no longer a
        // separate table: they live in scw_vehicles.raw_json->'loaner', which
        // is propagated as part of scw_vehicles.
        $tables = ['scw_vehicles', 'scw_items', 'scw_commodities', 'scw_locations',
                   'scw_manufacturers'];

        foreach ($tables as $table) {
            try {
                $sql = $this->exportTableAsUpsertSql($table);
                if ($sql === '') {
                    continue;
                }

                $result = $this->dockerExecPsql($containerName, $dbName, $sql);
                if ($result['success']) {
                    $tablesPropagated++;
                } else {
                    $errors[] = "{$table}: " . $result['output'];
                }
            } catch (Exception $e) {
                $errors[] = "{$table}: " . $e->getMessage();
            }
        }

        if (empty($errors)) {
            return [
                'success' => true,
                'message' => sprintf(trans('admin_scw.propagate_success'), $tablesPropagated),
                'tables' => $tablesPropagated,
            ];
        }

        return [
            'success' => false,
            'message' => sprintf(trans('admin_scw.propagate_errors'), implode('; ', $errors)),
            'tables' => $tablesPropagated,
        ];
    }

    /**
     * Propagate SCW data to a target database via a direct PDO connection.
     *
     * For each SCW table, exports all rows from portal scw_db and executes
     * the generated INSERT ... ON CONFLICT (uuid) DO UPDATE SQL directly
     * against the target PDO connection. This is the non-Docker equivalent
     * of {@see propagateToContainer()} — it works with any PDO connection
     * (e.g. the dev site's local PostgreSQL when not running in a container).
     *
     * @param PDO    $targetDb A PDO connection to the target database (already connected)
     * @param string $label     Label for the target (used in messages; e.g. 'dev', 'test')
     * @return array{success: bool, message: string, tables: int}
     */
    public function propagateToDirectDb(PDO $targetDb, string $label = 'direct'): array
    {
        $tablesPropagated = 0;
        $errors = [];

        // Tables to propagate (scw_* tables). Loaners are no longer a
        // separate table: they live in scw_vehicles.raw_json->'loaner', which
        // is propagated as part of scw_vehicles.
        $tables = ['scw_vehicles', 'scw_items', 'scw_commodities', 'scw_locations',
                   'scw_manufacturers'];

        foreach ($tables as $table) {
            try {
                $sql = $this->exportTableAsUpsertSql($table);
                if ($sql === '') {
                    continue; // no rows in source
                }

                // Execute the upsert SQL directly via PDO
                $targetDb->exec($sql);
                $tablesPropagated++;
            } catch (\Throwable $e) {
                $errors[] = "{$table}: " . $e->getMessage();
            }
        }

        if (empty($errors)) {
            return [
                'success' => true,
                'message' => sprintf(
                    'Successfully propagated %d SCW tables to %s database.',
                    $tablesPropagated,
                    $label
                ),
                'tables' => $tablesPropagated,
            ];
        }

        return [
            'success' => false,
            'message' => sprintf(
                'Propagated %d tables to %s database with errors: %s',
                $tablesPropagated,
                $label,
                implode('; ', $errors)
            ),
            'tables' => $tablesPropagated,
        ];
    }

    /**
     * Export all rows from a scw_db table as INSERT ... ON CONFLICT upsert SQL.
     *
     * Uses `uuid` as the conflict target (natural key). Generates SQL
     * suitable for piping into `psql` via a temp file.
     *
     * @return string SQL text (empty string if table has no rows)
     */
    private function exportTableAsUpsertSql(string $table): string
    {
        $stmtCols = $this->scwDb->prepare(
            "SELECT column_name, data_type FROM information_schema.columns
             WHERE table_name = :table ORDER BY ordinal_position"
        );
        $stmtCols->execute(['table' => $table]);
        $columns = $stmtCols->fetchAll(PDO::FETCH_ASSOC);

        if (!$columns) {
            return '';
        }

        $colNames = array_map(fn($c) => $c['column_name'], $columns);
        $colTypes = [];
        foreach ($columns as $c) {
            $colTypes[$c['column_name']] = strtolower($c['data_type']);
        }

        $quotedCols = implode(', ', array_map(fn($c) => "\"$c\"", $colNames));
        $rows = $this->scwDb->query("SELECT $quotedCols FROM \"$table\"")->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return '';
        }

        // Build upsert SQL — conflict on uuid (natural key)
        $updateParts = [];
        foreach ($colNames as $col) {
            if ($col === 'uuid' || $col === 'id') {
                continue;
            }
            $updateParts[] = "\"$col\" = EXCLUDED.\"$col\"";
        }
        $updateClause = empty($updateParts) ? '' : ' ON CONFLICT (uuid) DO UPDATE SET ' . implode(', ', $updateParts);

        $sqlLines = ["BEGIN;"];

        foreach ($rows as $row) {
            $values = [];
            foreach ($colNames as $col) {
                $val = $row[$col] ?? null;
                $values[] = $this->formatSqlValue($val, $colTypes[$col] ?? 'text');
            }

            $sqlLines[] = sprintf(
                'INSERT INTO "%s" (%s) VALUES (%s)%s;',
                $table,
                $quotedCols,
                implode(', ', $values),
                $updateClause
            );
        }

        $sqlLines[] = "COMMIT;";
        return implode("\n", $sqlLines);
    }

    /**
     * Format a PHP value as a SQL literal for psql.
     */
    private function formatSqlValue(mixed $val, string $colType): string
    {
        if ($val === null) {
            return 'NULL';
        }

        // Boolean types
        if ($colType === 'boolean') {
            if (is_bool($val)) {
                return $val ? 'TRUE' : 'FALSE';
            }
            return (int)$val !== 0 ? 'TRUE' : 'FALSE';
        }

        // Numeric types
        $numericTypes = ['integer', 'bigint', 'smallint', 'numeric', 'real', 'double precision', 'money'];
        if (in_array($colType, $numericTypes, true)) {
            if (is_numeric($val)) {
                return (string)$val;
            }
            return 'NULL';
        }

        // JSONB / json
        if (str_contains($colType, 'json')) {
            if (is_string($val) && $val !== '') {
                return "'" . $this->sqlEscape($val) . "'::jsonb";
            }
            return 'NULL';
        }

        // Timestamp/date types
        if (str_contains($colType, 'timestamp') || str_contains($colType, 'date')) {
            if ($val === '' || $val === null) {
                return 'NULL';
            }
            return "'" . $this->sqlEscape((string)$val) . "'";
        }

        // UUID
        if ($colType === 'uuid') {
            return "'" . $this->sqlEscape((string)$val) . "'::uuid";
        }

        // Default: string
        return "'" . $this->sqlEscape((string)$val) . "'";
    }

    /**
     * Escape a string for use in a SQL literal (single-quoted).
     */
    private function sqlEscape(string $val): string
    {
        $quoted = $this->scwDb->quote($val);
        if ($quoted !== false) {
            return substr($quoted, 1, -1);
        }
        return str_replace(["\\", "'"], ["\\\\", "''"], $val);
    }

    /**
     * Execute psql inside a container, piping SQL via a temp file.
     *
     * @param string $containerName Docker container name (e.g. dsc-myorg)
     * @param string $dbName Target database name inside the container
     * @param string $sql SQL to execute
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function dockerExecPsql(string $containerName, string $dbName, string $sql): array
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'scw_sync_');
        if ($tmpFile === false) {
            return ['success' => false, 'output' => 'Failed to create temp file', 'exit_code' => -1];
        }

        $bytesWritten = file_put_contents($tmpFile, $sql);
        if ($bytesWritten === false) {
            @unlink($tmpFile);
            return ['success' => false, 'output' => 'Failed to write SQL to temp file', 'exit_code' => -1];
        }

        $remotePath = '/tmp/' . basename($tmpFile) . '.sql';

        $copyCmd = sprintf(
            'sudo docker cp %s %s:%s 2>&1',
            escapeshellarg($tmpFile),
            escapeshellarg($containerName),
            escapeshellarg($remotePath)
        );
        $copyResult = $this->executeCommand($copyCmd);

        @unlink($tmpFile);

        if (!$copyResult['success']) {
            return [
                'success' => false,
                'output' => 'docker cp failed: ' . $copyResult['output'],
                'exit_code' => $copyResult['exit_code'],
            ];
        }

        $execCmd = sprintf(
            'sudo docker exec %s sh -c "chmod 644 %s && su - postgres -c \"psql -d %s -v ON_ERROR_STOP=1 -f %s\" && rm -f %s" 2>&1',
            escapeshellarg($containerName),
            escapeshellarg($remotePath),
            escapeshellarg($dbName),
            escapeshellarg($remotePath),
            escapeshellarg($remotePath)
        );

        return $this->executeCommand($execCmd);
    }

    /**
     * Execute a shell command.
     */
    private function executeCommand(string $cmd): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return ['success' => false, 'output' => 'Failed to execute command', 'exit_code' => -1];
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = (int)proc_close($proc);
        $output = $stdout . $stderr;

        $logLine = sprintf(
            '[%s] [ScwPropagate] exit=%d cmd=%s out=%s',
            date('Y-m-d H:i:s'),
            $exitCode,
            substr($cmd, 0, 200),
            substr($output, 0, 500)
        );
        @error_log($logLine . "\n", 3, '/var/log/dsc-portal-scw-sync.log');

        return [
            'success' => $exitCode === 0,
            'output' => trim($output),
            'exit_code' => $exitCode,
        ];
    }

    /**
     * Read DB_NAME from a container's instance .env file.
     *
     * @param string $slug Org slug
     * @return string|null Database name or null if .env not found / DB_NAME missing
     */
    public function getContainerDbName(string $slug): ?string
    {
        $instancesDir = $_ENV['INSTANCES_DIR'] ?? (dirname(__DIR__, 2) . '/instances');
        $envPath = $instancesDir . '/' . $slug . '/.env';

        if (!is_file($envPath)) {
            return null;
        }

        $lines = file($envPath, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return null;
        }

        foreach ($lines as $line) {
            if (str_starts_with($line, 'DB_NAME=')) {
                return trim(substr($line, 8));
            }
        }

        return null;
    }

    /**
     * Lazy-loaded OrgService (uses main portal_db, not scw_db).
     */
    private function orgService(): OrgService
    {
        return $this->orgService ??= new OrgService();
    }
}