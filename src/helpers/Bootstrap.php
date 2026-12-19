<?php
/**
 * Bootstrap - Initializes the application environment
 *
 * Refactored from the monolithic _bootstrap.php into a reusable class.
 * Each project calls Bootstrap::init() with project-specific configuration.
 *
 * @package App\Library
 */

declare(strict_types=1);

namespace App\Library;

class Bootstrap
{
    /**
     * Fallback platform version — only used if the package composer.json can't
     * be read. The SINGLE source of truth is the "version" field in the
     * platform's own composer.json; getPlatformVersion() reads it (once, then
     * cached). Keep this roughly current as a safety net, but you no longer
     * have to bump it on every release — composer.json is the one place.
     *
     * Reading the committed composer.json file directly (not Composer's
     * InstalledVersions) is robust for branch-tracking sites
     * (`"stenversonline/platform": "dev-main"`): InstalledVersions reports
     * "dev-main", but the file's "version" field is the real number.
     */
    public const VERSION = '1.28.44';

    /** @var string Project root directory */
    private static string $rootDir = '';

    /** @var array Configuration options */
    private static array $config = [];

    /** @var array Timing measurements */
    private static array $timing = [];

    /** @var float Start time */
    private static float $startTime = 0;

    /**
     * Initialize the application.
     *
     * @param string $rootDir Project root directory (where _bootstrap.php lives)
     * @param array $config Configuration options:
     *   - app_config:    Path to app.php (project config)
     *   - global_asa:    Path to global.asa.php (secrets/init)
     *   - session_dir:   Path to sessions directory
     *   - constants_file: Path to _bootstrap_constants.inc
     *   - log_dir:       Path to logs directory
     *   - db_dir:        Path to database directory
     *   - env_file:      Specific .env file to load (null = auto-detect)
     */
    public static function init(string $rootDir, array $config = []): void
    {
        self::$startTime = $GLOBALS['_bootstrap_start'] ?? microtime(true);
        $GLOBALS['_bootstrap_start'] = self::$startTime;
        $GLOBALS['_bootstrap_timing'] = [];

        self::$rootDir = $rootDir;
        self::$config = array_merge([
            'app_config'     => $rootDir . '/app.php',
            'global_asa'     => $rootDir . '/global.asa.php',
            'session_dir'    => $rootDir . '/.sessions',
            'constants_file' => $rootDir . '/_bootstrap_constants.inc',
            'log_dir'        => $rootDir . '/.logs',
            'db_dir'         => $rootDir . '/db',
            'env_file'       => null, // auto-detect
            'session_alleen_lezen' => false, // zie sessieStartOpties()
            'session_open_paden'   => [],
        ], $config);

        self::initEncoding();
        Request::joinRepeatedFields();
        self::recordTiming('init');

        self::loadConstants();

        self::detectAndLoadEnv();
        self::recordTiming('env_detect');

        // Bootstrap phase: errors ON so any failure before .env is read is
        // visible (never a silent white-screen during boot).
        self::configureErrorDisplay(true);

        self::sqliteEmergencyRecovery();

        self::loadDotenv();
        self::recordTiming('autoload');

        // After .env: the session cookie reads SESSION_COOKIE_* from the settings.
        self::initSession();
        self::recordTiming('session');

        // .env is loaded now — re-apply with the REAL APP_ENVIRONMENT: stays
        // verbose for non-prod / FORCE_DEBUG, switches off for production runtime.
        self::configureErrorDisplay(false);

        self::initApplication();
        self::recordTiming('app_init');

        self::registerErrorHandler();
        self::loadSpecificHelpers();
        self::defineAdoConstants();
        self::recordTiming('error_handler');

        // Blocked IPs stop here with a 403; a 404 on a hack path counts towards a
        // block. Before the page runs, so before the site's 404.php.
        HackBlocker::guard($rootDir);

        // Yesterday's 404 digest, when the site asks for one (Systeeminstellingen).
        NotFoundDigest::maybeSend(self::$config['log_dir'] . '/404');

        self::registerEmailLog();

        // Helpers are loaded via Composer autoload, but we still need aliases
        self::createClassAliases();
        self::recordTiming('helpers');

        self::loadLegacyClasses();
        self::recordTiming('aliases');

        self::loadLegacyLibFiles();
        self::recordTiming('lib_inc');

        self::initGlobalVariables();

        self::loadFieldTypes();
        self::recordTiming('fldtypes');

        self::loadCmaRepository();
        self::recordTiming('cma_repo');

        self::loadCmaConnect();
        self::recordTiming('cma_connect');

        self::initDatabaseConnections();
        self::recordTiming('db_init');

        self::initSessionData();

        self::checkMigrations();

        self::recordTiming('total');
    }

