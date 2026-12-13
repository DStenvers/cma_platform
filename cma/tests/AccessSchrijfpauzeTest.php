<?php
/**
 * Blijvende Access-verbinding zonder oude waarden: AccessPdo zet bij elke schrijfactie de schrijfstempel van het bestand, en zolang die
 * jonger is dan db_persistent_write_pause opent Database een verse verbinding (usePersistentConnection()).
 *
 * Gemeten onder IIS (4 php-cgi-processen, proefbestand): blijvend zonder pauze las 41 van 60 verzoeken direct na een schrijfactie een oude
 * waarde, ook met PageTimeout=1, ImplicitCommitSync=Yes, UserCommitSync=Yes of SafeTransactions=1 in de connection string; Access ververst
 * zijn leescache pas na 4,5 tot 7,7 s. Met de schrijfpauze: 0 van 60 direct erna, en 0 van 40 over de pauze heen (blijvende lezers die
 * vlak vóór de schrijfactie lazen). Een blijvende schrijver legt zijn schrijfacties aan het eind van het request vast (lege transactie).
 *
 * De PDO-tests draaien op pdo_sqlite: AccessPdo is een gewone PDO-subklasse, alleen de stempel hoort bij een Access-DSN.
 *
 *   php cma/tests/TestRunner.php AccessSchrijfpauzeTest
 */
require_once __DIR__ . '/TestRunner.php';

use App\Library\AccessPdo;
use App\Library\Database;
use App\Library\DatabaseRelease;
use App\Library\Settings;

class AccessSchrijfpauzeTest extends TestCase
{
    private const DSN = 'odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=C:\\proef\\data.mdb';
    private string $root = '';

    public function setUp(): void
    {
        \App\Library\Database::useSapi('cgi-fcgi'); // een webverzoek: onder CLI is een verbinding nooit persistent
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_schrijfpauze_' . getmypid() . '_' . mt_rand();
        @mkdir($this->root, 0775, true);
        DatabaseRelease::useRoot($this->root);
        $this->zet('DB_PERSISTENT', null);
        $this->zet('DB_PERSISTENT_WRITE_PAUSE', null);
    }

    public function tearDown(): void
    {
        \App\Library\Database::useSapi(null);
        $stempel = Database::writeStampFile(self::DSN);
        @unlink($stempel);
        @rmdir(dirname($stempel));
        @rmdir(dirname($stempel, 2));
        @rmdir($this->root);
        DatabaseRelease::useRoot(null);
        $this->zet('DB_PERSISTENT', null);
        $this->zet('DB_PERSISTENT_WRITE_PAUSE', null);
    }

    private function zet(string $naam, ?string $waarde): void
    {
        if ($waarde === null) {
            unset($_ENV[$naam]);
            putenv($naam);
        } else {
            $_ENV[$naam] = $waarde;
        }
        Settings::reset();
    }

    public function testHerkentSchrijfacties(): void
    {
        foreach (['INSERT INTO t (a) VALUES (1)', "  update t set a = 1", "DELETE FROM t", 'CREATE TABLE x (a INT)', 'ALTER TABLE x ADD b INT',
                  'DROP TABLE x', '(UPDATE t SET a = 1)', "SELECT a INTO nieuw FROM t", "SELECT a\nINTO [nieuw tabel] FROM t"] as $sql) {
            $this->assertTrue(AccessPdo::isSchrijfactie($sql), $sql);
        }
        foreach (['SELECT * FROM t', "SELECT a FROM t WHERE b = 'update'", 'SELECT @@IDENTITY', '  select count(*) from t',
                  "SELECT * FROM t WHERE c = 'into'"] as $sql) {
            $this->assertFalse(AccessPdo::isSchrijfactie($sql), $sql);
        }
    }

    public function testStempelStaatInDeCacheVanDeSiteEnHoortBijHetBestand(): void
    {
        $stempel = Database::writeStampFile(self::DSN);
        $this->assertTrue(str_starts_with($stempel, $this->root . DIRECTORY_SEPARATOR . '.cache' . DIRECTORY_SEPARATOR . 'db' . DIRECTORY_SEPARATOR), $stempel);
        $this->assertSame($stempel, Database::writeStampFile('odbc:Driver={Microsoft Access Driver (*.mdb)};Dbq=c:/PROEF/data.mdb'), 'zelfde bestand, andere schrijfwijze');
        $this->assertTrue($stempel !== Database::writeStampFile('odbc:Driver={Microsoft Access Driver (*.mdb)};Dbq=C:\\proef\\users.mdb'), 'ander bestand');
    }

