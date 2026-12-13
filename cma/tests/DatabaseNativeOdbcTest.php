<?php
/**
 * openRS() leest op Access via een eigen native ODBC-verbinding als de site een DSN in de Application-globals zet (conn_data …).
 * Zonder die DSN probeert hij het niet (geen mislukte odbc_connect per aanroep), en met die DSN hergebruikt hij de verbinding binnen
 * het request: vanaf PHP 8.4 is dat een Odbc\Connection-object, geen resource.
 *
 *   php cma/tests/TestRunner.php DatabaseNativeOdbcTest
 */
require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/SchemaHelper.php';

use App\Library\Application;
use App\Library\Database;

class DatabaseNativeOdbcTest extends TestCase
{
    private string $kopie = '';
    private string $dsn = '';

    public function setUp(): void
    {
        $this->requireExtensions('pdo_odbc', 'odbc');
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Access-driver alleen op Windows');
        }
        $this->kopie = sys_get_temp_dir() . DIRECTORY_SEPARATOR . '_tmp_native_' . getmypid() . '_' . mt_rand() . '.mdb';
        copy(dirname(__DIR__, 2) . '/src/resources/access-engine.mdb', $this->kopie);
        $this->dsn = 'odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=' . $this->kopie;
        Database::initConnections(['data' => $this->dsn]);
        Database::getConnection('data')->exec('CREATE TABLE tblProef (ID COUNTER PRIMARY KEY, Naam TEXT(50))');
        Database::getConnection('data')->exec("INSERT INTO tblProef (Naam) VALUES ('een')");
        Database::closeAll(); // vastgelegd: de tests beginnen met een tabel in het bestand
        Database::initConnections(['data' => $this->dsn]);
    }

    public function tearDown(): void
    {
        Application::set('conn_data', '');
        Database::closeAll();
        if ($this->kopie !== '') {
            @unlink($this->kopie);
            @unlink(preg_replace('/\.mdb$/', '.ldb', $this->kopie));
        }
    }

    private function nativeVerbindingen(): array
    {
        $p = new \ReflectionProperty(Database::class, 'nativeOdbcConnections');
        return $p->getValue();
    }

    public function testZonderDsnGeenNativePoging(): void
    {
        Application::set('conn_data', '');
        @odbc_connect('Driver={Microsoft Access Driver (*.mdb, *.accdb)};Dbq=C:\\bestaat_niet_proef.mdb', '', '');
        $voor = odbc_errormsg();

        $rs = Database::openRS('SELECT Naam FROM tblProef', 'data');
        $this->assertSame('een', (string) $rs->Fields['Naam']);
        $this->assertSame($voor, odbc_errormsg(), 'geen odbc_connect geprobeerd (anders: gegevensbron niet gevonden)');
        $this->assertSame([], $this->nativeVerbindingen());
    }

    public function testMetDsnHergebruiktDeNativeVerbinding(): void
    {
        Application::set('conn_data', $this->dsn);
        $this->assertSame('een', (string) Database::openRS('SELECT Naam FROM tblProef', 'data')->Fields['Naam']);
        $eerste = $this->nativeVerbindingen();
        $this->assertCount(1, $eerste, 'native verbinding bewaard');
        Database::openRS('SELECT Naam FROM tblProef', 'data');
        $this->assertSame(array_values($eerste)[0], array_values($this->nativeVerbindingen())[0], 'dezelfde verbinding hergebruikt');

        Database::closeAll();
        $this->assertSame([], $this->nativeVerbindingen(), 'closeAll laat hem los');
        $this->assertTrue(@unlink($this->kopie), 'het bestand is daarna vrij');
        $this->kopie = '';
    }

    public function testNativeLeestWatDitRequestViaPdoSchreef(): void
    {
        Application::set('conn_data', $this->dsn);
        $tel = fn () => (int) Database::openRS('SELECT COUNT(*) AS n FROM tblProef', 'data')->Fields['n'];
        $this->assertSame(1, $tel(), 'native verbinding geopend');
        Database::execute("INSERT INTO tblProef (Naam) VALUES ('twee')");
        $this->assertSame(2, $tel(), 'de schrijfactie van zojuist is te zien');
        Database::execute("UPDATE tblProef SET Naam = 'drie' WHERE Naam = 'twee'");
        $this->assertSame('drie', (string) Database::openRS("SELECT Naam FROM tblProef WHERE Naam <> 'een'", 'data')->Fields['Naam']);
    }

    public function testSchemaHelperDeeltDeVerbindingEnZietEenNieuweKolom(): void
    {
        $this->assertSame(['ID', 'Naam'], array_column(\Cma\SchemaHelper::getColumns('data', 'tblProef'), 'name'));
        \Cma\SchemaHelper::getColumns('data', 'tblProef');
        $this->assertCount(1, $this->nativeVerbindingen(), 'één native verbinding voor alle opvragingen');

        Database::getConnection('data')->exec('ALTER TABLE tblProef ADD COLUMN Extra TEXT(10)');
        $this->assertSame(['ID', 'Naam', 'Extra'], array_column(\Cma\SchemaHelper::getColumns('data', 'tblProef'), 'name'), 'de kolom van zojuist');
    }
}