    /**
     * Get the platform package version — the "version" field from the platform's
     * own composer.json (the single centralised source, bumped each release).
     *
     * The file is parsed at most once per version: memoized for the request,
     * then cached cross-request in APCu (or the session when APCu is absent).
     * The cache key carries the file's mtime, so a deploy that replaces
     * composer.json is seen on the next request — without it, a session that
     * outlived the deploy (or an app pool that was not recycled) kept showing
     * the old version.
     */
    public static function getPlatformVersion(): string
    {
        static $memo = null;
        if ($memo !== null) {
            return $memo;
        }

        $mtime = @filemtime(self::composerPath());
        $cacheKey = 'cma_platform_version_' . ($mtime ?: 0);
        if (function_exists('apcu_fetch')) {
            $hit = apcu_fetch($cacheKey);
            if (is_string($hit) && $hit !== '') {
                return $memo = $hit;
            }
        } elseif (!empty($_SESSION[$cacheKey]) && is_string($_SESSION[$cacheKey])) {
            return $memo = $_SESSION[$cacheKey];
        }

        $memo = self::readVersionFromComposer();

        if (function_exists('apcu_store')) {
            apcu_store($cacheKey, $memo, 86400);
        } elseif (session_id() !== '' && !headers_sent()) {
            Session::set($cacheKey, $memo);
        }

        return $memo;
    }

    /**
     * Read the "version" field from the platform's own composer.json (package
     * root, resolved relative to this file so it works from vendor/). Falls back
     * to self::VERSION when the file is missing/unreadable/lacks a version.
     */
    private static function readVersionFromComposer(): string
    {
        $composerPath = self::composerPath();
        if (is_readable($composerPath)) {
            $data = json_decode((string) file_get_contents($composerPath), true);
            if (is_array($data) && !empty($data['version']) && is_string($data['version'])) {
                return $data['version'];
            }
        }
        return self::VERSION;
    }

    private static function composerPath(): string
    {
        return __DIR__ . '/../../composer.json';
    }

    /**
     * Get the project root directory.
     */
    public static function getRootDir(): string
    {
        return self::$rootDir;
    }

    /**
     * Register the data/rep/users connections from databases.json.
     *
     * init() does this itself. This entry point is for sites that predate it and
     * still run their own _bootstrap.php: without it they have to rebuild the
     * name mapping and the DSN conversion by hand, which is how a site ends up
     * silently running on the legacy conn_* globals instead of databases.json.
     *
     * @param string $rootDir Project root, used when init() has not set one
     */
    public static function registerDatabaseConnections(string $rootDir = ''): void
    {
        if ($rootDir !== '' && self::$rootDir === '') {
            self::$rootDir = rtrim($rootDir, "/\\");
        }
        self::initDatabaseConnections();
    }

    /**
     * Get a config value.
     */
    public static function getConfig(string $key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }

    // =========================================================================
    // Private initialization methods
    // =========================================================================

    private static function initEncoding(): void
    {
        if (function_exists('mb_internal_encoding')) {
            mb_internal_encoding('UTF-8');
            mb_http_output('UTF-8');
        }
    }

    private static function initSession(): void
    {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }

        $sessionDir = self::$config['session_dir'];

        // Session files live in a dot-directory (.sessions) so they read as
        // non-web content next to the site code. Sites configured with the
        // legacy plain 'sessions' name are migrated once via rename (keeps
        // active sessions); if the rename fails (open handles) while no
        // .sessions exists yet, a fresh dot-dir is created below and the old
        // directory is simply abandoned — users log in again once.
        if (basename($sessionDir) === 'sessions') {
            $dotDir = dirname($sessionDir) . '/.sessions';
            if (!is_dir($dotDir) && is_dir($sessionDir)) {
                @rename($sessionDir, $dotDir);
            }
            $sessionDir = $dotDir;
        }

        // Deterministic garbage collection: some distros/php.ini's set
        // gc_probability to 0 or 1/1000, leaving the session dir to grow
        // forever. 1/100 on session_start keeps it bounded (files older than
        // session.gc_maxlifetime are removed by PHP's own files-handler GC).
        @ini_set('session.gc_probability', '1');
        @ini_set('session.gc_divisor', '100');

        // Cache session directory check in APCu (v2 key: the pre-.sessions
        // flag must not skip the existence check for the renamed dir)
        $sessionDirChecked = false;
        if (function_exists('apcu_fetch') && apcu_fetch('session_dir_ok2') === true) {
            session_save_path($sessionDir);
            $sessionDirChecked = true;
        }

        if (!$sessionDirChecked && !is_dir($sessionDir)) {
            if (!@mkdir($sessionDir, 0755, true)) {
                self::bootstrapError("Failed to create session directory: $sessionDir", 'BOOTSTRAP_SESSION_DIR_CREATE');
            } else {
                session_save_path($sessionDir);
                if (function_exists('apcu_store')) {
                    apcu_store('session_dir_ok2', true, 3600);
                }
            }
        } elseif (!$sessionDirChecked) {
            if (!is_writable($sessionDir)) {
                self::bootstrapError("Session directory not writable: $sessionDir", 'BOOTSTRAP_SESSION_DIR_PERMS');
                @chmod($sessionDir, 0777);
            } else {
                session_save_path($sessionDir);
                if (function_exists('apcu_store')) {
                    apcu_store('session_dir_ok2', true, 3600);
                }
            }
        }

