<?php
/**
 * LijstveldenTest — aanvinklijsten en volgordelijsten van een JSON-formulier, tegen een echte (sqlite) database: laden, alleen het verschil
 * opslaan, een niet geladen lijst met rust laten en een mislukte opslag melden.
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/TestHarness.php';
require_once dirname(__DIR__) . '/autoload.php';
require_once dirname(__DIR__) . '/classes/form_constants.php';
require_once dirname(__DIR__) . '/classes/FormDataProvider.php';

use App\Library\Application;
use Cma\FormDataProvider;

class LijstveldenTest extends TestCase
{
    private \PDO $db;

    public function setUp(): void
    {
        TestHarness::loginAsAdmin();
        TestHarness::silenceLogger();
        $this->db = new \PDO('sqlite::memory:');
        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE opl (ID INTEGER PRIMARY KEY, titel TEXT)');
        $this->db->exec('CREATE TABLE cat (ID INTEGER PRIMARY KEY, naam TEXT)');
        $this->db->exec('CREATE TABLE kop (ID INTEGER PRIMARY KEY, fkOpl INTEGER, fkCat INTEGER, SortOrder INTEGER)');
        $this->db->exec("INSERT INTO opl VALUES (7, 'Zeven'), (8, 'Acht')");
        $this->db->exec("INSERT INTO cat VALUES (1, 'Een'), (2, 'Twee'), (3, 'Drie')");
        $this->db->exec('INSERT INTO kop VALUES (10, 7, 1, 5), (11, 7, 2, 6), (12, 8, 1, 7)');
        TestHarness::injectConnection('data', $this->db);
        Application::set('cma_monitoring', '');
        $this->formulier('kop');
    }

    public function tearDown(): void
    {
        TestHarness::reset();
        Application::set('cma_monitoring', '');
    }

    private function formulier(string $koppeltabel): void
    {
        TestHarness::injectFormDef('lijsten', ['_json' => ['name' => 'lijsten', 'title' => 'Lijsten', 'table' => 'opl', 'idField' => 'ID', 'database' => 'data', 'fields' => [
            ['name' => 'titel', 'type' => 'textbox'],
            ['name' => 'cats', 'type' => 'checklist', 'caption' => 'Categorieen', 'sourceTable' => $koppeltabel, 'idField' => 'fkOpl', 'displayField' => 'fkCat',
                'sql' => 'SELECT cat.ID, cat.naam AS DisplayName, (SELECT COUNT(*) FROM kop WHERE kop.fkCat = cat.ID AND kop.fkOpl = [ID]) AS Selected FROM cat ORDER BY cat.ID'],
            ['name' => 'volgorde', 'type' => 'sortlist', 'caption' => 'Volgorde', 'sourceTable' => 'kop', 'idField' => 'ID',
                'sql' => 'SELECT ID, fkCat AS DisplayName FROM kop WHERE fkOpl = [ID] ORDER BY SortOrder'],
        ]]]);
    }

    private function koppelingen(int $opl): string
    {
        return implode(' ', $this->db->query("SELECT ID || ':' || fkCat || ':' || COALESCE(SortOrder, '-') FROM kop WHERE fkOpl = $opl ORDER BY ID")->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function opslaan(array $data): array
    {
        return FormDataProvider::saveJsonFormRecord('lijsten', '7', ['titel' => 'Zeven'] + $data);
    }

    public function testLaden(): void
    {
        $keuzes = FormDataProvider::getJsonFormChecklistOptions('lijsten', 'cats', '7');
        $this->assertTrue($keuzes['success'], $keuzes['error'] ?? '');
        $this->assertEquals('1,2', implode(',', $keuzes['selected']));
        $nieuw = FormDataProvider::getJsonFormChecklistOptions('lijsten', 'cats', '');
        $this->assertEquals(0, count($nieuw['selected']), 'een nieuw record heeft nog geen keuzes');
        $this->assertEquals(3, count($nieuw['options']));
        $record = FormDataProvider::getJsonFormRecordData('lijsten', '7');
        $this->assertTrue($record['success'], $record['error'] ?? '');
        $this->assertEquals('10,11', implode(',', array_column($record['fields']['srtlst_volgorde'], 'id')));
    }

    public function testAlleenHetVerschilWordtOpgeslagen(): void
    {
        $uit = $this->opslaan(['chklst_cats' => '2,3', 'chklstall_cats' => '1,2,3']);
        $this->assertTrue($uit['success'], $uit['error'] ?? '');
        $this->assertEquals('11:2:6 13:3:-', $this->koppelingen(7), 'een blijvende koppeling houdt haar volgorde');
        $this->assertEquals('12:1:7', $this->koppelingen(8), 'een ander record blijft ongemoeid');
        $this->opslaan(['chklst_cats' => '', 'chklstall_cats' => '1,2,3']);
        $this->assertEquals('', $this->koppelingen(7), 'alles uitgevinkt');
    }

    public function testNietGeladenOfNietMeegestuurdVerandertNiets(): void
    {
        foreach ([[], ['chklst_cats' => '', 'chklstall_cats' => ''], ['srtlst_volgorde_info' => '']] as $data) {
            $this->assertTrue($this->opslaan($data)['success']);
            $this->assertEquals('10:1:5 11:2:6', $this->koppelingen(7));
        }
    }

    public function testVolgordeOpslaan(): void
    {
        $uit = $this->opslaan(['srtlst_volgorde_info' => '11,10']);
        $this->assertTrue($uit['success'], $uit['error'] ?? '');
        $this->assertEquals('10:1:1 11:2:0', $this->koppelingen(7));
    }

    public function testAlleenLijstenGewijzigd(): void
    {
        $uit = FormDataProvider::saveJsonFormRecord('lijsten', '7', ['srtlst_volgorde_info' => '11,10']);
        $this->assertTrue($uit['success'], $uit['error'] ?? '');
        $this->assertEquals('10:1:1 11:2:0', $this->koppelingen(7));
        $this->assertEquals(false, FormDataProvider::saveJsonFormRecord('lijsten', '7', ['onbekend' => '1'])['success'], 'niets om op te slaan is geen succes');
    }

    /** Access geeft de som van een vergelijking als tekst: '-1.0' is gekozen, '0.0' en leeg niet. */
    public function testGekozenUitAccess(): void
    {
        $this->db->exec('CREATE TABLE som (ID INTEGER, DisplayName TEXT, Selected TEXT)');
        $this->db->exec("INSERT INTO som VALUES (1, 'a', '-1.0'), (2, 'b', '0.0'), (3, 'c', NULL), (4, 'd', '-2'), (5, 'e', '0')");
        TestHarness::injectFormDef('som', ['_json' => ['name' => 'som', 'table' => 'opl', 'database' => 'data',
            'fields' => [['name' => 'x', 'type' => 'checklist', 'sql' => 'SELECT * FROM som ORDER BY ID']]]]);
        $this->assertEquals('1,4', implode(',', FormDataProvider::getJsonFormChecklistOptions('som', 'x', '7')['selected']));
    }

    public function testMislukteOpslagIsGeenSucces(): void
    {
        foreach (['bestaat_niet', ''] as $tabel) {
            $this->formulier($tabel);
            $uit = $this->opslaan(['chklst_cats' => '1', 'chklstall_cats' => '1,2,3']);
            $this->assertEquals(false, $uit['success']);
        }
    }
}
