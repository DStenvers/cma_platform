<?php
/**
 * SaveRecordSnapshotTest — karakterisatietest (snapshot) voor FormDataProvider::saveJsonFormRecord (opslaan van een record). Per scenario staan het antwoord en
 * de SQL die de database kreeg vast in tests/fixtures/save_record/*.json; een refactor moet die byte-voor-byte gelijk laten. Bewust wijzigen? Draai met
 * UPDATE_SNAPSHOTS=1 en bekijk het verschil in git.
 *
 * Run with: php cma/tests/TestRunner.php SaveRecordSnapshotTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
require_once __DIR__ . '/TestHarness.php';
require_once dirname(__DIR__) . '/autoload.php';
require_once dirname(__DIR__) . '/classes/form_constants.php';
require_once dirname(__DIR__) . '/classes/FormDataProvider.php';
require_once dirname(__DIR__) . '/classes/JsonFormLoader.php';
require_once dirname(__DIR__) . '/classes/FormDefinition.php';
require_once dirname(__DIR__) . '/classes/SecurityHelper.php';
require_once dirname(__DIR__) . '/classes/Services/Logger.php';
require_once dirname(__DIR__) . '/classes/Services/BaseFormService.php';
require_once dirname(__DIR__) . '/classes/Services/RecordService.php';

use App\Library\Application;
use Cma\FormDataProvider;

class SaveRecordSnapshotTest extends TestCase
{
    private StubConnection $conn;

    public function setUp(): void
    {
        TestHarness::loginAsAdmin();
        TestHarness::silenceLogger();
        $this->conn = StubConnection::create();
        TestHarness::injectConnection('data', $this->conn);
        Application::set('cma_monitoring', '');
    }

    public function tearDown(): void
    {
        TestHarness::reset();
        Application::set('cma_monitoring', '');
    }

    private function form(string $name, array $fields, array $extra = []): void
    {
        TestHarness::injectFormDef($name, ['_json' => array_merge([
            'name' => $name, 'title' => 'Snapshot', 'table' => 'tblTest', 'idField' => 'ID', 'database' => 'data', 'fields' => $fields,
        ], $extra)]);
    }

    private function leg(string $naam, string $form, ?string $id, array $data, array $queue, array $changelog = []): void
    {
        // elk scenario een verse verbinding: een rij die over is uit het vorige scenario mag dit niet beïnvloeden
        $this->conn = StubConnection::create();
        TestHarness::injectConnection('data', $this->conn);
        // de gemelde waarschuwingen van eerdere tests (statisch in ErrorHandler) horen niet in dit antwoord
        $rep = new \ReflectionProperty(\App\Library\ErrorHandler::class, 'reported');
        $rep->setAccessible(true);
        $rep->setValue(null, []);
        foreach ($queue as $r) {
            $this->conn->enqueueResult($r);
        }
        try {
            $result = FormDataProvider::saveJsonFormRecord($form, $id, $data, $changelog);
        } catch (\Throwable $e) {
            $result = ['EXCEPTION' => get_class($e) . ': ' . $e->getMessage()];
        }
        $sql = array_map(static fn($c) => preg_replace('/\s+/', ' ', (string) ($c['sql'] ?? '')), $this->conn->getCalls());
        $json = json_encode(['result' => $result, 'sql' => $sql], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
        $json = preg_replace('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', 'DATUMTIJD', $json);
        // de datum van vandaag (laatst gewijzigd) in alle schrijfwijzen die de SQL gebruikt
        $json = str_replace([date('Y-m-d'), date('m/d/Y'), date('d-m-Y'), \App\Library\Date::displayDate(time())], 'VANDAAG', $json);
        $pad = __DIR__ . '/fixtures/save_record/' . $naam . '.json';
        if (getenv('UPDATE_SNAPSHOTS') === '1' || !is_file($pad)) {
            file_put_contents($pad, $json);
            return;
        }
        $verwacht = (string) file_get_contents($pad);
        if ($verwacht !== $json) {
            $actueel = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'snapshot_actueel_' . $naam . '.json';
            file_put_contents($actueel, $json);   // om te vergelijken: diff <snapshot> <dit bestand>
            $this->assertTrue(false, "snapshot $naam is veranderd (UPDATE_SNAPSHOTS=1 om bewust bij te werken; de nieuwe uitvoer staat in $actueel)");
        }
    }

    private function velden(): array
    {
        return [
            ['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam', 'required' => true],
            ['name' => 'prijs', 'type' => 'number', 'caption' => 'Prijs', 'dataType' => '5'],
            ['name' => 'actief', 'type' => 'checkbox', 'caption' => 'Actief'],
            ['name' => 'datum', 'type' => 'date', 'caption' => 'Datum', 'dateFormat' => 'dd-mm-yyyy'],
            ['name' => 'notitie', 'type' => 'memo', 'caption' => 'Notitie'],
        ];
    }

    public function testSnapshots(): void
    {
        $oud = ['ID' => '1', 'naam' => 'Alice', 'prijs' => '1.5', 'actief' => 0, 'datum' => '2026-01-02 00:00:00', 'notitie' => 'oud'];
        $this->form('snapsave_a', $this->velden());
        $this->leg('01_wijzigen', 'snapsave_a', '1', ['naam' => 'Bob'], [[$oud], [], [['cnt' => 1]]]);
        $this->form('snapsave_b', $this->velden());
        $this->leg('02_gemengde_waarden', 'snapsave_b', '1', ['naam' => "O'Brien \"x\"", 'prijs' => '12,50', 'actief' => '1', 'datum' => '15-03-2026', 'notitie' => "a\nb"], [[$oud], [], [['cnt' => 1]]]);
        $this->form('snapsave_c', $this->velden());
        $this->leg('03_leeg_en_null', 'snapsave_c', '1', ['naam' => 'Bob', 'prijs' => '', 'actief' => '', 'datum' => '', 'notitie' => null], [[$oud], [], [['cnt' => 1]]]);
        $this->form('snapsave_d', $this->velden());
        $this->leg('04_verplicht_ontbreekt', 'snapsave_d', '1', ['naam' => '', 'prijs' => '3'], [[$oud]]);
        $this->form('snapsave_e', $this->velden());
        $this->leg('05_nieuw', 'snapsave_e', null, ['naam' => 'Nieuw', 'prijs' => '9.99', 'actief' => '1'], [[], [['ID' => 55]], [['cnt' => 1]]]);
        $this->form('snapsave_f', $this->velden());
        $this->leg('06_onbekend_veld_en_changelog', 'snapsave_f', '1', ['naam' => 'Bob', 'bestaatniet' => 'x'], [[$oud], [], [['cnt' => 1]]], ['naam' => ['old' => 'Alice', 'new' => 'Bob']]);
        $this->form('snapsave_g', $this->velden());
        $this->leg('07_geen_wijziging', 'snapsave_g', '1', ['naam' => 'Alice'], [[$oud], [], [['cnt' => 1]]]);
        $this->form('snapsave_h', $this->velden());
        $this->leg('08_record_ontbreekt', 'snapsave_h', '999', ['naam' => 'Bob'], [[]]);
        // 9. met "laatst gewijzigd" (storeLastModified): de wijzigingsdatum en -gebruiker worden mee opgeslagen
        $this->form('snapsave_i', $this->velden(), ['storeLastModified' => true]);
        $this->leg('09_laatst_gewijzigd', 'snapsave_i', '1', ['naam' => 'Bob'], [[$oud], [], [['cnt' => 1]]]);
        $this->assertTrue(true);
    }
}
