<?php
/**
 * The PHP-environment advice on the dashboard for admins and developers:
 * version, OPcache, APCu, realpath cache, and under IIS how many PHP processes
 * FastCGI may start. Pure: every input is a parameter, so the rules are testable
 * without a live PHP configuration; fastCgi() reads the live IIS value.
 *
 * Deliberately no JIT advice: turning opcache.jit on led to black screens and other
 * hard-to-trace failures on these sites, so the dashboard must not nudge anyone to it.
 */

declare(strict_types=1);

namespace Cma\Services;

class PhpAdvice
{
    /** Below this version PDO_ODBC mangles long string literals on write. */
    public const MIN_PHP_VERSION = '8.3.14';

    /** Minimum requests before judging FastCGI process reuse (avoids noise right after a recycle). */
    public const MIN_FASTCGI_REQUESTS = 20;

    /** Below this average requests per PHP process, persistent DB connections and APCu barely pay off. */
    public const MIN_REQUESTS_PER_PROCESS = 10;

    /** FastCGI maxInstances: what IIS uses when the attribute is absent, and the advised value (one PHP process per request at the same time). */
    public const FASTCGI_IIS_STANDAARD = 4;
    public const FASTCGI_AANBEVOLEN = 32;

    /**
     * maxInstances of the FastCGI application that runs $phpCgi, from an IIS configuration (applicationHost.config, or the copy per
     * application pool that IIS writes to inetpub\temp\appPools and that the pool itself may read). Absent attribute: the IIS default;
     * 0 means IIS decides itself. Null when the configuration has no FastCGI application for this PHP.
     */
    public static function fastCgiUitConfig(string $xml, string $phpCgi): ?int
    {
        if (!preg_match_all('/<application\s[^>]*>/i', $xml, $m)) {
            return null;
        }
        foreach ($m[0] as $tag) {
            if (preg_match('/\bfullPath="([^"]*)"/i', $tag, $pad) && strcasecmp(str_replace('/', '\\', $pad[1]), str_replace('/', '\\', $phpCgi)) === 0) {
                return preg_match('/\bmaxInstances="(\d+)"/i', $tag, $mi) ? (int) $mi[1] : self::FASTCGI_IIS_STANDAARD;
            }
        }
        return null;
    }

    /**
     * The live FastCGI setting under IIS: ['max' => ?int, 'php' => php-cgi path, 'werkstation' => Windows without "Server"], or null when
     * PHP does not run under IIS FastCGI. 'max' is null when the configuration of the application pool is not readable.
     */
    public static function fastCgi(): ?array
    {
        $pool = (string) ($_SERVER['APP_POOL_ID'] ?? '');
        if ($pool === '' || PHP_SAPI !== 'cgi-fcgi') {
            return null;
        }
        $schijf = (string) ($_SERVER['SystemDrive'] ?? 'C:');
        $pad = $schijf . '\\inetpub\\temp\\appPools\\' . $pool . '\\' . $pool . '.config';
        $xml = is_readable($pad) ? (string) @file_get_contents($pad) : '';
        $uname = php_uname();
        return [
            'max' => $xml !== '' ? self::fastCgiUitConfig($xml, PHP_BINARY) : null,
            'php' => PHP_BINARY,
            'werkstation' => stripos($uname, 'Windows') !== false && stripos($uname, 'Server') === false,
        ];
    }

    /** The PowerShell line (as administrator) that sets maxInstances for $phpCgi; IIS uses it after iisreset. */
    public static function fastCgiCommando(string $phpCgi, int $waarde = self::FASTCGI_AANBEVOLEN): string
    {
        return "Import-Module WebAdministration; Set-WebConfigurationProperty -PSPath 'MACHINE/WEBROOT/APPHOST' -Filter \"system.webServer/fastCgi/application[@fullPath='"
            . $phpCgi . "']\" -Name maxInstances -Value " . $waarde . '; iisreset';
    }

