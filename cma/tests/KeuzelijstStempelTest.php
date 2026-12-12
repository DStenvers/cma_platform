<?php
/**
 * Cma\KeuzelijstStempel: de browser bewaart keuzelijsten (cmaComboCache, localStorage) en gebruikt ze alleen zolang de stempel
 * op de pagina gelijk is. De stempel verandert bij elke opslag en verwijdering via de CMA en bij "Cache legen".
 *
 *   php cma/tests/TestRunner.php KeuzelijstStempelTest
 */
require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/KeuzelijstStempel.php';

use Cma\KeuzelijstStempel;

class KeuzelijstStempelTest extends TestCase
{
    private string $map = '';

    public function setUp(): void
    {
        $this->map = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_stempel_' . getmypid() . '_' . mt_rand();
        KeuzelijstStempel::useMap($this->map);
    }

    public function tearDown(): void
    {
        KeuzelijstStempel::useMap(null);
        @unlink($this->map . '/' . KeuzelijstStempel::BESTAND);
        @unlink($this->map . '/asset_version');
        @rmdir($this->map);
    }

    public function testStempelBlijftGelijkZonderWijziging(): void
    {
        $a = KeuzelijstStempel::huidige();
        $this->assertSame(12, strlen($a));
        $this->assertSame($a, KeuzelijstStempel::huidige());
    }

    public function testOpslaanVerandertDeStempel(): void
    {
        $voor = KeuzelijstStempel::huidige();
        KeuzelijstStempel::verhoog();
        $na = KeuzelijstStempel::huidige();
        $this->assertTrue($voor !== $na, 'na verhoog() een andere stempel');
        $this->assertTrue(is_file($this->map . '/' . KeuzelijstStempel::BESTAND), 'de map wordt zo nodig gemaakt');
        usleep(2000);
        KeuzelijstStempel::verhoog();
        $this->assertTrue($na !== KeuzelijstStempel::huidige(), 'elke opslag telt');
    }

    public function testCacheLegenVerandertDeStempel(): void
    {
        KeuzelijstStempel::verhoog();
        $voor = KeuzelijstStempel::huidige();
        file_put_contents($this->map . '/asset_version', date('YmdHis'));
        $this->assertTrue($voor !== KeuzelijstStempel::huidige(), 'het Cache legen-getal telt mee');
    }

    public function testFormPhpZetDeStempelOpDeFormLayout(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/form.php');
        $this->assertStringContainsString("data-keuzelijst-stempel=\"' . htmlspecialchars(\\Cma\\KeuzelijstStempel::huidige(), ENT_QUOTES)", $src);
    }

    public function testElkeGeslaagdeOpslagEnVerwijderingVerhoogtDeStempel(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/classes/FormDataProvider.php');
        $this->assertSame(substr_count($src, 'self::logMonitoring('), substr_count($src, '\\Cma\\KeuzelijstStempel::verhoog();'),
            'naast elke logMonitoring (opslaan en verwijderen, ook JSON-configformulieren) een verhoog()');
    }

    public function testRecordafhankelijkeOptiesKomenMetPerRecord(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/classes/FormDataProvider.php');
        $this->assertTrue((bool) preg_match('/\$perRecord = true;\s*\$ctxRecordId/', $src), 'SQL met [ID]: per_record');
        $this->assertStringContainsString("\$result['per_record'] = true;", $src);
        $api = (string) file_get_contents(dirname(__DIR__) . '/form_api.php');
        $blok = substr($api, (int) strpos($api, "addDebug('case:combos');"), 1500);
        $this->assertStringContainsString("['_recordId' => Request::queryId('ID')]", $blok, 'action=combos geeft het record mee');
    }
}
