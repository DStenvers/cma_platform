<?php
/**
 * OudeRepositoryTest: een CMA-repository uit de ASP-tijd omzetten (migraties 2.6.0 tot en met 9.20.0).
 *
 * Run with: php cma/tests/TestRunner.php OudeRepositoryTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/Services/OudeRepository.php';

use Cma\Services\OudeRepository;

class OudeRepositoryTest extends TestCase
{
    private function repository(string $kolommen): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE tblForms ($kolommen)");
        return $pdo;
    }

    public function testNaamkolomInNieuweEnOudeRepository(): void
    {
        $this->assertEquals('FormName', OudeRepository::formNaamKolom($this->repository('ID INTEGER, FormName TEXT')));
        $this->assertEquals('Name', OudeRepository::formNaamKolom($this->repository('ID INTEGER, Name TEXT')));
        $this->assertEquals('FormName', OudeRepository::formNaamKolom($this->repository('ID INTEGER, name TEXT, formname TEXT')));
    }

    public function testZonderNaamkolomEenDuidelijkeFout(): void
    {
        $melding = '';
        try {
            OudeRepository::formNaamKolom($this->repository('ID INTEGER, Titel TEXT'));
        } catch (\RuntimeException $e) {
            $melding = $e->getMessage();
        }
        $this->assertTrue(str_contains($melding, 'FormName of Name'), $melding);
    }

    public function testMenulinksVanDeAsp(): void
    {
        $this->assertEquals(['formName' => 'marketingurl'],
            OudeRepository::menuDoel('contentframe.asp?pageL=url_list.asp&pageR=url_maint.asp?blank=J'));
        $this->assertEquals(['href' => 'reports.php'], OudeRepository::menuDoel('listReports.asp'));
        $this->assertEquals(['href' => 'tools.php'], OudeRepository::menuDoel('listTools.asp target=main'));
        $this->assertEquals(['href' => '/cma_gesprek.php?pageaction=tijden'], OudeRepository::menuDoel('/cma_gesprek.asp?pageaction=tijden'));
    }

    /** Elk formulier waar een oud scherm naar verwijst, bestaat ook. */
    public function testDoelformulierenBestaan(): void
    {
        foreach (['url_list.asp', 'mod_list.asp'] as $scherm) {
            $naam = OudeRepository::menuDoel("contentframe.asp?pageL=$scherm")['formName'] ?? '';
            $this->assertTrue($naam !== '' && is_file(__DIR__ . "/../assets/forms/definitions/$naam.json"), "$scherm -> $naam");
        }
    }

    /** De loper laadt alle migraties in een proces; een script laden vanuit een ander script declareert functies dubbel. */
    public function testGeenMigratieLaadtEenAndere(): void
    {
        foreach (glob(__DIR__ . '/../migrations/*.php') ?: [] as $bestand) {
            $this->assertFalse((bool) preg_match('~(require|include)(_once)?[^;]*/\d+\.\d+\.\d+_~', (string) file_get_contents($bestand)), basename($bestand));
        }
    }

    /** Hetzelfde geldt voor een script dat bij twee versies in migrations.json staat, tenzij het geen functies declareert. */
    public function testScriptMetFunctiesStaatMaarEenKeerInDeReeks(): void
    {
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/../config/migrations.json'), true);
        $gezien = [];
        foreach ($manifest['migrations'] as $migratie) {
            foreach ($migratie['changes'] as $wijziging) {
                $script = $wijziging['script'] ?? null;
                if ($script === null || !preg_match('/^\s*function\s+\w+/m', (string) file_get_contents(__DIR__ . '/../' . $script))) {
                    continue;
                }
                $this->assertFalse(isset($gezien[$script]), "$script bij {$migratie['version']} en " . ($gezien[$script] ?? ''));
                $gezien[$script] = $migratie['version'];
            }
        }
        $this->assertTrue($gezien !== []);
    }

    /** Een migratiescript met alleen een klasse voert zelf niets uit; de loper roept up() aan en geeft de uitkomst door. */
    public function testLoperVoertEenMigratieklasseUit(): void
    {
        $draai = (new \ReflectionClass(\Cma\Services\MigrationService::class))->getMethod('draaiMigratieklasse');
        $draai->setAccessible(true);
        $pad = sys_get_temp_dir() . '/0.0.7_proefklasse_' . getmypid() . '.php';
        $klasse = 'Migration_' . str_replace('.', '_', basename($pad, '.php'));
        file_put_contents($pad, "<?php\nnamespace CmaMigrations;\nclass $klasse { public static function up(): array { return ['success' => true, 'velden' => 3, 'errors' => ['let op']]; } }\n");
        try {
            $uitkomst = $draai->invoke(null, $pad, include $pad);
        } finally {
            unlink($pad);
        }
        $this->assertTrue($uitkomst['success']);
        $this->assertEquals('velden: 3, let op', $uitkomst['message']);
        $this->assertEquals(true, $draai->invoke(null, $pad, true), 'een script dat zelf iets teruggeeft, draait niet nog eens');
        $this->assertEquals(1, $draai->invoke(null, '/x/0.0.8_zonder_klasse.php', 1));
    }

    public function testEnkelvoudVanOudeTitels(): void
    {
        foreach (['Categorien' => 'Categorie', 'Materialen' => 'Materiaal', 'Nieuwsbrieven' => 'Nieuwsbrief', 'Marktplaats' => 'Marktplaats',
            'Toon bij nieuws' => 'Toon bij nieuws', 'Opl.code wijzigen' => 'Opl.code wijzigen', 'Draaiboek wijzigingen' => 'Draaiboek wijziging'] as $meervoud => $enkel) {
            $this->assertEquals($enkel, \App\Library\Str::dutchSingular($meervoud));
        }
    }

    /** 9.3.0: alleen een andere keuzelijst kan een keuzelijst filteren; een kolom die toevallig in beide tabellen staat niet. */
    public function testKeuzelijstfilterAlleenDoorEenAndereKeuzelijst(): void
    {
        require_once dirname(__DIR__) . '/migrations/9.3.0_combo_filter_by_field.php';
        $klasse = new \ReflectionClass('CmaMigrations\\Migration_9_3_0_combo_filter_by_field');
        $cache = $klasse->getProperty('columnCache');
        $cache->setAccessible(true);
        $cache->setValue(null, ['data.blokken' => ['id' => 'ID', 'intro' => 'Intro', 'fkopl' => 'fkOpl'], 'data.opl' => ['id' => 'ID', 'fkopl' => 'fkOpl', 'intro' => 'Intro']]);
        $pad = sys_get_temp_dir() . '/filter_' . getmypid() . '.json';
        file_put_contents($pad, json_encode(['table' => 'opl', 'database' => 'data', 'fields' => [
            ['name' => 'ID', 'type' => 'textbox'], ['name' => 'Intro', 'type' => 'memo'],
            ['name' => 'fkOpl', 'type' => 'combobox', 'sourceTable' => 'opl'],
            ['name' => 'fkBlok', 'type' => 'combobox', 'sourceTable' => 'blokken'],
        ]]));
        $uitkomst = ['filesProcessed' => 0, 'fieldsUpdated' => 0, 'changes' => []];
        $verwerk = $klasse->getMethod('processFile');
        $verwerk->setAccessible(true);
        try {
            $verwerk->invokeArgs(null, [$pad, &$uitkomst]);
            $velden = json_decode(file_get_contents($pad), true)['fields'];
        } finally {
            unlink($pad);
            $cache->setValue(null, []);
        }
        $this->assertEquals('fkOpl', $velden[3]['filterByField'] ?? '');
        $this->assertEquals(1, $uitkomst['fieldsUpdated']);
    }
}