    /**
     * @param string $phpVersion   PHP_VERSION
     * @param bool   $opcache      OPcache active
     * @param bool   $apcu         APCu available
     * @param int    $realpathKb   realpath_cache_size in KB
     * @param array|null $fastCgi  fastCgi(): null when not under IIS
     * @param int    $fastcgiRequests   Requests measured on the day (0 = skip the reuse check)
     * @param int    $fastcgiProcesses  Unique PHP processes handling those requests (0 = skip the reuse check)
     * @return string[] HTML fragments, one per warning; empty when all is well
     */
    public static function warnings(string $phpVersion, bool $opcache, bool $apcu, int $realpathKb, ?array $fastCgi = null, int $fastcgiRequests = 0, int $fastcgiProcesses = 0): array
    {
        $w = [];
        if (version_compare($phpVersion, self::MIN_PHP_VERSION, '<')) {
            $w[] = '<span class="cma-page__strong">PHP ' . htmlspecialchars($phpVersion) . '</span> — een upgrade naar ' . self::MIN_PHP_VERSION
                . ' of hoger (bij voorkeur 8.4) is aan te raden: oudere versies hebben een fout in PDO_ODBC waardoor lange tekstwaarden verminkt in de database komen (onder meer de notificaties van CMA Monitoring).';
        }
        if (!$opcache) {
            $w[] = '<span class="cma-page__strong">OPcache</span> is niet actief. Dit vertraagt elke pagina-aanvraag aanzienlijk doordat PHP-bestanden steeds opnieuw gecompileerd worden.';
        }
        if (!$apcu) {
            $w[] = '<span class="cma-page__strong">APCu</span> is niet geïnstalleerd. Zonder APCu valt de cache terug op bestandssysteem-I/O, wat formulierlijsten en templates aanzienlijk vertraagt.';
        }
        if ($realpathKb > 0 && $realpathKb < 4096) {
            $w[] = '<span class="cma-page__strong">realpath_cache_size</span> is laag (' . $realpathKb . 'K). Verhoog naar minimaal 4M voor betere prestaties.';
        }
        if ($fastCgi !== null) {
            $max = $fastCgi['max'] ?? null;
            if ($max !== null && $max !== 0 && $max < self::FASTCGI_AANBEVOLEN) {
                $w[] = '<span class="cma-page__strong">FastCGI maxInstances</span> is ' . $max . ($max === self::FASTCGI_IIS_STANDAARD ? ' (de standaard van IIS)' : '')
                    . ': zoveel verzoeken verwerkt PHP tegelijk, de rest wacht in de rij. Zet hem op ' . self::FASTCGI_AANBEVOLEN
                    . ' met PowerShell als administrator: <code>' . htmlspecialchars(self::fastCgiCommando((string) ($fastCgi['php'] ?? 'php-cgi.exe'))) . '</code>';
            }
            if (!empty($fastCgi['werkstation'])) {
                $w[] = '<span class="cma-page__strong">IIS op Windows zonder Server</span> verwerkt hoogstens 3 (Home) of 10 (Pro) verzoeken tegelijk, wat FastCGI ook toestaat. '
                    . 'Geschikt om te ontwikkelen; belasting meet je op de server.';
            }
        }
        if ($fastcgiRequests >= self::MIN_FASTCGI_REQUESTS && $fastcgiProcesses > 0) {
            $ratio = $fastcgiRequests / $fastcgiProcesses;
            if ($ratio < self::MIN_REQUESTS_PER_PROCESS) {
                $ratioTxt = number_format($ratio, 1, ',', '.');
                $w[] = '<span class="cma-page__strong">FastCGI-proceshergebruik</span> is laag ('
                    . $fastcgiRequests . ' requests over ' . $fastcgiProcesses . ' PHP-processen, gem. ' . $ratioTxt
                    . ' per proces). Verhoog IIS FastCGI <code>idleTimeout</code> (in seconden, bijv. <code>1800</code>) en houd App Pool Idle Time-out gelijk of hoger.';
            }
        }
        return $w;
    }

    /**
     * Reads today's (or yesterday's, when today has fewer than MIN_FASTCGI_REQUESTS) request/process
     * counts from PerformanceLogger::phaseCache() for Windows IIS FastCGI.
     *
     * @return array{requests:int,processen:int,datum:string}
     */
    public static function fastcgiSample(): array
    {
        if (stripos(PHP_OS, 'WIN') !== 0 || PHP_SAPI !== 'cgi-fcgi'
            || !class_exists('\Cma\Services\PerformanceLogger')
            || !method_exists('\Cma\Services\PerformanceLogger', 'phaseCache')) {
            return ['requests' => 0, 'processen' => 0, 'datum' => ''];
        }
        foreach ([date('Y-m-d'), date('Y-m-d', strtotime('-1 day'))] as $datum) {
            $best = ['requests' => 0, 'processen' => 0, 'datum' => $datum];
            foreach (\Cma\Services\PerformanceLogger::phaseCache($datum) as $s) {
                if ((int) ($s['requests'] ?? 0) > $best['requests']) {
                    $best['requests'] = (int) ($s['requests'] ?? 0);
                    $best['processen'] = (int) ($s['processen'] ?? 0);
                }
            }
            if ($best['requests'] >= self::MIN_FASTCGI_REQUESTS) {
                return $best;
            }
        }
        return ['requests' => 0, 'processen' => 0, 'datum' => ''];
    }

}
