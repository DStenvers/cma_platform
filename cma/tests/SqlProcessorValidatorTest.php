<?php
/**
 * SqlProcessorValidatorTest — SqlProcessor::validate(): een groot aantal SQL's erin, de verwachte meldingen eruit.
 *
 * Run with: php cma/tests/TestRunner.php SqlProcessorValidatorTest
 *
 * Tabelgedreven: elke regel is een statement met de codes die de validator moet melden (en geen andere). Daarna de gevallen die geldig
 * moeten zijn (de echte patronen uit SqlProcessorRealWorldTest erbij), de positie van een syntaxfout, het doeldialect, en het controleren
 * op een echte SQLite-verbinding.
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';

use Cma\SqlProcessor;

class SqlProcessorValidatorTest extends TestCase
{
    /** @return array<string, string[]> statement => verwachte foutcodes (leeg = geldig) */
    private function gevallen(): array
    {
        return [
            // geldig
            'SELECT a FROM t' => [],
            'SELECT t.a, u.b FROM t INNER JOIN u ON t.id = u.fk WHERE t.x = 1 ORDER BY u.b' => [],
            'SELECT a, Count(*) AS n FROM t GROUP BY a HAVING Count(*) > 1' => [],
            'SELECT Count(*) FROM t' => [],
            'SELECT a FROM t WHERE a IN (SELECT b FROM u WHERE u.k = t.a)' => [],
            'SELECT x.a FROM t AS x WHERE EXISTS (SELECT 1 FROM u WHERE u.fk = x.id)' => [],
            'SELECT a FROM t UNION SELECT b FROM u' => [],
            'SELECT 1 AS een, 2 AS twee' => [],
            'SELECT a FROM t ORDER BY 1' => [],
            'SELECT [Order Details].[Unit Price] FROM [Order Details]' => [],
            'SELECT a FROM t LEFT JOIN (u INNER JOIN v ON u.i = v.i) ON t.i = u.i' => [],
            "SELECT IIf(a = 1, 'x', 'y') AS k, Count(*) AS n FROM t GROUP BY IIf(a = 1, 'x', 'y')" => [],
            // namen en aliassen
            'SELECT z.a FROM t' => ['unknown_table'],
            'SELECT t.a FROM t INNER JOIN u ON t.id = v.fk' => ['unknown_table'],
            'SELECT a FROM t WHERE q.x = 1' => ['unknown_table'],
            'SELECT x.a FROM t AS x INNER JOIN u AS x ON x.i = x.j' => ['duplicate_table'],
            'SELECT a FROM t INNER JOIN t ON t.i = t.j' => ['duplicate_table'],
            'SELECT t.a FROM t INNER JOIN u ON t.i = u.i WHERE EXISTS (SELECT 1 FROM w WHERE w.k = nietbestaand.i)' => ['unknown_table'],
            // aggregaten en groeperen
            'SELECT a FROM t WHERE Count(*) > 1' => ['aggregate_in_where'],
            'SELECT t.a FROM t INNER JOIN u ON Sum(u.x) > 1' => ['aggregate_in_on'],
            'SELECT a, Count(*) FROM t' => ['not_in_group_by'],
            'SELECT a, b, Count(*) FROM t GROUP BY a' => ['not_in_group_by'],
            'SELECT a, Count(*) FROM t GROUP BY a, b' => [],
            'SELECT t.a FROM t GROUP BY t.a HAVING Count(*) > 1' => [],
            // structuur
            'SELECT t.a FROM t INNER JOIN u' => ['syntax'],
            'SELECT a FROM t ORDER BY 3' => ['order_by_position'],
            'SELECT a FROM t ORDER BY 0' => ['order_by_position'],
            'SELECT a, b FROM t UNION SELECT c FROM u' => ['union_columns'],
            'SELECT a, b FROM t UNION ALL SELECT c, d FROM u UNION SELECT e FROM w' => ['union_columns'],
            'SELECT a' => ['columns_without_from'],
            // syntax
            '' => ['syntax'],
            'DELETE FROM t' => [],
            'SELECT FROM t' => ['syntax'],
            'SELECT a FROM t WHERE a = )' => ['empty_operand'],
            'SELECT a FROM t WHERE a = AND b = 2' => ['empty_operand'],
            'SELECT a FROM t WHERE a = ' => ['empty_operand'],
            'SELECT a FROM t WHERE a LIKE ' => ['empty_operand'],
            'SELECT a FROM t WHERE a BETWEEN 1 AND ' => ['empty_operand'],
            'SELECT a FROM t WHERE a IN ()' => ['empty_in_list'],
            'SELECT a FROM t WHERE a IN (, 1)' => ['empty_in_list'],
            "SELECT 'open FROM t" => ['syntax'],
            'SELECT a FROM t WHERE (a = 1' => ['syntax'],
            'SELECT a FROM t GROUP' => ['syntax'],
            'SELECT a INTO x FROM t' => ['syntax'],
            'SELECT * FROM' => ['syntax'],
        ];
    }

    public function testElkStatementGeeftPreciesDeVerwachteCodes(): void
    {
        foreach ($this->gevallen() as $sql => $verwacht) {
            $r = SqlProcessor::validate($sql, 'access');
            $codes = array_values(array_unique(array_column($r['errors'], 'code')));
            sort($codes);
            $v = $verwacht;
            sort($v);
            $this->assertSame($v, $codes, "'" . $sql . "' => " . json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
            $this->assertSame($verwacht === [], $r['valid'], 'valid-vlag: ' . $sql);
        }
    }

    public function testEenSyntaxfoutHeeftEenPositie(): void
    {
        $r = SqlProcessor::validate('SELECT a FROM t WHERE a = )');
        $this->assertSame('empty_operand', $r['errors'][0]['code']);
        $this->assertSame(26, $r['errors'][0]['position'], 'de positie van het onverwachte haakje');
        $this->assertStringContainsString("na '=' ontbreekt een waarde (a)", $r['errors'][0]['message'], 'de melding noemt de kolom');
        $r = SqlProcessor::validate("SELECT 'open FROM t");
        $this->assertSame(7, $r['errors'][0]['position'], 'waar de tekst begon');
        $r = SqlProcessor::validate('SELECT a FROM t WHERE a = 1 @@');
        $this->assertNotNull($r['errors'][0]['position']);
    }

    public function testGroupByFoutIsInSqliteAlleenEenWaarschuwing(): void
    {
        $sql = 'SELECT a, Count(*) FROM t';
        foreach (['access', 'sqlserver', 'postgres'] as $d) {
            $this->assertFalse(SqlProcessor::validate($sql, $d)['valid'], $d . ' weigert een kolom die niet gegroepeerd en niet geaggregeerd is');
        }
        $r = SqlProcessor::validate($sql, 'sqlite');
        $this->assertTrue($r['valid'], 'SQLite voert het uit (met een willekeurige rij)');
        $this->assertSame('not_in_group_by', $r['warnings'][0]['code']);
    }

    public function testDialectwaarschuwingenKomenMee(): void
    {
        $r = SqlProcessor::validate('SELECT a FROM t FULL JOIN u ON t.i = u.i', 'access');
        $this->assertTrue($r['valid']);
        $this->assertSame('dialect', $r['warnings'][0]['code'], 'FULL JOIN bestaat niet in Access');
        $r = SqlProcessor::validate('SELECT a FROM t FULL JOIN u ON t.i = u.i', 'postgres');
        $this->assertSame([], $r['warnings']);
        $r = SqlProcessor::validate('SELECT a FROM t ORDER BY a LIMIT 5 OFFSET 10', 'access');
        $this->assertFalse($r['valid'], 'OFFSET kan niet in Access: een fout, geen waarschuwing');
        $this->assertSame('dialect', $r['errors'][0]['code']);
        $this->assertStringContainsString('niet ondersteund', $r['errors'][0]['message']);
    }

    public function testTopEnLimietSamenIsEenWaarschuwing(): void
    {
        $r = SqlProcessor::validate('SELECT TOP 3 a FROM t LIMIT 5');
        $this->assertTrue($r['valid']);
        $this->assertTrue(in_array('top_and_limit', array_column($r['warnings'], 'code'), true));
    }

    public function testResultaatBevatTabellenEnDeUitgeschrevenSql(): void
    {
        $r = SqlProcessor::validate('SELECT t.a FROM t INNER JOIN u ON t.i = u.i', 'sqlite');
        $this->assertSame(['t', 'u'], $r['tables']);
        $this->assertSame("SELECT [t].[a]\nFROM [t]\nINNER JOIN [u] ON [t].[i] = [u].[i]", $r['sql']);
        $this->assertSame('sqlite', $r['dialect']);
        $r = SqlProcessor::validate('SELECT a FROM t WHERE');
        $this->assertNull($r['sql']);
        $this->assertSame([], $r['tables']);
    }

    public function testBronDialectEnDoeldialectZijnTweeDingen(): void
    {
        // in Access is "tekst" een string; als SQLite-tekst gelezen is het een naam (die niet bestaat)
        $access = SqlProcessor::validate('SELECT a & " - " & b AS x FROM t', 'sqlite', null, 'access');
        $this->assertTrue($access['valid']);
        $this->assertStringContainsString("[a] || ' - ' || [b]", $access['sql']);
        $sqlite = SqlProcessor::validate('SELECT a || " - " FROM t', 'sqlite');
        $this->assertTrue($sqlite['valid'], 'als SQLite gelezen is " - " een (rare) kolomnaam; syntactisch in orde');
    }

    // ---------- tegen een echte verbinding ----------

    private function pdo(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE tblKlant (ID INTEGER PRIMARY KEY, Naam TEXT, Plaats TEXT); CREATE TABLE tblOrder (ID INTEGER PRIMARY KEY, fkKlant INTEGER, Totaal REAL)');
        return $pdo;
    }

    public function testDeDatabaseWeigertEenOnbekendeTabelEnKolom(): void
    {
        $pdo = $this->pdo();
        $this->assertTrue(SqlProcessor::validate('SELECT Naam FROM tblKlant WHERE Plaats = "x"', 'sqlite', $pdo, 'access')['valid']);
        $r = SqlProcessor::validate('SELECT Naam FROM tblNietBestaand', 'sqlite', $pdo, 'access');
        $this->assertFalse($r['valid']);
        $this->assertSame('database', $r['errors'][0]['code']);
        $this->assertStringContainsString('no such table', $r['errors'][0]['message']);
        $r = SqlProcessor::validate('SELECT Nietbestaand FROM tblKlant', 'sqlite', $pdo, 'access');
        $this->assertSame('database', $r['errors'][0]['code']);
        $this->assertStringContainsString('no such column', $r['errors'][0]['message']);
    }

    public function testDeDatabaseControleSlaatOverAlsErAlFoutenZijn(): void
    {
        $r = SqlProcessor::validate('SELECT z.a FROM tblKlant', 'sqlite', $this->pdo(), 'access');
        $this->assertSame(['unknown_table'], array_column($r['errors'], 'code'), 'eerst de eigen controles; de database hoeft er niet bij');
    }

    public function testVertaaldeAccessFunctiesWordenDoorSqliteAccepteerd(): void
    {
        $pdo = $this->pdo();
        foreach (["SELECT UCase(Naam) AS u, Left(Naam, 2) AS l, Nz(Plaats, 'x') AS p FROM tblKlant", "SELECT Naam FROM tblKlant WHERE Plaats Is Null OR Plaats = ''",
                  "SELECT Naam & ' - ' & Plaats AS s FROM tblKlant", "SELECT IIf(Plaats Is Null, 'onbekend', Plaats) AS p FROM tblKlant", 'SELECT TOP 5 Naam FROM tblKlant ORDER BY Naam',
                  "SELECT DateAdd('d', 7, Now()) AS morgen FROM tblKlant"] as $sql) {
            $r = SqlProcessor::validate($sql, 'sqlite', $pdo, 'access');
            $this->assertTrue($r['valid'], $sql . ' => ' . json_encode($r['errors']));
        }
    }

    public function testInferSchemaMaaktEenStubSchemaUitDeQuery(): void
    {
        $s = SqlProcessor::parse('SELECT k.Naam, o.Totaal, Count(*) AS n FROM tblKlant k INNER JOIN tblOrder o ON k.ID = o.fkKlant WHERE o.Totaal > 1 GROUP BY k.Naam, o.Totaal ORDER BY n');
        $schema = \Cma\Sql\SqlValidator::inferSchema($s);
        $this->assertSame(['tblKlant', 'tblOrder'], array_keys($schema));
        $klant = $schema['tblKlant'];
        $order = $schema['tblOrder'];
        sort($klant);
        sort($order);
        $this->assertSame(['ID', 'Naam'], $klant);
        $this->assertSame(['Totaal', 'fkKlant'], $order);
        $this->assertFalse(in_array('n', $schema['tblKlant'], true), 'een alias van de SELECT is geen kolom');
    }
}
