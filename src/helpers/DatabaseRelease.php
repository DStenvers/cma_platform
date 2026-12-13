<?php

declare(strict_types=1);

namespace App\Library;

/**
 * DatabaseRelease — de site stilzetten en de Access-databases vrijgeven (voor een backup, een compact, een kopie of een restore).
 *
 * Een persistente verbinding (Database::usePersistentConnection()) houdt het .mdb-bestand open in elk php-cgi-proces, ook als er geen request loopt. Dan kan het
 * bestand niet worden gekopieerd of gecompact. Vrijgeven is drie stappen:
 *   1. de onderhoudsvlag aan: nieuwe requests van bezoekers komen niet meer bij de database;
 *   2. de app-pool recyclen (web.config aanraken, IIS herstart de werkprocessen): de open verbindingen gaan dicht;
 *   3. controleren: het vergrendelingsbestand (.ldb / .laccdb) naast het .mdb is weg zodra niemand het meer gebruikt.
 * Zolang de vlag staat opent Database::usePersistentConnection() geen persistente Access-verbinding meer, dus ook de CMA houdt de database
 * na afloop van elk request niet vast. Zet je het onderhoud uit, dan werkt de instelling weer zoals ze staat.
 *
 * Alleen native PHP: dit moet ook werken als er iets mis is met de rest.
 */
final class DatabaseRelease
{
    public const FLAG = 'maintenance.flag';

    /** @var string|null voor de tests: de siteroot */
    private static ?string $rootOverride = null;

    /** Alleen voor de tests. */
    public static function useRoot(?string $root): void
    {
        self::$rootOverride = $root;
    }

    /** De root van de site (waar _bootstrap.php, maintenance.flag en web.config staan). */
    public static function root(?string $root = null): string
    {
        $root = $root ?? self::$rootOverride;
        if ($root !== null && $root !== '') {
            return rtrim($root, '/\\');
        }
        try {
            $r = Bootstrap::getRootDir();
            if ($r !== '') {
                return rtrim($r, '/\\');
            }
        } catch (\Throwable $e) {
            // Bootstrap nog niet gestart: de plek in vendor/ (vendor/stenversonline/platform/src/helpers -> root)
        }
        return dirname(__DIR__, 5);
    }

    /** Staat er een onderhoudsvlag (handmatig of van een deploy)? Dan wordt een Access-verbinding niet persistent geopend. */
    public static function maintenanceActive(?string $root = null): bool
    {
        return @is_file(self::root($root) . DIRECTORY_SEPARATOR . self::FLAG);
    }

    /**
     * Het pad van het .mdb/.accdb in een ODBC-DSN (Dbq=...), of '' als dit geen Access-DSN is.
     */
    public static function accessPath(string $dsn): string
    {
        if (!Database::isAccessDsn($dsn) || !preg_match('/Dbq=([^;]+)/i', $dsn, $m)) {
            return '';
        }
        return trim($m[1], " \t\"'");
    }

    /** Het vergrendelingsbestand dat Access naast een database zet zolang er iemand verbonden is. */
    public static function lockFile(string $dbPath): string
    {
        return preg_replace('/\.accdb$/i', '.laccdb', preg_replace('/\.mdb$/i', '.ldb', $dbPath)) ?? $dbPath . '.ldb';
    }

    /**
     * Heeft een proces deze Access-database nu open? Het vergrendelingsbestand alleen zegt dat niet: een afgebroken proces laat het
     * achter. Zo'n achtergebleven bestand is te verwijderen (en wordt verwijderd); dat van een database die nog open is niet (Windows).
     * Voor terugzetten: een bestand overschrijven dat een ander proces open heeft, lukt zonder melding, en dat proces leest daarna een
     * "onbekende database-indeling" of schrijft in het nieuwe bestand.
     */
    public static function inUse(string $dbPath): bool
    {
        $lock = self::lockFile($dbPath);
        clearstatcache(true, $lock);
        if (!@is_file($lock)) {
            return false;
        }
        if (@unlink($lock)) {
            return false; // achtergebleven
        }
        clearstatcache(true, $lock);
        return @is_file($lock);
    }

    /**
     * De Access-databases van de site en of ze in gebruik zijn.
     *
     * @param array<string,string>|null $dsns naam => DSN (standaard: die van Database)
     * @return array<string,array{path:string,exists:bool,lock:string,locked:bool,lockSize:int,lockSince:int}>
     */
    public static function status(?array $dsns = null): array
    {
        $dsns = $dsns ?? Database::namedConnectionDsns();
        $out = [];
        $seen = [];
        foreach ($dsns as $name => $dsn) {
            $path = self::accessPath((string) $dsn);
            if ($path === '' || isset($seen[strtolower($path)])) {
                continue;
            }
            $seen[strtolower($path)] = true;
            $lock = self::lockFile($path);
            clearstatcache(true, $lock);
            $locked = @is_file($lock);
            $out[(string) $name] = [
                'path' => $path,
                'exists' => @is_file($path),
                'lock' => $lock,
                'locked' => $locked,
                'lockSize' => $locked ? (int) @filesize($lock) : 0,
                'lockSince' => $locked ? (int) @filemtime($lock) : 0,
            ];
        }
        return $out;
    }

    /**
     * Laat IIS de werkprocessen herstarten door web.config aan te raken (IIS bewaakt dat bestand). De verbindingen van de oude processen gaan
     * daarmee dicht. false als er geen web.config is of het niet kan (geen IIS, geen schrijfrechten).
     */
    public static function recycle(?string $root = null): bool
    {
        $file = self::root($root) . DIRECTORY_SEPARATOR . 'web.config';
        return @is_file($file) && @touch($file);
    }

    /**
     * Zet de onderhoudsvlag aan (handmatig, met bericht) en recycle de app-pool.
     *
     * @return array{flag:bool,recycled:bool}
     */
    public static function release(string $message, bool $retry = false, ?string $root = null): array
    {
        $flag = self::root($root) . DIRECTORY_SEPARATOR . self::FLAG;
        $payload = ['manual' => true, 'since' => time(), 'message' => $message, 'retry' => $retry, 'release' => true];
        $okFlag = @file_put_contents($flag, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false;
        return ['flag' => $okFlag, 'recycled' => $okFlag && self::recycle($root)];
    }
}
