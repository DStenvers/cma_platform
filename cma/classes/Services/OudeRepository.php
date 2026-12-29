<?php

declare(strict_types=1);

namespace Cma\Services;

use App\Library\Database;

/**
 * Wat de exportmigraties (2.6.0 tot en met 9.20.0) delen bij het omzetten van een CMA-repository uit de ASP-tijd naar JSON.
 */
class OudeRepository
{
    /** ASP-schermen in tblMenuItems.Href en wat er in het huidige CMA voor in de plaats komt. */
    private const SCHERMEN = [
        'url_list.php'    => ['formName' => 'marketingurl'],
        'mod_list.php'    => ['formName' => 'modulesettings'],
        'listreports.php' => ['href' => 'reports.php'],
        'listtools.php'   => ['href' => 'tools.php'],
    ];

    /**
     * De kolom in tblForms met de naam van het formulier: FormName, of Name in repositories van voor die hernoeming.
     * Access ziet een onbekende kolom als parameter ("Er zijn te weinig parameters"), dus dit moet voor de query bekend zijn.
     */
    public static function formNaamKolom(?\PDO $conn = null): string
    {
        $conn ??= Database::getConnection('rep');
        $st = $conn->query('SELECT * FROM tblForms WHERE 1=0');
        $kolommen = [];
        for ($i = 0; $i < $st->columnCount(); $i++) {
            $kolommen[strtolower((string) ($st->getColumnMeta($i)['name'] ?? ''))] = true;
        }
        $st->closeCursor();
        foreach (['formname' => 'FormName', 'name' => 'Name'] as $klein => $naam) {
            if (isset($kolommen[$klein])) {
                return $naam;
            }
        }
        throw new \RuntimeException('tblForms heeft geen kolom FormName of Name; de formulieren zijn niet te lezen.');
    }

    /**
     * Databasenummer (tblDatabases.ID) naar de naam in databases.json. De uitgeschakelde repository doet niet mee.
     *
     * @return array<int|string, string>
     */
    public static function databaseNamen(): array
    {
        $namen = [];
        foreach (\App\Library\Bootstrap::loadDatabasesConfig() as $db) {
            if (isset($db['id'], $db['name']) && empty($db['deprecated'])) {
                $namen[(string) $db['id']] = (string) $db['name'];
            }
        }
        return $namen;
    }

    /** De naam bij een databasenummer. Onbekend blijft het nummer: dat geeft bij gebruik een duidelijke fout in plaats van de verkeerde database. */
    public static function databaseNaam(int|string|null $nummer): string
    {
        return self::databaseNamen()[(string) $nummer] ?? (string) $nummer;
    }

    /**
     * Een menulink uit de ASP-tijd omzetten: naar een formulier (formName) of naar een adres (href).
     *
     * @return array{formName?: string, href?: string}
     */
    public static function menuDoel(string $href): array
    {
        $href = trim((string) preg_replace('/\s*target=\w+/i', '', $href));
        $href = str_ireplace('.asp', '.php', $href);
        if (stripos($href, 'contentframe.php') !== false && preg_match('/pageL=([^&\s]+)/i', $href, $m)) {
            $href = $m[1];
        }
        return self::SCHERMEN[strtolower($href)] ?? ['href' => $href];
    }

    /**
     * Een siteconfig in data/ zijn nieuwe naam geven (9.16.0, 9.17.0, 9.20.0).
     *
     * Bestaat de nieuwe al, dan wint die en verdwijnt de oude. Behalve als de nieuwe nog de lege plaatshouder van de Installer is
     * (de lijst $lijst is []) en de oude wel inhoud heeft: dan zou de zojuist geexporteerde inhoud verloren gaan.
     *
     * @return string Wat er gebeurd is, voor het migratielogboek.
     */
    public static function hernoemConfig(string $dataDir, string $oud, string $nieuw, string $lijst): string
    {
        $van = $dataDir . '/' . $oud;
        $naar = $dataDir . '/' . $nieuw;
        if (!file_exists($van)) {
            return file_exists($naar)
                ? "  ⊘ Overgeslagen: data/$nieuw bestaat al\n"
                : "  ⊘ Overgeslagen: geen data/$oud aanwezig (niets te hernoemen)\n";
        }
        $vervangt = file_exists($naar) && self::lijst($naar, $lijst) === [] && !empty(self::lijst($van, $lijst));
        if (file_exists($naar) && !$vervangt) {
            unlink($van);
            return "  ⊘ Overgeslagen: data/$nieuw bestaat al\n  Opgeruimd: oude data/$oud verwijderd\n";
        }
        if (!rename($van, $naar)) {
            throw new \RuntimeException("Kan data/$oud niet hernoemen naar data/$nieuw.");
        }
        return "  Hernoemd: data/$oud -> data/$nieuw" . ($vervangt ? ' (in plaats van de lege plaatshouder)' : '') . "\n";
    }

    /** @return array<mixed>|null De lijst in het bestand, of null als die er niet in staat. */
    private static function lijst(string $pad, string $sleutel): ?array
    {
        $inhoud = json_decode((string) file_get_contents($pad), true);
        return is_array($inhoud) && is_array($inhoud[$sleutel] ?? null) ? $inhoud[$sleutel] : null;
    }
}
