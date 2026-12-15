<?php
/**
 * DatabaseRecordArrayTest — getRecordArray() geeft de rijen in de volgorde van ASP's GetRows: [kolom][rij].
 *
 *   php cma/tests/TestRunner.php DatabaseRecordArrayTest
 *
 * Geconverteerde ASP-code leest $a[0][0] (eerste kolom, eerste rij) en $a[1][0] (tweede kolom). De functie gaf rijen met
 * kolomnamen terug ([rij]['Naam']), zodat zo'n index nooit bestond: elke waarde was leeg, ook als het record er was, en
 * het PHP-logboek kreeg per veld een "Undefined array key". Ook negeerde hij de opgegeven verbinding.
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\Database;

class DatabaseRecordArrayTest extends TestCase
{
    private function db(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);   // zoals de verbindingen van de site
        $pdo->exec('CREATE TABLE p (Naam TEXT, Achternaam TEXT, Email TEXT)');
        return $pdo;
    }

    public function testKolomEerstDanRij(): void
    {
        $pdo = $this->db();
        $pdo->exec("INSERT INTO p VALUES ('Anna de Vries', 'Vries', 'a@voorbeeld.nl'), ('Bram Jansen', 'Jansen', NULL)");
        $a = Database::getRecordArray($pdo, 'SELECT Naam, Achternaam, Email FROM p ORDER BY Naam');
        $this->assertSame('Anna de Vries', $a[0][0], 'eerste kolom, eerste rij');
        $this->assertSame('Vries', $a[1][0], 'tweede kolom, eerste rij');
        $this->assertSame('Bram Jansen', $a[0][1], 'eerste kolom, tweede rij');
        $this->assertNull($a[2][1], 'een lege waarde blijft null, de rij telt mee');
        $this->assertCount(3, $a, 'één array per kolom');
        $this->assertCount(2, $a[0], 'met een waarde per rij');
    }

    public function testZonderRijenEenLegeArray(): void
    {
        $this->assertSame([], Database::getRecordArray($this->db(), 'SELECT Naam FROM p'));
    }

    public function testEenFouteQueryValtLuid(): void
    {
        $gegooid = false;
        $log = (string) ini_get('error_log');
        ini_set('error_log', sys_get_temp_dir() . '/DatabaseRecordArrayTest_' . getmypid() . '.log');   // de foutregel hoort in het logboek, niet in de testuitvoer
        try {
            Database::getRecordArray($this->db(), 'SELECT Bestaatniet FROM p');
        } catch (\Throwable $e) {
            $gegooid = true;
        } finally {
            @unlink((string) ini_get('error_log'));
            ini_set('error_log', $log);
        }
        $this->assertTrue($gegooid, 'een mislukte query is geen lege uitkomst');
    }
}
