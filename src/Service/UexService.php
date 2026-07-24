<?php

declare(strict_types=1);

namespace App\Service;

use App\Core\Database;
use App\Core\UexDatabase;
use App\Service\OrgService;
use Exception;
use PDO;

/**
 * UexService — Central UEX (UEX Corp) data management for the portal.
 *
 * Fetches data from the UEX API (api.uexcorp.uk) and stores it in the
 * dedicated uex_db database. Propagates data to all active container DBs
 * via `docker exec psql` (postgres peer auth inside the container).
 *
 * Table names are IDENTICAL between portal uex_db and container DBs —
 * all 13 tables use the uex_ prefix. No table-name mapping is needed.
 */
class UexService
{
    /**
     * Loaner corrections for `uex_vehicles.ids_vehicles_loaners`.
     *
     * Applied as an OUTBOUND filter during propagation to containers — NOT
     * during the download/sync from the UEX API (portal `uex_db` keeps the
     * original UEX data untouched).
     *
     * Keys are `uex_vehicles.id`; values are the corrected loaners string:
     *  - null  → clear loaners (emit empty string '')
     *  - string → replace with this CSV of vehicle ids (e.g. '73', '35,188')
     * Vehicles not listed here keep their original `ids_vehicles_loaners`.
     *
     * Mirrors the table in `html/src/Service/UserVehicleService::correctLoaners()`.
     */
    private const LOANER_CORRECTIONS = [
        8 => null,
        9 => '60',
        10 => '60',
        11 => null,
        13 => '12',
        15 => null,
        16 => null,
        19 => '20,122',
        41 => null,
        42 => null,
        43 => null,
        44 => '128',
        50 => null,
        59 => null,
        60 => '128',
        61 => '128',
        62 => '128',
        63 => '128',
        64 => '128',
        65 => '128',
        67 => '128',
        68 => null,
        84 => '116',
        85 => '116',
        86 => '116',
        103 => null,
        104 => null,
        105 => '35,104',
        106 => '35,104',
        107 => null,
        108 => '75,126',
        109 => '75,126',
        112 => '34,147,231',
        113 => '34,147,230',
        115 => '75,131',
        116 => '128',
        119 => '239',
        122 => null,
        123 => null,
        124 => null,
        127 => '128',
        //135 => null, // Nautilus Solstice Edition
        136 => null,
        137 => '128',
        138 => '128',
        139 => '128',
        141 => '122',
        142 => null,
        145 => null,
        147 => null,
        151 => null,
        152 => null,
        161 => null,
        166 => null,
        167 => null,
        168 => null,
        169 => null,
        174 => null,
        175 => null,
        181 => '128',
        184 => '128',
        186 => '128',
        187 => '128',
        191 => null,
        194 => null,
        195 => null,
        201 => null,
        202 => '128',
        203 => '128',
        204 => '128',
        205 => null,
        207 => null,
        225 => '128',
        226 => '128',
        227 => '128',
        230 => null,
        231 => null,
        236 => null,
        240 => '128',
        241 => null,
        242 => null,
        243 => null,
        244 => null,
        248 => null,
        249 => null,
        249 => null,
        256 => '128', //controllare MTC
        267 => null,
        282 => '128',
    ];

    private PDO $uexDb;
    private ?OrgService $orgService = null;

