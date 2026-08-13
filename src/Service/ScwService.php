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
        'ship_matrix_vehicles' => [
            'table' => 'scw_shipmatrix_vehicles',
            'path'  => '/shipmatrix/vehicles',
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
            'shipmatrix'  => $this->scwDb->query("SELECT COUNT(*) FROM scw_shipmatrix_vehicles")->fetchColumn(),
            'items'       => $this->scwDb->query("SELECT COUNT(*) FROM scw_items")->fetchColumn(),
            'commodities' => $this->scwDb->query("SELECT COUNT(*) FROM scw_commodities")->fetchColumn(),
            'locations'   => $this->scwDb->query("SELECT COUNT(*) FROM scw_locations")->fetchColumn(),
            'manufacturers' => $this->scwDb->query("SELECT COUNT(*) FROM scw_manufacturers")->fetchColumn(),
            'loaners'     => $this->scwDb->query("SELECT COUNT(*) FROM scw_vehicles WHERE jsonb_array_length(COALESCE(raw_json->'loaner', '[]'::jsonb)) > 0")->fetchColumn(),
            'concept'     => $this->scwDb->query("SELECT COUNT(*) FROM scw_vehicles WHERE uuid IS NULL")->fetchColumn(),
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

        // After syncing vehicles, clean up any duplicate rows that may have
        // been created by earlier syncs (before the name-based dedup was added).
        if ($endpointKey === 'vehicles') {
            $this->dedupVehiclesByName();
        }

        return ['imported' => $imported, 'message' => sprintf(trans('admin_scw.import_success'), $imported)];
    }

    /**
     * Sync amenities for landable locations by fetching individual detail pages.
     *
     * The list endpoint (/api/locations) returns amenities: [] for all locations.
     * Amenities are only available on the detail endpoint (/api/locations/{slug}).
     * This method fetches detail pages only for landable locations (LandingZone,
     * Manmade, Outpost) — typically ~50 out of ~1968 total, so it's fast.
     *
     * @return array{updated: int, message: string}
     */
    public function syncLocationAmenities(): array
    {
        // Get landable locations that need amenities.
        // Only LandingZone (cities), Manmade, and Manmade_VisibleOnInteraction (stations)
        // have meaningful amenities like Hangars, Landing Pads, Commodity Trading.
        // Outposts (942+) rarely have these and fetching all individually would take too long.
        $stmt = $this->scwDb->query(
            "SELECT uuid, slug FROM scw_locations
             WHERE type_name IN ('LandingZone', 'Manmade', 'Manmade_VisibleOnInteraction')
             ORDER BY name"
        );
        $locations = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $updated = 0;
        foreach ($locations as $loc) {
            $slug = $loc['slug'];
            if (!$slug) {
                continue;
            }

            $url = self::API_BASE . '/locations/' . urlencode($slug);
            $json = $this->httpGet($url);
            $data = json_decode($json, true);
            $item = $data['data'] ?? null;
            if (!$item) {
                continue;
            }

            $amenities = $item['amenities'] ?? [];
            $amenityNames = json_encode(
                array_map(static fn($a) => $a['name'] ?? '', $amenities),
                JSON_UNESCAPED_UNICODE
            );
            $radarContactType = $item['radar_contact_type']['name'] ?? null;
            $classification = $item['type']['classification'] ?? null;

            $updStmt = $this->scwDb->prepare(
                "UPDATE scw_locations
                 SET amenities = :amenities,
                     radar_contact_type = :radar_type,
                     classification = :classification,
                     raw_json = :raw_json,
                     updated_at = NOW()
                 WHERE uuid = :uuid"
            );
            $updStmt->execute([
                'amenities' => $amenityNames,
                'radar_type' => $radarContactType,
                'classification' => $classification,
                'raw_json' => json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'uuid' => $loc['uuid'],
            ]);
            $updated++;
        }

        return ['updated' => $updated, 'message' => sprintf('Amenities updated for %d locations', $updated)];
    }

    /**
     * Delete duplicate rows in scw_vehicles that share the same name.
     *
     * Two passes:
     *   1. Stub cleanup — delete ship-matrix stub rows (uuid IS NULL) that
     *      have a matching real row (uuid IS NOT NULL) with the same name.
     *      The stub is always inferior (no ports data). Stubs with unique
     *      names (no real counterpart) are kept — they may be the only
     *      source for that vehicle.
     *   2. UUID dedup — for rows where uuid IS NOT NULL with the same name,
     *      keep the one with the most ports in raw_json. If port counts are
     *      equal, keep the one with the lowest id.
     *
     * This handles both existing duplicates from prior syncs and any edge
     * cases where the API returns the same vehicle name with different uuids
     * but no shipmatrix_id (e.g. PYAM Exec variants).
     *
     * @return int Number of deleted rows
     */
    private function dedupVehiclesByName(): int
    {
        // Pass 1: delete stub rows (uuid IS NULL) that duplicate a real row
        // (uuid IS NOT NULL) by name. The stub has no ports data and is
        // always inferior to the real row.
        $stubSql = "DELETE FROM scw_vehicles
                    WHERE uuid IS NULL
                      AND name IN (
                          SELECT name FROM scw_vehicles
                          WHERE uuid IS NOT NULL
                          GROUP BY name
                      )";
        $stubStmt = $this->scwDb->prepare($stubSql);
        $stubStmt->execute();
        $deleted = $stubStmt->rowCount();

        // Pass 2: dedup rows where uuid IS NOT NULL — keep the one with the
        // most ports in raw_json, tie-break by lowest id.
        $sql = "WITH ranked AS (
                    SELECT id, ROW_NUMBER() OVER (
                        PARTITION BY name
                        ORDER BY jsonb_array_length(COALESCE(raw_json->'ports', '[]'::jsonb)) DESC, id ASC
                    ) AS rn
                    FROM scw_vehicles
                    WHERE uuid IS NOT NULL
                )
                DELETE FROM scw_vehicles WHERE id IN (SELECT id FROM ranked WHERE rn > 1)";
        $stmt = $this->scwDb->prepare($sql);
        $stmt->execute();
        $deleted += $stmt->rowCount();

        return $deleted;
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

        // Merge ship-matrix concept vehicles into scw_vehicles as stubs.
        // This runs after both 'vehicles' and 'ship_matrix_vehicles' have been synced.
        try {
            $merged = $this->syncShipMatrixToScwVehicles();
            $results['ship_matrix_merge'] = [
                'imported' => $merged,
                'success' => true,
                'message' => sprintf('Merged %d ship-matrix vehicles into scw_vehicles', $merged),
            ];
            $totalImported += $merged;
        } catch (Exception $e) {
            $results['ship_matrix_merge'] = [
                'imported' => 0,
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }

        // Sync amenities for landable locations (detail endpoint fetch).
        // The list endpoint returns amenities: [] — detail pages are needed.
        try {
            $amenResult = $this->syncLocationAmenities();
            $results['location_amenities'] = [
                'imported' => $amenResult['updated'],
                'success' => true,
                'message' => $amenResult['message'],
            ];
            $totalImported += $amenResult['updated'];
        } catch (Exception $e) {
            $results['location_amenities'] = [
                'imported' => 0,
                'success' => false,
                'message' => $e->getMessage(),
            ];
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

        // Deduplicate by name for the vehicles endpoint: the wiki API returns
        // multiple entries for some vehicles (same name, same shipmatrix_id, but
        // different uuid). Keep only the first occurrence per name within each
        // page to prevent duplicate rows. The existing shipmatrix_id-based dedup
        // in upsertRow() handles vehicles with a non-null shipmatrix_id, but
        // vehicles with shipmatrix_id=NULL (e.g. PYAM Exec variants) would
        // otherwise both be inserted.
        if ($endpointKey === 'vehicles') {
            $seenNames = [];
            $dedupedItems = [];
            foreach ($items as $item) {
                $itemName = $item['name'] ?? '';
                if ($itemName !== '' && isset($seenNames[$itemName])) {
                    continue;
                }
                if ($itemName !== '') {
                    $seenNames[$itemName] = true;
                }
                $dedupedItems[] = $item;
            }
            $items = $dedupedItems;
        }

        $imported = 0;
        foreach ($items as $item) {
            $row = $this->mapApiItem($item, $endpointKey);
            if ($row !== null && $this->upsertRow($table, $row)) {
                $imported++;
            }

            // For vehicles: fetch the detailed record (includes full ports with
            // sub-ports + equipped item stats like DPS, shield HP, power output).
            // The paginated list only has lightweight port metadata.
            // The detail endpoint is /api/vehicles/{uuid}.
            if ($endpointKey === 'vehicles' && !empty($item['uuid'])) {
                $detailUrl = self::API_BASE . '/vehicles/' . rawurlencode($item['uuid']);
                try {
                    $detailResponse = $this->httpGet($detailUrl);
                    $detailData = json_decode($detailResponse, true);
                    if ($detailData && isset($detailData['data']) && is_array($detailData['data'])) {
                        $detailRow = $this->mapApiItem($detailData['data'], $endpointKey);
                        if ($detailRow !== null) {
                            $this->upsertRow($table, $detailRow);
                        }
                    }
                } catch (Exception $e) {
                    // Silently skip detail fetch failures — the list item is already upserted
                }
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
        // Ship-matrix endpoint has no UUID — uses integer id as natural key
        if ($endpointKey === 'ship_matrix_vehicles') {
            $shipmatrixId = $item['id'] ?? null;
            if (!$shipmatrixId) {
                return null;
            }
            return $this->mapShipMatrixItem($item, $shipmatrixId);
        }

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
                // Cross-reference to ship-matrix (id field on /vehicles items)
                $row['shipmatrix_id'] = $item['id'] ?? null;
                // Production status: /vehicles uses nested object or string
                $prodStatus = $item['production_status'] ?? null;
                $row['production_status'] = is_array($prodStatus) ? ($prodStatus['en_EN'] ?? null) : $prodStatus;
                $prodNote = $item['production_note'] ?? null;
                $row['production_note'] = is_array($prodNote) ? ($prodNote['en_EN'] ?? null) : $prodNote;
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
                // SCW API uses nested objects: type.name, parent.name, parent.type_name
                $row['type_name'] = $item['type']['name'] ?? null;
                $row['classification'] = $item['type']['classification'] ?? null;
                $row['parent_name'] = $item['parent']['name'] ?? null;
                $row['parent_type'] = $item['parent']['type_name'] ?? null;
                // 'system' is a flat string like "Stanton System"
                $row['star_system_name'] = $item['system'] ?? null;
                $row['designation'] = $item['designation'] ?? null;
                // radar_contact_type is a nested object — name identifies SpaceStation, LandingPad, etc.
                $row['radar_contact_type'] = $item['radar_contact_type']['name'] ?? null;
                // Amenities: array of {uuid, name, display_name} → store as JSON array of name strings
                $amenities = $item['amenities'] ?? [];
                $row['amenities'] = json_encode(
                    array_map(static fn($a) => $a['name'] ?? '', $amenities),
                    JSON_UNESCAPED_UNICODE
                );
                // Description may be multi-lang
                $desc = $item['description'] ?? null;
                $row['description'] = is_array($desc) ? ($desc['en_EN'] ?? null) : $desc;
                break;
        }

        return $row;
    }

    /**
     * Map a ship-matrix API item to a scw_shipmatrix_vehicles row.
     *
     * The ship-matrix endpoint (/api/ship-matrix/vehicles) has no UUID —
     * it uses integer `id` + `chassis_id`. It includes concept/in-concept
     * vehicles NOT present in /api/vehicles. Loaner UUIDs reference
     * /vehicles entries (flight-ready vehicles that DO have UUIDs).
     */
    private function mapShipMatrixItem(array $item, int $shipmatrixId): array
    {
        $prodStatus = $item['production_status'] ?? null;
        $prodStatusStr = is_array($prodStatus) ? ($prodStatus['en_EN'] ?? null) : $prodStatus;
        $prodNote = $item['production_note'] ?? null;
        $prodNoteStr = is_array($prodNote) ? ($prodNote['en_EN'] ?? null) : $prodNote;
        $type = $item['type'] ?? null;
        $typeStr = is_array($type) ? ($type['en_EN'] ?? null) : $type;
        $size = $item['size'] ?? null;
        $sizeStr = is_array($size) ? ($size['en_EN'] ?? null) : $size;
        $foci = $item['foci'] ?? [];
        $career = is_array($foci) && !empty($foci[0]['en_EN']) ? $foci[0]['en_EN'] : null;

        // Extract loaner UUIDs as JSONB array
        $loaners = $item['loaner'] ?? [];
        $loanerUuids = [];
        if (is_array($loaners)) {
            foreach ($loaners as $loaner) {
                if (!empty($loaner['uuid'])) {
                    $loanerUuids[] = $loaner['uuid'];
                }
            }
        }

        return [
            'shipmatrix_id'     => $shipmatrixId,
            'chassis_id'        => $item['chassis_id'] ?? null,
            'name'              => $item['name'] ?? '',
            'slug'              => $item['slug'] ?? null,
            'manufacturer_code' => $item['manufacturer']['code'] ?? null,
            'manufacturer_name' => $item['manufacturer']['name'] ?? null,
            'production_status' => $prodStatusStr,
            'production_note'   => $prodNoteStr,
            'type'              => $typeStr,
            'size_class'        => $sizeStr,
            'career'            => $career,
            'crew_min'          => $item['crew']['min'] ?? null,
            'crew_max'          => $item['crew']['max'] ?? null,
            'cargo_capacity'    => $item['cargo_capacity'] ?? null,
            'msrp'              => $item['msrp'] ?? null,
            'pledge_url'        => $item['pledge_url'] ?? null,
            'loaner_uuids'      => json_encode($loanerUuids, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'raw_json'          => json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at'        => date('c'),
        ];
    }

    /**
     * Merge ship-matrix vehicles into scw_vehicles as stub rows.
     *
     * After both 'vehicles' and 'ship_matrix_vehicles' have been synced,
     * this method iterates scw_shipmatrix_vehicles and for each entry:
     * - If scw_vehicles already has a row with the same shipmatrix_id → UPDATE
     *   production_status/production_note (enrich the existing flight-ready row)
     * - If no matching row exists (concept vehicles not in /vehicles) → INSERT
     *   a stub row with uuid=NULL, shipmatrix_id set, and raw_json from ship-matrix
     *
     * @return int Number of rows merged (inserted + updated)
     */
    public function syncShipMatrixToScwVehicles(): int
    {
        // Fetch all ship-matrix rows
        $stmt = $this->scwDb->query(
            'SELECT shipmatrix_id, chassis_id, name, slug, manufacturer_code,
                    manufacturer_name, production_status, production_note, type,
                    size_class, career, crew_min, crew_max, cargo_capacity,
                    msrp, pledge_url, loaner_uuids, raw_json
             FROM scw_shipmatrix_vehicles'
        );
        $shipMatrixRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($shipMatrixRows)) {
            return 0;
        }

        $merged = 0;
        $now = date('c');

        // Size class mapping: string → integer (Small=2, Medium=3, Large=4, capital=5, vehicle=1)
        $sizeMap = [
            'vehicle' => 1, 'small' => 2, 'medium' => 3, 'large' => 4,
            'capital' => 5, 'snub' => 0,
        ];

        foreach ($shipMatrixRows as $sm) {
            $shipmatrixId = (int)$sm['shipmatrix_id'];

            // Check if scw_vehicles already has this shipmatrix_id
            $checkStmt = $this->scwDb->prepare(
                'SELECT id, uuid FROM scw_vehicles WHERE shipmatrix_id = :sid'
            );
            $checkStmt->execute([':sid' => $shipmatrixId]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            $sizeClassInt = $sizeMap[strtolower($sm['size_class'] ?? '')] ?? null;
            $loanerJson = $sm['loaner_uuids'] ?? '[]';
            // Build a raw_json that includes the loaner array for getLoanerVehicleIds() compatibility
            $rawJson = $sm['raw_json'] ?? '{}';
            // Ensure loaner array is in raw_json for loaner logic compatibility
            $rawJsonDecoded = json_decode($rawJson, true);
            if (is_array($rawJsonDecoded) && !isset($rawJsonDecoded['loaner'])) {
                $loanerUuids = json_decode($loanerJson, true) ?? [];
                if (!empty($loanerUuids)) {
                    // Build loaner objects from UUIDs (name/slug unknown from ship-matrix stub)
                    $rawJsonDecoded['loaner'] = array_map(fn($uuid) => ['uuid' => $uuid], $loanerUuids);
                    $rawJson = json_encode($rawJsonDecoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }

            if ($existing) {
                // UPDATE: enrich existing flight-ready row with ship-matrix metadata
                $updateStmt = $this->scwDb->prepare(
                    'UPDATE scw_vehicles
                     SET production_status = :ps,
                         production_note = :pn
                     WHERE id = :id'
                );
                $updateStmt->execute([
                    ':ps' => $sm['production_status'],
                    ':pn' => $sm['production_note'],
                    ':id' => $existing['id'],
                ]);
                $merged++;
            } else {
                // INSERT stub: concept vehicle not in /vehicles
                $insertStmt = $this->scwDb->prepare(
                    'INSERT INTO scw_vehicles
                        (uuid, name, slug, manufacturer_code, manufacturer_name,
                         chassis_id, size_class, career, role, crew_min, crew_max,
                         cargo_capacity, pledge_price, msrp, pledge_url,
                         raw_json, shipmatrix_id, production_status, production_note,
                         updated_at)
                     VALUES
                        (NULL, :name, :slug, :mfr_code, :mfr_name,
                         :chassis_id, :size_class, :career, :role, :crew_min, :crew_max,
                         :cargo, :msrp, :msrp2, :pledge_url,
                         :raw_json::jsonb, :shipmatrix_id, :ps, :pn,
                         :updated_at)'
                );
                $insertStmt->bindValue(':name', $sm['name']);
                $insertStmt->bindValue(':slug', $sm['slug'], PDO::PARAM_STR);
                $insertStmt->bindValue(':mfr_code', $sm['manufacturer_code'], PDO::PARAM_STR);
                $insertStmt->bindValue(':mfr_name', $sm['manufacturer_name'], PDO::PARAM_STR);
                $insertStmt->bindValue(':chassis_id', $sm['chassis_id'] !== null ? (int)$sm['chassis_id'] : null, PDO::PARAM_INT);
                $insertStmt->bindValue(':size_class', $sizeClassInt, PDO::PARAM_INT);
                $insertStmt->bindValue(':career', $sm['career'], PDO::PARAM_STR);
                $insertStmt->bindValue(':role', $sm['type'], PDO::PARAM_STR);
                $insertStmt->bindValue(':crew_min', $sm['crew_min'] !== null ? (int)$sm['crew_min'] : null, PDO::PARAM_INT);
                $insertStmt->bindValue(':crew_max', $sm['crew_max'] !== null ? (int)$sm['crew_max'] : null, PDO::PARAM_INT);
                $insertStmt->bindValue(':cargo', $sm['cargo_capacity'] !== null ? (float)$sm['cargo_capacity'] : null, PDO::PARAM_STR);
                $insertStmt->bindValue(':msrp', $sm['msrp'] !== null ? (float)$sm['msrp'] : null, PDO::PARAM_STR);
                $insertStmt->bindValue(':msrp2', $sm['msrp'] !== null ? (float)$sm['msrp'] : null, PDO::PARAM_STR);
                $insertStmt->bindValue(':pledge_url', $sm['pledge_url'], PDO::PARAM_STR);
                $insertStmt->bindValue(':raw_json', $rawJson, PDO::PARAM_STR);
                $insertStmt->bindValue(':shipmatrix_id', $shipmatrixId, PDO::PARAM_INT);
                $insertStmt->bindValue(':ps', $sm['production_status'], PDO::PARAM_STR);
                $insertStmt->bindValue(':pn', $sm['production_note'], PDO::PARAM_STR);
                $insertStmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
                $insertStmt->execute();
                $merged++;
            }
        }

        return $merged;
    }

    /**
     * Upsert a single row into a table. Uses ON CONFLICT DO UPDATE.
     *
     * The conflict column is determined by the table: 'uuid' for most tables,
     * 'shipmatrix_id' for scw_shipmatrix_vehicles.
     *
     * The `id` SERIAL column is auto-assigned on first insert and preserved
     * on subsequent updates (the conflict column is the natural key).
     */
    private function upsertRow(string $table, array $row): bool
    {
        // Determine the conflict column for this table
        $conflictCol = ($table === 'scw_shipmatrix_vehicles') ? 'shipmatrix_id' : 'uuid';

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

        if (empty($data) || !isset($data[$conflictCol])) {
            return false;
        }

        // For scw_vehicles with uuid: if the row also has shipmatrix_id, there
        // may be an existing stub row (uuid=NULL, same shipmatrix_id) from the
        // ship-matrix merge. Delete any conflicting rows before upserting.
        if ($table === 'scw_vehicles' && $conflictCol === 'uuid'
                && !empty($data['shipmatrix_id']) && !empty($data['uuid'])) {
            $delStmt = $this->scwDb->prepare(
                'DELETE FROM scw_vehicles WHERE shipmatrix_id = :sid AND uuid IS DISTINCT FROM :uuid'
            );
            $delStmt->execute([':sid' => $data['shipmatrix_id'], ':uuid' => $data['uuid']]);
        }

        // Skip the `id` column from the INSERT (it's SERIAL auto-assigned)
        $insertCols = array_filter(array_keys($data), fn($c) => $c !== 'id');
        $placeholders = array_map(fn($c) => ":$c", $insertCols);
        $updateParts = [];
        foreach ($insertCols as $c) {
            if ($c === $conflictCol) {
                continue;
            }
            $updateParts[] = "\"$c\" = EXCLUDED.\"$c\"";
        }

        $sql = sprintf(
            'INSERT INTO "%s" (%s) VALUES (%s) ON CONFLICT (%s) DO UPDATE SET %s',
            $table,
            '"' . implode('", "', $insertCols) . '"',
            implode(', ', $placeholders),
            $conflictCol,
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
        $tables = ['scw_vehicles', 'scw_shipmatrix_vehicles', 'scw_items', 'scw_commodities', 'scw_locations',
                   'scw_manufacturers'];

        foreach ($tables as $table) {
            try {
                $filePath = $this->exportTableAsUpsertSql($table);
                if ($filePath === '') {
                    continue;
                }

                $result = $this->dockerExecPsql($containerName, $dbName, $filePath, true);
                @unlink($filePath);
                if ($result['success']) {
                    $tablesPropagated++;
                } else {
                    $errors[] = "{$table}: " . $result['output'];
                }
            } catch (Exception $e) {
                $errors[] = "{$table}: " . $e->getMessage();
            }
        }

        // Deduplicate scw_vehicles in the container DB: when the SCW API
        // changes a vehicle's UUID, the propagation inserts a new row (new
        // UUID) instead of updating the old one (old UUID). This leaves
        // duplicate rows by name. The dedup keeps the row with the most ports
        // and redirects users_vehicles + vehicle_loadouts FK references to
        // the keeper before deleting the victims.
        try {
            $dedupSql = $this->buildVehicleDedupSql();
            $dedupResult = $this->dockerExecPsql($containerName, $dbName, $dedupSql);
            if (!$dedupResult['success'] && $dedupResult['output'] !== '') {
                $errors[] = 'dedup_vehicles: ' . $dedupResult['output'];
            }
        } catch (Exception $e) {
            $errors[] = 'dedup_vehicles: ' . $e->getMessage();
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
        $tables = ['scw_vehicles', 'scw_shipmatrix_vehicles', 'scw_items', 'scw_commodities', 'scw_locations',
                   'scw_manufacturers'];

        foreach ($tables as $table) {
            try {
                $filePath = $this->exportTableAsUpsertSql($table);
                if ($filePath === '') {
                    continue; // no rows in source
                }

                // Execute the upsert SQL directly via PDO — read from temp
                // file. The dev site has a local DB connection; file_get_contents
                // is acceptable here (dev site typically has higher memory limits
                // and fewer rows than production containers).
                $sql = file_get_contents($filePath);
                @unlink($filePath);
                if ($sql !== false) {
                    $targetDb->exec($sql);
                    $tablesPropagated++;
                }
            } catch (\Throwable $e) {
                $errors[] = "{$table}: " . $e->getMessage();
            }
        }

        // Deduplicate scw_vehicles in the target DB: when the SCW API
        // changes a vehicle's UUID, the propagation inserts a new row (new
        // UUID) instead of updating the old one (old UUID). This leaves
        // duplicate rows by name. The dedup keeps the row with the most ports
        // and redirects users_vehicles + vehicle_loadouts FK references to
        // the keeper before deleting the victims.
        try {
            $this->deduplicateVehiclesInTarget($targetDb);
        } catch (\Throwable $e) {
            $errors[] = 'dedup_vehicles: ' . $e->getMessage();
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
     * Uses `uuid` as the conflict target (natural key). Streams the SQL
     * to a temp file row-by-row (unbuffered fetch) to avoid exhausting
     * PHP memory on large tables (e.g. scw_items with thousands of rows).
     *
     * @return string Temp file path containing the SQL (empty string if table has no rows)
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

        // INSERT columns: exclude 'id' (SERIAL PK — auto-assigned by target sequence)
        $insertCols = array_values(array_filter($colNames, fn($c) => $c !== 'id'));
        $insertColTypes = [];
        foreach ($insertCols as $c) {
            $insertColTypes[$c] = $colTypes[$c];
        }

        $quotedSelectCols = implode(', ', array_map(fn($c) => "\"$c\"", $colNames));
        $quotedInsertCols = implode(', ', array_map(fn($c) => "\"$c\"", $insertCols));

        // Lightweight COUNT check — avoid loading rows if table is empty
        $countStmt = $this->scwDb->prepare("SELECT COUNT(*) FROM \"$table\"");
        $countStmt->execute();
        $rowCount = (int)$countStmt->fetchColumn();
        if ($rowCount === 0) {
            return '';
        }

        // Build upsert SQL — conflict target depends on table
        $conflictCol = ($table === 'scw_shipmatrix_vehicles') ? 'shipmatrix_id' : 'uuid';

        // For scw_vehicles: rows with uuid=NULL (concept stubs) must use
        // ON CONFLICT (shipmatrix_id), while rows with uuid use ON CONFLICT (uuid).
        $useDualConflict = ($table === 'scw_vehicles');

        $updateParts = [];
        foreach ($insertCols as $col) {
            if ($col === $conflictCol) {
                continue;
            }
            $updateParts[] = "\"$col\" = EXCLUDED.\"$col\"";
        }
        $updateClause = empty($updateParts) ? '' : " ON CONFLICT ($conflictCol) DO UPDATE SET " . implode(', ', $updateParts);

        // For dual-conflict tables, build a second update clause for shipmatrix_id
        $shipmatrixUpdateParts = [];
        $shipmatrixUpdateClause = '';
        if ($useDualConflict) {
            foreach ($insertCols as $col) {
                if ($col === 'shipmatrix_id') {
                    continue;
                }
                $shipmatrixUpdateParts[] = "\"$col\" = EXCLUDED.\"$col\"";
            }
            $shipmatrixUpdateClause = empty($shipmatrixUpdateParts) ? '' : ' ON CONFLICT (shipmatrix_id) DO UPDATE SET ' . implode(', ', $shipmatrixUpdateParts);
        }

        // Open temp file for streaming SQL output — avoids accumulating the
        // entire SQL string in PHP memory.
        $tmpFile = tempnam(sys_get_temp_dir(), 'scw_export_');
        if ($tmpFile === false) {
            return '';
        }
        $fh = fopen($tmpFile, 'w');
        if ($fh === false) {
            @unlink($tmpFile);
            return '';
        }

        fwrite($fh, "BEGIN;\n");

        // Reset the SERIAL sequence to MAX(id)+1 BEFORE inserting to avoid PK
        // collisions. Previous propagations may have inserted rows with explicit
        // id values, leaving the sequence out of sync.
        // Only for tables with an `id` SERIAL column.
        if (in_array('id', $colNames, true)) {
            $seqName = "{$table}_id_seq";
            fwrite($fh, "SELECT setval('{$seqName}', COALESCE((SELECT MAX(id) FROM \"{$table}\"), 0) + 1, false);\n");
        }

        // For scw_vehicles: DELETE stub rows first — lightweight query selecting
        // only shipmatrix_id + uuid (much smaller than the full row set).
        if ($useDualConflict) {
            $stubStmt = $this->scwDb->prepare(
                "SELECT shipmatrix_id, uuid FROM \"$table\" WHERE uuid IS NOT NULL AND shipmatrix_id IS NOT NULL"
            );
            $stubStmt->execute();
            while ($stubRow = $stubStmt->fetch(PDO::FETCH_ASSOC)) {
                fwrite($fh, sprintf(
                    'DELETE FROM "%s" WHERE "shipmatrix_id" = %s AND "uuid" IS DISTINCT FROM %s;' . "\n",
                    $table,
                    $this->formatSqlValue($stubRow['shipmatrix_id'], 'integer'),
                    $this->formatSqlValue($stubRow['uuid'], 'uuid')
                ));
            }
            $stubStmt->closeCursor();
        }

        // Stream rows via unbuffered fetch — one row at a time, writing each
        // INSERT statement to the temp file immediately. This avoids loading
        // all rows into PHP memory at once.
        $dataStmt = $this->scwDb->prepare("SELECT $quotedSelectCols FROM \"$table\"");
        $dataStmt->execute();

        while ($row = $dataStmt->fetch(PDO::FETCH_ASSOC)) {
            $values = [];
            foreach ($insertCols as $col) {
                $val = $row[$col] ?? null;
                $values[] = $this->formatSqlValue($val, $insertColTypes[$col] ?? 'text');
            }

            // For scw_vehicles: choose conflict clause based on whether uuid is NULL
            $rowUpdateClause = $updateClause;
            if ($useDualConflict && $row['uuid'] === null) {
                $rowUpdateClause = $shipmatrixUpdateClause;
            }

            fwrite($fh, sprintf(
                'INSERT INTO "%s" (%s) VALUES (%s)%s;' . "\n",
                $table,
                $quotedInsertCols,
                implode(', ', $values),
                $rowUpdateClause
            ));
        }
        $dataStmt->closeCursor();

        fwrite($fh, "COMMIT;\n");
        fclose($fh);

        return $tmpFile;
    }

    /**
     * Build the SQL script for deduplicating scw_vehicles in a target DB.
     *
     * When the star-citizen.wiki API changes a vehicle's UUID, the
     * propagation upsert (ON CONFLICT (uuid)) inserts a NEW row instead of
     * updating the existing one (which has the old UUID). This leaves
     * duplicate rows by name.
     *
     * This script:
     *   1. Stub cleanup — deletes ship-matrix stub rows (uuid IS NULL) that
     *      duplicate a real row (uuid IS NOT NULL) by name. Stubs that have
     *      FK references in users_vehicles or vehicle_loadouts are skipped
     *      (left in place for a separate data fix) to avoid FK violations.
     *   2. Identifies duplicate groups (same name, multiple non-null uuids)
     *   3. For each group, picks the keeper (most ports in raw_json->'ports')
     *   4. Redirects users_vehicles.vehicle FK references to the keeper
     *   5. Redirects vehicle_loadouts.vehicle_id FK references to the keeper
     *      (deleting conflicting loadouts that would violate the UNIQUE
     *      (vehicle_id, user_id, name) constraint first)
     *   6. Deletes the non-keeper (victim) rows from scw_vehicles
     *
     * The users_vehicles and vehicle_loadouts operations are guarded by
     * DO $$ ... $$ blocks that check information_schema.tables first, so the
     * script is safe to run even on DBs where those tables don't exist yet.
     *
     * @return string A complete BEGIN; ... COMMIT; SQL script
     */
    private function buildVehicleDedupSql(): string
    {
        return <<<'SQL'
BEGIN;

-- -----------------------------------------------------------------------
-- Pass 1: stub cleanup — delete ship-matrix stub rows (uuid IS NULL) that
-- duplicate a real row (uuid IS NOT NULL) by name. Stubs that have FK
-- references in users_vehicles or vehicle_loadouts are skipped (left in
-- place) to avoid FK violation errors. The DELETE is guarded by table
-- existence checks so it is safe on DBs where those tables don't exist yet.
-- -----------------------------------------------------------------------
DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = 'users_vehicles'
    ) AND EXISTS (
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = 'vehicle_loadouts'
    ) THEN
        DELETE FROM scw_vehicles sv
        WHERE sv.uuid IS NULL
          AND sv.name IN (
              SELECT name FROM scw_vehicles WHERE uuid IS NOT NULL GROUP BY name
          )
          AND NOT EXISTS (
              SELECT 1 FROM users_vehicles uv WHERE uv.vehicle = sv.id
          )
          AND NOT EXISTS (
              SELECT 1 FROM vehicle_loadouts vl WHERE vl.vehicle_id = sv.id
          );
    ELSIF EXISTS (
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = 'users_vehicles'
    ) THEN
        DELETE FROM scw_vehicles sv
        WHERE sv.uuid IS NULL
          AND sv.name IN (
              SELECT name FROM scw_vehicles WHERE uuid IS NOT NULL GROUP BY name
          )
          AND NOT EXISTS (
              SELECT 1 FROM users_vehicles uv WHERE uv.vehicle = sv.id
          );
    ELSIF EXISTS (
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = 'vehicle_loadouts'
    ) THEN
        DELETE FROM scw_vehicles sv
        WHERE sv.uuid IS NULL
          AND sv.name IN (
              SELECT name FROM scw_vehicles WHERE uuid IS NOT NULL GROUP BY name
          )
          AND NOT EXISTS (
              SELECT 1 FROM vehicle_loadouts vl WHERE vl.vehicle_id = sv.id
          );
    ELSE
        DELETE FROM scw_vehicles sv
        WHERE sv.uuid IS NULL
          AND sv.name IN (
              SELECT name FROM scw_vehicles WHERE uuid IS NOT NULL GROUP BY name
          );
    END IF;
END $$;

DROP TABLE IF EXISTS _scw_dedup_keepers;
DROP TABLE IF EXISTS _scw_dedup_victims;

CREATE TEMP TABLE _scw_dedup_keepers AS
SELECT id, name FROM (
    SELECT id, name,
        ROW_NUMBER() OVER (
            PARTITION BY name
            ORDER BY jsonb_array_length(COALESCE(raw_json->'ports', '[]'::jsonb)) DESC, id ASC
        ) AS rn
    FROM scw_vehicles
    WHERE uuid IS NOT NULL
) ranked WHERE rn = 1;

CREATE TEMP TABLE _scw_dedup_victims AS
SELECT id, name FROM (
    SELECT id, name,
        ROW_NUMBER() OVER (
            PARTITION BY name
            ORDER BY jsonb_array_length(COALESCE(raw_json->'ports', '[]'::jsonb)) DESC, id ASC
        ) AS rn
    FROM scw_vehicles
    WHERE uuid IS NOT NULL
) ranked WHERE rn > 1;

-- Redirect users_vehicles.vehicle references from victims to keepers
DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = 'users_vehicles'
    ) THEN
        UPDATE users_vehicles uv
        SET vehicle = k.id
        FROM _scw_dedup_victims v
        JOIN _scw_dedup_keepers k ON k.name = v.name
        WHERE uv.vehicle = v.id;
    END IF;
END $$;

-- Redirect vehicle_loadouts.vehicle_id references from victims to keepers
DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = 'vehicle_loadouts'
    ) THEN
        -- Delete conflicting loadouts first: if the keeper already has a
        -- loadout with the same (user_id, name), the victim's loadout would
        -- violate the UNIQUE (vehicle_id, user_id, name) constraint after
        -- redirect. Delete the victim's copy (keeper's wins).
        DELETE FROM vehicle_loadouts vl
        USING _scw_dedup_victims v
        JOIN _scw_dedup_keepers k ON k.name = v.name
        WHERE vl.vehicle_id = v.id
        AND EXISTS (
            SELECT 1 FROM vehicle_loadouts vl2
            WHERE vl2.vehicle_id = k.id
              AND vl2.user_id = vl.user_id
              AND vl2.name = vl.name
        );

        -- Redirect remaining loadouts from victims to keepers
        UPDATE vehicle_loadouts vl
        SET vehicle_id = k.id
        FROM _scw_dedup_victims v
        JOIN _scw_dedup_keepers k ON k.name = v.name
        WHERE vl.vehicle_id = v.id;
    END IF;
END $$;

-- Delete victim rows from scw_vehicles
DELETE FROM scw_vehicles
WHERE id IN (SELECT id FROM _scw_dedup_victims);

DROP TABLE _scw_dedup_keepers;
DROP TABLE _scw_dedup_victims;

COMMIT;
SQL;
    }

    /**
     * Deduplicate scw_vehicles in a target database via a direct PDO connection.
     *
     * Wrapper around {@see buildVehicleDedupSql()} that executes the dedup
     * SQL against the given PDO connection. Used by
     * {@see propagateToDirectDb()} for the dev site (non-container) case.
     *
     * @param PDO $targetDb A PDO connection to the target database
     */
    private function deduplicateVehiclesInTarget(PDO $targetDb): void
    {
        $targetDb->exec($this->buildVehicleDedupSql());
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
    private function dockerExecPsql(string $containerName, string $dbName, string $sqlOrFilePath, bool $isFilePath = false): array
    {
        if ($isFilePath) {
            $tmpFile = $sqlOrFilePath;
        } else {
            $tmpFile = tempnam(sys_get_temp_dir(), 'scw_sync_');
            if ($tmpFile === false) {
                return ['success' => false, 'output' => 'Failed to create temp file', 'exit_code' => -1];
            }

            $bytesWritten = file_put_contents($tmpFile, $sqlOrFilePath);
            if ($bytesWritten === false) {
                @unlink($tmpFile);
                return ['success' => false, 'output' => 'Failed to write SQL to temp file', 'exit_code' => -1];
            }
        }

        $remotePath = '/tmp/' . basename($tmpFile) . '.sql';

        $copyCmd = sprintf(
            'sudo docker cp %s %s:%s 2>&1',
            escapeshellarg($tmpFile),
            escapeshellarg($containerName),
            escapeshellarg($remotePath)
        );
        $copyResult = $this->executeCommand($copyCmd);

        // Only unlink if we created the temp file (not a caller-provided file path)
        if (!$isFilePath) {
            @unlink($tmpFile);
        }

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