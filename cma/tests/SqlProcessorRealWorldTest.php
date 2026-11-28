<?php
/**
 * SqlProcessorRealWorldTest — SQL zoals een Access-toepassing hem echt schrijft.
 *
 * Run with: php cma/tests/TestRunner.php SqlProcessorRealWorldTest
 *
 * Bron: de SQL-logs van een draaiende site (.logs/sql_queries.log, sql_deelnemers.log). Van de 453 verschillende, volledige SELECT-vormen
 * las de processor ze allemaal, op twee na die zelf kapot waren (een lege waarde: `fkOpleiding = )`; een logmarkering). De patronen
 * hieronder zijn daaruit geanonimiseerd (andere namen, geen waarden): elk is een constructie die in die logs voorkomt.
 *
 * Twee soorten controle per statement: (1) de processor leest het en schrijft het in elk dialect uit, en parseren van die uitvoer geeft
 * dezelfde SQL terug (stabiel); (2) de Access-uitvoer heeft de juiste haakjes bij de joins.
 *
 * testLogBestandenVanEenSite draait alleen als er een log bij de hand is (CMA_SQL_LOG_DIR of een .logs-map naast dit project) en neemt
 * dan ALLE volledige queries erin mee.
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';
require_once dirname(__DIR__) . '/classes/QueryBuilder.php';

use Cma\Sql\SqlParseException;
use Cma\SqlProcessor;

class SqlProcessorRealWorldTest extends TestCase
{
    private const DIALECTEN = ['access', 'sqlserver', 'sqlite', 'postgres'];

    /** @return string[] */
    private function patronen(): array
    {
        return [
            // aggregaat + Date() + Is Null + Or, haakjes zoals de Access-queryontwerper ze zet
            'SELECT DISTINCT Count(tblNieuwsKoppel.ID) AS Aantal, tblNieuws.ID, fkAfdeling FROM tblNieuws LEFT JOIN tblNieuwsKoppel ON tblNieuws.ID = tblNieuwsKoppel.fkNieuws WHERE (((tblNieuws.DatOnline) <= Date()) AND ((tblNieuws.DatOffline) > Date() Or (tblNieuws.DatOffline) Is Null))GROUP BY tblNieuws.ID, tblNieuws.DatOnline, tblNieuws.DatOffline, fkAfdeling',
            // geneste joins + een diep geneste WHERE + -1 voor True
            'SELECT DISTINCT Count(tblA.ID) AS n, tblN.ID FROM (tblN INNER JOIN tblG ON tblN.ID = tblG.fkN) LEFT JOIN tblA ON tblN.ID = tblA.fkN WHERE (((((tblN.Akkoord = -1) and (((tblN.DatOnline) <= Date()) AND ((tblN.DatOffline) > Date() Or (tblN.DatOffline) Is Null))) AND ( tblN.fkAfd = 0 or tblN.fkAfd = 1))) AND (tblG.fkDoel = 9989)) GROUP BY tblN.ID, tblN.DatOnline',
            // EXISTS-subquery in een WHERE
            'SELECT tblOD.fkOpl FROM tblOpl INNER JOIN tblOD ON tblOpl.ID = tblOD.fkOpl WHERE ((fkDocent = 4328 AND EXISTS (SELECT tblD.ID FROM tblD WHERE tblD.fkOpl = tblOpl.ID AND (tblD.cert IS NULL OR tblD.cert > date()))) AND (((tblOpl.sluit is null or tblOpl.sluit > date()) and (tblOpl.datOn <= date() or (tblOpl.datDoc is not null and tblOpl.datDoc <= date())))))',
            'SELECT a.x FROM tblA a WHERE NOT EXISTS (SELECT 1 FROM tblB b WHERE b.fk = a.ID)',
            // een join met een tabelgroep aan de rechterkant: wat Access zelf schrijft
            'SELECT tblDraai.Download AS PDF, tblOpl.Route, Count(tblDown.ID) AS Downloads, tblAg.ID FROM tblDraai RIGHT JOIN (tblOpl INNER JOIN ((tblAg LEFT JOIN tblDown ON tblAg.ID = tblDown.fkAg) LEFT JOIN tblDocPA ON tblAg.ID = tblDocPA.fkAg) ON tblOpl.ID = tblAg.fkOpl) ON tblDraai.ID = tblAg.fkDraai WHERE tblAg.bActief = -1 AND month(Datum) = 7 AND year(Datum) = 2026 GROUP BY tblDraai.Download, tblOpl.Route, tblAg.ID ORDER BY tblAg.Datum, tblAg.Tijd',
            // Format(), IIf(), Is Null Or ='', &, dubbele aanhalingstekens
            "SELECT TOP 10 ID, Format(datestamp, 'dd-mm hh:nn') AS stempel, Actie, IIf(Form Is Null Or Form='', 'geen', Form) AS Scherm FROM tblMon WHERE datestamp >= DateAdd('d', -7, Now()) ORDER BY ID DESC",
            'SELECT TOP 2000 tblT.id, [Naam] & " - " & LCase(Format([Datum],"dd MMM yyyy")) & " (" & [code] & ")" AS Descr FROM tblT',
            'SELECT iif(tblE.bActive=True and tblD.bActive=True, "Actief","Niet actief") as Status, tblE.ID FROM tblE INNER JOIN tblD ON tblE.ID = tblD.fkE',
            // UNION met constanten
            "select 0 as id, 'Onbekend' as tekst from tblX union select 3 as id, 'Niet gestart' as tekst from tblX union all select 4, 'Klaar' from tblX",
            // [haakjes] om namen met spaties, ORDER BY op een alias, LIKE, BETWEEN, IN
            "SELECT [ID], [user Login], [Full Name] AS Naam FROM [tbl Users] WHERE [user Level] IN (1, 2, 3) AND [Full Name] LIKE '%an%' AND [created] BETWEEN #01/01/2026# AND #12/31/2026# ORDER BY Naam",
            // HAVING, COUNT(*) en meerdere kolommen in GROUP BY
            'SELECT Actie, Count(*) AS cnt FROM tblMon WHERE datestamp >= DateValue(Now()) AND LogLevel = \'error\' GROUP BY Actie HAVING Count(*) > 2 ORDER BY Count(*) DESC',
            // veel joins achter elkaar
            'SELECT a.x FROM ((((tblA a INNER JOIN tblB b ON a.id = b.fk) INNER JOIN tblC c ON b.id = c.fk) LEFT JOIN tblD d ON c.id = d.fk) LEFT JOIN tblE e ON d.id = e.fk)',
            // de Access-functies die overal voorkomen
            'SELECT Left(Naam, 3) AS k, Mid(Naam, 2, 4) AS m, Len(Naam) AS l, Nz(Korting, 0) AS kz, Year(Datum) AS jaar, DateDiff(\'d\', Start, Eind) AS dagen FROM tblK',
            // een datum met tijd en een parameter
            'SELECT x FROM t WHERE d >= #11/28/2026 14:30:00# AND y = @waarde',
            // sorteren op een nummer en op meerdere kolommen
            'SELECT a, b FROM t ORDER BY 1 DESC, b',
        ];
    }

    public function testElkPatroonWordtGelezenEnStabielUitgeschreven(): void
    {
        foreach ($this->patronen() as $i => $sql) {
            try {
                $s = SqlProcessor::parse($sql);
            } catch (SqlParseException $e) {
                $this->assertTrue(false, 'patroon ' . $i . ' niet gelezen: ' . $e->getMessage());
                continue;
            }
            foreach (self::DIALECTEN as $d) {
                $een = SqlProcessor::render($s, $d);
                $twee = SqlProcessor::render(SqlProcessor::parse($een, $d), $d);
                $this->assertSame($een, $twee, 'patroon ' . $i . ' in ' . $d . ': parseren van de eigen uitvoer verandert niets');
            }
        }
    }

    public function testAccessUitvoerHeeftBijElkeJoinEenHaakje(): void
    {
        foreach ($this->patronen() as $i => $sql) {
            $s = SqlProcessor::parse($sql);
            $uit = SqlProcessor::render($s, 'access');
            $joins = preg_match_all('/\b(?:INNER|LEFT|RIGHT|FULL) JOIN\b/', $uit);
            $this->assertSame(substr_count($uit, '('), substr_count($uit, ')'), 'patroon ' . $i . ': haakjes in evenwicht');
            if ($joins > 0) {
                $from = substr($uit, strpos($uit, 'FROM '));
                $this->assertTrue(preg_match('/^FROM \(+/', $from) === 1, 'patroon ' . $i . ': Access begint de FROM met haakjes bij joins');
            }
        }
    }

    public function testTabelgroepAanDeRechterkantBlijftBehouden(): void
    {
        $s = SqlProcessor::parse($this->patronen()[4]);
        $this->assertSame('tblDraai', $s->from->name);
        $this->assertSame('RIGHT', $s->joins[0]->type);
        $this->assertNotNull($s->joins[0]->table->group, 'de groep (tblOpl INNER JOIN ...) blijft één operand');
        $this->assertSame('tblOpl', $s->joins[0]->table->group->base->name);
        $this->assertSame(['tblDraai', 'tblOpl', 'tblAg', 'tblDown', 'tblDocPA'], $s->tableNames(), 'tableNames() loopt ook door de groep');
        $access = SqlProcessor::render($s, 'access');
        $this->assertStringContainsString('RIGHT JOIN ([tblOpl] INNER JOIN (([tblAg] LEFT JOIN', $access, 'Access: elke groep krijgt één paar haakjes per join erin');
        $this->assertStringContainsString("FROM ([a]\nRIGHT JOIN ([b] INNER JOIN [c] ON [b].[i] = [c].[i]) ON [a].[i] = [b].[i])", SqlProcessor::render(SqlProcessor::parse('SELECT 1 FROM a RIGHT JOIN (b INNER JOIN c ON b.i = c.i) ON a.i = b.i'), 'access'), 'een groep met één join: één paar haakjes');
        $sqlite = SqlProcessor::render($s, 'sqlite');
        $this->assertStringContainsString('RIGHT JOIN ([tblOpl] INNER JOIN', $sqlite, 'de andere dialecten: de groep tussen haakjes, de joins er gewoon in');
        $this->assertNull(SqlProcessor::toDesigner($s), 'het ontwerp koppelt één tabel tegelijk: blijft SQL');
    }

    public function testExistsEnNotExists(): void
    {
        $s = SqlProcessor::parse($this->patronen()[3]);
        $this->assertSame(SqlExprNot(), $s->where->type);
        $this->assertStringContainsString('NOT EXISTS (SELECT', SqlProcessor::render($s, 'access'));
        $s = SqlProcessor::parse($this->patronen()[2]);
        $this->assertStringContainsString('EXISTS (SELECT', SqlProcessor::render($s, 'sqlserver'));
        $this->assertNull(SqlProcessor::toDesigner($s), 'subquery in de WHERE: blijft SQL');
    }

    public function testUnionEnUnionAll(): void
    {
        $s = SqlProcessor::parse($this->patronen()[8]);
        $this->assertCount(2, $s->unions);
        $this->assertSame([false, true], array_column($s->unions, 0));
        $sql = SqlProcessor::render($s, 'sqlite');
        $this->assertSame(1, substr_count($sql, "\nUNION\n"));
        $this->assertSame(1, substr_count($sql, "\nUNION ALL\n"));
        $this->assertNull(SqlProcessor::toDesigner($s), 'UNION blijft SQL');
        $pdo = new \PDO('sqlite::memory:');
        $this->assertSame([0, 3, 4], array_map(fn($r) => (int) $r['id'], $pdo->query("SELECT 0 AS id, 'a' AS t UNION SELECT 3, 'b' UNION ALL SELECT 4, 'c'")->fetchAll(\PDO::FETCH_ASSOC)));
    }

    public function testDatumMetTijdEnParameterKomenTerug(): void
    {
        $s = SqlProcessor::parse($this->patronen()[13]);
        $this->assertStringContainsString('>= #11/28/2026 14:30:00#', SqlProcessor::render($s, 'access'));
        $this->assertStringContainsString("'2026-11-28 14:30:00'", SqlProcessor::render($s, 'sqlserver'));
        $this->assertStringContainsString('= @waarde', SqlProcessor::render($s, 'postgres'));
    }

    public function testLogBestandenVanEenSite(): void
    {
        $dir = getenv('CMA_SQL_LOG_DIR') ?: '';
        if ($dir === '') {
            foreach ([dirname(__DIR__, 3) . '/adam/mijnrino_php/.logs', dirname(__DIR__, 2) . '/.logs'] as $kandidaat) {
                if (is_file($kandidaat . '/sql_queries.log')) { $dir = $kandidaat; break; }
            }
        }
        if ($dir === '' || !is_dir($dir)) {
            $this->markTestSkipped('zet CMA_SQL_LOG_DIR op een map met sql_queries.log (kolommen gescheiden door tabs, SQL als laatste)');
        }
        $gezien = [];
        $nietGelezen = [];
        $n = 0;
        foreach (glob($dir . '/sql_*.log') ?: [] as $bestand) {
            foreach (file($bestand, FILE_IGNORE_NEW_LINES) as $regel) {
                $kolommen = explode("\t", $regel);
                $sql = trim(preg_replace('/\s+/', ' ', (string) end($kolommen)));
                $sql = trim((string) preg_replace('/\s*\[ERROR\]\s*$/', '', $sql));
                if (!preg_match('/^SELECT\b/i', $sql)) { continue; }
                $vorm = preg_replace('/\b\d+\b/', '0', (string) preg_replace("/'(?:[^']|'')*'/", "''", $sql));
                if (isset($gezien[$vorm])) { continue; }
                $gezien[$vorm] = true;
                $n++;
                try {
                    $s = SqlProcessor::parse($sql);
                } catch (SqlParseException $e) {
                    // een query die zelf kapot is (een lege waarde: "= )") is geen fout van de processor
                    if (!preg_match('/=\s*\)|<>\s*\)|=\s*(?:AND|OR|ORDER|GROUP)\b|=\s*$/i', $sql)) {
                        $nietGelezen[] = substr($sql, 0, 120) . '  [' . $e->getMessage() . ']';
                    }
                    continue;
                }
                foreach (self::DIALECTEN as $d) {
                    $een = SqlProcessor::render($s, $d);
                    $this->assertSame($een, SqlProcessor::render(SqlProcessor::parse($een, $d), $d), $d . ' niet stabiel: ' . substr($sql, 0, 100));
                }
            }
        }
        $this->assertGreaterThan(0, $n, 'geen SELECT in de logs');
        $this->assertSame([], $nietGelezen, count($nietGelezen) . ' van ' . $n . ' queries niet gelezen');
    }
}

function SqlExprNot(): string
{
    return \Cma\Sql\SqlExpr::NOT;
}
