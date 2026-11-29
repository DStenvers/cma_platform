<?php
/**
 * SqlProcessorTest — de SQL-processor (Cma\SqlProcessor): SQL in onderdelen knippen en per dialect weer samenstellen.
 *
 * Run with: php cma/tests/TestRunner.php SqlProcessorTest
 *
 * Opbouw: tokenizer, parser (de structuur), renderer per dialect (en de SQL die eruit komt draait op een echte SQLite-database), de
 * vertaling van het ene dialect naar het andere, en de koppeling met de rapportontwerper (SqlDesignerMapper: WHERE als voorwaarden,
 * tabelaliassen, wat de ontwerper niet kan tonen en dus SQL blijft).
 */

require_once __DIR__ . '/TestRunner.php';
foreach ([dirname(__DIR__, 2) . '/vendor/autoload.php', dirname(__DIR__) . '/vendor/autoload.php'] as $__a) {
    if (is_file($__a)) { require_once $__a; break; }
}
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';

use Cma\Sql\SqlDialect;
use Cma\Sql\SqlExpr;
use Cma\Sql\SqlJoin;
use Cma\Sql\SqlParseException;
use Cma\Sql\SqlToken;
use Cma\Sql\SqlTokenizer;
use Cma\SqlProcessor;

class SqlProcessorTest extends TestCase
{
    private \PDO $pdo;

    public function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec("
            CREATE TABLE tblKlant (ID INTEGER PRIMARY KEY, Naam TEXT, Plaats TEXT, Actief INTEGER, Korting REAL);
            CREATE TABLE tblOrder (ID INTEGER PRIMARY KEY, fkKlant INTEGER, Datum TEXT, Totaal REAL);
            CREATE TABLE \"Order Details\" (ID INTEGER PRIMARY KEY, \"Unit Price\" REAL, fkOrder INTEGER);
            INSERT INTO tblKlant VALUES (1,'Jansen','Utrecht',1,0.0),(2,'O''Brien','Zwolle',0,5.5),(3,'De Vries',NULL,1,NULL),(4,'Bakker','',1,2.0);
            INSERT INTO tblOrder VALUES (1,1,'2026-01-02',100.0),(2,1,'2026-02-03',50.0),(3,2,'2026-03-04',75.0),(4,3,'2026-04-05',20.0);
            INSERT INTO \"Order Details\" VALUES (1, 9.5, 1),(2, 9.5, 2),(3, 4.0, 3);
        ");
    }

