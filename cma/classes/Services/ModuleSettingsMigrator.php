<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Database;
use Cma\ConfigLoader;

/**
 * ModuleSettingsMigrator — takes the module settings of the old tables over into data/module_settings.json (migration 9.27.0).
 *
 * Sources, in this order: tblCMAModuleParameters (the table of the retired form "moduleparameters", migration 9.25.0), and when that is
 * missing or empty the legacy tblModuleParameters of the classic CMA. Nothing is deleted: the tables stay, so a site loses no value and can
 * run the migration again. Rules:
 *  - a setting that is already in the JSON file (same module + name, case-insensitive) is never overwritten, so a second run changes nothing;
 *  - a row without a module or a name is skipped and counted;
 *  - rows that repeat a module + name inside the table are all taken over (the old reader took the last one; so does ModuleParameters);
 *  - the memo column (Waarde) is read as the last column of the query, which Access ODBC needs for a memo to come back whole;
 *  - when the JSON file cannot be written (permissions, a file that is not valid JSON) the migration FAILS, with the reason, and the version
 *    is not recorded, so the site can try again after fixing it.
 */
final class ModuleSettingsMigrator
{
    /** The tables to take over from, in order. */
    public const SOURCES = ['tblCMAModuleParameters', 'tblModuleParameters'];

    /** The columns of the old tables, without the memo (Waarde, which is read last). */
    private const COLUMNS = ['ID', 'ModuleNaam', 'Name', 'Caption', 'ParamType', 'PostCaption', 'Sortorder'];

    /**
     * @return array{success:bool,message:string}
     */
    public static function migrate(?\PDO $conn): array
    {
        try {
            [$rows, $source] = self::readRows($conn);
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'De tabel met module-instellingen kon niet worden gelezen: ' . $e->getMessage()];
        }
        if ($rows === []) {
            return ['success' => true, 'message' => 'Niets over te nemen: geen rijen in ' . implode(' of ', self::SOURCES) . ' (geen tabel of leeg)'];
        }

        $config = [];
        if (ConfigLoader::exists(ModuleParameters::CONFIG)) {
            try {
                $config = ConfigLoader::load(ModuleParameters::CONFIG);
            } catch (\Throwable $e) {
                // not overwritten: a file that is no JSON may hold a site's own settings
                return ['success' => false, 'message' => 'data/module_settings.json bestaat maar is geen geldige JSON (' . $e->getMessage()
                    . '); herstel of hernoem dat bestand en voer de migratie opnieuw uit. Er is niets overschreven.'];
            }
        }
        $settings = is_array($config['settings'] ?? null) ? array_values($config['settings']) : [];
        $keys = [];
        $maxId = 0;
        foreach ($settings as $item) {
            if (is_array($item)) {
                $keys[self::key((string) ($item['moduleName'] ?? ''), (string) ($item['name'] ?? ''))] = true;
                $maxId = max($maxId, (int) ($item['id'] ?? 0));
            }
        }

        // an existing setting wins over the row of the table; two rows of the table with the same key both come along on the first run
        $existing = $keys;
        $imported = 0;
        $already = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $module = trim((string) ($row['ModuleNaam'] ?? ''));
            $name = trim((string) ($row['Name'] ?? ''));
            if ($module === '' || $name === '') {
                $skipped++;
                continue;
            }
            if (isset($existing[self::key($module, $name)])) {
                $already++;
                continue;
            }
            $type = strtoupper(trim((string) ($row['ParamType'] ?? '')));
            $settings[] = [
                'id' => ++$maxId,
                'moduleName' => $module,
                'name' => $name,
                'caption' => trim((string) ($row['Caption'] ?? '')) !== '' ? trim((string) $row['Caption']) : $name,
                'paramType' => in_array($type, ['TEKST', 'HTML', 'NUMMER', 'DATUM', 'URL', 'IMG'], true) ? $type : 'TEKST',
                'value' => (string) ($row['Waarde'] ?? ''),
                'postCaption' => trim((string) ($row['PostCaption'] ?? '')),
                'sortorder' => isset($row['Sortorder']) && is_numeric($row['Sortorder']) ? (int) $row['Sortorder'] : 10,
            ];
            $imported++;
        }

        $message = $imported . ' instelling(en) overgenomen uit ' . $source . ($already > 0 ? ", $already bestonden al in module_settings.json" : '')
            . ($skipped > 0 ? ", $skipped overgeslagen (geen module of sleutel)" : '') . '. De tabel blijft staan.';
        if ($imported === 0) {
            return ['success' => true, 'message' => 'Niets nieuws: ' . $message];
        }

        $config['settings'] = $settings;
        if (!ConfigLoader::save(ModuleParameters::CONFIG, $config)) {
            return ['success' => false, 'message' => 'data/module_settings.json kon niet worden geschreven: ' . implode(' ', ConfigLoader::lastErrors())
                . ' Controleer de rechten van de map data/ en voer de migratie opnieuw uit; er is niets verloren, de tabel is niet aangeraakt.'];
        }
        return ['success' => true, 'message' => $message];
    }

    /**
     * The rows of the first source table that has any: ModuleNaam, Name, Caption, ParamType, PostCaption, Sortorder, Waarde.
     *
     * @return array{0:array<int,array<string,mixed>>,1:string} the rows and the table they came from
     */
    private static function readRows(?\PDO $conn): array
    {
        if ($conn === null) {
            return [[], ''];
        }
        foreach (self::SOURCES as $table) {
            if (!Database::tableExistsPDO($conn, $table)) {
                continue;
            }
            $columns = array_values(array_filter(self::COLUMNS, static fn($c) => Database::columnExistsPDO($conn, $table, $c)));
            if (!in_array('ModuleNaam', $columns, true) || !in_array('Name', $columns, true)) {
                continue;   // not the table we know: nothing to take over from here
            }
            $select = array_map(static fn($c) => '[' . $c . ']', $columns);
            if (Database::columnExistsPDO($conn, $table, 'Waarde')) {
                $select[] = '[Waarde]';   // the memo last
            }
            $orderBy = in_array('Sortorder', $columns, true) ? ' ORDER BY [ModuleNaam], [Sortorder]' : ' ORDER BY [ModuleNaam]';
            $rows = Database::fetchAll('SELECT ' . implode(', ', $select) . ' FROM [' . $table . ']' . $orderBy, [], $conn);
            $rows = array_map(static function ($r) {
                $lower = [];
                foreach ((array) $r as $k => $v) {
                    $lower[strtolower((string) $k)] = $v;
                }
                $out = [];
                foreach (array_merge(self::COLUMNS, ['Waarde']) as $c) {
                    $out[$c] = $lower[strtolower($c)] ?? null;
                }
                return $out;
            }, $rows);
            if ($rows !== []) {
                return [$rows, $table];
            }
        }
        return [[], ''];
    }

    private static function key(string $module, string $name): string
    {
        return strtolower(trim($module)) . "\x1f" . strtolower(trim($name));
    }
}
