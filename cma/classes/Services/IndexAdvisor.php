<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Database;
use Cma\SchemaHelper;

/**
 * IndexAdvisor — indexen aanmaken en voorstellen voor de tool "Indexen aanmaken".
 *
 * Access laat zijn indexen niet via ODBC zien (SQLStatistics is niet geïmplementeerd en MSysIndexes is geblokkeerd). existingIndexes() leest ze daarom met ADOX
 * via 32-bit PowerShell (tools/index_lijst.ps1); dat lukt alleen waar PowerShell mag draaien. Is dat niet beschikbaar, dan is de status 'onbekend' en blijkt
 * pas bij het aanmaken of een index er al was (dezelfde naam geeft "bestaat al").
 */
final class IndexAdvisor
{
    /** @var array<string, array<string, list<array{name:string, columns:list<string>, primary:bool, unique:bool}>>|null> per database, voor deze aanvraag */
    private static array $indexCache = [];

    /** Kolomtypes waarop Access een bruikbare index toelaat (geen memo, OLE of autonummer; BIT heeft te weinig waarden). */
    private const INDEXEERBAAR = [
        'INTEGER', 'SMALLINT', 'BYTE', 'TINYINT', 'BIGINT', 'LONG', 'VARCHAR', 'CHAR', 'DATETIME', 'DATE', 'DOUBLE', 'SINGLE', 'REAL',
        'DECIMAL', 'NUMERIC', 'CURRENCY', 'GUID',
    ];

    /** Het pad van het .mdb-bestand achter een verbinding (uit de ODBC-DSN), of null. */
    public static function mdbPath(string $database): ?string
    {
        $dsn = Database::dsnForConnection($database);
        if ($dsn !== '' && preg_match('/(?:Dbq|Data Source)=([^;]+)/i', $dsn, $m) === 1) {
            $pad = trim($m[1], "[] \t");
            return is_file($pad) && preg_match('/\.mdb$/i', $pad) === 1 ? $pad : null;
        }
        return null;
    }

