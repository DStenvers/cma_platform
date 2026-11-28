<?php
/**
 * SqlProcessorLegacyParityTest — de SQL-processor geeft op een echte database dezelfde rijen als de bestaande regels van SQL::processSQL().
 *
 * Run with: php cma/tests/TestRunner.php SqlProcessorLegacyParityTest
 *
 * Elke Access-query gaat twee keer door SQL::processSQL() voor een SQLite-verbinding: één keer met de oude regels (SQL_PROCESSOR=legacy,
 * de standaard) en één keer met SQL_PROCESSOR=processor (de SQL-processor leest de query en schrijft hem uit). Beide uitkomsten draaien op
 * dezelfde SQLite-database; de rijen moeten gelijk zijn. De tekst mag verschillen (de processor zet namen in [blokhaken], de oude regels
 * laten ze staan): het gaat om wat de database ervan maakt.
 *
 * Zonder processor-instelling verandert er niets voor bestaande sites; deze test bewaakt dat aanzetten hetzelfde uitkomt.
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';

use App\Library\SQL;

class SqlProcessorLegacyParityTest extends TestCase
{
    private \PDO $pdo;
    private ?string $oudeWaarde = null;

    public function setUp(): void
    {
        $this->oudeWaarde = getenv('SQL_PROCESSOR') === false ? null : (string) getenv('SQL_PROCESSOR');
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $vandaag = date('Y-m-d');
        $this->pdo->exec("
            CREATE TABLE tblKlant (ID INTEGER PRIMARY KEY, Naam TEXT, Plaats TEXT, Actief INTEGER, Korting REAL, Geboren TEXT);
            CREATE TABLE tblOrder (ID INTEGER PRIMARY KEY, fkKlant INTEGER, Datum TEXT, Totaal REAL);
            CREATE TABLE tblRegel (ID INTEGER PRIMARY KEY, fkOrder INTEGER, Aantal INTEGER);
            INSERT INTO tblKlant VALUES (1,'Jansen','Utrecht',1,0.0,'1980-05-17'),(2,'O''Brien','Zwolle',0,5.5,'1975-12-01'),(3,'De Vries',NULL,1,NULL,'1990-01-31'),(4,'Bakker','',1,2.0,NULL);
            INSERT INTO tblOrder VALUES (1,1,'2026-01-02',100.0),(2,1,'2026-02-03',50.0),(3,2,'2026-03-04',75.0),(4,3,'$vandaag',20.0);
            INSERT INTO tblRegel VALUES (1,1,2),(2,1,1),(3,2,5),(4,4,1);
        ");
    }

    public function tearDown(): void
    {
        $this->zet($this->oudeWaarde);
    }

    private function zet(?string $waarde): void
    {
        $waarde === null ? putenv('SQL_PROCESSOR') : putenv('SQL_PROCESSOR=' . $waarde);
    }

    /** @return array{0:array|string,1:string} rijen (gesorteerd) of de foutmelding, en de SQL die draaide */
    private function draai(string $accessSql, ?string $instelling): array
    {
        $this->zet($instelling);
        $sql = SQL::processSQL($this->pdo, $accessSql);
        try {
            $rijen = array_map('json_encode', $this->pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC));
            sort($rijen);
            return [$rijen, $sql];
        } catch (\Throwable $e) {
            return ['FOUT: ' . $e->getMessage(), $sql];
        }
    }

    /** @return string[] */
    private function queries(): array
    {
        return [
            'SELECT Naam, Plaats FROM tblKlant',
            "SELECT Naam FROM tblKlant WHERE Plaats = 'Utrecht' OR Plaats Is Null",
            "SELECT Naam FROM tblKlant WHERE Naam LIKE '%an%' ORDER BY Naam DESC",
            'SELECT TOP 2 Naam FROM tblKlant ORDER BY Naam',
            'SELECT DISTINCT Actief FROM tblKlant',
            'SELECT DISTINCTROW Actief FROM tblKlant',
            'SELECT Naam FROM tblKlant WHERE Actief = -1',
            'SELECT Naam FROM tblKlant WHERE Actief = True',
            'SELECT Naam FROM tblKlant WHERE Actief <> False',
            'SELECT UCase(Naam) AS u, LCase(Naam) AS l, Len(Naam) AS n, Mid(Naam, 2, 3) AS m FROM tblKlant',
            "SELECT Naam & ' - ' & Plaats AS beschrijving FROM tblKlant WHERE Plaats <> ''",
            'SELECT Naam, IIf(Actief = 1, "ja", "nee") AS a FROM tblKlant',
            'SELECT Nz(Korting, 0) AS k FROM tblKlant',
            'SELECT Chr(65) & Naam AS x FROM tblKlant',
            'SELECT tblKlant.Naam, tblOrder.Totaal FROM tblKlant INNER JOIN tblOrder ON tblKlant.ID = tblOrder.fkKlant',
            'SELECT tblKlant.Naam, tblOrder.Totaal, tblRegel.Aantal FROM (tblKlant INNER JOIN tblOrder ON tblKlant.ID = tblOrder.fkKlant) LEFT JOIN tblRegel ON tblOrder.ID = tblRegel.fkOrder',
            'SELECT tblKlant.Naam, Count(tblOrder.ID) AS n, Sum(tblOrder.Totaal) AS som FROM tblKlant LEFT JOIN tblOrder ON tblKlant.ID = tblOrder.fkKlant GROUP BY tblKlant.Naam',
            'SELECT tblKlant.Naam FROM tblKlant LEFT JOIN tblOrder ON tblKlant.ID = tblOrder.fkKlant GROUP BY tblKlant.Naam HAVING Count(tblOrder.ID) > 1',
            'SELECT Naam FROM tblKlant WHERE EXISTS (SELECT 1 FROM tblOrder WHERE tblOrder.fkKlant = tblKlant.ID AND tblOrder.Totaal > 60)',
            'SELECT Naam FROM tblKlant WHERE ID IN (SELECT fkKlant FROM tblOrder WHERE Totaal >= 75)',
            'SELECT ID FROM tblOrder WHERE Datum >= #01/01/2026# AND Datum < #03/01/2026#',
            'SELECT ID FROM tblOrder WHERE Datum = Date()',
            'SELECT ID FROM tblOrder WHERE Datum <= Date() AND Datum > #01/01/2000#',
            'SELECT Naam FROM tblKlant WHERE Korting BETWEEN 1 AND 6',
            "SELECT Naam FROM tblKlant WHERE Naam = 'O''Brien'",
            'SELECT Naam FROM tblKlant WHERE Naam = "Jansen"',
            'SELECT Year(Geboren) AS j, Month(Geboren) AS m, Day(Geboren) AS d FROM tblKlant WHERE Geboren Is Not Null',
            "SELECT DateAdd('d', 7, Geboren) AS x FROM tblKlant WHERE Geboren Is Not Null",
            "SELECT DateDiff('d', Geboren, '2026-01-01') AS dagen FROM tblKlant WHERE Geboren Is Not Null",
            "SELECT Format(Geboren, 'dd-mm-yyyy') AS f FROM tblKlant WHERE Geboren Is Not Null",
            'SELECT Naam FROM tblKlant ORDER BY Plaats, Naam DESC',
            "SELECT 1 AS een, 'twee' AS twee, 3.5 AS drie FROM tblKlant WHERE ID = 1",
            "SELECT Naam FROM tblKlant WHERE Naam = 'met [haakjes] en LIMIT 9 erin'",
            "SELECT Naam FROM tblKlant WHERE Naam <> 'a & b' AND Naam <> 'x = -1'",
            'SELECT Naam FROM tblKlant WHERE Plaats Is Null UNION SELECT Naam FROM tblKlant WHERE ID = 1',
        ];
    }

    public function testDeProcessorGeeftOpSqliteDezelfdeRijenAlsDeOudeRegels(): void
    {
        $beter = [];
        foreach ($this->queries() as $i => $q) {
            [$oud, $oudSql] = $this->draai($q, null);
            [$nieuw, $nieuwSql] = $this->draai($q, 'processor');
            $this->zet(null);
            if (is_string($oud) && is_array($nieuw)) {
                // de oude regels laten deze query falen (bv. Year() bestaat niet in SQLite), de processor vertaalt hem: beter, geen regressie
                $beter[] = $q;
                continue;
            }
            $this->assertSame($oud, $nieuw, "query $i: $q\n  oude regels: $oudSql\n  processor:   $nieuwSql");
        }
        $this->assertSame(['SELECT Year(Geboren) AS j, Month(Geboren) AS m, Day(Geboren) AS d FROM tblKlant WHERE Geboren Is Not Null'], $beter,
            'alleen Year/Month/Day: de oude regels vertalen die niet voor SQLite, de processor wel');
    }

    public function testElkeQueryDraaitMetDeProcessor(): void
    {
        foreach ($this->queries() as $i => $q) {
            [$rijen] = $this->draai($q, 'processor');
            $this->zet(null);
            $this->assertTrue(is_array($rijen), "query $i draait niet met de processor: $q => " . (is_string($rijen) ? $rijen : ''));
        }
    }

    public function testStandaardBlijftDeSqlOngewijzigd(): void
    {
        $this->zet(null);
        $this->assertSame('SELECT [Naam] FROM tblKlant', SQL::processSQL($this->pdo, 'SELECT [Naam] FROM tblKlant'), 'zonder SQL_PROCESSOR rekent de oude vertaling');
        $this->zet('processor');
        $uit = SQL::processSQL($this->pdo, 'SELECT [Naam] FROM tblKlant');
        $this->zet(null);
        $this->assertSame("SELECT [Naam]\nFROM [tblKlant]", $uit, 'met SQL_PROCESSOR=processor loopt de query door de processor');
    }

    public function testEenStatementDatDeProcessorNietKentValtTerugOpDeOudeRegels(): void
    {
        $this->zet('processor');
        $sql = "INSERT INTO tblKlant (Naam) VALUES ('x')";
        $uit = SQL::processSQL($this->pdo, $sql);
        $this->zet(null);
        $this->assertSame(SQL::processSQL($this->pdo, $sql), $uit, 'alleen SELECT gaat door de processor; de rest blijft zoals het was');
        $this->zet('processor');
        $kapot = SQL::processSQL($this->pdo, 'SELECT Naam FROM tblKlant WHERE a = )');
        $this->zet(null);
        $this->assertSame(SQL::processSQL($this->pdo, 'SELECT Naam FROM tblKlant WHERE a = )'), $kapot, 'een SELECT die de processor niet leest: de oude regels');
    }

    public function testAccessVerbindingenWordenNooitDoorDeProcessorGehaald(): void
    {
        $this->zet('processor');
        $conn = StubConnection::create();
        $conn->setDriverName('odbc');
        $sql = 'SELECT Naam FROM tblKlant WHERE Actief = True';
        $uit = SQL::processSQL($conn, $sql);
        $this->zet(null);
        $this->assertSame(SQL::processSQL($conn, $sql), $uit, 'Access: ongewijzigd, ook met de processor aan');
        $this->assertStringContainsString('= -1', $uit);
    }
}
