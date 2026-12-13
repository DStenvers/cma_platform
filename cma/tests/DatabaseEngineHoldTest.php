<?php
/**
 * Database::holdAccessEngine(): een niet-persistente Access-verbinding houdt de engine geladen met één blijvende
 * verbinding naar een eigen, leeg hulpbestand in de tijdelijke map (Database::engineHoldFile()).
 *
 * Onder IIS kost het openen van het eerste Access-bestand in een proces ~200 ms (de engine start) en het sluiten
 * van de laatste verbinding ~600 ms (de engine stopt): ~800 ms per request bij een niet-persistente verbinding (db_persistent off, of auto vlak na een schrijfactie). Met de engine
 * geladen: openen ~75 ms, sluiten enkele ms. De echte database blijft per request vers geopend: in een proef met
 * schrijven in het ene php-cgi-proces en meteen lezen in andere (4 lezers, 15 rondes) las geen enkel verzoek een
 * oude waarde, tegen 39 van 60 met een persistente dataverbinding.
 *
 * De Access-proef draait alleen met pdo_odbc (Windows-PHP met de Access-driver).
 *
 * Run met: php cma/tests/TestRunner.php DatabaseEngineHoldTest
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\Database;
use App\Library\DatabaseRelease;
use App\Library\Settings;

class DatabaseEngineHoldTest extends TestCase
{
    private const VELDEN = ['namedConnections', 'namedConnectionDsns', 'openedDsns', 'connData', 'connRep'];
    private const BRON = __DIR__ . '/../../src/resources/access-engine.mdb';

    private array $bewaard = [];
    private string $root = '';

    public function setUp(): void
    {
        \App\Library\Database::useSapi('cgi-fcgi'); // een webverzoek: onder CLI is een verbinding nooit persistent
        foreach (self::VELDEN as $veld) {
            $p = new \ReflectionProperty(Database::class, $veld);
            $p->setAccessible(true);
            $this->bewaard[$veld] = $p->getValue();
            $p->setValue(null, is_array($this->bewaard[$veld]) ? [] : null);
        }
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_engine_' . getmypid() . '_' . mt_rand();
        @mkdir($this->root, 0775, true);
        DatabaseRelease::useRoot($this->root);
        Database::resetEngineHold();
        $this->zet('DB_PERSISTENT_WRITE_PAUSE', null);
        $this->zet('DB_ENGINE_HOLD', null);
    }

    public function tearDown(): void
    {
        \App\Library\Database::useSapi(null);
        foreach (self::VELDEN as $veld) {
            $p = new \ReflectionProperty(Database::class, $veld);
            $p->setAccessible(true);
            $p->setValue(null, $this->bewaard[$veld]);
        }
        $hulp = Database::engineHoldFile();
        Database::resetEngineHold(); // laat de verbinding los, voor zover PHP hem niet persistent vasthoudt
        DatabaseRelease::useRoot(null);
        $this->zet('DB_PERSISTENT_WRITE_PAUSE', null);
        $this->zet('DB_ENGINE_HOLD', null);
        @unlink(Database::writeStampFile($this->dsn()));
        // Het hulpbestand blijft vergrendeld zolang dit proces leeft (persistente verbinding): opruimen mag mislukken.
        @unlink($this->root . '/data.mdb');
        @unlink($this->root . '/maintenance.flag');
        @unlink($hulp);
        @unlink(preg_replace('/\.mdb$/', '.ldb', $hulp));
        @rmdir($this->root);
    }

    private function zet(string $env, ?string $waarde): void
    {
        if ($waarde === null) {
            unset($_ENV[$env]);
            putenv($env);
        } else {
            $_ENV[$env] = $waarde;
        }
        Settings::reset();
    }

    public function testInstellingStaatStandaardAan(): void
    {
        $def = Settings::definitions()['db_engine_hold'] ?? null;
        $this->assertNotNull($def, 'instelling db_engine_hold bestaat');
        $this->assertSame('bool', $def['type']);
        $this->assertTrue((bool) Settings::get('db_engine_hold'), 'standaard aan');
        $this->zet('DB_ENGINE_HOLD', 'false');
        $this->assertFalse((bool) Settings::get('db_engine_hold'), 'uit te zetten via .env');
    }

    public function testHulpbestandIsEenLeegAccessBestandInHetPlatform(): void
    {
        $this->assertTrue(is_file(self::BRON), 'src/resources/access-engine.mdb');
        $kop = (string) file_get_contents(self::BRON, false, null, 0, 32);
        $this->assertStringContainsString('Standard Jet DB', $kop, 'een Jet/Access-bestand');
        $this->assertLessThan(200000, filesize(self::BRON), 'leeg: klein bestand');
        $bestand = Database::engineHoldFile();
        $this->assertSame(realpath(sys_get_temp_dir()), realpath(dirname($bestand)), 'in de tijdelijke map, niet in de siteroot (daar is een .mdb via het web op te vragen)');
        $this->assertTrue(str_ends_with($bestand, '.mdb'));
        DatabaseRelease::useRoot($this->root . DIRECTORY_SEPARATOR . 'andere_site');
        $this->assertTrue($bestand !== Database::engineHoldFile(), 'per site een eigen bestand');
    }

    public function testGeenHulpverbindingVoorAndereDrivers(): void
    {
        $this->requireExtensions('pdo_sqlite');
        $bestand = $this->root . DIRECTORY_SEPARATOR . 'x.sqlite';
        Database::initConnections(['data' => 'sqlite:' . $bestand]);
        Database::getConnection('data');
        $this->assertFalse(Database::engineHeld(), 'sqlite: geen hulpverbinding');
        $this->assertFalse(is_file(Database::engineHoldFile()), 'geen hulpbestand aangemaakt');
    }

    private function access(): void
    {
        $this->requireExtensions('pdo_odbc');
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Access-driver alleen op Windows');
        }
        copy(self::BRON, $this->root . DIRECTORY_SEPARATOR . 'data.mdb');
        Database::initConnections(['data' => $this->dsn()]);
        Database::noteWrite($this->dsn()); // net geschreven: niet persistent, dan houdt de engine-verbinding de engine geladen
    }

    private function dsn(): string
    {
        return 'odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=' . $this->root . DIRECTORY_SEPARATOR . 'data.mdb';
    }

    public function testNietPersistenteAccessVerbindingHoudtDeEngineGeladen(): void
    {
        $this->access();
        $data = Database::getConnection('data');
        $this->assertFalse((bool) $data->getAttribute(\PDO::ATTR_PERSISTENT), 'de database zelf niet persistent');
        $this->assertTrue(Database::engineHeld(), 'hulpverbinding open');
        $this->assertTrue(is_file(Database::engineHoldFile()), 'hulpbestand gekopieerd naar de tijdelijke map');
    }

    public function testUitMetDeInstellingOfTijdensOnderhoud(): void
    {
        $this->access();
        $this->zet('DB_ENGINE_HOLD', 'false');
        Database::newConnection('data');
        $this->assertFalse(Database::engineHeld(), 'db_engine_hold uit: geen hulpverbinding');

        Database::resetEngineHold();
        $this->zet('DB_ENGINE_HOLD', null);
        file_put_contents($this->root . DIRECTORY_SEPARATOR . DatabaseRelease::FLAG, 'onderhoud');
        Database::newConnection('data');
        $this->assertFalse(Database::engineHeld(), 'onderhoud: geen hulpverbinding');
    }

    public function testPersistenteAccessVerbindingHeeftGeenHulpverbindingNodig(): void
    {
        $this->access();
        @unlink(Database::writeStampFile($this->dsn())); // niet net geschreven: persistent
        Database::getConnection('data');
        $this->assertFalse(Database::engineHeld(), 'persistent: de verbinding zelf houdt de engine al geladen');
    }
}
