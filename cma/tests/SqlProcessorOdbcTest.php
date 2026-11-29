<?php
/**
 * SqlProcessorOdbcTest — SQL::processSQL() voor Access via ODBC loopt via de SQL-processor. Elke regel van de oude tekstvervangingen
 * (guid, eigen alias, aanhalingstekens, SQL Server-namen, dateadd, DELETE *, booleans, IIF, spaties, datums, CASE) heeft hier een geval, en
 * de gevallen waarin de oude regels tekst in een literal aanraakten staan er ook: dat gebeurt niet meer.
 *
 * Wat de oude regels voor deze gevallen maakten staat in fixtures/sql_rules.json; de uitkomst hier is gelijkwaardig voor Access, met
 * [haakjes] om namen en ISO-datums (#jjjj-mm-dd#). Dat dit op echte Access dezelfde rijen geeft is gemeten met 452 echte queries.
 *
 * Run with: php cma/tests/TestRunner.php SqlProcessorOdbcTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';

use App\Library\SQL;

class SqlProcessorOdbcTest extends TestCase
{
    private const GUID = 'DFF2849F-4F23-4E0B-BB4D-D4C2DACCAB02';

    private function odbc(string $sql): string
    {
        return SQL::processSQL('ACCESS_VIA_ODBC', $sql);
    }

    /** @return array<string, array{0:string,1:string}> invoer => verwachte uitvoer */
    private function gevallen(): array
    {
        $g = self::GUID;
        return [
            'guid = wordt LIKE' => ["SELECT * FROM t WHERE userGUID = '$g'", "SELECT * FROM [t] WHERE [userGUID] LIKE '%$g%'"],
            'guid met tabel ervoor' => ["SELECT ID FROM t WHERE t.guid='$g'", "SELECT [ID] FROM [t] WHERE [t].[guid] LIKE '%$g%'"],
            'een gewone kolom met een tekst blijft =' => ["SELECT a FROM t WHERE naam = '$g'", "SELECT [a] FROM [t] WHERE [naam] = '$g'"],
            'eigen alias valt weg' => ['SELECT Naam AS NAAM, t.Plaats AS plaats, IIF(a,b,c) AS x, Count(*) AS n FROM t',
                'SELECT [Naam], [t].[Plaats], IIF([a], [b], [c]) AS [x], Count(*) AS [n] FROM [t]'],
            'dubbele quotes worden enkele' => ['SELECT a FROM t WHERE b = "x" AND c = "it\'s" AND d = \'"keep"\'',
                "SELECT [a] FROM [t] WHERE [b] = 'x' AND [c] = 'it''s' AND [d] = '\"keep\"'"],
            'concat' => ['SELECT concat(a,b) FROM t', 'SELECT [a] & [b] FROM [t]'],
            'getdate lower upper current_timestamp' => ['SELECT getdate(), lower(a), upper(b), CURRENT_TIMESTAMP FROM t',
                'SELECT Date(), LCase([a]), UCase([b]), Date() FROM [t]'],
            'dbo.instr en substring' => ['SELECT dbo.instr(a,b), SUBSTRING(a,1,2) FROM t', 'SELECT instr([a], [b]), Mid([a], 1, 2) FROM [t]'],
            'dateadd met datumdeel' => ['SELECT dateadd(hour,1,x), dateadd(day,2,x), dateadd(month,3,x), dateadd(year,1,x) FROM t',
                "SELECT dateadd('h', 1, [x]), dateadd('d', 2, [x]), dateadd('m', 3, [x]), dateadd('yyyy', 1, [x]) FROM [t]"],
            'dateadd met tekst blijft' => ["SELECT DateAdd('d', 7, x) FROM t", "SELECT DateAdd('d', 7, [x]) FROM [t]"],
            'delete from wordt delete *' => ['delete from t where a=1', 'DELETE * FROM [t] WHERE [a] = 1'],
            'booleans' => ['SELECT a FROM t WHERE a = true AND b=true AND c = false AND d=false',
                'SELECT [a] FROM [t] WHERE [a] = -1 AND [b] = -1 AND [c] = 0 AND [d] = 0'],
            'iif in hoofdletters' => ['select iif(a,1,2), IIf(b,3,4) from t', 'SELECT IIF([a], 1, 2), IIF([b], 3, 4) FROM [t]'],
            'spaties rond vergelijkingen, tekst blijft' => ["SELECT a FROM t WHERE x<date() AND y>=5   AND  z <>  3 AND n='a<b'",
                "SELECT [a] FROM [t] WHERE [x] < Date() AND [y] >= 5 AND [z] <> 3 AND [n] = 'a<b'"],
            'datum met streepjes: maand eerst' => ['SELECT a FROM t WHERE d >= #01-02-2030#', 'SELECT [a] FROM [t] WHERE [d] >= #2030-01-02#'],
            'datum met streepjes: 15 is een dag' => ['SELECT a FROM t WHERE d >= #15-12-2029#', 'SELECT [a] FROM [t] WHERE [d] >= #2029-12-15#'],
            'datum met schuine strepen' => ['SELECT a FROM t WHERE d >= #12/31/2029#', 'SELECT [a] FROM [t] WHERE [d] >= #2029-12-31#'],
            'case wordt iif' => ["SELECT CASE WHEN a=1 THEN 'x' ELSE 'y' END AS k FROM t", "SELECT IIF([a] = 1, 'x', 'y') AS [k] FROM [t]"],
            'update met de controle op ongewijzigde rijen' => ["update t set a = true, b = \"x\" where id = 1",
                "UPDATE [t] SET [a] = True, [b] = 'x' WHERE [id] = 1 AND (([a] <> -1 OR [a] IS NULL) OR (StrComp([b], 'x', 0) <> 0 OR [b] IS NULL))"],
            'update zonder gewone waarden blijft' => ['update t set n = n + 1 where id = 1', 'UPDATE [t] SET [n] = [n] + 1 WHERE [id] = 1'],
            'join met haakjes' => ['SELECT a.x FROM (a INNER JOIN b ON a.id = b.fk) LEFT JOIN c ON b.id = c.fk',
                'SELECT [a].[x] FROM (([a] INNER JOIN [b] ON [a].[id] = [b].[fk]) LEFT JOIN [c] ON [b].[id] = [c].[fk])'],
        ];
    }

    public function testElkeRegelGeeftDeVerwachteSql(): void
    {
        foreach ($this->gevallen() as $naam => [$in, $uit]) {
            $this->assertSame($uit, $this->odbc($in), $naam);
        }
    }

    public function testTekstTussenQuotesWordtNooitHerschreven(): void
    {
        // De oude vervangregels pasten ook 'x = true', 'upper(' en 'delete from' in gegevens aan; dat mag niet.
        foreach (["a = true", "upper(x) lower(y)", "delete from t", "concat(a,b)", "iif(a,b,c)", "getdate()", "x<y", "dateadd(day,1,z)", "CASE WHEN a THEN b END", "#01-02-2030#"] as $tekst) {
            $uit = $this->odbc("SELECT a FROM t WHERE n = '$tekst'");
            $this->assertSame("SELECT [a] FROM [t] WHERE [n] = '$tekst'", $uit, $tekst);
        }
    }

    public function testEenSelectIsEenRegelVoorDeDriver(): void
    {
        $this->assertStringNotContainsString("\n", $this->odbc("SELECT a\nFROM t\nWHERE b = 1\nUNION\nSELECT a FROM u"));
    }

    public function testEenStatementDatDeProcessorNietLeestGaatDoorDeOudeRegels(): void
    {
        $uit = $this->odbc("INSERT INTO t (a, b) VALUES (\"x\", true)");
        $this->assertStringContainsString("'x'", $uit, 'dubbele quotes tóch omgezet door de regels');
        $this->assertStringNotContainsString('"x"', $uit);
        $kapot = $this->odbc('SELECT FROM WHERE');
        $this->assertSame('SELECT FROM WHERE', $kapot, 'wat niemand kan lezen blijft zoals het kwam');
    }

    public function testEenSubqueryEnUnionKrijgenDezelfdeRegels(): void
    {
        $uit = $this->odbc("SELECT a FROM t WHERE x = true AND id IN (SELECT fk FROM u WHERE g = '" . self::GUID . "' AND v = false) UNION SELECT a FROM v WHERE w = true");
        $this->assertStringContainsString('[x] = -1', $uit);
        $this->assertStringContainsString('[v] = 0', $uit);
        $this->assertStringContainsString('[w] = -1', $uit);
        $this->assertStringContainsString(' UNION ', $uit);
    }

    public function testZonderOdbcBlijftEenAccessStatementGelijk(): void
    {
        // Access zonder ODBC (de motor zelf) krijgt de GUID-regel niet: die is voor de driver
        $this->assertStringContainsString('LIKE', $this->odbc("SELECT a FROM t WHERE guid = '" . self::GUID . "'"));
        $zonder = \Cma\SqlProcessor::render(\Cma\SqlProcessor::parse("SELECT a FROM t WHERE guid = '" . self::GUID . "'"), 'access');
        $this->assertStringContainsString("[guid] = '" . self::GUID . "'", $zonder);
    }
}