    /** @var array<string, array{url_template: string, table: string, params_in_db?: string[]}> */
    private array $endpoints = [
        'categories' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/categories',
            'table' => 'uex_items_category'
        ],
        'items' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/items?id_category={id_category}',
            'table' => 'uex_items',
            'params_in_db' => ['id_category']
        ],
        'commodities' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/commodities',
            'table' => 'uex_commodities'
        ],
        'star_systems' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/star_systems',
            'table' => 'uex_star_systems'
        ],
        'planets' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/planets',
            'table' => 'uex_planets'
        ],
        'orbits' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/orbits',
            'table' => 'uex_orbits'
        ],
        'moons' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/moons',
            'table' => 'uex_moons'
        ],
        'outposts' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/outposts',
            'table' => 'uex_outposts'
        ],
        'factions' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/factions',
            'table' => 'uex_factions'
        ],
        'jurisdictions' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/jurisdictions',
            'table' => 'uex_jurisdictions'
        ],
        'cities' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/cities',
            'table' => 'uex_cities'
        ],
        'space_stations' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/space_stations',
            'table' => 'uex_space_stations'
        ],
        'vehicles' => [
            'url_template' => 'https://api.uexcorp.uk/2.0/vehicles',
            'table' => 'uex_vehicles'
        ]
    ];

    public function __construct()
    {
        $this->uexDb = UexDatabase::getInstance()->getConnection();
    }

    // =========================================================================
    // Read methods (for admin UI)
    // =========================================================================

    public function getSystemStats(): array
    {
        return [
            'categories' => $this->uexDb->query("SELECT COUNT(*) FROM uex_items_category")->fetchColumn(),
            'items' => $this->uexDb->query("SELECT COUNT(*) FROM uex_items")->fetchColumn(),
            'commodities' => $this->uexDb->query("SELECT COUNT(*) FROM uex_commodities")->fetchColumn(),
            'star_systems' => $this->uexDb->query("SELECT COUNT(*) FROM uex_star_systems")->fetchColumn(),
            'planets' => $this->uexDb->query("SELECT COUNT(*) FROM uex_planets")->fetchColumn(),
            'orbits' => $this->uexDb->query("SELECT COUNT(*) FROM uex_orbits")->fetchColumn(),
            'moons' => $this->uexDb->query("SELECT COUNT(*) FROM uex_moons")->fetchColumn(),
            'cities' => $this->uexDb->query("SELECT COUNT(*) FROM uex_cities")->fetchColumn(),
            'space_stations' => $this->uexDb->query("SELECT COUNT(*) FROM uex_space_stations")->fetchColumn(),
            'outposts' => $this->uexDb->query("SELECT COUNT(*) FROM uex_outposts")->fetchColumn(),
            'factions' => $this->uexDb->query("SELECT COUNT(*) FROM uex_factions")->fetchColumn(),
            'jurisdictions' => $this->uexDb->query("SELECT COUNT(*) FROM uex_jurisdictions")->fetchColumn(),
            'vehicles' => $this->uexDb->query("SELECT COUNT(*) FROM uex_vehicles")->fetchColumn(),
        ];
    }

    public function getCategoriesNames(): array
    {
        return $this->uexDb->query("SELECT id, name FROM uex_items_category ORDER BY name ASC")
            ->fetchAll(PDO::FETCH_CLASS, \App\Model\Uex\Category::class);
    }

    // =========================================================================
    // Sync: fetch from UEX API → upsert into portal uex_db
    // =========================================================================

    /**
     * Sync a single endpoint from the UEX API into portal uex_db.
     *
     * @param string $endpointKey Key in $endpoints array
     * @param array $params URL/path parameters (e.g. id_category for items)
     * @return array{imported: int, message: string}
     * @throws Exception
     */
    public function syncEndpoint(string $endpointKey, array $params = []): array
    {
        if (!isset($this->endpoints[$endpointKey])) {
            throw new Exception(trans('admin_uex.invalid_endpoint'));
        }

        $config = $this->endpoints[$endpointKey];
        $url = $config['url_template'];

        // Replace params in URL
        foreach ($params as $k => $v) {
            if (strpos($url, '{' . $k . '}') !== false) {
                $url = str_replace('{' . $k . '}', urlencode((string)$v), $url);
            }
        }

        // Additional query params for categories
        if ($endpointKey === 'categories') {
            $queryParams = [];
            foreach ($params as $k => $v) {
                if (!empty($v) && strpos($config['url_template'], '{' . $k . '}') === false) {
                    $queryParams[$k] = $v;
                }
            }
            if (!empty($queryParams)) {
                $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($queryParams);
            }
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'DSC-Portal/2.0');
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 120);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            throw new Exception(trans('admin_uex.api_error') . " HTTP $httpCode. $url");
        }

        $data = json_decode($response, true);
        if (!$data || !isset($data['data'])) {
            throw new Exception(trans('admin_uex.invalid_json'));
        }

        $items = $data['data'];
        if (!is_array($items) || count($items) === 0) {
            return ['imported' => 0, 'message' => trans('admin_uex.no_data')];
        }

        $table = $config['table'];
        $imported = $this->upsertData($table, $items, $params, $config);

        return ['imported' => $imported, 'message' => sprintf(trans('admin_uex.import_success'), $imported)];
    }

    /**
     * Sync ALL endpoints from the UEX API into portal uex_db.
     *
     * Iterates all endpoints in dependency order. For items, first syncs
     * categories, then loops all category IDs to sync items per category.
     *
     * @return array{results: array<string, array{imported: int, success: bool, message: string}>, total_imported: int}
     */
    public function syncAll(): array
    {
        @set_time_limit(600);

        $results = [];
        $totalImported = 0;

        // Order: categories first (items depend on them), then everything else
        $order = [
            'star_systems', 'planets', 'orbits', 'moons', 'outposts',
            'factions', 'jurisdictions', 'cities', 'space_stations',
            'vehicles', 'commodities', 'categories',
        ];

        foreach ($order as $endpointKey) {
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

        // Items: sync per category (requires categories to be synced first)
        $categories = $this->uexDb->query("SELECT id FROM uex_items_category ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        $itemsTotal = 0;
        $itemsErrors = [];

        foreach ($categories as $categoryId) {
            try {
                $result = $this->syncEndpoint('items', ['id_category' => $categoryId]);
                $itemsTotal += $result['imported'];
            } catch (Exception $e) {
                $itemsErrors[] = "Category {$categoryId}: " . $e->getMessage();
            }
        }

        $results['items'] = [
            'imported' => $itemsTotal,
            'success' => empty($itemsErrors),
            'message' => empty($itemsErrors)
                ? sprintf(trans('admin_uex.import_success'), $itemsTotal)
                : sprintf(trans('admin_uex.import_partial'), $itemsTotal, implode('; ', $itemsErrors)),
        ];
        $totalImported += $itemsTotal;

        return ['results' => $results, 'total_imported' => $totalImported];
    }

    /**
     * Upsert data into a uex_db table.
     * Dynamically discovers columns from information_schema and does
     * INSERT ... ON CONFLICT (id) DO UPDATE.
     */
    private function upsertData(string $table, array $items, array $params, array $config): int
    {
        $stmt_cols = $this->uexDb->prepare(
            "SELECT column_name, data_type FROM information_schema.columns WHERE table_name = :table"
        );
        $stmt_cols->execute(['table' => $table]);
        $describe_rows = $stmt_cols->fetchAll(PDO::FETCH_ASSOC);

        if (!$describe_rows) {
            throw new Exception(trans('admin_uex.table_not_found', ['table' => $table]));
        }

        $db_columns = [];
        $db_column_types = [];
        foreach ($describe_rows as $r) {
            $col = $r['column_name'];
            $db_columns[] = $col;
            $db_column_types[$col] = strtolower($r['data_type']);
        }

        $imported = 0;
        foreach ($items as $item) {
            $row_data = [];

            if (isset($config['params_in_db'])) {
                foreach ($config['params_in_db'] as $param) {
                    if (isset($params[$param]) && in_array($param, $db_columns)) {
                        $row_data[$param] = $params[$param];
                    }
                }
            }

            foreach ($db_columns as $col) {
                if (array_key_exists($col, $item)) {
                    $val = $item[$col];
                    if (is_array($val) || is_object($val)) {
                        $val = json_encode($val);
                    } elseif (is_string($val)) {
                        $val = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }

                    if (($col === 'date_added' || $col === 'date_modified') && is_numeric($val)) {
                        if ((int)$val === 0) {
                            $val = null;
                        } else {
                            $col_type = $db_column_types[$col] ?? '';
                            if (str_contains($col_type, 'time') || str_contains($col_type, 'date')) {
                                $val = date('Y-m-d H:i:s', (int)$val);
                            } else {
                                $val = (int)$val;
                            }
                        }
                    }
                    if ($val === '') {
                        $val = null;
                    }

                    $row_data[$col] = $val;
                }
            }

            if (empty($row_data)) {
                continue;
            }

            $fields = array_keys($row_data);
            $placeholders = array_map(fn($f) => ":$f", $fields);

            $update_parts = [];
            foreach ($fields as $f) {
                if ($f === 'id') {
                    continue;
                }
                $update_parts[] = "$f = EXCLUDED.$f";
            }

            $sql = "INSERT INTO \"$table\" (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
            if (!empty($update_parts)) {
                $sql .= " ON CONFLICT (id) DO UPDATE SET " . implode(', ', $update_parts);
            }

            $stmt = $this->uexDb->prepare($sql);
            foreach ($row_data as $k => $v) {
                if ($k === 'photo' && $v !== null) {
                    $stmt->bindValue(":$k", $v, PDO::PARAM_LOB);
                } elseif (is_int($v)) {
                    $stmt->bindValue(":$k", $v, PDO::PARAM_INT);
                } elseif (is_bool($v)) {
                    $stmt->bindValue(":$k", $v, PDO::PARAM_BOOL);
                } else {
                    $stmt->bindValue(":$k", $v, PDO::PARAM_STR);
                }
            }

            if ($stmt->execute()) {
                $imported++;
            }
        }

        return $imported;
    }

    // =========================================================================
    // Propagation: push data from portal uex_db → container DBs
    // =========================================================================

    /**
     * Propagate UEX data to all active org containers.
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

            // Only propagate to active + fully-provisioned orgs
            if ($status !== 'active' || $provisioningState !== 'active') {
                $results[$slug] = [
                    'success' => false,
                    'message' => trans('admin_uex.propagate_skipped'),
                    'tables' => 0,
                ];
                continue;
            }

            // Skip static orgs (dev) — they have no container, no instance .env,
            // and db_name = NULL, so propagation would fail with "No DB name found".
            $orgConfig = json_decode($org['config'] ?? '{}', true) ?? [];
            if (!empty($orgConfig['is_static'])) {
                $results[$slug] = [
                    'success' => false,
                    'message' => trans('admin_uex.propagate_skipped'),
                    'tables' => 0,
                ];
                continue;
            }

            $results[$slug] = $this->propagateToContainer($slug);
        }

        return $results;
    }

    /**
     * Propagate UEX data to a single container's DB.
     *
     * For each UEX table, exports all rows from portal uex_db and pipes
     * INSERT ... ON CONFLICT (id) DO UPDATE SQL into the container's
     * PostgreSQL via `docker exec -i dsc-{slug} su - postgres -c "psql -d {db}"`.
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
                'message' => trans('admin_uex.propagate_no_db'),
                'tables' => 0,
            ];
        }

        $containerName = 'dsc-' . $slug;
        $tablesPropagated = 0;
        $errors = [];

        foreach ($this->endpoints as $endpointKey => $config) {
            $table = $config['table'];

            // Special case: items are per-category — propagate all items at once
            if ($endpointKey === 'items') {
                continue; // handled after the loop via a bulk export
            }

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

        // Items: bulk export (all categories at once)
        try {
            $sql = $this->exportTableAsUpsertSql('uex_items');
            if ($sql !== '') {
                $result = $this->dockerExecPsql($containerName, $dbName, $sql);
                if ($result['success']) {
                    $tablesPropagated++;
                } else {
                    $errors[] = "uex_items: " . $result['output'];
                }
            }
        } catch (Exception $e) {
            $errors[] = "uex_items: " . $e->getMessage();
        }

        if (empty($errors)) {
            return [
                'success' => true,
                'message' => sprintf(trans('admin_uex.propagate_success'), $tablesPropagated),
                'tables' => $tablesPropagated,
            ];
        }

        return [
            'success' => false,
            'message' => sprintf(trans('admin_uex.propagate_errors'), implode('; ', $errors)),
            'tables' => $tablesPropagated,
        ];
    }

    /**
     * Export all rows from a uex_db table as INSERT ... ON CONFLICT upsert SQL.
     *
     * For `uex_vehicles`, the `ids_vehicles_loaners` column is post-processed
     * through {@see correctLoaners()} before SQL generation, so containers
     * receive corrected loaner data while `uex_db` keeps the original UEX
     * API values intact.
     *
     * Generates SQL suitable for piping into `psql` via stdin. Uses
     * single-transaction wrapping and E'...' escaping for strings.
     *
     * @return string SQL text (empty string if table has no rows)
     */
    private function exportTableAsUpsertSql(string $table): string
    {
        // Get column list
        $stmt_cols = $this->uexDb->prepare(
            "SELECT column_name, data_type FROM information_schema.columns
             WHERE table_name = :table ORDER BY ordinal_position"
        );
        $stmt_cols->execute(['table' => $table]);
        $columns = $stmt_cols->fetchAll(PDO::FETCH_ASSOC);

        if (!$columns) {
            return '';
        }

        $colNames = array_map(fn($c) => $c['column_name'], $columns);
        $colTypes = [];
        foreach ($columns as $c) {
            $colTypes[$c['column_name']] = strtolower($c['data_type']);
        }

        // Fetch all rows
        $quotedCols = implode(', ', array_map(fn($c) => "\"$c\"", $colNames));
        $rows = $this->uexDb->query("SELECT $quotedCols FROM \"$table\"")->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return '';
        }

        // Outbound enrichment: correct loaners for vehicles.
        // Applied here (not during sync) so uex_db keeps the original UEX API data.
        if ($table === 'uex_vehicles' && in_array('ids_vehicles_loaners', $colNames, true)) {
            foreach ($rows as &$row) {
                $row['ids_vehicles_loaners'] = $this->correctLoaners(
                    (int)$row['id'],
                    isset($row['ids_vehicles_loaners']) ? (string)$row['ids_vehicles_loaners'] : null
                );
            }
            unset($row);
        }

        // Build upsert SQL
        $updateParts = [];
        foreach ($colNames as $col) {
            if ($col === 'id') {
                continue;
            }
            $updateParts[] = "\"$col\" = EXCLUDED.\"$col\"";
        }
        $updateClause = empty($updateParts) ? '' : ' ON CONFLICT (id) DO UPDATE SET ' . implode(', ', $updateParts);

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
            $intVal = (int)$val;
            return $intVal !== 0 ? 'TRUE' : 'FALSE';
        }

        // Numeric types
        $numericTypes = ['integer', 'bigint', 'smallint', 'numeric', 'real', 'double precision', 'money'];
        if (in_array($colType, $numericTypes, true)) {
            if (is_numeric($val)) {
                return (string)$val;
            }
            return 'NULL';
        }

        // Bytea (binary — e.g. vehicle photos)
        if ($colType === 'bytea') {
            if (is_resource($val)) {
                $val = stream_get_contents($val);
            }
            if ($val === null || $val === '') {
                return 'NULL';
            }
            // Escape as PostgreSQL bytea hex format
            return "'\\\\x" . bin2hex((string)$val) . "'";
        }

        // Timestamp/date types
        if (str_contains($colType, 'timestamp') || str_contains($colType, 'date')) {
            if (is_numeric($val) && (int)$val > 0) {
                // Might be a Unix timestamp stored as bigint
                return "'" . $this->sqlEscape(date('Y-m-d H:i:s', (int)$val)) . "'::timestamp";
            }
            return "'" . $this->sqlEscape((string)$val) . "'";
        }

        // Default: string
        return "'" . $this->sqlEscape((string)$val) . "'";
    }

    /**
     * Apply loaner corrections for a vehicle row during export.
     *
     * Lookup table: {@see LOANER_CORRECTIONS}. When the vehicle id is listed:
     *  - value is null  → return '' (clear loaners)
     *  - value is a CSV → return that string (replace loaners)
     * The correction wins regardless of the input value (null or non-null) —
     * this matches the documented behavior that corrections apply to "any" input.
     * If the vehicle is not in the corrections table, the original value is
     * preserved unchanged (null stays null, non-null stays as-is).
     *
     * Idempotent and side-effect-free — pure lookup + string handling.
     */
    private function correctLoaners(int $vehicleId, ?string $loanersStr): ?string
    {
        if (array_key_exists($vehicleId, self::LOANER_CORRECTIONS)) {
            $val = self::LOANER_CORRECTIONS[$vehicleId];
            return $val === null ? '' : $val;
        }

        return $loanersStr;
    }

    /**
     * Escape a string for use in a SQL literal (single-quoted).
     *
     * Uses PDO::quote() when available (handles encoding + special chars
     * correctly), then strips the outer quotes that PDO::quote() adds.
     * Falls back to manual escaping (doubling single quotes) if quote() fails.
     */
    private function sqlEscape(string $val): string
    {
        $quoted = $this->uexDb->quote($val);
        if ($quoted !== false) {
            // PDO::quote() returns the value wrapped in single quotes — strip them
            return substr($quoted, 1, -1);
        }
        // Fallback: double up single quotes and escape backslashes
        return str_replace(["\\", "'"], ["\\\\", "''"], $val);
    }

    /**
     * Execute psql inside a container, piping SQL via stdin.
     *
     * @param string $containerName Docker container name (e.g. dsc-myorg)
     * @param string $dbName Target database name inside the container
     * @param string $sql SQL to execute
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function dockerExecPsql(string $containerName, string $dbName, string $sql): array
    {
        // Write SQL to a temp file, copy it into the container, then execute
        // with psql -f. This avoids broken-pipe errors when piping large SQL
        // (e.g. uex_items can be 10MB+) through docker exec stdin, which has
        // a limited pipe buffer. If psql exits early (ON_ERROR_STOP), the
        // remaining fwrite on a closed pipe triggers SIGPIPE / errno=32.
        $tmpFile = tempnam(sys_get_temp_dir(), 'uex_sync_');
        if ($tmpFile === false) {
            return ['success' => false, 'output' => 'Failed to create temp file', 'exit_code' => -1];
        }

        $bytesWritten = file_put_contents($tmpFile, $sql);
        if ($bytesWritten === false) {
            @unlink($tmpFile);
            return ['success' => false, 'output' => 'Failed to write SQL to temp file', 'exit_code' => -1];
        }

        $remotePath = '/tmp/' . basename($tmpFile) . '.sql';

        // 1. Copy SQL file into the container
        $copyCmd = sprintf(
            'sudo docker cp %s %s:%s 2>&1',
            escapeshellarg($tmpFile),
            escapeshellarg($containerName),
            escapeshellarg($remotePath)
        );
        $copyResult = $this->executeCommand($copyCmd);

        // Clean up local temp file regardless of copy result
        @unlink($tmpFile);

        if (!$copyResult['success']) {
            return [
                'success' => false,
                'output' => 'docker cp failed: ' . $copyResult['output'],
                'exit_code' => $copyResult['exit_code'],
            ];
        }

        // 2. Fix permissions (docker cp copies with host uid, psql runs as postgres),
        //    then execute psql -f, then remove the file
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
     * Execute a shell command (no stdin needed).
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
            '[%s] [UexPropagate] exit=%d cmd=%s out=%s',
            date('Y-m-d H:i:s'),
            $exitCode,
            substr($cmd, 0, 200),
            substr($output, 0, 500)
        );
        @error_log($logLine . "\n", 3, '/var/log/dsc-portal-uex-sync.log');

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
     * Lazy-loaded OrgService (uses main portal_db, not uex_db).
     */
    private function orgService(): OrgService
    {
        return $this->orgService ??= new OrgService();
    }
}