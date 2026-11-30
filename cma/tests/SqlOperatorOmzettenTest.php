<?php
/**
 * SqlOperatorOmzettenTest — de operators =< en => worden <= en >=.
 *
 * Access (en VBScript) accepteert ze, andere databases niet, en in de SQL-tool worden ze vaak zo getypt. SQL::normalizeOperators() doet het voor elke
 * SQL die door SQL::processSQL() gaat; de tokenizer kent ze ook, voor wie de SQL direct laat lezen. Tekst tussen aanhalingstekens, [namen], opmerkingen en
 * #datums# blijft ongemoeid.
 *
 * Run with: php cma/tests/TestRunner.php SqlOperatorOmzettenTest
 */

require_once __DIR__ . '/TestRunner.php';
foreach ([dirname(__DIR__, 2) . '/vendor/autoload.php', dirname(__DIR__) . '/vendor/autoload.php'] as $__a) {
    if (is_file($__a)) { require_once $__a; break; }
}
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';

use App\Library\SQL;
use Cma\Sql\SqlTokenizer;

class SqlOperatorOmzettenTest extends TestCase
{
    public function testDeOperatorsWordenOmgezet(): void
    {
        $this->assertEquals('SELECT * FROM t WHERE a<=5 AND b>=3', SQL::normalizeOperators('SELECT * FROM t WHERE a=<5 AND b=>3'));
        $this->assertEquals('WHERE a <= 5 AND b >= 3', SQL::normalizeOperators('WHERE a =< 5 AND b => 3'), 'met spaties eromheen');
    }

    public function testDeJuisteOperatorsBlijvenStaan(): void
    {
        $sql = "SELECT * FROM t WHERE a<=5 AND b>=3 AND c<>4 AND d=5 AND e='x'";
        $this->assertEquals($sql, SQL::normalizeOperators($sql));
        $this->assertEquals('a= <5', SQL::normalizeOperators('a= <5'), '= met een spatie ervoor of erna is geen =<');
    }

    public function testTekstEnNamenBlijvenOngemoeid(): void
    {
        $this->assertEquals("WHERE a='=<' AND b<=2", SQL::normalizeOperators("WHERE a='=<' AND b=<2"), 'in een string');
        $this->assertEquals("WHERE a='it''s =>' AND b>=1", SQL::normalizeOperators("WHERE a='it''s =>' AND b=>1"), 'een verdubbelde quote hoort bij de tekst');
        $this->assertEquals('SELECT [a=>b] FROM t WHERE x>=1', SQL::normalizeOperators('SELECT [a=>b] FROM t WHERE x=>1'), 'in een [naam]');
        $this->assertEquals("SELECT 1 -- a=> b\nWHERE x>=2", SQL::normalizeOperators("SELECT 1 -- a=> b\nWHERE x=>2"), 'in een regelopmerking');
        $this->assertEquals('SELECT /* =< */ 1 WHERE x<=2', SQL::normalizeOperators('SELECT /* =< */ 1 WHERE x=<2'), 'in een blokopmerking');
        $this->assertEquals('WHERE d >= #01/02/2024# AND e<=1', SQL::normalizeOperators('WHERE d => #01/02/2024# AND e=<1'), 'een #datum# blijft staan');
    }

    public function testSqlZonderDeOperatorsIsOngewijzigd(): void
    {
        $sql = "UPDATE t SET a = 'x' WHERE id = 1";
        $this->assertEquals($sql, SQL::normalizeOperators($sql));
        $this->assertEquals('', SQL::normalizeOperators(''));
    }

    public function testProcessSqlZetOmVoorElkeDatabase(): void
    {
        foreach (['Provider=Microsoft.Jet.OLEDB.4.0;Data Source=x.mdb', 'sqlite:x.db', 'Server=x;Database=y;Driver=SQL Server'] as $verbinding) {
            $uit = SQL::processSQL($verbinding, 'SELECT * FROM t WHERE a=<5 AND b=>3');
            $this->assertStringNotContainsString('=<', $uit, $verbinding);
            $this->assertStringNotContainsString('=>', $uit, $verbinding);
            $this->assertStringContainsString('<=', $uit, $verbinding);
            $this->assertStringContainsString('>=', $uit, $verbinding);
        }
        $this->assertStringContainsString("'=<'", SQL::processSQL('sqlite:x.db', "SELECT * FROM t WHERE a='=<' AND b=<2"), 'een string blijft staan');
    }

    public function testDeTokenizerLeestDeOperatorsOok(): void
    {
        $ops = [];
        foreach (SqlTokenizer::tokenize('SELECT a FROM t WHERE a=<1 AND b=>2') as $t) {
            if ($t->type === \Cma\Sql\SqlToken::OP && $t->value !== '=') {
                $ops[] = $t->value;
            }
        }
        $this->assertEquals(['<=', '>='], $ops);
    }
}