    private function kolom(string $sql, string $naam): array
    {
        return array_map(fn($r) => $r[$naam], $this->pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC));
    }

    // ---------- tokenizer ----------

    public function testTokenizerKentAlleSoortenTokens(): void
    {
        $t = SqlTokenizer::tokenize("SELECT [Order Details].[Unit Price], 'a''b', 12.5, #11/28/2026#, @p, a<=b -- c\n/* d */ FROM t;");
        $types = array_map(fn($x) => $x->type, $t);
        $this->assertSame(SqlToken::WORD, $types[0]);
        $this->assertSame('Order Details', $t[1]->value);
        $this->assertSame(SqlToken::QIDENT, $t[1]->type);
        $this->assertSame("a'b", $t[5]->value, 'een verdubbelde apostrof is een apostrof');
        $this->assertSame('12.5', $t[7]->value);
        $this->assertSame(SqlToken::DATE, $t[9]->type);
        $this->assertSame(SqlToken::PARAM, $t[11]->type);
        $this->assertSame('<=', $t[14]->value);
        $this->assertSame(SqlToken::EOF, end($t)->type);
    }

    public function testTrefwoordenInTekstEnNamenZijnGeenTrefwoorden(): void
    {
        $t = SqlTokenizer::tokenize("SELECT 'from where' AS [order by] FROM t");
        $woorden = array_values(array_filter(array_map(fn($x) => $x->type === SqlToken::WORD ? strtoupper($x->value) : null, $t)));
        $this->assertSame(['SELECT', 'AS', 'FROM', 'T'], $woorden);
    }

    public function testOpmerkingenVallenWeEnOnafgesloten(): void
    {
        $t = SqlTokenizer::tokenize("SELECT 1 -- weg\n/* ook weg */ + 2");
        $this->assertSame(['SELECT', '1', '+', '2', ''], array_map(fn($x) => $x->value, $t));
        foreach (["SELECT 'open", 'SELECT [open', 'SELECT #open', 'SELECT /* open'] as $slecht) {
            $gooit = false;
            try { SqlTokenizer::tokenize($slecht); } catch (SqlParseException $e) { $gooit = true; }
            $this->assertTrue($gooit, $slecht);
        }
    }

    // ---------- parser: structuur ----------

    public function testKolommenAliassenEnStar(): void
    {
        $s = SqlProcessor::parse("SELECT a, b AS x, [c d] y, t.* FROM t");
        $this->assertCount(4, $s->columns);
        $this->assertSame([null, 'x', 'y', null], array_map(fn($c) => $c->alias, $s->columns));
        $this->assertSame('c d', $s->columns[2]->expr->name);
        $this->assertSame('*', $s->columns[3]->expr->name);
        $this->assertTrue(SqlProcessor::parse('SELECT * FROM t')->star);
    }

    public function testDistinctTopLimitOffset(): void
    {
        $s = SqlProcessor::parse('SELECT DISTINCT TOP 5 a FROM t');
        $this->assertSame('DISTINCT', $s->distinct);
        $this->assertSame(5, $s->top);
        $s = SqlProcessor::parse('SELECT DISTINCTROW a FROM t');
        $this->assertSame('DISTINCTROW', $s->distinct);
        $s = SqlProcessor::parse('SELECT a FROM t LIMIT 10 OFFSET 20;');
        $this->assertSame([10, 20], [$s->limit, $s->offset]);
        $this->assertTrue(SqlProcessor::parse('SELECT TOP 10 PERCENT a FROM t')->topPercent);
    }

    public function testAccessGenesteJoinsWordenPlatgeslagenZonderBlokhaken(): void
    {
        $s = SqlProcessor::parse('SELECT a.x FROM ((tblA a INNER JOIN tblB b ON a.id = b.fk) LEFT JOIN tblC ON b.id = tblC.fk) INNER JOIN tblD ON tblC.id = tblD.fk');
        $this->assertSame('tblA', $s->from->name);
        $this->assertSame('a', $s->from->alias);
        $this->assertSame(['tblB', 'tblC', 'tblD'], array_map(fn($j) => $j->table->name, $s->joins));
        $this->assertSame([SqlJoin::INNER, SqlJoin::LEFT, SqlJoin::INNER], array_map(fn($j) => $j->type, $s->joins));
    }

    public function testJoinTypenEnKommaJoin(): void
    {
        $s = SqlProcessor::parse('SELECT 1 FROM a LEFT OUTER JOIN b ON a.i=b.i RIGHT JOIN c ON a.i=c.i FULL OUTER JOIN d ON a.i=d.i CROSS JOIN e JOIN f ON a.i=f.i');
        $this->assertSame(['LEFT', 'RIGHT', 'FULL', 'CROSS', 'INNER'], array_map(fn($j) => $j->type, $s->joins));
        $s = SqlProcessor::parse('SELECT 1 FROM a, b');
        $this->assertTrue($s->joins[0]->comma);
    }

    public function testAfgeleideTabelEnSubquery(): void
    {
        $s = SqlProcessor::parse('SELECT x FROM (SELECT a AS x FROM t) AS d WHERE x IN (SELECT y FROM u)');
        $this->assertNotNull($s->from->subquery);
        $this->assertSame('d', $s->from->alias);
        $this->assertNotNull($s->where->select);
    }

    public function testWhereBoomKentVoorrangVanAndBoven(): void
    {
        $s = SqlProcessor::parse('SELECT 1 FROM t WHERE a = 1 OR b = 2 AND c = 3');
        $this->assertSame('OR', $s->where->op);
        $this->assertSame('AND', $s->where->right->op, 'AND bindt sterker dan OR');
        $s = SqlProcessor::parse('SELECT 1 FROM t WHERE (a = 1 OR b = 2) AND c = 3');
        $this->assertSame('AND', $s->where->op);
        $this->assertSame(SqlExpr::PAREN, $s->where->left->type);
    }

    public function testVoorwaardeSoorten(): void
    {
        $s = SqlProcessor::parse("SELECT 1 FROM t WHERE a BETWEEN 1 AND 5 AND b NOT IN (1,2) AND c LIKE 'x%' AND d IS NOT NULL AND NOT e = 1 AND f <> -3");
        $teksten = [];
        $w = $s->where;
        while ($w->type === SqlExpr::BINARY && $w->op === 'AND') {
            array_unshift($teksten, $w->right->type);
            $w = $w->left;
        }
        array_unshift($teksten, $w->type);
        $this->assertSame([SqlExpr::BETWEEN, SqlExpr::IN, SqlExpr::BINARY, SqlExpr::ISNULL, SqlExpr::NOT, SqlExpr::BINARY], $teksten);
    }

    public function testFunctiesEnCase(): void
    {
        $s = SqlProcessor::parse("SELECT COUNT(*), COUNT(DISTINCT a), UPPER(b), CASE WHEN x = 1 THEN 'a' WHEN x = 2 THEN 'b' ELSE 'c' END AS k, IIf(a>1,'x','y') FROM t");
        $this->assertTrue($s->columns[0]->expr->isAggregate());
        $this->assertTrue($s->columns[1]->expr->distinct);
        $this->assertFalse($s->columns[2]->expr->isAggregate());
        $this->assertCount(2, $s->columns[3]->expr->whens);
        $this->assertSame('IIf', $s->columns[4]->expr->name);
    }

    public function testGroupHavingOrder(): void
    {
        $s = SqlProcessor::parse('SELECT a, COUNT(*) FROM t GROUP BY a HAVING COUNT(*) > 2 ORDER BY a DESC, b');
        $this->assertCount(1, $s->groupBy);
        $this->assertNotNull($s->having);
        $this->assertSame(['DESC', 'ASC'], array_map(fn($o) => $o[1], $s->orderBy));
    }

    public function testKolommenDieTrefwoordAchtigeNamenHebben(): void
    {
        $s = SqlProcessor::parse('SELECT Date, Name, Year FROM t');
        $this->assertSame(['Date', 'Name', 'Year'], array_map(fn($c) => $c->expr->name, $s->columns));
    }

    public function testNietOndersteundeConstructiesGevenEenDuidelijkeFout(): void
    {
        $gevallen = ['SELECT a FROM t INTERSECT SELECT b FROM u' => 'INTERSECT', 'SELECT a FROM t EXCEPT SELECT b FROM u' => 'EXCEPT', 'SELECT a INTO n FROM t' => 'INTO',
            'WITH x AS (SELECT 1) SELECT * FROM x' => 'SELECT', 'DELETE FROM t' => 'SELECT', '' => 'SELECT', 'SELECT a FROM' => 'naam', 'SELECT a FROM t WHERE' => 'uitdrukking',
            'SELECT a FROM t WHERE a = )' => 'Lege waarde', 'SELECT a FROM t WHERE a = 1 EXTRA' => 'Onverwachte tekst'];
        foreach ($gevallen as $sql => $woord) {
            $msg = null;
            try { SqlProcessor::parse($sql); } catch (SqlParseException $e) { $msg = $e->getMessage(); }
            $this->assertNotNull($msg, $sql);
            $this->assertTrue(stripos($msg, $woord) !== false, $sql . ' -> ' . $msg);
            $this->assertNull(SqlProcessor::tryParse($sql), 'tryParse geeft null: ' . $sql);
        }
    }

    public function testJoinMetEenTabelgroepAanDeRechterkantWordtGelezen(): void
    {
        $s = SqlProcessor::parse('SELECT a.x FROM a LEFT JOIN (b INNER JOIN c ON b.i = c.i) ON a.i = b.i');
        $this->assertSame('a', $s->from->name);
        $this->assertNotNull($s->joins[0]->table->group);
        $this->assertSame(['a', 'b', 'c'], $s->tableNames());
    }

    public function testExistsEnUnionWordenGelezen(): void
    {
        $s = SqlProcessor::parse('SELECT a FROM t WHERE EXISTS (SELECT 1 FROM u WHERE u.i = t.i) UNION ALL SELECT b FROM v');
        $this->assertSame(SqlExpr::EXISTS, $s->where->type);
        $this->assertCount(1, $s->unions);
        $this->assertTrue($s->unions[0][0], 'UNION ALL');
    }

    public function testLeftEnRightZijnOokFuncties(): void
    {
        $s = SqlProcessor::parse("SELECT Left(Naam, 3) AS k, Right(Naam, 2) AS r FROM a LEFT JOIN b ON a.i = b.i");
        $this->assertSame(['Left', 'Right'], array_map(fn($c) => $c->expr->name, $s->columns));
        $this->assertSame('LEFT', $s->joins[0]->type);
    }

    // ---------- renderer per dialect ----------

    private const ACCESS_SQL = "SELECT DISTINCT TOP 3 tblKlant.Naam, tblOrder.Totaal AS Bedrag FROM tblKlant INNER JOIN tblOrder ON tblKlant.ID = tblOrder.fkKlant "
        . "WHERE tblKlant.Plaats = 'Utrecht' AND tblOrder.Datum >= #01/01/2026# ORDER BY tblOrder.Totaal DESC";

    public function testAccessMetTopGenesteHaakjesEnDatumMetHekjes(): void
    {
        $sql = SqlProcessor::render(SqlProcessor::parse(self::ACCESS_SQL), 'access');
        $this->assertSame("SELECT DISTINCT TOP 3 [tblKlant].[Naam], [tblOrder].[Totaal] AS [Bedrag]\nFROM ([tblKlant]\nINNER JOIN [tblOrder] ON [tblKlant].[ID] = [tblOrder].[fkKlant])\n"
            . "WHERE [tblKlant].[Plaats] = 'Utrecht' AND [tblOrder].[Datum] >= #01/01/2026#\nORDER BY [tblOrder].[Totaal] DESC", $sql);
    }

    public function testSqlServerTopZonderGenesteHaakjes(): void
    {
        $sql = SqlProcessor::render(SqlProcessor::parse(self::ACCESS_SQL), 'sqlserver');
        $this->assertStringContainsString('SELECT DISTINCT TOP 3 ', $sql);
        $this->assertStringContainsString("FROM [tblKlant]\nINNER JOIN [tblOrder] ON", $sql);
        $this->assertStringContainsString("CAST('2026-01-01' AS DATETIME)", $sql);
        $this->assertStringNotContainsString('#', $sql);
    }

    public function testSqliteEnPostgresLimitEnAanhalingstekens(): void
    {
        foreach (['sqlite', 'postgres'] as $d) {
            $sql = SqlProcessor::render(SqlProcessor::parse(self::ACCESS_SQL), $d);
            // SQLite: [namen] (een "naam" die niet bestaat wordt daar stil een tekst); PostgreSQL: "namen" in kleine letters, zoals SQL::processSQL() ze schrijft
            $naam = $d === 'postgres' ? '"tblklant"."naam"' : '[tblKlant].[Naam]';
            $this->assertStringContainsString($naam, $sql, $d);
            $this->assertStringContainsString($d === 'postgres' ? "ORDER BY \"tblorder\".\"totaal\" DESC\nLIMIT 3" : "ORDER BY [tblOrder].[Totaal] DESC\nLIMIT 3", $sql, $d);
            $this->assertStringNotContainsString('TOP', $sql, $d);
        }
    }

    public function testVertaaldeSqlDraaitEchtOpSqlite(): void
    {
        $sql = SqlProcessor::translate(self::ACCESS_SQL, 'sqlite');
        $this->assertSame(['Jansen', 'Jansen'], $this->kolom($sql, 'Naam'), 'twee orders van Jansen met een ander bedrag');
        $sql = SqlProcessor::translate("SELECT [Order Details].[Unit Price] AS Prijs, COUNT(*) AS n FROM [Order Details] GROUP BY [Order Details].[Unit Price] ORDER BY [Order Details].[Unit Price] DESC", 'sqlite');
        $this->assertSame(['9.5', '4.0'], array_map('strval', array_map(fn($v) => number_format((float) $v, 1, '.', ''), $this->kolom($sql, 'Prijs'))));
        $this->assertSame([2, 1], array_map('intval', $this->kolom($sql, 'n')));
    }

    public function testTekstEnApostrofVerdubbelingBlijftBehouden(): void
    {
        $sql = SqlProcessor::translate("SELECT Naam FROM tblKlant WHERE Naam = 'O''Brien'", 'sqlite');
        $this->assertSame(["O'Brien"], $this->kolom($sql, 'Naam'));
    }

    public function testIIfWordtCaseBuitenAccessEnCaseWordtIIfInAccess(): void
    {
        $s = SqlProcessor::parse("SELECT IIf(Actief = 1, 'ja', 'nee') AS a FROM tblKlant ORDER BY ID");
        $this->assertSame(['ja', 'nee', 'ja', 'ja'], $this->kolom(SqlProcessor::render($s, 'sqlite'), 'a'));
        $this->assertStringContainsString('CASE WHEN', SqlProcessor::render($s, 'sqlserver'));
        $s = SqlProcessor::parse("SELECT CASE WHEN a = 1 THEN 'x' WHEN a = 2 THEN 'y' ELSE 'z' END AS k FROM t");
        $this->assertStringContainsString("IIf([a] = 1, 'x', IIf([a] = 2, 'y', 'z'))", SqlProcessor::render($s, 'access'));
    }

    public function testTekstPlakkenPerDialect(): void
    {
        $s = SqlProcessor::parse("SELECT a & b AS x FROM t");
        $this->assertStringContainsString('[a] & [b]', SqlProcessor::render($s, 'access'));
        $this->assertStringContainsString('[a] + [b]', SqlProcessor::render($s, 'sqlserver'));
        $this->assertStringContainsString('[a] || [b]', SqlProcessor::render($s, 'sqlite'));
        $this->assertStringContainsString('"a" || "b"', SqlProcessor::render($s, 'postgres'));
    }

    public function testFullJoinInAccessWordtLeftMetWaarschuwing(): void
    {
        $s = SqlProcessor::parse('SELECT a.x FROM a FULL OUTER JOIN b ON a.i = b.i');
        [$sql, $w] = SqlProcessor::renderWithWarnings($s, 'access');
        $this->assertStringContainsString('LEFT JOIN', $sql);
        $this->assertCount(1, $w);
        [$sql, $w] = SqlProcessor::renderWithWarnings($s, 'sqlite');
        $this->assertStringContainsString('FULL JOIN', $sql);
        $this->assertSame([], $w);
    }

    public function testLimietEnOffsetPerDialect(): void
    {
        $s = SqlProcessor::parse('SELECT a FROM t ORDER BY a LIMIT 5 OFFSET 10');
        $this->assertStringContainsString('LIMIT 5 OFFSET 10', SqlProcessor::render($s, 'postgres'));
        $this->assertStringContainsString('OFFSET 10 ROWS FETCH NEXT 5 ROWS ONLY', SqlProcessor::render($s, 'sqlserver'));
        try {
            SqlProcessor::render($s, 'access');
            $this->assertTrue(false, 'Access kent geen OFFSET: een harde fout');
        } catch (\Cma\Sql\SqlParseException $e) {
            $this->assertSame('unsupported_offset', $e->reason);
        }
        $this->assertStringContainsString('LIMIT 7', SqlProcessor::render(SqlProcessor::parse('SELECT TOP 7 a FROM t'), 'sqlite'), 'TOP wordt LIMIT');
        $this->assertStringContainsString('SELECT TOP 7 ', SqlProcessor::render(SqlProcessor::parse('SELECT a FROM t LIMIT 7'), 'access'), 'LIMIT wordt TOP');
    }

    public function testBooleanEnNullPerDialect(): void
    {
        $s = SqlProcessor::parse('SELECT a FROM t WHERE b = True AND c IS NULL');
        $this->assertStringContainsString('= True', SqlProcessor::render($s, 'access'));
        $this->assertStringContainsString('= 1', SqlProcessor::render($s, 'sqlite'));
        $this->assertStringContainsString('= TRUE', SqlProcessor::render($s, 'postgres'));
    }

    public function testSubqueryEnAfgeleideTabelWordenMeegeschreven(): void
    {
        $sql = 'SELECT x FROM (SELECT Naam AS x FROM tblKlant WHERE Actief = 1) AS d WHERE x IN (SELECT Naam FROM tblKlant WHERE Korting > 1)';
        $s = SqlProcessor::parse($sql);
        $this->assertSame(['Bakker'], $this->kolom(SqlProcessor::render($s, 'sqlite'), 'x'));
    }

    public function testRenderWordtNietAangetastDoorEenTweedeKeerParsen(): void
    {
        foreach ([self::ACCESS_SQL, "SELECT a, COUNT(*) AS n FROM t GROUP BY a HAVING COUNT(*) > 1 ORDER BY a",
                  "SELECT CASE WHEN a = 1 THEN 'x' ELSE 'y' END AS k FROM t WHERE b IN (1, 2) AND c BETWEEN 1 AND 2"] as $sql) {
            foreach (['access', 'sqlserver', 'sqlite', 'postgres'] as $d) {
                $een = SqlProcessor::render(SqlProcessor::parse($sql), $d);
                $twee = SqlProcessor::render(SqlProcessor::parse($een, $d), $d);
                $this->assertSame($een, $twee, $d . ': parseren van de eigen uitvoer verandert niets');
            }
        }
    }

    public function testAccessFunctiesWordenVertaaldPerDialect(): void
    {
        $s = SqlProcessor::parse("SELECT Year(Datum) AS j, Nz(Totaal, 0) AS z, UCase(Datum) AS u, Left(Datum, 4) AS l, Right(Datum, 2) AS r, Date() AS t FROM tblOrder");
        $verwacht = [
            'access' => ['Year([Datum])', 'Nz([Totaal], 0)', 'UCase([Datum])', 'Left([Datum], 4)', 'Right([Datum], 2)', 'Date() AS'],
            'sqlserver' => ['YEAR([Datum])', 'COALESCE([Totaal], 0)', 'UPPER([Datum])', 'LEFT([Datum], 4)', 'RIGHT([Datum], 2)', 'CAST(GETDATE() AS date)'],
            'sqlite' => ["CAST(strftime('%Y', [Datum]) AS INTEGER)", 'COALESCE([Totaal], 0)', 'UPPER([Datum])', 'SUBSTR([Datum], 1, 4)', 'SUBSTR([Datum], -(2))', "date('now', 'localtime')"],
            'postgres' => ['CAST(EXTRACT(YEAR FROM', 'COALESCE("totaal", 0)', 'UPPER("datum")', 'LEFT("datum", 4)', 'RIGHT("datum", 2)', 'CURRENT_DATE'],
        ];
        foreach ($verwacht as $d => $delen) {
            $sql = SqlProcessor::render($s, $d);
            foreach ($delen as $deel) {
                $this->assertStringContainsString($deel, $sql, $d);
            }
        }
        // de datum van SQLite zelf: date('now','localtime') volgt de tijdzone van het systeem, date() van PHP die van PHP (rond middernacht lopen die uiteen)
        $vandaag = (string) $this->pdo->query("SELECT date('now', 'localtime')")->fetchColumn();
        $rij = $this->pdo->query(SqlProcessor::render($s, 'sqlite') . ' LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['2026', '100', '2026-01-02', '2026', '02', $vandaag], [(string) $rij['j'], (string) (int) $rij['z'], $rij['u'], $rij['l'], $rij['r'], $rij['t']], 'de SQLite-vertaling rekent echt');
    }

    public function testFunctiesVanAndereDialectenKomenInAccessTerug(): void
    {
        $s = SqlProcessor::parse('SELECT COALESCE(a, 1), UPPER(b), LOWER(c), SUBSTRING(d, 2, 3), LENGTH(e), CHAR(65), CURRENT_DATE, CURRENT_TIMESTAMP, EXTRACT(MONTH FROM f), CAST(g AS VARCHAR(10)), CAST(h AS DOUBLE PRECISION) FROM t', 'postgres');
        $a = SqlProcessor::render($s, 'access');
        foreach (['Nz([a], 1)', 'UCase([b])', 'LCase([c])', 'Mid([d], 2, 3)', 'Len([e])', 'Chr(65)', 'Date()', 'Now()', 'Month([f])', 'CAST([g] AS VARCHAR(10))', 'CAST([h] AS DOUBLE PRECISION)'] as $deel) {
            $this->assertStringContainsString($deel, $a);
        }
    }

    public function testFunctiesZonderVasteVertalingBlijvenStaan(): void
    {
        $s = SqlProcessor::parse("SELECT Format(Datum, 'dd-mm') AS f, DateAdd('d', -7, Now()) AS x FROM tblOrder");
        $sqlite = SqlProcessor::render($s, 'sqlite');
        $this->assertStringContainsString("strftime('%d-%m'", $sqlite, 'Format() en DateAdd() gaan door de regels van SQL::processSQL()');
        $this->assertStringContainsString("datetime(datetime('now', 'localtime'), ", $sqlite);
    }

    // ---------- koppeling met de rapportontwerper ----------

    private function ontwerp(string $sql): ?array
    {
        $s = SqlProcessor::tryParse($sql);
        return $s === null ? null : SqlProcessor::toDesigner($s);
    }

    public function testOntwerperKrijgtTabellenJoinsVeldenSortering(): void
    {
        $d = $this->ontwerp('SELECT TOP 5 k.Naam, o.Totaal AS Bedrag FROM tblKlant k INNER JOIN tblOrder o ON k.ID = o.fkKlant ORDER BY o.Totaal DESC');
        $this->assertSame(['tblKlant', 'tblOrder'], $d['tables']);
        $this->assertSame('[tblKlant].[ID] = [tblOrder].[fkKlant]', $d['joins'][0]['on'], 'aliassen zijn de echte tabelnamen geworden');
        $this->assertSame(['table' => 'tblKlant', 'field' => 'Naam', 'alias' => 'Naam', 'visible' => true], $d['fields'][0]);
        $this->assertSame('Bedrag', $d['fields'][1]['alias']);
        $this->assertSame([['table' => 'tblOrder', 'field' => 'Totaal', 'direction' => 'desc']], $d['sorting']);
        $this->assertSame(5, $d['topN']);
    }

    public function testOntwerperLeestWhereAlsVoorwaarden(): void
    {
        $d = $this->ontwerp("SELECT Naam FROM tblKlant WHERE (Plaats = 'Utrecht' OR Naam LIKE '%an%') AND Korting >= 2 AND Actief = True");
        $c = $d['conditions'];
        $this->assertCount(4, $c);
        $this->assertSame(['=', 'contains', '>=', 'yes'], array_column($c, 'operator'));
        $this->assertSame(['AND', 'OR', 'AND', 'AND'], array_column($c, 'logic'));
        $this->assertSame(['(', '', '', ''], array_column($c, 'prefix'));
        $this->assertSame(['', ')', '', ''], array_column($c, 'suffix'));
        $this->assertSame(['text', 'text', 'number', 'boolean'], array_column($c, 'typeCategory'));
        $this->assertSame('tblKlant', $c[0]['table']);
    }

    public function testOntwerperVoorwaardeTypenEnSpeciaalgevallen(): void
    {
        $d = $this->ontwerp("SELECT Naam FROM tblKlant WHERE Korting BETWEEN 1 AND 5 AND Plaats IS NULL AND Naam IS NOT NULL AND 3 < Korting AND Plaats LIKE 'U%' AND Plaats LIKE '%t' AND Plaats = @stad");
        $this->assertSame(['between', 'empty', 'notempty', '>', 'starts', 'ends', '='], array_column($d['conditions'], 'operator'));
        $this->assertSame(['1', '5'], [$d['conditions'][0]['value'], $d['conditions'][0]['value2']]);
        $this->assertSame('@stad', $d['conditions'][6]['value']);
        $d = $this->ontwerp("SELECT Naam FROM tblOrder WHERE Datum > #01/15/2026#");
        $this->assertSame(['after', '2026-01-15', 'date'], [$d['conditions'][0]['operator'], $d['conditions'][0]['value'], $d['conditions'][0]['typeCategory']], 'datum: > is "na" in het ontwerp');
        $d = $this->ontwerp("SELECT Naam FROM tblOrder WHERE Datum >= #01/15/2026# AND Datum <= #02/15/2026# AND Datum < '2030-01-01'");
        $this->assertSame(['>=', '<=', 'before'], array_column($d['conditions'], 'operator'));
        $this->assertSame(['date', 'date', 'date'], array_column($d['conditions'], 'typeCategory'), "een tekst 'yyyy-mm-dd' bij < of > is een datum");
        $this->assertNull($this->ontwerp("SELECT Naam FROM tblKlant WHERE Naam < 'M'"), 'tekst met < kent het ontwerp niet'); 
    }

    public function testOntwerperLeestInAlsOrEnNotInAlsAnd(): void
    {
        $d = $this->ontwerp('SELECT Naam FROM tblKlant WHERE ID IN (1, 2, 3)');
        $this->assertSame(['=', '=', '='], array_column($d['conditions'], 'operator'));
        $this->assertSame(['AND', 'OR', 'OR'], array_column($d['conditions'], 'logic'));
        $this->assertSame(['(', '', ''], array_column($d['conditions'], 'prefix'));
        $d = $this->ontwerp("SELECT Naam FROM tblKlant WHERE Plaats NOT IN ('a', 'b')");
        $this->assertSame(['<>', '<>'], array_column($d['conditions'], 'operator'));
        $this->assertSame(['AND', 'AND'], array_column($d['conditions'], 'logic'));
    }

    public function testOntwerperHerkentLeegEnNietLeegOpTekst(): void
    {
        $d = $this->ontwerp("SELECT Naam FROM tblKlant WHERE (Plaats IS NULL OR Plaats = '') AND (Naam IS NOT NULL AND Naam <> '')");
        $this->assertSame(['empty', 'notempty'], array_column($d['conditions'], 'operator'));
        $this->assertSame(['text', 'text'], array_column($d['conditions'], 'typeCategory'));
    }

    public function testOntwerperGroeperingNeemtNietAggregerendeVeldenMee(): void
    {
        $d = $this->ontwerp('SELECT Plaats, COUNT(*) AS n FROM tblKlant GROUP BY Plaats');
        $this->assertSame([['table' => 'tblKlant', 'field' => 'Plaats']], $d['grouping']);
        $this->assertTrue($d['fields'][1]['expression']);
        $this->assertSame('COUNT(*)', $d['fields'][1]['field']);
    }

    public function testWatDeOntwerperNietKanTonenBlijftSql(): void
    {
        foreach ([
            'SELECT a.x FROM a, b WHERE a.i = b.i' => 'komma-join',
            'SELECT x FROM (SELECT a AS x FROM t) AS d' => 'afgeleide tabel',
            'SELECT a FROM t GROUP BY a HAVING COUNT(*) > 1' => 'HAVING',
            'SELECT a.x FROM tblA a INNER JOIN tblA b ON a.id = b.fk' => 'zelfkoppeling',
            "SELECT a FROM t WHERE UPPER(a) = 'X'" => 'functie in WHERE',
            'SELECT a FROM t WHERE a IN (SELECT b FROM u)' => 'subquery in WHERE',
            'SELECT a FROM t WHERE a = b' => 'kolom vergeleken met kolom',
            'SELECT a FROM t WHERE a NOT BETWEEN 1 AND 2' => 'NOT BETWEEN',
            'SELECT a FROM t WHERE a = #01/02/2026 10:30:00#' => 'datum met tijd',
            "SELECT a FROM t WHERE a LIKE 'a%b%'" => 'ingewikkeld LIKE-patroon',
            'SELECT a FROM t WHERE NOT a = 1' => 'NOT',
            'SELECT TOP 10 PERCENT a FROM t' => 'TOP PERCENT',
            'SELECT x.a FROM t' => 'onbekend tabelvoorvoegsel',
            'SELECT a FROM t ORDER BY UPPER(a)' => 'functie in ORDER BY',
            'SELECT a FROM t1 INNER JOIN t2 ON UPPER(t1.i) = t2.i' => 'functie in ON',
        ] as $sql => $reden) {
            $this->assertNull($this->ontwerp($sql), $reden);
        }
    }

    public function testBuilderSqlKomtStructureelTerugUitDeProcessor(): void
    {
        $sql = "SELECT [tblKlant].[Naam], [tblOrder].[Totaal] AS [Bedrag]\nFROM ([tblKlant]\nLEFT JOIN [tblOrder] ON [tblKlant].[ID] = [tblOrder].[fkKlant])\n"
            . "WHERE ([tblKlant].[Naam] LIKE '%a%' OR [tblKlant].[Plaats] = 'Utrecht')\nAND [tblOrder].[Totaal] > 10\nORDER BY [tblKlant].[Naam] ASC";
        $s = SqlProcessor::parse($sql);
        $this->assertSame(str_replace("\nAND ", ' AND ', $sql), SqlProcessor::render($s, 'access'), 'de processor schrijft de builder-SQL (op de regelindeling van AND na) identiek terug');
    }
}
