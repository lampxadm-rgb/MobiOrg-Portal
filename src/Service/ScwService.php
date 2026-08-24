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

    /**
     * Item types to fetch from the SCW API (filter[type] parameter).
     *
     * Only these types are downloaded and stored in scw_items. All other
     * types (doors, HUDs, special objects, ship plating, etc.) are excluded
     * at the API level to drastically reduce the number of rows fetched,
     * stored, and propagated to containers.
     *
     * FPS armor is covered by the Char_Armor_* types (Helmet, Backpack,
     * Undersuit, Arms, Legs, Torso) — NOT by 'Armor' which is ship armor.
     *
     * After a filtered sync, stale rows from previous unfiltered syncs are
     * cleaned up via DELETE FROM scw_items WHERE type IS NOT NULL AND
     * type NOT IN (this list).
     */
    private const ITEM_FILTER_TYPES = [
        'ExternalFuelTank',
        'Missile',
        'QuantumDrive',
        'Char_Armor_Helmet',
        'Char_Armor_Backpack',
        'WeaponAttachment',
        //'WeaponDefensive',
        'Battery',
        'Cooler',
        //'Turret',
        'EMP',
        'Gadget',
        'Char_Armor_Undersuit',
        'Radar',
        'Bomb',
        'Paints',
        'JumpDrive',
        'InventoryContainer',
        'Char_Armor_Arms',
        'Grenade',
        'Char_Clothing_Hands',
        'Char_Clothing_Feet',
        'Char_Clothing_Legs',
        'Char_Clothing_Torso_1',
        'Char_Clothing_Torso_0',
        'Char_Accessory_Eyes',
        'Char_Armor_Legs',
        'Currency',
        'WeaponGun',
        'TowingBeam',
        'Misc',
        'WeaponMining',
        'MobiGlas',
        'WeaponPersonal',
        'QuantumInterdictionGenerator',
        'Char_Armor_Torso',
        'Shield',
        'Container',
        'RemovableChip',
        'Char_Clothing_Hat',
        'LifeSupportGenerator',
        'PowerPlant',
        'Crafter',
        'SyntheticMaterials',
    ];

    /**
     * Amenity UUIDs to filter locations by at the SCW API level (filter[amenity] parameter).
     *
     * Only locations that have at least one of these amenities are downloaded
     * and stored in scw_locations. This drastically reduces the number of rows
     * from ~1968 (all locations including celestial bodies and useless outposts)
     * to ~273 (locations with meaningful gameplay amenities: hangars, landing
     * pads, commodity trading, docking, garages, clinics, hospitals, refineries,
     * vehicle services, rent vehicles).
     *
     * The amenity names (verified from API detail pages) are:
     *   Clinic, Commodity Trading - Freight Elevator, Docking, Garage,
     *   Hangar L, Hangar XL, Hospital, Landing Pad L, Landing Pad M,
     *   Landing Pad S, Landing Pad XL, Commodity Trading - Loading Dock,
     *   Refinery, Rent Vehicles, Vehicle Services.
     *
     * After a filtered sync, stale rows from previous unfiltered syncs are
     * cleaned up via cleanupLocations() — deletes locations with empty
     * amenities (not in the filtered set) or PLACEHOLDER/UNINITIALIZED names.
     */
    private const LOCATION_FILTER_AMENITIES = [
        'e7534915-ab67-4f62-9599-ca139a4eb60a', // Clinic
        'a783bfb9-0f0a-491f-864b-945a49ef5da4', // Commodity Trading - Freight Elevator
        '1fe6d52d-6c5d-4eb8-b620-3a6ab6477935', // Docking
        '10c8aba4-80f7-43bd-a1f6-3396f60394df', // Garage
        'e9192fcd-d722-4599-b057-6e9aa5ed8fc1', // Hangar L
        '610a2197-c2ba-4128-ada3-77390f41c48d', // Hangar XL
        '9dfc785e-cb15-4e2e-87e3-8d17b825a828', // Hospital
        '7a788ad2-57be-464b-80f8-60a803868bba', // Landing Pad L
        '56d20b90-2e44-4cca-ac14-9f537f7d285e', // Landing Pad M
        '76438648-b697-4f2c-a5dd-a3efe0f3b64a', // Landing Pad S
        '08dfe0cc-f52b-4922-bded-5b33e017b5ac', // Landing Pad XL
        '02905cad-b6ef-4e1d-a996-291647200f42', // Commodity Trading - Loading Dock
        '7618a59c-75f4-4f63-9c51-d39c3cc58a75', // Refinery
        '2131b0aa-9e7f-42f0-9970-02a290366679', // Rent Vehicles
        '1178cca7-dd66-4b9d-a22f-5515710a5f9e', // Vehicle Services
    ];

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
            'filter_types' => true, // append filter[type]=ITEM_FILTER_TYPES to URL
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
            'filter_amenities' => true, // append filter[amenity]=LOCATION_FILTER_AMENITIES to URL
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

        // Build the query string for the API request.
        // For the items endpoint, append filter[type]=... to reduce the
        // number of rows fetched from the SCW API.
        $queryString = 'page[number]=' . '%d' . '&page[size]=' . self::PAGE_SIZE;
        if (!empty($config['filter_types'])) {
            $queryString .= '&filter[type]=' . implode(',', self::ITEM_FILTER_TYPES);
        }
        if (!empty($config['filter_amenities'])) {
            $queryString .= '&filter[amenity]=' . implode(',', self::LOCATION_FILTER_AMENITIES);
        }

        if (!empty($config['paginate'])) {
            $page = 1;
            do {
                $url = self::API_BASE . $config['path'] . '?' . sprintf($queryString, $page);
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

        // After syncing items with a type filter, delete stale rows from
        // previous unfiltered syncs that are no longer in the filtered set.
        // The upsert only adds/updates — it never removes rows, so types
        // excluded by the filter would persist forever without this cleanup.
        if ($endpointKey === 'items' && !empty($config['filter_types'])) {
            $deleted = $this->cleanupStaleItems($this->scwDb);
            if ($deleted > 0) {
                error_log(sprintf(
                    '[SCW] Cleaned %d stale item rows (types not in filter list) from portal scw_db',
                    $deleted
                ));
            }

            // Remove non-game items: world objects with required_tags=["NOPE"],
            // placeholder items with mass=0.
            $nonGameDeleted = $this->cleanupNonGameItems($this->scwDb);
            if ($nonGameDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Cleaned %d non-game item rows (NOPE tags, mass=0) from portal scw_db',
                    $nonGameDeleted
                ));
            }

            // Deduplicate items by name: the SCW API returns multiple rows for
            // the same display name (color/skin variants, module configs). Keep
            // the row with the most data and redirect assets.reference_id FKs.
            $itemDedupDeleted = $this->dedupItemsByName($this->scwDb);
            if ($itemDedupDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Deduplicated %d item rows by name from portal scw_db',
                    $itemDedupDeleted
                ));
            }
        }

        // After syncing commodities, clean up placeholder/non-tradeable entries
        // and deduplicate by name. The commodities endpoint has no API-level
        // filter — all ~206 rows are fetched. We remove only:
        //   1. Placeholder commodities (description = '<= PLACEHOLDER =>')
        //   2. Non-tradeable commodities (box_sizes_scu = [])
        // Then deduplicate by name (keep the row with the most data in raw_json).
        // All commodity groups are kept — ProcessedGoods, Food, Vice, etc. are
        // legitimate Star Citizen trade goods (Maze, Altruciatoxin, RMC, etc.).
        if ($endpointKey === 'commodities') {
            $commDeleted = $this->cleanupCommodities($this->scwDb);
            if ($commDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Cleaned %d non-game commodity rows (placeholders, non-tradeable) from portal scw_db',
                    $commDeleted
                ));
            }

            $dedupDeleted = $this->dedupCommoditiesByName($this->scwDb);
            if ($dedupDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Deduplicated %d commodity rows by name from portal scw_db',
                    $dedupDeleted
                ));
            }

            // Cross-ref: remove Misc-type items that share a name with a
            // commodity (Janalite, Aphorite, Altruciatoxin, etc.). The commodity
            // representation is canonical for the asset dropdown. Must run
            // AFTER commodity cleanup/dedup so the commodity table is clean.
            $crossRefDeleted = $this->cleanupNonGameItems($this->scwDb);
            if ($crossRefDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Removed %d Misc items with commodity counterpart from portal scw_db',
                    $crossRefDeleted
                ));
            }
        }

        return ['imported' => $imported, 'message' => sprintf(trans('admin_scw.import_success'), $imported)];
    }

    /**
     * Sync amenities for landable locations by fetching individual detail pages.
     *
     * The list endpoint (/api/locations) returns amenities: [] for all locations.
     * Amenities are only available on the detail endpoint (/api/locations/{slug}).
     * This method fetches detail pages for ALL locations in scw_locations.
     *
     * Since the locations endpoint is now filtered at the API level by
     * filter[amenity]=LOCATION_FILTER_AMENITIES, only ~273 locations with
     * relevant amenities are synced — fetching detail pages for all of them
     * is fast (~273 HTTP requests vs the old ~50 for landable types only).
     * This ensures outposts with landing pads / commodity trading get their
     * amenities populated, which was previously broken (outposts were skipped).
     *
     * @return array{updated: int, message: string}
     */
    public function syncLocationAmenities(): array
    {
        // Fetch detail pages for ALL locations in scw_locations.
        // Previously only LandingZone/Manmade/Manmade_VisibleOnInteraction were
        // fetched (~50), skipping outposts. Now that the list endpoint is
        // amenity-filtered (~273 total), we fetch all — this populates amenities
        // for outposts that have landing pads / commodity trading terminals.
        $stmt = $this->scwDb->query(
            "SELECT uuid, slug FROM scw_locations ORDER BY name"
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
     *      The stub is always inferior. Stubs with unique names (no real
     *      counterpart) are kept — they may be the only source for that
     *      vehicle.
     *   2. UUID dedup — for rows where uuid IS NOT NULL with the same name,
     *      keep the one with the lowest id (ports are no longer stored in
     *      raw_json after the detail-fetch optimization; the real-API row is
     *      inherently preferred since all remaining rows have a uuid).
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

        // Pass 2: dedup rows where uuid IS NOT NULL — keep the real API row
        // (uuid IS NOT NULL) over a stub, tie-break by lowest id. This mirrors
        // the container-side UserVehicleService::getAllVehicles() tiebreaker.
        // The old `jsonb_array_length(raw_json->'ports')` tiebreaker is gone —
        // ports are no longer fetched/stored (raw_json slimmed for perf).
        $sql = "WITH ranked AS (
                    SELECT id, ROW_NUMBER() OVER (
                        PARTITION BY name
                        ORDER BY (uuid IS NOT NULL) DESC, id ASC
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

        // Clean up stale/junk locations AFTER syncLocationAmenities().
        // The amenity-filtered list sync + detail-fetch populates amenities for
        // all ~273 relevant locations. This cleanup deletes:
        //   1. Locations with PLACEHOLDER/UNINITIALIZED names (junk from API)
        //   2. Locations with empty amenities (stale from old unfiltered syncs
        //      or failed detail fetches)
        // Must run AFTER the detail-fetch so only genuinely empty locations
        // are deleted, not ones that just haven't been detail-fetched yet.
        try {
            $locDeleted = $this->cleanupLocations($this->scwDb);
            if ($locDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Cleaned %d stale location rows (empty amenities / placeholders) from portal scw_db',
                    $locDeleted
                ));
            }
        } catch (Exception $e) {
            $results['location_cleanup'] = [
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

        // Strip the heavy `ports` and `components` arrays before storing
        // raw_json. The per-vehicle detail fetch (which populated full ports
        // with sub-ports + equipped item stats) was removed for performance —
        // no app code reads ports/components for loadouts (loadouts now use an
        // Erkul.games URL link). The `loaner` array and all other lightweight
        // fields are kept. This shrinks the TOAST payload from ~68 KB to a few
        // hundred bytes per row.
        unset($item['ports'], $item['components']);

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
                // Skip placeholder/uninitialized locations (junk entries from the SCW API)
                if (str_contains($row['name'], 'PLACEHOLDER')
                    || str_contains($row['name'], 'UNINITIALIZED')
                ) {
                    return null;
                }
                $row['slug'] = $item['slug'] ?? null;
                // SCW API uses nested objects: type.name, parent.name, parent.type_name
                $row['type_name'] = $item['type']['name'] ?? null;
                $row['classification'] = $item['type']['classification'] ?? null;
                // Some Pyro locations have parent.name = '<= UNINITIALIZED =>' — null it out
                $parentName = $item['parent']['name'] ?? null;
                $parentType = $item['parent']['type_name'] ?? null;
                if ($parentName !== null
                    && (str_contains($parentName, 'UNINITIALIZED')
                        || str_contains($parentName, 'PLACEHOLDER'))
                ) {
                    $parentName = null;
                    $parentType = null;
                }
                $row['parent_name'] = $parentName;
                $row['parent_type'] = $parentType;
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
            // Strip heavy arrays not needed by the app (mirrors mapApiItem).
            // Ship-matrix stubs generally lack ports/components, but strip
            // defensively in case the API ever includes them.
            'raw_json'          => json_encode(
                (static function () use ($item) {
                    unset($item['ports'], $item['components']);
                    return $item;
                })(),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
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
        // duplicate rows by name. The dedup keeps the real API row (uuid IS
        // NOT NULL, tie-break by lowest id) and redirects users_vehicles +
        // vehicle_loadouts FK references to the keeper before deleting the
        // victims.
        try {
            $dedupSql = $this->buildVehicleDedupSql();
            $dedupResult = $this->dockerExecPsql($containerName, $dbName, $dedupSql);
            if (!$dedupResult['success'] && $dedupResult['output'] !== '') {
                $errors[] = 'dedup_vehicles: ' . $dedupResult['output'];
            }
        } catch (Exception $e) {
            $errors[] = 'dedup_vehicles: ' . $e->getMessage();
        }

        // Clean up stale scw_items rows from previous unfiltered syncs.
        // The upsert propagation only adds/updates — it never removes rows,
        // so types excluded by the API filter would persist in the container
        // DB without this cleanup.
        try {
            $cleanupSql = $this->buildStaleItemsCleanupSql();
            $cleanupResult = $this->dockerExecPsql($containerName, $dbName, $cleanupSql);
            if (!$cleanupResult['success'] && $cleanupResult['output'] !== '') {
                $errors[] = 'cleanup_items: ' . $cleanupResult['output'];
            }
        } catch (Exception $e) {
            $errors[] = 'cleanup_items: ' . $e->getMessage();
        }

        // Remove non-game items: world objects with required_tags=["NOPE"],
        // placeholder items with mass=0.
        try {
            $nonGameSql = $this->buildNonGameItemsCleanupSql();
            $nonGameResult = $this->dockerExecPsql($containerName, $dbName, $nonGameSql);
            if (!$nonGameResult['success'] && $nonGameResult['output'] !== '') {
                $errors[] = 'cleanup_non_game_items: ' . $nonGameResult['output'];
            }
        } catch (Exception $e) {
            $errors[] = 'cleanup_non_game_items: ' . $e->getMessage();
        }

        // Deduplicate items by name: collapse color/skin variants, module configs.
        // Redirects assets.reference_id FKs to the keeper before deleting victims.
        try {
            $itemDedupSql = $this->buildItemDedupSql();
            $itemDedupResult = $this->dockerExecPsql($containerName, $dbName, $itemDedupSql);
            if (!$itemDedupResult['success'] && $itemDedupResult['output'] !== '') {
                $errors[] = 'dedup_items: ' . $itemDedupResult['output'];
            }
        } catch (Exception $e) {
            $errors[] = 'dedup_items: ' . $e->getMessage();
        }

        // Clean up placeholder/non-tradeable commodities.
        try {
            $commSql = $this->buildCommodityCleanupSql();
            $commResult = $this->dockerExecPsql($containerName, $dbName, $commSql);
            if (!$commResult['success'] && $commResult['output'] !== '') {
                $errors[] = 'cleanup_commodities: ' . $commResult['output'];
            }
        } catch (Exception $e) {
            $errors[] = 'cleanup_commodities: ' . $e->getMessage();
        }

        // Deduplicate commodities by name (keep the row with the most data).
        try {
            $commDedupSql = $this->buildCommodityDedupSql();
            $commDedupResult = $this->dockerExecPsql($containerName, $dbName, $commDedupSql);
            if (!$commDedupResult['success'] && $commDedupResult['output'] !== '') {
                $errors[] = 'dedup_commodities: ' . $commDedupResult['output'];
            }
        } catch (Exception $e) {
            $errors[] = 'dedup_commodities: ' . $e->getMessage();
        }

        // Cross-ref: remove Misc-type items that share a name with a commodity.
        // Must run AFTER commodity cleanup/dedup so the commodity table is clean.
        try {
            $crossRefSql = $this->buildNonGameItemsCleanupSql();
            $crossRefResult = $this->dockerExecPsql($containerName, $dbName, $crossRefSql);
            if (!$crossRefResult['success'] && $crossRefResult['output'] !== '') {
                $errors[] = 'cross_ref_items_commodities: ' . $crossRefResult['output'];
            }
        } catch (Exception $e) {
            $errors[] = 'cross_ref_items_commodities: ' . $e->getMessage();
        }

        // Clean up stale/junk locations from previous unfiltered syncs.
        // The upsert propagation only adds/updates — it never removes rows,
        // so old locations (celestial bodies, useless outposts, placeholders)
        // from before the amenity-filter was added would persist in the
        // container DB without this cleanup. Same pattern as item/commodity
        // cleanup above.
        try {
            $locCleanupSql = $this->buildLocationsCleanupSql();
            $locCleanupResult = $this->dockerExecPsql($containerName, $dbName, $locCleanupSql);
            if (!$locCleanupResult['success'] && $locCleanupResult['output'] !== '') {
                $errors[] = 'cleanup_locations: ' . $locCleanupResult['output'];
            }
        } catch (Exception $e) {
            $errors[] = 'cleanup_locations: ' . $e->getMessage();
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
                // Rollback any aborted transaction to prevent cascade 25P02
                // errors on subsequent tables sharing this PDO connection.
                try {
                    $targetDb->rollback();
                } catch (\Throwable $rbErr) {
                    // Ignore rollback errors — connection may not be in a transaction
                }
                $errors[] = "{$table}: " . $e->getMessage();
            }
        }

        // Deduplicate scw_vehicles in the target DB: when the SCW API
        // changes a vehicle's UUID, the propagation inserts a new row (new
        // UUID) instead of updating the old one (old UUID). This leaves
        // duplicate rows by name. The dedup keeps the real API row (uuid IS
        // NOT NULL, tie-break by lowest id) and redirects users_vehicles +
        // vehicle_loadouts FK references to the keeper before deleting the
        // victims.
        try {
            $this->deduplicateVehiclesInTarget($targetDb);
        } catch (\Throwable $e) {
            $errors[] = 'dedup_vehicles: ' . $e->getMessage();
        }

        // Clean up stale scw_items rows from previous unfiltered syncs.
        // Same rationale as propagateToContainer() — the upsert never
        // removes rows, so old types must be explicitly deleted.
        try {
            $deleted = $this->cleanupStaleItems($targetDb);
            if ($deleted > 0) {
                error_log(sprintf(
                    '[SCW] Cleaned %d stale item rows from %s database',
                    $deleted,
                    $label
                ));
            }
        } catch (\Throwable $e) {
            $errors[] = 'cleanup_items: ' . $e->getMessage();
        }

        // Remove non-game items: world objects with required_tags=["NOPE"],
        // placeholder items with mass=0.
        try {
            $nonGameDeleted = $this->cleanupNonGameItems($targetDb);
            if ($nonGameDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Cleaned %d non-game item rows from %s database',
                    $nonGameDeleted,
                    $label
                ));
            }
        } catch (\Throwable $e) {
            $errors[] = 'cleanup_non_game_items: ' . $e->getMessage();
        }

        // Deduplicate items by name: collapse color/skin variants, module configs.
        // Redirects assets.reference_id FKs to the keeper before deleting victims.
        try {
            $itemDedupDeleted = $this->dedupItemsByName($targetDb);
            if ($itemDedupDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Deduplicated %d item rows by name from %s database',
                    $itemDedupDeleted,
                    $label
                ));
            }
        } catch (\Throwable $e) {
            $errors[] = 'dedup_items: ' . $e->getMessage();
        }

        // Clean up placeholder/non-tradeable commodities.
        try {
            $commDeleted = $this->cleanupCommodities($targetDb);
            if ($commDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Cleaned %d non-game commodity rows from %s database',
                    $commDeleted,
                    $label
                ));
            }
        } catch (\Throwable $e) {
            $errors[] = 'cleanup_commodities: ' . $e->getMessage();
        }

        // Deduplicate commodities by name (keep the row with the most data).
        try {
            $commDedupDeleted = $this->dedupCommoditiesByName($targetDb);
            if ($commDedupDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Deduplicated %d commodity rows by name from %s database',
                    $commDedupDeleted,
                    $label
                ));
            }
        } catch (\Throwable $e) {
            $errors[] = 'dedup_commodities: ' . $e->getMessage();
        }

        // Cross-ref: remove Misc-type items that share a name with a commodity.
        // Must run AFTER commodity cleanup/dedup so the commodity table is clean.
        try {
            $crossRefDeleted = $this->cleanupNonGameItems($targetDb);
            if ($crossRefDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Removed %d Misc items with commodity counterpart from %s database',
                    $crossRefDeleted,
                    $label
                ));
            }
        } catch (\Throwable $e) {
            $errors[] = 'cross_ref_items_commodities: ' . $e->getMessage();
        }

        // Clean up stale/junk locations from previous unfiltered syncs.
        // Same rationale as propagateToContainer() — the upsert never
        // removes rows, so old locations must be explicitly deleted.
        try {
            $locDeleted = $this->cleanupLocations($targetDb);
            if ($locDeleted > 0) {
                error_log(sprintf(
                    '[SCW] Cleaned %d stale location rows from %s database',
                    $locDeleted,
                    $label
                ));
            }
        } catch (\Throwable $e) {
            $errors[] = 'cleanup_locations: ' . $e->getMessage();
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
        //
        // Stubs without FK references are deleted directly. Stubs WITH FK
        // references (users_vehicles or vehicle_loadouts) cannot be deleted
        // without violating the FK — instead, their shipmatrix_id is set to
        // NULL so the unique constraint (scw_vehicles_shipmatrix_id_key) is
        // not violated when the real row (same shipmatrix_id, non-null uuid)
        // is inserted. The dedup script (run after propagation) handles FK
        // redirection and eventual stub deletion.
        if ($useDualConflict) {
            $stubStmt = $this->scwDb->prepare(
                "SELECT shipmatrix_id, uuid FROM \"$table\" WHERE uuid IS NOT NULL AND shipmatrix_id IS NOT NULL"
            );
            $stubStmt->execute();
            while ($stubRow = $stubStmt->fetch(PDO::FETCH_ASSOC)) {
                $smId = $this->formatSqlValue($stubRow['shipmatrix_id'], 'integer');
                $uuid = $this->formatSqlValue($stubRow['uuid'], 'uuid');
                // Delete stubs without FK references
                fwrite($fh, sprintf(
                    'DELETE FROM "%s" WHERE "shipmatrix_id" = %s AND "uuid" IS DISTINCT FROM %s'
                    . ' AND NOT EXISTS (SELECT 1 FROM users_vehicles uv WHERE uv.vehicle = "%1$s".id)'
                    . ' AND NOT EXISTS (SELECT 1 FROM vehicle_loadouts vl WHERE vl.vehicle_id = "%1$s".id);' . "\n",
                    $table,
                    $smId,
                    $uuid
                ));
                // For stubs WITH FK references: null out shipmatrix_id to
                // avoid unique constraint violation when the real row inserts.
                fwrite($fh, sprintf(
                    'UPDATE "%s" SET "shipmatrix_id" = NULL WHERE "shipmatrix_id" = %s AND "uuid" IS DISTINCT FROM %s'
                    . ' AND (EXISTS (SELECT 1 FROM users_vehicles uv WHERE uv.vehicle = "%1$s".id)'
                    . ' OR EXISTS (SELECT 1 FROM vehicle_loadouts vl WHERE vl.vehicle_id = "%1$s".id));' . "\n",
                    $table,
                    $smId,
                    $uuid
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
     *   3. For each group, picks the keeper (real API row: uuid IS NOT NULL,
     *      tie-break by lowest id — ports are no longer stored in raw_json)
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
            ORDER BY (uuid IS NOT NULL) DESC, id ASC
        ) AS rn
    FROM scw_vehicles
    WHERE uuid IS NOT NULL
) ranked WHERE rn = 1;

CREATE TEMP TABLE _scw_dedup_victims AS
SELECT id, name FROM (
    SELECT id, name,
        ROW_NUMBER() OVER (
            PARTITION BY name
            ORDER BY (uuid IS NOT NULL) DESC, id ASC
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
     * Build the SQL DELETE statement for removing stale scw_items rows
     * whose type is not in the ITEM_FILTER_TYPES list.
     *
     * Rows with type = NULL are preserved (defensive — we don't want to
     * delete items with missing type data that might be legitimate).
     *
     * @return string SQL statement (DELETE FROM scw_items WHERE ...)
     */
    private function buildStaleItemsCleanupSql(): string
    {
        $placeholders = [];
        foreach (self::ITEM_FILTER_TYPES as $type) {
            $placeholders[] = $this->scwDb->quote($type);
        }
        $inList = implode(',', $placeholders);

        return "DELETE FROM scw_items WHERE type IS NOT NULL AND type NOT IN ({$inList});";
    }

    /**
     * Execute the stale scw_items cleanup against a PDO connection.
     *
     * Works with both the portal scw_db ($this->scwDb) and target databases
     * (container DBs via PDO, dev site via propagateToDirectDb).
     *
     * @param PDO $db Target database connection
     * @return int Number of rows deleted
     */
    private function cleanupStaleItems(PDO $db): int
    {
        $placeholders = [];
        foreach (self::ITEM_FILTER_TYPES as $type) {
            $placeholders[] = $db->quote($type);
        }
        $inList = implode(',', $placeholders);

        $stmt = $db->exec("DELETE FROM scw_items WHERE type IS NOT NULL AND type NOT IN ({$inList})");
        return $stmt !== false ? (int)$stmt : 0;
    }

    /**
     * Remove non-game items from scw_items that are not real player-usable
     * items. Three criteria:
     *
     *   1. `required_tags` contains `"NOPE"` — the SCW API uses this tag to
     *      mark items that should never be available to players (turrets,
     *      world-placement objects, encounter-specific variants).
     *      The field is stored in `raw_json` JSONB only — there is no
     *      dedicated column.
     *
     *   2. `mass = 0` — real Star Citizen items always have non-zero mass.
     *      Items with explicitly zero mass are placeholders or world objects
     *      that have no physical presence in the player inventory. Items with
     *      `mass = NULL` (missing data) are preserved — only `mass = 0` is
     *      deleted.
     *
     *   3. `shops = []` AND no player-usable classification — the SCW API
     *      never populates the shops array for world/mission items (Books,
     *      Datapads, CryoPods, vehicle modules like Turret, posters, plushies,
     *      ore pods, etc.). These items have either no classification at all
     *      (NULL or empty string) or `Ship.Container.Cargo` (vehicle mining
     *      pods and Cyclone modules parts that are not player-usable
     *   1. `required_tags` contains `"NOPE"` — the SCW API uses this tag to
     *      mark items that should never be available to players (turrets,
     *      world-placement objects, encounter-specific variants).
     *      The field is stored in `raw_json` JSONB only.
     *
     *   2. `mass = 0` — real Star Citizen items always have non-zero mass.
     *      Items with explicitly zero mass are placeholders or world objects.
     *      Items with `mass = NULL` (missing data) are preserved.
     *
     * Note: the previous v1 filter also removed items with `shops=[]` and
     * no `FPS.*`/`Ship.*` classification. This was too aggressive — it
     * removed legitimate carryable items (Altruciatoxin, mission rewards,
     * FPS consumables) that have `classification=NULL`. The broad
     * classification filter has been removed in favor of name-based
     * deduplication ({@see dedupItemsByName()}) which collapses duplicate
     * entries without removing legitimate unique items.
     *
     * Works on any PDO connection (portal scw_db or container DB).
     *
     * @param PDO $db Target database connection
     * @return int Total number of rows deleted
     */
    private function cleanupNonGameItems(PDO $db): int
    {
        $deleted = 0;

        // 1. Items with required_tags containing "NOPE" — non-player items.
        $stmt = $db->exec(
            'DELETE FROM scw_items WHERE raw_json->\'required_tags\' @> \'"NOPE"\'::jsonb'
        );
        if ($stmt !== false) {
            $deleted += (int)$stmt;
        }

        // 2. Items with mass = 0 — placeholder/world objects.
        $stmt = $db->exec('DELETE FROM scw_items WHERE mass = 0');
        if ($stmt !== false) {
            $deleted += (int)$stmt;
        }

        // 3. Misc-type items that are also commodities — harvestable/mineable
        //    raw materials (Janalite, Aphorite, Beradom, Altruciatoxin, etc.)
        //    exist in both scw_items and scw_commodities. The commodity
        //    representation is canonical for the asset dropdown. Only Misc-type
        //    items are removed here. The reverse cross-ref (removing commodities
        //    that share a name with non-Misc items like Ace Interceptor Helmet)
        //    is handled in cleanupCommodities().
        $stmt = $db->exec(
            'DELETE FROM scw_items WHERE type = \'Misc\' AND name IN (SELECT name FROM scw_commodities)'
        );
        if ($stmt !== false) {
            $deleted += (int)$stmt;
        }

        return $deleted;
    }

    /**
     * Build the SQL script for removing non-game items from a target DB.
     *
     * Returns the same DELETE statements as {@see cleanupNonGameItems()} but
     * as a SQL string for `dockerExecPsql()` (container propagation).
     *
     * @return string A BEGIN; ... COMMIT; SQL script
     */
    private function buildNonGameItemsCleanupSql(): string
    {
        return <<<'SQL'
BEGIN;

-- Remove items with required_tags containing "NOPE" (non-player items:
-- turrets, world objects, encounter-specific variants).
DELETE FROM scw_items WHERE raw_json->'required_tags' @> '"NOPE"'::jsonb;

-- Remove items with mass = 0 (placeholder/world objects).
-- Real items always have non-zero mass. Items with mass = NULL are preserved.
DELETE FROM scw_items WHERE mass = 0;

-- Remove Misc-type items that share a name with a commodity.
-- These are harvestable/mineable raw materials (Janalite, Aphorite, etc.)
-- that exist in both tables — the commodity representation is canonical.
-- Only Misc-type items are removed here. The reverse cross-ref (removing
-- commodities that share a name with non-Misc items) is handled in
-- buildCommodityCleanupSql().
DELETE FROM scw_items WHERE type = 'Misc' AND name IN (SELECT name FROM scw_commodities);

COMMIT;
SQL;
    }

    /**
     * Remove non-real/non-tradeable commodities from scw_commodities.
     *
     * Three cleanup steps:
     *
     *   1. Placeholders — commodities with description = '<= PLACEHOLDER =>'.
     *      These are stub entries from the SCW API with no real data.
     *
     *   2. Non-tradeable — commodities with `box_sizes_scu = []` (empty
     *      array in raw_json). These are not yet tradeable at cargo terminals.
     *
     *   3. Reverse cross-ref — commodities whose name exists in scw_items
     *      (after Misc-type item duplicates have been removed). These are
     *      commodities that share a name with non-Misc game equipment (e.g.
     *      "Ace Interceptor Helmet" = helmet item, "Mercury" = ship Cooler).
     *      The item representation is canonical for equipment. MUST run
     *      AFTER cleanupNonGameItems (which removes the Misc item duplicates).
     *
     * Note: the previous v1 filter also removed commodities not in the
     * COMMODITY_ALLOWED_GROUPS list (keeping only Metal/Mineral/Gas/etc.)
     * and commodities whose name also existed in scw_items. Both filters
     * were too aggressive — they removed legitimate Star Citizen trade
     * goods like Maze (Vice), Altruciatoxin (ProcessedGoods/Vice),
     * Recycled Material Composite (ProcessedGoods), and Construction
     * Materials (ProcessedGoods). All commodity groups are now kept.
     *
     * Works on any PDO connection (portal scw_db or container DB).
     *
     * @param PDO $db Target database connection
     * @return int Total number of rows deleted
     */
    private function cleanupCommodities(PDO $db): int
    {
        $deleted = 0;

        // 1. Placeholders — stub commodities with placeholder description.
        $stmt = $db->exec("DELETE FROM scw_commodities WHERE description = '<= PLACEHOLDER =>'");
        if ($stmt !== false) {
            $deleted += (int)$stmt;
        }

        // 2. Non-tradeable — commodities with empty box_sizes_scu.
        $stmt = $db->exec("DELETE FROM scw_commodities WHERE raw_json->'box_sizes_scu' = '[]'::jsonb");
        if ($stmt !== false) {
            $deleted += (int)$stmt;
        }

        // 3. Reverse cross-ref — remove commodities whose name exists in
        //    scw_items as FPS equipment (Char_Armor_*, Char_Clothing_*,
        //    WeaponPersonal). These are commodities that duplicate FPS gear
        //    (e.g. "Ace Interceptor Helmet" = Char_Armor_Helmet item). The
        //    item representation is canonical for FPS equipment.
        //
        //    Ship components (Cooler, Shield, etc.) that share a name with a
        //    commodity (e.g. "Mercury" Cooler vs Mercury metal) are legitimate
        //    homonymies — the commodity is preserved.
        //
        //    MUST run AFTER cleanupNonGameItems (which removes the Misc item
        //    duplicates, leaving only non-Misc items in scw_items).
        $stmt = $db->exec(
            'DELETE FROM scw_commodities WHERE name IN (' .
            '    SELECT name FROM scw_items WHERE type IN (' .
            '        \'Char_Armor_Helmet\', \'Char_Armor_Backpack\', \'Char_Armor_Undersuit\',' .
            '        \'Char_Armor_Arms\', \'Char_Armor_Legs\', \'Char_Armor_Torso\',' .
            '        \'Char_Clothing_Hands\', \'Char_Clothing_Feet\', \'Char_Clothing_Legs\',' .
            '        \'Char_Clothing_Torso_1\', \'Char_Clothing_Torso_0\', \'Char_Clothing_Hat\',' .
            '        \'Char_Accessory_Eyes\', \'WeaponPersonal\'' .
            '    )' .
            ')'
        );
        if ($stmt !== false) {
            $deleted += (int)$stmt;
        }

        return $deleted;
    }

    /**
     * Build the SQL script for cleaning up non-real commodities in a target DB.
     *
     * Returns the same DELETE statements as {@see cleanupCommodities()} but
     * as a SQL string for `dockerExecPsql()` (container propagation).
     *
     * @return string A BEGIN; ... COMMIT; SQL script
     */
    private function buildCommodityCleanupSql(): string
    {
        return <<<'SQL'
BEGIN;

-- 1. Remove placeholder commodities (stub entries with no real data).
DELETE FROM scw_commodities WHERE description = '<= PLACEHOLDER =>';

-- 2. Remove non-tradeable commodities (empty box_sizes_scu = not yet tradeable).
DELETE FROM scw_commodities WHERE raw_json->'box_sizes_scu' = '[]'::jsonb;

-- 3. Reverse cross-ref: remove commodities that share a name with an
-- FPS equipment item in scw_items (Char_Armor_*, Char_Clothing_*,
-- WeaponPersonal — e.g. "Ace Interceptor Helmet" helmet). The item
-- representation is canonical for FPS equipment. Ship components (Cooler,
-- Shield, etc.) that share a name with a commodity (e.g. "Mercury" Cooler
-- vs Mercury metal) are legitimate homonymies — the commodity is preserved.
-- MUST run AFTER the item cleanup (buildNonGameItemsCleanupSql).
DELETE FROM scw_commodities WHERE name IN (
    SELECT name FROM scw_items WHERE type IN (
        'Char_Armor_Helmet', 'Char_Armor_Backpack', 'Char_Armor_Undersuit',
        'Char_Armor_Arms', 'Char_Armor_Legs', 'Char_Armor_Torso',
        'Char_Clothing_Hands', 'Char_Clothing_Feet', 'Char_Clothing_Legs',
        'Char_Clothing_Torso_1', 'Char_Clothing_Torso_0', 'Char_Clothing_Hat',
        'Char_Accessory_Eyes', 'WeaponPersonal'
    )
);

COMMIT;
SQL;
    }

    /**
     * Remove stale/junk locations from scw_locations.
     *
     * Two cleanup steps:
     *
     *   1. Placeholder/uninitialized locations — the SCW API sometimes
     *      returns entries with names containing "PLACEHOLDER" or
     *      "UNINITIALIZED" (junk/stub data). These are filtered in
     *      mapApiItem() too, but this cleans up any that slipped through
     *      in previous syncs before the filter was added.
     *
     *   2. Stale locations with empty amenities — the locations endpoint
     *      is now filtered at the API level by filter[amenity], so only
     *      ~273 locations with relevant amenities are synced. After the
     *      detail-fetch (syncLocationAmenities), all of them should have
     *      non-empty amenities. Locations with amenities = '[]' are either:
     *        - stale rows from previous unfiltered syncs (celestial bodies,
     *          useless outposts that were never amenity-filtered), OR
     *        - locations whose detail fetch failed (will retry next sync).
     *      Both cases should be deleted — they clutter the dropdowns and
     *      are never useful for events or assets.
     *
     * MUST run AFTER syncLocationAmenities() (which populates amenities
     * via detail-endpoint fetch), so that only genuinely empty locations
     * are deleted (not ones that just haven't been detail-fetched yet).
     *
     * @param PDO $db Target database connection (portal scw_db or container)
     * @return int Number of deleted rows
     */
    private function cleanupLocations(PDO $db): int
    {
        $deleted = 0;

        // 1. Remove placeholder/uninitialized locations (junk from the API).
        $stmt = $db->exec(
            "DELETE FROM scw_locations"
            . " WHERE name LIKE '%PLACEHOLDER%' OR name LIKE '%UNINITIALIZED%'"
        );
        if ($stmt !== false) {
            $deleted += (int)$stmt;
        }

        // 2. Remove stale locations with empty amenities.
        //    After syncLocationAmenities(), all amenity-filtered locations
        //    should have non-empty amenities. Empty = stale or failed detail fetch.
        $stmt = $db->exec("DELETE FROM scw_locations WHERE amenities = '[]'::jsonb");
        if ($stmt !== false) {
            $deleted += (int)$stmt;
        }

        return $deleted;
    }

    /**
     * Build the SQL script for cleaning up stale/junk locations in a target DB.
     *
     * Returns the same DELETE statements as {@see cleanupLocations()} but
     * as a SQL string for `dockerExecPsql()` (container propagation).
     *
     * @return string A BEGIN; ... COMMIT; SQL script
     */
    private function buildLocationsCleanupSql(): string
    {
        return <<<'SQL'
BEGIN;

-- 1. Remove placeholder/uninitialized locations (junk from the SCW API).
DELETE FROM scw_locations
    WHERE name LIKE '%PLACEHOLDER%' OR name LIKE '%UNINITIALIZED%';

-- 2. Remove stale locations with empty amenities.
--    The locations endpoint is now amenity-filtered (~273 locations with
--    relevant amenities). After syncLocationAmenities(), all should have
--    non-empty amenities. Empty = stale from old unfiltered syncs or
--    failed detail fetch.
DELETE FROM scw_locations WHERE amenities = '[]'::jsonb;

COMMIT;
SQL;
    }

    /**
     * Deduplicate items by name in the target DB.
     *
     * The SCW API returns multiple rows for many items that share the same
     * display name but differ by internal class_name (color/skin variants,
     * module configurations, faction-specific versions). For example:
     *   - "Davlos Shirt Charcoal" x17 (color variants mym_shirt_01_01_01..19)
     *   - "Pyro RYT Multi-Tool" x9 (module configs: mining, cutter, healing...)
     *   - "Exo-8 Helmet (Used)" x6 (condition variants)
     *
     * The upsert (ON CONFLICT (uuid)) handles UUID-level conflicts, but
     * same-name rows with different UUIDs all persist as separate rows,
     * flooding the asset dropdown with indistinguishable duplicates.
     *
     * This method keeps the row with the most data (longest raw_json text,
     * which correlates with more complete metadata) and deletes the rest.
     * Tie-break by lowest id (oldest row).
     *
     * Before deleting victim rows, `assets.reference_id` references (where
     * `asset_type = 'ITEM'`) are redirected to the keeper to prevent
     * orphaned soft-FK references. The `assets` table has no DB-level FK
     * to `scw_items` — the relationship is application-enforced — so we
     * only need a simple UPDATE.
     *
     * Trade-off: items that share a name but are genuinely different game
     * objects (e.g. "M9A Cannon" in sizes S7/S8/S9/S12) will collapse to
     * a single row. This is an acceptable trade-off for a cleaner dropdown.
     *
     * Works on any PDO connection (portal scw_db or container DB).
     *
     * @param PDO $db Target database connection
     * @return int Number of rows deleted
     */
    private function dedupItemsByName(PDO $db): int
    {
        // Step 1: Create temp tables for keepers and victims.
        // Keeper = row with the most data (longest raw_json text), tie-break
        // by lowest id. Victims = all other rows sharing the same name.
        $db->exec("DROP TABLE IF EXISTS _scw_item_keepers");
        $db->exec("DROP TABLE IF EXISTS _scw_item_victims");

        $db->exec("CREATE TEMP TABLE _scw_item_keepers AS
            SELECT id, name FROM (
                SELECT id, name, ROW_NUMBER() OVER (
                    PARTITION BY name
                    ORDER BY COALESCE(LENGTH(raw_json::text), 0) DESC, id ASC
                ) AS rn
                FROM scw_items
            ) ranked WHERE rn = 1");

        $db->exec("CREATE TEMP TABLE _scw_item_victims AS
            SELECT id, name FROM (
                SELECT id, name, ROW_NUMBER() OVER (
                    PARTITION BY name
                    ORDER BY COALESCE(LENGTH(raw_json::text), 0) DESC, id ASC
                ) AS rn
                FROM scw_items
            ) ranked WHERE rn > 1");

        // Step 2: Redirect assets.reference_id from victims to keepers.
        // The assets table has no DB-level FK to scw_items — soft reference
        // only. Guard with a table existence check so this works on DBs
        // where the assets table doesn't exist yet.
        $tableExists = $db->query(
            "SELECT 1 FROM information_schema.tables
             WHERE table_schema = 'public' AND table_name = 'assets'"
        )->fetchColumn();

        if ($tableExists) {
            $db->exec("UPDATE assets a
                SET reference_id = k.id
                FROM _scw_item_victims v
                JOIN _scw_item_keepers k ON k.name = v.name
                WHERE a.asset_type = 'ITEM' AND a.reference_id = v.id");
        }

        // Step 3: Delete victim rows from scw_items.
        $stmt = $db->prepare("DELETE FROM scw_items WHERE id IN (SELECT id FROM _scw_item_victims)");
        $stmt->execute();
        $deleted = $stmt->rowCount();

        $db->exec("DROP TABLE IF EXISTS _scw_item_keepers");
        $db->exec("DROP TABLE IF EXISTS _scw_item_victims");

        return $deleted;
    }

    /**
     * Build the SQL script for deduplicating items by name in a target DB.
     *
     * Returns the same logic as {@see dedupItemsByName()} but as a SQL string
     * for `dockerExecPsql()` (container propagation). The assets.reference_id
     * redirect is guarded by a DO block that checks information_schema first,
     * so the script is safe to run even on DBs where the assets table doesn't
     * exist yet.
     *
     * @return string A BEGIN; ... COMMIT; SQL script
     */
    private function buildItemDedupSql(): string
    {
        return <<<'SQL'
BEGIN;

-- Identify keepers (rn=1) and victims (rn>1) by name.
-- Keeper = row with the most data (longest raw_json text), tie-break by lowest id.
CREATE TEMP TABLE _scw_item_keepers AS
SELECT id, name FROM (
    SELECT id, name, ROW_NUMBER() OVER (
        PARTITION BY name
        ORDER BY COALESCE(LENGTH(raw_json::text), 0) DESC, id ASC
    ) AS rn
    FROM scw_items
) ranked WHERE rn = 1;

CREATE TEMP TABLE _scw_item_victims AS
SELECT id, name FROM (
    SELECT id, name, ROW_NUMBER() OVER (
        PARTITION BY name
        ORDER BY COALESCE(LENGTH(raw_json::text), 0) DESC, id ASC
    ) AS rn
    FROM scw_items
) ranked WHERE rn > 1;

-- Redirect assets.reference_id references from victims to keepers.
-- The assets table has no DB-level FK to scw_items — soft reference only.
DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = 'assets'
    ) THEN
        UPDATE assets a
        SET reference_id = k.id
        FROM _scw_item_victims v
        JOIN _scw_item_keepers k ON k.name = v.name
        WHERE a.asset_type = 'ITEM' AND a.reference_id = v.id;
    END IF;
END $$;

-- Delete victim rows from scw_items
DELETE FROM scw_items WHERE id IN (SELECT id FROM _scw_item_victims);

DROP TABLE _scw_item_keepers;
DROP TABLE _scw_item_victims;

COMMIT;
SQL;
    }

    /**
     * Deduplicate commodities by name in the target DB.
     *
     * The SCW API may return multiple rows with the same commodity name but
     * different UUIDs (e.g. different editions or data entries). The upsert
     * (ON CONFLICT (uuid)) handles UUID-level conflicts, but same-name rows
     * with different UUIDs all persist as separate rows.
     *
     * This method keeps the row with the most data (longest raw_json text,
     * which correlates with more complete metadata) and deletes the rest.
     * Tie-break by lowest id (oldest row).
     *
     * Same pattern as {@see dedupVehiclesByName()} which uses port count as
     * the "most complete" criterion; for commodities, raw_json length is the
     * equivalent.
     *
     * Works on any PDO connection (portal scw_db or container DB).
     *
     * @param PDO $db Target database connection
     * @return int Number of rows deleted
     */
    private function dedupCommoditiesByName(PDO $db): int
    {
        $sql = "WITH ranked AS (
                    SELECT id, ROW_NUMBER() OVER (
                        PARTITION BY name
                        ORDER BY COALESCE(LENGTH(raw_json::text), 0) DESC, id ASC
                    ) AS rn
                    FROM scw_commodities
                )
                DELETE FROM scw_commodities WHERE id IN (SELECT id FROM ranked WHERE rn > 1)";
        $stmt = $db->prepare($sql);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * Build the SQL script for deduplicating commodities by name in a target DB.
     *
     * Returns the same DELETE statement as {@see dedupCommoditiesByName()} but
     * as a SQL string for `dockerExecPsql()` (container propagation).
     *
     * @return string A BEGIN; ... COMMIT; SQL script
     */
    private function buildCommodityDedupSql(): string
    {
        return <<<'SQL'
BEGIN;

-- Deduplicate commodities by name: keep the row with the most data
-- (longest raw_json text), tie-break by lowest id (oldest row).
WITH ranked AS (
    SELECT id, ROW_NUMBER() OVER (
        PARTITION BY name
        ORDER BY COALESCE(LENGTH(raw_json::text), 0) DESC, id ASC
    ) AS rn
    FROM scw_commodities
)
DELETE FROM scw_commodities WHERE id IN (SELECT id FROM ranked WHERE rn > 1);

COMMIT;
SQL;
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