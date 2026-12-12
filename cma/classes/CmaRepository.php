<?php

declare(strict_types=1);

namespace Cma;

use App\Library\Application;
use App\Library\Arr;
use App\Library\Cache;
use App\Library\Database;
use App\Library\Error;
use App\Library\Response;
use App\Library\Server;
use App\Library\SQL;
use PDO;

require_once __DIR__ . '/ConfigLoader.php';

// ADO field type constants (if not already defined)
if (!defined('ADINTEGER')) define('ADINTEGER', 3);
if (!defined('ADDATE')) define('ADDATE', 7);
if (!defined('ADBOOLEAN')) define('ADBOOLEAN', 11);
if (!defined('adVarWChar')) define('adVarWChar', 202);
if (!defined('adLongVarWChar')) define('adLongVarWChar', 203);

/**
 * CMA Repository Helper Class
 *
 * Provides utility methods for CMA admin interface:
 * - Form/module/database selection dropdowns
 * - Repository queries
 * - Page caching control
 */
class CmaRepository
{
    /**
     * @var bool Track if caching has been set
     */
    private static bool $listCachedSet = false;

    /**
     * Set page caching on or off
     *
     * @param bool $enabled Enable caching
     */
    public static function setCaching(bool $enabled): void
    {
        if (self::$listCachedSet) {
            return;
        }

        // Only set HTTP headers - don't echo meta tags as this is called after <head> is closed
        if ($enabled) {
            Response::cacheExpires(24);
        } else {
            Response::noCache();
        }

        self::$listCachedSet = true;
    }

    /**
     * Check if a form has a filter field
     *
     * @param int|string $formId Form ID
     * @param \PDO $connection Repository connection (unused - kept for API compatibility)
     * @return bool True if form has filter field
     */
    public static function formIsFiltered($formId, \PDO $connection): bool
    {
        // Use JSON definition instead of repository query
        $filterField = JsonFormLoader::getFilterFieldByFormId((int)$formId);
        return $filterField !== null && $filterField !== '';
    }

