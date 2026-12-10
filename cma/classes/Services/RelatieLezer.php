<?php

declare(strict_types=1);

namespace Cma\Services;

use PDO;

/**
 * De relaties (vreemde sleutels) van een database, voor de tool Database structuur.
 *
 * - Access (.mdb): DAO via de 32-bit PowerShell (cma/tools/relatie_lijst.ps1), zoals de indexen in IndexAdvisor; ook relaties zonder
 *   referentiele integriteit.
 * - SQLite: PRAGMA foreign_key_list per tabel.
 * - Andere databasetypen: null (niet te lezen); de tool zegt dat dan.
 *
 * Een relatie: ['naam', 'tabel' (de kant van "een"), 'vreemdeTabel' (de kant van "veel"), 'velden' => [[veld in tabel, veld in vreemde tabel], ...],
 * 'afgedwongen' (referentiele integriteit), 'cascadeBijwerken', 'cascadeVerwijderen'].
 */
class RelatieLezer
{
    // DAO RelationAttributeEnum
    private const DONT_ENFORCE = 2;
    private const UPDATE_CASCADE = 256;
    private const DELETE_CASCADE = 4096;

    /** Hoe lang een uitgelezen relatielijst geldt (seconden), net als de indexlijst. */
    private const CACHE_SECONDEN = 90;

    /** @var array<string, list<array<string, mixed>>|null> */
    private static array $cache = [];

    /**
     * @param string $database verbindingsnaam (zoals 'data')
     * @param string $type     Database::getDatabaseType(): access, sqlite, ...
     * @param list<string> $tabellen alleen nodig voor SQLite
     * @return list<array<string, mixed>>|null
     */
    public static function relaties(string $database, string $type, ?PDO $conn = null, array $tabellen = []): ?array
    {
        if ($type === 'access') {
            return self::access($database);
        }
        if ($type === 'sqlite' && $conn !== null) {
            return self::sqlite($conn, $tabellen);
        }
        return null;
    }

    /**
     * Regels van relatie_lijst.ps1 omzetten. Null bij een FOUT-regel.
     *
     * @param list<string> $regels
     * @return list<array<string, mixed>>|null
     */
    public static function leesAccessRegels(array $regels): ?array
    {
        $uit = [];
        foreach ($regels as $regel) {
            $d = explode('|', trim($regel));
            if ($d[0] === 'FOUT') {
                return null;
            }
            if (count($d) !== 5) {
                continue;
            }
            $velden = [];
            foreach (explode(',', $d[3]) as $paar) {
                $p = explode('>', $paar, 2);
                if (count($p) === 2) {
                    $velden[] = [$p[0], $p[1]];
                }
            }
            $attr = (int) $d[4];
            $uit[] = ['naam' => $d[0], 'tabel' => $d[1], 'vreemdeTabel' => $d[2], 'velden' => $velden,
                'afgedwongen' => ($attr & self::DONT_ENFORCE) === 0,
                'cascadeBijwerken' => ($attr & self::UPDATE_CASCADE) !== 0,
                'cascadeVerwijderen' => ($attr & self::DELETE_CASCADE) !== 0];
        }
        return $uit;
    }

    /** @return list<array<string, mixed>>|null */
    private static function access(string $database): ?array
    {
        if (array_key_exists($database, self::$cache)) {
            return self::$cache[$database];
        }
        $bestand = dirname(__DIR__, 3) . '/.cache/cma_relaties_' . preg_replace('/[^a-z0-9_]/i', '_', $database) . '.json';
        if (is_file($bestand) && time() - (int) @filemtime($bestand) < self::CACHE_SECONDEN) {
            $gelezen = json_decode((string) @file_get_contents($bestand), true);
            if (is_array($gelezen)) {
                return self::$cache[$database] = $gelezen;
            }
        }
        $ps = IndexAdvisor::powershell32();
        $pad = IndexAdvisor::mdbPath($database);
        $uit = null;
        if ($ps !== null && $pad !== null) {
            $regels = [];
            $code = 1;
            @exec('"' . $ps . '" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' . dirname(__DIR__, 2) . '\\tools\\relatie_lijst.ps1" -Bestand "' . $pad . '" 2>&1', $regels, $code);
            $uit = $code === 0 ? self::leesAccessRegels($regels) : null;
        }
        if ($uit !== null) {
            if (!is_dir(dirname($bestand))) {
                @mkdir(dirname($bestand), 0777, true);
            }
            @file_put_contents($bestand, json_encode($uit), LOCK_EX);
        }
        return self::$cache[$database] = $uit;
    }

    /**
     * @param list<string> $tabellen
     * @return list<array<string, mixed>>|null
     */
    public static function sqlite(PDO $conn, array $tabellen): ?array
    {
        $uit = [];
        try {
            foreach ($tabellen as $tabel) {
                $st = $conn->query('PRAGMA foreign_key_list(' . $conn->quote($tabel) . ')');
                $perId = [];
                foreach ($st ? $st->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                    $id = (int) $r['id'];
                    $perId[$id] ??= ['naam' => $tabel . '_' . $r['table'] . '_' . $id, 'tabel' => (string) $r['table'], 'vreemdeTabel' => $tabel,
                        'velden' => [], 'afgedwongen' => true,
                        'cascadeBijwerken' => strtoupper((string) $r['on_update']) === 'CASCADE',
                        'cascadeVerwijderen' => strtoupper((string) $r['on_delete']) === 'CASCADE'];
                    // "to" is leeg als de sleutel naar de primaire sleutel van de andere tabel wijst
                    $perId[$id]['velden'][] = [(string) ($r['to'] ?? '') !== '' ? (string) $r['to'] : '(primaire sleutel)', (string) $r['from']];
                }
                array_push($uit, ...array_values($perId));
            }
        } catch (\Throwable $e) {
            return null;
        }
        return $uit;
    }
}
