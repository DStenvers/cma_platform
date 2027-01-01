<?php

declare(strict_types=1);

namespace App\Library;

use Redis;
use RedisException;

/**
 * Cache Helper Class
 *
 * Provides unified caching interface with support for multiple backends:
 * - Redis (recommended for production)
 * - File-based (fallback)
 * - APCu (in-memory, process-level)
 *
 * Maps VBScript Cache_Get/Cache_Save/Cache_Clear functions
 *
 * Basic Usage:
 *   Cache::set('key', $data, 3600);
 *   $data = Cache::get('key');
 *   Cache::delete('key');
 *   Cache::clear();
 *
 * =============================================================================
 * CROSS-INSTANCE CACHE INVALIDATION
 * =============================================================================
 *
 * Problem: Multiple PHP instances (FastCGI workers) maintain separate APCu
 * caches. When one instance invalidates cache, others don't know.
 *
 * Solution: File-based invalidation signal with optional Redis pub/sub.
 *
 * Architecture:
 * ```
 * ┌─────────────────┐     ┌─────────────────┐     ┌─────────────────┐
 * │   PHP Worker 1  │     │   PHP Worker 2  │     │   PHP Worker N  │
 * │  (APCu/memory)  │     │  (APCu/memory)  │     │  (APCu/memory)  │
 * └────────┬────────┘     └────────┬────────┘     └────────┬────────┘
 *          │                       │                       │
 *          └───────────┬───────────┴───────────┬───────────┘
 *                      │                       │
 *          ┌───────────▼───────────────────────▼───────────┐
 *          │     Shared Invalidation Signal                │
 *          │  (File: cache_invalidation.json OR Redis)     │
 *          └───────────────────────────────────────────────┘
 * ```
 *
 * Cross-Instance API:
 *
 *   // Invalidate a cache group across ALL PHP instances
 *   Cache::invalidateGroup('forms');      // Invalidate form definitions
 *   Cache::invalidateGroup('security');   // Invalidate security/permissions
 *   Cache::invalidateGroup('menu');       // Invalidate menu items
 *   Cache::invalidateAll();               // Invalidate everything
 *
 *   // Get/Set with cross-instance invalidation support
 *   $data = Cache::getWithInvalidation('key', 'forms');
 *   Cache::setWithInvalidation('key', $value, 'forms', 3600);
 *
 *   // Check invalidation status
 *   $status = Cache::getInvalidationStatus();
 *
 * How It Works:
 *   1. When invalidateGroup() is called, it writes a timestamp to a shared
 *      file (cache_invalidation.json)
 *   2. All PHP instances check this file periodically (configurable, default 1s)
 *   3. If an entry's creation time is older than the group's invalidation
 *      time, it's considered stale
 *   4. With Redis, it also publishes to a pub/sub channel for real-time
 *      notification
 *
 * Configuration (via Application):
 *   'cache_invalidation_interval' => 1,      // How often to check (seconds)
 *   'cache_invalidation_ttl' => 86400,       // How long to keep signals (24h default)
 *   'cache_directory' => '/path/to/cache',   // Where to store signal file
 *
 * Cleanup (prevents unbounded growth of cache_invalidation.json):
 *
 *   | Method      | When                              | How                                    |
 *   |-------------|-----------------------------------|----------------------------------------|
 *   | Automatic   | On every invalidateGroup() call   | Prunes entries older than TTL          |
 *   | Manual      | Cache::clearInvalidationSignals() | Deletes the signal file entirely       |
 *   | Cron        | Cache::pruneInvalidationSignals() | Removes expired entries only           |
 *
 *   Example maintenance script:
 *     // Reset all invalidation state
 *     Cache::clearInvalidationSignals();
 *
 *     // Or just prune old entries (e.g., from cron)
 *     $pruned = Cache::pruneInvalidationSignals();
 *     echo "Pruned $pruned expired entries";
 *
 * Benefits:
 *   - Works with file, APCu, or Redis backends
 *   - Minimal overhead (single file read per check interval)
 *   - Supports cache groups for selective invalidation
 *   - Backwards compatible - existing get()/set() still work
 */
class Cache
{
    /**
     * @var string Cache backend type (redis, file, apcu)
     */
    private static $backend = null;

    /**
     * @var Redis|null Redis connection
     */
    private static $redis = null;

    /**
     * @var string File cache directory
     */
    private static $cacheDir = null;

    /**
     * @var bool Is in dit proces al gekeken of de verlopen items weg moeten (dagelijksOpruimen)?
     */
    private static $opruimenBekeken = false;

    /**
     * @var bool Whether caching is enabled
     */
    private static $enabled = true;

    /**
     * @var int Cache hit counter
     */
    private static $hits = 0;

    /**
     * @var int Cache miss counter
     */
    private static $misses = 0;

    /**
     * @var int Treffers en missers van het geheugen (snel(), geheugenLees()) in dit request
     */
    private static $geheugenHits = 0;
    private static $geheugenMisses = 0;

    /** @var array<string, array{hits: int, misses: int}> Lezen uit APCu in dit request, per soort; naar APCu aan het eind (soortTellersBewaren()) */
    private static $apcuPerSoort = [];

    /** @var bool Is soortTellersBewaren() aangemeld voor het einde van dit request? */
    private static $soortTellersAangemeld = false;

    /** Voor het tellen per soort: het voorvoegsel van snelSleutel() eraf, en alle formulieren samen in plaats van elk formulier een eigen soort. */
    private const SOORT_VAN_SLEUTEL = [
        '/^snel:[0-9a-f]{8}:/' => '',
        '/^CMA_form_template_json_.+/' => 'CMA_form_template',
        '/^jfl_.+_(raw|legacy)$/' => 'jfl_$1',
    ];

    /** Het begin van de APCu-sleutels met de tellers per soort: <begin><site>:<hits|misses>:<soort> */
    private const SOORT_TELLER = 'cachetel:';

    /** @var bool|null Staat APCu aan in dit proces (apcuAan()); null = nog niet gekeken */
    private static $apcuAan = null;

    /** @var string|null De generatie van het geheugen in dit request (geheugenGeneratie()); null = nog niet gelezen */
    private static $geheugenGeneratie = null;

    /**
     * @var bool Whether to log cache hits/misses
     */
    private static $logEnabled = null;

    /**
     * @var string Path to invalidation signal file
     */
    private static $invalidationFile = null;

    /**
     * @var array In-memory cache of invalidation timestamps (per-request)
     */
    private static $invalidationCache = [];

    /**
     * @var int Last time we checked the invalidation file (unix timestamp)
     */
    private static $lastInvalidationCheck = 0;

    /**
     * @var int How often to check invalidation file (seconds)
     */
    private static $invalidationCheckInterval = 1;

    /**
     * @var int How long to keep invalidation signals (seconds, default 24 hours)
     */
    private static $invalidationTTL = 86400;

    /**
     * Initialize cache backend
     */
    private static function init(): void
    {
        if (self::$backend !== null) {
            return; // Already initialized
        }

        // Check if caching is enabled via Application config
        self::$enabled = (bool) Settings::get('cache_enabled');

        if (!self::$enabled) {
            self::$backend = 'none';
            return;
        }

        // Determine backend preference
        $preferredBackend = (string) Settings::get('cache_backend');

        if ($preferredBackend === 'auto') {
            // Auto-detect best available backend
            if (self::initRedis()) {
                self::$backend = 'redis';
            } elseif (self::apcuAan()) {
                self::$backend = 'apcu';
            } else {
                self::$backend = 'file';
            }
        } elseif ($preferredBackend === 'redis') {
            if (!self::initRedis()) {
                // Fallback to file if Redis fails
                self::$backend = 'file';
            } else {
                self::$backend = 'redis';
            }
        } elseif ($preferredBackend === 'apcu') {
            // Geladen maar uitgezet (apc.enabled=0, of apc.enable_cli=0 op de opdrachtregel): dan zou elke vraag missen.
            self::$backend = self::apcuAan() ? 'apcu' : 'file';
        } else {
            self::$backend = 'file';
        }

        // Initialize file cache directory if using file backend
        if (self::$backend === 'file') {
            self::initFileCache();
        }

        // Initialize cross-instance invalidation
        self::initInvalidation();
    }

    /**
     * Initialize cross-instance invalidation system
     */
    private static function initInvalidation(): void
    {
        // Use same directory as file cache for invalidation signal
        $cacheDir = ((string) Settings::get('cache_directory') ?: sys_get_temp_dir() . '/cma_cache');

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }

