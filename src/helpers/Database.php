<?php

declare(strict_types=1);

namespace App\Library;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Database Helper Class
 *
 * Provides centralized database connection management with connection pooling.
 * Matches ASP's ADODB behavior with singleton connections for performance.
 *
 * Supports two connections:
 * - Primary connection (conn_data) for read/write operations
 * - Repository connection (conn_rep) for read-only operations
 *
 * Usage:
 *   $conn = Database::getConnection();
 *   $row = Database::executeSingleRecord($sql, $params);
 *   $rows = Database::executeQuery($sql, $params);
 *   $affected = Database::execute($sql, $params);
 *   $id = Database::getLastInsertId();
 *
 * Transactions:
 *   Database::beginTransaction();
 *   Database::execute($sql1, $params1);
 *   Database::execute($sql2, $params2);
 *   Database::commit(); // or Database::rollback();
 *
 * SQL Debugging:
 *   Enable SQL debug logging by setting Application variable:
 *     Application::set('sql_debug', true);
 *
 *   Or via query parameter in your page (e.g., list.php):
 *     if (Request::query('sqldebug', '') !== '') {
 *         Application::set('sql_debug', true);
 *     }
 *
 *   Then access: http://example.com/page.php?sqldebug=Y
 *
 *   Debug log will be written to: sql_debug.log
 *   Log includes:
 *   - SQL before/after processing by SQL::processSQL()
 *   - Database driver type (odbc, sqlsrv, mysql, etc.)
 *   - Execution method used (query() vs prepare())
 *   - Full SQL queries (first 500 chars)
 *
 * ODBC/Access Database Handling:
 *   Two modes are available for ODBC connections (Microsoft Access):
 *
 *   - 'native' (default): Uses native odbc_* functions. Better for MS Access with JOINs.
 *   - 'pdo': Uses PDO ODBC driver. May have issues with complex Access queries.
 *
 *   Set mode via:
 *     Database::setOdbcMode('pdo');     // Switch to PDO
 *     Database::setOdbcMode('native');  // Switch back to native ODBC (default)
 *
 *   Or via Application setting:
 *     Application::set('odbc_mode', 'pdo');
 */
class Database
{
    /**
     * Primary database connection (singleton)
     * @var PDO|null
     */
    private static ?PDO $connData = null;

    /**
     * Replication/read-only database connection (singleton)
     * @var PDO|null
     */
    private static ?PDO $connRep = null;

    /**
     * Named connection pool (key = connection name, value = PDO object)
     * @var array<string, PDO>
     */
    private static array $namedConnections = [];

    /**
     * Lazily-registered DSNs per connection name (set by initConnections).
     * The actual PDO is opened on first use via getConnection(), so a
     * never-used connection (e.g. 'rep' op een webshop-pagina) that fails to
     * open kan nooit de hele request 500'en.
     *
     * @var array<string, string>
     */
    private static array $namedConnectionDsns = [];

    /**
     * Tellers voor de fase-timing van de PerformanceLogger: hoeveel verbindingen er in dit request zijn geopend en hoeveel tijd dat kostte,
     * en hoeveel queries er liepen en hoe lang ze duurden (prepare + execute, zonder het ophalen van de rijen). hrtime(): een paar
     * nanoseconden per meting.
     *
     * @var array{connects:int,connect_ms:float,queries:int,query_ms:float}
     */
    private static array $stats = ['connects' => 0, 'connect_ms' => 0.0, 'queries' => 0, 'query_ms' => 0.0];

    /** De tellers van dit request (zie PerformanceLogger::flushPhases()). */
    public static function requestStats(): array
    {
        return [
            'connects' => self::$stats['connects'],
            'connect_ms' => round(self::$stats['connect_ms'], 1),
            'queries' => self::$stats['queries'],
            'query_ms' => round(self::$stats['query_ms'], 1),
        ];
    }

    /** Houdt dit request per query de tijd bij (queryDetail)? Zet de PerformanceLogger aan als de fase-timing aan staat. */
    private static bool $queryDetailOn = false;
    /** @var array<string,array{n:int,ms:float,max:float}> per query zonder waarden (queryVorm): aantal, totale en langste tijd */
    private static array $queryDetail = [];

    /** Per query de tijd bijhouden in dit request (voor de faseregel van de performancelog), of niet. */
    public static function queryDetailAan(bool $aan): void
    {
        self::$queryDetailOn = $aan;
        self::$queryDetail = [];
    }

    /**
     * De vorm van een query zonder waarden: tekst tussen aanhalingstekens wordt '?', een datum tussen # #?#, een getal ?, en een lijst
     * (?, ?, ?) wordt (?). Zo tellen dezelfde query's met andere id's samen, en staat er geen persoonsgegeven in de log.
     */
    public static function queryVorm(string $sql): string
    {
        $s = preg_replace("/'(?:[^']|'')*'/", "'?'", $sql) ?? $sql;
        $s = preg_replace('/#[^#\r\n]{1,30}#/', '#?#', $s) ?? $s;
        $s = preg_replace('/(?<![\w\]])-?\d+(?:\.\d+)?\b/', '?', $s) ?? $s;
        $s = preg_replace('/\(\s*(?:\?|\'\?\')(?:\s*,\s*(?:\?|\'\?\'))+\s*\)/', '(?)', $s) ?? $s;
        $s = trim(preg_replace('/\s+/', ' ', $s) ?? $s);
        return strlen($s) > 400 ? substr($s, 0, 400) . '…' : $s;
    }

    /**
     * De query's van dit request (als queryDetailAan): de traagste 5 (langste keer) en wat minstens 5 keer liep (dezelfde vorm, de meest
     * voorkomende 5). Leeg als het uit staat.
     *
     * traagst: ms = de langste keer, totaal = alle keren samen; herhaald: ms = alle keren samen.
     *
     * @return array{traagst?:list<array{sql:string,ms:float,n:int,totaal:float}>,herhaald?:list<array{sql:string,n:int,ms:float}>}
     */
    public static function requestQueryDetail(): array
    {
        if (self::$queryDetail === []) {
            return [];
        }
        $rijen = self::$queryDetail;
        uasort($rijen, static fn($a, $b) => $b['max'] <=> $a['max']);
        $uit = ['traagst' => []];
        foreach (array_slice($rijen, 0, 5, true) as $sql => $r) {
            $uit['traagst'][] = ['sql' => (string) $sql, 'ms' => round($r['max'], 1), 'n' => $r['n'], 'totaal' => round($r['ms'], 1)];
        }
        $vaak = array_filter($rijen, static fn($r) => $r['n'] >= 5);
        uasort($vaak, static fn($a, $b) => [$b['n'], $b['ms']] <=> [$a['n'], $a['ms']]);
        foreach (array_slice($vaak, 0, 5, true) as $sql => $r) {
            $uit['herhaald'][] = ['sql' => (string) $sql, 'n' => $r['n'], 'ms' => round($r['ms'], 1)];
        }
        return $uit;
    }

    /**
     * Een query die buiten Database om liep (Cache::retrieve, RecordSet) bij de tellers en de query-detail van dit request optellen.
     * @param int $startNs hrtime(true) van vóór prepare()
     */
    public static function telQuery(int $startNs, string $sql): void
    {
        self::countQuery($startNs, $sql);
    }

    /** Een query die liep, bij de tellers optellen. @param int $startNs hrtime(true) van vóór de aanroep */
    private static function countQuery(int $startNs, string $sql = ''): void
    {
        $ms = (hrtime(true) - $startNs) / 1e6;
        self::$stats['queries']++;
        self::$stats['query_ms'] += $ms;
        if (self::$queryDetailOn && $sql !== '' && count(self::$queryDetail) < 2000) {
            $k = self::queryVorm($sql);
            $r = self::$queryDetail[$k] ?? ['n' => 0, 'ms' => 0.0, 'max' => 0.0];
            self::$queryDetail[$k] = ['n' => $r['n'] + 1, 'ms' => $r['ms'] + $ms, 'max' => max($r['max'], $ms)];
        }
    }

    /**
     * DSN waarmee een poolsleutel daadwerkelijk is geopend (sleutel = poolnaam,
     * inclusief de gehashte `oledb_*`-sleutels). Gevuld door createPDOConnection.
     * @var array<string, string>
     */
    private static array $openedDsns = [];

    /** Is holdAccessEngine() in dit request al aan de beurt geweest? */
    private static bool $engineHoldTried = false;

    /** De blijvende verbinding met het lege hulpbestand (zie holdAccessEngine()). */
    private static ?PDO $engineHold = null;
    /** Alleen voor de tests: de SAPI waarvoor usePersistentConnection() beslist (null = PHP_SAPI). */
    private static ?string $sapi = null;

    /**
     * Last database error message
     * @var string
     */
    private static string $lastError = '';

    /**
     * Last SQL query that caused an error
     * @var string
     */
    private static string $lastSQL = '';

    // Connection and query time-outs come from Settings (DB_CONNECT_TIMEOUT,
    // DB_QUERY_TIMEOUT); see connectTimeout()/queryTimeout().

    /**
     * Enable connection pooling (matches ASP behavior)
     */
    private static bool $enablePooling = true;

    /**
     * Enable SQL debug logging
     * Set via Application::set('sql_debug', true)
     */
    private static ?bool $sqlDebugEnabled = null;

    /**
     * Enable SQL query logging to file for performance analysis.
     * Set via SQL_LOG_ENABLED=true in .env
     * Logs: timestamp, duration_ms, connection, page, full SQL
     * Output: SQL_LOG_FILE (default: sql_queries.log in site root)
     */
    private static ?bool $sqlLogEnabled = null;
    private static ?string $sqlLogFile = null;

    /**
     * ODBC execution mode: 'pdo' or 'native'
     * - 'native': Use native odbc_* functions (default, better for MS Access with complex JOINs)
     * - 'pdo': Use PDO ODBC driver (may have issues with nested JOINs in Access)
     *
     * Set via Database::setOdbcMode('pdo') or Application::set('odbc_mode', 'pdo')
     */
    private static string $odbcMode = 'native';

    /**
     * Every database failure of this request: ['message','sql','caller'].
     * Read by the CMA bootstrap to show an admin what went wrong, next to
     * the error log, the error mail and the dashboard.
     *
     * @var array<int,array{message:string,sql:string,caller:string}>
     */
    private static array $errors = [];

    /**
     * Native ODBC connection pool (key = connection name, value = odbc resource)
     * Caches native ODBC connections to avoid repeated connection overhead.
     * @var array<string, resource>
     */
    private static array $nativeOdbcConnections = [];

    /**
     * Initialize named connection pool
     *
     * Called from _bootstrap.php to set up named connections.
     * Maps connection names to Application variable names.
     *
     * Usage:
     *   Database::initConnections([
     *       'data' => Application::get('data_conn', ''),
     *       'rep' => Application::get('conn_rep', ''),
     *       'users' => Application::get('conn_users', '')
     *   ]);
     *
     * @param array<string, string> $config Mapping of connection name => DSN string
     * @return void
     */
    public static function initConnections(array $config): void
    {
        // LAZY registratie: alleen de DSN onthouden, NIET meteen verbinden.
        // De PDO wordt pas in getConnection() geopend bij eerste gebruik
        // (via createPDOConnection, met exact dezelfde attributen). Daardoor
        // kan een connectie die nooit gebruikt wordt en niet te openen is
        // (klassiek: 'rep'/repository.mdb met het Access "volatile Ace DSN"
        // registry-probleem) niet langer de hele request laten crashen.
        foreach ($config as $name => $dsn) {
            if (empty($dsn)) {
                continue; // Skip empty DSNs
            }

            // ODBC drivers require backslashes on Windows (zelfde normalisatie
            // als createPDOConnection, zodat de DSN-sleutel consistent is).
            $driver = \App\Library\Application::get('pdo_driver', 'auto');
            if ($driver === 'auto' && preg_match('/^(\w+):/', $dsn, $matches)) {
                $driver = $matches[1];
            }
            if ($driver === 'odbc' && DIRECTORY_SEPARATOR === '\\') {
                $dsn = str_replace('/', '\\', $dsn);
            }

            self::$namedConnectionDsns[strtolower((string)$name)] = $dsn;
        }
    }

    /**
     * The registered logical connections (name => DSN), as set from databases.json. Does not open anything.
     *
     * @return array<string,string>
     */
    public static function namedConnectionDsns(): array
    {
        return self::$namedConnectionDsns;
    }

    /**
     * Whether a logical connection is configured — i.e. has a DSN registered
     * from databases.json by Bootstrap::initDatabaseConnections(). Unlike
     * getConnection() this does NOT open the connection and does NOT apply the
     * rep->data fallback, so callers can cheaply test "does this install use
     * database X?" without risking a connection error.
     *
     * This is the databases.json-era replacement for the old
     * `Application::get('conn_<name>')` truthiness check (those globals are no
     * longer set). A legacy conn_* fallback is included for old installs.
     */
    public static function isConfigured(string $name): bool
    {
        $name = strtolower($name);
        if (!empty(self::$namedConnectionDsns[$name] ?? '')) {
            return true;
        }
        // Legacy: installs that still set the conn_* Application globals.
        $legacy = \App\Library\Application::get('conn_' . $name, '');
        return is_string($legacy) && trim($legacy) !== '';
    }

    /**
     * Return the DSN for a logical connection as registered from databases.json
     * (the single source of truth), falling back to the legacy conn_* global
     * for old installs. Empty string if neither is set. Does not open anything.
     */
    public static function getConfiguredDsn(string $name): string
    {
        $name = strtolower($name);
        $dsn = self::$namedConnectionDsns[$name] ?? '';
        if ($dsn === '') {
            $dsn = (string)\App\Library\Application::get('conn_' . $name, '');
        }
        return $dsn;
    }

    /**
     * Connection name aliases (for backwards compatibility).
     *
     * The legacy databases.json names resolve to the logical connections,
     * mirroring Bootstrap::initDatabaseConnections() (which registers DSNs under
     * data/rep/users but accepts the legacy names). Code or tools that use the
     * RAW name from a consumer's databases.json — e.g. a 'main' entry instead of
     * 'data' — would otherwise hit getConnection('main') and throw
     * "connection 'main' not configured". Keys must be lowercase (getConnection
     * lowercases before lookup).
     */
    private static array $connectionAliases = [
        'main' => 'data',
        'database' => 'data',
        'repository' => 'rep',
        'cmausers' => 'users',
        // Legacy call sites pass the Application-global name itself, e.g.
        // Database::getNamedConnection('conn_data'). Those resolve to the logical
        // connection (and thus to the DSN from databases.json) instead of throwing
        // "connection 'conn_data' not configured".
        'conn_data' => 'data',
        'conn_rep' => 'rep',
        'conn_users' => 'users',
    ];

    /**
     * Connection name to Application variable name mapping
     * Also maps full config key names (e.g., 'conn_users') to themselves
     */
    private static array $connectionConfigKeys = [
        'data' => 'conn_data',
        'rep' => 'conn_rep',
        'users' => 'conn_users',
        'conn_data' => 'conn_data',
        'conn_rep' => 'conn_rep',
        'conn_users' => 'conn_users',
    ];

    /**
     * Get a database connection by name
     *
     * This is the single unified method for getting database connections.
     * All connection logic is centralized here.
     *
     * Connection names:
     * - 'data' (default): Primary database for read/write operations
     * - 'rep': Repository database for CMA metadata
     * - 'users': Users database (tblUsers, tblGroups, tblGroupMembers, etc.)
     *
     * Also accepts:
     * - PDO object: Pass-through, returns as-is
     * - ODBC resource: Pass-through, returns as-is
     * - null/empty: Returns 'data' connection
     *
     * @param string|PDO|resource|null $name Connection name or existing connection
     * @return PDO|resource Database connection
     * @throws PDOException If connection fails
     */
    public static function getConnection($name = 'data')
    {
        // Pass-through for existing connections
        if ($name instanceof PDO || is_resource($name)) {
            return $name;
        }

        // Default to 'data' if empty
        if (empty($name)) {
            $name = 'data';
        }

        // Detect and convert OLEDB connection strings to ODBC
        if (self::isOleDbConnectionString($name)) {
            return self::createConnectionFromOleDb($name);
        }

        // Normalize connection name
        $name = strtolower((string)$name);

        // Resolve aliases
        if (isset(self::$connectionAliases[$name])) {
            $name = self::$connectionAliases[$name];
        }

        // Check connection pool first
        if (isset(self::$namedConnections[$name]) && self::$enablePooling) {
            return self::$namedConnections[$name];
        }

        // Legacy compatibility: check old static properties
        if ($name === 'data' && self::$connData !== null && self::$enablePooling) {
            return self::$connData;
        }
        if ($name === 'rep' && self::$connRep !== null && self::$enablePooling) {
            return self::$connRep;
        }

        // Single source of truth: DSNs are registered from databases.json by
        // Bootstrap::initDatabaseConnections() (via initConnections). There are
        // no app.php conn_* / CONN_*_PATH fallbacks anymore.
        $dsn = self::$namedConnectionDsns[$name] ?? '';
        if ($dsn === '') {
            $dsn = self::registerFromDatabasesJson($name);
        }

        // 'rep' falls back to 'data' when databases.json doesn't define it.
        if (empty($dsn) && $name === 'rep') {
            return self::getConnection('data');
        }

        if (empty($dsn)) {
            throw new PDOException("Database connection '$name' not configured in data/databases.json (expected an entry named '$name').");
        }

        // Create and configure the connection. A connection that cannot be
        // opened throws (createPDOConnection names the driver and the config
        // source); it is never quietly swapped for another database.
        $conn = self::createPDOConnection($dsn, $name);

        // Store in pool
        self::$namedConnections[$name] = $conn;

        // Also update legacy static properties for backwards compatibility
        if ($name === 'data') {
            self::$connData = $conn;
        } elseif ($name === 'rep') {
            self::$connRep = $conn;
        }

        return $conn;
    }

    /**
     * Open a fresh, NON-persistent connection for a logical name (data/rep/users),
     * with the same DSN and attributes as getConnection(). It is not pooled: every
     * call returns a new handle that belongs to the caller alone, and it closes when
     * the last reference goes away.
     *
     * Intended for transactions. getConnection() hands out one shared
     * handle per name, and the Access ODBC driver refuses beginTransaction() on it
     * while any recordset is still open on that handle ("SQLSTATE[HY011] Attribute
     * cannot be set now", AUTOCOMMIT = OFF). A private connection has no other open
     * statements, so the transaction can start. Changes are visible to the pooled
     * connection after commit.
     *
     * @param string $name Logical connection name (default 'data')
     * @return PDO
     * @throws PDOException When the name is not configured or the connection fails
     */
    public static function newConnection(string $name = 'data'): PDO
    {
        $name = trim($name) === '' ? 'data' : $name;
        $dsn = self::getDsn($name);
        if ($dsn === '') {
            throw new PDOException("Database connection '$name' not configured in data/databases.json (expected an entry named '" . strtolower(trim($name)) . "').");
        }
        return self::createPDOConnection($dsn, strtolower(trim($name)), false);
    }

