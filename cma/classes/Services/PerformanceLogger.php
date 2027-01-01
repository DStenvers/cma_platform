<?php
/**
 * Performance Logger for CMA
 *
 * Logs performance metrics from both PHP and JavaScript to a daily log file.
 * Use for analyzing slow queries, page loads, and bottlenecks.
 */

declare(strict_types=1);

namespace Cma\Services;

use Cma\Services\SystemSettings;

class PerformanceLogger
{
    private static ?string $logDir = null;
    private static ?string $requestId = null;
    private static array $timers = [];
    private static array $marks = [];
    private static float $requestStart;
    private static ?bool $enabled = null;
    private static ?bool $cacheLogEnabled = null;

    // ---- Fase-timing per request ------------------------------------------------------------------------------------------------------
    /** @var array<string,float> fase => ms (opeenvolgend: elke fase loopt van de vorige markering tot nu) */
    private static array $phases = [];
    private static ?float $phaseLast = null;
    private static ?float $phaseStart = null;
    private static bool $phasesOn = false;
    private static bool $phasesFlushed = false;
    /** @var array<string,array{n:int,ms:float}> teller per bak (bv. rechten): tijd die binnen de fasen valt, geen eigen fase */
    private static array $buckets = [];
    /** Naam van de faseregel als de site die zet (phaseLabel), anders script + ?action= */
    private static ?string $phaseLabel = null;
    /** @var array<string,mixed> extra velden in de faseregel (phaseContext), bv. de rol */
    private static array $phaseExtra = [];
    /** @var array<string,array{n:int,ms:float}> externe aanroepen (HTTP) per host: aantal en tijd, binnen de fasen */
    private static array $extern = [];

    /**
     * Check if logging is enabled
     * Uses SystemSettings which checks: system_settings.json > .env > default
     */
    public static function isEnabled(): bool
    {
        if (self::$enabled === null) {
            self::$enabled = SystemSettings::isPerfLogEnabled();
        }
        return self::$enabled;
    }

    /**
     * Check if cache logging is enabled
     * Uses SystemSettings which checks: system_settings.json > .env > default
     */
    public static function isCacheLogEnabled(): bool
    {
        if (self::$cacheLogEnabled === null) {
            self::$cacheLogEnabled = SystemSettings::isCacheLogEnabled();
        }
        return self::$cacheLogEnabled;
    }

    /**
     * Clear cached enabled states (call after system settings change)
     */
    public static function clearEnabledCache(): void
    {
        self::$enabled = null;
        self::$cacheLogEnabled = null;
    }

    /**
     * Fase-timing staat aan met de instelling perf_phase_log (standaard aan), los van de rest van de performancelog (perf_log_enabled):
     * het is één regel per request, de API-, query- en clientregels van de performancelog zijn er veel meer.
     */
    public static function phasesEnabled(): bool
    {
        return (bool) \App\Library\Settings::get('perf_phase_log');
    }

    /**
     * Begin de fase-timing van dit request. Aangeroepen in cma/bootstrap.inc zodra de klassen er zijn; $scriptStart is het moment van de eerste
     * regel van bootstrap.inc. De fase "startup" is alles daarvóór: de webserver, PHP, de site-_bootstrap.php.
     */
    public static function beginPhases(float $scriptStart): void
    {
        if (self::$phaseLast !== null) {
            return;
        }
        self::$phasesOn = self::phasesEnabled();
        if (!self::$phasesOn) {
            self::$phaseLast = $scriptStart;
            return;
        }
        $reqStart = (float) \App\Library\Request::server('REQUEST_TIME_FLOAT', $scriptStart);
        self::$phaseStart = $reqStart;
        self::$phases['startup'] = round(max(0.0, $scriptStart - $reqStart) * 1000, 1);
        self::$phaseLast = $scriptStart;
        if (class_exists('\App\Library\Database') && method_exists('\App\Library\Database', 'queryDetailAan')) {
            \App\Library\Database::queryDetailAan(true);
        }
        register_shutdown_function([self::class, 'flushPhases']);
    }

    /** Sluit een fase af: de tijd sinds de vorige markering komt onder deze naam. */
    public static function phase(string $name): void
    {
        if (!self::$phasesOn) {
            return;
        }
        $now = microtime(true);
        self::$phases[$name] = round((self::$phases[$name] ?? 0.0) + ($now - self::$phaseLast) * 1000, 1);
        self::$phaseLast = $now;
    }

