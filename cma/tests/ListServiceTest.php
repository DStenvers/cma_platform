<?php

declare(strict_types=1);

/**
 * ListServiceTest — Cma\Services\ListService: de ingang voor lijsten.
 *  - de klasse is een dunne wikkel om TreeService, TableService, SubformService en JsonFormService: voor elke methode controleert
 *    een test dat ListService dezelfde uitkomst geeft als de service erachter (ook als die een uitzondering gooit), zodat de wikkel dun blijft.
 *
 * Run with: php cma/tests/TestRunner.php ListServiceTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
require_once __DIR__ . '/TestHarness.php';
require_once dirname(__DIR__) . '/autoload.php';
require_once dirname(__DIR__) . '/classes/form_constants.php';

use Cma\ListMode;
use Cma\Services\BaseFormService;
use Cma\Services\ListService;
use Cma\Services\SubformService;
use Cma\Services\TableService;
use Cma\Services\TreeService;
use Cma\Services\JsonFormService;

// GetFormDef() is een globale functie uit bootstrap.inc (de laadt in een test niet mee); een onbekend formulier geeft null
if (!function_exists('GetFormDef')) {
    function GetFormDef($formId)
    {
        return null;
    }
}

class ListServiceTest extends TestCase
{
    private StubConnection $conn;

    public function setUp(): void
    {
        TestHarness::loginAsAdmin();
        TestHarness::silenceLogger();
        $this->conn = StubConnection::create();
        TestHarness::injectConnection('data', $this->conn);
        TestHarness::setFormDefs([]);
    }

    public function tearDown(): void
    {
        TestHarness::reset();
        TestHarness::setFormDefs([]);
        $_COOKIE = [];
    }

    // ---------------------------------------------------------------- de wikkel is dun

    /** De uitkomst (of de uitzondering) van een aanroep, zodat twee aanroepen vergeleken kunnen worden. */
    private function uitkomst(callable $f): array
    {
        try {
            return ['ok', $f()];
        } catch (\Throwable $e) {
            return ['fout', get_class($e), $e->getMessage()];
        }
    }

    public function testDeWikkelmethodesGevenDezelfdeUitkomstAlsDeServiceErachter(): void
    {
        $onbekend = 987654;
        $naam = 'bestaat_niet_' . $onbekend;
        $gevallen = [
            'getJsonFormTreeHtml' => [fn() => ListService::forSite()->getJsonFormTreeHtml($naam), fn() => TreeService::forSite()->getJsonFormTreeHtml($naam, null, [])],
            'getColumnPreferences' => [fn() => ListService::forSite()->getColumnPreferences($onbekend), fn() => TableService::forSite()->getColumnPreferences($onbekend)],
            'getSubformTableJson' => [fn() => ListService::forSite()->getSubformTableJson($onbekend, 1, 0), fn() => SubformService::forSite()->getSubformTableJson($onbekend, 1, 0, [])],
            'getSubformTableHtml' => [fn() => ListService::forSite()->getSubformTableHtml($onbekend, 1, 0), fn() => SubformService::forSite()->getSubformTableHtml($onbekend, 1, 0)],
            'getJsonFormTableHtml' => [fn() => ListService::forSite()->getJsonFormTableHtml($naam), fn() => JsonFormService::forSite()->getTableHtml($naam, null, [])],
            'getJsonFormRowHtml' => [fn() => ListService::forSite()->getJsonFormRowHtml($naam, '1'), fn() => JsonFormService::forSite()->getRowHtml($naam, '1', 2, [])],
            'getJsonFormAvailableColumns' => [fn() => ListService::forSite()->getJsonFormAvailableColumns($naam), fn() => JsonFormService::forSite()->getAvailableColumns($naam)],
        ];
        foreach ($gevallen as $naamMethode => [$via, $direct]) {
            $a = $this->uitkomst($via);
            $b = $this->uitkomst($direct);
            $this->assertSame(json_encode($b), json_encode($a), $naamMethode . ': ListService geeft dezelfde uitkomst als de service erachter');
        }
    }

    public function testDeWikkelGeeftDeParametersDoor(): void
    {
        // een bestaand JSON-formulier met een rij: de wikkel en de service geven dezelfde HTML
        $json = ['name' => 'wikkel', 'title' => 'Wikkel', 'table' => 'tblTest', 'idField' => 'ID', 'database' => 'data', 'fields' => [
            ['name' => 'ID', 'type' => 'textbox', 'caption' => 'ID'], ['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam'],
        ]];
        TestHarness::injectFormDef('wikkel', ['_json' => $json]);
        $this->conn->enqueueResult([['ID' => 5, 'naam' => 'Vijf']]);
        $via = ListService::forSite()->getJsonFormRowHtml('wikkel', '5', 1, []);
        $this->conn->enqueueResult([['ID' => 5, 'naam' => 'Vijf']]);
        $direct = JsonFormService::forSite()->getRowHtml('wikkel', '5', 1, []);
        $this->assertSame(json_encode($direct), json_encode($via));
    }
}