    /**
     * Whether a DSN points at an MS Access database: an ODBC DSN with the Access
     * driver (Microsoft Access Driver / Jet / ACE) or a Dbq= pointing at an .mdb/.accdb.
     * A named system DSN (odbc:MijnDsn) cannot be recognised and counts as not-Access.
     */
    public static function isAccessDsn(string $dsn): bool
    {
        if (!preg_match('/^odbc:/i', trim($dsn))) {
            return false;
        }
        return (bool) preg_match('/Microsoft Access Driver|Microsoft\.(?:ACE|Jet)\.OLEDB|\.(?:mdb|accdb)\s*(?:;|$)/i', $dsn);
    }

    /**
     * Whether the shared (pooled) connection for this DSN is opened persistent
     * (PDO::ATTR_PERSISTENT). Always persistent, except under CLI (tasks, tests), and MS Access when something was written to that
     * file in the last db_persistent_write_pause seconds (see below) or the site is in maintenance.
     * Not a setting: always persistent read stale values, never persistent cost ~150 ms per request.
     *
     * Access caches reads per connection and refreshes that cache only after ~5 s (measured 4.5 to
     * 7.7 s): a persistent handle in another php-cgi process missed a write for that long.
     * PageTimeout and the commit-sync options in the connection string do not change that. So every
     * write through AccessPdo sets the write stamp of the file (noteWrite()), and while that stamp is
     * younger than the pause a request opens a fresh connection (as without persistence) instead of the
     * persistent one. After the pause the persistent connection has refreshed its cache too.
     */
    public static function usePersistentConnection(string $dsn): bool
    {
        // Onder CLI (taken, tests) nooit: één proces heeft er niets aan, en een persistente handle laat zijn bestand pas los als het
        // proces eindigt, dus closeAll() + unlink van een databasekopie mislukte.
        if (self::isCli()) {
            return false;
        }
        // Zolang de site in onderhoud staat (ook: stilgezet om de database vrij te geven, zie DatabaseRelease) houdt een Access-database
        // niet vast: dan is de verbinding na elk request weer dicht.
        if (self::isAccessDsn($dsn) && DatabaseRelease::maintenanceActive()) {
            return false;
        }
        if (!self::isAccessDsn($dsn)) {
            return true;
        }
        $sinds = self::secondsSinceWrite($dsn);
        return $sinds === null || $sinds >= (float) Settings::get('db_persistent_write_pause');
    }

    /**
     * Het stempelbestand met het moment van de laatste schrijfactie op dit Access-bestand. In .cache/db van de site: alle PHP-processen
     * van de site (ook taken onder een andere gebruiker) delen het, en het hoort niet bij git.
     */
    public static function writeStampFile(string $dsn): string
    {
        $pad = DatabaseRelease::accessPath($dsn);
        return DatabaseRelease::root() . DIRECTORY_SEPARATOR . '.cache' . DIRECTORY_SEPARATOR . 'db' . DIRECTORY_SEPARATOR
            . 'schrijven_' . substr(md5(strtolower(str_replace('/', '\\', $pad))), 0, 12) . '.stamp';
    }