    /**
     * De naam waaronder de faseregel van dit request in de log komt, in plaats van script + ?action=. Voor een site met eigen routes (een
     * pageaction, een ajax-type), zodat phaseSummary() per pagina telt in plaats van alles onder index.php.
     */
    public static function phaseLabel(string $name): void
    {
        self::$phaseLabel = $name;
    }

    /**
     * Extra velden in de faseregel van dit request (bv. de rol, of de meetpunten van de eigen bootstrap). Meerdere aanroepen vullen aan;
     * bij dezelfde sleutel wint de laatste. phases, db en status zet de logger zelf en zijn niet te overschrijven.
     *
     * @param array<string,mixed> $ctx
     */
    public static function phaseContext(array $ctx): void
    {
        self::$phaseExtra = array_merge(self::$phaseExtra, $ctx);
    }

    /**
     * Een externe aanroep (HTTP naar een API: CRM, Moodle, SSO) in de faseregel van dit request, per host. Binnen de fasen, geen eigen
     * fase: zo is te zien welk deel van "handler" op een andere server wacht.
     */
    public static function extern(string $host, float $ms): void
    {
        if (!self::$phasesOn) {
            return;
        }
        $host = $host !== '' ? strtolower($host) : '?';
        if (!isset(self::$extern[$host]) && count(self::$extern) >= 20) {
            $host = 'overig';
        }
        self::$extern[$host]['n'] = (self::$extern[$host]['n'] ?? 0) + 1;
        self::$extern[$host]['ms'] = round((self::$extern[$host]['ms'] ?? 0.0) + $ms, 1);
    }