        // SESSION_COOKIE_* (Systeeminstellingen); platform defaults before app.php exists
        session_set_cookie_params([
            'lifetime' => (int) Settings::get('session_cookie_lifetime'),
            'path' => '/',
            'secure' => (bool) Settings::get('session_cookie_secure'),
            'httponly' => true,
            'samesite' => (string) Settings::get('session_cookie_samesite'),
        ]);

        session_cache_limiter('');

        try {
            session_start(self::sessieStartOpties(
                (bool) self::$config['session_alleen_lezen'],
                (array) self::$config['session_open_paden'],
                (string) ($_SERVER['REQUEST_URI'] ?? '')
            ));
        } catch (\Exception $e) {
            self::bootstrapError("Failed to start session: " . $e->getMessage(), 'BOOTSTRAP_SESSION_START');
        }
    }

    private static function loadConstants(): void
    {
        $file = self::$config['constants_file'];
        if ($file && file_exists($file)) {
            require_once $file;
        }
    }

    private static function detectAndLoadEnv(): void
    {
        // Legacy per-environment files — kept only as a fallback so boxes
        // that haven't been migrated to a single .env keep working.
        $envFileMap = [
            'L' => '.env.local',
            'O' => '.env.development',
            'T' => '.env.test',
            'A' => '.env.acceptance',
            'P' => '.env.production',
        ];

        $envFile = self::$config['env_file'];
        if (!$envFile) {
            // SINGLE-FILE MODEL (preferred): one .env per machine holds
            // everything, including APP_ENVIRONMENT. APP_ENVIRONMENT is just a
            // variable INSIDE the file now — it no longer selects which file
            // to load. This removes the "which .env.<x> holds my secret?"
            // confusion (the app + deploy.php now read the same .env).
            if (file_exists(self::$rootDir . '/.env')) {
                $envFile = '.env';
            } else {
                // No single .env — fall back to the legacy environment files.
                $appEnv = $_ENV['APP_ENVIRONMENT'] ?? $_SERVER['APP_ENVIRONMENT'] ?? null;
                if ($appEnv && isset($envFileMap[$appEnv])) {
                    $envFile = $envFileMap[$appEnv];
                    if (!file_exists(self::$rootDir . '/' . $envFile)) {
                        self::bootstrapError(
                            "Neither .env nor $envFile (APP_ENVIRONMENT=$appEnv) exists on the site root. Create a .env (copy from .env.example).",
                            'BOOTSTRAP_ENV_FILE_MISSING'
                        );
                    }
                } else {
                    $envFile = '.env';
                    foreach ($envFileMap as $candidate) {
                        if (file_exists(self::$rootDir . '/' . $candidate)) {
                            $envFile = $candidate;
                            break;
                        }
                    }
                }
            }
        }

        // ASSUME PROD until .env is actually read. We deliberately do NOT peek
        // into the file for APP_ENVIRONMENT — error display stays OFF (fail-safe)
        // through the dotenv load, and configureErrorDisplay() is called again
        // AFTER loadDotenv() to switch on verbose errors once we positively know
        // the environment is non-prod (it now lives inside the loaded .env).
        $GLOBALS['_env_file'] = $envFile;
        $GLOBALS['_app_env'] = strtoupper((string)($_ENV['APP_ENVIRONMENT'] ?? $_SERVER['APP_ENVIRONMENT'] ?? 'P'));
    }

    /**
     * @param bool $bootstrapPhase True on the pre-dotenv call, when .env hasn't
     *   been read yet so the real APP_ENVIRONMENT is unknown. We turn errors ON
     *   then so a failure during early boot (constants / env detect / dotenv
     *   load) is never a silent white-screen — that's the worst case to debug.
     */
    private static function configureErrorDisplay(bool $bootstrapPhase = false): void
    {
        $appEnv = strtoupper((string)($_ENV['APP_ENVIRONMENT'] ?? $_SERVER['APP_ENVIRONMENT'] ?? 'P'));
        $GLOBALS['_app_env'] = $appEnv;

        $forceDebug = (string)($_ENV['FORCE_DEBUG'] ?? getenv('FORCE_DEBUG') ?: '') === '1';

        // Errors ON (verbose) whenever we need to SEE them: during the bootstrap
        // phase (env not loaded yet), in any non-prod environment, or when
        // FORCE_DEBUG=1 forces it on production too.
        if ($bootstrapPhase || $appEnv !== 'P' || $forceDebug) {
            error_reporting(E_ALL);
            ini_set('display_errors', '1');
            ini_set('display_startup_errors', '1');
            ini_set('html_errors', '1');
            return;
        }

        // Production runtime (env now known, not forced): don't leak to the page.
        // Errors still go to the log; flip on per-request with FORCE_DEBUG=1.
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
    }

    private static function sqliteEmergencyRecovery(): void
    {
        $dbDir = self::$config['db_dir'];
        $flagFile = $dbDir . '/sqlite_emergency_recovery.flag';

        if (!file_exists($flagFile)) {
            return;
        }

        $dbPath = $dbDir . '/cmausers.sqlite';
        $log = [];

        $flagContent = @file_get_contents($flagFile);
        $log[] = 'Emergency recovery triggered at ' . date('Y-m-d H:i:s');
        $log[] = 'Flag content: ' . ($flagContent ?: '(empty)');

        foreach (['-wal', '-shm'] as $suffix) {
            $file = $dbPath . $suffix;
            if (file_exists($file)) {
                $log[] = (@unlink($file) ? 'Deleted: ' : 'Failed to delete: ') . $file;
            }
        }

        @file_put_contents($dbDir . '/sqlite_recovery.log', implode("\n", $log) . "\n\n", FILE_APPEND);
        @unlink($flagFile);

        $GLOBALS['_sqlite_recovery_performed'] = true;
    }

    private static function loadDotenv(): void
    {
        // .env is a flat KEY=VALUE file — parsed by our own EnvFile reader
        // (no vlucas/phpdotenv dependency). Immutable: existing OS/env vars win.
        $envFile = $GLOBALS['_env_file'] ?? '.env';
        EnvFile::loadInto(self::$rootDir . '/' . $envFile);
    }

    private static function initApplication(): void
    {
        if (isset($GLOBALS['Application'])) {
            return;
        }

        $GLOBALS['Application'] = [];

        // Backward-compat for legacy per-environment .env files. The single-.env
        // model (v1.23+) reads APP_ENVIRONMENT only from INSIDE the loaded file,
        // but legacy sites select their environment by FILENAME (.env.production,
        // .env.acceptance, …) and may not carry an explicit APP_ENVIRONMENT line.
        // Without this, app.php's `$_ENV['APP_ENVIRONMENT'] ?? 'O'` defaults a
        // production box to 'O' (development) → global.asa.php then wires up the
        // LOCAL SQLite databases (cmausers.sqlite) instead of the real ones →
        // "no such table: tblUsers" and a dead login. Derive APP_ENVIRONMENT from
        // the loaded filename when it wasn't set by the file itself or the OS env.
        if (!isset($_ENV['APP_ENVIRONMENT']) && !isset($_SERVER['APP_ENVIRONMENT'])) {
            $envByFile = [
                '.env.local'       => 'L',
                '.env.development' => 'O',
                '.env.test'        => 'T',
                '.env.acceptance'  => 'A',
                '.env.production'  => 'P',
            ];
            $loadedEnvFile = $GLOBALS['_env_file'] ?? '';
            if (isset($envByFile[$loadedEnvFile])) {
                $_ENV['APP_ENVIRONMENT']     = $envByFile[$loadedEnvFile];
                $_SERVER['APP_ENVIRONMENT']  = $envByFile[$loadedEnvFile];
                $GLOBALS['_app_env']         = $envByFile[$loadedEnvFile];
            }
        }

        // Load project-specific config
        $appConfig = self::$config['app_config'];
        if ($appConfig && file_exists($appConfig)) {
            require_once $appConfig;
        }
        // The site's own settings (app.php: settings_extra / settings_groups_extra)
        // join the registry here, before Application_OnStart runs.
        Settings::registerExtra(
            (array) Application::get('settings_extra', []),
            (array) Application::get('settings_groups_extra', [])
        );

        $environment = $_ENV['APP_ENVIRONMENT'] ?? $GLOBALS['Application']['omgeving'] ?? 'P';
        $skipFlag = in_array(strtoupper((string) $environment), ['O', 'L']);

        $appStarted = false;

        if (!$skipFlag) {
            $fileCacheExists = file_exists(self::$rootDir . '/.app_started');

            if (function_exists('apcu_fetch')) {
                $appStarted = apcu_fetch('application_started');

                // Deleting .app_started is the manual reset: APCu says started but the
                // file is gone, so clear the cache and start again. Only when the flag
                // says the file WAS written ('file', or a bare true) - if it could not be
                // written (read-only root), a missing file means nothing and would
                // otherwise clear the whole cache on every request.
                if ($appStarted && $appStarted !== 'apcu' && !$fileCacheExists) {
                    if (class_exists('\\App\\Library\\Cache')) {
                        \App\Library\Cache::clear();
                    } else {
                        apcu_clear_cache();
                    }
                    $appStarted = false;
                }
            } elseif ($fileCacheExists) {
                $appStarted = true;
            }
        }

        if (!$appStarted) {
            try {
                $globalAsa = self::$config['global_asa'];
                if ($globalAsa && file_exists($globalAsa)) {
                    require_once $globalAsa;
                }

                if (function_exists('Application_OnStart')) {
                    Application_OnStart();
                }

                if (!$skipFlag) {
                    // Always write the file: it is what the reset check above looks at.
                    // With APCu the flag also records whether the file exists ('file') or
                    // could not be written ('apcu'), so that check never fires on a file
                    // that never was.
                    $flagWritten = @touch(self::$rootDir . '/.app_started');
                    if (function_exists('apcu_store')) {
                        apcu_store('application_started', $flagWritten ? 'file' : 'apcu', 0);
                    }
                }
            } catch (\Exception $e) {
                error_log('Application_OnStart failed: ' . $e->getMessage());

                if (function_exists('apcu_delete')) {
                    apcu_delete('application_started');
                }
                $flagFile = self::$rootDir . '/.app_started';
                if (file_exists($flagFile)) {
                    @unlink($flagFile);
                }

                throw $e;
            }
        }
    }

    private static function registerErrorHandler(): void
    {
        // ErrorHandler is the whole reason errors get caught & logged. If the
        // class is missing (typically stale vendor/ after a partial composer
        // update), failing silently leaves the entire request running
        // unprotected — invisible 500s, no logs, no email alerts. Die loud.
        if (!class_exists('\App\Library\ErrorHandler')) {
            self::bootstrapError(
                'App\\Library\\ErrorHandler class not found — vendor/ is out of sync. Run composer update stenversonline/platform.',
                'BOOTSTRAP_NO_ERROR_HANDLER'
            );
            return;
        }

        \App\Library\ErrorHandler::register([
            'error_log_file' => self::$config['log_dir'] . '/phperrors/php_errors.log'
        ]);
    }

    /**
     * Log every sent mail to tblEmailLog (Beheerstools → Site gezondheid →
     * E-mail log). Registered here, in the bootstrap every request goes
     * through, so front-end mail is logged as well as CMA mail. The service
     * class lives in the synced cma/ tree and is loaded on the first send, so
     * a request that sends nothing pays nothing. EMAIL_LOG_ENABLED=false turns
     * it off.
     */
    private static function registerEmailLog(): void
    {
        if (!EnvFile::flag('EMAIL_LOG_ENABLED', true)) {
            return;
        }
        $service = self::$rootDir . '/cma/classes/Services/EmailLogService.php';
        Email::$afterSend = static function (array $data) use ($service): void {
            try {
                if (!class_exists('\\Cma\\Services\\EmailLogService', false)) {
                    if (!is_file($service)) {
                        return; // cma/ not synced on this site yet
                    }
                    require_once $service;
                }
                \Cma\Services\EmailLogService::log($data);
            } catch (\Throwable $e) {
                error_log('EmailLogService::log failed: ' . $e->getMessage());
            }
        };
    }

    private static function loadSpecificHelpers(): void
    {
        // RecordSet and FormControls need explicit early loading for legacy compatibility
        // With Composer autoload, classes are loaded on first use,
        // but some legacy code expects them to be available immediately
        if (class_exists('\App\Library\RecordSet')) {
            // Trigger autoload
        }
        if (class_exists('\App\Library\FormControls')) {
            // Trigger autoload
        }
    }

    private static function defineAdoConstants(): void
    {
        // Each one separately: a site constants file (or library/config/constants.php) may already have defined only some
        // of them, and converted code uses all of them (an undefined one is a fatal error at the call).
        $constants = [
            'adOpenForwardOnly' => 0, 'adOpenKeyset' => 1, 'adOpenDynamic' => 2, 'adOpenStatic' => 3,
            'adLockReadOnly' => 1, 'adLockPessimistic' => 2, 'adLockOptimistic' => 3, 'adLockBatchOptimistic' => 4,
        ];
        foreach ($constants as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
    }

    private static function createClassAliases(): void
    {
        $aliases = [
            'LibUpload', 'Arr', 'Str', 'SQL', 'Error', 'ErrorHandler',
            'Date', 'Hilight', 'HttpClient', 'Cookie', 'Regexp'
        ];

        foreach ($aliases as $alias) {
            $fqcn = "\\App\\Library\\$alias";
            if (class_exists($fqcn) && !class_exists($alias, false)) {
                class_alias($fqcn, $alias);
            }
        }
    }

    private static function loadLegacyClasses(): void
    {
        // Legacy converted classes (class_table.inc, class_mailer.inc, etc.)
        // These live in library/web/ in the platform, but are copied to library/ in the project
        $classesDir = self::$rootDir . '/library/classes';
        if (!is_dir($classesDir)) {
            return;
        }

        $classFiles = function_exists('apcu_fetch') ? apcu_fetch('bootstrap_class_files') : false;
        if ($classFiles === false) {
            $classFiles = glob($classesDir . '/class_*.inc');
            if (function_exists('apcu_store')) {
                apcu_store('bootstrap_class_files', $classFiles, 3600);
            }
        }

        if ($classFiles) {
            foreach ($classFiles as $classFile) {
                require_once $classFile;
            }
        }
    }

    private static function loadLegacyLibFiles(): void
    {
        $libraryDir = self::$rootDir . '/library';
        if (!is_dir($libraryDir)) {
            return;
        }

        $legacyFiles = function_exists('apcu_fetch') ? apcu_fetch('bootstrap_legacy_lib_files') : false;
        if ($legacyFiles === false) {
            $legacyFiles = glob($libraryDir . '/lib_*.inc');
            if (function_exists('apcu_store')) {
                apcu_store('bootstrap_legacy_lib_files', $legacyFiles, 3600);
            }
        }

        if ($legacyFiles) {
            foreach ($legacyFiles as $file) {
                require_once $file;
            }
        }
    }

    private static function initGlobalVariables(): void
    {
        // Common loop counters from VBScript conversion
        $GLOBALS['t'] = null;
        $GLOBALS['Err'] = 0;

        // SQL escaping control
        $GLOBALS['libSQL_KeepOffAmp'] = false;
        $GLOBALS['libSQL_KeepOffQuotes'] = false;
    }

    private static function loadFieldTypes(): void
    {
        $file = self::$rootDir . '/library/cma_fldtypes.inc';
        if (file_exists($file)) {
            require_once $file;
        }
    }

    private static function loadCmaRepository(): void
    {
        $file = self::$rootDir . '/cma/classes/CmaRepository.php';
        if (file_exists($file)) {
            require_once $file;
        }
    }

    private static function loadCmaConnect(): void
    {
        $file = self::$rootDir . '/library/cma_connect.inc';
        if (file_exists($file)) {
            require_once $file;
        }
    }

    private static function initDatabaseConnections(): void
    {
        if (!class_exists('\App\Library\Database')) {
            return;
        }

        // Single source of truth: build the logical data/rep/users connections
        // from databases.json (per-site data/ preferred, platform default as
        // fallback). Tolerant of the legacy entry names so a site keeps working
        // before the rename migration canonicalises them.
        $logical = [
            'users' => 'users', 'cmausers' => 'users',
            'data' => 'data', 'database' => 'data', 'main' => 'data',
            'rep' => 'rep', 'repository' => 'rep',
        ];
        $dsns = ['data' => '', 'rep' => '', 'users' => ''];
        foreach (self::loadDatabasesConfig() as $entry) {
            $name = strtolower(trim((string)($entry['name'] ?? '')));
            $key = $logical[$name] ?? null;
            if ($key === null && $name !== '' && !isset($dsns[$name])) {
                // Een extra verbinding (bijv. 'rt', een externe PostgreSQL): onder zijn eigen naam registreren, zodat
                // Database::getConnection('rt') en de CMA-tools hem vinden. De registratie is lazy: er wordt niet verbonden.
                $dsns[$name] = \App\Library\Database::dsnFromConfigEntry($entry, self::resolveRootDir());
                continue;
            }
            if ($key === null || $dsns[$key] !== '') {
                continue; // already filled (first match wins)
            }
            $dsns[$key] = \App\Library\Database::dsnFromConfigEntry($entry, self::resolveRootDir());
        }

        // Back-compat: honour the legacy conn_* Application globals (still set in
        // app.php by many consumers, e.g. rec/karaat) for any logical connection
        // databases.json didn't define — BEFORE the Access file default below.
        // databases.json always wins where present; this just stops a conn_*-only
        // site (e.g. one configured for SQL Server in app.php with no
        // data/databases.json) from silently falling through to a non-existent
        // Access main.mdb.
        foreach (['data', 'rep', 'users'] as $key) {
            if ($dsns[$key] === '') {
                $legacy = (string)\App\Library\Application::get('conn_' . $key, '');
                if ($legacy !== '') {
                    $dsns[$key] = $legacy;
                }
            }
        }

        // Access is the default DB format: data/users that databases.json
        // didn't define fall back to the conventional Access file under /db. We
        // NEVER silently fall back to a local SQLite file (that just creates an
        // empty DB and a confusing "no such table" error). 'rep' is deliberately
        // omitted — it's the deprecated repository DB; leaving it empty lets
        // getConnection() fall back to 'data' instead of forcing an Access
        // repository.mdb that often can't be opened (volatile Ace DSN error).
        $accessDefaults = ['data' => 'main.mdb', 'users' => 'CMAUsers.mdb'];
        foreach ($accessDefaults as $key => $file) {
            if ($dsns[$key] === '') {
                $path = self::resolveRootDir() . DIRECTORY_SEPARATOR . 'db' . DIRECTORY_SEPARATOR . $file;
                $dsns[$key] = 'odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=' . $path;
                // The convention only holds when the file is actually there.
                // Otherwise this is a configuration hole, and every query will
                // fail against a path the operator never chose — say so once.
                if (!is_file($path)) {
                    $source = $GLOBALS['_db_config_source'] ?? '';
                    error_log(
                        "No usable '$key' connection in databases.json"
                        . ($source !== '' ? " (read from $source)" : ' (no databases.json found)')
                        . "; falling back to $path, which does not exist"
                    );
                }
            }
        }

        \App\Library\Database::initConnections($dsns);
    }

    /**
     * Project root, also when init() never ran.
     *
     * Sites that predate Bootstrap::init() run their own _bootstrap.php, so
     * self::$rootDir stays empty and every path built from it would start at the
     * filesystem root. Fall back to our own location:
     * vendor/stenversonline/platform/src/helpers -> site root.
     */
    /**
     * The site root. init() sets it on every web request; the fallback below is
     * for CLI tooling and anything that calls a static helper before boot.
     *
     * That fallback used to be dirname(__DIR__, 4), which lands on <site>/vendor
     * — one level short — so loadDatabasesConfig() found no databases.json and
     * silently returned an empty list. A caller then sees "no connections
     * configured" instead of the real ones, which is the worst kind of wrong:
     * plausible and quiet.
     */
    private static function resolveRootDir(): string
    {
        if (self::$rootDir !== '') {
            return self::$rootDir;
        }
        // Installed layout: <site>/vendor/stenversonline/platform/src/helpers
        $vendored = dirname(__DIR__, 5);
        if (is_dir($vendored . '/data') || is_file($vendored . '/app.php')) {
            return $vendored;
        }
        // Platform checkout: <platform>/src/helpers
        $checkout = dirname(__DIR__, 2);
        if (is_dir($checkout . '/cma')) {
            return $checkout;
        }
        return dirname(__DIR__, 4);
    }

    /**
     * Load the databases.json "databases" array. Connections are per-site data,
     * so data/databases.json is the file that counts — that is also the only
     * one Cma\ConfigLoader (and with it every CMA screen) ever reads.
     *
     * cma/config/databases.json is still read second, but the package no longer
     * ships one: it is purely for a site that kept its connections there before
     * they moved to data/. Nothing writes it, so it will not reappear.
     *
     * Public so backup/restore and other tooling resolve the EXACT same config
     * the live connections do, instead of hardcoding one of the two paths.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function loadDatabasesConfig(): array
    {
        $root = self::resolveRootDir();

        $candidates = [
            $root . '/data/databases.json',
            $root . '/cma/config/databases.json',
        ];
        foreach ($candidates as $file) {
            if (!is_file($file)) {
                continue;
            }
            // A file that IS there but can't be used is never skipped quietly:
            // the next candidate is the platform default, whose 'data' entry is
            // empty, so the site ends up on the built-in Access path and the
            // connection error points at a database nobody configured.
            $raw = @file_get_contents($file);
            if ($raw === false) {
                error_log("databases.json unreadable: $file (check read rights for the app pool identity)");
                continue;
            }
            $data = json_decode($raw, true);
            if (is_array($data) && !empty($data['databases']) && is_array($data['databases'])) {
                $GLOBALS['_db_config_source'] = $file;
                return $data['databases'];
            }
            $reason = json_last_error() !== JSON_ERROR_NONE
                ? json_last_error_msg() . ' (a UTF-8 BOM or trailing comma breaks the parse)'
                : 'no non-empty "databases" array';
            error_log("databases.json unusable: $file — $reason");
        }
        return [];
    }

    private static function initSessionData(): void
    {
        if (session_id() !== '' && !isset($_SESSION['_session_initialized'])) {
            Session::set('_session_initialized', true);
            Session::set('_session_start_time', time());
        }
    }

    /**
     * De opties voor session_start(): alleen lezen (read_and_close) of open tot het einde van het verzoek.
     *
     * Een open sessie houdt het sessiebestand op slot tot het verzoek klaar is; elk ander verzoek van dezelfde browser wacht
     * daarop (tabs, lijsten en andere onderdelen die een pagina tegelijk ophaalt, lopen dan achter elkaar). Alleen lezen laat
     * het slot meteen los. Schrijven gaat dan via Session::set()/remove()/flash()/clear(), die de sessie zelf even openen; een
     * rechtstreekse toewijzing aan $_SESSION blijft alleen binnen het verzoek. Daarom staat het standaard uit: zet
     * 'session_alleen_lezen' => true in Bootstrap::init() pas als de site (buiten de CMA, die alleen Session gebruikt) niet
     * rechtstreeks in $_SESSION schrijft, en zet paden die dat wel doen in 'session_open_paden' (bv. ['/profiel/']).
     * Een site met een eigen bootstrap roept deze functie zelf aan, zodat de regel op één plek staat.
     *
     * @param bool          $alleenLezen Alleen lezen aanzetten
     * @param array<string> $openPaden   Padvoorvoegsels (bv. '/profiel/') die de sessie open houden
     * @param string        $uri         REQUEST_URI van dit verzoek
     * @param string        $sapi        PHP_SAPI (de opdrachtregel houdt de sessie open: daar wacht niemand)
     */
    public static function sessieStartOpties(bool $alleenLezen, array $openPaden, string $uri, string $sapi = PHP_SAPI): array
    {
        if (!$alleenLezen || $sapi === 'cli') {
            return [];
        }
        $pad = '/' . ltrim((string) parse_url($uri, PHP_URL_PATH), '/');
        foreach ($openPaden as $open) {
            $open = '/' . trim((string) $open, '/') . '/';
            if (stripos($pad . '/', $open) === 0) {
                return [];
            }
        }
        return ['read_and_close' => true];
    }

    private static function checkMigrations(): void
    {
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';

        if (isset($_SESSION['_migration_check_done']) ||
            strpos($requestUri, '/cma/') === false ||
            strpos($requestUri, '/cma/login.php') !== false ||
            strpos($requestUri, 'tools_migrations.php') !== false ||
            strpos($requestUri, '_api.php') !== false ||
            isset($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            return;
        }

        Session::set('_migration_check_done', true);

        $migrationsFile = self::$rootDir . '/cma/config/migrations.json';
        if (!file_exists($migrationsFile)) {
            return;
        }

        $migrationsData = json_decode((string) file_get_contents($migrationsFile), true);
        $targetVersion = $migrationsData['targetVersion'] ?? '0.0.0';

        // Applied version = the latest row in the _cma_version tracking table
        // in the 'data' database (the same source MigrationService writes to).
        // 'data' is already connected at this point; we never open the
        // deprecated 'rep' database at runtime — doing so on every CMA page
        // caused the Access "volatile Ace DSN" crash (SQLSTATE HY000 / 63).
        // NB: schemaVersion in the JSON is the file *format* version (always
        // "1.0"), NOT the applied DB version — comparing against it made the
        // dashboard show a permanent "migration needed" banner.
        $currentVersion = self::appliedMigrationVersion();

        // Collect migrations newer than what's applied. Counting the real set
        // keeps the dashboard banner's number accurate instead of always 1.
        $pending = [];
        foreach ($migrationsData['migrations'] ?? [] as $migration) {
            if (isset($migration['version'])
                && version_compare((string) $currentVersion, (string) $migration['version'], '<')) {
                $pending[] = $migration['version'];
            }
        }

        if (!empty($pending)) {
            Session::set('_migration_needed', true);
            Session::set('_migration_current', $currentVersion);
            Session::set('_migration_target', $targetVersion);
        }

        // Show migration warning on CMA pages
        if (!empty($_SESSION['_migration_needed']) &&
            strpos($requestUri, '/cma/') !== false &&
            strpos($requestUri, '/cma/login.php') === false &&
            strpos($requestUri, 'tools_migrations.php') === false) {

            $GLOBALS['_pending_migrations'] = array_map(
                static fn($version) => ['current' => $currentVersion, 'target' => $version],
                $pending
            );
        }
    }

    /**
     * Latest applied migration version from the platform's _cma_version
     * tracking table in the 'data' database, or '0.0.0' when the table is
     * absent (fresh install). Mirrors the read in
     * Cma\Services\MigrationService::getLatestVersion() so the boot-time check
     * needs no CMA-layer class; ORDER BY + first-row fetch is driver-portable
     * (no TOP/LIMIT). Reads 'data' only — never the deprecated 'rep'.
     */
    private static function appliedMigrationVersion(?\PDO $conn = null): string
    {
        // "Applied version" is the HIGHEST version ever recorded (semver), NOT the
        // most recently inserted row. Re-running an older migration inserts a fresh
        // row with today's timestamp; ordering by applied_at would pull the reported
        // version back down and make every later migration look pending again — a
        // false-positive "migration needed" banner. Mirrors MigrationService::
        // getLatestVersion(); the two must stay in agreement.
        $conn ??= \App\Library\Database::getConnection('data');
        try {
            $rows = \App\Library\Database::fetchAll('SELECT version FROM _cma_version', [], $conn);
        } catch (\Throwable $e) {
            // A new site has no tracking table yet: migrate.php creates it, and it loads this bootstrap first. A locked or unreadable
            // database is not a new site, and must not look like one: then every migration would seem to be pending.
            if (\App\Library\Database::isLockError($e->getMessage()) || \App\Library\Database::tableExistsPDO($conn, '_cma_version')) {
                throw $e;
            }
            return '0.0.0';
        }
        $latest = '0.0.0';
        foreach ($rows as $row) {
            $v = is_array($row) ? (string)($row['version'] ?? '') : '';
            if ($v !== '' && version_compare($v, $latest, '>')) {
                $latest = $v;
            }
        }
        return $latest;
    }

    private static function bootstrapError(string $message, string $code): void
    {
        if (class_exists('\App\Library\ErrorHandler')) {
            \App\Library\ErrorHandler::handleBootstrapError($message, $code);
        } else {
            trigger_error($message, E_USER_WARNING);
        }
    }

    private static function recordTiming(string $key): void
    {
        $GLOBALS['_bootstrap_timing'][$key] = round((microtime(true) - self::$startTime) * 1000, 1);
    }
}
