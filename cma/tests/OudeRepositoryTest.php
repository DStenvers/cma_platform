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
}