    /** Er is (net) geschreven naar dit Access-bestand: zie usePersistentConnection() en AccessPdo. */
    public static function noteWrite(string $dsn): void
    {
        if (DatabaseRelease::accessPath($dsn) === '') {
            return;
        }
        $bestand = self::writeStampFile($dsn);
        if (!is_dir(dirname($bestand))) {
            @mkdir(dirname($bestand), 0755, true);
        }
        $nu = microtime(true);
        $vorige = @file_get_contents($bestand);
        @file_put_contents($bestand, sprintf('%.6F', $nu), LOCK_EX);
        // Het moment ook in het dagbestand (writeMomentsFile()), hooguit één regel per seconde: een import met duizenden rijen
        // schrijft er dan geen duizenden. Daaruit rekent persistentPauseShare() hoe vaak de vaste verbinding uitstond.
        if ($vorige === false || !is_numeric(trim($vorige)) || $nu - (float) trim($vorige) >= 1.0) {
            $dag = self::writeMomentsFile($dsn, date('Y-m-d'));
            if (!is_file($dag)) {
                self::pruneWriteMoments($dsn);
            }
            @file_put_contents($dag, sprintf('%.3F', $nu) . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    /** Het dagbestand met de schrijfmomenten van dit Access-bestand (een tijdstip per regel), naast de schrijfstempel. */
    public static function writeMomentsFile(string $dsn, string $dag): string
    {
        return preg_replace('/\.stamp$/', '', self::writeStampFile($dsn)) . '_' . $dag . '.log';
    }

    /**
     * De dagen (jjjj-mm-dd, nieuwste eerst) waarvan dit Access-bestand een dagbestand met schrijfmomenten heeft.
     *
     * @return array<string,string> dag => pad van het dagbestand
     */
    public static function writeMomentDays(string $dsn): array
    {
        $dagen = [];
        foreach (glob(self::writeMomentsFile($dsn, '*')) ?: [] as $bestand) {
            if (preg_match('/_(\d{4}-\d{2}-\d{2})\.log$/', $bestand, $m)) {
                $dagen[$m[1]] = $bestand;
            }
        }
        krsort($dagen);
        return $dagen;
    }

    /** Dagbestanden met schrijfmomenten ouder dan 14 dagen weghalen. */
    private static function pruneWriteMoments(string $dsn): void
    {
        $grens = date('Y-m-d', strtotime('-14 days'));
        foreach (self::writeMomentDays($dsn) as $dag => $bestand) {
            if ($dag < $grens) {
                @unlink($bestand);
            }
        }
    }

    /**
     * Hoe vaak stond de vaste (persistente) verbinding met dit Access-bestand op $dag uit door een schrijfactie? Na elk schrijfmoment
     * opent elk request $pauze seconden lang (db_persistent_write_pause) een verse verbinding. Geteld binnen de uren $vanUur tot $totUur.
     *
     * @return array{dag:string,uren:string,schrijfmomenten:int,seconden_uit:int,aandeel_uit:float}
     */
    public static function persistentPauseShare(string $dsn, string $dag, int $vanUur = 8, int $totUur = 18): array
    {
        $pauze = (float) Settings::get('db_persistent_write_pause');
        $begin = (float) strtotime($dag . ' ' . sprintf('%02d:00:00', $vanUur));
        $eind = min((float) strtotime($dag . ' ' . sprintf('%02d:00:00', $totUur)), microtime(true));
        $momenten = [];
        foreach (@file(self::writeMomentsFile($dsn, $dag), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $regel) {
            if (is_numeric(trim($regel))) {
                $momenten[] = (float) trim($regel);
            }
        }
        sort($momenten);
        $uit = 0.0;
        $totHier = $begin;   // tot hier is de tijd al geteld
        $aantal = 0;
        foreach ($momenten as $t) {
            $van = max($t, $totHier);
            $tot = min($t + $pauze, $eind);
            if ($t >= $begin && $t < $eind) {
                $aantal++;
            }
            if ($tot > $van) {
                $uit += $tot - $van;
                $totHier = $tot;
            }
        }
        $duur = max(0.0, $eind - $begin);
        return [
            'dag' => $dag,
            'uren' => sprintf('%d-%d', $vanUur, $totUur),
            'schrijfmomenten' => $aantal,
            'seconden_uit' => (int) round($uit),
            'aandeel_uit' => $duur > 0 ? round(100 * $uit / $duur, 1) : 0.0,
        ];
    }

    /** Seconden sinds de laatste schrijfactie op dit Access-bestand, of null als die niet bekend is. */
    public static function secondsSinceWrite(string $dsn): ?float
    {
        $inhoud = @file_get_contents(self::writeStampFile($dsn));
        if ($inhoud === false || !is_numeric(trim($inhoud))) {
            return null;
        }
        return max(0.0, microtime(true) - (float) trim($inhoud));
    }

    /**
     * Houdt de Access-engine (ACE/Jet) geladen in dit php-cgi-proces, met één blijvende verbinding
     * met een eigen, leeg bestand in de tijdelijke map (engineHoldFile(): buiten de siteroot, dus niet via het web op te vragen).
     *
     * Zonder geopende Access-verbinding in het proces start de engine bij het eerste openen
     * (~200 ms) en stopt hij bij het sluiten van de laatste verbinding (~600 ms). Een niet-persistente
     * verbinding (vlak na een schrijfactie, of tijdens onderhoud) betaalde dat bij elk request:
     * ~800 ms per bestand. Met de engine geladen kost openen ~75 ms en sluiten enkele ms. De leescache
     * hoort bij de verbinding, niet bij de engine: een verse verbinding leest wat een ander proces schreef.
     * Uit met db_engine_hold (DB_ENGINE_HOLD=false) en tijdens onderhoud (maintenance.flag).
     */
    private static function holdAccessEngine(string $dsn): void
    {
        if (self::$engineHoldTried) {
            return;
        }
        self::$engineHoldTried = true;
        if (!Settings::get('db_engine_hold') || DatabaseRelease::maintenanceActive()
            || !preg_match('/Driver=\{([^}]+)\}/i', $dsn, $m)) {
            return;
        }
        $file = self::engineHoldFile();
        if (!is_file($file)) {
            @mkdir(dirname($file), 0775, true);
            if (!@copy(dirname(__DIR__) . '/resources/access-engine.mdb', $file)) {
                return;
            }
        }
        $path = DIRECTORY_SEPARATOR === '\\' ? str_replace('/', '\\', $file) : $file;
        try {
            self::$engineHold = new PDO('odbc:Driver={' . $m[1] . '};Dbq=' . $path, null, null, [
                PDO::ATTR_PERSISTENT => !self::isCli(), // onder CLI laat closeAll() hem echt los
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\Throwable $e) {
            // Zonder hulpverbinding werkt alles, alleen trager.
            self::$engineHold = null;
        }
    }

    /**
     * Het lege hulpbestand dat de Access-engine geladen houdt (zie holdAccessEngine()): in de tijdelijke map,
     * niet in de siteroot, want een .mdb daar is via het web op te vragen. Per site een eigen naam.
     */
    public static function engineHoldFile(): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_access_engine_'
            . substr(md5(DatabaseRelease::root()), 0, 10) . '.mdb';
    }

    /** Houdt een verbinding de Access-engine in dit proces geladen? Voor de tests en de documentatie. */
    public static function engineHeld(): bool
    {
        return self::$engineHold !== null;
    }

    /** Draait dit als CLI (taak, test)? Tests zetten met useSapi() een webverzoek na. */
    private static function isCli(): bool
    {
        return (self::$sapi ?? PHP_SAPI) === 'cli';
    }

    /** Alleen voor de tests: doen alsof PHP_SAPI deze waarde heeft (null = de echte). */
    public static function useSapi(?string $sapi): void
    {
        self::$sapi = $sapi;
    }

    /** De engine-hulpverbinding loslaten (closeAll(), tests); holdAccessEngine() mag in dit proces opnieuw. */
    public static function resetEngineHold(): void
    {
        self::$engineHoldTried = false;
        self::$engineHold = null;
    }

    /**
     * Resolve the DSN string for a logical connection name (data/rep/users),
     * as registered from databases.json by Bootstrap::initDatabaseConnections().
     * Returns '' if unknown. 'rep' falls back to 'data'. Used by components that
     * need the raw DSN (e.g. native odbc_* probes) instead of a PDO handle.
     */
    public static function getDsn(string $name): string
    {
        $name = strtolower(trim($name));
        if (isset(self::$connectionAliases[$name])) {
            $name = self::$connectionAliases[$name];
        }
        $dsn = self::$namedConnectionDsns[$name] ?? '';
        if ($dsn === '' && $name !== 'rep') {
            $dsn = self::registerFromDatabasesJson($name);
        }
        if ($dsn === '' && $name === 'rep') {
            $dsn = self::$namedConnectionDsns['data'] ?? '';
        }
        return $dsn;
    }

    /**
     * Een naam die bij het opstarten niet is geregistreerd (bijv. een extra verbinding als 'rt') alsnog uit
     * databases.json halen en onthouden. Zo hangt een extra verbinding niet af van de volgorde van het opstarten.
     * Geeft de DSN, of '' als de naam niet in databases.json staat.
     */
    private static function registerFromDatabasesJson(string $name): string
    {
        if ($name === '' || !class_exists('\\Cma\\ConfigLoader')) {
            return '';
        }
        try {
            $entry = \Cma\ConfigLoader::getDatabase($name);
            if (!is_array($entry) || empty($entry['connectionString']) || strtolower((string)($entry['name'] ?? '')) !== $name) {
                return '';
            }
            $root = defined('ROOT_DIR') ? (string)ROOT_DIR : dirname(__DIR__, 5);
            $dsn = self::dsnFromConfigEntry($entry, $root);
            if ($dsn !== '') {
                self::$namedConnectionDsns[$name] = $dsn;
            }
            return $dsn;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Try to open a DSN and report what went wrong, without touching the
     * connection pool: deliberately non-persistent, so a probe cannot leave a
     * half-configured handle behind for the rest of the request.
     *
     * @return string|null null when the connection opens, else the reason
     */
    public static function probeDsn(string $dsn): ?string
    {
        $dsn = trim($dsn);
        if ($dsn === '') {
            return 'geen connectionString';
        }

        // A file-based DSN (Access/SQLite) pointing at a missing file fails
        // inside the driver with a message that rarely names the path, which is
        // exactly the case an operator needs to see.
        if (preg_match('/(?:Dbq|Database)=([^;]+)/i', $dsn, $m) || preg_match('/^sqlite:(.+)$/i', $dsn, $m)) {
            $path = trim($m[1]);
            if ($path !== '' && strcasecmp($path, ':memory:') !== 0 && !is_file($path)) {
                return 'bestand bestaat niet: ' . $path;
            }
        }

        try {
            new PDO($dsn, null, null, [
                PDO::ATTR_TIMEOUT => (int) Settings::get('db_connect_timeout'),
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            return null;
        } catch (\Throwable $e) {
            return self::cleanErrorMessage($e->getMessage());
        }
    }

    /**
     * Build a PDO DSN from a databases.json connection entry — the single
     * source of truth for database connections. Handles:
     *   - [env:VAR]          → value from the environment (keeps secrets in .env)
     *   - [relative/path]    → absolute filesystem path under the site root
     *                          (legacy CMA convention, e.g. [db/CMAUsers.mdb]);
     *                          bare [path] means the site root itself.
     *   - already-PDO DSNs   → used as-is (sqlite:/odbc:/mysql:/sqlsrv:/pgsql:)
     *   - OLEDB Access        → converted to an ODBC Access DSN
     *
     * @param array  $entry    A single entry from databases.json's "databases".
     * @param string $siteRoot Filesystem path of the site root.
     * @return string DSN, or '' if the entry has no usable connection string.
     */
    public static function dsnFromConfigEntry(array $entry, string $siteRoot): string
    {
        $conn = trim((string)($entry['connectionString'] ?? ''));
        if ($conn === '') {
            return '';
        }

        // [env:VAR] → secret from the environment.
        $conn = preg_replace_callback('/\[env:([A-Za-z0-9_]+)\]/', static function ($m) {
            $v = $_ENV[$m[1]] ?? $_SERVER[$m[1]] ?? getenv($m[1]);
            return $v === false ? '' : (string)$v;
        }, $conn) ?? $conn;

        // [relative/path] → absolute filesystem path under the site root.
        $root = rtrim(str_replace('\\', '/', $siteRoot), '/');
        $conn = preg_replace_callback('/\[([^\]]+)\]/', static function ($m) use ($root) {
            $inner = trim($m[1]);
            if (strcasecmp($inner, 'path') === 0) {
                return $root . '/';
            }
            return $root . '/' . ltrim($inner, '/');
        }, $conn) ?? $conn;

        // Already a PDO DSN — use as-is.
        if (preg_match('/^(sqlite|odbc|mysql|sqlsrv|pgsql):/i', $conn)) {
            return $conn;
        }

        // OLEDB → convert. Access (Jet/ACE or .mdb/.accdb) becomes an ODBC DSN.
        if (self::isOleDbConnectionString($conn)) {
            $dataSource = '';
            foreach (explode(';', $conn) as $part) {
                $part = trim($part);
                if (stripos($part, 'data source=') === 0) {
                    $dataSource = trim(substr($part, strlen('data source=')));
                    break;
                }
            }
            $lower = strtolower($conn);
            if ($dataSource !== '' && (
                strpos($lower, 'jet.oledb') !== false ||
                strpos($lower, 'ace.oledb') !== false ||
                preg_match('/\.(mdb|accdb)$/i', $dataSource)
            )) {
                return 'odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=' . $dataSource;
            }
            // Other OLEDB providers (e.g. SQL Server) — not a logical runtime
            // connection here; hand back unchanged.
            return $conn;
        }

        return $conn;
    }

    /**
     * Build DSN from separate PATH and DRIVER environment variables
     *
     * Handles patterns like:
     *   CONN_USERS_PATH=/db/cmausers.mdb
     *   CONN_USERS_DRIVER=Microsoft Access Driver (*.mdb, *.accdb)
     *
     * @param string $configKey Base config key (e.g., 'conn_users')
     * @return string DSN string or empty if not configured
     */
    private static function buildDsnFromEnv(string $configKey): string
    {
        // Try uppercase version (CONN_USERS_PATH) as environment variables are typically uppercase
        $envPrefix = strtoupper($configKey);
        $path = \App\Library\Application::get($envPrefix . '_path', '');

        if (empty($path)) {
            return '';
        }

        $driver = \App\Library\Application::get(
            $envPrefix . '_driver',
            'Microsoft Access Driver (*.mdb, *.accdb)'
        );

        // Resolve relative path to absolute path
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        if (!empty($documentRoot) && strpos($path, '/') === 0 && !file_exists($path)) {
            $resolvedPath = rtrim($documentRoot, '/\\') . $path;
            if (file_exists($resolvedPath)) {
                $path = $resolvedPath;
            }
        }

        // Build ODBC DSN
        return "odbc:Driver={{$driver}};DBQ={$path}";
    }

    /**
     * Create and configure a PDO connection
     *
     * @param string $dsn Database connection string
     * @param string $name Connection name (for error messages)
     * @param bool $pooled True for the shared pool handle (persistence per
     *                     usePersistentConnection()); false for newConnection(),
     *                     which is never persistent
     * @return PDO Configured PDO connection
     * @throws PDOException If connection fails
     */
    private static function createPDOConnection(string $dsn, string $name, bool $pooled = true): PDO
    {
        // Detect driver from DSN
        $driver = 'unknown';
        if (preg_match('/^(\w+):/', $dsn, $matches)) {
            $driver = $matches[1];
        }

        // Fix #336: ODBC drivers require backslashes on Windows
        if ($driver === 'odbc' && DIRECTORY_SEPARATOR === '\\') {
            $dsn = str_replace('/', '\\', $dsn);
        }

        // Onthoud met welke DSN deze poolsleutel is geopend. Nodig voor
        // dsnForConnection(): een OLEDB-string komt in de pool onder een
        // gehashte sleutel te staan en is daarna nergens meer te herleiden,
        // terwijl native odbc_*-uitvragen die DSN wél nodig hebben.
        if ($pooled) {
            self::$openedDsns[strtolower($name)] = $dsn;
        }

        // Persistent of niet: zie usePersistentConnection(). MS Access (standaard, auto):
        // persistent, behalve kort na een schrijfactie op dat bestand, want de Jet/ACE-driver
        // houdt per verbinding een leescache vast. Binnen één request blijft de pool in
        // getConnection() één handle per naam geven. newConnection() vraagt altijd een eigen,
        // niet-persistente verbinding.
        $persistent = $pooled && self::usePersistentConnection($dsn);
        if (!$persistent && $driver === 'odbc' && self::isAccessDsn($dsn)) {
            self::holdAccessEngine($dsn);
        }

        try {
            // Een vergrendelde Access-database (compact, back-up, exclusief open door een
            // ander proces) gaat na een korte pauze meestal weer open: zie withLockRetry().
            $connectStart = hrtime(true);
            // Access: AccessPdo houdt de schrijfacties bij (schrijfstempel, vastleggen aan het eind van het request)
            $isAccess = $driver === 'odbc' && self::isAccessDsn($dsn);
            $conn = self::withLockRetry(static fn () => $isAccess
                ? new AccessPdo($dsn, null, null, [PDO::ATTR_PERSISTENT => $persistent])
                : new PDO($dsn, null, null, [PDO::ATTR_PERSISTENT => $persistent]));
            if ($conn instanceof AccessPdo) {
                $conn->volgSchrijfacties($dsn);
            }
            self::$stats['connects']++;
            self::$stats['connect_ms'] += (hrtime(true) - $connectStart) / 1e6;
            $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $conn->setAttribute(PDO::ATTR_TIMEOUT, (int) Settings::get('db_connect_timeout'));

            // Get actual driver (may differ from DSN prefix)
            $actualDriver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

            // Configure prepared statements based on driver
            if ($actualDriver === 'odbc') {
                try {
                    $conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
                } catch (\PDOException $e) {
                    // ODBC may not support this attribute
                }
            } else {
                $conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
            }

            // Configure timeouts based on driver
            if ($actualDriver === 'mysql') {
                $conn->exec('SET SESSION max_execution_time = ' . ((int) Settings::get('db_query_timeout') * 1000));
            } elseif ($actualDriver === 'sqlsrv') {
                $conn->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, (int) Settings::get('db_query_timeout'));
            } elseif ($actualDriver === 'pgsql') {
                $conn->exec('SET statement_timeout = ' . ((int) Settings::get('db_query_timeout') * 1000));
            }

            return $conn;

        } catch (PDOException $e) {
            self::$lastError = $e->getMessage();
            $source = $GLOBALS['_db_config_source'] ?? '';
            throw new PDOException(
                "Database connection '$name' failed.\n" .
                "Driver: $driver\n" .
                "DSN: " . preg_replace('/(password|pwd)=[^;]*/i', '$1=***', $dsn) . "\n" .
                "Config: " . ($source !== ''
                    ? $source
                    : 'no usable databases.json — built-in Access default') . "\n" .
                "Error: " . $e->getMessage(),
                (int)$e->getCode(),
                $e
            );
        }
    }

    /**
     * Get repository/read-only database connection
     *
     * @deprecated Use getConnection('rep') instead
     * @return PDO The repository database connection
     */
    public static function getRepConnection(): PDO
    {
        return self::getConnection('rep');
    }

    /**
     * Get a named database connection
     *
     * @deprecated Use getConnection($name) instead
     * @param string|PDO|resource|null $connection Connection name or existing connection
     * @return PDO|resource Database connection
     */
    public static function getNamedConnection($connection)
    {
        return self::getConnection($connection);
    }

    /**
     * De omgekeerde weg van getConnection(): bij welke logische naam hoort deze
     * al geopende PDO? Null als hij niet uit de pool komt.
     *
     * Nodig omdat een PDO-handle zelf niet vertelt uit welke database hij komt.
     * Wie alleen het object heeft (SchemaHelper krijgt dat van veel aanroepers)
     * kan zonder deze weg de bijbehorende DSN niet vinden, en gokken op 'data'
     * levert het schema van de VERKEERDE database — met de query even later op
     * de juiste. Zie SchemaHelper::getNativeOdbc().
     *
     * Opent niets en verandert niets aan de pool: alleen identiteitsvergelijking
     * op wat al open is.
     *
     * @param PDO|resource|string|null $conn
     * @return string|null Logische naam (data/users/rep/...), of null
     */
    public static function nameForConnection($conn): ?string
    {
        if (is_string($conn)) {
            $name = strtolower(trim($conn));
            return $name === '' ? null : (self::$connectionAliases[$name] ?? $name);
        }
        if (!($conn instanceof PDO)) {
            return null;
        }
        foreach (self::$namedConnections as $name => $pooled) {
            if ($pooled === $conn) {
                return (string)$name;
            }
        }
        // Legacy statics: 'data' en 'rep' worden ook buiten de pool bijgehouden.
        if (self::$connData !== null && self::$connData === $conn) {
            return 'data';
        }
        if (self::$connRep !== null && self::$connRep === $conn) {
            return 'rep';
        }
        return null;
    }

    /**
     * De DSN die bij deze verbinding hoort — voor code die náást PDO een eigen
     * kanaal opent, zoals de native odbc_tables()/odbc_columns()-uitvragen van
     * SchemaHelper. '' betekent: niet vast te stellen.
     *
     * Dat lege antwoord is het punt van deze methode. Wie de DSN niet kan
     * herleiden en dan maar 'data' pakt, leest het schema van een ANDERE
     * database dan waar de query op draait. Precies dat gebeurde: het schema
     * kwam uit pdodomain.mdb, de query ging naar CMAusers.mdb, en de
     * kolomcontrole in cma/login.php antwoordde over de verkeerde tabel.
     *
     * Herkent drie vormen:
     *  - een logische naam uit databases.json (data/users/rep, incl. aliassen);
     *  - een al geopende verbinding (ook een OLEDB-string, die onder een
     *    gehashte poolsleutel staat — vandaar $openedDsns);
     *  - een rauwe connectiestring: OLEDB wordt omgezet, een PDO-DSN gaat
     *    er ongewijzigd doorheen. De CMA-tools geven dit door via
     *    CmaRepository::getResolvedConnectionString().
     *
     * @param PDO|string|null $connection
     */
    public static function dsnForConnection($connection): string
    {
        if ($connection instanceof PDO) {
            $name = self::nameForConnection($connection);
            if ($name === null) {
                return '';
            }
            return self::$openedDsns[strtolower($name)] ?? self::getDsn($name);
        }

        if (!is_string($connection) || trim($connection) === '') {
            return '';
        }
        $connection = trim($connection);

        // Logische naam? Dan wint databases.json.
        $dsn = self::getDsn($connection);
        if ($dsn !== '') {
            return $dsn;
        }

        if (self::isOleDbConnectionString($connection)) {
            $dataSource = self::oleDbDataSource($connection);
            return $dataSource === ''
                ? ''
                : 'odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=' . $dataSource;
        }

        // Al een PDO-DSN. Bewust een vaste lijst voorvoegsels: een kaal
        // Windows-pad ("C:\db\x.mdb") ziet er met /^\w+:/ ook uit als een DSN.
        if (preg_match('/^(odbc|sqlite|mysql|sqlsrv|pgsql|dblib|mssql):/i', $connection)) {
            return $connection;
        }

        return '';
    }

    /**
     * Execute query and return single record
     *
     * Equivalent to ASP's lib_executeSingleRecordSQL for SELECT queries
     *
     * @param string $sql SQL query
     * @param array $params Query parameters (for prepared statements)
     * @param bool $useRepConnection Use replication connection (default: false)
     * @return array|null Associative array of column => value, or null if no record
     */
    public static function executeSingleRecord(string $sql, array $params = [], bool $useRepConnection = false): ?array
    {
        try {
            $conn = $useRepConnection ? self::getRepConnection() : self::getConnection();
            $stmt = self::prepareAndExecute($conn, $sql, $params);
            $result = $stmt->fetch();

            return $result !== false ? self::convertRowEncoding($conn, $result) : null;
        } catch (PDOException $e) {
            self::fail($sql, $params, $e);
        }
    }

    /**
     * Execute query and return all records
     *
     * @param string $sql SQL query
     * @param array $params Query parameters (for prepared statements)
     * @param bool $useRepConnection Use replication connection (default: false)
     * @return array Array of associative arrays (rows)
     */
    public static function executeQuery(string $sql, array $params = [], bool $useRepConnection = false): array
    {
        try {
            $conn = $useRepConnection ? self::getRepConnection() : self::getConnection();
            $stmt = self::prepareAndExecute($conn, $sql, $params);
            return self::convertRowsEncoding($conn, $stmt->fetchAll());
        } catch (PDOException $e) {
            self::fail($sql, $params, $e);
        }
    }

    /**
     * Log SQL debug information
     *
     * @param string $message Debug message
     * @param string $sql Optional SQL query to log
     * @return void
     */
    private static function debugSQL(string $message, string $sql = ''): void
    {
        // Check if debug is enabled (cached for performance)
        if (self::$sqlDebugEnabled === null) {
            self::$sqlDebugEnabled = Application::get('sql_debug', false);
        }

        if (!self::$sqlDebugEnabled) {
            return;
        }

        // Initialize log file if not already done
        static $logInitialized = false;
        if (!$logInitialized) {
            try {
                Log::init('.logs/sql/sql_debug.log');
                $logInitialized = true;
            } catch (\Exception $e) {
                // If log init fails, write directly to file
                error_log("SQL Debug (log init failed): " . $e->getMessage());
            }
        }

        // Write log entry
        try {
            Log::writeLine(date('Y-m-d H:i:s') . ' - ' . $message);
            if ($sql !== '') {
                Log::writeLine('SQL: ' . $sql);  // Log full SQL, not truncated
            }
        } catch (\Exception $e) {
            // Fallback to direct file write. If the fallback also can't
            // write, fall back further to error_log() so the developer
            // still sees the SQL trace they enabled — silent failure
            // here would defeat the whole point of sql_debug mode.
            $logPath = __DIR__ . '/../../.logs/sql/sql_debug.log';
            $logDir  = dirname($logPath);
            $line    = date('Y-m-d H:i:s') . ' - ' . $message . "\n" . ($sql ? 'SQL: ' . $sql . "\n" : '');
            if ((is_dir($logDir) || @mkdir($logDir, 0755, true))
                && @file_put_contents($logPath, $line, FILE_APPEND) !== false) {
                return;
            }
            error_log('Database::debugSQL fallback unwritable (' . $logPath . '): ' . trim($line));
        }
    }

    /**
     * Log SQL query to file for performance analysis.
     * Enable via SQL_LOG_ENABLED=true in .env
     * Output file: SQL_LOG_FILE (default: sql_queries.log in site root)
     * Format: CSV with timestamp, duration_ms, connection, page, SQL
     */
    private static function logSQL(?float $startTime, string $sql, $connection = null, bool $isError = false): void
    {
        // Lazy-init from .env on first call
        if (self::$sqlLogEnabled === null) {
            self::$sqlLogEnabled = (bool) Settings::get('sql_log_enabled');
            if (self::$sqlLogEnabled) {
                $file = (string) Settings::get('sql_log_file');
                $siteRoot = rtrim($_SERVER['DOCUMENT_ROOT'] ?? __DIR__ . '/../..', '/');
                if ($file && $file !== '') {
                    // Relatief pad = vanaf de siteroot, niet vanaf de werkmap van het script.
                    // Zie de toelichting bij Profiler::init(): met de kale waarde in fopen()
                    // landde "logs/sql_queries.log" ergens anders zodra het verzoek uit /cma/
                    // kwam, en moest je wel een machine-specifiek absoluut pad opgeven.
                    self::$sqlLogFile = self::isAbsoluutPad($file)
                        ? $file
                        : $siteRoot . '/' . ltrim($file, '/\\');
                } else {
                    self::$sqlLogFile = $siteRoot . '/sql_queries.log';
                }
            }
        }

        if (!self::$sqlLogEnabled || $startTime === null) {
            return;
        }

        $durationMs = round((microtime(true) - $startTime) * 1000, 1);

        // Determine connection name
        $connName = 'data';
        if (is_string($connection) && !empty($connection)) {
            $connName = $connection;
        }

        // Normalize SQL for logging (collapse whitespace, trim)
        $logSql = trim(preg_replace('/\s+/', ' ', $sql) ?? $sql);

        // Build CSV line: timestamp;duration_ms;connection;page;error;sql
        $page = $_SERVER['REQUEST_URI'] ?? 'CLI';
        $line = implode("\t", [
            date('Y-m-d H:i:s'),
            $durationMs,
            $connName,
            strtok($page, '?'),  // Page without query string
            $isError ? 'ERROR' : '',
            $logSql
        ]) . "\n";

        // The performance log is opt-in (SQL_LOG_ENABLED=true). If the
        // operator turns it on but the configured path isn't writable,
        // failing silently means hours of debugging "why are no queries
        // being logged?" — surface it once per request to error_log.
        if (@file_put_contents(self::$sqlLogFile, $line, FILE_APPEND | LOCK_EX) === false) {
            static $warned = false;
            if (!$warned) {
                error_log('Database::logSQL could not write to ' . self::$sqlLogFile . ' (SQL_LOG_ENABLED=true but path unwritable)');
                $warned = true;
            }
        }
    }

    /**
     * Encode SQL text for the ANSI Access ODBC driver.
     *
     * The Jet/ACE ODBC driver is an ANSI driver: it interprets the bytes it receives as
     * Windows-1252. PHP strings are UTF-8, so without conversion a literal like 'één'
     * arrives as the bytes C3 A9 C3 A9 6E and is stored as the characters "Ã©Ã©n". Reads
     * then look correct in PHP only because the same bytes come back, while any Unicode
     * reader of the same database (Access, classic ASP) shows mojibake and every accented
     * character occupies two or three stored characters. This is the mirror image of
     * convertRowEncoding(): UTF-8 in, Windows-1252 out.
     *
     * Characters outside Windows-1252 become '?', or, with the setting db_unicode_codes, the
     * numeric code &#NNN; (plain ASCII, so the ANSI driver stores it intact; fromOdbc() turns it
     * back into the character). Text that is not valid UTF-8 (already Windows-1252) is passed
     * through unchanged, so double conversion cannot happen.
     */
    public static function encodeForOdbc(string $sql): string
    {
        if ($sql === '' || !preg_match('/[\x80-\xFF]/', $sql) || !mb_check_encoding($sql, 'UTF-8')) {
            return $sql;
        }
        if (preg_match(self::OUTSIDE_CP1252, $sql) && self::unicodeCodesEnabled()) {
            $sql = self::toUnicodeCodes($sql);
        }
        return mb_convert_encoding($sql, 'Windows-1252', 'UTF-8');
    }

    /** One UTF-8 character that Windows-1252 cannot hold (U+0000-U+00FF and the 27 extra signs of that code page can). */
    private const OUTSIDE_CP1252 = '/[^\x{0000}-\x{00FF}\x{20AC}\x{201A}\x{0192}\x{201E}\x{2026}\x{2020}\x{2021}\x{02C6}\x{2030}\x{0160}\x{2039}\x{0152}\x{017D}\x{2018}\x{2019}\x{201C}\x{201D}\x{2022}\x{2013}\x{2014}\x{02DC}\x{2122}\x{0161}\x{203A}\x{0153}\x{017E}\x{0178}]/u';

    private static ?bool $unicodeCodes = null;

    /** Overrides the setting db_unicode_codes (tests, data conversions); null follows the setting again. */
    public static function setUnicodeCodes(?bool $enabled): void
    {
        self::$unicodeCodes = $enabled;
    }

    public static function unicodeCodesEnabled(): bool
    {
        return self::$unicodeCodes ?? (bool) Settings::get('db_unicode_codes');
    }

    /** Replaces every character outside Windows-1252 in a UTF-8 text by &#NNN;. */
    public static function toUnicodeCodes(string $utf8): string
    {
        return (string) preg_replace_callback(self::OUTSIDE_CP1252, static fn(array $m): string => '&#' . mb_ord($m[0], 'UTF-8') . ';', $utf8);
    }

    /**
     * One text value as read from an ODBC (Access) database, as UTF-8: the mirror of encodeForOdbc().
     * With db_unicode_codes the codes &#NNN; of characters outside Windows-1252 become the character again.
     * Other codes (&#39;, &#233;, &#8364;) stay as they are: those characters are never stored as a code.
     */
    public static function fromOdbc(string $value): string
    {
        if ($value !== '' && !mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }
        if (!str_contains($value, '&#') || !self::unicodeCodesEnabled()) {
            return $value;
        }
        return (string) preg_replace_callback('/&#([0-9]{3,7});/', static function (array $m): string {
            $code = (int) $m[1];
            if ($code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
                return $m[0];
            }
            $char = (string) mb_chr($code, 'UTF-8');
            return preg_match(self::OUTSIDE_CP1252, $char) ? $char : $m[0];
        }, $value);
    }

    /**
     * Apply encodeForOdbc() to the string values of a bound-parameter array when the
     * connection is ODBC (Access). Other drivers get the parameters untouched.
     */
    private static function paramsForDriver(PDO $conn, array $params): array
    {
        if (empty($params) || $conn->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'odbc') {
            return $params;
        }
        foreach ($params as $k => $v) {
            if (is_string($v)) {
                $params[$k] = self::encodeForOdbc($v);
            }
        }
        return $params;
    }

    /** Longest text (in bytes, as sent) that PDO_ODBC binds to Access unharmed. */
    private const ODBC_MAX_PARAM = 4000;

    /**
     * The SQL and the parameters as this driver must get them.
     *
     * A text longer than ODBC_MAX_PARAM goes into the SQL as a literal instead of a bound parameter: PDO_ODBC stores a longer one in Access
     * as exactly 8000 characters, cut off or filled up with other contents of the memory, and reports no error. A literal has no such limit.
     *
     * @return array{0: string, 1: array}
     */
    private static function sqlEnParamsForDriver(PDO $conn, string $sql, array $params): array
    {
        $sql = self::forDriver($conn, $sql);
        $params = self::paramsForDriver($conn, $params);
        return $conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'odbc' ? self::langeParamsInSql($sql, $params) : [$sql, $params];
    }

    /**
     * Replaces the placeholders of texts longer than ODBC_MAX_PARAM by a literal; the other parameters stay bound. No database, so testable.
     *
     * @return array{0: string, 1: array}
     */
    public static function langeParamsInSql(string $sql, array $params): array
    {
        $lang = array_filter($params, static fn($v): bool => is_string($v) && strlen($v) > self::ODBC_MAX_PARAM);
        if ($lang === []) {
            return [$sql, $params];
        }
        $opNaam = !array_is_list($params);
        $nr = 0;
        $vervangen = [];
        // Quoted texts and [names] are skipped whole: a ? or : in there is no placeholder.
        $sql = preg_replace_callback('/\'(?:[^\']++|\'\')*+\'|"(?:[^"]++|"")*+"|\[[^\]]*\]|\?|(?<!:):[a-z_]\w*/i', static function (array $m) use ($lang, $opNaam, &$nr, &$vervangen): string {
            $sleutel = null;
            if ($m[0] === '?' && !$opNaam) {
                $sleutel = $nr++;
            } elseif ($m[0][0] === ':' && $opNaam) {
                $sleutel = array_key_exists($m[0], $lang) ? $m[0] : substr($m[0], 1);
            }
            if ($sleutel === null || !array_key_exists($sleutel, $lang)) {
                return $m[0];
            }
            $vervangen[$sleutel] = true;
            return self::odbcLiteral($lang[$sleutel]);
        }, $sql);
        if ($sql === null || count($vervangen) !== count($lang)) {
            throw new \RuntimeException('Een tekst van meer dan ' . self::ODBC_MAX_PARAM . ' tekens is niet in de SQL te zetten: geen plaats gevonden voor parameter '
                . implode(', ', array_keys(array_diff_key($lang, $vervangen))));
        }
        $params = array_diff_key($params, $vervangen);
        return [$sql, $opNaam ? $params : array_values($params)];
    }

    /**
     * A text as an Access literal. Before PHP 8.4 the parser of PDO takes a quote after a backslash for an escaped one and then loses track
     * of where the text ends; there such backslashes go in as String(n, Chr(92)). Access refuses more than about a hundred of those in one
     * statement ("te complex"), so PHP 8.4 and later get the plain literal.
     */
    public static function odbcLiteral(string $tekst, int $phpVersie = PHP_VERSION_ID): string
    {
        $literal = str_replace("'", "''", $tekst) . "'";
        if ($phpVersie < 80400) {
            $literal = preg_replace_callback("/\\\\+(?=')/", static fn(array $m): string => "' & String(" . strlen($m[0]) . ", Chr(92)) & '", $literal);
        }
        return "'" . $literal;
    }

    /**
     * Convert Windows-1252 encoded strings to UTF-8 in fetch results
     *
     * Access ODBC returns Windows-1252 encoded strings. This method converts
     * them to UTF-8 for consistent handling throughout the application.
     *
     * @param PDO $conn PDO connection to check driver type
     * @param array|false $row Single row or false
     * @return array|false Converted row or false
     */
    private static function convertRowEncoding(PDO $conn, $row)
    {
        if ($row === false || !is_array($row)) {
            return $row;
        }
        if ($conn->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'odbc') {
            return $row;
        }
        foreach ($row as $key => &$value) {
            if (is_string($value)) {
                $value = self::fromOdbc($value);
            }
        }
        unset($value);
        return $row;
    }

    /**
     * Convert Windows-1252 encoded strings to UTF-8 in multiple rows
     *
     * @param PDO $conn PDO connection to check driver type
     * @param array $rows Array of rows
     * @return array Converted rows
     */
    private static function convertRowsEncoding(PDO $conn, array $rows): array
    {
        if (empty($rows) || $conn->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'odbc') {
            return $rows;
        }
        foreach ($rows as &$row) {
            foreach ($row as $key => &$value) {
                if (is_string($value)) {
                    $value = self::fromOdbc($value);
                }
            }
            unset($value);
        }
        unset($row);
        return $rows;
    }

    /**
     * Set ODBC execution mode
     *
     * Controls how ODBC (Access) queries are executed:
     * - 'pdo': Use PDO ODBC driver (default, recommended)
     * - 'native': Use native odbc_* functions (for complex queries)
     *
     * Usage:
     *   Database::setOdbcMode('native');  // Switch to native ODBC
     *   Database::setOdbcMode('pdo');     // Switch back to PDO (default)
     *
     * Can also be set via Application::set('odbc_mode', 'native')
     *
     * @param string $mode 'pdo' or 'native'
     * @return void
     */
    public static function setOdbcMode(string $mode): void
    {
        if (!in_array($mode, ['pdo', 'native'], true)) {
            throw new \InvalidArgumentException("Invalid ODBC mode: $mode. Use 'pdo' or 'native'");
        }
        self::$odbcMode = $mode;
    }

    /**
     * Get current ODBC execution mode
     *
     * @return string Current mode: 'pdo' or 'native'
     */
    /** Een native ODBC-verbinding: vanaf PHP 8.4 een Odbc\Connection-object, daarvoor een resource. */
    private static function isNativeOdbc($conn): bool
    {
        return (is_object($conn) && get_class($conn) === 'Odbc\Connection') // de klasse bestaat pas vanaf PHP 8.4
            || (is_resource($conn) && get_resource_type($conn) === 'odbc link');
    }

    public static function getOdbcMode(): string
    {
        // Check Application setting as override
        $appMode = Application::get('odbc_mode', '');
        if ($appMode !== '' && in_array($appMode, ['pdo', 'native'], true)) {
            return $appMode;
        }
        return self::$odbcMode;
    }

    /**
     * Open a recordset for reading
     *
     * Equivalent to ASP's lib_openRS() function
     * Returns a RecordSet object populated with query results.
     *
     * ADO Cursor Types:
     * - 0 (adOpenForwardOnly): Forward-only, non-scrollable (default)
     * - 1 (adOpenKeyset): Scrollable, reflects changes
     * - 2 (adOpenDynamic): Scrollable, fully dynamic
     * - 3 (adOpenStatic): Scrollable, static snapshot
     *
     * Usage:
     *   $rs = Database::openRS('SELECT * FROM users', 'data');
     *   while (!$rs->eof()) {
     *       echo $rs->fields['name'];
     *       $rs->moveNext();
     *   }
     *
     * @param string $sql SQL query
     * @param mixed $connection Connection string or PDO object (optional)
     * @param int|null $cursorType Cursor type constant (null = forward-only)
     * @return RecordSet|null RecordSet on success, null on error
     */
    public static function openRS($sql, $connection = null, ?int $cursorType = null, ?int $lockType = null): ?RecordSet
    {
        // Support ASP-style by-ref calling pattern: openRS($rs, $sql, $conn, $cursor)
        // Detect by checking if $sql is not a string (null or RecordSet) and $connection is a string that looks like SQL
        if (!is_string($sql) && is_string($connection)) {
            // Shift arguments: ($rs, $sql, $conn, $cursor) -> ($sql, $conn, $cursor)
            $sql = $connection;
            $connection = $cursorType !== null ? (is_string($cursorType) ? $cursorType : null) : null;
            // Re-read connection from the original 3rd argument
            $args = func_get_args();
            $connection = $args[2] ?? null;
            $cursorType = isset($args[3]) ? (int)$args[3] : null;
        }
        if (!is_string($sql)) {
            self::$lastError = 'openRS: invalid SQL argument';
            return null;
        }
        $sqlLogStart = self::$sqlLogEnabled ? microtime(true) : null;
        try {
            // Handle native ODBC connection objects specially
            if (is_object($connection) && self::isNativeOdbc($connection)) {
                $result = self::openRSNativeODBC($sql, $connection, $cursorType);
                self::logSQL($sqlLogStart, $sql, $connection);
                return $result;
            }

            // Use unified getConnection() for everything else
            // This handles: null, '', 'data', 'rep', 'users', PDO objects, etc.
            $conn = self::getConnection($connection);

            // Track the connection name (for native ODBC fallback)
            $connectionName = 'data';
            if (is_string($connection) && !empty($connection)) {
                $connectionName = strtolower($connection);
            } elseif ($connection instanceof PDO) {
                // Detect which pooled connection this PDO object is
                if ($connection === self::$connRep || (isset(self::$namedConnections['rep']) && $connection === self::$namedConnections['rep'])) {
                    $connectionName = 'rep';
                } elseif (isset(self::$namedConnections['users']) && $connection === self::$namedConnections['users']) {
                    $connectionName = 'users';
                }
                // Check other named connections
                foreach (self::$namedConnections as $name => $pooledConn) {
                    if ($connection === $pooledConn) {
                        $connectionName = $name;
                        break;
                    }
                }
            }

            // Access kent geen OFFSET: de query vraagt offset+limit rijen en de RecordSet slaat de eerste $offset over (zie SQL::splitAccessOffset)
            $rsOffset = 0;
            if (SQL::dialect($conn) === SQL::DIALECT_ACCESS) {
                [$sql, $rsOffset] = SQL::splitAccessOffset($sql);
            }

            // Process SQL (handle any VBScript-style SQL modifications)
            $sqlBefore = $sql;
            $sql = SQL::processSQL($conn, $sql);

            // Debug logging
            if ($sqlBefore !== $sql) {
                self::debugSQL("SQL PROCESSED", "Before: " . $sqlBefore . "\n\nAfter: " . $sql);
            }

            // Execute query
            $driver = $conn->getAttribute(\PDO::ATTR_DRIVER_NAME);
            self::debugSQL("Executing query with driver: " . $driver, $sql);

            // Determine if scrollable cursor
            // Forward-only (0 or null) = non-scrollable
            // All other types (1=Keyset, 2=Dynamic, 3=Static) = scrollable
            $scrollable = ($cursorType !== null && $cursorType !== 0);

            // For ODBC (Access), check the odbc_mode setting to determine execution method
            // - 'pdo' (default): Use PDO ODBC driver
            // - 'native': Use native odbc_* functions (for complex queries that fail with PDO)
            $odbcMode = self::getOdbcMode();
            // De native route verbindt met de DSN uit de Application-globals (conn_data …). Zet de site die niet, dan is er geen
            // native verbinding te maken: meteen de PDO-verbinding, in plaats van per aanroep eerst twee mislukte odbc_connect-pogingen.
            $configKey = self::$connectionConfigKeys[$connectionName] ?? $connectionName;
            $dsn = '';
            if ($driver === 'odbc' && $odbcMode === 'native' && extension_loaded('odbc')) {
                $dsn = (string) \App\Library\Application::get($configKey, '');
                if ($dsn === '') {
                    $dsn = self::buildDsnFromEnv($configKey);
                }
            }
            if ($dsn !== '') {
                self::debugSQL("Using NATIVE ODBC mode (odbc_mode=$odbcMode)");

                self::debugSQL("Using connection: $connectionName (configKey: $configKey)");

                $odbcConn = self::nativeOdbc($dsn);

                if ($odbcConn) {
                    self::debugSQL("Native ODBC connection ready, executing query");

                    // Execute using native ODBC
                    $odbcResult = self::odbcExecWithLockRetry($odbcConn, $sql);

                    if ($odbcResult) {
                        // Raise odbc_longreadlen so odbc_result() returns LONG/MEMO columns in
                        // full — the default (~4096) silently truncates Access MEMO fields.
                        @odbc_longreadlen($odbcResult, 1048576);
                        self::debugSQL("Native ODBC execution successful!");

                        // Fetch all data into an array
                        $data = [];
                        $numCols = odbc_num_fields($odbcResult);

                        // Try to get field names - if this fails due to ambiguous columns,
                        // we'll fall back to numeric indices
                        $fieldNames = [];
                        $useNumericIndices = false;

                        for ($i = 1; $i <= $numCols; $i++) {
                            try {
                                $fieldName = @odbc_field_name($odbcResult, $i);
                                if ($fieldName === false) {
                                    self::debugSQL("Failed to get field name for column $i, using numeric indices");
                                    $useNumericIndices = true;
                                    break;
                                }
                                $fieldNames[] = $fieldName;
                            } catch (\Exception $e) {
                                self::debugSQL("Exception getting field names: " . $e->getMessage());
                                $useNumericIndices = true;
                                break;
                            }
                        }

                        // Fetch rows using odbc_fetch_row + odbc_result (more reliable for MS Access)
                        // odbc_fetch_into can fail with boolean/binary fields
                        $rowNum = 0;
                        while (@odbc_fetch_row($odbcResult)) {
                            $rowData = [];
                            for ($i = 1; $i <= $numCols; $i++) {
                                // Use @ to suppress warnings on problematic fields
                                $value = @odbc_result($odbcResult, $i);
                                if ($value === false) {
                                    // Check if it's an actual false value or an error
                                    $err = odbc_error();
                                    if ($err) {
                                        // Error fetching this field - use null
                                        $value = null;
                                    }
                                }
                                // Convert Windows-1252 (Access default) to UTF-8
                                if (is_string($value)) {
                                    $value = self::fromOdbc($value);
                                }
                                $rowData[] = $value;
                            }

                            if ($useNumericIndices) {
                                // Use numeric indices directly
                                $data[] = $rowData;
                            } else {
                                // Map to field names
                                $row = [];
                                for ($i = 0; $i < $numCols; $i++) {
                                    $row[$fieldNames[$i]] = $rowData[$i];
                                }
                                $data[] = $row;
                            }
                            $rowNum++;
                        }

                        odbc_free_result($odbcResult);
                        // Don't close connection - it's pooled for reuse

                        // Create an ArrayIterator that RecordSet can work with
                        $stmt = new \ArrayIterator($data);
                        self::debugSQL("Converted ODBC result to array: {$rowNum} rows" . ($useNumericIndices ? " (numeric indices)" : " (named fields)"));

                        // Return RecordSet with array data
                        self::logSQL($sqlLogStart, $sql, $connection);
                        return new RecordSet($stmt, $scrollable, true, $rsOffset); // true = array mode
                    } else {
                        $odbcError = odbc_errormsg($odbcConn);
                        // Don't close connection - it's pooled for reuse
                        self::debugSQL("Native ODBC execution failed: " . $odbcError);
                        // Store SQL for ErrorHandler display
                        self::$lastError = "Native ODBC error: " . $odbcError;
                        self::$lastSQL = $sql;
                        throw new \PDOException("Native ODBC error: " . $odbcError);
                    }
                } else {
                    self::debugSQL("Native ODBC connection failed, falling back to PDO");
                }
            }

            // Standard PDO prepare/execute (default mode, or fallback from native ODBC)
            if ($driver === 'odbc') {
                self::debugSQL("Using PDO ODBC mode (odbc_mode=" . self::getOdbcMode() . ")");
            } else {
                self::debugSQL("Using PDO::prepare() + execute()");
            }
            $rsStart = hrtime(true);
            try {
                $stmt = self::withLockRetry(static function () use ($conn, $sql) {
                    $stmt = $conn->prepare($sql);
                    $stmt->execute();
                    self::naUitvoeren($conn, $stmt);
                    return $stmt;
                });
            } finally {
                self::countQuery($rsStart, $sql);
            }

            // Create RecordSet object with PDOStatement
            self::debugSQL("Query executed successfully");
            self::logSQL($sqlLogStart, $sql, $connection);
            return new RecordSet($stmt, $scrollable, false, $rsOffset);
        } catch (\Exception $e) {
            self::debugSQL("EXCEPTION: " . $e->getMessage(), $sql);
            self::logSQL($sqlLogStart, $sql, $connection, true);
            self::fail($sql, [], $e);
        }
    }

    /**
     * Open recordset using native ODBC connection
     *
     * @param string $sql SQL query
     * @param mixed $odbcConn Native ODBC connection (Odbc\Connection object)
     * @param int|null $cursorType Cursor type constant (null = forward-only)
     * @return RecordSet|null RecordSet object or null on error
     */
    private static function openRSNativeODBC(string $sql, $odbcConn, ?int $cursorType = null): ?RecordSet
    {
        try {
            self::debugSQL("Using native ODBC connection", $sql);

            // Determine if scrollable cursor
            $scrollable = ($cursorType !== null && $cursorType !== 0);

            // Execute using native ODBC
            $odbcResult = self::odbcExecWithLockRetry($odbcConn, $sql);

            if ($odbcResult) {
                // Raise odbc_longreadlen so odbc_result() returns LONG/MEMO columns in
                // full — the default (~4096) silently truncates Access MEMO fields.
                @odbc_longreadlen($odbcResult, 1048576);
                self::debugSQL("Native ODBC execution successful!");

                // Fetch all data into an array
                $data = [];
                $numCols = odbc_num_fields($odbcResult);

                // Get field names
                $fieldNames = [];
                $useNumericIndices = false;

                for ($i = 1; $i <= $numCols; $i++) {
                    try {
                        $fieldName = @odbc_field_name($odbcResult, $i);
                        if ($fieldName === false) {
                            self::debugSQL("Failed to get field name for column $i, using numeric indices");
                            $useNumericIndices = true;
                            break;
                        }
                        $fieldNames[] = $fieldName;
                    } catch (\Exception $e) {
                        self::debugSQL("Exception getting field names: " . $e->getMessage());
                        $useNumericIndices = true;
                        break;
                    }
                }

                // Fetch rows using odbc_fetch_row + odbc_result (more reliable for MS Access)
                // odbc_fetch_into can fail with boolean/binary fields due to casting issues
                $rowNum = 0;
                while (@odbc_fetch_row($odbcResult)) {
                    $rowData = [];
                    for ($i = 1; $i <= $numCols; $i++) {
                        $value = @odbc_result($odbcResult, $i);
                        // odbc_result returns false on error, but also for NULL/empty
                        // Check if there's an actual error
                        if ($value === false) {
                            $err = odbc_error();
                            if ($err) {
                                // Real error - use null as fallback
                                $value = null;
                            }
                        }
                        // Convert Windows-1252 (Access default) to UTF-8
                        if (is_string($value)) {
                            $value = self::fromOdbc($value);
                        }
                        $rowData[] = $value;
                    }

                    if ($useNumericIndices) {
                        // Use numeric indices directly
                        $data[] = $rowData;
                    } else {
                        // Map to field names
                        $row = [];
                        for ($i = 0; $i < $numCols; $i++) {
                            $row[$fieldNames[$i]] = $rowData[$i];
                        }
                        $data[] = $row;
                    }
                    $rowNum++;
                }

                odbc_free_result($odbcResult);

                // Create an ArrayIterator that RecordSet can work with
                $stmt = new \ArrayIterator($data);
                self::debugSQL("Converted ODBC result to array: {$rowNum} rows" . ($useNumericIndices ? " (numeric indices)" : " (named fields)"));

                // Return RecordSet with array data
                return new RecordSet($stmt, $scrollable, true); // true = array mode
            } else {
                $odbcError = odbc_errormsg($odbcConn);
                self::debugSQL("Native ODBC execution failed: " . $odbcError);
                self::fail($sql, [], new \RuntimeException('Native ODBC error: ' . $odbcError));
            }
        } catch (DatabaseException $e) {
            throw $e;
        } catch (\Exception $e) {
            self::debugSQL("EXCEPTION in openRSNativeODBC: " . $e->getMessage(), $sql);
            self::fail($sql, [], $e);
        }
    }

    /**
     * Open a recordset using pass-by-reference (legacy ASP pattern)
     *
     * @param mixed &$recordset Reference to recordset variable (will be set to RecordSet object or null)
     * @param string $sql SQL query
     * @param mixed $connection Connection string or PDO object (optional)
     * @param int|null $cursorType Cursor type constant (null = forward-only)
     * @return void
     */
    public static function openRSByRef(&$recordset, string $sql, $connection = null, ?int $cursorType = null): void
    {
        $recordset = self::openRS($sql, $connection, $cursorType);
    }

    /**
     * Execute non-query SQL (INSERT, UPDATE, DELETE)
     *
     * Equivalent to ASP's lib_executeSingleRecordSQL for non-SELECT queries
     *
     * @param string $sql SQL statement
     * @param array $params Query parameters (for prepared statements)
     * @return int Number of affected rows, or 0 on error
     */
    /**
     * Run a write against a NAMED connection.
     *
     * execute() resolves getConnection() without a name, so it always writes to
     * the default (`data`) connection. Code that touches a table living in
     * another logical database — tblUsers in `users`, for instance — silently
     * hit the wrong database and failed with "table not found". There was no
     * named-connection variant, so this is it.
     *
     * @param  string|PDO $connection Logical name ('users', 'rep', …) or a PDO
     * @return int                    Affected rows, or 0 on failure (see getLastError)
     */
    public static function executeOn($connection, string $sql, array $params = []): int
    {
        try {
            $conn = self::getConnection($connection);
            $stmt = self::prepareAndExecute($conn, $sql, $params);
            return self::affectedRows($conn, $stmt, $sql, $params);
        } catch (PDOException $e) {
            self::fail($sql, $params, $e);
        }
    }

    /**
     * Execute non-query SQL on the default connection.
     *
     * An UPDATE with plain values only writes the rows that really change (SQL::processSQL()). Saving without a change still counts as
     * done: when nothing changed, the number of rows the statement addresses is returned. 0 therefore keeps meaning "no such row".
     * Whoever needs the number of CHANGED rows (an import journal, say) uses executeChanged().
     *
     * @return int Affected rows
     */
    public static function execute(string $sql, array $params = []): int
    {
        try {
            $conn = self::getConnection();
            $stmt = self::prepareAndExecute($conn, $sql, $params);
            return self::affectedRows($conn, $stmt, $sql, $params);
        } catch (PDOException $e) {
            self::fail($sql, $params, $e);
        }
    }

    /** As execute(), but the number of rows the database wrote: 0 for an UPDATE that changed nothing. */
    public static function executeChanged(string $sql, array $params = []): int
    {
        try {
            $conn = self::getConnection();
            return self::prepareAndExecute($conn, $sql, $params)->rowCount();
        } catch (PDOException $e) {
            self::fail($sql, $params, $e);
        }
    }

    /** rowCount(), and for an UPDATE that changed nothing the number of rows it addresses (see execute()). */
    private static function affectedRows(PDO $conn, \PDOStatement $stmt, string $sql, array $params): int
    {
        $changed = $stmt->rowCount();
        if ($changed !== 0) {
            return $changed;
        }
        // the check is only added when every SET value is a literal, so any parameters belong to the WHERE of the count
        $count = SQL::unchangedUpdateCountSql($conn, $sql);
        return $count === null ? 0 : (int) self::prepareAndExecute($conn, $count, $params)->fetchColumn();
    }

    /**
     * Execute SQL and return PDOStatement for advanced usage
     *
     * Use this when you need direct access to the statement object
     *
     * @param string $sql SQL query
     * @param array $params Query parameters
     * @param bool $useRepConnection Use replication connection (default: false)
     * @return PDOStatement|null Statement object or null on error
     */
    public static function executeStatement(string $sql, array $params = [], bool $useRepConnection = false): ?PDOStatement
    {
        try {
            $conn = $useRepConnection ? self::getRepConnection() : self::getConnection();
            $stmt = self::prepareAndExecute($conn, $sql, $params);
            return $stmt;
        } catch (PDOException $e) {
            self::fail($sql, $params, $e);
        }
    }

    /**
     * Execute a query and return PDOStatement (Change #342)
     *
     * Replacement for VBScript RecordSet.Open() pattern.
     * Returns a PDOStatement that can be used with fetch() to iterate results.
     *
     * @param string $sql SQL query to execute
     * @param array $params Query parameters for prepared statement
     * @param mixed $connection PDO connection, connection string, or null (uses default)
     * @return PDOStatement|null Statement object or null on error
     *
     * Usage:
     *   $rs = Database::query('SELECT * FROM users WHERE id = ?', [123], $conn);
     *   $row = $rs->fetch(PDO::FETCH_ASSOC);
     */
    public static function query(string $sql, array $params = [], $connection = null): ?PDOStatement
    {
        try {
            // Handle connection parameter
            if ($connection === null) {
                $conn = self::getConnection();
            } elseif ($connection instanceof PDO) {
                $conn = $connection;
            } elseif (is_string($connection)) {
                // Connection string provided - get named connection
                $conn = self::getNamedConnection($connection);
            } else {
                throw new \InvalidArgumentException('Invalid connection parameter');
            }

            $stmt = self::prepareAndExecute($conn, $sql, $params);
            return $stmt;
        } catch (PDOException $e) {
            self::fail($sql, $params, $e);
        }
    }

    /**
     * Fetch a single row from a query (Change #428)
     *
     * Combines query execution and fetch into one call.
     * Returns the first row as an associative array, or false if no results.
     *
     * @param string $sql SQL query to execute
     * @param array $params Query parameters for prepared statement
     * @param mixed $connection PDO connection, connection string, or null (uses default)
     * @return array|false Associative array of row data, or false if no results
     *
     * Usage:
     *   $row = Database::fetchOne('SELECT * FROM users WHERE id = ?', [123], $conn);
     *   if ($row) {
     *       echo $row['name'];
     *   }
     */
    public static function fetchOne(string $sql, array $params = [], $connection = null)
    {
        // Resolve connection for encoding conversion
        if ($connection === null) {
            $conn = self::getConnection();
        } elseif ($connection instanceof PDO) {
            $conn = $connection;
        } elseif (is_string($connection)) {
            $conn = self::getNamedConnection($connection);
        } else {
            $conn = self::getConnection();
        }
        $stmt = self::query($sql, $params, $conn);
        if ($stmt === null) {
            return false;
        }
        return self::convertRowEncoding($conn, $stmt->fetch(\PDO::FETCH_ASSOC));
    }

    /**
     * Fetch all rows from a query (Change #428)
     *
     * Combines query execution and fetchAll into one call.
     * Returns all rows as an array of associative arrays, or empty array if no results.
     *
     * @param string $sql SQL query to execute
     * @param array $params Query parameters for prepared statement
     * @param mixed $connection PDO connection, connection string, or null (uses default)
     * @return array Array of associative arrays (rows), empty array if no results
     *
     * Usage:
     *   $rows = Database::fetchAll('SELECT * FROM users WHERE active = ?', [1], $conn);
     *   foreach ($rows as $row) {
     *       echo $row['name'];
     *   }
     */
    public static function fetchAll(string $sql, array $params = [], $connection = null): array
    {
        // Resolve connection for encoding conversion
        if ($connection === null) {
            $conn = self::getConnection();
        } elseif ($connection instanceof PDO) {
            $conn = $connection;
        } elseif (is_string($connection)) {
            $conn = self::getNamedConnection($connection);
        } else {
            $conn = self::getConnection();
        }
        $stmt = self::query($sql, $params, $conn);
        if ($stmt === null) {
            return [];
        }
        return self::convertRowsEncoding($conn, $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Resolve the $connection argument for safe* helpers.
     * Mirrors the same flexible shape Database::query / fetchOne /
     * fetchAll accept: a PDO instance (used as-is — handy for test
     * doubles), a string (looked up via getNamedConnection), or
     * null (default 'data'). Returns null when the lookup fails;
     * the caller is responsible for logging via the $context tag.
     *
     * @param mixed $connection PDO|string|null
     */
    private static function resolveSafeConnection($connection): ?\PDO
    {
        if ($connection instanceof \PDO) {
            return $connection;
        }
        if (is_string($connection) && $connection !== '') {
            return self::getNamedConnection($connection);
        }
        return self::getNamedConnection('data');
    }

    /**
     * Safe SELECT — null-conn guard + try/catch + tagged error_log + typed default.
     *
     * Designed to collapse the model-method boilerplate consumers
     * (mijntoprecepten alone) repeat ~100×:
     *
     *     $conn = Database::getConnection('data');
     *     if ($conn === null) { return []; }
     *     try {
     *         $stmt = $conn->prepare($sql);
     *         $stmt->execute(self::paramsForDriver($conn, $params));
     *         return $stmt->fetchAll(PDO::FETCH_ASSOC);
     *     } catch (\Throwable $t) {
     *         error_log('[Recipes::popular] ' . $t->getMessage());
     *         return [];
     *     }
     *
     * becomes
     *
     *     return Database::safeQuery($sql, $params, 'Recipes::popular');
     *
     * On failure (null connection or thrown exception) returns the
     * empty array and writes one line to PHP's error_log tagged with
     * `$context` so the consumer's existing `[ClassName::method]`
     * grep patterns still match.
     *
     * Pass `$context = ''` to suppress logging — useful for tests
     * that intentionally probe error paths.
     *
     * @param string $sql        Parameterised SQL.
     * @param array  $params     Positional or named params.
     * @param string $context    Caller tag for error_log, e.g. 'Recipes::popular'.
     * @param string     $connection Named connection (defaults to 'data') OR a PDO instance for testing.
     *
     * @return array<int, array<string, mixed>>  Rows on success; empty array on any failure.
     */
    public static function safeQuery(
        string $sql,
        array $params = [],
        string $context = '',
        $connection = 'data'
    ): array {
        $conn = self::resolveSafeConnection($connection);
        if ($conn === null) {
            if ($context !== '') {
                error_log('[' . $context . '] connection ' . (is_string($connection) ? $connection : 'default') . ' unavailable');
            }
            return [];
        }
        try {
            $stmt = self::prepareAndExecute($conn, $sql, $params);
            return self::convertRowsEncoding($conn, $stmt->fetchAll(\PDO::FETCH_ASSOC));
        } catch (\Throwable $t) {
            // Non-throwing by contract, but never silent: the failure is logged
            // and listed like every other one.
            self::$errors[] = ['message' => self::cleanErrorMessage($t->getMessage()), 'sql' => $sql, 'caller' => $context];
            error_log('[SQL ERROR] [' . ($context !== '' ? $context : 'Database::safe*') . '] ' . $t->getMessage() . "
SQL: " . $sql);
            return [];
        }
    }

    /**
     * Safe scalar SELECT — same contract as safeQuery but returns the
     * first column of the first row (or $default).
     *
     * Use for COUNT(*), SUM(), EXISTS-probes, single-field lookups.
     *
     * @param string $sql        Parameterised SQL.
     * @param array  $params     Positional or named params.
     * @param mixed  $default    Returned on null connection, no row, or thrown exception.
     * @param string     $context    Caller tag for error_log.
     * @param string     $connection Named connection (defaults to 'data') OR a PDO instance for testing.
     *
     * @return mixed The first column of the first row on success; $default on failure / no rows.
     */
    public static function safeScalar(
        string $sql,
        array $params = [],
        mixed $default = null,
        string $context = '',
        $connection = 'data'
    ): mixed {
        $conn = self::resolveSafeConnection($connection);
        if ($conn === null) {
            if ($context !== '') {
                error_log('[' . $context . '] connection ' . (is_string($connection) ? $connection : 'default') . ' unavailable');
            }
            return $default;
        }
        try {
            $stmt = self::prepareAndExecute($conn, $sql, $params);
            $v = $stmt->fetchColumn();
            if (is_string($v) && $conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'odbc') {
                $v = self::fromOdbc($v);
            }
            return $v === false ? $default : $v;
        } catch (\Throwable $t) {
            // Non-throwing by contract, but never silent: the failure is logged
            // and listed like every other one.
            self::$errors[] = ['message' => self::cleanErrorMessage($t->getMessage()), 'sql' => $sql, 'caller' => $context];
            error_log('[SQL ERROR] [' . ($context !== '' ? $context : 'Database::safe*') . '] ' . $t->getMessage() . "
SQL: " . $sql);
            return $default;
        }
    }

    /**
     * Safe INSERT / UPDATE / DELETE — same contract as safeQuery but
     * returns the bool result of execute(). On any failure path
     * (null connection, thrown exception) returns false.
     *
     * @param string $sql        Parameterised SQL.
     * @param array  $params     Positional or named params.
     * @param string     $context    Caller tag for error_log.
     * @param string     $connection Named connection (defaults to 'data') OR a PDO instance for testing.
     *
     * @return bool True if execute() returned true; false on any failure.
     */
    public static function safeExec(
        string $sql,
        array $params = [],
        string $context = '',
        $connection = 'data'
    ): bool {
        $conn = self::resolveSafeConnection($connection);
        if ($conn === null) {
            if ($context !== '') {
                error_log('[' . $context . '] connection ' . (is_string($connection) ? $connection : 'default') . ' unavailable');
            }
            return false;
        }
        $teStart = hrtime(true);
        try {
            [$driverSql, $driverParams] = self::sqlEnParamsForDriver($conn, (string) $sql, $params);
            $stmt = $conn->prepare($driverSql);
            $uitvoer = (bool)$stmt->execute($driverParams);
            self::naUitvoeren($conn, $stmt);
            self::countQuery($teStart, (string) $sql);
            return $uitvoer;
        } catch (\Throwable $t) {
            self::countQuery($teStart, $sql);
            // Non-throwing by contract, but never silent: the failure is logged
            // and listed like every other one.
            self::$errors[] = ['message' => self::cleanErrorMessage($t->getMessage()), 'sql' => $sql, 'caller' => $context];
            error_log('[SQL ERROR] [' . ($context !== '' ? $context : 'Database::safe*') . '] ' . $t->getMessage() . "
SQL: " . $sql);
            return false;
        }
    }

    /**
     * Existence probe — true when the query returns at least one row.
     *
     * Collapses the `SELECT TOP 1 … fetchColumn() !== false` exists-check
     * boilerplate. Only row presence matters, not the column value, so a
     * `SELECT TOP 1 1 FROM … WHERE …` is the idiomatic input.
     *
     * @param string     $sql        Parameterised SELECT.
     * @param array      $params     Bound params.
     * @param string     $context    Caller tag for error_log ('' = silent).
     * @param PDO|string $connection PDO instance or named connection (default 'data').
     * @return bool True if a row exists; false on no row OR any failure.
     */
    public static function recordExists(
        string $sql,
        array $params = [],
        string $context = '',
        $connection = 'data'
    ): bool {
        $conn = self::resolveSafeConnection($connection);
        if ($conn === null) {
            if ($context !== '') {
                error_log('[' . $context . '] connection ' . (is_string($connection) ? $connection : 'default') . ' unavailable');
            }
            return false;
        }
        try {
            $stmt = self::prepareAndExecute($conn, $sql, $params);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable $t) {
            // Non-throwing by contract, but never silent: the failure is logged
            // and listed like every other one.
            self::$errors[] = ['message' => self::cleanErrorMessage($t->getMessage()), 'sql' => $sql, 'caller' => $context];
            error_log('[SQL ERROR] [' . ($context !== '' ? $context : 'Database::safe*') . '] ' . $t->getMessage() . "
SQL: " . $sql);
            return false;
        }
    }

    /**
     * Last insert ID — ODBC/Access-aware.
     *
     * PDO::lastInsertId() is unreliable under pdo_odbc with MS Access (often
     * returns 0/''), so for the odbc driver we round-trip SELECT @@IDENTITY
     * (JET and SQL Server both support it). @@IDENTITY is connection-scoped,
     * so you MUST pass the EXACT connection the INSERT ran on — a fresh/default
     * connection would report the wrong id or none. Other drivers use
     * PDO::lastInsertId().
     *
     * @param PDO|string  $connection PDO instance (pass the INSERT's connection) or named connection.
     * @param string|null $name       Sequence name, for drivers that use one (pgsql).
     * @return int Last insert id, or 0 on failure.
     */
    public static function getLastInsertId($connection = 'data', ?string $name = null): int
    {
        $conn = self::resolveSafeConnection($connection);
        if ($conn === null) {
            self::$lastError = 'getLastInsertId: connection unavailable';
            return 0;
        }
        try {
            if ($conn->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'odbc') {
                $stmt = $conn->query('SELECT @@IDENTITY');
                return $stmt === false ? 0 : (int)$stmt->fetchColumn();
            }
            return (int)$conn->lastInsertId($name);
        } catch (\Throwable $e) {
            self::$lastError = $e->getMessage();
            return 0;
        }
    }

    /**
     * Begin database transaction
     *
     * @return bool True on success, false on failure
     */
    public static function beginTransaction(): bool
    {
        try {
            $conn = self::getConnection();
            return $conn->beginTransaction();
        } catch (PDOException $e) {
            self::fail('beginTransaction', [], $e);
        }
    }

    /**
     * Commit database transaction
     *
     * @return bool True on success, false on failure
     */
    public static function commit(): bool
    {
        try {
            $conn = self::getConnection();
            return $conn->commit();
        } catch (PDOException $e) {
            self::fail('commit', [], $e);
        }
    }

    /**
     * Rollback database transaction
     *
     * @return bool True on success, false on failure
     */
    public static function rollback(): bool
    {
        try {
            $conn = self::getConnection();
            return $conn->rollBack();
        } catch (PDOException $e) {
            self::fail('rollBack', [], $e);
        }
    }

    /**
     * Check if currently in a transaction
     *
     * @return bool True if in transaction
     */
    public static function inTransaction(): bool
    {
        try {
            $conn = self::getConnection();
            return $conn->inTransaction();
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Get last database error message
     *
     * @return string Error message
     */
    public static function getLastError(): string
    {
        return self::$lastError;
    }

    /**
     * Clean a database error message for user display.
     * Strips SQLSTATE codes, PDO prefixes, driver noise and connection strings.
     *
     * @param string $message Raw error message
     * @return string Cleaned message
     */
    public static function cleanErrorMessage(string $message): string
    {
        // Strip SQLSTATE prefix: "SQLSTATE[HY000]: ..." or "SQLSTATE[42S02]"
        $message = preg_replace('/^SQLSTATE\[[A-Z0-9]+\]:\s*/', '', $message) ?? $message;
        // Strip PDO/driver prefix: "PDO::prepare(): ..." or "ODBC: ..."
        $message = preg_replace('/^(?:PDO|ODBC|pdo_\w+)(?:::\w+\(\))?:\s*/i', '', $message) ?? $message;
        // Strip "[Microsoft][ODBC Driver ...]" style prefixes
        $message = preg_replace('/\[Microsoft\]\[.*?\]\s*/i', '', $message) ?? $message;
        // Strip connection string details (DSN paths, server names)
        $message = preg_replace('/\s*\((?:SQL|DSN|Server|DBQ)[^)]*\)/i', '', $message) ?? $message;
        // Strip "General error: " prefix
        $message = preg_replace('/^General error:\s*\d*\s*/i', '', $message) ?? $message;
        // Strip English PDO category prefixes with error codes (e.g. "Base table or view not found: -1305")
        $message = preg_replace('/^[A-Z][a-z]+(?: [a-z]+)* (?:not found|failed|denied|refused):\s*-?\d+\s*/i', '', $message) ?? $message;
        // Strip "De Microsoft Access-database-engine " prefix
        $message = preg_replace('/^De Microsoft Access-database-engine\s*/i', '', $message) ?? $message;
        // Capitalize first letter after cleanup
        $message = trim($message);
        if ($message !== '') {
            $message = mb_strtoupper(mb_substr($message, 0, 1)) . mb_substr($message, 1);
        }
        return $message;
    }

    /**
     * Get the last SQL query that caused an error
     *
     * @return string The SQL query or empty string
     */
    public static function getLastSQL(): string
    {
        return self::$lastSQL;
    }

    /**
     * Clear last error
     *
     * @return void
     */
    public static function clearLastError(): void
    {
        self::$lastError = '';
        self::$lastSQL = '';
    }

    /**
     * Close all database connections
     *
     * Useful for cleanup or forcing new connections
     *
     * @return void
     */
    public static function closeAll(): void
    {
        // Wat nog niet vastgelegd is eerst naar het bestand (AccessPdo), en de engine-hulpverbinding los
        AccessPdo::legAllesVast();
        self::resetEngineHold();
        self::$connData = null;
        self::$connRep = null;
        self::$namedConnections = [];
        // De onthouden DSN's horen bij die pool; laat ze niet achter voor
        // sleutels die straks opnieuw (en anders) geopend worden.
        self::$openedDsns = [];

        self::closeNativeOdbc();
    }

    /**
     * Een native ODBC-verbinding (odbc_*) op deze DSN, één per database per request: openRS() in native modus en SchemaHelper (tabellen,
     * kolommen) delen hem; null als hij niet te openen is. Een verbinding openen kost op een grote Access-database ~30 ms, een opvraging
     * op een open verbinding een paar ms.
     * Een schrijfactie via PDO in dit request ziet een native verbinding niet: hij staat nog niet in het bestand, en een native verbinding
     * die al open was houdt bovendien zijn eigen leescache (ook voor de structuur: een kolom die net is toegevoegd). Is er geschreven, dan
     * dus eerst vastleggen en de native verbindingen opnieuw openen.
     *
     * @return mixed Odbc\Connection (PHP 8.4+) of resource, of null
     */
    public static function nativeOdbc(string $dsn)
    {
        if (!function_exists('odbc_connect')) {
            return null;
        }
        $connStr = (string) preg_replace('/^odbc:/i', '', trim($dsn));
        if ($connStr === '') {
            return null;
        }
        if (AccessPdo::heeftOpenSchrijfacties()) {
            AccessPdo::legAllesVast();
            self::closeNativeOdbc();
        }
        $key = strtolower($connStr);
        if (isset(self::$nativeOdbcConnections[$key]) && self::isNativeOdbc(self::$nativeOdbcConnections[$key])) {
            return self::$nativeOdbcConnections[$key];
        }
        // Vergrendeld (zie withLockRetry): even wachten en opnieuw.
        for ($poging = 1; ; $poging++) {
            $conn = @odbc_connect($connStr, '', '', SQL_CUR_USE_ODBC);
            if ($conn || $poging >= self::LOCK_ATTEMPTS || !self::isLockError((string) @odbc_errormsg())) {
                break;
            }
            usleep(self::$lockWaitMs * $poging * 1000);
        }
        if (!$conn) {
            return null;
        }
        self::$nativeOdbcConnections[$key] = $conn;
        return $conn;
    }

    /** De native ODBC-verbindingen sluiten (nativeOdbc()). */
    private static function closeNativeOdbc(): void
    {
        foreach (self::$nativeOdbcConnections as $conn) {
            if (self::isNativeOdbc($conn)) {
                @odbc_close($conn);
            }
        }
        self::$nativeOdbcConnections = [];
    }

    /**
     * Enable or disable connection pooling
     *
     * When disabled, new connection is created for each query
     *
     * @param bool $enable True to enable pooling (default ASP behavior)
     * @return void
     */
    public static function setPooling(bool $enable): void
    {
        self::$enablePooling = $enable;

        // If disabling pooling, close existing connections
        if (!$enable) {
            self::closeAll();
        }
    }

    /**
     * Check if connection pooling is enabled
     *
     * @return bool True if pooling enabled
     */
    public static function isPoolingEnabled(): bool
    {
        return self::$enablePooling;
    }

    /** Aantal pogingen bij een vergrendelde database (de eerste meegeteld). */
    private const LOCK_ATTEMPTS = 8;

    /**
     * Wachttijd vóór poging n+1 is n × deze waarde (250, 500, ... 1750 ms: samen 7 s). Een ander
     * proces dat een transactie open heeft (bv. een presentielijst die mails verstuurt) houdt zijn
     * recordvergrendelingen langer vast dan 2,5 s; die eerdere marge was voor een compact/back-up.
     */
    private static int $lockWaitMs = 250;

    /**
     * Is dit een fout door een tijdelijke vergrendeling, en niet een fout in de SQL?
     *
     * Access/Jet: de database wordt gecomprimeerd of gekopieerd ("placed in a state by user
     * 'Admin'"), het .ldb-bestand is even niet te vergrendelen, of een record/tabel is in gebruik.
     * SQLite: "database is locked". Dezelfde lijst als lib_db_IsLockFout in de ASP-site.
     */
    public static function isLockError(string $message): bool
    {
        $m = strtolower($message);
        foreach ([
            'has been placed in a state by',   // met naam ('by user ...') en zonder ('by an unknown user')
            'could not lock file',
            'file already in use',
            'could not use',
            'currently locked',
            'cannot open database',
            'database is locked',
            // Het ODBC-stuurprogramma meldt zich in de taal van het systeem. Nederlands, bv.:
            // "-1102 ... Bijwerken is niet mogelijk. Het object wordt momenteel gebruikt door de
            // gebruiker admin op LAPTOP_DS en is vergrendeld." - zonder deze regels kwam de retry
            // op een Nederlandstalige Windows nooit in actie.
            'is vergrendeld',
            'momenteel gebruikt',
            'bijwerken is niet mogelijk',
            'kan het bestand niet vergrendelen',
            'is al in gebruik',
            'kan de database niet openen',
            'toestand gebracht',   // nl: "door een onbekende gebruiker in een toestand gebracht waarin deze niet kan worden geopend of vergrendeld"
            // Jet-foutcodes, taalonafhankelijk: -1102 (record/pagina vergrendeld), -1034 (database
            // in een toestand geplaatst die openen/vergrendelen voorkomt).
            'general error: -1102',
            'general error: -1034',
            'sqldriverconnect: -3810',   // dezelfde melding bij het OPENEN van de verbinding (geen 'general error')
            // ACE kan bij gelijktijdig openen soms zijn tijdelijke registersleutel niet openen ("Temporary (volatile) Ace DSN for process …",
            // in elke taal met die Engelse naam erin); een tel later lukt het wel.
            'temporary (volatile) ace dsn',
            'sqlexecute[-1102]',
        ] as $tekst) {
            if (str_contains($m, $tekst)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Voer $actie uit; bij een vergrendeling (isLockError) kort wachten en opnieuw, tot
     * LOCK_ATTEMPTS pogingen. Elke andere fout, of de vergrendeling na de laatste poging, gaat
     * ongewijzigd door. Een vergrendelde statement is niet uitgevoerd, dus opnieuw is veilig.
     *
     * @template T
     * @param callable(): T $actie
     * @return T
     */
    private static function withLockRetry(callable $actie)
    {
        for ($poging = 1; ; $poging++) {
            try {
                return $actie();
            } catch (PDOException $e) {
                if ($poging >= self::LOCK_ATTEMPTS || !self::isLockError($e->getMessage())) {
                    throw $e;
                }
                error_log('[Database] vergrendeld, poging ' . ($poging + 1) . ' na ' . (self::$lockWaitMs * $poging) . ' ms: ' . $e->getMessage());
                usleep(self::$lockWaitMs * $poging * 1000);
            }
        }
    }

    /**
     * odbc_exec() (native ODBC-modus) met dezelfde retry: odbc_exec gooit niet maar geeft false,
     * en de reden staat in odbc_errormsg(). Geeft het resultaat of false, zoals odbc_exec zelf.
     *
     * @return mixed
     */
    private static function odbcExecWithLockRetry($odbcConn, string $sql)
    {
        for ($poging = 1; ; $poging++) {
            $resultaat = @odbc_exec($odbcConn, self::encodeForOdbc($sql));
            if ($resultaat || $poging >= self::LOCK_ATTEMPTS || !self::isLockError((string) @odbc_errormsg($odbcConn))) {
                return $resultaat;
            }
            error_log('[Database] vergrendeld (odbc), poging ' . ($poging + 1) . ' na ' . (self::$lockWaitMs * $poging) . ' ms');
            usleep(self::$lockWaitMs * $poging * 1000);
        }
    }

    /** Na execute(): een Access-verbinding (AccessPdo) hoort hoeveel rijen een schrijfactie veranderde (schrijfstempel). */
    private static function naUitvoeren($conn, \PDOStatement $stmt): void
    {
        if ($conn instanceof AccessPdo) {
            $conn->uitgevoerd($stmt);
        }
    }

    /** prepare() + execute() met de driverafhankelijke SQL/parameters, en opnieuw bij een vergrendeling. */
    private static function prepareAndExecute(PDO $conn, string $sql, array $params): \PDOStatement
    {
        $start = hrtime(true);
        try {
            return self::withLockRetry(static function () use ($conn, $sql, $params) {
                [$sql, $skip] = self::splitOffset($conn, $sql);
                [$sql, $params] = self::sqlEnParamsForDriver($conn, $sql, $params);
                $stmt = $conn->prepare($sql);
                $stmt->execute($params);
                self::naUitvoeren($conn, $stmt);
                self::skipRows($stmt, $skip);
                return $stmt;
            });
        } finally {
            self::countQuery($start, $sql);
        }
    }

    /**
     * Execute SQL with retry logic for database lock errors
     *
     * Matches ASP behavior for handling busy databases
     *
     * @param string $sql SQL statement
     * @param array $params Query parameters
     * @param int $maxRetries Maximum retry attempts (default: 3)
     * @param int $retryDelay Delay between retries in milliseconds (default: 100)
     * @return int Number of affected rows, or 0 on error
     */
    public static function executeWithRetry(string $sql, array $params = [], int $maxRetries = 3, int $retryDelay = 100): int
    {
        $attempts = 0;

        while ($attempts < $maxRetries) {
            try {
                return self::execute($sql, $params);
            } catch (PDOException $e) {
                $attempts++;
                $errorMsg = $e->getMessage();

                // Check for lock/busy errors (matches ASP lib_db.inc logic)
                $isLockError = self::isLockError($errorMsg);

                if ($isLockError && $attempts < $maxRetries) {
                    // Wait before retrying
                    usleep($retryDelay * 1000);
                    continue;
                }

                // Not a lock error or max retries reached
                self::$lastError = $errorMsg;
                self::logError($sql, $params, $e);
                return 0;
            }
        }

        return 0;
    }

    /**
     * Log database errors
     *
     * @param string $sql SQL that caused the error
     * @param array $params Parameters used
     * @param PDOException $e Exception object
     * @return void
     */
    /**
     * The one exit for a failed database call: remember it, log it, throw it.
     *
     * Throwing — instead of the null/[]/0 the helpers used to return — is what
     * keeps a broken query from surfacing as "no records": the exception hits
     * the error handler (log, mail, page or JSON error), and an admin sees it.
     * A caller that expects failure (schema probe, optional column) catches
     * DatabaseException itself.
     *
     * @return never
     */
    private static function fail(string $sql, array $params, \Throwable $e): void
    {
        self::$lastError = $e->getMessage();
        self::$lastSQL = $sql;
        self::logError($sql, $params, $e);
        throw new DatabaseException(self::cleanErrorMessage($e->getMessage()), $sql, $params, $e);
    }

    /**
     * Failures of this request so far (see $errors). Cleared per request by
     * PHP's own lifecycle; nothing resets it on purpose.
     *
     * @return array<int,array{message:string,sql:string,caller:string}>
     */
    public static function getErrors(): array
    {
        return self::$errors;
    }

    /**
     * Drop the failures recorded since $count entries existed — for a caller
     * that retried a failed statement another way and succeeded: the log line
     * stays (the retry is itself logged), the admin notice does not.
     */
    public static function forgetErrorsSince(int $count): void
    {
        if ($count >= 0 && $count < count(self::$errors)) {
            self::$errors = array_slice(self::$errors, 0, $count);
        }
    }

    private static function logError(string $sql, array $params, \Throwable $e): void
    {
        $caller = '';
        foreach ($e->getTrace() as $frame) {
            $file = (string) ($frame['file'] ?? '');
            if ($file !== '' && !str_ends_with($file, DIRECTORY_SEPARATOR . 'Database.php') && !str_ends_with($file, '/Database.php')) {
                $caller = basename($file) . ':' . ($frame['line'] ?? '?');
                break;
            }
        }
        self::$errors[] = ['message' => self::cleanErrorMessage($e->getMessage()), 'sql' => $sql, 'caller' => $caller];

        // Pre-1.19.8 this method only logged in dev/test (omgeving = L/O/T)
        // or when Application::get('test') was truthy. In production every
        // PDOException was silently swallowed by the callers, which return
        // null/[]/0 — indistinguishable from "no record" downstream. That
        // contradicts the project's "never fall back silently" rule.
        //
        // Now: always log. error_log() (not Logger) so we don't introduce
        // a require_once cycle — Database is in src/helpers/ and runs
        // before cma/bootstrap.inc on some paths (CLI, deploy webhook).
        // The output lands in whatever ErrorHandler::register() set as
        // the PHP error_log destination (php_errors.log in normal CMA).
        //
        // Callers still receive null/[]/0 — the user-visible behaviour
        // (empty list / no record found) is unchanged. The "silent" half
        // of the silent fallback is gone: every DB error is now in the
        // log, with SQL + params + trace, regardless of environment.
        // Lead with a stable, greppable [SQL ERROR] marker so the log viewer
        // (cma/tools/logreader.php) can classify the entry as an error and
        // render it in a red row, and operators can filter on "SQL ERROR".
        error_log(sprintf(
            "[SQL ERROR] %s%s\nSQL: %s\nParams: %s\nTrace: %s",
            $e->getMessage(),
            self::diagnoseEmptyOperand($sql),
            $sql,
            json_encode($params),
            $e->getTraceAsString()
        ));
    }

    /**
     * Name the empty operand behind a driver's generic syntax complaint.
     *
     * Inlining a PHP variable that turns out to be '' leaves a comparison with
     * nothing on the right ("where fkDocent= AND fkRooster=4920") or an empty list
     * ("IN ()"). Access answers both with "Syntaxisfout (operator ontbreekt)", which
     * names neither the column nor the caller, so the reader is left bisecting the
     * query. This adds the column name to the log line; it does not alter the query
     * or the exception. Route such values through SQL::postNumber()/postString(),
     * which emit "null" for an empty value instead of nothing at all.
     */
    private static function diagnoseEmptyOperand(string $sql): string
    {
        $verdachten = [];
        // <kolom> = <niets>, waarbij "niets" het eind is, een sluithaakje, of een
        // volgend sleutelwoord. Vergelijkingen met een waarde matchen dus niet.
        if (preg_match_all(
            '/([A-Za-z_][A-Za-z0-9_.\[\]]*)\s*(?:=|<>|!=|<|>|<=|>=)\s*(?=$|\)|,|;|\b(?:AND|OR|ORDER|GROUP|HAVING|WHERE|LIMIT)\b)/i',
            $sql, $m
        )) {
            $verdachten = $m[1];
        }
        if (preg_match_all('/([A-Za-z_][A-Za-z0-9_.\[\]]*)\s+IN\s*\(\s*\)/i', $sql, $m)) {
            $verdachten = array_merge($verdachten, $m[1]);
        }
        $verdachten = array_values(array_unique($verdachten));
        if ($verdachten === []) {
            return '';
        }
        return "\n[LEGE WAARDE] Geen waarde ingevuld bij: " . implode(', ', $verdachten)
            . '. Een lege PHP-variabele is hier rechtstreeks in de SQL gezet; gebruik'
            . ' SQL::postNumber()/postString() zodat er "null" komt te staan.';
    }

    /**
     * Quote identifier (table/column name) for safe use in SQL
     *
     * @param string $identifier Table or column name
     * @return string Quoted identifier
     */
    public static function quoteIdentifier(string $identifier): string
    {
        try {
            $conn = self::getConnection();
            $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

            // Different quote styles for different databases
            switch ($driver) {
                case 'mysql':
                    return '`' . str_replace('`', '``', $identifier) . '`';
                case 'sqlsrv':
                case 'mssql':
                    return '[' . str_replace(']', ']]', $identifier) . ']';
                case 'pgsql':
                    return '"' . str_replace('"', '""', $identifier) . '"';
                default:
                    return '"' . str_replace('"', '""', $identifier) . '"';
            }
        } catch (PDOException $e) {
            // Fallback to double quotes
            return '"' . str_replace('"', '""', $identifier) . '"';
        }
    }

    /**
     * Escape value for use in SQL (prefer prepared statements)
     *
     * @param mixed $value Value to escape
     * @return string Escaped value
     * @deprecated Use prepared statements with parameters instead
     */
    public static function escape($value): string
    {
        try {
            $conn = self::getConnection();
            return $conn->quote((string)$value);
        } catch (PDOException $e) {
            // Fallback to addslashes
            return "'" . addslashes((string)$value) . "'";
        }
    }

    /**
     * Get database driver name
     *
     * @return string Driver name (mysql, sqlsrv, pgsql, etc.)
     */
    public static function getDriverName(): string
    {
        try {
            $conn = self::getConnection();
            return $conn->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (PDOException $e) {
            return 'unknown';
        }
    }

    /**
     * Get database type from connection
     *
     * Returns a normalized database type name for use in conditional logic.
     *
     * @param PDO|null $conn PDO connection (null = use default connection)
     * @return string Database type: 'sqlserver', 'sqlite', 'mysql', 'access', or 'unknown'
     */
    public static function getDatabaseType(?PDO $conn = null): string
    {
        try {
            if ($conn === null) {
                $conn = self::getConnection();
            }

            $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

            switch (strtolower((string) $driver)) {
                case 'sqlsrv':
                case 'mssql':
                case 'dblib':
                    return 'sqlserver';
                case 'sqlite':
                    return 'sqlite';
                case 'mysql':
                    return 'mysql';
                case 'odbc':
                    // ODBC is typically used for Access databases
                    return 'access';
                case 'pgsql':
                    return 'postgresql';
                default:
                    return $driver ?: 'unknown';
            }
        } catch (PDOException $e) {
            return 'unknown';
        }
    }

    /**
     * Check if connection string is for SQL Server
     *
     * Equivalent to ASP's lib_SQL_isSQLServer function
     *
     * @param string|null $connectionString Connection string to check (null = use conn_data)
     * @return bool True if SQL Server connection
     */
    public static function isSQLServer(?string $connectionString = null): bool
    {
        if ($connectionString === null) {
            $connectionString = self::getConfiguredDsn('data');
        }

        // Check for SQL Server patterns in connection string
        return stripos($connectionString, 'Initial Catalog=') !== false ||
               stripos($connectionString, 'DSN=') === 0 ||
               stripos($connectionString, 'MSDASQL') !== false ||
               stripos($connectionString, 'SQLOLEDB') !== false ||
               stripos($connectionString, 'SQLEXPRESS') !== false ||
               stripos($connectionString, 'SQL Server Native Client ') !== false ||
               stripos($connectionString, 'SQLNCLI') !== false ||
               stripos($connectionString, 'MSOLEDBSQL') !== false;
    }

    /**
     * Check if connection string is for ODBC
     *
     * Equivalent to ASP's lib_SQL_isODBC function
     *
     * @param string|null $connectionString Connection string to check (null = use conn_data)
     * @return bool True if ODBC connection
     */
    public static function isODBC(?string $connectionString = null): bool
    {
        if ($connectionString === null) {
            $connectionString = self::getConfiguredDsn('data');
        }

        // Check if connection string starts with DSN=
        return stripos($connectionString, 'DSN=') === 0;
    }

    /**
     * Check if connection is SQLite
     *
     * @param PDO|null $connection PDO connection to check
     * @return bool True if SQLite connection
     */
    public static function isSQLite($connection = null): bool
    {
        if ($connection === null) {
            $connection = self::getConnection();
        }

        if (!($connection instanceof \PDO)) {
            return false;
        }

        try {
            $driver = $connection->getAttribute(\PDO::ATTR_DRIVER_NAME);
            return strtolower((string) $driver) === 'sqlite';
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Dialect-translate a raw SQL string for the connection it will run on.
     *
     * openRS() has always done this (SQL::processSQL()); the other entry points prepared
     * the string as-is. That difference was invisible until it bit: on Access/ODBC a
     * Replication-ID column never matches with `=` — processSQL() rewrites
     * `guid = '<guid>'` to `guid LIKE '%<guid>%'` — so the SAME query returned a row
     * through openRS() and NOTHING through getFieldValue()/getIds(). Converted ASP code
     * mixes those helpers freely, so the rewrite has to be everywhere or nowhere.
     *
     * Note it is a no-op for the dialect the SQL was already written in.
     *
     * @param PDO    $conn The connection the statement is prepared on.
     * @param string $sql  Raw SQL.
     * @return string SQL for this driver.
     */
    /**
     * Access kent geen OFFSET. Voor een SELECT met OFFSET vraagt de query offset+limit rijen (TOP) en slaat de aanroeper daarna de eerste
     * $skip rijen over met skipRows(). Andere databases en SQL zonder OFFSET: ongewijzigd, $skip = 0. Een OFFSET die niet correct kan
     * (UNION, TOP n PERCENT) is een harde stop (UnsupportedSqlError).
     *
     * @return array{0:string,1:int} de SQL en het aantal over te slaan rijen
     */
    public static function splitOffset(PDO $conn, string $sql): array
    {
        return SQL::dialect($conn) === SQL::DIALECT_ACCESS ? SQL::splitAccessOffset($sql) : [$sql, 0];
    }

    /** Laat de eerste $n rijen van een uitgevoerd statement weg (forward-only: lezen en weggooien). Zie splitOffset(). */
    public static function skipRows(\PDOStatement $stmt, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            if ($stmt->fetch(PDO::FETCH_NUM) === false) {
                break;
            }
        }
    }

    private static function forDriver(PDO $conn, string $sql): string
    {
        $processed = SQL::processSQL($conn, $sql);
        if ($processed !== $sql) {
            self::debugSQL("SQL PROCESSED", "Before: " . $sql . "\n\nAfter: " . $processed);
        }
        if ($conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'odbc') {
            $processed = self::encodeForOdbc($processed);
        }
        return $processed;
    }

    /**
     * Process SQL for database compatibility (deprecated - use SQL::processSQL())
     *
     * @param mixed $connection Connection object or string
     * @param string $sql SQL query to process
     * @return string Processed SQL query
     * @deprecated Use SQL::processSQL() instead
     */
    public static function processSQL($connectionOrSql, ?string $sql = null): string
    {
        // Handle deprecated single-argument call: processSQL($sql)
        if ($sql === null) {
            trigger_error('Database::processSQL() with single argument is deprecated. Use SQL::processSQL($connection, $sql) instead.', E_USER_DEPRECATED);
            $sql = $connectionOrSql;
            $connectionOrSql = null;
        }
        return SQL::processSQL($connectionOrSql, $sql);
    }

    /**
     * Add WHERE clause to SQL query (deprecated - use SQL::addWhere())
     *
     * @param string $sql Base SQL query
     * @param string $whereClause WHERE clause to add
     * @return string SQL with WHERE clause added
     * @deprecated Use SQL::addWhere() instead
     */
    public static function addWhere(string $sql, string $whereClause): string
    {
        return SQL::addWhere($sql, $whereClause);
    }

    /**
     * Add WHERE clause with OR (deprecated - use SQL::addWhereOR())
     *
     * @param string $sql Base SQL query
     * @param string $whereClause WHERE clause to add
     * @return string SQL with WHERE clause added
     * @deprecated Use SQL::addWhereOR() instead
     */
    public static function addWhereOR(string $sql, string $whereClause): string
    {
        return SQL::addWhereOR($sql, $whereClause);
    }

    /**
     * Add HAVING clause (deprecated - use SQL::addHaving())
     *
     * @param string $sql Base SQL query
     * @param string $havingClause HAVING clause to add
     * @return string SQL with HAVING clause added
     * @deprecated Use SQL::addHaving() instead
     */
    public static function addHaving(string $sql, string $havingClause): string
    {
        return SQL::addHaving($sql, $havingClause);
    }

    /**
     * Add IN clause (deprecated - use SQL::addInClause())
     *
     * @param string $sql Base SQL query
     * @param string $field Field name
     * @param string $values Comma-separated values
     * @param int $minInValues Minimum values for IN clause
     * @return string SQL with IN or OR clause added
     * @deprecated Use SQL::addInClause() instead
     */
    public static function addInClause(string $sql, string $field, string $values, int $minInValues = 5): string
    {
        return SQL::addInClause($sql, $field, $values, $minInValues);
    }

       /**
     * Check if a field exists in a table
     *
     * Equivalent to ASP's lib_dbFieldExist function
     *
     * @param string|PDO|null $connectionString PDO connection to ask; anything else = default connection
     * @param string $table Table name
     * @param string $fieldName Field name (empty string to check table only)
     * @return bool True if field/table exists
     */
    public static function fieldExists($connectionString, string $table, string $fieldName = ''): bool
    {
        // Accept a DSN string, null, or a PDO connection (ASP-converted callers
        // pass the open connection object). A PDO connection is the one asked;
        // otherwise the question goes to the default connection.
        try {
            $conn = $connectionString instanceof PDO ? $connectionString : self::getConnection();
            $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

            if ($driver === 'mysql' || $driver === 'sqlsrv' || $driver === 'mssql' || $driver === 'pgsql') {
                // INFORMATION_SCHEMA: the field/table exists when a row comes back
                $sql = "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ?";
                if ($driver === 'mysql') {
                    $sql = "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?";
                }
                $params = [$table];
                if ($driver === 'pgsql') {
                    // Names are stored lower case (SQL::toPostgres() folds identifiers), and
                    // other schemas hold tables of the same name.
                    $sql = "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = CURRENT_SCHEMA() AND TABLE_NAME = ?";
                    $params = [strtolower($table)];
                    $fieldName = strtolower($fieldName);
                }
                if (!empty($fieldName)) {
                    $sql .= " AND COLUMN_NAME = ?";
                    $params[] = $fieldName;
                }
                $stmt = $conn->prepare(self::forDriver($conn, $sql));
                $stmt->execute($params);
                return $stmt->fetch() !== false;
            }

            // Access/ODBC, SQLite and the rest: ask for the column (or table) and
            // see whether the query is accepted. rowCount() is no answer here —
            // the ODBC driver reports -1 for every SELECT.
            if (!empty($fieldName)) {
                return self::columnExistsPDO($conn, $table, $fieldName);
            }
            return self::tableExistsPDO($conn, $table);
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Check if a table exists
     *
     * Equivalent to ASP's lib_dbTableExist function
     *
     * @param string|null $connectionString Connection string (null = use conn_data)
     * @param string $table Table name
     * @return bool True if table exists
     */
    public static function tableExists($connectionString, string $table): bool
    {
        // $connectionString accepts a DSN string, null, OR a PDO connection —
        // ASP-converted callers pass the open connection object (e.g.
        // $conn_data). It is not used to select the connection here (fieldExists
        // uses the default connection), so any of those is fine; the loose type
        // just avoids a TypeError on the PDO case.
        return self::fieldExists($connectionString, $table, '');
    }

    /**
     * Check if a field exists in a recordset
     *
     * Equivalent to ASP's lib_dbFieldinRS function
     *
     * @param array|RecordSet $recordset Recordset (associative array or RecordSet object)
     * @param string $fieldName Field name to check
     * @return bool True if field exists
     */
    public static function fieldInRecordset($recordset, string $fieldName): bool
    {
        if (empty($recordset)) {
            return false;
        }

        // Handle RecordSet object - check the current row's fields
        if ($recordset instanceof RecordSet) {
            $row = (array)$recordset->fields; // CaseArray -> plain array for is_array()/array_key_exists()
            if (!is_array($row) || empty($row)) {
                return false;
            }
            return array_key_exists($fieldName, $row);
        }

        // Handle array
        if (!is_array($recordset)) {
            return false;
        }

        return array_key_exists($fieldName, $recordset);
    }

    /**
     * Get field value from a single-record query
     *
     * Equivalent to ASP's lib_dbGetFieldValue function
     *
     * @param string|PDO|null $connection Connection string, PDO object, or null (use conn_data)
     * @param string $sql SQL query
     * @param string|null $fieldName Field name to retrieve (null = first field)
     * @return mixed Field value or null if not found
     */
    public static function getFieldValue($connection, string $sql, ?string $fieldName = null)
    {
        try {
            // Handle connection parameter - getConnection() handles aliases
            // ('users' => conn_users, 'rep' => conn_rep, 'data' => conn_data)
            $conn = self::getConnection($connection);

            [$sql, $skip] = self::splitOffset($conn, $sql);
            $start = hrtime(true);
            try {
                $stmt = $conn->prepare(self::forDriver($conn, $sql));
                $stmt->execute();
            } finally {
                self::countQuery($start, $sql);   // in de tellers van het request, net als de andere leesfuncties
            }
            self::skipRows($stmt, $skip);
            $record = $stmt->fetch();

            if ($record === false) {
                return null;
            }

            // Zelfde tekencodering-omzetting als executeQuery(), executeSingleRecord()
            // en RecordSet: Access levert tekst als Windows-1252, en een losse byte als
            // 0xE9 ("é") is geen geldige UTF-8 — de browser toont dan een vervangings-
            // teken. Deze helper sloeg dat als enige leespad over, dus dezelfde kolom
            // kwam er goed uit via executeQuery en verminkt via getFieldValue.
            $record = self::convertRowEncoding($conn, $record);

            if ($fieldName === null || $fieldName === '') {
                // Return first field
                return reset($record);
            }

            if (array_key_exists($fieldName, $record)) {
                return $record[$fieldName];
            }

            // Kolomnaam ongeacht hoofdletters: ADO's Fields("naam") in de ASP-bron is
            // hoofdletterongevoelig, en de omgezette aanroepen dragen de schrijfwijze van
            // de ASP mee. Een verschil als 'startDatum' vs de kolom 'Startdatum' gaf hier
            // stil null terug — in verslag.php bleef daardoor de begindatum van de
            // verslagperiode leeg en rekende de einddatum vanaf vandaag verder.
            foreach ($record as $kolom => $waarde) {
                if (is_string($kolom) && strcasecmp($kolom, $fieldName) === 0) {
                    return $waarde;
                }
            }

            return null;
        } catch (\PDOException $e) {
            self::$lastError = $e->getMessage();
            self::logError($sql, [], $e);
            return null;
        }
    }

    /**
     * Get array of IDs from a query
     *
     * Equivalent to ASP's lib_dbGetIds function
     *
     * @param string|PDO|null $connection Connection string, PDO object, or null (use conn_data)
     * @param string $sql SQL query
     * @return array Array of ID values
     */
    public static function getIds($connection, string $sql): string
    {
        try {
            // Handle connection parameter - getConnection() handles aliases
            $conn = self::getConnection($connection);

            [$sql, $skip] = self::splitOffset($conn, $sql);
            $start = hrtime(true);
            try {
                $stmt = $conn->prepare(self::forDriver($conn, $sql));
                $stmt->execute();
            } finally {
                self::countQuery($start, $sql);
            }
            self::skipRows($stmt, $skip);
            $records = $stmt->fetchAll();
            $ids = [];

            foreach ($records as $record) {
                // Get first column value (assumed to be ID)
                $ids[] = reset($record);
            }

            // ASP lib_dbGetIds returns a comma-string ("1,2,3") for building
            // `... IN (<ids>)` and feeding SQL::addInClause(string). Returning an
            // array here caused "Array to string conversion" on concatenation and
            // a TypeError into addInClause on converted consumers.
            return implode(',', $ids);
        } catch (\PDOException $e) {
            self::$lastError = $e->getMessage();
            self::logError($sql, [], $e);
            return '';
        }
    }

    /**
     * Alle rijen in de volgorde van ASP's GetRows (lib_dbGetRecordArray): eerst de kolom, dan de rij, met kolomnummers.
     * Dus $a[0][0] is de eerste kolom van de eerste rij en $a[1][0] de tweede kolom daarvan. Zonder rijen een lege array.
     *
     * Wie per rij met namen wil lezen, gebruikt fetchAll().
     *
     * @param string|PDO|null $connectionString De verbinding ('data', 'users' … of een PDO); null of '' = 'data'
     * @param string $sql SQL query
     * @return array<int, array<int, mixed>> [kolom][rij]
     */
    public static function getRecordArray($connectionString, string $sql): array
    {
        try {
            $conn = $connectionString instanceof PDO ? $connectionString : self::getNamedConnection($connectionString !== null && $connectionString !== '' ? $connectionString : 'data');
            $stmt = self::prepareAndExecute($conn, $sql, []);
            $rijen = self::convertRowsEncoding($conn, $stmt->fetchAll(PDO::FETCH_NUM));
        } catch (PDOException $e) {
            self::fail($sql, [], $e);
        }
        $kolommen = [];
        foreach ($rijen as $r => $rij) {
            foreach (array_values($rij) as $k => $waarde) {
                $kolommen[$k][$r] = $waarde;
            }
        }
        return $kolommen;
    }

    /**
     * Count records in a recordset
     *
     * Equivalent to ASP's lib_countRecords function
     *
     * @param array $recordset Array of records
     * @return int Number of records
     */
    public static function countRecords(array $recordset): int
    {
        return count($recordset);
    }

    /**
     * Check if a connection is open
     *
     * Equivalent to ASP's lib_isConnectionOpen function
     *
     * @param PDO|null $connection Connection object
     * @return bool True if connection is open
     */
    public static function isConnectionOpen(?PDO $connection): bool
    {
        if ($connection === null) {
            return false;
        }

        try {
            // Try to query the connection
            $connection->query('SELECT 1');
            return true;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Get cached table record count
     *
     * Equivalent to ASP's lib_TableRecordCount_Cached function
     *
     * @param string|PDO|resource|null $connection Connection string, PDO object, or ODBC resource (null = use conn_data)
     * @param string $table Table name
     * @return int Number of records
     */
    public static function getTableRecordCount($connection, string $table): int
    {
        $sql = "SELECT COUNT(*) as count FROM $table";

        // If connection is a PDO object or ODBC resource, use openRS directly
        if ($connection instanceof \PDO || is_resource($connection)) {
            $rs = self::openRS($sql, $connection);
            if ($rs === null) {
                return 0;
            }
            return (int)($rs->fields['count'] ?? 0);
        }

        // Otherwise treat as connection string
        $result = self::getFieldValue($connection, $sql, 'count');
        return (int)$result;
    }

    /**
     * Add a field to a table
     *
     * Equivalent to ASP's lib_dbFieldAdd function
     *
     * @param string|PDO|null $connectionString PDO connection to alter; anything else = default connection
     * @param string $table Table name
     * @param string $field Field name
     * @param string $type Field type (varchar, int, etc.)
     * @param int $length Field length
     * @return bool True on success
     */
    public static function addField($connectionString, string $table, string $field, string $type, int $length): bool
    {
        // Same connection rule as fieldExists(): a PDO connection is the one
        // altered, otherwise the default connection.
        try {
            $conn = $connectionString instanceof PDO ? $connectionString : self::getConnection();
            $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

            // Build ALTER TABLE statement based on driver
            if ($driver === 'mysql') {
                if ($type === 'varchar') {
                    $sql = "ALTER TABLE $table ADD COLUMN $field VARCHAR($length)";
                } else {
                    $sql = "ALTER TABLE $table ADD COLUMN $field $type";
                }
            } elseif ($driver === 'sqlsrv' || $driver === 'mssql') {
                if ($type === 'varchar') {
                    $sql = "ALTER TABLE $table ADD $field VARCHAR($length)";
                } else {
                    $sql = "ALTER TABLE $table ADD $field $type";
                }
            } else {
                // Access/ODBC and the rest: addColumnPDO() speaks the Access DDL
                // dialect and leaves an existing column alone.
                $dataType = $type === 'varchar' ? "VARCHAR($length)" : $type;
                $result = self::addColumnPDO($conn, $table, $field, $dataType);
                if (!$result['success']) {
                    self::$lastError = (string)$result['error'];
                }
                return $result['success'];
            }

            $conn->exec($sql);
            return true;
        } catch (PDOException $e) {
            self::$lastError = $e->getMessage();
            return false;
        }
    }

    /**
     * Rename a field in a table
     *
     * Equivalent to ASP's lib_dbRenameField function
     *
     * @param string|null $connectionString Connection string (null = use conn_data)
     * @param string $table Table name
     * @param string $oldName Old field name
     * @param string $newName New field name
     * @return bool True on success
     */
    public static function renameField(?string $connectionString, string $table, string $oldName, string $newName): bool
    {
        if ($connectionString === null) {
            $connectionString = self::getConfiguredDsn('data');
        }

        try {
            $conn = self::getConnection();
            $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

            if ($driver === 'mysql') {
                // MySQL requires the full column definition
                $sql = "ALTER TABLE $table CHANGE $oldName $newName VARCHAR(255)";
            } elseif ($driver === 'sqlsrv' || $driver === 'mssql') {
                $sql = "EXEC sp_rename '$table.$oldName', '$newName', 'COLUMN'";
            } else {
                return false;
            }

            $conn->exec($sql);
            return true;
        } catch (PDOException $e) {
            self::$lastError = $e->getMessage();
            return false;
        }
    }

    /**
     * Set default value for a field
     *
     * Equivalent to ASP's lib_dbSetDefaultValue function
     *
     * @param string|null $connectionString Connection string (null = use conn_data)
     * @param string $table Table name
     * @param string $field Field name
     * @param mixed $defaultValue Default value
     * @return bool True on success
     */
    public static function setDefaultValue(?string $connectionString, string $table, string $field, $defaultValue): bool
    {
        if ($connectionString === null) {
            $connectionString = self::getConfiguredDsn('data');
        }

        try {
            $conn = self::getConnection();
            $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

            // Quote default value if it's a string
            if (is_string($defaultValue)) {
                $defaultValue = $conn->quote($defaultValue);
            }

            if ($driver === 'mysql') {
                $sql = "ALTER TABLE $table ALTER COLUMN $field SET DEFAULT $defaultValue";
            } elseif ($driver === 'sqlsrv' || $driver === 'mssql') {
                $sql = "ALTER TABLE $table ADD DEFAULT $defaultValue FOR $field";
            } else {
                return false;
            }

            $conn->exec($sql);
            return true;
        } catch (PDOException $e) {
            self::$lastError = $e->getMessage();
            return false;
        }
    }

    /**
     * Check if a recordset (RecordSet object) is open
     *
     * Checks if the object is valid and not at EOF
     *
     * @param mixed $rsObj RecordSet object or null
     * @return bool True if recordset is open and valid
     */
    public static function isRecordsetOpen($rsObj): bool
    {
        // First check if it's a valid object
        if (!is_object($rsObj)) {
            return false;
        }

        // Check if it's a RecordSet instance
        if (!($rsObj instanceof \App\Library\RecordSet)) {
            return false;
        }

        // Check if not at EOF (recordset is open and has data)
        try {
            return !$rsObj->isEOF();
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if a string is an OLEDB connection string
     *
     * Detects legacy OLEDB connection strings from ASP like:
     * provider=microsoft.jet.oledb.4.0;data source=c:/path/file.mdb
     *
     * @param string $str String to check
     * @return bool True if it's an OLEDB connection string
     */
    /**
     * Het `Data Source=`-pad uit een OLEDB-string, met genormaliseerde scheidingstekens.
     * '' als er geen in staat. Losgemaakt uit createConnectionFromOleDb zodat
     * dsnForConnection() dezelfde omzetting kan doen zonder te verbinden.
     */
    private static function oleDbDataSource(string $oleDbString): string
    {
        foreach (explode(';', $oleDbString) as $part) {
            $part = trim($part);
            if (stripos($part, 'data source=') === 0) {
                return str_replace('\\', '/', substr($part, strlen('data source=')));
            }
        }
        return '';
    }

    private static function isOleDbConnectionString($str): bool   // untyped on purpose: callers pass whatever a "connection" is (name, PDO, id)
    {
        $lower = strtolower((string) $str);
        return (
            strpos($lower, 'provider=') !== false ||
            strpos($lower, 'data source=') !== false ||
            strpos($lower, 'microsoft.jet.oledb') !== false ||
            strpos($lower, 'microsoft.ace.oledb') !== false
        );
    }

    /**
     * Create a PDO connection from an OLEDB connection string
     *
     * Converts legacy OLEDB connection strings to ODBC format:
     * Input:  provider=microsoft.jet.oledb.4.0;data source=c:/path/file.mdb
     * Output: odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=c:/path/file.mdb
     *
     * @param string $oleDbString OLEDB connection string
     * @return PDO Database connection
     * @throws PDOException If connection fails
     */
    private static function createConnectionFromOleDb(string $oleDbString): PDO
    {
        $dataSource = self::oleDbDataSource($oleDbString);

        if ($dataSource === '') {
            throw new PDOException("Could not extract data source from OLEDB string: $oleDbString");
        }

        // Create cache key from the data source path
        $cacheKey = 'oledb_' . md5($dataSource);

        // Check if we already have this connection
        if (isset(self::$namedConnections[$cacheKey]) && self::$enablePooling) {
            return self::$namedConnections[$cacheKey];
        }

        // Build ODBC DSN for Access database
        $driver = 'Microsoft Access Driver (*.mdb, *.accdb)';
        $dsn = "odbc:Driver={{$driver}};Dbq={$dataSource}";

        // Create connection
        $conn = self::createPDOConnection($dsn, $cacheKey);

        // Store in pool
        self::$namedConnections[$cacheKey] = $conn;

        return $conn;
    }

    /**
     * Get table schema information
     *
     * Returns a RecordSet containing column metadata for the specified table.
     * Simulates ADO's OpenSchema method for schema discovery.
     *
     * @param mixed $connection Database connection or connection name
     * @param string $tableName Name of the table
     * @return RecordSet RecordSet with schema information
     */
    public static function getTableSchema($connection, string $tableName): RecordSet
    {
        try {
            // Get the PDO connection
            if (is_string($connection)) {
                $pdo = self::getNamedConnection($connection);
            } elseif ($connection instanceof PDO) {
                $pdo = $connection;
            } else {
                $pdo = self::getConnection();
            }

            // Get driver name to determine appropriate schema query
            $driverName = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $columns = [];

            if (strpos($driverName, 'odbc') !== false || strpos($driverName, 'sqlsrv') !== false) {
                // For ODBC (Access) and SQL Server, use INFORMATION_SCHEMA
                $sql = "SELECT
                    COLUMN_NAME as COLUMN_NAME,
                    DATA_TYPE as DATA_TYPE,
                    CHARACTER_MAXIMUM_LENGTH as CHARACTER_MAXIMUM_LENGTH,
                    NUMERIC_PRECISION as NUMERIC_PRECISION,
                    NUMERIC_SCALE as NUMERIC_SCALE,
                    IS_NULLABLE as IS_NULLABLE,
                    COLUMN_DEFAULT as COLUMN_DEFAULT,
                    ORDINAL_POSITION as ORDINAL_POSITION,
                    DATETIME_PRECISION as DATETIME_PRECISION
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_NAME = ?
                ORDER BY ORDINAL_POSITION";

                $stmt = $pdo->prepare($sql);
                $stmt->execute([$tableName]);
                $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } elseif (strpos($driverName, 'mysql') !== false) {
                // For MySQL
                $sql = "SELECT
                    COLUMN_NAME,
                    DATA_TYPE,
                    CHARACTER_MAXIMUM_LENGTH,
                    NUMERIC_PRECISION,
                    NUMERIC_SCALE,
                    IS_NULLABLE,
                    COLUMN_DEFAULT,
                    ORDINAL_POSITION,
                    0 as DATETIME_PRECISION
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_NAME = ? AND TABLE_SCHEMA = DATABASE()
                ORDER BY ORDINAL_POSITION";

                $stmt = $pdo->prepare($sql);
                $stmt->execute([$tableName]);
                $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                // Generic fallback - empty result
                $columns = [];
            }

            // Create and populate a RecordSet with the results using ArrayIterator
            $iterator = new \ArrayIterator($columns);
            $recordset = new RecordSet($iterator, false, true);

            return $recordset;

        } catch (\Exception $e) {
            self::$lastError = $e->getMessage();
            // Return empty recordset on error
            $iterator = new \ArrayIterator([]);
            $recordset = new RecordSet($iterator, false, true);
            return $recordset;
        }
    }

    // =========================================================================
    // PDO Schema Modification Methods (used by MigrationService)
    // =========================================================================

    /**
     * Run a schema statement, translated to the dialect this connection speaks.
     *
     * Migrations write ONE statement, in the platform's Access dialect, and this
     * turns it into whatever the target actually accepts (SQL::processDdl). That
     * split is the point: a migration describes the schema change, the Database
     * class knows the backends. The alternative — each migration branching on the
     * driver — is how migration 1.0.1 came to hand `AUTOINCREMENT PRIMARY KEY` to
     * SQLite and fail the whole run on a fresh site.
     *
     * Throws on failure, exactly like the PDO::exec() it replaces, so the calling
     * migration's existing try/catch keeps working unchanged.
     *
     * @param PDO    $conn PDO connection
     * @param string $sql  CREATE TABLE / ALTER TABLE / CREATE INDEX / DROP INDEX
     * @return int         Rows affected, as PDO::exec() reports it (0 for DDL)
     */
    public static function executeDdl(PDO $conn, string $sql): int
    {
        $translated = SQL::processDdl($conn, $sql);
        if ($translated !== $sql) {
            self::debugSQL('DDL TRANSLATED', "Before: " . $sql . "\n\nAfter: " . $translated);
        }
        self::$lastSQL = $translated;
        return (int) $conn->exec($translated);
    }

    /**
     * Check if a table exists using a PDO connection
     *
     * @param PDO $conn PDO connection
     * @param string $table Table name
     * @return bool
     */
    public static function tableExistsPDO(PDO $conn, string $table): bool
    {
        try {
            $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

            if ($driver === 'sqlite') {
                $stmt = $conn->query("SELECT name FROM sqlite_master WHERE type='table' AND name='$table'");
                return $stmt->fetch() !== false;
            } elseif ($driver === 'odbc') {
                // Access - try to select from the table. The fetch is not optional:
                // the PDO ODBC Access driver often surfaces "table does not exist"
                // only when the rows are actually touched, so a bare query() that
                // returns a statement is not proof the table is there.
                $stmt = $conn->query("SELECT TOP 1 * FROM [$table]");
                if ($stmt === false) {
                    return false;
                }
                $stmt->fetchColumn();
                return true;
            } elseif ($driver === 'pgsql') {
                $stmt = $conn->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = CURRENT_SCHEMA() AND TABLE_NAME = ?");
                $stmt->execute([strtolower($table)]);
                return (int)$stmt->fetchColumn() > 0;
            } else {
                $stmt = $conn->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_NAME = '$table'");
                return (int)$stmt->fetchColumn() > 0;
            }
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Does this column exist? Answered by asking for it — the one probe that needs
     * no per-driver catalogue query, because SQL::processSQL() turns `TOP 1` into
     * whatever the connection uses to limit a row.
     *
     * @param PDO $conn PDO connection
     * @param string $table Table name
     * @param string $column Column name
     */
    public static function columnExistsPDO(PDO $conn, string $table, string $column): bool
    {
        try {
            $conn->query(SQL::processSQL($conn, "SELECT TOP 1 [$column] FROM [$table]"));
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Add a column to a table using a PDO connection
     *
     * @param PDO $conn PDO connection
     * @param string $table Table name
     * @param string $column Column name
     * @param string $dataType Data type (e.g., 'VARCHAR(255)', 'INTEGER', 'YESNO', 'MEMO')
     * @param string|null $default Default value
     * @return array ['success' => bool, 'error' => string|null, 'sql' => string]
     */
    public static function addColumnPDO(PDO $conn, string $table, string $column, string $dataType, ?string $default = null): array
    {
        try {
            $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

            if (self::columnExistsPDO($conn, $table, $column)) {
                return ['success' => true, 'error' => null, 'message' => 'Kolom bestaat al', 'sql' => ''];
            }

            // Access ODBC does not support DEFAULT in ALTER TABLE ADD COLUMN at all
            // (the Jet/ACE ODBC driver speaks ANSI-89: "De instructie ALTER TABLE
            // bevat een syntaxisfout", also for YESNO). Use a separate UPDATE for
            // defaults; a YESNO column is already False for existing rows, so a
            // FALSE default needs no UPDATE at all.
            $defaultClause = '';
            $needsDefaultUpdate = false;

            if ($default !== null && $default !== '') {
                if ($driver === 'odbc') {
                    if (strtoupper($dataType) === 'YESNO') {
                        $isTrue = strtoupper($default) === 'TRUE' || $default === '1' || $default === '-1';
                        $default = $isTrue ? 'True' : 'False';
                        $needsDefaultUpdate = $isTrue;
                    } else {
                        $needsDefaultUpdate = true;
                    }
                } else {
                    // Non-Access: build DEFAULT clause normally
                    if (strtoupper($dataType) === 'YESNO') {
                        $defaultClause = ' DEFAULT ' . (strtoupper($default) === 'TRUE' || $default === '1' ? 'TRUE' : 'FALSE');
                    } elseif (is_numeric($default)) {
                        $defaultClause = ' DEFAULT ' . $default;
                    } else {
                        $defaultClause = " DEFAULT '$default'";
                    }
                }
            }

            $sql = "ALTER TABLE [$table] ADD COLUMN [$column] $dataType$defaultClause";

            // SQL Server doesn't use COLUMN keyword
            if ($driver === 'sqlsrv' || $driver === 'mssql' || $driver === 'dblib') {
                $sql = "ALTER TABLE [$table] ADD [$column] $dataType$defaultClause";
            }

            // Through executeDdl(), so the Access type names the migrations use
            // (MEMO, YESNO, LONG) arrive as whatever this backend calls them.
            self::executeDdl($conn, $sql);
            $sql = self::getLastSQL();   // report what actually ran, not what we built

            // For Access: set default value via UPDATE on existing rows
            if ($needsDefaultUpdate) {
                $isYesNo = strtoupper($dataType) === 'YESNO';
                $defaultVal = is_numeric($default) || $isYesNo
                    ? $default
                    : "'" . str_replace("'", "''", (string) $default) . "'";
                // A new YESNO column is False everywhere (never NULL): set all rows.
                $conn->exec("UPDATE [$table] SET [$column] = $defaultVal" . ($isYesNo ? '' : " WHERE [$column] IS NULL"));
            }

            return ['success' => true, 'error' => null, 'sql' => $sql];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'sql' => $sql ?? ''];
        }
    }

    /**
     * Drop a column from a table using a PDO connection
     *
     * @param PDO $conn PDO connection
     * @param string $table Table name
     * @param string $column Column name
     * @return array ['success' => bool, 'error' => string|null]
     */
    public static function dropColumnPDO(PDO $conn, string $table, string $column): array
    {
        try {
            if (!self::columnExistsPDO($conn, $table, $column)) {
                return ['success' => true, 'error' => null, 'message' => 'Kolom bestaat niet (al verwijderd)'];
            }

            $sql = "ALTER TABLE [$table] DROP COLUMN [$column]";
            self::executeDdl($conn, $sql);

            return ['success' => true, 'error' => null];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Add an index to a table using a PDO connection
     *
     * @param PDO $conn PDO connection
     * @param string $table Table name
     * @param array $columns Column names
     * @param string $indexName Index name
     * @return array ['success' => bool, 'error' => string|null]
     */
    public static function addIndexPDO(PDO $conn, string $table, array $columns, string $indexName): array
    {
        try {
            // Check if index already exists by trying to create it
            $columnList = implode(', ', array_map(fn($c) => "[$c]", $columns));
            $sql = "CREATE INDEX [$indexName] ON [$table] ($columnList)";

            self::executeDdl($conn, $sql);

            return ['success' => true, 'error' => null, 'sql' => self::getLastSQL()];
        } catch (\Exception $e) {
            $msg = $e->getMessage();
            // If index already exists, treat as success
            // Matches: "already exists", "bestaat al", "bevat al een index", "duplicate"
            if (stripos($msg, 'already exists') !== false || stripos($msg, 'bestaat al') !== false || stripos($msg, 'bevat al') !== false || stripos($msg, 'duplicate') !== false) {
                return ['success' => true, 'error' => null, 'message' => 'Index bestaat al'];
            }
            return ['success' => false, 'error' => $msg, 'sql' => $sql];
        }
    }

    /**
     * Drop an index from a table using a PDO connection
     *
     * @param PDO $conn PDO connection
     * @param string $table Table name
     * @param string $indexName Index name
     * @return array ['success' => bool, 'error' => string|null]
     */
    public static function dropIndexPDO(PDO $conn, string $table, string $indexName): array
    {
        try {
            // Access and SQL Server name the table, SQLite does not — processDdl()
            // drops the ON clause where it doesn't belong.
            self::executeDdl($conn, "DROP INDEX [$indexName] ON [$table]");

            return ['success' => true, 'error' => null, 'sql' => self::getLastSQL()];
        } catch (\Exception $e) {
            $msg = $e->getMessage();
            // If index doesn't exist, treat as success (idempotent re-run).
            // Access ODBC reports a missing index as "-1404 No such index 'X' on
            // table 'Y'." — note the phrase is "No such index", which contains
            // neither "not found" nor "does not exist"; without matching it a
            // benign already-dropped index (legacy DB already at the target
            // schema) fails the whole migration. Include the Access wording plus
            // the "could/cannot find the object" phrasing other drivers use.
            $needles = [
                'not found', 'does not exist', 'no such', 'could not find', 'cannot find',
                'niet gevonden', 'kan niet vinden', 'bestaat niet',
            ];
            foreach ($needles as $needle) {
                if (stripos($msg, $needle) !== false) {
                    return ['success' => true, 'error' => null, 'message' => 'Index bestaat niet (al verwijderd)'];
                }
            }
            return ['success' => false, 'error' => $msg, 'sql' => self::getLastSQL()];
        }
    }

    /**
     * Rename a table using a PDO connection
     *
     * @param PDO $conn PDO connection
     * @param string $oldName Old table name
     * @param string $newName New table name
     * @return array ['success' => bool, 'error' => string|null]
     */
    public static function renameTablePDO(PDO $conn, string $oldName, string $newName): array
    {
        try {
            $driver = $conn->getAttribute(PDO::ATTR_DRIVER_NAME);

            if ($driver === 'odbc') {
                // Access doesn't support ALTER TABLE RENAME directly
                // Use a workaround: SELECT INTO new, then DROP old
                $sql = "SELECT * INTO [$newName] FROM [$oldName]";
                $conn->exec($sql);
                $conn->exec("DROP TABLE [$oldName]");
            } elseif ($driver === 'sqlite') {
                $sql = "ALTER TABLE [$oldName] RENAME TO [$newName]";
                $conn->exec($sql);
            } elseif ($driver === 'mysql') {
                $sql = "RENAME TABLE [$oldName] TO [$newName]";
                $conn->exec($sql);
            } elseif ($driver === 'pgsql') {
                $conn->exec(SQL::processSQL($conn, "ALTER TABLE [$oldName] RENAME TO [$newName]"));
            } else {
                // SQL Server
                $sql = "EXEC sp_rename '$oldName', '$newName'";
                $conn->exec($sql);
            }

            return ['success' => true, 'error' => null];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Absoluut pad? Windows ("C:\\...", "\\\\server\\share") en Unix ("/var/...").
     */
    private static function isAbsoluutPad(string $pad): bool
    {
        return $pad !== '' && (
            $pad[0] === '/' || $pad[0] === '\\'
            || (strlen($pad) > 2 && ctype_alpha($pad[0]) && $pad[1] === ':')
        );
    }
}
