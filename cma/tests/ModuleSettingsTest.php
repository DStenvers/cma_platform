<?php

declare(strict_types=1);

/**
 * ModuleSettingsTest — module-instellingen staan in data/module_settings.json (scherm "Module-instellingen", formulier modulesettings):
 *  - ModuleParameters::get()/all() lezen uit het bestand: hoofdletters, volgorde, dubbele namen (de laatste telt), ontbrekend bestand, cache;
 *  - een opslag via ConfigLoader/ConfigFormService maakt de cache direct leeg en laat andere modules ongemoeid;
 *  - het formulier valt binnen het schema; een module + sleutel is uniek; verwijderen werkt;
 *  - de tool staat in de catalogus als Module-instellingen (en Module-parameters niet meer), het oude formulier is weg en staat in de Installer.
 *
 * Run with: php cma/tests/TestRunner.php ModuleSettingsTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\ConfigLoader;
use Cma\JsonFormLoader;
use Cma\Services\ConfigFormService;
use Cma\Services\ModuleParameters;

class ModuleSettingsTest extends TestCase
{
    private string $dir = '';

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/modsettings-' . bin2hex(random_bytes(6));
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
        ConfigLoader::setConfigPath($this->dir);   // leegt ook de cache van ConfigLoader
        ModuleParameters::clearCache();
    }

    private function item(int $id, string $module, string $name, string $value, int $sort = 10, string $caption = ''): array
    {
        return ['id' => $id, 'moduleName' => $module, 'name' => $name, 'caption' => $caption !== '' ? $caption : $name, 'paramType' => 'TEKST',
            'value' => $value, 'postCaption' => '', 'sortorder' => $sort];
    }

    private function opgeslagen(): array
    {
        return json_decode((string) file_get_contents($this->dir . '/module_settings.json'), true)['settings'];
    }

    // ---- ModuleParameters ----

    public function testGetEnAllLezenUitHetJsonBestand(): void
    {
        $this->schrijf([$this->item(1, 'nieuws', 'intro', 'Welkom', 10), $this->item(2, 'nieuws', 'aantal', '5', 20), $this->item(3, 'agenda', 'intro', 'Agenda')]);
        $this->assertSame('Welkom', ModuleParameters::get('nieuws', 'intro'));
        $this->assertSame('Agenda', ModuleParameters::get('agenda', 'intro'));
        $this->assertSame(['intro' => 'Welkom', 'aantal' => '5'], ModuleParameters::all('nieuws'));
        $this->assertSame('standaard', ModuleParameters::get('nieuws', 'bestaat_niet', 'standaard'));
        $this->assertSame([], ModuleParameters::all('onbekend'));
    }

    public function testHoofdlettersTellenNietMee(): void
    {
        $this->schrijf([$this->item(1, 'Nieuws', 'Intro', 'Welkom')]);
        $this->assertSame('Welkom', ModuleParameters::get('nieuws', 'INTRO'));
        $this->assertSame('Welkom', ModuleParameters::get('NIEUWS', 'intro'));
    }

    public function testDeVolgordeIsSortorderDanOmschrijving(): void
    {
        $this->schrijf([$this->item(1, 'm', 'c', '3', 30, 'Z'), $this->item(2, 'm', 'a', '1', 10, 'B'), $this->item(3, 'm', 'b', '2', 10, 'A')]);
        $this->assertSame(['b', 'a', 'c'], array_keys(ModuleParameters::all('m')));
    }

    public function testEenDubbeleNaamGeeftDeLaatsteWaardeZoalsDeOudeTabel(): void
    {
        $this->schrijf([$this->item(1, 'm', 'x', 'eerste', 10), $this->item(2, 'm', 'x', 'tweede', 20)]);
        $this->assertSame('tweede', ModuleParameters::get('m', 'x'));
    }

    public function testEenOntbrekendOfKapotBestandGeeftDefaultsGeenFout(): void
    {
        $this->assertSame('d', ModuleParameters::get('m', 'x', 'd'), 'geen bestand');
        file_put_contents($this->dir . '/module_settings.json', '{kapot');
        ConfigLoader::setConfigPath($this->dir);
        ModuleParameters::clearCache();
        $this->assertSame('d', ModuleParameters::get('m', 'x', 'd'), 'geen geldige JSON');
        file_put_contents($this->dir . '/module_settings.json', json_encode(['settings' => 'geen lijst']));
        ConfigLoader::setConfigPath($this->dir);
        ModuleParameters::clearCache();
        $this->assertSame([], ModuleParameters::all('m'));
    }

    public function testOpslaanMaaktDeCacheDirectLeeg(): void
    {
        $this->schrijf([$this->item(1, 'm', 'x', 'oud')]);
        $this->assertSame('oud', ModuleParameters::get('m', 'x'));
        $this->assertTrue(ConfigLoader::save('module_settings', ['settings' => [$this->item(1, 'm', 'x', 'nieuw')]]));
        $this->assertSame('nieuw', ModuleParameters::get('m', 'x'), 'dezelfde request ziet de nieuwe waarde');
    }

    // ---- schema ----

    public function testHetSchemaWeigertEenOnbekendTypeEnEenInstellingZonderSleutel(): void
    {
        $this->assertStringContainsString('module_settings.schema.json', (string) ConfigLoader::schemaPath('module_settings'));
        $this->assertFalse(ConfigLoader::save('module_settings', ['settings' => [['moduleName' => 'm', 'name' => 'x', 'paramType' => 'ONZIN']]]));
        $this->assertFalse(ConfigLoader::save('module_settings', ['settings' => [['moduleName' => 'm']]]));
        $this->assertTrue(ConfigLoader::save('module_settings', ['settings' => [$this->item(1, 'm', 'x', 'ok')]]));
    }

    // ---- het formulier ----

    public function testHetFormulierIsEenJsonConfigFormulierOpHetBestand(): void
    {
        $def = JsonFormLoader::loadRaw('modulesettings');
        $this->assertTrue($def !== null, 'het formulier laadt');
        $this->assertSame('json', $def['database'] ?? '', 'het is een JSON-config-formulier');
        $this->assertTrue(ConfigFormService::isJsonConfigForm(['_json' => $def]));
        $this->assertSame('module_settings', $def['configFile']);
        $this->assertSame('settings', $def['configArrayKey']);
        $namen = array_column($def['fields'], 'name');
        foreach (['id', 'moduleName', 'name', 'caption', 'paramType', 'value', 'postCaption', 'sortorder'] as $veld) {
            $this->assertTrue(in_array($veld, $namen, true), "veld $veld");
        }
        $schema = json_decode((string) file_get_contents(dirname(__DIR__) . '/config/schema/module_settings.schema.json'), true);
        $props = array_keys($schema['properties']['settings']['items']['properties']);
        foreach ($namen as $veld) {
            $this->assertTrue(in_array($veld, $props, true), "veld $veld staat in het schema");
        }
        $this->assertTrue(JsonFormLoader::loadRaw('moduleparameters') === null, 'het oude formulier bestaat niet meer');
    }

    public function testOpslaanViaHetFormulierSchrijftHetBestandEnLaatAndereModulesMetRust(): void
    {
        $r = ConfigFormService::saveRecord('modulesettings', ['moduleName' => 'nieuws', 'name' => 'intro', 'caption' => 'Intro', 'paramType' => 'TEKST',
            'value' => 'Welkom', 'postCaption' => '', 'sortorder' => '10']);
        $this->assertTrue($r['success'] ?? false, json_encode($r));
        $this->assertSame(1, $r['id']);
        ConfigFormService::saveRecord('modulesettings', ['moduleName' => 'agenda', 'name' => 'titel', 'caption' => 'Titel', 'paramType' => 'TEKST', 'value' => 'A', 'sortorder' => '5']);
        $this->assertSame(2, count($this->opgeslagen()));

        $r = ConfigFormService::saveRecord('modulesettings', ['id' => 1, 'moduleName' => 'nieuws', 'name' => 'intro', 'caption' => 'Intro', 'paramType' => 'HTML',
            'value' => '<p>Welkom ë</p>', 'sortorder' => '10']);
        $this->assertTrue($r['success'] ?? false, json_encode($r));
        $slaan = $this->opgeslagen();
        $this->assertSame(2, count($slaan), 'bijwerken voegt niets toe');
        $this->assertSame('<p>Welkom ë</p>', $slaan[0]['value']);
        $this->assertSame('A', $slaan[1]['value'], 'de andere module is ongemoeid');
        $this->assertSame('<p>Welkom ë</p>', ModuleParameters::get('nieuws', 'intro'), 'ModuleParameters ziet het meteen');
    }

    public function testEenModuleEnSleutelZijnUniek(): void
    {
        ConfigFormService::saveRecord('modulesettings', ['moduleName' => 'nieuws', 'name' => 'intro', 'caption' => 'Intro', 'paramType' => 'TEKST', 'value' => 'a']);
        $r = ConfigFormService::saveRecord('modulesettings', ['moduleName' => 'NIEUWS', 'name' => 'Intro', 'caption' => 'Nog een', 'paramType' => 'TEKST', 'value' => 'b']);
        $this->assertFalse($r['success'] ?? true);
        $this->assertStringContainsString('heeft al een instelling', (string) ($r['error'] ?? ''));
        $this->assertSame(1, count($this->opgeslagen()));
        $r = ConfigFormService::saveRecord('modulesettings', ['moduleName' => 'andere', 'name' => 'intro', 'caption' => 'Intro', 'paramType' => 'TEKST', 'value' => 'c']);
        $this->assertTrue($r['success'] ?? false, 'dezelfde sleutel bij een andere module mag');
    }

    public function testDeLijstIsGesorteerdOpModuleEnToontDeModuleVoorop(): void
    {
        $this->schrijf([$this->item(1, 'nieuws', 'b', 'x', 20, 'Tweede'), $this->item(2, 'agenda', 'a', 'x', 10, 'Titel'), $this->item(3, 'nieuws', 'a', 'x', 10, 'Eerste')]);
        $lijst = ConfigFormService::getListData('modulesettings');
        $this->assertTrue($lijst['success'] ?? false);
        $this->assertSame(['agenda — Titel (a)', 'nieuws — Eerste (a)', 'nieuws — Tweede (b)'], array_column($lijst['data'], '_label'));
        $this->assertSame(3, $lijst['total']);
    }

    public function testVerwijderenHaaltEenInstellingWeg(): void
    {
        $this->schrijf([$this->item(1, 'm', 'a', '1'), $this->item(2, 'm', 'b', '2')]);
        $r = ConfigFormService::deleteRecord('modulesettings', 1);
        $this->assertTrue($r['success'] ?? false, json_encode($r));
        $this->assertSame(['b'], array_column($this->opgeslagen(), 'name'));
        $this->assertSame([], ModuleParameters::all('m') === ['b' => '2'] ? [] : ['cache niet bijgewerkt']);
    }

    public function testDeLijstIsLeegZonderBestand(): void
    {
        $lijst = ConfigFormService::getListData('modulesettings');
        $this->assertTrue($lijst['success'] ?? false);
        $this->assertSame(0, $lijst['total']);
    }

    // ---- catalogus, tools, Installer ----

    public function testDeCatalogusToontModuleInstellingenEnNietMeerModuleParameters(): void
    {
        $catalogus = (string) file_get_contents(dirname(__DIR__) . '/tools_catalog.inc');
        $this->assertStringContainsString("'label' => 'Module-instellingen', 'badge' => 'A', 'href' => 'form.php?form=modulesettings'", $catalogus);
        $this->assertStringNotContainsString('Module-parameters', $catalogus);
        $tools = (string) file_get_contents(dirname(__DIR__) . '/tools.php');
        $this->assertStringContainsString("'modulesettings' => 'modulesettings'", $tools);
        $this->assertStringContainsString("'moduleparameters' => 'modulesettings'", $tools, 'een oude bladwijzer komt op het nieuwe scherm');
    }

    public function testHetOudeFormulierIsWegEnStaatInDeInstaller(): void
    {
        $this->assertFalse(is_file(dirname(__DIR__) . '/assets/forms/definitions/moduleparameters.json'));
        $this->assertTrue(is_file(dirname(__DIR__) . '/assets/forms/definitions/modulesettings.json'));
        $ref = new \ReflectionClass(\App\Library\Installer::class);
        $this->assertTrue(in_array('cma/assets/forms/definitions/moduleparameters.json', (array) $ref->getConstant('REMOVED_PATHS'), true));
        $loader = (string) file_get_contents(dirname(__DIR__) . '/classes/JsonFormLoader.php');
        $this->assertStringContainsString("'modulesettings',", $loader);
        $this->assertStringNotContainsString("'moduleparameters',", $loader);
        $service = (string) file_get_contents(dirname(__DIR__) . '/classes/Services/ConfigFormService.php');
        $this->assertStringNotContainsString("'moduleparameters'", $service);
    }

    public function testNietsInCmaLeestNogDeOudeTabelBehalveDeMigratie(): void
    {
        $root = dirname(__DIR__);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $gevonden = [];
        foreach ($it as $f) {
            $pad = str_replace('\\', '/', $f->getPathname());
            if (preg_match('#/(tests|cypress|node_modules|vendor)/#', $pad) || !preg_match('/\.(php|inc|json|js)$/', $pad) || preg_match('/\.min\./', $pad)) {
                continue;
            }
            if (stripos((string) file_get_contents($pad), 'tblCMAModuleParameters') !== false) {
                $gevonden[] = substr($pad, strlen($root) + 1);
            }
        }
        sort($gevonden);
        $toegestaan = ['classes/Services/ModuleSettingsMigrator.php', 'config/migrations.json', 'migrations/9.27.0_module_settings_to_json.php', 'migrations/9.25.0_create_tblcmamoduleparameters.php', 'tools/documentation.php'];
        $this->assertSame([], array_values(array_diff($gevonden, $toegestaan)), 'alleen de migratie, het register en de documentatie noemen de oude tabel');
    }
}
