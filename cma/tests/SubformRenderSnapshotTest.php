<?php

declare(strict_types=1);

/**
 * SubformRenderSnapshotTest — karakterisatietest (snapshot) voor SubformService: getSubformTableJson en getSubformTableHtml (de subformulier-lijst in
 * een formulier). De uitvoer (HTML/JSON en de SQL) voor negen scenario's staat vast in tests/fixtures/subform_render/*.json; een refactor moet die
 * byte-voor-byte gelijk laten. Tijdmetingen ('timing') worden weggelaten. Bewust wijzigen? UPDATE_SNAPSHOTS=1 en bekijk het verschil in git.
 *
 * Run with: php cma/tests/TestRunner.php SubformRenderSnapshotTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
require_once __DIR__ . '/TestHarness.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Services\BaseFormService;
use Cma\Services\SubformService;

// De SUBFORM_*-constanten en SubFormGetArray() komen uit bootstrap.inc (die laadt in een test niet mee)
foreach (['SUBFORM_TABLE', 'SUBFORM_ID', 'SUBFORM_CONN', 'SUBFORM_IDFLD', 'SUBFORM_QUERY', 'SUBFORM_NAME', 'SUBFORM_DETAIL', 'SUBFORM_PARENT', 'SUBFORM_SECUSER',
    'SUBFORM_MENUNEW', 'SUBFORM_GROUPFLD', 'SUBFORM_FULLWIDTH', 'SUBFORM_ACTIE', 'SUBFORM_BEHEER', 'SUBFORM_JSONFORM'] as $i => $naam) {
    if (!defined($naam)) {
        define($naam, $i);
    }
}
if (!function_exists('SubFormGetArray')) {
    function SubFormGetArray($formId)
    {
        return $GLOBALS['__test_subforms'][(string) $formId] ?? null;
    }
}

class SubformRenderSnapshotTest extends TestCase
{
    private StubConnection $conn;

    public function setUp(): void
    {
        TestHarness::loginAsAdmin();
        TestHarness::silenceLogger();
        $this->conn = StubConnection::create();
        TestHarness::injectConnection('data', $this->conn);
        TestHarness::setFormDefs([]);
        $GLOBALS['__test_subforms'] = [];
        $_COOKIE = [];
    }

    public function tearDown(): void
    {
        TestHarness::reset();
        TestHarness::setFormDefs([]);
        unset($GLOBALS['__test_subforms']);
        $_COOKIE = [];
    }

    /** Eén subformulier (index 0) onder het hoofdformulier 'snapparent'. @param array<int,mixed> $extra constante => waarde */
    private function subform(array $extra = []): void
    {
        $waarden = [
            \SUBFORM_ID => 0, \SUBFORM_CONN => 'data', \SUBFORM_IDFLD => 'ID', \SUBFORM_QUERY => 'SELECT ID, naam, bedrag FROM tblOrders',
            \SUBFORM_NAME => 'Bestellingen', \SUBFORM_PARENT => 'fkKlant', \SUBFORM_FULLWIDTH => false, \SUBFORM_JSONFORM => '', \SUBFORM_TABLE => 'tblOrders',
            \SUBFORM_DETAIL => 'naam', \SUBFORM_SECUSER => 0, \SUBFORM_MENUNEW => 1, \SUBFORM_GROUPFLD => '', \SUBFORM_ACTIE => '', \SUBFORM_BEHEER => 0,
        ];
        foreach ($extra + $waarden as $const => $w) {
            $arr[$const][0] = $w;
        }
        $GLOBALS['__test_subforms']['snapparent'] = $arr;
    }

    /** @return array<int,array<string,mixed>> */
    private function rijen(): array
    {
        return [
            ['ID' => 1, 'naam' => 'Bestelling <b>A</b>', 'bedrag' => '12.50'],
            ['ID' => 2, 'naam' => 'Bestelling B', 'bedrag' => '3'],
            ['ID' => 3, 'naam' => "O'Brien", 'bedrag' => null],
        ];
    }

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
        try {
            $result = $this->zonderTijd($aanroep());
        } catch (\Throwable $e) {
            $result = ['uitzondering' => get_class($e) . ': ' . $e->getMessage()];
        }
        $sql = array_map(static fn($c) => preg_replace('/\s+/', ' ', (string) ($c['sql'] ?? '')), $this->conn->getCalls());
        $json = json_encode(['result' => $result, 'sql' => $sql], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
        $pad = __DIR__ . '/fixtures/subform_render/' . $naam . '.json';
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
        $this->subform();
        // json: een kolom-sample (de eerste query bepaalt de kolommen) en daarna de rijen
        $this->leg('01_json_basis', fn() => SubformService::forSite()->getSubformTableJson('snapparent', 5, 0), [[$this->rijen()[0]], $this->rijen()]);
        $this->leg('02_json_met_opties', fn() => SubformService::forSite()->getSubformTableJson('snapparent', 5, 0, ['limit' => 2, 'search' => 'B']), [[$this->rijen()[0]], $this->rijen()]);
        $this->leg('03_json_leeg', fn() => SubformService::forSite()->getSubformTableJson('snapparent', 5, 0), [[], []]);
        $this->leg('04_json_onbekend_subformulier', fn() => SubformService::forSite()->getSubformTableJson('snapparent', 5, 3));
        $this->leg('05_json_onbekend_hoofdformulier', fn() => SubformService::forSite()->getSubformTableJson('bestaatniet', 5, 0));
        $this->subform([\SUBFORM_PARENT => '']);
        $this->leg('06_json_zonder_parentfield', fn() => SubformService::forSite()->getSubformTableJson('snapparent', 5, 0));
        $this->subform([\SUBFORM_PARENT => '', \SUBFORM_QUERY => 'SELECT ID, naam FROM tblOrders WHERE fkKlant = [id]']);
        $this->leg('07_json_id_placeholder', fn() => SubformService::forSite()->getSubformTableJson('snapparent', 5, 0), [[$this->rijen()[0]], $this->rijen()]);
        $this->subform();
        $this->leg('08_html_basis', fn() => SubformService::forSite()->getSubformTableHtml('snapparent', 5, 0), [[$this->rijen()[0]], $this->rijen()]);
        $this->leg('09_html_leeg', fn() => SubformService::forSite()->getSubformTableHtml('snapparent', 5, 0), [[], []]);
        $this->assertTrue(true);
    }
}
