<?php

declare(strict_types=1);

/**
 * TableRenderSnapshotTest — karakterisatietest (snapshot) voor TableService (het numerieke-formulierpad): getTableHtml, getTableJson. De uitvoer (HTML/JSON
 * en de SQL) voor negen scenario's staat vast in tests/fixtures/table_render/*.json; een refactor moet die byte-voor-byte gelijk laten. Tijdmetingen
 * ('timing') worden weggelaten: die verschillen per run. Bewust wijzigen? UPDATE_SNAPSHOTS=1 en bekijk het verschil in git.
 *
 * Dit pad was tot de invoering van deze test stuk (Database::getLastConnectionStatus() bestond niet, 'rights' was 'accessLevel'): zie de commit
 * "Latente fatals in de numerieke formulierpaden".
 *
 * Run with: php cma/tests/TestRunner.php TableRenderSnapshotTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
require_once __DIR__ . '/TestHarness.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Services\BaseFormService;
use Cma\Services\TableService;

// GetFormDef() is een globale functie uit bootstrap.inc (die laadt in een test niet mee): hier geeft hij een formulier uit $GLOBALS terug
if (!function_exists('GetFormDef')) {
    function GetFormDef($formId)
    {
        return null;
    }
}

class TableRenderSnapshotTest extends TestCase
{
    private StubConnection $conn;

    public function setUp(): void
    {
        TestHarness::loginAsAdmin();
        TestHarness::silenceLogger();
        $this->conn = StubConnection::create();
        TestHarness::injectConnection('data', $this->conn);
        TestHarness::setFormDefs([]);
        $_COOKIE = [];
    }

    public function tearDown(): void
    {
        TestHarness::reset();
        TestHarness::setFormDefs([]);
        $_COOKIE = [];
    }

    /** Een formulier in de legacy-vorm (kolom-gewijs), zoals JsonFormLoader::load() het maakt. @param array<string,mixed> $extra */
    private function form(int $id, array $extra = []): void
    {
        $json = array_merge([
            'name' => 'snaptable' . $id, 'title' => 'Producten', 'table' => 'tblProducts', 'idField' => 'ID', 'database' => 'data', 'detailField' => 'naam',
            'fields' => [
                ['name' => 'ID', 'type' => 'textbox', 'caption' => 'ID'],
                ['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam'],
                ['name' => 'plaats', 'type' => 'textbox', 'caption' => 'Plaats'],
            ],
        ], $extra);
        $arrRep = [
            '_json' => $json, \Q_FRMIDFLD => [$json['idField']], \Q_SQLTABLENAME => [$json['table']], \Q_FIELDNAME => array_column($json['fields'], 'name'),
            \Q_CONTROLTYPEID => array_fill(0, count($json['fields']), 3), \Q_CAPTION => array_column($json['fields'], 'caption'),
            \Q_ISREQUIRED => array_fill(0, count($json['fields']), 0), \Q_FLDREADONLY => array_fill(0, count($json['fields']), 0),
            \Q_FLDMAXCHARS => array_fill(0, count($json['fields']), 50), \Q_CONTROLID => range(1, count($json['fields'])),
            \Q_FILTERFIELDNAME => [$json['filter']['field'] ?? ''],
        ];
        TestHarness::setFormDefs([$id => $arrRep]);
    }

    /** @return array<string,string> */
    private function rijen(): array
    {
        return [
            ['ID' => 1, 'naam' => 'Appel <b>&</b>', 'plaats' => 'Utrecht'],
            ['ID' => 2, 'naam' => 'Peer', 'plaats' => 'Zwolle'],
            ['ID' => 3, 'naam' => "O'Brien", 'plaats' => null],
        ];
    }

    /** de tijdmetingen eruit: ze verschillen per run */
    private function zonderTijd(mixed $v): mixed
    {
        if (is_array($v)) {
            unset($v['timing'], $v['_timing']);
            return array_map(fn($x) => $this->zonderTijd($x), $v);
        }
        return $v;
    }

    private function leg(string $naam, callable $aanroep, array $queue = []): void
    {
        $this->conn->reset();
        foreach ($queue as $r) {
            $this->conn->enqueueResult($r);
        }
        $result = $this->zonderTijd($aanroep());
        $sql = array_map(static fn($c) => preg_replace('/\s+/', ' ', (string) ($c['sql'] ?? '')), $this->conn->getCalls());
        $json = json_encode(['result' => $result, 'sql' => $sql], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
        $pad = __DIR__ . '/fixtures/table_render/' . $naam . '.json';
        if (getenv('UPDATE_SNAPSHOTS') === '1' || !is_file($pad)) {
            file_put_contents($pad, $json);
            return;
        }
        $verwacht = (string) file_get_contents($pad);
        if ($verwacht !== $json) {
            $actueel = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'snapshot_actueel_' . $naam . '.json';
            file_put_contents($actueel, $json);
            $this->assertTrue(false, "snapshot $naam is veranderd (UPDATE_SNAPSHOTS=1 om bewust bij te werken; de nieuwe uitvoer staat in $actueel)");
        }
    }

    public function testSnapshots(): void
    {
        $this->form(77);
        $this->leg('01_html_basis', fn() => TableService::forSite()->getTableHtml(77, null, []), [$this->rijen()]);
        $this->leg('02_html_actieve_rij', fn() => TableService::forSite()->getTableHtml(77, 2, []), [$this->rijen()]);
        $this->leg('03_html_zoeken', fn() => TableService::forSite()->getTableHtml(77, null, ['search' => 'Pe']), [[$this->rijen()[1]]]);
        $this->leg('04_html_meer_laden', fn() => TableService::forSite()->getTableHtml(77, null, ['lastId' => 1, 'limit' => 2]), [$this->rijen()]);
        $this->leg('05_html_leeg', fn() => TableService::forSite()->getTableHtml(77, null, []), [[]]);
        $this->leg('06_html_onbekend_formulier', fn() => TableService::forSite()->getTableHtml(99999, null, []));
        $this->form(78, ['filter' => ['field' => 'plaats', 'caption' => 'Plaats']]);
        $this->leg('07_html_filter_vereist', fn() => TableService::forSite()->getTableHtml(78, null, []));
        $this->form(77);
        $this->leg('08_json_basis', fn() => TableService::forSite()->getTableJson(77, []), [$this->rijen()]);
        $this->leg('09_json_zoeken_en_limiet', fn() => TableService::forSite()->getTableJson(77, ['search' => 'a', 'limit' => 2]), [$this->rijen()]);
        $this->assertTrue(true);
    }

    public function testDeKolomvoorkeurenWordenGelezenEnBewaard(): void
    {
        $this->form(77);
        $cols = TableService::forSite()->getAvailableColumns(77);
        $this->assertTrue(is_array($cols), 'beschikbare kolommen');
        $this->assertTrue(is_array(TableService::forSite()->getColumnPreferences(77)), 'voorkeuren');
    }
}