    /** Na curl_exec(): host en totale tijd uit curl_getinfo() naar extern(). @param \CurlHandle|resource $ch */
    public static function curl($ch): void
    {
        if (!self::$phasesOn || !function_exists('curl_getinfo')) {
            return;
        }
        try {
            $url = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            self::extern((string) (parse_url($url, PHP_URL_HOST) ?? ''), (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
        } catch (\Throwable $e) {
            // meten mag een aanroep nooit breken
        }
    }

    /** Tijd die in een bak valt (bv. "rechten") en binnen de fasen meetelt: telt aantal en milliseconden op. */
    public static function addTime(string $bucket, float $ms): void
    {
        if (!self::$phasesOn) {
            return;
        }
        self::$buckets[$bucket]['n'] = (self::$buckets[$bucket]['n'] ?? 0) + 1;
        self::$buckets[$bucket]['ms'] = round((self::$buckets[$bucket]['ms'] ?? 0.0) + $ms, 1);
    }

    /** Eén regel van type "phase" aan het eind van het request (shutdown): totaal, fasen, rechten en database. */
    public static function flushPhases(): void
    {
        if (!self::$phasesOn || self::$phasesFlushed) {
            return;
        }
        self::$phasesFlushed = true;
        $now = microtime(true);
        $phases = self::$phases;
        $phases['handler'] = round(($now - self::$phaseLast) * 1000, 1);   // alles na de bootstrap: de pagina of API zelf
        $script = basename((string) \App\Library\Request::server('SCRIPT_NAME', ''));
        $action = (string) \App\Library\Request::query('action', '');
        $ctx = ['phases' => $phases, 'db' => class_exists('\App\Library\Database') ? \App\Library\Database::requestStats() : null,
            'status' => http_response_code() ?: 200, 'mem_mb' => round(memory_get_peak_usage() / 1048576, 1)];
        foreach (self::$buckets as $bak => $tel) {
            $ctx[$bak] = $tel;   // bv. rights
        }
        if (self::$extern !== []) {
            $ctx['extern'] = self::$extern;
        }
        // De cache van dit request, met het proces: zo is te zien of een treffer in een ander proces terechtkomt (APCu is per proces).
        $cache = class_exists('\App\Library\Cache', false) && method_exists('\App\Library\Cache', 'requestStats')
            ? \App\Library\Cache::requestStats() : null;
        if ($cache !== null) {
            $ctx['cache'] = $cache + ['pid' => (int) getmypid()];
        }
        $sql = class_exists('\App\Library\Database') && method_exists('\App\Library\Database', 'requestQueryDetail')
            ? \App\Library\Database::requestQueryDetail() : [];
        if ($sql !== []) {
            $ctx['sql'] = $sql;
        }
        $ctx = array_merge(self::$phaseExtra, $ctx);
        $naam = self::$phaseLabel ?? ($script . ($action !== '' ? '?action=' . $action : ''));
        self::log('phase', $naam, ($now - self::$phaseStart) * 1000, $ctx);
    }

    /**
     * De fase-regels van één dag per pagina/actie: aantal, mediaan en p90 van het totaal, en de mediaan van elke fase en van de database
     * (verbinden, queries). Zo zie je welke fase de vaste kost per request is. Met een drempel (perf_log_min_ms) staan alleen de trage
     * requests in de log en gaan de aantallen en medianen alleen daarover.
     *
     * Met $perRol telt elke rol apart ("naam [rol]"), voor een site die de rol meegeeft (phaseContext(['rol' => …])).
     *
     * extern_ms is de mediaan van alle externe tijd samen; extern geeft die per host (of per naam die de site aan extern() geeft):
     * in hoeveel requests hij voorkwam, het aantal aanroepen, en de mediaan en p90 van de tijd per request (alleen de requests waarin hij
     * voorkwam), de host met de meeste tijd samen eerst. Zo is te zien op welke andere server een pagina wacht.
     *
     * @return array<string,array{n:int,total_med:float,total_p90:float,phases:array<string,float>,connect_ms:float,query_ms:float,queries:float,mem_mb:float,extern_ms:float,extern:array<string,array{requests:int,n:int,med:float,p90:float}>}>
     */
    public static function phaseSummary(?string $date = null, bool $perRol = false): array
    {
        // Per naam alleen de getallen die de samenvatting nodig heeft, niet de hele regels: een drukke dag heeft er honderdduizenden.
        $by = [];
        foreach (self::eachLog($date, 'phase') as $e) {
            $rol = $perRol ? (string) ($e['ctx']['rol'] ?? '') : '';
            $name = ($e['name'] ?? '?') . ($rol !== '' ? ' [' . $rol . ']' : '');
            // Via een verwijzing: een kopie ($b = $by[$name]) zou bij elke regel de hele lijst van die naam kopiëren.
            $by[$name] ??= ['totals' => [], 'fases' => [], 'perHost' => [], 'connect' => [], 'query' => [], 'queries' => [], 'mem' => [], 'extern' => [], 'hits' => 0, 'misses' => 0];
            $b = &$by[$name];
            $c = $e['ctx'] ?? [];
            $b['totals'][] = (float) ($e['ms'] ?? 0);
            foreach (($c['phases'] ?? []) as $f => $ms) {
                $b['fases'][$f][] = (float) $ms;
            }
            foreach (($c['extern'] ?? []) as $host => $x) {
                $b['perHost'][(string) $host]['ms'][] = (float) ($x['ms'] ?? 0);
                $b['perHost'][(string) $host]['n'] = ($b['perHost'][(string) $host]['n'] ?? 0) + (int) ($x['n'] ?? 1);
            }
            $b['connect'][] = (float) ($c['db']['connect_ms'] ?? 0);
            $b['query'][] = (float) ($c['db']['query_ms'] ?? 0);
            $b['queries'][] = (float) ($c['db']['queries'] ?? 0);
            $b['mem'][] = (float) ($c['mem_mb'] ?? 0);
            $b['extern'][] = (float) array_sum(array_column($c['extern'] ?? [], 'ms'));
            $b['hits'] += (int) ($c['cache']['hits'] ?? 0);
            $b['misses'] += (int) ($c['cache']['misses'] ?? 0);
            unset($b);
        }
        $med = static function (array $v): float {
            sort($v);
            $n = count($v);
            return $n === 0 ? 0.0 : (float) $v[intdiv($n - 1, 2)];
        };
        $out = [];
        foreach ($by as $name => $b) {
            $totals = $b['totals'];
            sort($totals);
            $fases = $b['fases'];
            $perHost = $b['perHost'];
            $extern = [];
            foreach ($perHost as $host => $h) {
                $v = $h['ms'];
                sort($v);
                $extern[$host] = ['requests' => count($v), 'n' => $h['n'], 'med' => $med($v), 'p90' => (float) $v[min(count($v) - 1, (int) (count($v) * 0.9))]];
            }
            uksort($extern, static fn($a, $b) => array_sum($perHost[$b]['ms']) <=> array_sum($perHost[$a]['ms']));   // de meeste tijd samen eerst
            $out[$name] = [
                'n' => count($totals),
                'total_med' => $med($totals),
                'total_p90' => (float) $totals[min(count($totals) - 1, (int) (count($totals) * 0.9))],
                'phases' => array_map($med, $fases),
                'connect_ms' => $med($b['connect']),
                'query_ms' => $med($b['query']),
                'queries' => $med($b['queries']),
                'mem_mb' => $med($b['mem']),
                'extern_ms' => $med($b['extern']),
                'extern' => $extern,
                'cache_hits' => $b['hits'],
                'cache_misses' => $b['misses'],
            ];
        }
        uasort($out, static fn($a, $b) => $b['n'] <=> $a['n']);
        return $out;
    }

    /**
     * De cache over een dag, per opslag (apcu, file, redis, uit): het aantal requests dat hem gebruikte, de treffers en missers, en het
     * aantal verschillende php-processen. APCu is per proces: met veel processen (IIS FastCGI) en weinig treffers bewaart hij niets
     * tussen requests. De opdrachtregel (geplande taken, cron.php elke minuut) telt niet mee: die start per keer een eigen proces, en
     * is te herkennen aan een lege methode.
     *
     * @return array<string,array{requests:int,hits:int,misses:int,processen:int}>
     */
    public static function phaseCache(?string $date = null): array
    {
        $out = [];
        $pids = [];
        foreach (self::eachLog($date, 'phase') as $r) {
            $c = $r['ctx']['cache'] ?? null;
            if (!\App\Library\Arr::isArray($c) || ($r['method'] ?? null) === '') {
                continue;
            }
            // De gekozen opslag, en daarnaast het geheugen (Cache::snel(), geheugenLees()) als een eigen regel.
            $delen = [];
            if ((string) ($c['backend'] ?? '?') !== 'geheugen') {
                $delen[(string) ($c['backend'] ?? '?')] = $c;
            }
            if (\App\Library\Arr::isArray($c['geheugen'] ?? null)) {
                $delen['geheugen'] = $c['geheugen'];
            }
            foreach ($delen as $b => $d) {
                $o = $out[$b] ?? ['requests' => 0, 'hits' => 0, 'misses' => 0, 'processen' => 0];
                $o['requests']++;
                $o['hits'] += (int) ($d['hits'] ?? 0);
                $o['misses'] += (int) ($d['misses'] ?? 0);
                $pids[$b][(int) ($c['pid'] ?? 0)] = true;
                $o['processen'] = count($pids[$b]);
                $out[$b] = $o;
            }
        }
        return $out;
    }

    /**
     * De traagste requests van een dag (faseregels), langzaamste eerst: naam, tijd, totaal, fasen, database, de traagste en herhaalde
     * query's (zonder waarden, Database::queryVorm), rol, status en geheugen. Geen url: daar kunnen id's in staan.
     *
     * @return list<array<string,mixed>>
     */
    public static function phaseSlowest(?string $date = null, int $n = 25): array
    {
        // Alleen de $n traagste tot nu toe bewaren, niet de hele dag.
        $n = max(1, $n);
        $rows = [];
        foreach (self::eachLog($date, 'phase') as $r) {
            if (count($rows) >= $n && (float) ($r['ms'] ?? 0) <= (float) ($rows[$n - 1]['ms'] ?? 0)) {
                continue;
            }
            $rows[] = $r;
            usort($rows, static fn($a, $b) => (float) ($b['ms'] ?? 0) <=> (float) ($a['ms'] ?? 0));
            if (count($rows) > $n) {
                array_pop($rows);
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $c = $r['ctx'] ?? [];
            $out[] = array_filter(['name' => $r['name'] ?? '?', 'ts' => $r['ts'] ?? '', 'ms' => $r['ms'] ?? 0, 'phases' => $c['phases'] ?? [],
                'db' => $c['db'] ?? null, 'sql' => $c['sql'] ?? null, 'extern' => $c['extern'] ?? null, 'rol' => $c['rol'] ?? null, 'cache' => $c['cache'] ?? null, 'status' => $c['status'] ?? null,
                'mem_mb' => $c['mem_mb'] ?? null, 'site_bootstrap_ms' => $c['site_bootstrap_ms'] ?? null], static fn($v) => $v !== null);
        }
        return $out;
    }

    /**
     * De query's die op een dag het meest kostten, over alle requests samen (uit "herhaald" en "traagst" van de faseregels): per vorm het
     * aantal requests, het aantal keer en de totale tijd. Zo valt een query op die per pagina vaak loopt (N+1) of steeds traag is.
     *
     * @return list<array{sql:string,requests:int,n:int,ms:float,pages:list<string>}>
     */
    public static function phaseQueries(?string $date = null, int $n = 25): array
    {
        $by = [];
        foreach (self::eachLog($date, 'phase') as $r) {
            $gezien = [];
            foreach (['herhaald', 'traagst'] as $soort) {
                foreach (($r['ctx']['sql'][$soort] ?? []) as $q) {
                    $k = (string) ($q['sql'] ?? '');
                    if ($k === '' || isset($gezien[$k])) {
                        continue;
                    }
                    $gezien[$k] = true;
                    $b = $by[$k] ?? ['sql' => $k, 'requests' => 0, 'n' => 0, 'ms' => 0.0, 'pages' => []];
                    $b['requests']++;
                    $b['n'] += (int) ($q['n'] ?? 1);
                    $b['ms'] += (float) ($soort === 'herhaald' ? ($q['ms'] ?? 0) : ($q['totaal'] ?? $q['ms'] ?? 0));
                    $b['pages'][(string) ($r['name'] ?? '?')] = true;
                    $by[$k] = $b;
                }
            }
        }
        usort($by, static fn($a, $b) => $b['ms'] <=> $a['ms']);
        $out = [];
        foreach (array_slice($by, 0, max(1, $n)) as $b) {
            $b['ms'] = round($b['ms'], 1);
            $b['pages'] = array_slice(array_keys($b['pages']), 0, 8);
            $out[] = $b;
        }
        return $out;
    }

    /**
     * Initialize the logger
     */
    public static function init(): void
    {
        if (self::$requestId === null) {
            self::$requestId = substr(md5(uniqid('', true)), 0, 8);
            self::$requestStart = \App\Library\Request::server('REQUEST_TIME_FLOAT', microtime(true));
        }
    }

    /**
     * Get the log directory, creating it if needed
     */
    private static function getLogDir(): string
    {
        if (self::$logDir === null) {
            // Consolidated logs live under the site-root .logs/ (per-type subfolders),
            // outside cache and CMA so they survive updates.
            $siteRoot = dirname(__DIR__, 3);
            self::$logDir = $siteRoot . '/.logs/perf';

            if (!is_dir(self::$logDir)) {
                @mkdir(self::$logDir, 0755, true);
            }
        }
        return self::$logDir;
    }

    /**
     * Get the current log file path (daily rotation)
     */
    private static function getLogFile(): string
    {
        return self::getLogDir() . '/perf_' . date('Y-m-d') . '.log';
    }

    /**
     * Start a timer
     */
    public static function startTimer(string $name): void
    {
        self::init();
        self::$timers[$name] = microtime(true);
    }

    /**
     * End a timer and log the duration
     */
    public static function endTimer(string $name, array $context = []): float
    {
        self::init();

        if (!isset(self::$timers[$name])) {
            return 0.0;
        }

        $duration = (microtime(true) - self::$timers[$name]) * 1000; // ms
        unset(self::$timers[$name]);

        self::log('timer', $name, $duration, $context);

        return $duration;
    }

    /**
     * Mark a point in time
     */
    public static function mark(string $name): void
    {
        self::init();
        self::$marks[$name] = microtime(true);
    }

    /**
     * Measure time between two marks
     */
    public static function measure(string $name, string $startMark, ?string $endMark = null): float
    {
        self::init();

        $start = self::$marks[$startMark] ?? self::$requestStart;
        $end = $endMark ? (self::$marks[$endMark] ?? microtime(true)) : microtime(true);

        $duration = ($end - $start) * 1000; // ms
        self::log('measure', $name, $duration, ['from' => $startMark, 'to' => $endMark ?? 'now']);

        return $duration;
    }

    /**
     * Log a SQL query with timing
     */
    public static function logQuery(string $sql, float $durationMs, array $context = []): void
    {
        self::init();

        // Long SQL is cut only when PERF_SQL_MAX_LENGTH asks for it (0 = never): a cut-off query cannot be analysed or replayed
        $max = (int) \App\Library\Settings::get('perf_sql_max_length');
        $sqlTrunc = preg_replace('/\s+/', ' ', trim($sql));
        if ($max > 0 && strlen((string) $sqlTrunc) > $max) {
            $sqlTrunc = substr((string) $sqlTrunc, 0, $max) . '...';
        }

        $context['sql'] = $sqlTrunc;
        $context['sql_length'] = strlen($sql);

        self::log('query', 'sql', $durationMs, $context);
    }

    /**
     * Log an API call
     */
    public static function logApi(string $action, float $durationMs, array $context = []): void
    {
        self::init();
        self::log('api', $action, $durationMs, $context);
    }

    /**
     * Log page render time
     */
    public static function logRender(string $page, float $durationMs, array $context = []): void
    {
        self::init();
        self::log('render', $page, $durationMs, $context);
    }

    /**
     * Log from JavaScript (called via API)
     */
    public static function logFromJs(array $entries): void
    {
        self::init();

        foreach ($entries as $entry) {
            $type = $entry['type'] ?? 'js';
            $name = $entry['name'] ?? 'unknown';
            $duration = (float)($entry['duration'] ?? 0);
            $context = $entry['context'] ?? [];
            $context['source'] = 'javascript';

            self::log($type, $name, $duration, $context);
        }
    }

    /**
     * Log a performance entry
     */
    public static function log(string $type, string $name, float $durationMs, array $context = []): void
    {
        // Skip if logging is disabled (de faseregel heeft een eigen schakelaar: phasesEnabled())
        if (!self::isEnabled() && !($type === 'phase' && self::phasesEnabled())) {
            return;
        }

        // Alleen wat langer duurt dan de drempel (0 = alles)
        $minMs = (int) \App\Library\Settings::get('perf_log_min_ms');
        if ($minMs > 0 && $durationMs <= $minMs) {
            return;
        }

        // Skip cache logs if cache logging is disabled
        if ($type === 'cache' && !self::isCacheLogEnabled()) {
            return;
        }

        self::init();

        $entry = [
            'ts' => date('H:i:s.') . sprintf('%03d', (microtime(true) - floor(microtime(true))) * 1000),
            'req' => self::$requestId,
            'type' => $type,
            'name' => $name,
            'ms' => round($durationMs, 2),
        ];

        // Add context fields
        if (!empty($context)) {
            $entry['ctx'] = $context;
        }

        // Add request info on first log
        static $firstLog = true;
        if ($firstLog) {
            $entry['url'] = \App\Library\Request::server('REQUEST_URI');
            $entry['method'] = \App\Library\Request::server('REQUEST_METHOD');
            $firstLog = false;
        }

        // Write to log file; de eerste regel van een nieuwe dag ruimt de logs op die ouder zijn dan de bewaartermijn
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        $file = self::getLogFile();
        if (!is_file($file)) {
            self::cleanup();
        }
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Log memory usage
     */
    public static function logMemory(string $name = 'memory'): void
    {
        self::init();

        $context = [
            'current_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
            'peak_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
        ];

        self::log('memory', $name, 0, $context);
    }

    /**
     * Get request ID for correlating logs
     */
    public static function getRequestId(): string
    {
        self::init();
        return self::$requestId;
    }

    /**
     * Get elapsed time since request start
     */
    public static function getElapsed(): float
    {
        self::init();
        return (microtime(true) - self::$requestStart) * 1000;
    }

    /**
     * Cleanup old log files (keep last N days)
     */
    public static function cleanup(?int $keepDays = null): int
    {
        $keepDays = $keepDays ?? (int) \App\Library\Settings::get('perf_log_retention_days');
        $logDir = self::getLogDir();
        $cutoff = strtotime("-{$keepDays} days");
        $deleted = 0;

        foreach (glob($logDir . '/perf_*.log') ?: [] as $file) {
            if (filemtime($file) < $cutoff) {
                @unlink($file);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Read log entries for analysis
     */
    public static function readLogs(?string $date = null, ?string $type = null, int $limit = 1000): array
    {
        $entries = [];
        foreach (self::eachLog($date, $type) as $entry) {
            if (count($entries) >= $limit) {
                break;
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    /**
     * De regels van een dag één voor één, zonder de dag in het geheugen te laden: een drukke dag is tientallen MB's, en de
     * samenvattingen (phaseSummary() en de rest) lezen hem helemaal. Met $type slaat hij een regel van een ander type over vóór het
     * decoderen.
     *
     * @return \Generator<int,array>
     */
    public static function eachLog(?string $date = null, ?string $type = null): \Generator
    {
        $file = self::getLogDir() . '/perf_' . ($date ?? date('Y-m-d')) . '.log';
        $merk = $type === null ? null : '"type":' . json_encode($type);
        // GedeeldBestand: andere requests schrijven tegelijk (LOCK_EX); met fgets() stopte de lezing op Windows dan halverwege.
        foreach (\App\Library\GedeeldBestand::regels($file) as $line) {
            if ($merk !== null && strpos($line, $merk) === false) {
                continue;
            }
            $entry = json_decode(trim($line), true);
            if (is_array($entry) && ($type === null || ($entry['type'] ?? '') === $type)) {
                yield $entry;
            }
        }
    }

    /**
     * Get summary statistics from logs
     */
    public static function getSummary(?string $date = null): array
    {
        $entries = self::readLogs($date, null, 10000);

        $stats = [
            'total_entries' => count($entries),
            'by_type' => [],
            'slow_queries' => [],
            'slow_api' => [],
        ];

        foreach ($entries as $entry) {
            $type = $entry['type'] ?? 'unknown';
            $ms = $entry['ms'] ?? 0;

            if (!isset($stats['by_type'][$type])) {
                $stats['by_type'][$type] = ['count' => 0, 'total_ms' => 0, 'max_ms' => 0];
            }

            $stats['by_type'][$type]['count']++;
            $stats['by_type'][$type]['total_ms'] += $ms;
            $stats['by_type'][$type]['max_ms'] = max($stats['by_type'][$type]['max_ms'], $ms);

            // Track slow queries (>100ms)
            if ($type === 'query' && $ms > 100) {
                $stats['slow_queries'][] = [
                    'ms' => $ms,
                    'sql' => $entry['ctx']['sql'] ?? '',
                    'req' => $entry['req'] ?? '',
                ];
            }

            // Track slow API calls (>200ms) - includes both 'api' and 'fetch' types
            if (($type === 'api' || $type === 'fetch') && $ms > 200) {
                $apiEntry = [
                    'ms' => $ms,
                    'action' => $entry['name'] ?? '',
                    'req' => $entry['req'] ?? '',
                    'ts' => $entry['ts'] ?? '',
                ];
                // Include URL and method - check both top-level and context
                $url = $entry['url'] ?? $entry['ctx']['url'] ?? '';
                $method = $entry['method'] ?? $entry['ctx']['method'] ?? '';
                if (!empty($url)) {
                    $apiEntry['url'] = $url;
                }
                if (!empty($method)) {
                    $apiEntry['method'] = $method;
                }
                // Include any context data (excluding url/method which are already extracted)
                if (!empty($entry['ctx'])) {
                    $ctx = $entry['ctx'];
                    unset($ctx['url'], $ctx['method']);
                    if (!empty($ctx)) {
                        $apiEntry['ctx'] = $ctx;
                    }
                }
                $stats['slow_api'][] = $apiEntry;
            }
        }

        // Calculate averages
        foreach ($stats['by_type'] as $type => &$data) {
            $data['avg_ms'] = $data['count'] > 0 ? round($data['total_ms'] / $data['count'], 2) : 0;
        }

        // Sort slow queries/api by duration
        usort($stats['slow_queries'], fn($a, $b) => $b['ms'] <=> $a['ms']);
        usort($stats['slow_api'], fn($a, $b) => $b['ms'] <=> $a['ms']);

        // Keep top 20
        $stats['slow_queries'] = array_slice($stats['slow_queries'], 0, 20);
        $stats['slow_api'] = array_slice($stats['slow_api'], 0, 20);

        return $stats;
    }
}
