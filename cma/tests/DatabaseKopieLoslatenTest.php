<?php
/**
 * Een test of taak (CLI) die een kopie van de database maakt, Database ernaar laat wijzen en hem na closeAll() verwijdert: dat moet
 * lukken. Onder CLI is een verbinding nooit persistent (een persistente handle laat zijn bestand pas los als het proces eindigt), en
 * closeAll() laat ook los wat het platform zelf vasthoudt: AccessPdo (die eerst nog vastlegt) en de engine-hulpverbinding.
 *
 *   php cma/tests/TestRunner.php DatabaseKopieLoslatenTest
 */
require_once __DIR__ . '/TestRunner.php';

use App\Library\Database;
use App\Library\DatabaseRelease;

class DatabaseKopieLoslatenTest extends TestCase
{
    private string $root = '';

    public function setUp(): void
    {
        Database::useSapi(null);
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_kopie_' . getmypid() . '_' . mt_rand();
        @mkdir($this->root, 0775, true);
        DatabaseRelease::useRoot($this->root);
    }

    public function tearDown(): void
    {
        Database::closeAll();
        foreach (glob($this->root . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($this->root . '/.cache/db');
        @rmdir($this->root . '/.cache');
        @rmdir($this->root);
        DatabaseRelease::useRoot(null);
    }

    public function testOnderCliNooitPersistent(): void
    {
        $this->assertSame('cli', PHP_SAPI, 'deze test draait als CLI');
        $this->assertFalse(Database::usePersistentConnection('odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=C:\\x\\data.mdb'));
        $this->assertFalse(Database::usePersistentConnection('mysql:host=x;dbname=y'), 'ook andere drivers niet');
    }

    public function testKopieIsNaCloseAllTeVerwijderen(): void
    {
        $this->requireExtensions('pdo_odbc');
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Access-driver alleen op Windows');
        }
        $kopie = $this->root . DIRECTORY_SEPARATOR . '_tmp_kopie_' . getmypid() . '.mdb';
        copy(dirname(__DIR__, 2) . '/src/resources/access-engine.mdb', $kopie);
        Database::initConnections(['data' => 'odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=' . $kopie]);

        $conn = Database::getConnection('data');
        $this->assertFalse((bool) $conn->getAttribute(\PDO::ATTR_PERSISTENT), 'CLI: niet persistent');
        $conn->exec('CREATE TABLE tblProef (ID COUNTER PRIMARY KEY, Naam TEXT(50))');
        $conn->exec("INSERT INTO tblProef (Naam) VALUES ('een')"); // AccessPdo onthoudt een schrijfactie om vast te leggen
        unset($conn);

        Database::closeAll();
        $this->assertTrue(@unlink($kopie), 'de kopie is na closeAll() te verwijderen');
        $this->assertFalse(is_file($kopie));
        $this->assertFalse(Database::engineHeld(), 'closeAll() laat ook de engine-hulpverbinding los');
    }
}
