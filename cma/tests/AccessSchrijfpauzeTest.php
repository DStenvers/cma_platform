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
        foreach (glob(Database::writeMomentsFile(self::DSN, '*')) ?: [] as $dag) {
            @unlink($dag);
        }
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

    /**
     * De lege transactie zet de autocommit uit; de ODBC-driver weigert dat zolang er een resultaat openstaat (HY011, "Attribute cannot be
     * set now", ruim 100 keer per dag in het log). Aan het eind van het request gaan de open resultaten daarom eerst dicht; midden in het
     * request (closeAll, nativeOdbc) niet, want daar kan code een resultaat nog doorlopen.
     */
    public function testAanHetEindGaanOpenResultatenEerstDicht(): void
    {
        $pdo = $this->sqlite();
        $pdo->exec('CREATE TABLE t (a INT)');
        $pdo->exec('INSERT INTO t (a) VALUES (1), (2), (3)');
        $pdo->legVast();

        $pdo->exec('UPDATE t SET a = a + 10');
        $leest = $pdo->query('SELECT a FROM t ORDER BY a');
        $leest->fetch();
        AccessPdo::legAllesVast();
        $this->assertSame(12, (int) $leest->fetchColumn(), 'midden in het request blijft een open resultaat leesbaar');

        $pdo->exec('UPDATE t SET a = a + 10');
        $open = $pdo->query('SELECT a FROM t ORDER BY a');
        $open->fetch();
        $voorbereid = $pdo->prepare('SELECT a FROM t WHERE a > ?');   // nooit uitgevoerd: geen resultaat, geen fout
        AccessPdo::legAllesVastAanHetEind();
        $this->assertFalse($open->fetch(), 'aan het eind is het open resultaat gesloten');
        $this->assertFalse($pdo->inTransaction(), 'en vastgelegd, zonder open transactie');
        unset($voorbereid);
    }

    /**
     * Een tweede AccessPdo op dezelfde DSN (na Database::closeAll() midden in het request vraagt de volgende query een nieuwe) deelt de
     * blijvende handle: een open resultaat van het eerste object blokkeerde het vastleggen van het tweede (HY011 aan het eind van het
     * request). Aan het eind gaan de resultaten van elk object op die DSN dicht.
     */
    public function testAanHetEindOokDeResultatenVanEenAnderObjectOpDezelfdeDsn(): void
    {
        $eerste = $this->sqlite();
        $eerste->exec('CREATE TABLE t (a INT)');
        $eerste->exec('INSERT INTO t (a) VALUES (1), (2)');
        AccessPdo::legAllesVast();
        $open = $eerste->query('SELECT a FROM t ORDER BY a');
        $open->fetch();

        $tweede = $this->sqlite();
        $tweede->exec('CREATE TABLE u (b INT)');
        $anders = new AccessPdo('sqlite::memory:');
        $anders->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $anders->volgSchrijfacties('odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=C:\\proef\\ander.mdb');
        $anders->exec('CREATE TABLE v (c INT)');
        $anders->exec('INSERT INTO v (c) VALUES (1), (2)');
        $opEenAnderBestand = $anders->query('SELECT c FROM v ORDER BY c');
        $opEenAnderBestand->fetch();

        $tweede->legVast(true);
        $this->assertFalse($open->fetch(), 'het open resultaat van het eerste object is gesloten');
        $this->assertSame(2, (int) $opEenAnderBestand->fetchColumn(), 'een resultaat op een ander bestand blijft open');
        @unlink(Database::writeStampFile('odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=C:\\proef\\ander.mdb'));
    }

    /** Hetzelfde met de echte Access-driver en een blijvende verbinding, in een eigen proces (dan laat de handle het bestand daarna los). */
    public function testAccessTweeObjectenOpEenBlijvendeVerbinding(): void
    {
        $mdb = (string) getenv('CMA_TEST_ACCESS_MDB');
        if ($mdb === '' || !is_file($mdb) || !in_array('odbc', PDO::getAvailableDrivers(), true) || cma_test_autoload() === null) {
            $this->markTestSkipped('zet CMA_TEST_ACCESS_MDB op een .mdb (met pdo_odbc) om tegen Access te proeven');
        }
        $kopie = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_accesspdo_twee_' . getmypid() . '.mdb';
        copy($mdb, $kopie);
        $log = $kopie . '.log';
        $script = 'require ' . var_export(cma_test_autoload(), true) . ';'
            . '\\App\\Library\\DatabaseRelease::useRoot(' . var_export($this->root, true) . ');'
            . 'ini_set("error_log", ' . var_export($log, true) . ');'
            . '$dsn = "odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=" . ' . var_export($kopie, true) . ';'
            . '$maak = function () use ($dsn) { $c = new \\App\\Library\\AccessPdo($dsn, null, null, [PDO::ATTR_PERSISTENT => true]);'
            . ' $c->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $c->volgSchrijfacties($dsn); return $c; };'
            . '$eerste = $maak(); $eerste->exec("CREATE TABLE proef_twee (a INTEGER)"); $eerste->exec("INSERT INTO proef_twee (a) VALUES (1)");'
            . '\\App\\Library\\AccessPdo::legAllesVast();'
            . '$open = $eerste->query("SELECT a FROM proef_twee"); $open->fetch();'
            . '$tweede = $maak(); $tweede->exec("INSERT INTO proef_twee (a) VALUES (2)");'
            . '\\App\\Library\\AccessPdo::legAllesVastAanHetEind();';
        try {
            // Zonder shell (een array): escapeshellarg() haalt op Windows de dubbele aanhalingstekens uit het script.
            $proces = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pijpen);
            $uitvoer = stream_get_contents($pijpen[1]) . stream_get_contents($pijpen[2]);
            fclose($pijpen[1]);
            fclose($pijpen[2]);
            $code = proc_close($proces);
            $this->assertSame(0, $code, 'het proces liep: ' . $uitvoer);
            $this->assertFalse(is_file($log) && str_contains((string) file_get_contents($log), '[AccessPdo]'),
                'geen "Attribute cannot be set now": ' . (is_file($log) ? (string) file_get_contents($log) : ''));
            $vers = new PDO('odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=' . $kopie);
            $this->assertSame(2, (int) $vers->query('SELECT COUNT(*) FROM proef_twee')->fetchColumn(), 'beide schrijfacties staan in het bestand');
            unset($vers);
        } finally {
            @unlink($log);
            @unlink($kopie);
        }
    }

    /** Hetzelfde met de echte Access-driver, op een kopie van CMA_TEST_ACCESS_MDB (Windows-PHP met pdo_odbc). */
    public function testAccessLegtVastMetEenOpenResultaat(): void
    {
        $mdb = (string) getenv('CMA_TEST_ACCESS_MDB');
        if ($mdb === '' || !is_file($mdb) || !in_array('odbc', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('zet CMA_TEST_ACCESS_MDB op een .mdb (met pdo_odbc) om tegen Access te proeven');
        }
        $kopie = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_accesspdo_' . getmypid() . '.mdb';
        copy($mdb, $kopie);
        $log = $kopie . '.log';
        $vorigeLog = ini_set('error_log', $log);
        try {
            $dsn = 'odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=' . $kopie;
            $pdo = new AccessPdo($dsn);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->volgSchrijfacties($dsn);
            $pdo->exec('CREATE TABLE proef_open (a INTEGER)');
            $pdo->exec('INSERT INTO proef_open (a) VALUES (1)');
            $pdo->exec('INSERT INTO proef_open (a) VALUES (2)');
            $open = $pdo->query('SELECT a FROM proef_open');
            $open->fetch();
            AccessPdo::legAllesVast();   // midden in het request, met een open resultaat: geen regel, aan het eind opnieuw
            AccessPdo::legAllesVastAanHetEind();
            $this->assertFalse(is_file($log) && str_contains((string) file_get_contents($log), '[AccessPdo]'),
                'geen "Attribute cannot be set now": ' . (is_file($log) ? (string) file_get_contents($log) : ''));
            unset($open, $pdo);
            $vers = new PDO($dsn);
            $this->assertSame(2, (int) $vers->query('SELECT COUNT(*) FROM proef_open')->fetchColumn(), 'een verse verbinding ziet de schrijfacties');
            unset($vers);
        } finally {
            ini_set('error_log', (string) $vorigeLog);
            @unlink($log);
            @unlink($kopie);
        }
    }

    /**
     * Mislukt het vastleggen midden in het request (er staat een resultaat open), dan komt er geen regel in het log: het wordt aan het
     * eind en bij het verdwijnen van het object herhaald. Alleen als alles mislukt één regel.
     */
    public function testMisluktVastleggenWordtLaterHerhaald(): void
    {
        $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_accesspdo_herhaal_' . getmypid() . '.log';
        @unlink($log);
        $vorigeLog = ini_set('error_log', $log);
        $regels = static fn(): int => is_file($log) ? substr_count((string) file_get_contents($log), '[AccessPdo]') : 0;
        try {
            $stempel = Database::writeStampFile(self::DSN);
            $pdo = $this->weigerachtig(1);
            $pdo->exec('CREATE TABLE t (a INT)');
            @unlink($stempel);
            $this->assertFalse(AccessPdo::legAllesVast(), 'eerste poging mislukt');
            $this->assertTrue(is_file($stempel), 'de stempel staat er wel: de andere processen lezen vers');
            $this->assertTrue(AccessPdo::heeftOpenSchrijfacties(), 'blijft open');
            $this->assertTrue(AccessPdo::legAllesVast(true), 'tweede poging lukt');
            $this->assertFalse(AccessPdo::heeftOpenSchrijfacties(), 'klaar');
            $this->assertSame(0, $regels(), 'gelukt bij de herhaling: niets in het log');

            $pdo = $this->weigerachtig(2);
            $pdo->exec('CREATE TABLE t (a INT)');
            AccessPdo::legAllesVast();
            AccessPdo::legAllesVast(true);
            unset($pdo);
            $this->assertSame(0, $regels(), 'gelukt bij het verdwijnen: niets in het log');

            $eerste = $this->weigerachtig(99);
            $eerste->exec('CREATE TABLE t (a INT)');
            $tweede = $this->weigerachtig(0);
            unset($eerste);
            $this->assertTrue(AccessPdo::heeftOpenSchrijfacties(), 'een andere verbinding op dezelfde DSN neemt het over');
            $this->assertTrue(AccessPdo::legAllesVast(), 'en legt het vast');
            $this->assertSame(0, $regels(), 'overgenomen: niets in het log');
            unset($tweede);

            $pdo = $this->weigerachtig(99);
            $pdo->exec('CREATE TABLE t (a INT)');
            AccessPdo::legAllesVast();
            AccessPdo::legAllesVast(true);
            unset($pdo);
            $this->assertSame(1, $regels(), 'alles mislukt: één regel');
            $this->assertStringContainsString('Attribute cannot be set now', (string) file_get_contents($log));
            $this->assertFalse(AccessPdo::heeftOpenSchrijfacties(), 'niets blijft hangen');
        } finally {
            ini_set('error_log', (string) $vorigeLog);
            @unlink($log);
        }
    }

    /** Een verbinding waarop de eerste $keer pogingen om vast te leggen mislukken, zoals de ODBC-driver bij een open resultaat. */
    private function weigerachtig(int $keer): AccessPdo
    {
        $pdo = new class ('sqlite::memory:') extends AccessPdo {
            public int $keer = 0;
            protected function legeTransactie(): void
            {
                if ($this->keer-- > 0) {
                    throw new \PDOException('SQLSTATE[HY011]: Attribute cannot be set now');
                }
                parent::legeTransactie();
            }
        };
        $pdo->keer = $keer;
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->volgSchrijfacties(self::DSN);
        return $pdo;
    }

    /** Lukt het vastleggen niet, dan noemt de regel de pagina en de query's die de verbinding bezet houden, niet de waarden of de querystring. */
    public function testMeldingNoemtPaginaEnQuery(): void
    {
        $pdo = $this->sqlite();
        $pdo->exec('CREATE TABLE t (a INT)');
        $stmt = $pdo->prepare('SELECT a   FROM t WHERE a = ?');
        $stmt->execute([4321]);
        $vorige = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/proef.php?email=geheim';
        try {
            $tekst = (new \ReflectionClass(AccessPdo::class))->getMethod('herkomst')->invoke($pdo);
        } finally {
            if ($vorige === null) { unset($_SERVER['REQUEST_URI']); } else { $_SERVER['REQUEST_URI'] = $vorige; }
        }
        $this->assertTrue(str_contains($tekst, 'pagina: /proef.php;') && str_contains($tekst, 'SELECT a FROM t WHERE a = ?'), $tekst);
        $this->assertFalse(str_contains($tekst, 'geheim') || str_contains($tekst, '4321'), $tekst);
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
    /** Elk schrijfmoment staat ook in het dagbestand, hooguit één regel per seconde (een import schrijft er geen duizenden). */
    public function testSchrijfmomentenInHetDagbestand(): void
    {
        Database::noteWrite(self::DSN);
        Database::noteWrite(self::DSN);
        $dag = Database::writeMomentsFile(self::DSN, date('Y-m-d'));
        $this->assertTrue(is_file($dag), 'het dagbestand bestaat na een schrijfactie');
        $this->assertCount(1, file($dag, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 'twee schrijfacties binnen een seconde: één regel');
        file_put_contents(Database::writeStampFile(self::DSN), sprintf('%.6F', microtime(true) - 2));
        Database::noteWrite(self::DSN);
        $this->assertCount(2, file($dag, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 'na meer dan een seconde: een tweede regel');
    }

    /** Dagbestanden ouder dan 14 dagen gaan weg zodra er een nieuw dagbestand komt. */
    public function testOudeDagbestandenGaanWeg(): void
    {
        $oud = Database::writeMomentsFile(self::DSN, date('Y-m-d', strtotime('-20 days')));
        $recent = Database::writeMomentsFile(self::DSN, date('Y-m-d', strtotime('-3 days')));
        @mkdir(dirname($oud), 0775, true);
        file_put_contents($oud, "1\n");
        file_put_contents($recent, "1\n");
        Database::noteWrite(self::DSN);
        $this->assertFalse(is_file($oud), 'ouder dan 14 dagen: weg');
        $this->assertTrue(is_file($recent), 'drie dagen oud: blijft');
        $this->assertSame([date('Y-m-d'), date('Y-m-d', strtotime('-3 days'))], array_keys(Database::writeMomentDays(self::DSN)),
            'writeMomentDays(): de dagen met een dagbestand, nieuwste eerst');
    }

    /** Het aandeel van de werktijd zonder vaste verbinding: elk moment telt de pauze, overlappende pauzes één keer. */
    public function testAandeelZonderVasteVerbinding(): void
    {
        $this->zet('DB_PERSISTENT_WRITE_PAUSE', '15');
        $dag = '2026-01-05';
        $acht = (float) strtotime($dag . ' 08:00:00');
        $bestand = Database::writeMomentsFile(self::DSN, $dag);
        @mkdir(dirname($bestand), 0775, true);
        // 07:59:50 (loopt 5 s door in de werktijd), 09:00:00 en 09:00:10 (overlappen: 25 s), 18:00:05 (buiten de werktijd)
        file_put_contents($bestand, implode("\n", [$acht - 10, $acht + 3600, $acht + 3610, $acht + 36005]) . "\n");
        $r = Database::persistentPauseShare(self::DSN, $dag);
        $this->assertSame(2, $r['schrijfmomenten'], 'twee momenten binnen 8-18 uur');
        $this->assertSame(30, $r['seconden_uit'], '5 s + 25 s: overlap één keer');
        $this->assertSame(round(100 * 30 / 36000, 1), $r['aandeel_uit']);
        $leeg = Database::persistentPauseShare(self::DSN, '2026-01-06');
        $this->assertSame(0, $leeg['schrijfmomenten'], 'zonder dagbestand: geen momenten');
        $this->assertSame(0.0, $leeg['aandeel_uit']);
    }
}
