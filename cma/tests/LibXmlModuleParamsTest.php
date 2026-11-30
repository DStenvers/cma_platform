<?php

declare(strict_types=1);

/**
 * LibXmlModuleParamsTest — library/lib_xmlsnippets.inc geeft de module-instellingen van een pagina uit data/module_settings.json (het scherm
 * Module-instellingen), en valt pas terug op de klassieke tabel tblModuleParameters als het bestand niets voor die module heeft. De lus die de
 * waarden in de XML zet liep eerst over het aantal kolommen (2) en miste dus alle instellingen na de tweede.
 *
 * Run with: php cma/tests/TestRunner.php LibXmlModuleParamsTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';
require_once dirname(__DIR__, 2) . '/library/lib_xmlsnippets.inc';

use Cma\ConfigLoader;
use Cma\Services\ModuleParameters;

class LibXmlModuleParamsTest extends TestCase
{
    private string $dir = '';

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/libxmlmp-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
        ConfigLoader::setConfigPath($this->dir);
        ModuleParameters::clearCache();
    }

    public function tearDown(): void
    {
        ConfigLoader::setConfigPath(dirname(__DIR__, 2) . '/data');
        ModuleParameters::clearCache();
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function schrijf(array $settings): void
    {
        file_put_contents($this->dir . '/module_settings.json', json_encode(['settings' => $settings], JSON_UNESCAPED_UNICODE));
        ConfigLoader::setConfigPath($this->dir);
        ModuleParameters::clearCache();
    }

    public function testDeInstellingenKomenUitHetJsonBestandKolomgeoriënteerd(): void
    {
        $this->schrijf([
            ['id' => 1, 'moduleName' => 'nieuws', 'name' => 'intro', 'caption' => 'Intro', 'paramType' => 'TEKST', 'value' => 'Welkom', 'sortorder' => 10],
            ['id' => 2, 'moduleName' => 'nieuws', 'name' => 'aantal', 'caption' => 'Aantal', 'paramType' => 'NUMMER', 'value' => '5', 'sortorder' => 20],
            ['id' => 3, 'moduleName' => 'nieuws', 'name' => 'kleur', 'caption' => 'Kleur', 'paramType' => 'TEKST', 'value' => 'blauw', 'sortorder' => 30],
            ['id' => 4, 'moduleName' => 'agenda', 'name' => 'titel', 'caption' => 'Titel', 'paramType' => 'TEKST', 'value' => 'Agenda', 'sortorder' => 10],
        ]);
        $r = lib_XMLModuleParams('nieuws', 'test_params_1');
        $this->assertSame(['intro', 'aantal', 'kleur'], $r[0], 'namen in de volgorde van het scherm, alle drie (niet alleen de eerste twee)');
        $this->assertSame(['Welkom', '5', 'blauw'], $r[1]);
        $this->assertSame([['titel'], ['Agenda']], lib_XMLModuleParams('AGENDA', 'test_params_2'), 'hoofdletters tellen niet mee en een andere module blijft apart');
    }

    public function testDeLusInDeXmlLooptOverAlleInstellingen(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__, 2) . '/library/lib_xmlsnippets.inc');
        $this->assertStringContainsString("count(\$libArrXMLStoreParams[0] ?? [])", $bron, 'de lus telt de instellingen (rijen), niet de kolommen');
        $this->assertStringNotContainsString('count($libArrXMLStoreParams) - 1', $bron);
    }

    public function testDeKlassiekeTabelBlijftDeTerugval(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__, 2) . '/library/lib_xmlsnippets.inc');
        $this->assertStringContainsString("SELECT Name, Waarde FROM tblModuleParameters WHERE ModuleNaam=", $bron);
        $this->assertTrue(strpos($bron, 'ModuleParameters::all($moduleName)') < strpos($bron, 'FROM tblModuleParameters'), 'eerst het JSON-bestand, dan de tabel');
    }
}
