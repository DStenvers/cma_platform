<?php

declare(strict_types=1);

/**
 * ModuleSettingsMigratorTest — migratie 9.27.0: de rijen van tblCMAModuleParameters (of de klassieke tblModuleParameters) gaan eenmalig naar
 * data/module_settings.json, zonder iets te overschrijven of te verwijderen.
 *
 * Run with: php cma/tests/TestRunner.php ModuleSettingsMigratorTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\ConfigLoader;
use Cma\Services\ModuleParameters;
use Cma\Services\ModuleSettingsMigrator;

class ModuleSettingsMigratorTest extends TestCase
{
    private string $dir = '';

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/modmig-' . bin2hex(random_bytes(6));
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

    private function pdo(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /** @param array<int,array<int,mixed>> $rijen ModuleNaam, Name, Caption, ParamType, Waarde, PostCaption, Sortorder */
    private function tabel(\PDO $pdo, string $naam, array $rijen): void
    {
        $pdo->exec("CREATE TABLE $naam (ID INTEGER PRIMARY KEY AUTOINCREMENT, ModuleNaam TEXT, Name TEXT, Caption TEXT, ParamType TEXT, Waarde TEXT, PostCaption TEXT, Sortorder INTEGER)");
        $st = $pdo->prepare("INSERT INTO $naam (ModuleNaam, Name, Caption, ParamType, Waarde, PostCaption, Sortorder) VALUES (?, ?, ?, ?, ?, ?, ?)");
        foreach ($rijen as $r) {
            $st->execute($r);
        }
    }

    private function bestand(): array
    {
        return json_decode((string) file_get_contents($this->dir . '/module_settings.json'), true)['settings'];
    }

    public function testDeRijenGaanNaarHetJsonBestand(): void
    {
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', [
            ['nieuws', 'intro', 'Introtekst', 'HTML', '<p>Welkom</p>', 'toelichting', 20],
            ['nieuws', 'aantal', 'Aantal items', 'NUMMER', '5', null, 10],
            ['agenda', 'titel', 'Titel', 'TEKST', 'Agenda', '', 10],
        ]);
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertTrue($r['success'], $r['message']);
        $this->assertStringContainsString('3 instelling(en) overgenomen uit tblCMAModuleParameters', $r['message']);
        $this->assertStringContainsString('De tabel blijft staan', $r['message']);
        $s = $this->bestand();
        $this->assertSame(3, count($s));
        $intro = array_values(array_filter($s, static fn($i) => $i['name'] === 'intro'))[0];
        $this->assertSame(['moduleName' => 'nieuws', 'name' => 'intro', 'caption' => 'Introtekst', 'paramType' => 'HTML', 'value' => '<p>Welkom</p>',
            'postCaption' => 'toelichting', 'sortorder' => 20], array_diff_key($intro, ['id' => 1]));
        $this->assertSame([1, 2, 3], array_column($s, 'id'), 'volgnummers lopen door');
        $this->assertSame('5', ModuleParameters::get('nieuws', 'aantal'), 'ModuleParameters leest het');
        $this->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM tblCMAModuleParameters')->fetchColumn(), 'de tabel is ongemoeid');
    }

    public function testEenLegeTabelOfGeenTabelDoetNietsEnMaaktGeenBestand(): void
    {
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', []);
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertTrue($r['success']);
        $this->assertStringContainsString('Niets over te nemen', $r['message']);
        $this->assertFalse(is_file($this->dir . '/module_settings.json'));
        $r = ModuleSettingsMigrator::migrate($this->pdo());
        $this->assertTrue($r['success'] && strpos($r['message'], 'Niets over te nemen') !== false, 'geen enkele tabel');
        $r = ModuleSettingsMigrator::migrate(null);
        $this->assertTrue($r['success'] && !is_file($this->dir . '/module_settings.json'), 'geen verbinding');
    }

    public function testDeKlassiekeTabelWordtGebruikdAlsDeNieuweLeegIsOfOntbreekt(): void
    {
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblModuleParameters', [['pagina', 'kop', 'Kop', 'TEKST', 'Hallo', '', 10]]);
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertTrue($r['success'], $r['message']);
        $this->assertStringContainsString('uit tblModuleParameters', $r['message']);
        $this->assertSame('Hallo', ModuleParameters::get('pagina', 'kop'));

        $this->setUp();
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', []);
        $this->tabel($pdo, 'tblModuleParameters', [['pagina', 'kop', 'Kop', 'TEKST', 'Hallo', '', 10]]);
        $this->assertStringContainsString('uit tblModuleParameters', ModuleSettingsMigrator::migrate($pdo)['message'], 'lege nieuwe tabel: de klassieke');

        $this->setUp();
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', [['a', 'x', 'X', 'TEKST', 'nieuw', '', 10]]);
        $this->tabel($pdo, 'tblModuleParameters', [['b', 'y', 'Y', 'TEKST', 'oud', '', 10]]);
        ModuleSettingsMigrator::migrate($pdo);
        $this->assertSame(['x'], array_column($this->bestand(), 'name'), 'de nieuwe tabel gaat voor, de klassieke wordt dan niet gemengd');
    }

    public function testEenTweedeRunDoetNietsEnOverschrijftNooit(): void
    {
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', [['m', 'x', 'X', 'TEKST', 'uit tabel', '', 10], ['m', 'y', 'Y', 'TEKST', 'ook', '', 20]]);
        // de site heeft x al in het JSON-bestand, met een eigen waarde
        file_put_contents($this->dir . '/module_settings.json', json_encode(['settings' => [['id' => 7, 'moduleName' => 'M', 'name' => 'X', 'caption' => 'Eigen',
            'paramType' => 'TEKST', 'value' => 'eigen waarde', 'postCaption' => '', 'sortorder' => 10]]]));
        ConfigLoader::setConfigPath($this->dir);
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertTrue($r['success'], $r['message']);
        $this->assertStringContainsString('1 instelling(en) overgenomen', $r['message']);
        $this->assertStringContainsString('1 bestonden al', $r['message']);
        $s = $this->bestand();
        $this->assertSame(['x', 'y'], array_map('strtolower', array_column($s, 'name')));
        $this->assertSame('eigen waarde', $s[0]['value'], 'een bestaande sleutel wordt nooit overschreven');
        $this->assertSame(8, $s[1]['id'], 'het volgnummer loopt door na het hoogste bestaande');

        $voor = (string) file_get_contents($this->dir . '/module_settings.json');
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertTrue($r['success']);
        $this->assertStringContainsString('Niets nieuws', $r['message']);
        $this->assertSame($voor, (string) file_get_contents($this->dir . '/module_settings.json'), 'een tweede run verandert het bestand niet');
    }

    public function testDubbeleNamenInDeTabelGaanAllebeiMeeEnDeLaatsteTelt(): void
    {
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', [['m', 'x', 'X', 'TEKST', 'eerste', '', 10], ['m', 'X', 'X', 'TEKST', 'tweede', '', 20]]);
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertStringContainsString('2 instelling(en) overgenomen', $r['message']);
        $this->assertSame(2, count($this->bestand()));
        $this->assertSame('tweede', ModuleParameters::get('m', 'x'), 'zoals de oude query: de laatste');
        ModuleSettingsMigrator::migrate($pdo);
        $this->assertSame(2, count($this->bestand()), 'een tweede run voegt de dubbele niet nog eens toe');
    }

    public function testRijenZonderModuleOfSleutelWordenOvergeslagenEnGeteld(): void
    {
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', [['', 'x', 'X', 'TEKST', 'a', '', 10], ['m', '  ', 'Y', 'TEKST', 'b', '', 10], [null, null, null, null, null, null, null], ['m', 'ok', 'OK', 'TEKST', 'c', '', 10]]);
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertStringContainsString('1 instelling(en) overgenomen', $r['message']);
        $this->assertStringContainsString('3 overgeslagen (geen module of sleutel)', $r['message']);
        $this->assertSame(['ok'], array_column($this->bestand(), 'name'));
    }

    public function testMemoUnicodeEnOpmaakBlijvenHeel(): void
    {
        $waarde = "<p>Welkom bij “RINO” — ë, ï, 日本</p>\n<ul>\n  <li>één</li>\n</ul>\r\n" . str_repeat('lang ', 400);
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', [['m', 'html', 'Tekst', 'HTML', $waarde, '', 10]]);
        ModuleSettingsMigrator::migrate($pdo);
        $this->assertSame($waarde, $this->bestand()[0]['value']);
        $this->assertSame($waarde, ModuleParameters::get('m', 'html'));
    }

    public function testEenOnbekendTypeWordtTekstEnEenLegeOmschrijvingDeSleutel(): void
    {
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', [['m', 'x', '', 'ONZIN', 'a', '', null]]);
        ModuleSettingsMigrator::migrate($pdo);
        $i = $this->bestand()[0];
        $this->assertSame('TEKST', $i['paramType']);
        $this->assertSame('x', $i['caption']);
        $this->assertSame(10, $i['sortorder']);
    }

    public function testEenTabelZonderDeBekendeKolommenWordtGenegeerd(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('CREATE TABLE tblCMAModuleParameters (a TEXT, b TEXT)');
        $pdo->exec("INSERT INTO tblCMAModuleParameters VALUES ('1', '2')");
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertTrue($r['success'] && strpos($r['message'], 'Niets over te nemen') !== false);
        $this->assertFalse(is_file($this->dir . '/module_settings.json'));
    }

    public function testEenTabelZonderPostCaptionOfSortorderKanOokMee(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('CREATE TABLE tblModuleParameters (ModuleNaam TEXT, Name TEXT, Waarde TEXT)');
        $pdo->exec("INSERT INTO tblModuleParameters VALUES ('m', 'x', 'waarde')");
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertTrue($r['success'], $r['message']);
        $i = $this->bestand()[0];
        $this->assertSame(['m', 'x', 'waarde', 'TEKST', 10], [$i['moduleName'], $i['name'], $i['value'], $i['paramType'], $i['sortorder']]);
    }

    public function testEenKapotJsonBestandWordtNietOverschreven(): void
    {
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', [['m', 'x', 'X', 'TEKST', 'a', '', 10]]);
        file_put_contents($this->dir . '/module_settings.json', '{"settings": [ kapot');
        ConfigLoader::setConfigPath($this->dir);
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('geen geldige JSON', $r['message']);
        $this->assertSame('{"settings": [ kapot', (string) file_get_contents($this->dir . '/module_settings.json'), 'het bestand is ongemoeid');
    }

    public function testEenSchrijffoutIsEenHardeFoutMetDeReden(): void
    {
        $pdo = $this->pdo();
        $this->tabel($pdo, 'tblCMAModuleParameters', [['m', 'x', 'X', 'TEKST', 'a', '', 10]]);
        file_put_contents($this->dir . '/geen_map', 'ik ben een bestand');
        ConfigLoader::setConfigPath($this->dir . '/geen_map/data');   // een map onder een bestand: niet te maken
        $r = ModuleSettingsMigrator::migrate($pdo);
        $this->assertFalse($r['success'], 'schrijven lukt niet: de migratie faalt (de versie wordt niet vastgelegd)');
        $this->assertStringContainsString('kon niet worden geschreven', $r['message']);
        $this->assertStringContainsString('de tabel is niet aangeraakt', $r['message']);
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM tblCMAModuleParameters')->fetchColumn());
    }

    public function testDeMigratieStaatInHetRegisterEnHetScriptBestaat(): void
    {
        $reg = json_decode((string) file_get_contents(dirname(__DIR__) . '/config/migrations.json'), true);
        $gevonden = array_values(array_filter($reg['migrations'], static fn($m) => $m['version'] === '9.27.0'));
        $this->assertSame(1, count($gevonden));
        $c = $gevonden[0]['changes'][0];
        $this->assertSame('runPhp', $c['type']);
        $this->assertSame(['data'], $c['requires']);
        $this->assertTrue(is_file(dirname(__DIR__) . '/' . $c['script']));
        $versies = array_column($reg['migrations'], 'version');
        $this->assertSame(count($versies), count(array_unique($versies)), 'elk versienummer één keer');
        $this->assertTrue(array_search('9.27.0', $versies, true) > array_search('9.25.0', $versies, true), 'de nieuwe migratie staat na 9.25.0');
        // 9.25.0 maakt de tabel niet meer aan: een nieuwe installatie krijgt hem niet
        $oud = (string) file_get_contents(dirname(__DIR__) . '/migrations/9.25.0_create_tblcmamoduleparameters.php');
        $this->assertStringNotContainsString('CREATE TABLE', $oud);
    }

    public function testHetMigratiescriptGeeftEenGestructureerdResultaat(): void
    {
        // zonder 'data'-verbinding in de testomgeving: het script mag niet crashen en geeft success + bericht of een nette fout
        $r = (static function () {
            return include dirname(__DIR__) . '/migrations/9.27.0_module_settings_to_json.php';
        })();
        $this->assertTrue(is_array($r) && array_key_exists('success', $r) && isset($r['message']), 'structured result');
    }
}
