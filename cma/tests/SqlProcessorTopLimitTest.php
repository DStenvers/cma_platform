<?php
/**
 * SqlProcessorTopLimitTest — TOP en LIMIT gaan in geen enkel dialect verloren.
 *
 * Een lijstquery met TOP 1000 waar de pager LIMIT 501 achter zet, was in Access TOP 1000 (de LIMIT viel weg), in SQL Server ongeldig
 * (TOP naast OFFSET ... FETCH) en in SQLite/PostgreSQL LIMIT 501 (de TOP viel weg). Nu telt de kleinste, overal; Access en SQL Server krijgen
 * een TOP, SQLite en PostgreSQL een LIMIT.
 *
 * Run with: php cma/tests/TestRunner.php SqlProcessorTopLimitTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';

use Cma\SqlProcessor;

class SqlProcessorTopLimitTest extends TestCase
{
    private function uit(string $sql, string $dialect): string
    {
        return str_replace("\n", ' ', SqlProcessor::render(SqlProcessor::parse($sql), $dialect));
    }

    public function testLimitWordtTopInAccessEnSqlServer(): void
    {
        foreach (['access', 'sqlserver'] as $d) {
            $this->assertSame('SELECT TOP 5 [a] FROM [t] ORDER BY [a] ASC', $this->uit('SELECT a FROM t ORDER BY a LIMIT 5', $d), $d);
            $this->assertSame('SELECT DISTINCT TOP 3 [a] FROM [t]', $this->uit('SELECT DISTINCT a FROM t LIMIT 3', $d), "$d distinct");
            $this->assertSame('SELECT [a] FROM (SELECT TOP 4 [b] AS [a] FROM [u]) AS [x]', $this->uit('SELECT a FROM (SELECT b AS a FROM u LIMIT 4) AS x', $d), "$d subquery");
        }
    }

    public function testTopWordtLimitInSqliteEnPostgres(): void
    {
        $this->assertSame('SELECT [a] FROM [t] LIMIT 5', $this->uit('SELECT TOP 5 a FROM t', 'sqlite'));
        $this->assertSame('SELECT "a" FROM "t" LIMIT 5', $this->uit('SELECT TOP 5 a FROM t', 'postgres'));
    }

    public function testTopEnLimitSamenDeKleinsteTelt(): void
    {
        $groterTop = 'SELECT TOP 1000 a FROM t ORDER BY a LIMIT 501';
        $groterLimit = 'SELECT TOP 10 a FROM t ORDER BY a LIMIT 501';
        foreach (['access', 'sqlserver'] as $d) {
            $this->assertSame('SELECT TOP 501 [a] FROM [t] ORDER BY [a] ASC', $this->uit($groterTop, $d), "$d: LIMIT 501 telt, de TOP valt niet weg");
            $this->assertSame('SELECT TOP 10 [a] FROM [t] ORDER BY [a] ASC', $this->uit($groterLimit, $d), "$d: TOP 10 telt");
        }
        $this->assertSame('SELECT [a] FROM [t] ORDER BY [a] ASC LIMIT 501', $this->uit($groterTop, 'sqlite'));
        $this->assertSame('SELECT "a" FROM "t" ORDER BY "a" ASC LIMIT 10', $this->uit($groterLimit, 'postgres'));
    }

    public function testSqlServerMaaktNooitTopNaastOffsetFetch(): void
    {
        $sql = $this->uit('SELECT TOP 1000 a FROM t ORDER BY a LIMIT 501', 'sqlserver');
        $this->assertStringNotContainsString('OFFSET', $sql);
        $sql = $this->uit('SELECT TOP 5 a FROM t ORDER BY a OFFSET 10', 'sqlserver');
        $this->assertSame('SELECT [a] FROM [t] ORDER BY [a] ASC OFFSET 10 ROWS FETCH NEXT 5 ROWS ONLY', $sql, 'TOP bij een OFFSET is een LIMIT');
        $this->assertSame('SELECT [a] FROM [t] ORDER BY [a] ASC OFFSET 10 ROWS FETCH NEXT 5 ROWS ONLY', $this->uit('SELECT a FROM t ORDER BY a LIMIT 5 OFFSET 10', 'sqlserver'));
    }

    public function testAccessKentGeenOffsetMaarVerliestDeLimitNiet(): void
    {
        $sql = 'SELECT a FROM t ORDER BY a LIMIT 5 OFFSET 10';
        $this->assertSame('SELECT TOP 15 [a] FROM [t] ORDER BY [a] ASC', $this->uit($sql, 'access'), 'TOP offset+limit: de gevraagde rijen zitten erin');
        [, $waarschuwingen] = SqlProcessor::renderWithWarnings(SqlProcessor::parse($sql), 'access');
        $this->assertTrue(count($waarschuwingen) === 1 && strpos($waarschuwingen[0], 'sla de eerste 10 zelf over') !== false, 'de aanroeper krijgt te horen dat hij 10 rijen moet overslaan');
        $this->assertSame('SELECT TOP 5 [a] FROM [t] ORDER BY [a] ASC', $this->uit('SELECT TOP 5 a FROM t ORDER BY a', 'access'));
    }

    public function testTopPercentBlijftEenTopPercent(): void
    {
        $this->assertSame('SELECT TOP 10 PERCENT [a] FROM [t]', $this->uit('SELECT TOP 10 PERCENT a FROM t', 'access'));
    }
}
