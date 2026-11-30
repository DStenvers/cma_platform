<?php
/**
 * RowRenderSnapshotTest — karakterisatietest (snapshot) voor JsonFormService::getRowHtml (één lijstrij na een opslag). De uitvoer (HTML, displayText, de SQL)
 * voor acht scenario's staat vast in tests/fixtures/row_render/*.json; een refactor moet die byte-voor-byte gelijk laten. Bewust wijzigen? Draai met
 * UPDATE_SNAPSHOTS=1 en bekijk het verschil in git.
 *
 * Run with: php cma/tests/TestRunner.php RowRenderSnapshotTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
require_once __DIR__ . '/TestHarness.php';
require_once dirname(__DIR__) . '/autoload.php';
require_once dirname(__DIR__) . '/classes/form_constants.php';
require_once dirname(__DIR__) . '/classes/SecurityHelper.php';
require_once dirname(__DIR__) . '/classes/JsonFormLoader.php';
require_once dirname(__DIR__) . '/classes/FormDefinition.php';
require_once dirname(__DIR__) . '/classes/Services/Logger.php';
require_once dirname(__DIR__) . '/classes/Services/BaseFormService.php';
require_once dirname(__DIR__) . '/classes/Services/ListServiceHelper.php';
require_once dirname(__DIR__) . '/classes/Services/JsonFormService.php';

use Cma\Services\JsonFormService;

class RowRenderSnapshotTest extends TestCase
{
    private StubConnection $conn;

    public function setUp(): void
    {
        TestHarness::loginAsAdmin();
        TestHarness::silenceLogger();
        $this->conn = StubConnection::create();
        TestHarness::injectConnection('data', $this->conn);
    }

    public function tearDown(): void
    {
        TestHarness::reset();
    }

    private function form(string $name, array $fields, array $extra = []): void
    {
        TestHarness::injectFormDef($name, ['_json' => array_merge([
            'name' => $name, 'title' => 'Snapshot ' . $name, 'table' => 'tblProducts', 'idField' => 'ID', 'database' => 'data', 'fields' => $fields,
        ], $extra)]);
    }

    private function leg(string $naam, string $form, string $id, int $mode, array $columns, array $queue): void
    {
        foreach ($queue as $r) {
            $this->conn->enqueueResult($r);
        }
        $result = JsonFormService::forSite()->getRowHtml($form, $id, $mode, $columns);
        $sql = array_map(static fn($c) => preg_replace('/\s+/', ' ', (string) ($c['sql'] ?? '')), $this->conn->getCalls());
        $json = json_encode(['result' => $result, 'sql' => $sql], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
        $pad = __DIR__ . '/fixtures/row_render/' . $naam . '.json';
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
            ['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam'],
            ['name' => 'prijs', 'type' => 'number', 'caption' => 'Prijs', 'dataType' => '5'],
            ['name' => 'actief', 'type' => 'checkbox', 'caption' => 'Actief'],
            ['name' => 'omschrijving', 'type' => 'memo', 'caption' => 'Omschrijving'],
            ['name' => 'datum', 'type' => 'date', 'caption' => 'Datum', 'dateFormat' => 'dd-mm-yyyy'],
            ['name' => 'status', 'type' => 'radiogroup', 'caption' => 'Status', 'options' => [['value' => 'a', 'text' => 'Actief'], ['value' => 'b', 'label' => 'Beëindigd']]],
        ];
    }

    private function rij(): array
    {
        return [['ID' => 7, 'naam' => 'Appel <i>&</i>', 'prijs' => '1.50', 'actief' => -1, 'omschrijving' => "een\ntwee", 'datum' => '2026-03-04 00:00:00', 'status' => 'b']];
    }

    public function testSnapshots(): void
    {
        $this->form('snaprow_a', $this->velden());
        $this->leg('01_kolommen', 'snaprow_a', '7', 2, ['naam', 'prijs'], [$this->rij()]);
        $this->form('snaprow_b', $this->velden());
        $this->leg('02_alle_typen', 'snaprow_b', '7', 2, ['naam', 'prijs', 'actief', 'omschrijving', 'datum', 'status'], [$this->rij()]);
        $this->form('snaprow_c', $this->velden());
        $this->leg('03_boom', 'snaprow_c', '7', 1, ['naam'], [$this->rij()]);
        $this->form('snaprow_d', $this->velden());
        $this->leg('04_niet_gevonden', 'snaprow_d', '999', 2, ['naam'], [[]]);
        $this->form('snaprow_e', $this->velden());
        $this->leg('05_zonder_kolommen', 'snaprow_e', '7', 2, [], [$this->rij()]);
        $this->form('snaprow_f', $this->velden(), ['detailField' => 'omschrijving']);
        $this->leg('06_detailveld', 'snaprow_f', '7', 2, ['naam', 'omschrijving'], [$this->rij()]);
        $this->form('snaprow_g', $this->velden(), ['listQuery' => 'SELECT ID, naam, prijs FROM tblProducts', 'listColumns' => [['field' => 'naam', 'title' => 'Naam'], ['field' => 'prijs', 'title' => 'Prijs']]]);
        $this->leg('07_listquery', 'snaprow_g', '7', 2, ['naam', 'prijs'], [$this->rij()]);
        $this->form('snaprow_h', [['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam'], ['name' => 'soort', 'type' => 'combobox', 'caption' => 'Soort', 'sourceTable' => 'tblSoort', 'idField' => 'ID', 'displayField' => 'Omschrijving']]);
        if (function_exists('apcu_delete')) {
            @apcu_delete('combo_opts_' . md5('SELECT [ID], [Omschrijving] FROM [tblSoort] ORDER BY [Omschrijving]'));
        }
        $this->leg('08_combo', 'snaprow_h', '7', 2, ['naam', 'soort'], [[['ID' => 7, 'naam' => 'x', 'soort' => 2]], [['ID' => 1, 'Omschrijving' => 'Een'], ['ID' => 2, 'Omschrijving' => 'Twee']]]);
        // 9. geen gevraagde kolommen, wel listColumns in de definitie (de kolomkeuze valt terug op de definitie)
        $this->form('snaprow_i', $this->velden(), ['listColumns' => [['field' => 'naam', 'title' => 'Naam'], ['field' => 'prijs', 'title' => 'Prijs'], ['field' => 'actief', 'title' => 'Actief']]]);
        $this->leg('09_definitiekolommen', 'snaprow_i', '7', 2, [], [$this->rij()]);
        $this->assertTrue(true);
    }
}
