<?php
/**
 * A text of more than 4000 bytes as a parameter for Access: PDO_ODBC would store it as 8000 characters, cut off or filled up with other
 * memory contents, without an error. Database puts such a text in the SQL as a literal (langeParamsInSql()).
 *
 * Run with: php tests/TestRunner.php DatabaseLangeTekstTest
 */
require_once __DIR__ . '/TestRunner.php';

use App\Library\Database;

class DatabaseLangeTekstTest extends TestCase
{
    public function testKorteTekstBlijftGebonden(): void
    {
        $kort = str_repeat('a', 4000);
        $this->assertSame(['UPDATE t SET a=? WHERE id=?', [$kort, 3]], Database::langeParamsInSql('UPDATE t SET a=? WHERE id=?', [$kort, 3]));
    }

    public function testLangeTekstWordtLiteralEnDeRestBlijftGebonden(): void
    {
        $lang = str_repeat("o'k ", 1001);
        [$sql, $params] = Database::langeParamsInSql("INSERT INTO t (a, [b?], c, d) VALUES (?, 'x?''?', ?, ?)", ['een', $lang, null]);
        $this->assertSame("INSERT INTO t (a, [b?], c, d) VALUES (?, 'x?''?', '" . str_replace("'", "''", $lang) . "', ?)", $sql);
        $this->assertSame(['een', null], $params);
    }

    public function testParametersOpNaam(): void
    {
        $lang = str_repeat('b', 4001);
        $this->assertSame(["UPDATE t SET a='$lang' WHERE id=:id AND x=':a'", ['id' => 3]],
            Database::langeParamsInSql("UPDATE t SET a=:a WHERE id=:id AND x=':a'", ['a' => $lang, 'id' => 3]));
    }

    public function testBackslashVoorEenAanhalingsteken(): void
    {
        $this->assertSame("'c' & String(2, Chr(92)) & '''d' & String(1, Chr(92)) & ''", Database::odbcLiteral("c\\\\'d\\", 80300));
        $this->assertSame("'c\\\\''d\\'", Database::odbcLiteral("c\\\\'d\\", 80400));
    }

    public function testNaastEenLangeTekstDieAlInDeSqlStaat(): void
    {
        $inSql = "'" . str_repeat("ja ''?'' ", 100000) . "'";
        [$sql, $params] = Database::langeParamsInSql("UPDATE t SET a = $inSql, b = ? WHERE id = ?", [str_repeat('b', 5000), 7]);
        $this->assertSame("UPDATE t SET a = $inSql, b = '" . str_repeat('b', 5000) . "' WHERE id = ?", $sql);
        $this->assertSame([7], $params);
    }

    public function testZonderPlaatsEenFout(): void
    {
        try {
            Database::langeParamsInSql("UPDATE t SET a='?'", [str_repeat('d', 5000)]);
            $this->assertTrue(false, 'had een fout moeten geven');
        } catch (\RuntimeException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'parameter 0'));
        }
    }

    /** The round trip itself, on a copy of a real Access file: only with pdo_odbc and CMA_TEST_ACCESS_MDB=<path to an .mdb> (which is only read). */
    public function testRondjeDoorAccess(): void
    {
        $bron = (string) getenv('CMA_TEST_ACCESS_MDB');
        if ($bron === '' || !extension_loaded('pdo_odbc')) {
            $this->markTestSkipped('CMA_TEST_ACCESS_MDB is niet gezet of pdo_odbc ontbreekt');
            return;
        }
        $bestand = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'langetekst_' . getmypid() . '.mdb';
        $this->assertTrue(copy($bron, $bestand), 'kopie van het Access-bestand');
        $conn = new \PDO('odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};DBQ=' . $bestand, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        try {
            $conn->exec('CREATE TABLE langetekst (id INTEGER, a LONGTEXT, b VARCHAR(50))');
            $teksten = ['leeg' => '', 'null' => null];
            foreach ([4000, 4001, 7999, 8000, 8001, 70000, 600000] as $n) {
                $teksten["$n tekens"] = mb_substr(str_repeat("Zeg ’t: \"ja\" of 'nee'? 100% [a] #b# :c \\ é\r\n", intdiv($n, 40) + 1), 0, $n);
            }
            $teksten['json'] = json_encode(array_fill(0, 400, ['pad' => "C:\\x\\'y'\\", 'vraag' => 'hé?']), JSON_UNESCAPED_UNICODE);
            $id = 0;
            foreach ($teksten as $wat => $tekst) {
                $id++;
                Database::executeOn($conn, 'INSERT INTO langetekst (id, a, b) VALUES (?, ?, ?)', [$id, $tekst, "b?'$id"]);
                $rij = Database::fetchOne('SELECT a, b FROM langetekst WHERE id = ?', [$id], $conn);
                $this->assertTrue($rij['a'] === $tekst, "$wat: heel terug uit de database");
                $this->assertSame("b?'$id", $rij['b'], "$wat: de andere parameter");
            }
            $oud = "x\\\\'y'\\";
            $this->assertSame($oud, $conn->query('SELECT ' . Database::odbcLiteral($oud, 80300) . ' AS a FROM langetekst WHERE id = 1')->fetchColumn(), 'de schrijfwijze voor oudere PHP');
        } finally {
            $conn = null;
            gc_collect_cycles();
            @unlink($bestand);
        }
    }
}
