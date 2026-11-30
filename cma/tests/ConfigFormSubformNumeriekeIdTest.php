<?php
/**
 * ConfigFormSubformNumeriekeIdTest — de subformulier-lijst van een JSON-configformulier (menu's met items: _menus -> _menu_items) rendert HTML
 * met het id van elk item. Die id's zijn getallen in menu.json. Onder strict_types gaf htmlspecialchars($recordId) met een int een TypeError:
 * form_api.php?action=subform&form=_menus gaf success:false ("htmlspecialchars(): Argument #1 ($string) must be of type string, int given") en
 * de itemlijst onder een menu bleef leeg (Cypress: config-forms "should load menu items via API").
 *
 * Run with: php cma/tests/TestRunner.php ConfigFormSubformNumeriekeIdTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\ConfigLoader;
use Cma\Services\ConfigFormService;

class ConfigFormSubformNumeriekeIdTest extends TestCase
{
    private string $map = '';

    public function setUp(): void
    {
        $this->map = sys_get_temp_dir() . '/cfgsub-' . bin2hex(random_bytes(6));
        mkdir($this->map, 0755, true);
        ConfigLoader::setConfigPath($this->map);
        file_put_contents(ConfigLoader::getFilePath('menu'), json_encode(['menus' => [
            ['id' => 51, 'name' => 'Inventarisatie', 'items' => [
                ['id' => 1, 'name' => 'Eerste', 'url' => 'a.php', 'visible' => true],
                ['id' => 2, 'name' => 'Tweede', 'url' => 'b.php', 'visible' => false],
            ]],
        ]]));
        ConfigLoader::invalidate();
    }

    public function tearDown(): void
    {
        ConfigLoader::invalidate();
        @unlink(ConfigLoader::getFilePath('menu'));
        @rmdir($this->map);
    }

    public function testDeItemsVanEenMenuMetNumeriekeIdsWordenGerenderd(): void
    {
        $r = ConfigFormService::getSubformListData('_menus', 51, 0);
        $this->assertTrue($r['success'] ?? false, json_encode($r));
        $html = (string) ($r['html'] ?? '');
        $this->assertStringContainsString('data-id="1"', $html);
        $this->assertStringContainsString('data-id="2"', $html);
        $this->assertStringContainsString('Eerste', $html);
    }
}