    /**
     * Get record description based on list view from repository
     *
     * @param int|string $formId Form ID or form name
     * @param int|string $recordId Record ID
     * @param \PDO|null $repConnection Repository connection (unused - kept for API compatibility)
     * @param \PDO|null $dataConnection Data connection (will be opened based on form config)
     * @return string Record description
     */
    public static function getRecordDescription($formId, $recordId, ?\PDO $repConnection, ?\PDO &$dataConnection = null): string
    {
        if (($recordId === '' || $recordId === null) || empty($formId)) {
            return '';
        }

        // Load form definition from JSON
        $formDef = null;
        if (is_numeric($formId)) {
            // Lookup by source form ID
            $formDef = \Cma\JsonFormLoader::getFormDefBySourceId((int)$formId);
        } else {
            // Lookup by form name
            $formDef = \Cma\JsonFormLoader::loadFormDefinition((string)$formId);
        }

        if ($formDef === null) {
            return '';
        }

        // Get form configuration from JSON
        $idField = $formDef['idField'] ?? '';
        $baseQuery = rtrim((string) ($formDef['listQuery'] ?? ''), " \t\r\n;");   // een afsluitende ";" (Access) zou de toegevoegde WHERE/ORDER BY breken
        $group1Field = $formDef['group1Field'] ?? '';
        $group2Field = $formDef['group2Field'] ?? '';
        $group3Field = $formDef['group3Field'] ?? '';
        $detailField = $formDef['detailField'] ?? '';

        if (empty($baseQuery) || empty($idField)) {
            return '';
        }

        // The form's own database: a numeric id sets the legacy global $conn,
        // a name ('users', 'data') gives a connection directly. Pick before
        // touching the global: a `global $conn` after the assignment threw the
        // named connection away and read tblGroups on the data database.
        $databaseId = $formDef['database'] ?? '';
        if (is_numeric($databaseId)) {
            $conn = self::openConnectionById((int)$databaseId);
        } else {
            $conn = Database::getConnection($databaseId ?: 'data');
        }
        $baseQuery = str_ireplace(chr(34), "'", str_ireplace('&', '+', $baseQuery));

        // PERFORMANCE FIX: Wrap query with WHERE clause to fetch only the needed record
        $escapedId = is_numeric($recordId) ? intval($recordId) : SQL::postString($recordId);
        $descrSQL = "SELECT * FROM (" . $baseQuery . ") AS _subq WHERE [" . $idField . "] = " . $escapedId;

        $dataRs = Database::openRS($descrSQL, $conn, adOpenForwardOnly);

        // Fallback to original method if subquery fails (some older Access databases may not support this)
        if ($dataRs === null) {
            // PERFORMANCE FIX: Add TOP limit to prevent loading entire table in fallback
            $limitedQuery = preg_replace('/^\s*SELECT\s+/i', 'SELECT TOP 10000 ', $baseQuery);
            $dataRs = Database::openRS($limitedQuery, $conn, adOpenForwardOnly);
            if ($dataRs === null) {
                // Try original query if TOP syntax fails
                $dataRs = Database::openRS($baseQuery, $conn, adOpenForwardOnly);
                if ($dataRs === null) {
                    return '';
                }
            }
            // Original loop as fallback (now limited to 10000 records max)
            while (($dataRow = $dataRs->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (strval($dataRow[$idField] ?? '') === strval($recordId)) {
                    $repRow = [
                        'Group1Field' => $group1Field,
                        'Group2Field' => $group2Field,
                        'Group3Field' => $group3Field,
                        'DetailField' => $detailField
                    ];
                    return self::buildRecordDescription($dataRow, $repRow);
                }
            }
            return '';
        }

        $dataRow = $dataRs->fetch(PDO::FETCH_ASSOC);
        if ($dataRow === false) {
            return '';
        }

        $repRow = [
            'Group1Field' => $group1Field,
            'Group2Field' => $group2Field,
            'Group3Field' => $group3Field,
            'DetailField' => $detailField
        ];
        return self::buildRecordDescription($dataRow, $repRow);
    }

    /**
     * Build a record description string from data row and form config
     *
     * @param array $dataRow The data row
     * @param array $repRow The form configuration row
     * @return string The formatted description
     */
    private static function buildRecordDescription(array $dataRow, array $repRow): string
    {
        $result = '';
        if (!empty($repRow['Group1Field'])) {
            $result .= ($dataRow[$repRow['Group1Field']] ?? '') . ' | ';
        }
        if (!empty($repRow['Group2Field'])) {
            $result .= ($dataRow[$repRow['Group2Field']] ?? '') . ' | ';
        }
        if (!empty($repRow['Group3Field'])) {
            $result .= ($dataRow[$repRow['Group3Field']] ?? '') . ' | ';
        }
        $result .= $dataRow[$repRow['DetailField']] ?? '';
        return $result;
    }

    /**
     * Render a database selection dropdown
     *
     * @param int|string $defaultId Default selected database ID
     * @param bool $enabled Whether the select is enabled
     * @param bool $includeRepository Include repository database option
     * @param bool $autoSubmit Auto-submit form on change
     * @param \PDO $connection Repository connection (unused - kept for API compatibility)
     */
    /**
     * Get list of selectable databases (excludes repository, users database only for developers)
     *
     * @return array Array of ['id' => int, 'title' => string, 'isData' => bool, 'isDefault' => bool]
     */
    public static function getSelectableDatabases(): array
    {
        $options = [];
        $isDeveloper = SecurityHelper::isDeveloper();

        if (ConfigLoader::exists('databases')) {
            $databases = ConfigLoader::getDatabases();
            foreach ($databases as $db) {
                $connStr = strtolower($db['connectionString'] ?? '');

                // Skip repository database always
                if (strpos($connStr, 'repository') !== false) {
                    continue;
                }

                // Skip users database unless user is a developer
                if (strpos($connStr, 'cmausers') !== false && !$isDeveloper) {
                    continue;
                }

                // Check if this is a data database by name or known data file patterns
                $dbName = strtolower($db['name'] ?? '');
                $isDataDb = ($dbName === 'data' ||
                            strpos($connStr, 'main.mdb') !== false ||
                            strpos($connStr, 'webdata.mdb') !== false ||
                            strpos($connStr, 'pdodomain.mdb') !== false ||
                            strpos($connStr, 'pdodomein.mdb') !== false);

                $options[] = [
                    'id' => $db['id'],
                    // De omschrijving ("Eudonet (realtime)") is voor de gebruiker duidelijker dan de korte naam ("rt").
                    'title' => (isset($db['title']) && trim((string)$db['title']) !== '') ? $db['title'] : ($db['name'] ?? ('Database ' . $db['id'])),
                    'isData' => $isDataDb,
                    // Explicit "default": true in databases.json. Beats the
                    // filename guesswork above when deciding what a selector
                    // starts on — a site whose main database isn't called
                    // main.mdb can now say so instead of hoping the pattern
                    // list happens to include its filename.
                    'isDefault' => !empty($db['default'])
                ];
            }
        }

        // Fallback: when databases.json is missing or yielded zero
        // selectable rows for this viewer (e.g. an Admin with only the
        // users DB filtered out), every CMA tool that reads the
        // database-selector list silently degrades to a blank state.
        // Synthesize one default "data" entry so tools always have a
        // database to render against. Id is 0 because the synthetic
        // row isn't backed by a config row; downstream lookups via
        // ConfigLoader::getDatabase(0) need to handle that gracefully
        // — for tools that just want a name + isData flag (db summary,
        // query tool toolbar) the placeholder is enough.
        if (empty($options)) {
            $options[] = [
                'id'        => 0,
                'title'     => 'data',
                'isData'    => true,
                'isDefault' => true,
            ];
        }

        return $options;
    }

    /**
     * Get default database ID: the entry flagged "default": true in
     * databases.json, else the first data database, else the first entry.
     *
     * @return int|null Database ID or null if none available
     */
    public static function getDefaultDatabaseId(): ?int
    {
        $databases = self::getSelectableDatabases();

        // An explicit flag in databases.json outranks every guess below.
        foreach ($databases as $db) {
            if (!empty($db['isDefault'])) {
                return $db['id'];
            }
        }

        // First try to find a data database
        foreach ($databases as $db) {
            if ($db['isData']) {
                return $db['id'];
            }
        }

        // Otherwise return first database
        if (!empty($databases)) {
            return $databases[0]['id'];
        }

        return null;
    }

    /**
     * Render database selection dropdown
     *
     * @param mixed $defaultId Default selected database ID
     * @param bool $enabled Whether the select is enabled
     * @param bool $includeRepository Include repository database option
     * @param bool $autoSubmit Auto-submit form on change
     * @param \PDO $connection Repository connection (unused - kept for API compatibility)
     */
    public static function renderDatabaseSelect($defaultId, bool $enabled, bool $includeRepository, bool $autoSubmit, ?\PDO $connection = null): string
    {
        $disabledAttr = $enabled ? '' : '_disabled disabled ';
        $onChangeAttr = $autoSubmit ? ' onchange="document.forms.main.submit()" ' : '';
        $name = $enabled ? 'database' : 'database_disabled';

        $options = self::getSelectableDatabases();
        $dataDbId = self::getDefaultDatabaseId();

        // Determine effective default: use provided default, or data db, or first option
        $effectiveDefault = $defaultId;
        if ($effectiveDefault === '' && $dataDbId !== null) {
            $effectiveDefault = $dataDbId;
        }

        // Validate that effectiveDefault exists in available options
        $defaultExists = false;
        $firstOptionId = null;
        foreach ($options as $opt) {
            if ($firstOptionId === null) {
                $firstOptionId = $opt['id'];
            }
            if (strval($effectiveDefault) === strval($opt['id'])) {
                $defaultExists = true;
                break;
            }
        }
        // Fall back to first option if default doesn't exist
        if (!$defaultExists && $firstOptionId !== null) {
            $effectiveDefault = $firstOptionId;
        }

        // Breedte uit style.css (select.cma-database-keuze), geen inline stijl: in een toolformulier vult hij zijn veld
        $html = '<SELECT class="cma-database-keuze" id="database" name="' . $name . '"' . $disabledAttr . $onChangeAttr . '>';

        // Render data databases first
        foreach ($options as $opt) {
            if ($opt['isData']) {
                $selected = (strval($effectiveDefault) === strval($opt['id'])) ? ' selected' : '';
                $html .= '<OPTION VALUE="' . $opt['id'] . '"' . $selected . '>' .
                     Server::htmlEncode($opt['title']) . '</OPTION>';
            }
        }

        // Then render other databases
        foreach ($options as $opt) {
            if (!$opt['isData']) {
                $selected = (strval($effectiveDefault) === strval($opt['id'])) ? ' selected' : '';
                $html .= '<OPTION VALUE="' . $opt['id'] . '"' . $selected . '>' .
                     Server::htmlEncode($opt['title']) . '</OPTION>';
            }
        }

        // Repository option last
        if ($includeRepository) {
            $selected = (strval($effectiveDefault) === '999') ? ' selected' : '';
            $html .= '<OPTION VALUE="999"' . $selected . '>CMA definitie</OPTION>';
        }

        $html .= '</SELECT>';

        if (!$enabled) {
            $html .= '<input type="hidden" value="' . htmlspecialchars((string) $defaultId) . '" name="database">';
        }

        return $html;
    }

    /**
     * Get connection string by database ID from repository
     *
     * @param int $databaseId Database ID
     * @return string Connection string
     */
    /**
     * Static cache for connection strings by database ID (faster than Application)
     * @var array<int, string>
     */
    private static array $connStringByIdCache = [];

    /**
     * Cache group for connection strings
     */
    private const CACHE_GROUP_CONNSTR = 'connstrings';

    public static function getConnectionStringById($databaseId): string
    {
        // Default to data connection if ID is empty/0
        $databaseId = intval($databaseId);
        if ($databaseId <= 0) {
            return Application::get('data_conn', 'data');
        }

        // Level 1: Request-level memory cache (fastest)
        if (isset(self::$connStringByIdCache[$databaseId])) {
            return self::$connStringByIdCache[$databaseId];
        }

        // Level 2: Persistent cache (file-based, survives across requests)
        $cacheKey = 'connstr_' . $databaseId;
        $cached = Cache::get($cacheKey);
        if ($cached !== null && $cached !== '') {
            self::$connStringByIdCache[$databaseId] = $cached;
            return $cached;
        }

        $connString = null;

        // Load from JSON config (databases.json) - this is the only source
        if (ConfigLoader::exists('databases')) {
            $connString = ConfigLoader::getConnectionString($databaseId);
        }

        // Empty connection string means use default data connection
        if ($connString === '' || $connString === null) {
            $connString = Application::get('data_conn', 'data');
        }

        // Store in persistent cache (24 hour TTL - connection strings rarely change)
        Cache::set($cacheKey, $connString, 86400);

        // Store in memory cache for this request
        self::$connStringByIdCache[$databaseId] = $connString;

        return $connString;
    }

    /**
     * In-request cache for resolved connection strings
     * @var array<string, string>
     */
    private static array $connectionStringCache = [];

    /**
     * Cache mapping databaseId to connection name (data/rep/custom)
     * @var array<int, string>
     */
    private static array $dbIdToConnName = [];

    /**
     * Resolve path placeholders in connection string
     * Replaces [path] with actual server path based on base_path setting
     *
     * @param string $connectionString Raw connection string with placeholders
     * @return string Fully resolved connection string
     */
    public static function resolveConnectionString(string $connectionString): string
    {
        // Check cache first
        if (isset(self::$connectionStringCache[$connectionString])) {
            return self::$connectionStringCache[$connectionString];
        }

        $result = $connectionString;
        $startPos = stripos($connectionString, '[');

        if ($startPos !== false) {
            $endPos = stripos($connectionString, ']');
            if ($endPos !== false) {
                $path = substr($connectionString, $startPos + 1, $endPos - $startPos - 1);
                $fullPath = Server::mapPath(Application::get('base_path', '') . $path);
                $result = substr($connectionString, 0, $startPos) . $fullPath . substr($connectionString, $endPos + 1);
            }
        }

        // Store in cache
        self::$connectionStringCache[$connectionString] = $result;

        return $result;
    }

    /**
     * Debug info from last openConnectionById call
     * @var array
     */
    public static array $lastConnectionDebug = [];

    /**
     * Open a database connection by database ID
     * Sets global $conn variable
     *
     * @param int $databaseId Database ID
     */
    public static function openConnectionById($databaseId)
    {
        // Sets the legacy global $conn (the ADO-style connection that callers use
        // as `global $conn` immediately after calling this) AND returns it, so
        // both caller patterns work. This was previously `: void` assigning a
        // LOCAL $conn, which left every caller's global $conn null — surfacing as
        // "Call to a member function setAttribute()/prepare() on null" (e.g. the
        // query editor) once the databases.json migration stopped pre-setting the
        // legacy globals. Returns the PDO/connection (or null on failure).
        global $conn;
        $databaseId = (int)$databaseId;
        self::$lastConnectionDebug = ['databaseId' => $databaseId];

        // For databaseId 0 or empty, use the pre-initialized 'data' connection
        if ($databaseId <= 0) {
            self::$lastConnectionDebug['result'] = 'data (id<=0)';
            return $conn = Database::getConnection('data');
        }

        // Check if we've already determined the connection name for this databaseId
        if (isset(self::$dbIdToConnName[$databaseId])) {
            self::$lastConnectionDebug['result'] = 'cached: ' . self::$dbIdToConnName[$databaseId];
            return $conn = Database::getConnection(self::$dbIdToConnName[$databaseId]);
        }

        // Een extra verbinding uit databases.json (bijv. 'rt', een externe PostgreSQL) loopt onder zijn eigen naam: de
        // verbindingsstring bevat [env:...]-plaatsvervangers die resolveConnectionString() voor een bestandspad aanziet.
        $cfg = ConfigLoader::getDatabase($databaseId);
        $cfgNaam = strtolower(trim((string)($cfg['name'] ?? '')));
        if ($cfgNaam !== '' && !in_array($cfgNaam, ['data', 'rep', 'users'], true) && Database::getDsn($cfgNaam) !== '') {
            self::$dbIdToConnName[$databaseId] = $cfgNaam;
            self::$lastConnectionDebug['result'] = 'named: ' . $cfgNaam;
            return $conn = Database::getConnection($cfgNaam);
        }

        $connectionString = self::getResolvedConnectionString($databaseId);
        self::$lastConnectionDebug['connStr'] = $connectionString;

        // Check if this connection string matches pre-initialized connections
        // Compare the resolved paths to determine if we can use pooled connections
        $dataConn = Database::getDsn('data');
        $dataConnResolved = $dataConn ? self::resolveConnectionString($dataConn) : '';
        self::$lastConnectionDebug['dataConnResolved'] = $dataConnResolved;

        if ($dataConnResolved !== '' && strcasecmp((string)$connectionString, (string)$dataConnResolved) === 0) {
            self::$dbIdToConnName[$databaseId] = 'data';
            self::$lastConnectionDebug['result'] = 'matched data';
            return $conn = Database::getConnection('data');
        }

        $repConn = Database::getDsn('rep');
        $repConnResolved = $repConn ? self::resolveConnectionString($repConn) : '';
        self::$lastConnectionDebug['repConnResolved'] = $repConnResolved;

        if ($repConnResolved !== '' && strcasecmp((string)$connectionString, (string)$repConnResolved) === 0) {
            // 'rep' (repository.mdb) is the deprecated, migration-only database.
            // Never open it at runtime — route to the data connection. Opening
            // repository.mdb under an IIS app-pool identity triggers the Access
            // "volatile Ace DSN" crash.
            self::$dbIdToConnName[$databaseId] = 'data';
            self::$lastConnectionDebug['result'] = 'matched rep -> data';
            return $conn = Database::getConnection('data');
        }

        // For other connections, use the connection string directly
        // (this will still create new connections per request for non-standard DBs)
        self::$dbIdToConnName[$databaseId] = $connectionString;
        self::$lastConnectionDebug['result'] = 'new connection';
        return $conn = Database::getConnection($connectionString);
    }

    /**
     * Get fully resolved connection string by database ID
     * Combines getConnectionStringById and resolveConnectionString
     *
     * @param int $databaseId Database ID
     * @return string Fully resolved connection string
     */
    public static function getResolvedConnectionString(int $databaseId): string
    {
        return self::resolveConnectionString(self::getConnectionStringById($databaseId));
    }

    /**
     * Find a form ID that edits records for a given source table
     *
     * Used for the plus icon next to comboboxes to allow adding related records.
     *
     * @param string $sourceTable Source table name (e.g., 'tblCategories')
     * @param int|null $currentFormId Current form ID to exclude from results
     * @param int|null $userId User ID for access rights check (uses cookie if null)
     * @return int|null Form ID or null if no suitable form found
     */
    public static function getFormIdBySourceTable(string $sourceTable, ?int $currentFormId = null, ?int $userId = null): ?int
    {
        if (empty($sourceTable)) {
            return null;
        }

        // Use JSON-based table-to-form mapping instead of repository query
        $tableToFormMap = JsonFormLoader::getTableToFormMap();
        $tableKey = strtoupper($sourceTable);

        if (!isset($tableToFormMap[$tableKey])) {
            return null;
        }

        $formId = $tableToFormMap[$tableKey];

        // Don't return the same form as the current form
        if ($currentFormId !== null && $formId === $currentFormId) {
            return null;
        }

        // Check user access rights
        if ($userId === null) {
            $userId = (int)SecurityHelper::getCurrentUserId();
        }

        if (!SecurityHelper::checkFormRights($userId, $formId)) {
            return null;
        }

        return $formId;
    }

}
