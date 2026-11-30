<?php

declare(strict_types=1);

/**
 * ListServiceTest — Cma\Services\ListService: de ingang voor lijsten.
 *  - getListData(): rechten, onbekend formulier, de zoekmodus (geen query zolang er niet is gezocht), sorteren (alleen op bekende velden),
 *    zoeken en filters, de limiet (TOP/LIMIT), de rij-vorm en de cache;
 *  - de rest van de klasse is een dunne wikkel om TreeService, TableService, SubformService en JsonFormService: voor elke methode controleert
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

    /** Een formulier met nummer $id in de formulierencache van de services, in de vorm die de JSON-loader maakt. @param array<string,mixed> $json */
    private function form(int $id, array $json, array $legacy = []): void
    {
        $json += ['name' => 'f' . $id, 'title' => 'Form ' . $id, 'table' => 'tblTest', 'idField' => 'ID', 'database' => 'data', 'fields' => [
            ['name' => 'ID', 'type' => 'textbox', 'caption' => 'ID'],
            ['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam'],
            ['name' => 'plaats', 'type' => 'textbox', 'caption' => 'Plaats'],
        ]];
        $arrRep = [
            '_json' => $json,
            \Q_FRMIDFLD => [$json['idField']],
            \Q_SQLTABLENAME => [$json['table']],
            \Q_FIELDNAME => array_column($json['fields'], 'name'),
            'FilterFieldName' => [$json['filter']['field'] ?? ''],
        ] + $legacy;
        TestHarness::setFormDefs([$id => $arrRep]);
    }

    public function testEenOnbekendFormulierGeeftEenFoutAntwoord(): void
    {
        $r = ListService::forSite()->getListData(98765);
        $this->assertFalse($r['success']);
        $this->assertTrue(is_string($r['error']) && $r['error'] !== '');
    }

    public function testDeUitkomstVanEenLijst(): void
    {
        $this->form(77, ['listQuery' => 'SELECT ID, naam, plaats FROM tblTest']);
        $this->conn->enqueueResult([['ID' => 1, 'naam' => 'Alice', 'plaats' => 'A'], ['ID' => 2, 'naam' => 'Bob', 'plaats' => null]]);
        $r = ListService::forSite()->getListData(77, ['limit' => 50]);
        $this->assertTrue($r['success'], (string) ($r['error'] ?? ''));
        $this->assertSame(2, $r['total']);
        $this->assertSame(['ID' => 1, 'naam' => 'Alice', 'plaats' => 'A', '_id' => 1], $r['items'][0], '_id is altijd het id-veld');
        $this->assertSame(['ID' => 2, 'naam' => 'Bob', 'plaats' => null, '_id' => 2], $r['items'][1]);
        $this->assertSame(1, $r['listMode']['displayMode'], 'standaard de boomweergave');
        $this->assertSame(ListMode::FILTER_NONE, $r['listMode']['filterMode']);
        $this->assertFalse($r['listMode']['showSearchForm']);
    }

    public function testDeWeergavemodusIsBoomTenzijTabelWordtGevraagd(): void
    {
        $this->form(77, ['listQuery' => 'SELECT ID FROM tblTest']);
        foreach ([[[], ListMode::DISPLAY_TREE], [['displayMode' => 1], ListMode::DISPLAY_TREE], [['displayMode' => 2], ListMode::DISPLAY_TABLE], [['displayMode' => 99], ListMode::DISPLAY_TREE]] as [$opties, $verwacht]) {
            $this->conn->enqueueResult([]);
            $r = ListService::forSite()->getListData(77, $opties);
            $this->assertSame($verwacht, $r['listMode']['displayMode'], json_encode($opties));
        }
    }

    public function testSorterenKanAlleenOpBekendeVeldenEnRichtingIsAscOfDesc(): void
    {
        $this->form(77, ['listQuery' => 'SELECT ID, naam FROM tblTest ORDER BY ID']);
        $this->conn->enqueueResult([]);
        $r = ListService::forSite()->getListData(77, ['sortColumn' => 'naam', 'sortDir' => 'desc']);
        $this->assertSame('naam', $r['_debug']['sortColumn']);
        $this->assertSame('DESC', $r['_debug']['sortDir']);
        $this->assertStringContainsString('ORDER BY [naam] DESC', $r['_debug']['sqlAfterSort']);
        $this->assertStringNotContainsString('ORDER BY ID', $r['_debug']['sqlAfterSort'], 'de oude ORDER BY wordt vervangen');

        $this->conn->enqueueResult([]);
        $r = ListService::forSite()->getListData(77, ['sortColumn' => 'naam; DROP TABLE x', 'sortDir' => 'sideways']);
        $this->assertSame('', $r['_debug']['sortColumn'], 'een onbekende kolom wordt genegeerd (geen SQL-injectie)');
        $this->assertSame('ASC', $r['_debug']['sortDir'], 'een onbekende richting is ASC');
        $this->assertStringNotContainsString('DROP', $r['_debug']['finalSql']);
        $this->assertStringContainsString('ORDER BY ID', $r['_debug']['finalSql'], 'zonder geldige sortering blijft de eigen ORDER BY');
    }

    public function testDeLimietKomtInDeSql(): void
    {
        $this->form(77, ['listQuery' => 'SELECT ID FROM tblTest']);
        $this->conn->enqueueResult([]);
        $r = ListService::forSite()->getListData(77, ['limit' => 25]);
        $this->assertTrue(stripos($r['_debug']['finalSql'], 'TOP 25') !== false || stripos($r['_debug']['finalSql'], 'LIMIT 25') !== false, $r['_debug']['finalSql']);
        $this->conn->enqueueResult([]);
        $r = ListService::forSite()->getListData(77, ['limit' => 3]);
        $this->assertTrue(stripos($r['_debug']['finalSql'], 'TOP 3') !== false || stripos($r['_debug']['finalSql'], 'LIMIT 3') !== false);
    }

    public function testEenZoektermDoorzoektDeSnelzoekvelden(): void
    {
        $this->form(77, ['listQuery' => 'SELECT ID, naam, plaats FROM tblTest'], ['quickfilterfields' => ['naam,plaats']]);
        $this->conn->enqueueResult([['ID' => 1, 'naam' => 'Alice', 'plaats' => 'A']]);
        $r = ListService::forSite()->getListData(77, ['search' => "O'Brien"]);
        $this->assertTrue($r['success'], (string) ($r['error'] ?? ''));
        $sql = $r['_debug']['finalSql'];
        $this->assertStringContainsString('LIKE', $sql);
        $this->assertStringContainsString("%O' & chr(39) & 'Brien%", $sql, 'een enkele quote in de zoekterm wordt chr(39): geen SQL-injectie');
        $this->assertStringContainsString('naam', $sql);
        $this->assertStringContainsString('plaats', $sql);
        $this->assertFalse($r['listMode']['showSearchForm'], 'met een zoekterm geen zoekformulier');
    }

    public function testEenForceerdFilterVraagtEerstOmEenZoekterm(): void
    {
        $this->form(77, ['listQuery' => 'SELECT ID FROM tblTest', 'filter' => ['field' => 'plaats']]);
        $r = ListService::forSite()->getListData(77);
        $this->assertTrue($r['success']);
        $this->assertSame([], $r['items']);
        $this->assertSame(0, $r['total']);
        $this->assertTrue($r['listMode']['showSearchForm'], 'zonder zoekterm of filterwaarde: alleen het zoekformulier');
        $this->assertSame('plaats', $r['listMode']['filterFieldName']);
        $this->assertSame(ListMode::FILTER_REPOSITORY_FORCED, $r['listMode']['filterMode']);
        $this->assertSame([], $this->conn->getCalls(), 'er is geen query uitgevoerd');
    }

    public function testEenFilterwaardeOfZoektermLaatDeQueryWelLopen(): void
    {
        $this->form(77, ['listQuery' => 'SELECT ID, plaats FROM tblTest', 'filter' => ['field' => 'plaats']]);
        $this->conn->enqueueResult([['ID' => 1, 'plaats' => 'Utrecht']]);
        $r = ListService::forSite()->getListData(77, ['filters' => ['plaats' => 'Utrecht']]);
        $this->assertSame(1, $r['total']);
        $this->assertFalse($r['listMode']['showSearchForm']);
    }

    public function testDeGebruikerKanZelfOmHetZoekformulierVragen(): void
    {
        $this->form(77, ['listQuery' => 'SELECT ID FROM tblTest']);
        $r = ListService::forSite()->getListData(77, ['userRequestedSearch' => true]);
        $this->assertTrue($r['listMode']['showSearchForm']);
        $this->assertSame(ListMode::FILTER_USER_REQUESTED, $r['listMode']['filterMode']);
        $this->assertSame([], $r['items']);
    }

    public function testEenFormulierZonderListQueryEnZonderTabelHeeftGeenLijst(): void
    {
        $this->form(77, ['table' => '', 'idField' => '']);
        $r = ListService::forSite()->getListData(77);
        $this->assertFalse($r['success']);
        $this->assertSame('Geen lijst query beschikbaar', $r['error']);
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
            'getTreeHtml' => [fn() => ListService::forSite()->getTreeHtml($onbekend, null, []), fn() => TreeService::forSite()->getTreeHtml($onbekend, null, [])],
            'getJsonFormTreeHtml' => [fn() => ListService::forSite()->getJsonFormTreeHtml($naam), fn() => TreeService::forSite()->getJsonFormTreeHtml($naam, null, [])],
            'getTableHtml' => [fn() => ListService::forSite()->getTableHtml($onbekend), fn() => TableService::forSite()->getTableHtml($onbekend, null, [])],
            'getTableJson' => [fn() => ListService::forSite()->getTableJson($onbekend), fn() => TableService::forSite()->getTableJson($onbekend, [])],
            'getColumnPreferences' => [fn() => ListService::forSite()->getColumnPreferences($onbekend), fn() => TableService::forSite()->getColumnPreferences($onbekend)],
            'getAvailableColumns' => [fn() => ListService::forSite()->getAvailableColumns($onbekend), fn() => TableService::forSite()->getAvailableColumns($onbekend)],
            'getSubformData' => [fn() => ListService::forSite()->getSubformData($onbekend, 1, 0), fn() => SubformService::forSite()->getSubformData($onbekend, 1, 0)],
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