    public function testVlakNaEenSchrijfactieGeenBlijvendeVerbinding(): void
    {
        $this->assertSame(null, Database::secondsSinceWrite(self::DSN));
        $this->assertTrue(Database::usePersistentConnection(self::DSN), 'nooit geschreven: blijvend');
        Database::noteWrite(self::DSN);
        $this->assertTrue(Database::secondsSinceWrite(self::DSN) < 1.0);
        $this->assertFalse(Database::usePersistentConnection(self::DSN), 'net geschreven: vers');
        $this->assertTrue(Database::usePersistentConnection('mysql:host=x;dbname=y'), 'andere drivers: altijd blijvend');

        file_put_contents(Database::writeStampFile(self::DSN), sprintf('%.6F', microtime(true) - 16));
        $this->assertTrue(Database::usePersistentConnection(self::DSN), 'na de pauze (standaard 15 s): weer blijvend');

        $this->zet('DB_PERSISTENT_WRITE_PAUSE', '30');
        $this->assertFalse(Database::usePersistentConnection(self::DSN), 'pauze van 30 s: nog vers');

        // Geen instelling meer die dit omzet: een overgebleven DB_PERSISTENT in .env doet niets
        $this->zet('DB_PERSISTENT', 'on');
        Database::noteWrite(self::DSN);
        $this->assertFalse(Database::usePersistentConnection(self::DSN), 'DB_PERSISTENT=on telt niet: net geschreven blijft vers');
        $this->zet('DB_PERSISTENT', 'off');
        $this->assertTrue(Database::usePersistentConnection('mysql:host=x;dbname=y'), 'DB_PERSISTENT=off telt niet');
        $this->zet('DB_PERSISTENT', null);
    }

    private function sqlite(): AccessPdo
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite ontbreekt');
        }
        $pdo = new AccessPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->volgSchrijfacties(self::DSN);
        return $pdo;
    }

    public function testStempelPasAlsErIetsVeranderdIsEnAanHetEindVanHetRequest(): void
    {
        $stempel = Database::writeStampFile(self::DSN);
        $pdo = $this->sqlite();
        $pdo->query('SELECT 1')->fetchAll();
        $pdo->exec('CREATE TABLE t (a INT, b INT)');
        $this->assertFalse(is_file($stempel), 'nog geen stempel: pas aan het eind van het request (legVast)');
        $pdo->legVast();
        $this->assertTrue(is_file($stempel), 'CREATE telt altijd');
        $this->assertFalse($pdo->inTransaction(), 'geen open transactie achtergelaten');

        // een UPDATE die niets verandert (zoals de rij-verandert-voorwaarde bij elk paginabezoek): geen stempel
        @unlink($stempel);
        $stmt = $pdo->prepare('UPDATE t SET b = 0 WHERE b IS NULL AND a = 1');
        $stmt->execute();
        $pdo->uitgevoerd($stmt);
        $pdo->exec('UPDATE t SET b = 1 WHERE a = 99');
        $pdo->legVast();
        $this->assertFalse(is_file($stempel), '0 rijen veranderd: geen stempel');

        // wel iets veranderd, gemeld door de databaselaag
        $pdo->exec('INSERT INTO t (a) VALUES (1)');
        $pdo->legVast();
        $this->assertTrue(is_file($stempel), 'INSERT van een rij: stempel');
        @unlink($stempel);
        $stmt = $pdo->prepare('UPDATE t SET b = ? WHERE a = ?');
        $stmt->execute([5, 99]);
        $pdo->uitgevoerd($stmt);
        $stmt->execute([5, 1]);
        $pdo->uitgevoerd($stmt);
        $pdo->legVast();
        $this->assertTrue(is_file($stempel), 'dezelfde statement nog eens, nu met een rij: stempel');
        $this->assertSame(5, (int) $pdo->query('SELECT b FROM t WHERE a = 1', PDO::FETCH_COLUMN, 0)->fetchColumn(), 'query() met fetchmodus werkt');

        // een schrijfactie die nooit gemeld is (code die zelf prepare() + execute() doet): telt als veranderd
        @unlink($stempel);
        $pdo->prepare('DELETE FROM t WHERE a = 99')->execute();
        $pdo->legVast();
        $this->assertTrue(is_file($stempel), 'niet gemeld: voor de zekerheid een stempel');
    }

    public function testCommitZetDeStempelMeteen(): void
    {
        $stempel = Database::writeStampFile(self::DSN);
        $pdo = $this->sqlite();
        $pdo->exec('CREATE TABLE t (a INT)');
        $pdo->legVast();
        @unlink($stempel);
        $pdo->beginTransaction();
        $pdo->exec('INSERT INTO t (a) VALUES (1)');
        $pdo->commit();
        $this->assertTrue(is_file($stempel), 'commit is synchroon: stempel direct');
    }

    public function testDatabaseLaagMeldtHetAantalRijen(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/helpers/Database.php');
        $this->assertSame(3, substr_count($src, 'self::naUitvoeren($conn, $stmt);'), 'prepareAndExecute, tryExecute en openRS melden na execute()');
    }

    public function testDatabaseOpentAccessAlsAccessPdo(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/helpers/Database.php');
        $this->assertStringContainsString('? new AccessPdo($dsn, null, null, [PDO::ATTR_PERSISTENT => $persistent])', $src);
        $this->assertStringContainsString('$conn->volgSchrijfacties($dsn);', $src);
    }
}
