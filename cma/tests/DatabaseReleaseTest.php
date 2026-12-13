<?php
/**
 * DatabaseReleaseTest — de site stilzetten en de Access-databases vrijgeven (App\Library\DatabaseRelease):
 *  - het pad uit een ODBC-DSN, het .ldb/.laccdb dat erbij hoort, en of het vergrendeld is;
 *  - release() zet de handmatige onderhoudsvlag en raakt web.config aan (de app-pool-recycle);
 *  - zolang de vlag staat is een Access-verbinding NIET persistent; zonder vlag weer wel (behalve vlak na een schrijfactie).
 *
 * Run with: php cma/tests/TestRunner.php DatabaseReleaseTest
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\Database;
use App\Library\DatabaseRelease;

class DatabaseReleaseTest extends TestCase
{
    private string $dir;
    private const ACCESS = 'odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=';

    public function setUp(): void
    {
        \App\Library\Database::useSapi('cgi-fcgi'); // een webverzoek: onder CLI is een verbinding nooit persistent
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbrelease_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        DatabaseRelease::useRoot($this->dir);
    }

    public function tearDown(): void
    {
        \App\Library\Database::useSapi(null);
        DatabaseRelease::useRoot(null);
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testPadUitEenAccessDsn(): void
    {
        $this->assertSame('C:\\site\\db\\data.mdb', DatabaseRelease::accessPath(self::ACCESS . 'C:\\site\\db\\data.mdb'));
        $this->assertSame('C:\\x\\a.accdb', DatabaseRelease::accessPath(self::ACCESS . 'C:\\x\\a.accdb;ReadOnly=1;'));
        $this->assertSame('', DatabaseRelease::accessPath('sqlite:/tmp/x.db'), 'geen Access');
        $this->assertSame('', DatabaseRelease::accessPath('pgsql:host=x;dbname=y'));
    }

    public function testHetVergrendelingsbestandHoortBijHetFormaat(): void
    {
        $this->assertSame('C:\\a\\data.ldb', DatabaseRelease::lockFile('C:\\a\\data.mdb'));
        $this->assertSame('C:\\a\\data.laccdb', DatabaseRelease::lockFile('C:\\a\\data.accdb'));
        $this->assertSame('C:\\a\\DATA.ldb', DatabaseRelease::lockFile('C:\\a\\DATA.MDB'));
    }

    public function testStatusZietWelkeDatabaseInGebruikIs(): void
    {
        $vrij = $this->dir . '/vrij.mdb';
        $bezet = $this->dir . '/bezet.mdb';
        file_put_contents($vrij, 'x');
        file_put_contents($bezet, 'x');
        file_put_contents($this->dir . '/bezet.ldb', str_repeat('a', 64));
        $st = DatabaseRelease::status(['data' => self::ACCESS . $bezet, 'rep' => self::ACCESS . $vrij, 'dubbel' => self::ACCESS . $bezet, 'sql' => 'sqlite::memory:']);
        $this->assertSame(['data', 'rep'], array_keys($st), 'zonder Access-DSN en zonder dubbele bestanden');
        $this->assertTrue($st['data']['locked']);
        $this->assertSame(64, $st['data']['lockSize']);
        $this->assertFalse($st['rep']['locked']);
        $this->assertTrue($st['rep']['exists']);
        unlink($this->dir . '/bezet.ldb');
        $this->assertFalse(DatabaseRelease::status(['data' => self::ACCESS . $bezet])['data']['locked'], 'zonder vergrendelingsbestand is hij vrij');
    }

    public function testEenOntbrekendBestandWordtGemeld(): void
    {
        $st = DatabaseRelease::status(['data' => self::ACCESS . $this->dir . '/bestaat_niet.mdb']);
        $this->assertFalse($st['data']['exists']);
        $this->assertFalse($st['data']['locked']);
    }

    public function testReleaseZetDeHandmatigeVlagEnRaaktWebConfigAan(): void
    {
        $wc = $this->dir . '/web.config';
        file_put_contents($wc, '<configuration/>');
        touch($wc, time() - 3600);
        clearstatcache();
        $voor = filemtime($wc);
        $r = DatabaseRelease::release('Onderhoud aan de database', true);
        clearstatcache();
        $this->assertSame(['flag' => true, 'recycled' => true], $r);
        $this->assertTrue(filemtime($wc) > $voor + 3000, 'web.config is aangeraakt: IIS herstart de werkprocessen');
        $vlag = json_decode((string) file_get_contents($this->dir . '/maintenance.flag'), true);
        $this->assertTrue($vlag['manual'], 'handmatig: valt niet na 20 minuten weg');
        $this->assertSame('Onderhoud aan de database', $vlag['message']);
        $this->assertTrue($vlag['retry']);
    }

    public function testZonderWebConfigIsDeSiteStilMaarIsErGeenRecycle(): void
    {
        $r = DatabaseRelease::release('x');
        $this->assertTrue($r['flag']);
        $this->assertFalse($r['recycled'], 'geen web.config (geen IIS): de beheerder moet de app-pool zelf herstarten');
    }

    public function testZonderSchrijfbareMapGeenVlag(): void
    {
        $r = DatabaseRelease::release('x', false, $this->dir . '/bestaat_niet');
        $this->assertSame(['flag' => false, 'recycled' => false], $r);
    }

    public function testMaintenanceActiveVolgtHetVlagbestand(): void
    {
        $this->assertFalse(DatabaseRelease::maintenanceActive());
        file_put_contents($this->dir . '/maintenance.flag', '');
        $this->assertTrue(DatabaseRelease::maintenanceActive(), 'ook een vlag van een deploy telt');
        unlink($this->dir . '/maintenance.flag');
        $this->assertFalse(DatabaseRelease::maintenanceActive());
    }

    public function testBijOnderhoudIsEenAccessVerbindingNietPersistent(): void
    {
        $dsn = self::ACCESS . 'C:\\x\\data.mdb';
        $this->assertTrue(Database::usePersistentConnection($dsn), 'niet net geschreven: persistent');
        file_put_contents($this->dir . '/maintenance.flag', '{"manual":true}');
        $this->assertFalse(Database::usePersistentConnection($dsn), 'in onderhoud: de database wordt na het request vrijgegeven');
        $this->assertTrue(Database::usePersistentConnection('pgsql:host=x;dbname=y'), 'andere drivers blijven zoals ze staan');
        unlink($this->dir . '/maintenance.flag');
        $this->assertTrue(Database::usePersistentConnection($dsn), 'onderhoud uit: weer persistent');
    }

    public function testAccessIsNietPersistentVlakNaEenSchrijfactie(): void
    {
        $dsn = self::ACCESS . 'C:\\x\\data.mdb';
        Database::noteWrite($dsn);
        $this->assertFalse(Database::usePersistentConnection($dsn));
        @unlink(Database::writeStampFile($dsn));
        @rmdir(dirname(Database::writeStampFile($dsn)));
        @rmdir(dirname(Database::writeStampFile($dsn), 2));
        $this->assertTrue(Database::usePersistentConnection($dsn));
    }

    public function testHetVrijgevenStaatBijDeDatabaseBackupEnNietBijHetOnderhoudsscherm(): void
    {
        $backup = (string) file_get_contents(dirname(__DIR__) . '/tools/tools_backup.php');
        $onderhoud = (string) file_get_contents(dirname(__DIR__) . '/tools/tools_maintenance.php');
        $this->assertStringContainsString('DatabaseRelease::release(', $backup);
        $this->assertStringContainsString('DatabaseRelease::status()', $backup);
        $this->assertStringContainsString("'release_off'", $backup);
        $this->assertStringNotContainsString('DatabaseRelease::', $onderhoud, 'het onderhoudsscherm verwijst alleen naar de backup-tool');
        $this->assertStringContainsString('tools_backup.php', $onderhoud);
    }
    public function testInGebruikAlleenAlsEenProcesHemOpenHeeft(): void
    {
        $db = $this->dir . DIRECTORY_SEPARATOR . 'data.mdb';
        $this->assertFalse(DatabaseRelease::inUse($db), 'geen vergrendelingsbestand: vrij');
        file_put_contents(DatabaseRelease::lockFile($db), 'achtergebleven');
        $this->assertFalse(DatabaseRelease::inUse($db), 'een achtergebleven vergrendelingsbestand telt niet');
        $this->assertFalse(is_file(DatabaseRelease::lockFile($db)), 'en is opgeruimd');

        $this->requireExtensions('pdo_odbc');
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Access-driver alleen op Windows');
        }
        copy(dirname(__DIR__, 2) . '/src/resources/access-engine.mdb', $db);
        $open = new \PDO('odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=' . $db);
        $this->assertTrue(DatabaseRelease::inUse($db), 'open: in gebruik');
        $open = null;
        $this->assertFalse(DatabaseRelease::inUse($db), 'weer dicht: vrij');
    }

    public function testTerugzettenWeigertEenAccessDatabaseDieInGebruikIs(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/tools/tools_backup.php');
        $a = strpos($bron, 'function restoreFileDatabase(');
        $b = strpos($bron, 'if (file_exists($targetPath)) {', $a);
        $stuk = substr($bron, $a, $b - $a);
        $this->assertStringContainsString('DatabaseRelease::inUse($targetPath)', $stuk, 'controle vóór de veiligheidskopie en het overschrijven');
        $this->assertStringContainsString("return ['success' => false", $stuk);
    }
}
