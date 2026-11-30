<?php
/**
 * ListRenderSnapshotTest — karakterisatietest (snapshot) voor JsonFormService::getTableHtml, de lijst die een gebruiker bij elk formulier ziet.
 *
 * De methode is groot en procedureel; om hem veilig in kleinere stukken te kunnen delen staat hier de uitvoer (HTML, aantallen, veldlijst,
 * rechten en de SQL die de database kreeg) voor tien scenario's vast in tests/fixtures/list_render/*.json. Een refactor moet die bestanden
 * byte-voor-byte gelijk laten. Een bewuste wijziging van de uitvoer? Draai met UPDATE_SNAPSHOTS=1 en bekijk het verschil in git.
 *
 * Run with: php cma/tests/TestRunner.php ListRenderSnapshotTest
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
require_once dirname(__DIR__) . '/classes/Services/ListServiceHelper.php';
require_once dirname(__DIR__) . '/classes/Services/BaseFormService.php';
require_once dirname(__DIR__) . '/classes/Services/TableService.php';
require_once dirname(__DIR__) . '/classes/Services/JsonFormService.php';
require_once dirname(__DIR__) . '/classes/FormDataProvider.php';

use Cma\Services\JsonFormService;

class ListRenderSnapshotTest extends TestCase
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
        $_COOKIE = [];
    }

    private function form(string $name, array $fields, array $extra = []): void
    {
        TestHarness::injectFormDef($name, ['_json' => array_merge([
            'name' => $name, 'title' => 'Snapshot ' . $name, 'table' => 'tblTest', 'idField' => 'ID', 'database' => 'data', 'fields' => $fields,
        ], $extra)]);
    }

    /** Het scenario draaien en alles wat zichtbaar is vastleggen. */
    private function leg(string $naam, string $form, array $options, array $queue): void
    {
        foreach ($queue as $result) {
            $this->conn->enqueueResult($result);
        }
        $result = JsonFormService::forSite()->getTableHtml($form, null, $options);
        $sql = array_map(static fn($c) => preg_replace('/\s+/', ' ', (string) ($c['sql'] ?? '')), $this->conn->getCalls());
        $json = json_encode(['result' => $result, 'sql' => $sql], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
        $pad = __DIR__ . '/fixtures/list_render/' . $naam . '.json';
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

    private function rijen(): array
    {
        return [
            ['ID' => 1, 'naam' => 'Alice <b>&</b>', 'plaats' => 'Amsterdam', 'actief' => -1, 'datum' => '2026-03-04 00:00:00', 'soort' => 2, 'status' => 'a', 'notitie' => "regel 1\nregel 2"],
            ['ID' => 2, 'naam' => 'Bob', 'plaats' => null, 'actief' => 0, 'datum' => null, 'soort' => 1, 'status' => 'b', 'notitie' => ''],
            ['ID' => 3, 'naam' => 'Carol "c"', 'plaats' => 'Utrecht', 'actief' => 1, 'datum' => '2025-12-31 13:45:00', 'soort' => null, 'status' => 'zzz', 'notitie' => 'x'],
        ];
    }

    private function gemengd(): array
    {
        return [
            ['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam'],
            ['name' => 'plaats', 'type' => 'textbox', 'caption' => 'Plaats'],
            ['name' => 'actief', 'type' => 'checkbox', 'caption' => 'Actief'],
            ['name' => 'datum', 'type' => 'date', 'caption' => 'Datum', 'dateFormat' => 'dd-mm-yyyy'],
            ['name' => 'notitie', 'type' => 'memo', 'caption' => 'Notitie'],
            ['name' => 'status', 'type' => 'radiogroup', 'caption' => 'Status', 'options' => [['value' => 'a', 'text' => 'Actief'], ['value' => 'b', 'label' => 'Beëindigd']]],
            ['name' => 'geheim', 'type' => 'hidden', 'caption' => 'Geheim'],
        ];
    }

    public function testSnapshots(): void
    {
        // 1. twee kolommen, drie rijen
        $this->form('snap_basis', [['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam'], ['name' => 'plaats', 'type' => 'textbox', 'caption' => 'Plaats']]);
        $this->leg('01_basis', 'snap_basis', [], [[['cnt' => 3]], $this->rijen()]);

        // 2. leeg resultaat
        $this->form('snap_leeg', [['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam']]);
        $this->leg('02_leeg', 'snap_leeg', [], [[['cnt' => 0]], []]);

        // 3. gemengde veldtypen, met speciale tekens, null en een datum
        $this->form('snap_gemengd', $this->gemengd());
        $this->leg('03_gemengd', 'snap_gemengd', [], [[['cnt' => 3]], $this->rijen()]);

        // 4. keuzelijst met een bronnentabel (de opties komen uit een tweede query)
        $this->form('snap_combo', [
            ['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam'],
            ['name' => 'soort', 'type' => 'combobox', 'caption' => 'Soort', 'sourceTable' => 'tblSoort', 'idField' => 'ID', 'displayField' => 'Omschrijving'],
        ]);
        if (function_exists('apcu_delete')) {
            @apcu_delete('combo_opts_' . md5('SELECT [ID], [Omschrijving] FROM [tblSoort] ORDER BY [Omschrijving]'));
        }
        $this->leg('04_combo', 'snap_combo', [], [[['cnt' => 3]], $this->rijen(), [['ID' => 1, 'Omschrijving' => 'Een'], ['ID' => 2, 'Omschrijving' => 'Twee']]]);

        // 5. zoeken
        $this->form('snap_zoek', $this->gemengd());
        $this->leg('05_zoek', 'snap_zoek', ['search' => 'Ali'], [[['cnt' => 1]], [$this->rijen()[0]]]);

        // 6. meer laden (lastId): geen telling, alleen rijen
        $this->form('snap_meer', $this->gemengd());
        $this->leg('06_meer', 'snap_meer', ['lastId' => 1], [array_slice($this->rijen(), 1)]);

        // 7. eigen listQuery met kolommen
        $this->form('snap_query', [['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam']], [
            'listQuery' => 'SELECT ID, naam, plaats FROM tblTest WHERE actief = True ORDER BY naam',
            'listColumns' => [['field' => 'naam', 'title' => 'Naam'], ['field' => 'plaats', 'title' => 'Woonplaats', 'width' => 120]],
        ]);
        $this->leg('07_listquery', 'snap_query', [], [[['cnt' => 3]], $this->rijen()]);

        // 8. gekozen kolommen en aflopende volgorde
        $this->form('snap_kolommen', $this->gemengd(), ['orderDirection' => 'DESC']);
        $this->leg('08_kolommen', 'snap_kolommen', ['columns' => ['naam', 'datum']], [[['cnt' => 3]], $this->rijen()]);

        // 9. paginering: limiet 2 bij 3 rijen (hasMore)
        $this->form('snap_pagina', $this->gemengd());
        $this->leg('09_pagina', 'snap_pagina', ['limit' => 2], [[['cnt' => 3]], $this->rijen()]);

        // 10. filters
        $this->form('snap_filter', $this->gemengd());
        $this->leg('10_filter', 'snap_filter', ['filters' => ['plaats' => ['Utrecht']]], [[['cnt' => 1]], [$this->rijen()[2]]]);

        $this->assertTrue(true);
    }
}
