<?php
/**
 * SqlLegeWaardeTest — een vergelijking zonder waarde in een SELECT vindt niets, in plaats van een syntaxisfout.
 *
 * `where id=` ontstaat als een pagina zonder zijn parameter geopend wordt en de lege waarde rechtstreeks in de SQL staat. SQL::processSQL()
 * maakt er `id= null` van (SQL::emptyOperandAsNull()), precies wat SQL::postNumber('') had gegeven. Een UPDATE of INSERT met een lege
 * waarde blijft een fout.
 *
 * Run with: php cma/tests/TestRunner.php SqlLegeWaardeTest
 */

require_once __DIR__ . '/TestRunner.php';
cma_test_laad_autoload();

use App\Library\Database;
use App\Library\DatabaseException;
use App\Library\SQL;

class SqlLegeWaardeTest extends TestCase
{
    public function testEenLegeWaardeWordtNull(): void
    {
        $this->assertEquals('SELECT a FROM t where id= null', SQL::emptyOperandAsNull('SELECT a FROM t where id='));
        $this->assertEquals('SELECT id FROM d WHERE fkDeelnemer= null and fkHoofd=67', SQL::emptyOperandAsNull('SELECT id FROM d WHERE fkDeelnemer= and fkHoofd=67'));
        $this->assertEquals('SELECT a FROM t WHERE (b<> null) OR c>= null ORDER BY a', SQL::emptyOperandAsNull('SELECT a FROM t WHERE (b<>) OR c>= ORDER BY a'));
        $this->assertEquals('SELECT a FROM t WHERE id IN (null)', SQL::emptyOperandAsNull('SELECT a FROM t WHERE id IN ()'));
        $this->assertEquals('SELECT a FROM t WHERE x IN (SELECT y FROM u WHERE z= null)', SQL::emptyOperandAsNull('SELECT a FROM t WHERE x IN (SELECT y FROM u WHERE z=)'));
    }

    public function testEenVolledigeQueryBlijftGelijk(): void
    {
        foreach ([
            "SELECT a FROM t WHERE id=5 AND b<>'' AND c>=#2027-01-04# ORDER BY a",
            'SELECT a FROM t WHERE x IN (1,2) AND y=(SELECT max(z) FROM u)',
            'SELECT a, b FROM t',
        ] as $sql) {
            $this->assertEquals($sql, SQL::emptyOperandAsNull($sql));
        }
    }

    public function testTekstEnNamenTellenNietMee(): void
    {
        $sql = "SELECT a FROM t WHERE b='score =' AND [c=]=1 AND d='x = and y'";
        $this->assertEquals($sql, SQL::emptyOperandAsNull($sql), 'een = in tekst of een [naam] is geen lege vergelijking');
        $this->assertEquals("SELECT a FROM t WHERE b='x = ' AND c= null", SQL::emptyOperandAsNull("SELECT a FROM t WHERE b='x = ' AND c="));
    }

    public function testAlleenInEenSelect(): void
    {
        $this->assertEquals('UPDATE t SET a= WHERE id=1', SQL::emptyOperandAsNull('UPDATE t SET a= WHERE id=1'), 'een lege waarde schrijven blijft een fout');
        $this->assertEquals('DELETE FROM t WHERE id=', SQL::emptyOperandAsNull('DELETE FROM t WHERE id='), 'verwijderen zonder waarde blijft een fout');
    }

    public function testDeQueryLooptEnVindtNiets(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE t (id INTEGER, naam TEXT)');
        $pdo->exec("INSERT INTO t VALUES (1, 'een')");
        $this->assertNull(Database::getFieldValue($pdo, 'SELECT naam FROM t WHERE id=', 'naam'), 'geen fout, geen record');
        $this->assertSame('', Database::getIds($pdo, 'SELECT id FROM t WHERE id IN ()'));
        $this->assertEquals('een', Database::getFieldValue($pdo, 'SELECT naam FROM t WHERE id=1', 'naam'));
        $gooit = false;
        try {
            Database::executeOn($pdo, 'UPDATE t SET naam= WHERE id=1');
        } catch (DatabaseException $e) {
            $gooit = true;
        }
        $this->assertTrue($gooit, 'een UPDATE met een lege waarde gooit');
    }
}
