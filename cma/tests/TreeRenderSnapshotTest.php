<?php
/**
 * TreeRenderSnapshotTest — karakterisatietest (snapshot) voor TreeService::getJsonFormTreeHtml (de boom links in het CMA). De uitvoer (HTML, treeData, de SQL)
 * voor acht scenario's staat vast in tests/fixtures/tree_render/*.json; een refactor moet die byte-voor-byte gelijk laten. Bewust wijzigen? Draai met
 * UPDATE_SNAPSHOTS=1 en bekijk het verschil in git.
 *
 * Run with: php cma/tests/TestRunner.php TreeRenderSnapshotTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
require_once __DIR__ . '/TestHarness.php';
require_once dirname(__DIR__) . '/autoload.php';
require_once dirname(__DIR__) . '/classes/form_constants.php';
require_once dirname(__DIR__) . '/classes/SecurityHelper.php';
require_once dirname(__DIR__) . '/classes/JsonFormLoader.php';
require_once dirname(__DIR__) . '/classes/FormDefinition.php';
require_once dirname(__DIR__) . '/classes/FormDataProvider.php';
require_once dirname(__DIR__) . '/classes/Services/Logger.php';
require_once dirname(__DIR__) . '/classes/Services/PerformanceLogger.php';
require_once dirname(__DIR__) . '/classes/Services/BaseFormService.php';
require_once dirname(__DIR__) . '/classes/Services/ListServiceHelper.php';
require_once dirname(__DIR__) . '/classes/Services/TreeService.php';

use Cma\Services\TreeService;

class TreeRenderSnapshotTest extends TestCase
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

    private function form(string $name, array $extra = []): void
    {
        TestHarness::injectFormDef($name, ['_json' => array_merge([
            'name' => $name, 'title' => 'Producten', 'table' => 'tblProducts', 'idField' => 'ID', 'database' => 'data', 'detailField' => 'naam',
            'groupFields' => [], 'fields' => [
                ['name' => 'naam', 'type' => 'textbox', 'caption' => 'Naam'],
                ['name' => 'categorie', 'type' => 'textbox', 'caption' => 'Categorie'],
                ['name' => 'subcat', 'type' => 'textbox', 'caption' => 'Subcategorie'],
                ['name' => 'parent', 'type' => 'textbox', 'caption' => 'Ouder'],
                ['name' => 'foto', 'type' => 'image', 'caption' => 'Foto', 'path' => 'images/producten'],
            ],
        ], $extra)]);
    }

    private function leg(string $naam, string $form, array $options, array $queue, $active = null): void
    {
        foreach ($queue as $r) {
            $this->conn->enqueueResult($r);
        }
        $result = TreeService::forSite()->getJsonFormTreeHtml($form, $active, $options);
        $sql = array_map(static fn($c) => preg_replace('/\s+/', ' ', (string) ($c['sql'] ?? '')), $this->conn->getCalls());
        $json = json_encode(['result' => $result, 'sql' => $sql], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
        $pad = __DIR__ . '/fixtures/tree_render/' . $naam . '.json';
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
            ['ID' => 1, 'naam' => 'Appel <b>&</b>', 'categorie' => 'Fruit', 'subcat' => 'Rond', 'parent' => null, 'foto' => 'appel.jpg'],
            ['ID' => 2, 'naam' => 'Peer', 'categorie' => 'Fruit', 'subcat' => 'Peervormig', 'parent' => 1, 'foto' => ''],
            ['ID' => 3, 'naam' => 'Wortel', 'categorie' => 'Groente', 'subcat' => 'Wortel', 'parent' => null, 'foto' => 'https://x.cloudfront.net/w.jpg'],
            ['ID' => 4, 'naam' => 'Prei', 'categorie' => 'Groente', 'subcat' => 'Stengel', 'parent' => 3, 'foto' => 'prei.png'],
        ];
    }

    public function testSnapshots(): void
    {
        $this->form('snaptree_plat');
        $this->leg('01_plat', 'snaptree_plat', [], [$this->rijen()]);
        $this->form('snaptree_g1', ['groupFields' => ['categorie']]);
        $this->leg('02_een_niveau', 'snaptree_g1', [], [$this->rijen()]);
        $this->form('snaptree_g2', ['groupFields' => ['categorie', 'subcat']]);
        $this->leg('03_twee_niveaus', 'snaptree_g2', [], [$this->rijen()]);
        $this->form('snaptree_g3', ['groupFields' => ['categorie', 'subcat', 'parent']]);
        $this->leg('04_drie_niveaus', 'snaptree_g3', [], [$this->rijen()]);
        $this->form('snaptree_rec', ['recurseField' => 'parent']);
        $this->leg('05_recursief', 'snaptree_rec', [], [$this->rijen()]);
        $this->form('snaptree_actief', ['groupFields' => ['categorie']]);
        $this->leg('06_actief', 'snaptree_actief', [], [$this->rijen()], 3);
        $this->form('snaptree_zoek', ['groupFields' => ['categorie']]);
        $this->leg('07_zoeken', 'snaptree_zoek', ['search' => 'Pe'], [[$this->rijen()[1]]]);
        $this->form('snaptree_limiet', []);
        $this->leg('08_limiet', 'snaptree_limiet', ['limit' => 2], [$this->rijen()]);
        $this->form('snaptree_leeg', ['groupFields' => ['categorie']]);
        $this->leg('09_leeg', 'snaptree_leeg', [], [[]]);
        $this->assertTrue(true);
    }
}