        self::$invalidationFile = $cacheDir . '/cache_invalidation.json';
        self::$invalidationCheckInterval = (int)Application::get('cache_invalidation_interval', 1);
        self::$invalidationTTL = (int)Application::get('cache_invalidation_ttl', 86400); // 24 hours default
    }

    /**
     * Initialize Redis connection
     *
     * @return bool True if successful
     */
    private static function initRedis(): bool
    {
        if (self::$redis !== null) {
            return true;
        }

        if (!class_exists('Redis')) {
            return false;
        }

        try {
            $redis = new Redis();
            $host = (string) Settings::get('redis_host');
            $port = (int) Settings::get('redis_port');
            $timeout = (float) Settings::get('redis_timeout');

            $connected = $redis->connect($host, $port, $timeout);

            if (!$connected) {
                return false;
            }

            // Optional authentication
            $password = (string) Settings::get('redis_password');
            if (!empty($password)) {
                $redis->auth($password);
            }

            // Optional database selection
            $database = (int) Settings::get('redis_database');
            if ($database > 0) {
                $redis->select($database);
            }

            // Set key prefix
            $prefix = (string) Settings::get('redis_prefix');
            $redis->setOption(Redis::OPT_PREFIX, $prefix);

            self::$redis = $redis;
            return true;
        } catch (RedisException $e) {
            error_log('Redis connection failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Initialize file-based cache directory
     */
    private static function initFileCache(): void
    {
        // Use system temp directory or custom cache directory
        $cacheDir = ((string) Settings::get('cache_directory') ?: sys_get_temp_dir() . '/cma_cache');

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }

        self::$cacheDir = $cacheDir;
    }

    /**
     * Get cached value
     *
     * @param string $key Cache key
     * @param mixed $default Default value if not found
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        self::init();

        if (!self::$enabled) {
            self::logAccess($key, false, 'disabled');
            return $default;
        }

        try {
            $result = null;
            switch (self::$backend) {
                case 'redis':
                    $result = self::getRedis($key, $default);
                    break;

                case 'apcu':
                    $result = self::getApcu($key, $default);
                    break;

                case 'file':
                    $result = self::getFile($key, $default);
                    break;

                default:
                    self::logAccess($key, false, 'no-backend');
                    return $default;
            }

            // Check if we got a hit or miss
            $isHit = ($result !== $default);
            if ($isHit) {
                self::$hits++;
            } else {
                self::$misses++;
            }
            self::logAccess($key, $isHit, self::$backend);

            return $result;
        } catch (\Exception $e) {
            self::$misses++;
            self::logAccess($key, false, 'error');
            error_log('Cache get error: ' . $e->getMessage());
            return $default;
        }
    }

    /**
     * Set cached value
     *
     * @param string $key Cache key
     * @param mixed $value Value to cache
     * @param int|null $ttl Time to live in seconds (null = default)
     * @return bool True on success
     */
    public static function set(string $key, $value, ?int $ttl = null): bool
    {
        self::init();

        if (!self::$enabled) {
            return false;
        }

        $ttl = $ttl ?? (int) Settings::get('cache_default_ttl');

        try {
            switch (self::$backend) {
                case 'redis':
                    return self::setRedis($key, $value, $ttl);

                case 'apcu':
                    return self::setApcu($key, $value, $ttl);

                case 'file':
                    return self::setFile($key, $value, $ttl);

                default:
                    return false;
            }
        } catch (\Exception $e) {
            error_log('Cache set error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Delete cached value
     *
     * @param string $key Cache key
     * @return bool True on success
     */
    public static function delete(string $key): bool
    {
        self::init();

        if (!self::$enabled) {
            return false;
        }

        try {
            switch (self::$backend) {
                case 'redis':
                    return (bool)self::$redis->del($key);

                case 'apcu':
                    return apcu_delete($key);

                case 'file':
                    $filepath = self::getCacheFilepath($key);
                    if (file_exists($filepath)) {
                        return @unlink($filepath);
                    }
                    return true;

                default:
                    return false;
            }
        } catch (\Exception $e) {
            error_log('Cache delete error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Clear every Cache::retrieve() result whose identifier starts with $prefix
     *
     * Maps VBScript Cache_Clear(): retrieve() stores under 'cache_' . $identifier, so
     * Cache::delete('PDO_pauze_12') never hits it, and a prefix such as 'PDO_deelname_'
     * clears all siblings ('PDO_deelname_details_12_ab12cd34', ...). The match is
     * case-insensitive, like the ASP original. An empty prefix clears the whole cache.
     * Ook de bestanden van retrieveFromFile() met dat voorvoegsel: anders leest het volgende verzoek na een geheugenmisser het oude
     * bestand weer in.
     *
     * @param string $prefix Identifier prefix as passed to retrieve()
     * @return bool True on success
     */
    public static function clearPrefix(string $prefix): bool
    {
        self::init();

        if (!self::$enabled) {
            return false;
        }
        if ($prefix === '') {
            return self::clear();
        }

        self::clearRetrieveFiles($prefix);

        $zoek = strtolower('cache_' . $prefix);
        $past = static function ($key) use ($zoek): bool {
            return is_string($key) && strncmp(strtolower($key), $zoek, strlen($zoek)) === 0;
        };

        try {
            switch (self::$backend) {
                case 'redis':
                    // SCAN-patronen zijn hoofdlettergevoelig; daarom alle cache_-sleutels langs.
                    $iterator = null;
                    do {
                        $keys = self::$redis->scan($iterator, 'cache_*', 500) ?: [];
                        $weg = array_values(array_filter($keys, $past));
                        if ($weg) {
                            self::$redis->del($weg);
                        }
                    } while ($iterator > 0);
                    return true;

                case 'apcu':
                    foreach (new \APCUIterator('/^' . preg_quote('cache_' . $prefix, '/') . '/i', APC_ITER_KEY) as $item) {
                        apcu_delete($item['key']);
                    }
                    return true;

                case 'file':
                    return self::clearFilePrefix($past);

                default:
                    return false;
            }
        } catch (\Exception $e) {
            error_log('Cache clearPrefix error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Clear all cached values
     *
     * @return bool True on success
     */
    public static function clear(): bool
    {
        self::init();

        if (!self::$enabled) {
            return false;
        }

        try {
            switch (self::$backend) {
                case 'redis':
                    return self::$redis->flushDB();

                case 'apcu':
                    return apcu_clear_cache();

                case 'file':
                    return self::clearFileCache();

                default:
                    return false;
            }
        } catch (\Exception $e) {
            error_log('Cache clear error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Clear all caches including OPcache and APCu
     *
     * This is a comprehensive cache clear that clears:
     * - Application cache (Redis/File/APCu)
     * - PHP OPcache: the scripts that changed on disk (Opcache::ververs(), no restart)
     * - the memory (APCu) of every php process (geheugenLegen())
     *
     * Use this when you need to ensure all caches are completely cleared,
     * such as after code deployment or configuration changes.
     *
     * @return array Status of each cache type cleared
     */
    public static function clearAll(): array
    {
        $status = [
            'application_cache' => false,
            'opcache' => false,
            'apcu' => false
        ];

        // Clear application cache
        $status['application_cache'] = self::clear();

        // OPcache: the scripts that changed on disk, without a restart (Opcache::ververs())
        $status['opcache'] = Opcache::ververs()['aan'];

        // The memory of every php process (APCu), via a new generation
        $status['apcu'] = self::geheugenLegen();

        return $status;
    }

    /**
     * Get detailed cache status information
     *
     * @return array Cache status details
     */
    public static function getStatus(): array
    {
        self::init();

        $status = [
            'enabled' => self::$enabled,
            'backend' => self::$backend,
            'opcache_enabled' => function_exists('opcache_get_status'),
            'apcu_enabled' => self::apcuAan(),
        ];

        // Add OPcache statistics if available
        if ($status['opcache_enabled']) {
            $opcache_status = opcache_get_status(false);
            $status['opcache'] = [
                'enabled' => $opcache_status['opcache_enabled'] ?? false,
                'cache_full' => $opcache_status['cache_full'] ?? false,
                'memory_usage' => $opcache_status['memory_usage'] ?? null,
            ];
        }

        // Add APCu statistics if available
        if ($status['apcu_enabled']) {
            try {
                $apcu_info = apcu_cache_info(true);
                $status['apcu'] = [
                    'num_entries' => $apcu_info['num_entries'] ?? 0,
                    'memory_usage' => $apcu_info['mem_size'] ?? 0,
                    // De tellers van APCu zelf: van dit php-proces, sinds de start ervan of de laatste keer legen (sinds: unix-tijd).
                    'hits' => (int) ($apcu_info['num_hits'] ?? 0),
                    'misses' => (int) ($apcu_info['num_misses'] ?? 0),
                    'sinds' => (int) ($apcu_info['start_time'] ?? 0),
                ];
            } catch (\Exception $e) {
                $status['apcu'] = ['error' => $e->getMessage()];
            }
        }

        return $status;
    }

    /**
     * De mappen in de cachemap die van de cache zelf zijn (het platform maakt ze en bouwt ze weer op): die mag het Cache-scherm
     * legen. De andere submappen zijn van de site (sync-hashes, slotbestanden, metingen, pdf's) en staan er alleen ter informatie.
     */
    private const EIGEN_CACHEMAPPEN = ['cma', 'twig', 'htmlpurifier'];

    /**
     * Het begin van een sleutel of bestandsnaam, om cache-items per soort te tellen: de delen tot het eerste deel met een cijfer
     * (een id, datum of hash) of een leeg deel. login_context_49 → login_context; opl_menu__49_7873__0_07cd → opl_menu.
     */
    public static function sleutelVoorvoegsel(string $sleutel): string
    {
        $uit = [];
        foreach (preg_split('/[_:\-.\/\s]/', $sleutel) ?: [] as $deel) {
            if ($deel === '' || preg_match('/\d/', $deel) === 1) {
                break;
            }
            $uit[] = $deel;
        }
        return $uit === [] ? '(zonder naam)' : implode('_', $uit);
    }

    /**
     * Wat er in de cache staat, per soort (het Cache-scherm, cma/tools/tools_cache.php). Alleen lezen.
     *
     * Soorten (id):
     * - item:<voorvoegsel>  Cache::set()/retrieve(): in de bestandsachterkant <map>/<2 hex>/<md5>.cache, anders uit APCu of Redis;
     * - bestand:<voorvoegsel>  Cache::saveFile(): <map>/<naam>.cache (het menu, meldingen …);
     * - map:<naam>  een submap van de cachemap, als geheel; legen alleen bij de eigen mappen van de cache (EIGEN_CACHEMAPPEN);
     * - los:<naam>  een ander bestand in de cachemap (cache_invalidation.json …); alleen ter informatie.
     *
     * @param int $maxLezen zoveel cache-items worden hooguit geopend (sleutel en verloopmoment); de rest telt mee als "niet gelezen"
     * @return array{map: string, backend: string, soorten: list<array{id: string, naam: string, aantal: int, bytes: int, verlopen: int, oudste: ?int, nieuwste: ?int, legen: bool}>, afgekapt: bool}
     */
    public static function inventaris(int $maxLezen = 20000): array
    {
        self::init();
        $map = self::cacheMap();
        $soorten = [];
        $tel = static function (string $id, int $bytes, ?int $tijd, bool $verlopen = false) use (&$soorten): void {
            $s = $soorten[$id] ?? ['id' => $id, 'naam' => substr($id, (int) strpos($id, ':') + 1), 'aantal' => 0, 'bytes' => 0, 'verlopen' => 0, 'oudste' => null, 'nieuwste' => null, 'legen' => true];
            $s['aantal']++;
            $s['bytes'] += $bytes;
            $s['verlopen'] += $verlopen ? 1 : 0;
            if ($tijd !== null) {
                $s['oudste'] = $s['oudste'] === null ? $tijd : min($s['oudste'], $tijd);
                $s['nieuwste'] = $s['nieuwste'] === null ? $tijd : max($s['nieuwste'], $tijd);
            }
            $soorten[$id] = $s;
        };
        $gelezen = 0;
        $afgekapt = false;
        $nu = time();

        if (is_dir($map)) {
            foreach (scandir($map) ?: [] as $naam) {
                if ($naam === '.' || $naam === '..') {
                    continue;
                }
                $pad = $map . '/' . $naam;
                if (is_dir($pad)) {
                    $hex = preg_match('/^[0-9a-f]{2}$/', $naam) === 1;
                    foreach (self::bestandenIn($pad) as $f) {
                        if ($hex && dirname($f) === $pad && preg_match('/^[0-9a-f]{32}\.cache$/', basename($f)) === 1) {
                            if ($gelezen >= $maxLezen) {
                                $afgekapt = true;
                                $tel('item:(niet gelezen)', (int) @filesize($f), (int) @filemtime($f) ?: null);
                                continue;
                            }
                            $gelezen++;
                            $data = @unserialize((string) GedeeldBestand::lees($f), ['allowed_classes' => false]);
                            $sleutel = is_array($data) && is_string($data['key'] ?? null) ? $data['key'] : '(onleesbaar)';
                            $tel('item:' . self::sleutelVoorvoegsel($sleutel), (int) @filesize($f), is_array($data) && isset($data['created']) ? (int) $data['created'] : ((int) @filemtime($f) ?: null),
                                is_array($data) && isset($data['expires']) && (int) $data['expires'] < $nu);
                        } else {
                            $tel('map:' . $naam, (int) @filesize($f), (int) @filemtime($f) ?: null);
                        }
                    }
                    if (!$hex && !isset($soorten['map:' . $naam])) {
                        $soorten['map:' . $naam] = ['id' => 'map:' . $naam, 'naam' => $naam, 'aantal' => 0, 'bytes' => 0, 'verlopen' => 0, 'oudste' => null, 'nieuwste' => null, 'legen' => true];
                    }
                } elseif (str_ends_with($naam, '.cache') && preg_match('/^[0-9a-f]{32}\.cache$/', $naam) !== 1) {
                    $tel('bestand:' . self::sleutelVoorvoegsel(substr($naam, 0, -6)), (int) @filesize($pad), (int) @filemtime($pad) ?: null);
                } elseif ($naam !== '.verlopen_opgeruimd') {   // het merkteken van dagelijksOpruimen()
                    $tel('los:' . $naam, (int) @filesize($pad), (int) @filemtime($pad) ?: null);
                }
            }
        }

        if (self::$enabled && self::$backend === 'apcu') {
            foreach (self::apcuSoorten() as $s) {
                $soorten['item:' . $s['naam']] = ['id' => 'item:' . $s['naam']] + $s;
            }
        } elseif (self::$enabled && self::$backend === 'redis') {
            $iterator = null;
            do {
                foreach (self::$redis->scan($iterator, '*', 500) ?: [] as $sleutel) {
                    if (count($soorten) < 2000) {
                        $tel('item:' . self::sleutelVoorvoegsel((string) $sleutel), 0, null);
                    }
                }
            } while ($iterator > 0);
        }

        foreach ($soorten as $id => $s) {
            $soorten[$id]['legen'] = !str_starts_with($id, 'los:') && $id !== 'item:(niet gelezen)'
                && (!str_starts_with($id, 'map:') || in_array($s['naam'], self::EIGEN_CACHEMAPPEN, true));
        }
        $lijst = array_values($soorten);
        usort($lijst, static fn(array $a, array $b): int => [$a['id'][0], -$a['bytes']] <=> [$b['id'][0], -$b['bytes']]);
        return ['map' => $map, 'backend' => (string) self::$backend, 'soorten' => $lijst, 'afgekapt' => $afgekapt];
    }

    /**
     * Wat er in APCu staat, per voorvoegsel van de sleutel (de geheugensteuntjes van dit php-proces, of de cache als die op APCu
     * staat). Leeg als APCu niet geladen is.
     *
     * @return list<array{naam: string, aantal: int, bytes: int, verlopen: int, oudste: ?int, nieuwste: ?int, legen: bool}>
     */
    public static function apcuSoorten(): array
    {
        if (!function_exists('apcu_cache_info') || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return [];
        }
        $info = @apcu_cache_info(false);
        $soorten = [];
        $nu = time();
        foreach (is_array($info) ? ($info['cache_list'] ?? []) : [] as $e) {
            $naam = self::sleutelVoorvoegsel((string) ($e['info'] ?? $e['key'] ?? ''));
            $s = $soorten[$naam] ?? ['naam' => $naam, 'aantal' => 0, 'bytes' => 0, 'verlopen' => 0, 'oudste' => null, 'nieuwste' => null, 'legen' => true];
            $tijd = isset($e['creation_time']) ? (int) $e['creation_time'] : null;
            $s['aantal']++;
            $s['bytes'] += (int) ($e['mem_size'] ?? 0);
            $s['verlopen'] += (!empty($e['ttl']) && $tijd !== null && $tijd + (int) $e['ttl'] < $nu) ? 1 : 0;
            if ($tijd !== null) {
                $s['oudste'] = $s['oudste'] === null ? $tijd : min($s['oudste'], $tijd);
                $s['nieuwste'] = $s['nieuwste'] === null ? $tijd : max($s['nieuwste'], $tijd);
            }
            $soorten[$naam] = $s;
        }
        $lijst = array_values($soorten);
        usort($lijst, static fn(array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
        return $lijst;
    }

    /**
     * Leegt één soort uit inventaris() (item:, bestand:, map: van de cache zelf) of uit apcuSoorten() (apcu:<voorvoegsel>).
     *
     * @return int het aantal verwijderde items of bestanden
     * @throws \InvalidArgumentException bij een soort die niet geleegd mag worden
     */
    public static function legenSoort(string $id): int
    {
        self::init();
        [$soort, $naam] = array_pad(explode(':', $id, 2), 2, '');
        $map = self::cacheMap();
        $weg = 0;
        if ($naam === '' || $naam === '(niet gelezen)') {
            throw new \InvalidArgumentException('Deze soort kan niet apart geleegd worden: ' . $id);
        }
        switch ($soort) {
            case 'item':
                if (self::$backend === 'apcu') {
                    return self::legenApcu($naam);
                }
                if (self::$backend === 'redis') {
                    $iterator = null;
                    do {
                        $sleutels = array_values(array_filter(self::$redis->scan($iterator, '*', 500) ?: [], static fn($k): bool => self::sleutelVoorvoegsel((string) $k) === $naam));
                        if ($sleutels) {
                            $weg += (int) self::$redis->del($sleutels);
                        }
                    } while ($iterator > 0);
                    return $weg;
                }
                foreach (glob($map . '/[0-9a-f][0-9a-f]/*.cache') ?: [] as $f) {
                    if (preg_match('/^[0-9a-f]{32}\.cache$/', basename($f)) !== 1) {
                        continue;
                    }
                    $data = @unserialize((string) GedeeldBestand::lees($f), ['allowed_classes' => false]);
                    $sleutel = is_array($data) && is_string($data['key'] ?? null) ? $data['key'] : '(onleesbaar)';
                    if (self::sleutelVoorvoegsel($sleutel) === $naam && @unlink($f)) {
                        $weg++;
                    }
                }
                return $weg;
            case 'bestand':
                foreach (glob($map . '/*.cache') ?: [] as $f) {
                    if (preg_match('/^[0-9a-f]{32}\.cache$/', basename($f)) !== 1 && self::sleutelVoorvoegsel(substr(basename($f), 0, -6)) === $naam && @unlink($f)) {
                        $weg++;
                    }
                }
                return $weg;
            case 'map':
                if (!in_array($naam, self::EIGEN_CACHEMAPPEN, true) || !is_dir($map . '/' . $naam)) {
                    throw new \InvalidArgumentException('Deze map is van de site, niet van de cache: ' . $naam);
                }
                foreach (self::bestandenIn($map . '/' . $naam) as $f) {
                    if (@unlink($f)) {
                        $weg++;
                    }
                }
                return $weg;
            case 'apcu':
                return self::legenApcu($naam);
        }
        throw new \InvalidArgumentException('Onbekende soort: ' . $id);
    }

    /** De cache-items in de bestandsachterkant die verlopen zijn (APCu en Redis ruimen die zelf op). @return int het aantal */
    public static function verlopenOpruimen(): int
    {
        $map = self::cacheMap();
        $weg = 0;
        $nu = time();
        foreach (glob($map . '/[0-9a-f][0-9a-f]/*.cache') ?: [] as $f) {
            if (preg_match('/^[0-9a-f]{32}\.cache$/', basename($f)) !== 1) {
                continue;
            }
            $verloopt = self::fileVerloopt($f);
            if ($verloopt !== null && $verloopt < $nu && @unlink($f)) {
                $weg++;
            }
        }
        return $weg;
    }

    /**
     * Wanneer een cachebestand verloopt. setFile() zet expires en created achteraan, dus volstaat het eind van het bestand; een ander
     * eind (een ouder bestand): het hele bestand. null als het niet te lezen is.
     */
    private static function fileVerloopt(string $pad): ?int
    {
        $eind = (string) @file_get_contents($pad, false, null, max(0, (int) @filesize($pad) - 80));
        if (preg_match('/s:7:"expires";i:(-?\d+);s:7:"created";i:-?\d+;\}$/', $eind, $m) === 1) {
            return (int) $m[1];
        }
        $data = @unserialize((string) GedeeldBestand::lees($pad), ['allowed_classes' => false]);
        return is_array($data) && isset($data['expires']) ? (int) $data['expires'] : null;
    }

    /**
     * Eens per etmaal de verlopen items van de bestandsachterkant opruimen, na afloop van het verzoek dat toevallig iets bewaart: een
     * verlopen item verdwijnt anders pas als iemand precies die sleutel weer leest. Het moment staat als tijdstempel van
     * <cachemap>/.verlopen_opgeruimd, vooraf gezet, zodat één proces het doet.
     */
    private static function dagelijksOpruimen(): void
    {
        if (self::$opruimenBekeken) {
            return;
        }
        self::$opruimenBekeken = true;
        $merk = self::$cacheDir . '/.verlopen_opgeruimd';
        clearstatcache(true, $merk);
        $laatst = @filemtime($merk);
        if (($laatst !== false && $laatst > time() - 86400) || !@touch($merk)) {
            return;
        }
        register_shutdown_function([self::class, 'verlopenOpruimen']);
    }

    /** De cachemap (Settings cache_directory), met / als scheidingsteken en zonder / aan het eind. */
    private static function cacheMap(): string
    {
        return rtrim(str_replace('\\', '/', (string) Settings::get('cache_directory') ?: sys_get_temp_dir() . '/cma_cache'), '/');
    }

    /**
     * Eén keer lezen uit APCu tellen bij de soort van de sleutel (SOORT_VAN_SLEUTEL, sleutelVoorvoegsel()).
     * In het request zelf alleen optellen in een array; APCu wordt pas aan het eind bijgewerkt.
     */
    private static function telSoort(string $sleutel, bool $gevonden): void
    {
        $soort = self::sleutelVoorvoegsel((string) preg_replace(array_keys(self::SOORT_VAN_SLEUTEL), array_values(self::SOORT_VAN_SLEUTEL), $sleutel));
        self::$apcuPerSoort[$soort] ??= ['hits' => 0, 'misses' => 0];
        self::$apcuPerSoort[$soort][$gevonden ? 'hits' : 'misses']++;
        if (!self::$soortTellersAangemeld) {
            self::$soortTellersAangemeld = true;
            register_shutdown_function([self::class, 'soortTellersBewaren']);
        }
    }

    /** De tellers per soort van dit request optellen bij de doorlopende tellers in APCu. apcu_inc() telt zelf niet als treffer of misser. */
    public static function soortTellersBewaren(): void
    {
        if (self::apcuAan()) {
            foreach (self::$apcuPerSoort as $soort => $aantallen) {
                foreach (array_filter($aantallen) as $wat => $aantal) {
                    apcu_inc(self::soortTellerBegin() . $wat . ':' . $soort, $aantal);
                }
            }
        }
        self::$apcuPerSoort = [];
    }

    /** Met de map van deze installatie erin, zoals snelSleutel(): sites kunnen een APCu delen. */
    private static function soortTellerBegin(): string
    {
        return self::SOORT_TELLER . substr(md5(__DIR__), 0, 8) . ':';
    }

    /**
     * De soorten die het vaakst niet in APCu stonden, de meeste missers eerst: van dit php-proces, over dezelfde tijd als
     * getStatus()['apcu'] (wie APCu leegt, zet ook deze tellers op nul). Leeg zonder APCu.
     *
     * @return list<array{naam: string, hits: int, misses: int}>
     */
    public static function apcuMissers(int $max = 5): array
    {
        if (!self::apcuAan()) {
            return [];
        }
        self::soortTellersBewaren();   // dit request telt mee
        $begin = self::soortTellerBegin();
        $soorten = [];
        foreach (new \APCUIterator('/^' . preg_quote($begin, '/') . '/', APC_ITER_KEY | APC_ITER_VALUE) as $teller) {
            [$wat, $naam] = explode(':', substr((string) $teller['key'], strlen($begin)), 2);
            $soorten[$naam] ??= ['naam' => $naam, 'hits' => 0, 'misses' => 0];
            $soorten[$naam][$wat] = (int) $teller['value'];
        }
        $lijst = array_values(array_filter($soorten, static fn(array $s): bool => $s['misses'] > 0));
        usort($lijst, static fn(array $a, array $b): int => [$b['misses'], $a['naam']] <=> [$a['misses'], $b['naam']]);
        return array_slice($lijst, 0, $max);
    }

    private static function legenApcu(string $naam): int
    {
        $weg = 0;
        $info = function_exists('apcu_cache_info') ? @apcu_cache_info(false) : false;
        foreach (is_array($info) ? ($info['cache_list'] ?? []) : [] as $e) {
            $sleutel = (string) ($e['info'] ?? $e['key'] ?? '');
            if (self::sleutelVoorvoegsel($sleutel) === $naam && apcu_delete($sleutel)) {
                $weg++;
            }
        }
        return $weg;
    }

    /** @return \Generator<string> alle bestanden onder een map, ook in submappen */
    private static function bestandenIn(string $map): \Generator
    {
        try {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($map, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    yield str_replace('\\', '/', $f->getPathname());
                }
            }
        } catch (\UnexpectedValueException $e) {
            return;
        }
    }

    /**
     * Cache hits and misses of the current request only; for the running totals see getStatus()['apcu'].
     *
     * @return array Cache statistics with hits, misses, and hit ratio
     */
    public static function getStats(): array
    {
        $total = self::$hits + self::$misses;
        return [
            'hits' => self::$hits,
            'misses' => self::$misses,
            'total' => $total,
            'hit_ratio' => $total > 0 ? round(self::$hits / $total * 100, 2) : 0,
        ];
    }

    /**
     * Log cache access (hit or miss)
     *
     * @param string $key The cache key accessed
     * @param bool $isHit True if cache hit, false if miss
     * @param string $backend The backend used (redis, file, apcu, disabled, error)
     */
    /**
     * Het cache-logbestand: standaard <site>/.logs/cache/cache.log, waar de CMA (dashboard, logreader) het ook zoekt;
     * een site kan het met Application 'cache_log_file' verleggen.
     */
    public static function logFile(): string
    {
        $eigen = Application::get('cache_log_file', '');
        if (is_string($eigen) && $eigen !== '') {
            return $eigen;
        }
        // De site-root: de Cache staat in vendor/, dus niet relatief aan dit bestand.
        $root = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        if ($root === '' || !is_dir($root . '/cma')) {
            $root = dirname(__DIR__, 2);
        }
        return $root . '/.logs/cache/cache.log';
    }

    private static function logAccess(string $key, bool $isHit, string $backend): void
    {
        // Initialize log setting from config if not set
        if (self::$logEnabled === null) {
            // De schakelaar uit de CMA (Systeeminstellingen > Logging) geldt; zonder CMA de Application-instelling.
            self::$logEnabled = class_exists('\\Cma\\Services\\SystemSettings')
                ? \Cma\Services\SystemSettings::isCacheLogEnabled()
                : (bool) Application::get('cache_log_enabled', false);
        }

        if (!self::$logEnabled) {
            return;
        }

        $logFile = self::logFile();
        if (!is_dir(dirname($logFile))) {
            @mkdir(dirname($logFile), 0755, true);
        }
        $timestamp = date('Y-m-d H:i:s');
        $hitMiss = $isHit ? 'HIT' : 'MISS';

        $logLine = sprintf(
            "[%s] CACHE %s [%s] key=%s (hits=%d, misses=%d)\n",
            $timestamp,
            $hitMiss,
            $backend,
            substr($key, 0, 100),
            self::$hits,
            self::$misses
        );

        @file_put_contents($logFile, $logLine, FILE_APPEND | LOCK_EX);
    }

    /**
     * De cache in dit request, voor de fase-timing (PerformanceLogger): de opslag ('uit' als de cache uitstaat) en de treffers en missers.
     * null als de cache in dit request niet gebruikt is: dan wordt er ook niets opgestart.
     *
     * @return array{backend:string,hits:int,misses:int}|null
     */
    public static function requestStats(): ?array
    {
        if (self::$backend === null) {
            return self::$geheugenHits + self::$geheugenMisses > 0
                ? ['backend' => 'geheugen', 'hits' => 0, 'misses' => 0, 'geheugen' => ['hits' => self::$geheugenHits, 'misses' => self::$geheugenMisses]]
                : null;
        }
        $uit = ['backend' => self::$enabled ? (string) self::$backend : 'uit', 'hits' => self::$hits, 'misses' => self::$misses];
        if (self::$geheugenHits + self::$geheugenMisses > 0) {
            $uit['geheugen'] = ['hits' => self::$geheugenHits, 'misses' => self::$geheugenMisses];
        }
        return $uit;
    }

    /**
     * Reset cache statistics
     */
    public static function resetStats(): void
    {
        self::$hits = 0;
        self::$misses = 0;
        self::$geheugenHits = 0;
        self::$geheugenMisses = 0;
        self::$geheugenGeneratie = null;
    }

    /**
     * Check if key exists in cache
     *
     * @param string $key
     * @return bool
     */
    public static function has(string $key): bool
    {
        self::init();

        if (!self::$enabled) {
            return false;
        }

        try {
            switch (self::$backend) {
                case 'redis':
                    return (bool)self::$redis->exists($key);

                case 'apcu':
                    return apcu_exists($key);

                case 'file':
                    $filepath = self::getCacheFilepath($key);
                    if (!file_exists($filepath)) {
                        return false;
                    }
                    // Check if expired
                    $data = @unserialize((string) file_get_contents($filepath), ['allowed_classes' => false]);
                    if ($data === false) {
                        return false;
                    }
                    if (isset($data['expires']) && $data['expires'] < time()) {
                        @unlink($filepath);
                        return false;
                    }
                    return true;

                default:
                    return false;
            }
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get from Redis
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    private static function getRedis(string $key, $default)
    {
        $value = self::$redis->get($key);

        if ($value === false) {
            return $default;
        }

        return unserialize((string) $value, ['allowed_classes' => false]);
    }

    /**
     * Set in Redis
     *
     * @param string $key
     * @param mixed $value
     * @param int $ttl
     * @return bool
     */
    private static function setRedis(string $key, $value, int $ttl): bool
    {
        $serialized = serialize($value);
        return self::$redis->setex($key, $ttl, $serialized);
    }

    /**
     * Get from APCu
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    private static function getApcu(string $key, $default)
    {
        $value = apcu_fetch($key, $success);
        self::telSoort($key, (bool) $success);

        return $success ? $value : $default;
    }

    /**
     * Set in APCu
     *
     * @param string $key
     * @param mixed $value
     * @param int $ttl
     * @return bool
     */
    private static function setApcu(string $key, $value, int $ttl): bool
    {
        return apcu_store($key, $value, $ttl);
    }

    /**
     * Get from file cache
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    private static function getFile(string $key, $default)
    {
        $filepath = self::getCacheFilepath($key);

        if (!file_exists($filepath)) {
            return $default;
        }

        $data = @unserialize((string) file_get_contents($filepath), ['allowed_classes' => false]);

        if ($data === false) {
            return $default;
        }

        // Check expiration
        if (isset($data['expires']) && $data['expires'] < time()) {
            @unlink($filepath);
            return $default;
        }

        return $data['value'] ?? $default;
    }

    /**
     * Set in file cache
     *
     * @param string $key
     * @param mixed $value
     * @param int $ttl
     * @return bool
     */
    private static function setFile(string $key, $value, int $ttl): bool
    {
        $filepath = self::getCacheFilepath($key);

        // 'key' staat erbij omdat de bestandsnaam een hash is: clearPrefix() leest hem terug.
        $data = [
            'key' => $key,
            'value' => $value,
            'expires' => time() + $ttl,
            'created' => time()
        ];

        $serialized = serialize($data);

        // Write with exclusive lock
        $fp = @fopen($filepath, 'w');
        if (!$fp) {
            return false;
        }

        if (flock($fp, LOCK_EX)) {
            fwrite($fp, $serialized);
            flock($fp, LOCK_UN);
            fclose($fp);
            self::dagelijksOpruimen();
            return true;
        }

        fclose($fp);
        return false;
    }

    /**
     * Get file cache filepath for key
     *
     * @param string $key
     * @return string
     */
    private static function getCacheFilepath(string $key): string
    {
        $hash = md5($key);
        // Create subdirectory structure to avoid too many files in one dir
        $subdir = substr($hash, 0, 2);
        $dir = self::$cacheDir . '/' . $subdir;

        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        return $dir . '/' . $hash . '.cache';
    }

    /**
     * Clear file cache directory
     *
     * @return bool
     */
    private static function clearFileCache(): bool
    {
        self::itemBestandenLegen();
        return true;
    }

    /**
     * Haalt de cache-items van de bestandsachterkant weg (<cachemap>/<2 hex>/<md5>.cache), ongeacht de gekozen achterkant: ook wat er
     * nog staat van vóór een overstap naar APCu of Redis. Alleen die bestanden: de rest van de cachemap is van de site. Cache leegmaken
     * (tools_clearcache.php) gebruikt dit.
     *
     * @return array{aantal: int, bytes: int, bestanden: list<array{naam: string, bytes: int}>}
     */
    public static function itemBestandenLegen(): array
    {
        $uit = ['aantal' => 0, 'bytes' => 0, 'bestanden' => []];
        $dirs = [];
        foreach (self::fileEntries() as $pad) {
            $bytes = (int) @filesize($pad);
            if (@unlink($pad)) {
                $uit['aantal']++;
                $uit['bytes'] += $bytes;
                $uit['bestanden'][] = ['naam' => basename(dirname($pad)) . '/' . basename($pad), 'bytes' => $bytes];
            }
            $dirs[dirname($pad)] = true;
        }
        // Een submap waar cachebestanden uit weg zijn, mag weg als hij nu leeg is (een eigen map met dezelfde vorm, zoals db, blijft)
        foreach (array_keys($dirs) as $dir) {
            @rmdir($dir);
        }
        return $uit;
    }

    /**
     * Remove file-cache entries whose stored key matches
     *
     * @param callable $past Receives the stored key, returns true to remove the file
     * @return bool
     */
    /** De bestanden van retrieveFromFile() (getCacheFilename()) waarvan de identifier met $prefix begint, ongeacht hoofdletters. */
    private static function clearRetrieveFiles(string $prefix): void
    {
        $pad = self::getCacheFilename($prefix);
        $map = dirname($pad);
        $zoek = strtolower(basename($pad, '.cache'));
        foreach (glob($map . '/*.cache') ?: [] as $bestand) {
            if (strncmp(strtolower(basename($bestand)), $zoek, strlen($zoek)) === 0) {
                @unlink($bestand);
            }
        }
    }

    private static function clearFilePrefix(callable $past): bool
    {
        foreach (self::fileEntries() as $pad) {
            if ($past(self::fileKey($pad))) {
                @unlink($pad);
            }
        }
        return true;
    }

    /**
     * De submappen van de bestandscache: <cachemap>/<2 hextekens> (getCacheFilepath()). De cachemap is meestal een gedeelde map van de
     * site (.cache, met ook gegenereerde pdf's, sync-hashes, slotbestanden en eigen submappen); clear() en clearPrefix() komen daarom
     * alleen aan hun eigen bestanden, net als bij Redis en APCu. Een submap van de site met dezelfde vorm (db) bevat geen bestanden met een
     * md5-naam en blijft dus heel.
     *
     * @return list<string>
     */
    private static function fileEntryDirs(): array
    {
        $map = self::$cacheDir ?? self::cacheMap();
        if (!is_dir($map)) {
            return [];
        }
        $dirs = glob(rtrim($map, '/\\') . '/[0-9a-f][0-9a-f]', GLOB_ONLYDIR);
        return $dirs === false ? [] : $dirs;
    }

    /**
     * De cachebestanden zelf: <submap>/<md5 van de sleutel>.cache.
     *
     * @return \Generator<string>
     */
    private static function fileEntries(): \Generator
    {
        foreach (self::fileEntryDirs() as $dir) {
            foreach (glob($dir . '/*.cache') ?: [] as $pad) {
                if (preg_match('/^[0-9a-f]{32}\.cache$/', basename($pad)) === 1 && is_file($pad)) {
                    yield $pad;
                }
            }
        }
    }

    /**
     * De sleutel van een cachebestand. setFile() zet hem vooraan ('key' eerst in de array), dus volstaat het begin van het bestand: zo
     * pakt clearPrefix() niet elk bestand helemaal uit. Een ander begin (een ouder bestand): het hele bestand.
     */
    private static function fileKey(string $pad): ?string
    {
        $fp = @fopen($pad, 'rb');
        if ($fp === false) {
            return null;
        }
        $begin = (string) fread($fp, 1024);
        fclose($fp);
        if (preg_match('/^a:\d+:\{s:3:"key";s:(\d+):"/', $begin, $m) === 1 && strlen($begin) >= strlen($m[0]) + (int) $m[1] + 2) {
            return substr($begin, strlen($m[0]), (int) $m[1]);
        }
        $data = @unserialize((string) GedeeldBestand::lees($pad), ['allowed_classes' => false]);
        return is_array($data) && is_string($data['key'] ?? null) ? $data['key'] : null;
    }

    /**
     * Staat APCu aan in dit proces? Geladen is niet genoeg: met apc.enabled=0 (of apc.enable_cli=0 op de opdrachtregel) bestaan de
     * functies wel, maar bewaren ze niets.
     */
    public static function apcuAan(): bool
    {
        return self::$apcuAan ??= function_exists('apcu_fetch') && function_exists('apcu_enabled') && apcu_enabled();
    }

    /**
     * De sleutel van snel() en de geheugenfuncties: met de map van deze installatie erin, want APCu (één FastCGI-pool) en de standaard
     * cachemap (de tijdelijke map van de server) kunnen door meer sites gedeeld worden.
     */
    private static function snelSleutel(string $key): string
    {
        static $site = null;
        $site ??= substr(md5(__DIR__), 0, 8);
        return 'snel:' . $site . ':' . $key;
    }

    /**
     * Een uitkomst bewaren in de snelste opslag die er is, en $maak() alleen aanroepen als hij nergens staat. Lezen gaat van snel naar
     * langzaam: APCu (het geheugen van dit php-proces), dan de gedeelde opslag van de cache (Redis of bestanden), dan pas rekenen. Wat
     * uit de gedeelde opslag komt, gaat ook in het geheugen, voor de tijd die het daar nog geldt; een nieuwe uitkomst komt in allebei.
     * Zo hoeft een proces waarvan het geheugen nog leeg is (onder IIS FastCGI zijn het er meer, elk met een eigen APCu) niet opnieuw te
     * rekenen. Het geheugen geldt ook als de site voor bestanden koos (cache_backend): die keuze gaat over items die een ander proces
     * moet kunnen weghalen.
     *
     * Alleen voor een sleutel die zelf verandert als de bron verandert (wijzigingstijd, generatie, de query zelf) of die na $ttl
     * seconden mag verlopen: APCu is per proces, dus delete() vanuit een ander proces haalt hem daar niet weg.
     *
     * $bestand = false: alleen het geheugen. Voor iets dat goedkoper is dan een cachebestand lezen (één is_dir(), een
     * klein JSON-bestand): zonder geheugen wordt er dan gewoon gerekend.
     *
     * Een opgeslagen null, false of [] is ook een treffer. Staat de cache uit (cache_enabled), dan rekent dit altijd.
     *
     * @template T
     * @param callable():T $maak
     * @return T
     */
    public static function snel(string $key, callable $maak, int $ttl = 3600, bool $bestand = true)
    {
        self::init();
        if (!self::$enabled) {
            return $maak();
        }
        $geheugen = self::apcuAan();
        if ($geheugen) {
            $gevonden = false;
            $waarde = self::geheugenLees($key, $gevonden);
            if ($gevonden) {
                return $waarde;
            }
        }
        $gedeeld = $bestand && (self::$backend === 'redis' || self::$backend === 'file');
        if ($gedeeld) {
            $item = self::get(self::snelSleutel($key));
            if (is_array($item) && array_key_exists('v', $item)) {
                if ($geheugen) {
                    self::geheugenBewaar($key, $item['v'], max(1, (int) ($item['tot'] ?? 0) - time()));
                }
                return $item['v'];
            }
        }
        $waarde = $maak();
        if ($geheugen) {
            self::geheugenBewaar($key, $waarde, $ttl);
        }
        if ($gedeeld) {
            self::set(self::snelSleutel($key), ['v' => $waarde, 'tot' => time() + $ttl], $ttl);
        }
        return $waarde;
    }

    /**
     * Uit het geheugen (APCu) lezen, los van de gekozen opslag: voor code die zelf een terugval heeft (een eigen cachebestand) of
     * de uitkomst zelf nog controleert. Zonder APCu altijd mis; $gevonden zegt of er iets stond. Kijkt niet naar cache_enabled en start
     * de cache niet op: de opstart (de sessiemap) gebruikt dit al vóór Application er is, en de instellingen zouden dan te vroeg vastliggen.
     */
    public static function geheugenLees(string $key, ?bool &$gevonden = null)
    {
        $gevonden = false;
        if (!self::apcuAan()) {
            return null;
        }
        $item = apcu_fetch(self::geheugenSleutel($key), $ok);
        $gevonden = $ok && is_array($item) && array_key_exists('v', $item);
        $gevonden ? self::$geheugenHits++ : self::$geheugenMisses++;
        self::telSoort($key, $gevonden);
        return $gevonden ? $item['v'] : null;
    }

    /** In het geheugen (APCu) bewaren; false zonder APCu. $ttl 0: tot het proces stopt of het geheugen vol is. */
    public static function geheugenBewaar(string $key, $waarde, int $ttl = 3600): bool
    {
        if (!self::apcuAan()) {
            return false;
        }
        return (bool) apcu_store(self::geheugenSleutel($key), ['v' => $waarde], $ttl);
    }

    /**
     * Een uitkomst van snel() weghalen: uit het geheugen van dit proces en uit de gedeelde cache. Andere processen houden hun geheugen
     * tot de bewaartijd om is (zie snel()).
     */
    public static function snelWeg(string $key): void
    {
        self::geheugenWeg($key);
        self::init();
        if (self::$enabled && (self::$backend === 'redis' || self::$backend === 'file')) {
            self::delete(self::snelSleutel($key));
        }
    }

    /** Uit het geheugen (APCu) van dit proces weghalen. */
    public static function geheugenWeg(string $key): void
    {
        if (self::apcuAan()) {
            apcu_delete(self::geheugenSleutel($key));
        }
    }

    /**
     * Het geheugen van alle php-processen van de site leeg. APCu is per proces: apcu_clear_cache() raakt alleen het proces dat deze
     * aanroep afhandelt. Daarom staat er een generatie in elke sleutel van het geheugen, en zet dit een nieuwe generatie in een
     * bestand dat alle processen delen (geheugenGeneratieBestand()): een ander proces vindt zijn oude kopie dan niet meer en leest
     * opnieuw. False als dat bestand niet te schrijven is; dan houden andere processen hun kopie tot de bewaartijd om is.
     */
    public static function geheugenLegen(): bool
    {
        $geleegd = self::apcuAan() ? (bool) apcu_clear_cache() : true;
        $bestand = self::geheugenGeneratieBestand();
        if (!is_dir(dirname($bestand))) {
            @mkdir(dirname($bestand), 0775, true);
        }
        $generatie = sprintf('%.6F', microtime(true));
        $geschreven = @file_put_contents($bestand, $generatie, LOCK_EX) !== false;
        if ($geschreven) {
            self::$geheugenGeneratie = $generatie;
        }
        return $geleegd && $geschreven;
    }

    /** Het bestand met de generatie van het geheugen (geheugenLegen()), in de cachemap van de site. */
    public static function geheugenGeneratieBestand(): string
    {
        return DatabaseRelease::root() . DIRECTORY_SEPARATOR . '.cache' . DIRECTORY_SEPARATOR . 'geheugen_generatie';
    }

    /**
     * De generatie van het geheugen, één keer per request gelezen: een klein bestand, alleen met APCu (zonder APCu is er geen
     * geheugen om ongeldig te maken). Zonder bestand: 0.
     */
    private static function geheugenGeneratie(): string
    {
        if (self::$geheugenGeneratie === null) {
            // GedeeldBestand: geheugenLegen() schrijft hem met LOCK_EX, en daaronder geeft file_get_contents() op Windows false (generatie 0).
            $generatie = GedeeldBestand::lees(self::geheugenGeneratieBestand());
            self::$geheugenGeneratie = $generatie === false || trim($generatie) === '' ? '0' : trim($generatie);
        }
        return self::$geheugenGeneratie;
    }

    /** De sleutel in APCu: die van snel() met de generatie van het geheugen erin. */
    private static function geheugenSleutel(string $key): string
    {
        return self::snelSleutel($key) . ':g' . self::geheugenGeneratie();
    }

    /**
     * Get current backend type
     *
     * @return string
     */
    public static function getBackend(): string
    {
        self::init();
        return self::$backend;
    }

    /**
     * Retrieve cached database query results
     *
     * Maps VBScript Cache_Retrieve() function - database-backed caching
     *
     * This method checks the cache first, and if not found or expired,
     * executes the SQL query and caches the results.
     *
     * Returns a ColumnMajorArray for VBScript-style column-major access:
     * $result[column][row] instead of $result[row][column]
     *
     * @param string $identifier Cache key identifier
     * @param \PDO|string $connection PDO connection or connection name
     * @param string $sql SQL query to execute if cache miss
     * @return ColumnMajorArray Column-major array (empty if no results)
     */
    public static function retrieve(string $identifier, $connection, string $sql): ColumnMajorArray
    {
        self::init();

        // Check if caching is enabled
        if (!self::$enabled) {
            $results = self::executeQuery($connection, $sql);
            return new ColumnMajorArray($results ?: []);
        }

        // Try to get from cache first
        $cacheKey = 'cache_' . $identifier;
        $cached = self::get($cacheKey);

        if ($cached !== null) {
            // Cached data is stored as row-major, convert to column-major
            return new ColumnMajorArray($cached);
        }

        // Cache miss - execute query
        $results = self::executeQuery($connection, $sql);

        // Alleen een uitkomst met rijen bewaren: de site wist lang niet overal na een wijziging, en een bewaarde lege uitkomst
        // zou een nieuw record dan tot de vervaltijd verbergen. (retrieveFromFile() bewaart leeg wel: rechten, centraal gewist.)
        if ($results) {
            self::set($cacheKey, $results);
            return new ColumnMajorArray($results);
        }

        // No rows: return an EMPTY (countable) ColumnMajorArray, never null.
        // Callers do `for ($i=0; $i <= count($arr)-1; ...)` (from VBScript ubound);
        // PHP 8 `count(null)` is a fatal TypeError, so an empty result must still
        // be a countable array (count()=0 -> loop skipped), matching ubound(empty)=-1.
        return new ColumnMajorArray([]);
    }

    /**
     * Execute a database query and return results as array
     *
     * @param \PDO|string $connection PDO connection or connection name
     * @param string $sql SQL query
     * @return array|null Results or null if no results
     */
    private static function executeQuery($connection, string $sql): ?array
    {
        try {
            // Get PDO connection
            if (is_string($connection)) {
                // Connection name or DSN - get from Database helper
                $conn = \App\Library\Database::getNamedConnection($connection);
            } elseif ($connection instanceof \PDO) {
                $conn = $connection;
            } else {
                return null;
            }

            // Process SQL for database compatibility (e.g., boolean values)
            [$sql, $skip] = \App\Library\Database::splitOffset($conn, $sql);
            $sql = \App\Library\SQL::processSQL($conn, $sql);

            // Execute query (telt mee in de query-tellers van het request: Database::telQuery)
            $start = hrtime(true);
            try {
                $stmt = $conn->prepare($sql);
                $stmt->execute();
            } finally {
                \App\Library\Database::telQuery($start, $sql);
            }
            \App\Library\Database::skipRows($stmt, $skip);

            // Fetch all results (with Windows-1252 → UTF-8 conversion for ODBC)
            $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            if (!empty($results) && $conn->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'odbc') {
                foreach ($results as &$row) {
                    foreach ($row as $key => &$value) {
                        if (is_string($value)) {
                            $value = \App\Library\Database::fromOdbc($value);
                        }
                    }
                    unset($value);
                }
                unset($row);
            }

            // Leeg is ook een uitkomst ([]) en wordt bewaard; alleen een mislukte query (null) niet.
            return $results;

        } catch (\PDOException $e) {
            // Gooien, zoals elke query van Database: een mislukte query mag geen lege uitkomst worden (dan lijkt het "geen
            // records", ook bij de rechten van retrieveFromFile()).
            \App\Library\Database::fail($sql, [], $e);
        }
    }

    /**
     * Enable or disable caching
     *
     * Maps VBScript Cache_Set_On() function
     *
     * @param bool $enabled True to enable, false to disable
     */
    public static function setEnabled(bool $enabled): void
    {
        self::init();
        self::$enabled = $enabled;
    }

    /**
     * Check if caching is enabled
     *
     * Maps VBScript Cache_Is_On() function
     *
     * @return bool True if caching is enabled
     */
    public static function isEnabled(): bool
    {
        self::init();
        return self::$enabled;
    }

    /**
     * Check if caching is enabled for specific identifier
     *
     * Maps VBScript Cache_On() function
     *
     * @param string $identifier Cache identifier
     * @return bool True if caching is enabled
     */
    public static function isEnabledFor(string $identifier): bool
    {
        self::init();
        return self::$enabled;
    }

    /**
     * Clear cache file by identifier
     *
     * Maps VBScript lib_CacheFileClear() function
     *
     * @param string $identifier Cache identifier
     * @return bool True on success
     */
    public static function clearFile(string $identifier): bool
    {
        $filename = self::getCacheFilename($identifier);

        if (file_exists($filename)) {
            return @unlink($filename);
        }

        return true;
    }

    /**
     * Load cache content from file
     *
     * Maps VBScript lib_CacheFileLoad() function
     *
     * Met $stand: het bestand telt alleen als het met die stand bewaard is (saveFile met dezelfde stand), anders null. Zo kan wat de
     * inhoud laat verouderen (het uur, een codeversie) in het bestand staan in plaats van in de naam: één bestand dat wordt
     * overschreven, in plaats van elk uur een nieuw dat niemand opruimt.
     *
     * @param string $identifier Cache identifier
     * @param string|null $stand de stand waarmee het bestand bewaard moet zijn; null = elke inhoud
     * @return string|null File content or null if not found
     */
    public static function loadFile(string $identifier, ?string $stand = null): ?string
    {
        $filename = self::getCacheFilename($identifier);

        if (!file_exists($filename)) {
            return null;
        }

        $content = GedeeldBestand::lees($filename);

        if ($content === false) {
            return null;
        }

        // Remove UTF-8 BOM if present (like VBScript version)
        if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
            $content = substr($content, 3);
        }

        if ($stand !== null) {
            $kop = self::standKop($stand);
            return strncmp($content, $kop, strlen($kop)) === 0 ? substr($content, strlen($kop)) : null;
        }

        return $content;
    }

    /** De eerste regel van een bestand met een stand (loadFile/saveFile). */
    private static function standKop(string $stand): string
    {
        return 'stand:' . str_replace(["\r", "\n"], ' ', $stand) . "\n";
    }

    /**
     * Save content to cache file
     *
     * Maps VBScript lib_CacheFileSave() function
     *
     * @param string $identifier Cache identifier
     * @param string $content Content to save
     * @param string|null $stand zie loadFile(): de stand komt als eerste regel in het bestand
     * @return bool True on success
     */
    public static function saveFile(string $identifier, string $content, ?string $stand = null): bool
    {
        if ($stand !== null) {
            $content = self::standKop($stand) . $content;
        }
        $filename = self::getCacheFilename($identifier);

        // Ensure directory exists
        $dir = dirname($filename);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        return @file_put_contents($filename, $content, LOCK_EX) !== false;
    }

    /**
     * Get cache filename for identifier
     *
     * Maps VBScript lib_Cache_GetFilename() function
     *
     * @param string $identifier Cache identifier
     * @return string Full path to cache file
     */
    private static function getCacheFilename(string $identifier): string
    {
        // Get cache directory from Application config or use default
        $cacheDir = ((string) \App\Library\Settings::get('cache_directory') ?: sys_get_temp_dir() . '/cma_cache');

        // Sanitize filename (remove invalid characters)
        $safeIdentifier = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $identifier) ?? '';
        $safeIdentifier = substr($safeIdentifier, 0, 240); // Limit length

        return $cacheDir . '/' . $safeIdentifier . '.cache';
    }

    /**
     * Retrieve from cache with file backing
     *
     * Maps VBScript Lib_Cache_retrieve_fromfile() function
     *
     * This is a hybrid approach that tries memory cache first,
     * then file cache, then executes the SQL query.
     *
     * Returns a ColumnMajorArray for VBScript-style column-major access:
     * $arr[column][row] or $arr['fieldname'][0]
     *
     * @param string $identifier Cache identifier
     * @param \PDO|string $connection Database connection
     * @param string $sql SQL query
     * @return ColumnMajorArray Column-major array (empty if no results)
     */
    public static function retrieveFromFile(string $identifier, $connection, string $sql): ColumnMajorArray
    {
        self::init();

        if (!self::$enabled) {
            $results = self::executeQuery($connection, $sql);
            return new ColumnMajorArray($results ?: []);
        }

        $cacheKey = 'cache_' . $identifier;

        // Try memory cache first
        $cached = self::get($cacheKey);
        if ($cached !== null) {
            return new ColumnMajorArray($cached);
        }

        // Try file cache
        $filename = self::getCacheFilename($identifier);
        if (file_exists($filename)) {
            // Try to load from file
            $fileContent = GedeeldBestand::lees($filename);
            if ($fileContent !== false) {
                $data = @unserialize($fileContent, ['allowed_classes' => false]);
                if ($data !== false && is_array($data)) {
                    // Store in memory cache for next time
                    self::set($cacheKey, $data);
                    return new ColumnMajorArray($data);
                }
            }
        }

        // Cache miss - execute query
        $results = self::executeQuery($connection, $sql);

        // Ook een lege uitkomst (geen rechten) bewaren, anders elke keer een query; alleen een mislukte query (null) niet.
        // De gebruikers ervan (SecurityHelper) wissen bij een wijziging met clearPrefix(), dat ook deze bestanden weghaalt.
        if ($results !== null) {
            // Save to both memory and file cache
            self::set($cacheKey, $results);
            @file_put_contents($filename, serialize($results), LOCK_EX);
        }

        // Empty result -> empty countable ColumnMajorArray, never null (see retrieve()).
        return new ColumnMajorArray($results ?: []);
    }

    /**
     * Clear all cache files
     *
     * Maps VBScript Cache_ClearFiles() function
     *
     * @return bool True on success
     */
    public static function clearAllFiles(): bool
    {
        $cacheDir = ((string) \App\Library\Settings::get('cache_directory') ?: sys_get_temp_dir() . '/cma_cache');

        if (!is_dir($cacheDir)) {
            return true;
        }

        try {
            $files = glob($cacheDir . '/*.cache');
            if ($files === false) {
                return false;
            }

            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }

            return true;
        } catch (\Exception $e) {
            error_log('Cache::clearAllFiles error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Retrieve database schema with caching
     *
     * Maps VBScript Cache_Schema_Retrieve() function
     *
     * Note: This caches the entire table schema. Use sparingly.
     *
     * @param \PDO $connection Database connection
     * @param string $tableName Table name
     * @return array|null Schema information or null
     */
    public static function retrieveSchema(\PDO $connection, string $tableName): ?array
    {
        self::init();

        // Schema caching is disabled by default (like VBScript version)
        // Can be enabled via Application config
        $schemaCacheEnabled = \App\Library\Application::get('schema_cache_enabled', false);

        if (!self::$enabled || !$schemaCacheEnabled) {
            return self::fetchSchema($connection, $tableName);
        }

        $cacheKey = 'cache_schema_' . $tableName;

        // Try cache first
        $cached = self::get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        // Fetch from database
        $schema = self::fetchSchema($connection, $tableName);

        if ($schema !== null) {
            self::set($cacheKey, $schema);
        }

        return $schema;
    }

    /**
     * Fetch database schema information
     *
     * @param \PDO $connection Database connection
     * @param string $tableName Table name
     * @return array|null Schema information
     */
    private static function fetchSchema(\PDO $connection, string $tableName): ?array
    {
        try {
            // Query INFORMATION_SCHEMA for column information
            $sql = "SELECT
                        COLUMN_NAME,
                        DATA_TYPE,
                        CHARACTER_MAXIMUM_LENGTH,
                        IS_NULLABLE,
                        COLUMN_DEFAULT,
                        COLUMN_KEY
                    FROM INFORMATION_SCHEMA.COLUMNS
                    WHERE TABLE_NAME = :table_name
                    ORDER BY ORDINAL_POSITION";

            $stmt = $connection->prepare($sql);
            $stmt->execute(['table_name' => $tableName]);

            $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            return empty($results) ? null : $results;

        } catch (\PDOException $e) {
            error_log('Cache::fetchSchema error: ' . $e->getMessage());
            return null;
        }
    }

    // =====================================================================
    // CROSS-INSTANCE CACHE INVALIDATION
    // =====================================================================

    /**
     * Invalidate a cache group across all PHP instances
     *
     * This writes to a shared invalidation signal file that all instances check.
     * When any instance calls this method, all other instances will see the
     * invalidation on their next cache access (within invalidation_check_interval).
     *
     * @param string $group Cache group name (e.g., 'forms', 'security', 'menu', 'all')
     * @return bool True on success
     */
    public static function invalidateGroup(string $group): bool
    {
        self::init();

        // Update local invalidation cache
        $timestamp = microtime(true);
        self::$invalidationCache[$group] = $timestamp;
        self::$invalidationCache['_last_update'] = $timestamp;

        // Write to shared invalidation file
        return self::writeInvalidationSignal($group, $timestamp);
    }

    /**
     * Invalidate all cache groups across all PHP instances
     *
     * @return bool True on success
     */
    public static function invalidateAll(): bool
    {
        return self::invalidateGroup('all');
    }

    /**
     * Check if a cache entry is still valid (not invalidated by another instance)
     *
     * @param string $key Cache key
     * @param string $group Cache group (default: 'general')
     * @param float|null $createdAt When the cache entry was created (microtime)
     * @return bool True if still valid, false if invalidated
     */
    public static function isValid(string $key, string $group = 'general', ?float $createdAt = null): bool
    {
        self::init();

        // Refresh invalidation cache if needed
        self::refreshInvalidationCache();

        // Check if the group was invalidated
        $groupInvalidatedAt = self::$invalidationCache[$group] ?? 0;
        $allInvalidatedAt = self::$invalidationCache['all'] ?? 0;
        $invalidatedAt = max($groupInvalidatedAt, $allInvalidatedAt);

        // If no invalidation timestamp, entry is valid
        if ($invalidatedAt === 0) {
            return true;
        }

        // If we don't know when the entry was created, assume it's invalid if any invalidation occurred
        if ($createdAt === null) {
            return false;
        }

        // Entry is valid if it was created after the last invalidation
        return $createdAt > $invalidatedAt;
    }

    /**
     * Get cached value with cross-instance invalidation support
     *
     * This is an enhanced version of get() that checks for cross-instance invalidation.
     * Use this when you need guaranteed cache consistency across PHP workers.
     *
     * @param string $key Cache key
     * @param string $group Cache group for invalidation (default: 'general')
     * @param mixed $default Default value if not found or invalidated
     * @return mixed
     */
    public static function getWithInvalidation(string $key, string $group = 'general', $default = null)
    {
        self::init();

        if (!self::$enabled) {
            return $default;
        }

        // First, get the raw cached data (which includes metadata)
        $rawData = self::getRawWithMetadata($key);

        if ($rawData === null) {
            self::$misses++;
            return $default;
        }

        // Check if the entry is still valid
        $createdAt = $rawData['_created_at'] ?? null;
        $entryGroup = $rawData['_group'] ?? $group;

        if (!self::isValid($key, $entryGroup, $createdAt)) {
            // Entry was invalidated by another instance
            self::$misses++;
            self::delete($key);
            return $default;
        }

        self::$hits++;
        return $rawData['_value'] ?? $default;
    }

    /**
     * Set cached value with cross-instance invalidation support
     *
     * This stores metadata alongside the value to support invalidation checks.
     *
     * @param string $key Cache key
     * @param mixed $value Value to cache
     * @param string $group Cache group for invalidation (default: 'general')
     * @param int|null $ttl Time to live in seconds
     * @return bool True on success
     */
    public static function setWithInvalidation(string $key, $value, string $group = 'general', ?int $ttl = null): bool
    {
        self::init();

        if (!self::$enabled) {
            return false;
        }

        // Wrap value with metadata
        $data = [
            '_value' => $value,
            '_group' => $group,
            '_created_at' => microtime(true),
        ];

        return self::set($key, $data, $ttl);
    }

    /**
     * Get raw cached data including metadata
     *
     * @param string $key Cache key
     * @return array|null Raw data with metadata or null
     */
    private static function getRawWithMetadata(string $key): ?array
    {
        $data = self::get($key);

        // Check if this is data with invalidation metadata
        if (is_array($data) && isset($data['_value'])) {
            return $data;
        }

        // Legacy data without metadata - wrap it
        if ($data !== null) {
            return [
                '_value' => $data,
                '_group' => 'general',
                '_created_at' => null, // Unknown creation time
            ];
        }

        return null;
    }

    /**
     * Refresh the in-memory invalidation cache from the shared file
     *
     * This is called periodically to check for invalidations from other instances.
     */
    private static function refreshInvalidationCache(): void
    {
        $now = time();

        // Don't check too frequently
        if ($now - self::$lastInvalidationCheck < self::$invalidationCheckInterval) {
            return;
        }

        self::$lastInvalidationCheck = $now;

        // For Redis backend, use Redis pub/sub or direct key lookup
        if (self::$backend === 'redis' && self::$redis !== null) {
            self::refreshInvalidationFromRedis();
            return;
        }

        // For file/APCu backends, read from shared file
        self::refreshInvalidationFromFile();
    }

    /**
     * Refresh invalidation cache from shared file
     */
    private static function refreshInvalidationFromFile(): void
    {
        if (self::$invalidationFile === null || !file_exists(self::$invalidationFile)) {
            return;
        }

        $content = GedeeldBestand::lees(self::$invalidationFile);
        if ($content === false) {
            return;
        }

        $data = @json_decode($content, true);
        if (!is_array($data)) {
            return;
        }

        // Merge with local cache, keeping the newer timestamps
        foreach ($data as $group => $timestamp) {
            $localTimestamp = self::$invalidationCache[$group] ?? 0;
            if ($timestamp > $localTimestamp) {
                self::$invalidationCache[$group] = $timestamp;
            }
        }
    }

    /**
     * Refresh invalidation cache from Redis
     */
    private static function refreshInvalidationFromRedis(): void
    {
        try {
            $data = self::$redis->hGetAll('cache_invalidation');
            if (!is_array($data)) {
                return;
            }

            foreach ($data as $group => $timestamp) {
                $localTimestamp = self::$invalidationCache[$group] ?? 0;
                if ((float)$timestamp > $localTimestamp) {
                    self::$invalidationCache[$group] = (float)$timestamp;
                }
            }
        } catch (RedisException $e) {
            error_log('Cache::refreshInvalidationFromRedis error: ' . $e->getMessage());
        }
    }

    /**
     * Write invalidation signal to shared storage
     *
     * @param string $group Cache group
     * @param float $timestamp Invalidation timestamp
     * @return bool True on success
     */
    private static function writeInvalidationSignal(string $group, float $timestamp): bool
    {
        // For Redis, use Redis hash for better performance
        if (self::$backend === 'redis' && self::$redis !== null) {
            try {
                self::$redis->hSet('cache_invalidation', $group, (string)$timestamp);
                // Also publish to a channel for real-time notification (if listeners are set up)
                self::$redis->publish('cache_invalidation_channel', json_encode([
                    'group' => $group,
                    'timestamp' => $timestamp
                ]));
                return true;
            } catch (RedisException $e) {
                error_log('Cache::writeInvalidationSignal Redis error: ' . $e->getMessage());
                // Fall through to file-based
            }
        }

        // File-based invalidation signal
        return self::writeInvalidationToFile($group, $timestamp);
    }

    /**
     * Write invalidation signal to shared file
     *
     * Also prunes entries older than invalidationTTL to prevent unbounded growth.
     *
     * @param string $group Cache group
     * @param float $timestamp Invalidation timestamp
     * @return bool True on success
     */
    private static function writeInvalidationToFile(string $group, float $timestamp): bool
    {
        if (self::$invalidationFile === null) {
            return false;
        }

        // Read existing data
        $data = [];
        if (self::$invalidationFile !== null && file_exists(self::$invalidationFile)) {
            $content = GedeeldBestand::lees(self::$invalidationFile);
            if ($content !== false) {
                $data = @json_decode($content, true) ?? [];
            }
        }

        // Prune old entries (older than TTL)
        $cutoff = microtime(true) - self::$invalidationTTL;
        foreach ($data as $key => $value) {
            if ($key !== '_last_update' && is_numeric($value) && $value < $cutoff) {
                unset($data[$key]);
            }
        }

        // Update with new invalidation
        $data[$group] = $timestamp;
        $data['_last_update'] = $timestamp;

        // Write with exclusive lock
        $fp = @fopen(self::$invalidationFile, 'w');
        if (!$fp) {
            return false;
        }

        if (flock($fp, LOCK_EX)) {
            fwrite($fp, (string) json_encode($data, JSON_PRETTY_PRINT));
            flock($fp, LOCK_UN);
            fclose($fp);
            return true;
        }

        fclose($fp);
        return false;
    }

    /**
     * Get invalidation status for all groups
     *
     * @return array Current invalidation timestamps for all groups
     */
    public static function getInvalidationStatus(): array
    {
        self::init();
        self::refreshInvalidationCache();

        return [
            'enabled' => self::$enabled,
            'backend' => self::$backend,
            'invalidation_file' => self::$invalidationFile,
            'check_interval' => self::$invalidationCheckInterval,
            'groups' => self::$invalidationCache,
        ];
    }

    /**
     * Clear local invalidation cache
     *
     * Use this when you want to force a refresh from the shared storage.
     */
    public static function clearInvalidationCache(): void
    {
        self::$invalidationCache = [];
        self::$lastInvalidationCheck = 0;
    }

    /**
     * Clear all invalidation signals (reset the signal file)
     *
     * Use this to completely reset cache invalidation state.
     * After calling this, all cached entries will be considered valid
     * until they are explicitly invalidated again.
     *
     * @return bool True on success
     */
    public static function clearInvalidationSignals(): bool
    {
        self::init();

        // Clear local cache
        self::$invalidationCache = [];
        self::$lastInvalidationCheck = 0;

        // Clear Redis hash if using Redis
        if (self::$backend === 'redis' && self::$redis !== null) {
            try {
                self::$redis->del('cache_invalidation');
            } catch (RedisException $e) {
                error_log('Cache::clearInvalidationSignals Redis error: ' . $e->getMessage());
            }
        }

        // Clear/delete the signal file
        if (self::$invalidationFile !== null && file_exists(self::$invalidationFile)) {
            return @unlink(self::$invalidationFile);
        }

        return true;
    }

    /**
     * Prune expired invalidation signals without adding new ones
     *
     * Call this periodically (e.g., via cron) to clean up old signals.
     *
     * @return int Number of entries pruned
     */
    public static function pruneInvalidationSignals(): int
    {
        self::init();

        if (!file_exists(self::$invalidationFile)) {
            return 0;
        }

        $content = GedeeldBestand::lees(self::$invalidationFile);
        if ($content === false) {
            return 0;
        }

        $data = @json_decode($content, true);
        if (!is_array($data)) {
            return 0;
        }

        $cutoff = microtime(true) - self::$invalidationTTL;
        $pruned = 0;

        foreach ($data as $key => $value) {
            if ($key !== '_last_update' && is_numeric($value) && $value < $cutoff) {
                unset($data[$key]);
                $pruned++;
            }
        }

        if ($pruned > 0) {
            $data['_last_update'] = microtime(true);
            @file_put_contents(self::$invalidationFile, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
        }

        return $pruned;
    }
}