    /** De 32-bit PowerShell (Jet 4.0 laadt niet in 64-bit), of null als die er niet is of exec() uit staat. */
    public static function powershell32(): ?string
    {
        $pad = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\SysWOW64\\WindowsPowerShell\\v1.0\\powershell.exe';
        if (!function_exists('exec') || in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true) || !is_file($pad)) {
            return null;
        }
        return $pad;
    }

    /**
     * De bestaande indexen van een Access-database, per tabel (kleine letters). Null als ze niet te lezen zijn (geen PowerShell, geen .mdb of een fout).
     *
     * @return array<string, list<array{name:string, columns:list<string>, primary:bool, unique:bool}>>|null
     */
    public static function existingIndexes(string $database): ?array
    {
        if (array_key_exists($database, self::$indexCache)) {
            return self::$indexCache[$database];
        }
        $cache = self::cacheBestand($database);
        if (is_file($cache) && time() - (int) @filemtime($cache) < self::CACHE_SECONDEN) {
            $gelezen = json_decode((string) @file_get_contents($cache), true);
            if (is_array($gelezen)) {
                return self::$indexCache[$database] = $gelezen;
            }
        }
        $ps = self::powershell32();
        $pad = self::mdbPath($database);
        $uit = null;
        if ($ps !== null && $pad !== null) {
            $regels = [];
            $code = 1;
            @exec('"' . $ps . '" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' . dirname(__DIR__, 2) . '\\tools\\index_lijst.ps1" -Bestand "' . $pad . '" 2>&1', $regels, $code);
            $uit = [];
            foreach ($regels as $regel) {
                $d = explode('|', trim($regel));
                if ($d[0] === 'FOUT') {
                    $uit = null;
                    break;
                }
                if (count($d) >= 4) {
                    $uit[strtolower($d[0])][] = ['name' => $d[1], 'columns' => explode(',', $d[2]), 'primary' => strcasecmp($d[3], 'True') === 0,
                        'unique' => strcasecmp($d[4] ?? '', 'True') === 0];
                }
            }
        }
        if ($uit !== null) {
            if (!is_dir(dirname($cache))) {
                @mkdir(dirname($cache), 0777, true);
            }
            @file_put_contents($cache, json_encode($uit), LOCK_EX);
        }
        return self::$indexCache[$database] = $uit;
    }

    /**
     * De dubbele indexen van één tabel: [naam van de overbodige index => naam van de index die blijft]. Dubbel = precies dezelfde velden in
     * dezelfde volgorde (hoofdletters tellen niet). Van elke groep blijft de primaire sleutel, dan de index van een relatie (die is niet los
     * te verwijderen), dan een unieke index (de uniekheid mag niet verloren gaan), dan een idx_-naam van het platform, dan de eerste op naam.
     *
     * @param list<array{name:string, columns:list<string>, primary?:bool, unique?:bool}> $indexen
     * @param list<string> $relatieIndexen namen van indexen die bij een relatie horen (in Access heet zo'n index als de relatie)
     * @return array<string, string>
     */
    public static function dubbeleIndexen(array $indexen, array $relatieIndexen = []): array
    {
        $relatie = array_flip(array_map('strtolower', $relatieIndexen));
        $groepen = [];
        foreach ($indexen as $i) {
            $groepen[strtolower(implode(',', $i['columns']))][] = $i;
        }
        $uit = [];
        foreach ($groepen as $groep) {
            if (count($groep) < 2) {
                continue;
            }
            usort($groep, static function (array $a, array $b) use ($relatie): int {
                $rang = static fn(array $i): array => [empty($i['primary']), !isset($relatie[strtolower($i['name'])]), empty($i['unique']),
                    stripos($i['name'], 'idx_') !== 0, strtolower($i['name'])];
                return $rang($a) <=> $rang($b);
            });
            foreach (array_slice($groep, 1) as $i) {
                $uit[(string) $i['name']] = (string) $groep[0]['name'];
            }
        }
        return $uit;
    }

    /** Hoe lang een uitgelezen indexlijst geldt (seconden): lang genoeg voor een reeks klikken, kort genoeg om wijzigingen buiten de tool te zien. */
    private const CACHE_SECONDEN = 90;

    private static function cacheBestand(string $database): string
    {
        return dirname(__DIR__, 3) . '/.cache/cma_indexes_' . preg_replace('/[^a-z0-9_]/i', '_', $database) . '.json';
    }

    /** Na het aanmaken van een index: de volgende keer opnieuw uitlezen. */
    public static function forgetIndexes(string $database): void
    {
        unset(self::$indexCache[$database]);
        @unlink(self::cacheBestand($database));
    }

    /**
     * Staat deze index er al? 'aanwezig' (zelfde naam), 'gedekt' (een andere index, ook die van een relatie, op dezelfde kolommen in dezelfde volgorde),
     * 'ontbreekt', of 'onbekend' als de indexen niet te lezen zijn.
     *
     * @param list<string> $columns
     * @return array{status:string, naam:string}
     */
    public static function indexStatus(string $database, string $table, string $name, array $columns): array
    {
        $alle = self::existingIndexes($database);
        if ($alle === null) {
            return ['status' => 'onbekend', 'naam' => ''];
        }
        $gewenst = array_map('strtolower', $columns);
        $gedekt = '';
        foreach ($alle[strtolower($table)] ?? [] as $i) {
            if (strcasecmp($i['name'], $name) === 0) {
                return ['status' => 'aanwezig', 'naam' => $i['name']];
            }
            if (array_map('strtolower', array_slice($i['columns'], 0, count($gewenst))) === $gewenst) {
                $gedekt = $gedekt === '' ? $i['name'] : $gedekt;
            }
        }
        return $gedekt !== '' ? ['status' => 'gedekt', 'naam' => $gedekt] : ['status' => 'ontbreekt', 'naam' => ''];
    }

    /** Is dit een veilige naam voor een tabel, kolom of index? Alleen letters, cijfers en een underscore: de naam komt in DDL terecht. */
    public static function validIdent(string $s): bool
    {
        return preg_match('/^[A-Za-z0-9_]+$/', $s) === 1;
    }

    public static function indexName(string $table, array $columns): string
    {
        return 'idx_' . $table . '_' . implode('_', $columns);
    }

    /**
     * De CREATE INDEX-opdracht voor één index. Gooit een uitzondering bij een naam die niet veilig is.
     *
     * @param array{table:string, name:string, columns:list<string>} $idx
     */
    public static function ddl(array $idx): string
    {
        foreach (array_merge([$idx['table'], $idx['name']], $idx['columns']) as $id) {
            if (!self::validIdent((string) $id)) {
                throw new \InvalidArgumentException('Ongeldige naam voor een index: ' . $id);
            }
        }
        return 'CREATE INDEX [' . $idx['name'] . '] ON [' . $idx['table'] . '] ([' . implode('], [', $idx['columns']) . '])';
    }

    /**
     * Zet één index aan. Access gebruikt dezelfde foutcode (-1403) voor "index bestaat al" en "tabel niet gevonden", dus de melding bepaalt de uitkomst.
     *
     * @param array{table:string, name:string, columns:list<string>} $idx
     * @return array{status:string, message:string} status: created | exists | missing | error
     */
    public static function create(string $database, array $idx): array
    {
        try {
            $sql = self::ddl($idx);
            Database::getConnection($database)->exec($sql);
            self::forgetIndexes($database);
            return ['status' => 'created', 'message' => 'Aangemaakt'];
        } catch (\Throwable $e) {
            return self::classify($e->getMessage());
        }
    }

    /** De uitkomst op basis van de foutmelding van de driver (los van een database te testen). */
    public static function classify(string $msg): array
    {
        if (stripos($msg, 'bevat al een index') !== false || stripos($msg, 'already has an index') !== false
            || stripos($msg, 'already exists') !== false || stripos($msg, 'duplicate') !== false
            || stripos($msg, 'bestaat al') !== false) {
            return ['status' => 'exists', 'message' => 'Bestaat al'];
        }
        if (stripos($msg, 'invoertabel') !== false || stripos($msg, 'cannot find') !== false
            || stripos($msg, 'input table') !== false || stripos($msg, 'niet vinden') !== false) {
            return ['status' => 'missing', 'message' => 'Tabel niet aanwezig'];
        }
        return ['status' => 'error', 'message' => substr($msg, 0, 160)];
    }

    /**
     * De kolommen van een tabel met hun type in hoofdletters; leeg als de tabel er niet is.
     *
     * @return array<string,string>
     */
    public static function columns(string $database, string $table): array
    {
        $uit = [];
        // Formulieren op een JSON-bestand (database 'json', tabel '_config') en onbekende verbindingen hebben geen tabel om te indexeren.
        if (Database::getDsn($database) === '' || str_starts_with($table, '_')) {
            return [];
        }
        try {
            foreach (SchemaHelper::getColumns($database, $table, true) as $c) {
                $uit[(string) $c['name']] = strtoupper((string) ($c['dataTypeName'] ?? ''));
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $uit;
    }

    public static function tableExists(string $database, string $table): bool
    {
        return self::columns($database, $table) !== [];
    }

    /**
     * Kolommen die een index waard kunnen zijn: verwijzingen naar andere tabellen (fk…), de kolom waarop de lijst van het formulier sorteert en de
     * snelzoekvelden. De sleutelkolom en kolommen waarop Access niet kan indexeren vallen af.
     *
     * @param array<string,string> $kolommen naam => type (zie columns())
     * @param array|null $formDef het formulier uit de JSON-definitie (listQuery, quickSearchFields, idField), of null
     * @return list<array{column:string, reden:string}>
     */
    public static function candidates(array $kolommen, ?array $formDef): array
    {
        $perNaam = [];
        foreach ($kolommen as $naam => $type) {
            $perNaam[strtolower((string) $naam)] = [(string) $naam, $type];
        }
        $idVeld = strtolower((string) ($formDef['idField'] ?? 'id'));
        $uit = [];
        $voeg = static function (string $naam, string $reden) use (&$uit, $perNaam, $idVeld): void {
            $sleutel = strtolower(trim($naam, "[] \t\r\n"));
            if ($sleutel === '' || $sleutel === $idVeld || $sleutel === 'id' || !isset($perNaam[$sleutel]) || isset($uit[$sleutel])) {
                return;
            }
            [$echt, $type] = $perNaam[$sleutel];
            if (!in_array($type, self::INDEXEERBAAR, true) || !self::validIdent($echt)) {
                return;
            }
            $uit[$sleutel] = ['column' => $echt, 'reden' => $reden];
        };
        foreach ($kolommen as $naam => $type) {
            if (preg_match('/^fk[A-Za-z0-9_]*$/i', (string) $naam) === 1) {
                $voeg((string) $naam, 'Verwijzing naar een andere tabel (foreign key)');
            }
        }
        if ($formDef !== null) {
            if (preg_match('/\border\s+by\s+(?:\[?\w+\]?\.)?\[?(\w+)\]?/i', (string) ($formDef['listQuery'] ?? ''), $m) === 1) {
                $voeg($m[1], 'Sorteerkolom van de lijst');
            }
            foreach (preg_split('/[,;]/', (string) ($formDef['quickSearchFields'] ?? '')) ?: [] as $veld) {
                $voeg($veld, 'Snelzoeken');
            }
        }
        return array_slice(array_values($uit), 0, 6);
    }
}
