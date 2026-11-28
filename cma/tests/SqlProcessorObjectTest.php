<?php
/**
 * SqlProcessorObjectTest — het SQL-object zelf: bouwen en aanpassen zonder ooit een SQL-tekst te parseren.
 *
 * Run with: php cma/tests/TestRunner.php SqlProcessorObjectTest
 *
 * Waarom apart van SqlProcessorTest: op termijn vervangt de processor de tekstbouw in QueryBuilder en SqlParser. Dan werkt alles via het
 * object (kolommen, joins en voorwaarden toevoegen en weghalen, een tabelnaam of alias wijzigen, TOP en DISTINCT zetten) en pas aan het
 * eind komt er SQL uit, in het dialect van de verbinding. Deze tests leggen vast dat dat werkt: elke uitkomst wordt per dialect
 * geschreven en de SQLite-variant draait op een echte database.
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';

use Cma\Sql\SqlColumn;
use Cma\Sql\SqlExpr;
use Cma\Sql\SqlJoin;
use Cma\Sql\SqlSelect;
use Cma\Sql\SqlTable;
use Cma\SqlProcessor;

class SqlProcessorObjectTest extends TestCase
{
    private \PDO $pdo;

    public function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec("
            CREATE TABLE tblKlant (ID INTEGER PRIMARY KEY, Naam TEXT, Plaats TEXT, Actief INTEGER, Korting REAL);
            CREATE TABLE tblOrder (ID INTEGER PRIMARY KEY, fkKlant INTEGER, Datum TEXT, Totaal REAL);
            CREATE TABLE tblRegel (ID INTEGER PRIMARY KEY, fkOrder INTEGER, Aantal INTEGER);
            INSERT INTO tblKlant VALUES (1,'Jansen','Utrecht',1,0.0),(2,'O''Brien','Zwolle',0,5.5),(3,'De Vries',NULL,1,NULL),(4,'Bakker','',1,2.0);
            INSERT INTO tblOrder VALUES (1,1,'2026-01-02',100.0),(2,1,'2026-02-03',50.0),(3,2,'2026-03-04',75.0),(4,3,'2026-04-05',20.0);
            INSERT INTO tblRegel VALUES (1,1,2),(2,1,1),(3,2,5),(4,4,1);
        ");
    }

    private function begint(string $verwacht, string $tekst, string $melding = ''): void
    {
        $this->assertTrue(strpos($tekst, $verwacht) === 0, ($melding !== '' ? $melding . ': ' : '') . "'" . substr($tekst, 0, 60) . "' begint niet met '" . $verwacht . "'");
    }

    private function sqlite(SqlSelect $s): string
    {
        return SqlProcessor::render($s, 'sqlite');
    }

    private function rijen(SqlSelect $s, string $kolom): array
    {
        return array_map(fn($r) => $r[$kolom], $this->pdo->query($this->sqlite($s))->fetchAll(\PDO::FETCH_ASSOC));
    }

    // ---------- bouwen vanaf niets ----------

    public function testEenTabelMetKolommenEnAliassen(): void
    {
        $s = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->column('tblKlant.Plaats', 'Woonplaats');
        $this->assertSame("SELECT [tblKlant].[Naam], [tblKlant].[Plaats] AS [Woonplaats]\nFROM [tblKlant]", SqlProcessor::render($s, 'access'));
        $this->assertSame(['Naam', 'Woonplaats'], array_keys($this->pdo->query($this->sqlite($s))->fetch(\PDO::FETCH_ASSOC)));
    }

    public function testKolommenUitEenLijstMetAliassenAlsSleutel(): void
    {
        $s = SqlSelect::from('tblKlant')->columnsFrom(['tblKlant.Naam', 'tblKlant.Plaats' => 'Woonplaats', 'Korting']);
        $this->assertSame(['Naam', 'Plaats', 'Korting'], array_map(fn(SqlColumn $c) => $c->expr->name, $s->columns));
        $this->assertSame([null, 'Woonplaats', null], array_map(fn(SqlColumn $c) => $c->alias, $s->columns));
    }

    public function testZonderKolommenIsHetSelectSter(): void
    {
        $this->begint("SELECT *\nFROM", SqlProcessor::render(SqlSelect::from('tblKlant'), 'access'));
    }

    public function testJoinsInHetObject(): void
    {
        $s = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->column('tblOrder.Totaal')
            ->joinTable('INNER', 'tblOrder', 'tblKlant.ID', 'tblOrder.fkKlant')
            ->joinTable('LEFT', 'tblRegel', 'tblOrder.ID', 'tblRegel.fkOrder')
            ->orderByColumn('tblOrder.Totaal', 'DESC');
        $this->assertSame(['tblKlant', 'tblOrder', 'tblRegel'], $s->tableNames());
        $access = SqlProcessor::render($s, 'access');
        $this->assertStringContainsString("FROM (([tblKlant]\nINNER JOIN [tblOrder] ON [tblKlant].[ID] = [tblOrder].[fkKlant])\nLEFT JOIN [tblRegel] ON [tblOrder].[ID] = [tblRegel].[fkOrder])", $access);
        $this->assertSame(['100', '100', '75', '50', '20'], array_map(fn($v) => (string) (int) $v, $this->rijen($s, 'Totaal')), 'aflopend; order 1 heeft twee regels, order 3 geen (LEFT houdt hem)');
    }

    public function testJoinMetEenEigenOnUitdrukking(): void
    {
        $on = SqlExpr::all(SqlExpr::binary('=', SqlExpr::col('tblKlant.ID'), SqlExpr::col('tblOrder.fkKlant')), SqlExpr::compare('tblOrder.Totaal', '>', 60));
        $s = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->joinTable('INNER', 'tblOrder', $on);
        $this->assertSame(['Jansen', "O'Brien"], $this->rijen($s, 'Naam'));
    }

    public function testDistinctTopEnLimiet(): void
    {
        $s = SqlSelect::from('tblOrder')->column('tblOrder.fkKlant')->distinct()->top(2)->orderByColumn('tblOrder.fkKlant');
        $this->begint('SELECT DISTINCT TOP 2 ', SqlProcessor::render($s, 'access'));
        $this->assertStringContainsString("ORDER BY [tblOrder].[fkKlant] ASC\nLIMIT 2", $this->sqlite($s));
        $this->assertSame(['1', '2'], array_map('strval', $this->rijen($s, 'fkKlant')));
        $s->distinct(false)->top(null)->limit(3, 1);
        $this->assertStringContainsString('LIMIT 3 OFFSET 1', $this->sqlite($s));
        $this->assertCount(3, $this->rijen($s, 'fkKlant'));
        $this->assertSame('DISTINCTROW', $s->distinct('DISTINCTROW')->distinct);
    }

    // ---------- uitdrukkingen ----------

    public function testPhpWaardenWordenLiteralen(): void
    {
        $this->assertSame([SqlExpr::NUMBER, '5'], [SqlExpr::value(5)->type, SqlExpr::value(5)->value]);
        $this->assertSame('5.25', SqlExpr::value(5.25)->value);
        $this->assertSame('0', SqlExpr::value(0.0)->value);
        $this->assertSame([SqlExpr::STRING, "O'Brien"], [SqlExpr::value("O'Brien")->type, SqlExpr::value("O'Brien")->value]);
        $this->assertSame('true', SqlExpr::value(true)->value);
        $this->assertSame(SqlExpr::NULL, SqlExpr::value(null)->type);
        $this->assertSame('2026-11-28', SqlExpr::value(new \DateTime('2026-11-28'))->value);
        $this->assertSame('2026-11-28 14:30:00', SqlExpr::value(new \DateTimeImmutable('2026-11-28 14:30:00'))->value);
        $e = SqlExpr::column(null, 'x');
        $this->assertSame($e, SqlExpr::value($e), 'een SqlExpr blijft zoals hij is');
    }

    public function testVoorwaardeHulpfuncties(): void
    {
        $s = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->orderByColumn('tblKlant.ID');
        $cases = [
            [SqlExpr::eq('tblKlant.Plaats', 'Utrecht'), ['Jansen']],
            [SqlExpr::compare('tblKlant.Korting', '>=', 2), ["O'Brien", 'Bakker']],
            [SqlExpr::like('tblKlant.Naam', '%an%'), ['Jansen']],
            [SqlExpr::like('tblKlant.Naam', '%an%', true), ["O'Brien", 'De Vries', 'Bakker']],
            [SqlExpr::between('tblKlant.Korting', 1, 6), ["O'Brien", 'Bakker']],
            [SqlExpr::in('tblKlant.ID', [1, 3]), ['Jansen', 'De Vries']],
            [SqlExpr::in('tblKlant.ID', [1, 3], true), ["O'Brien", 'Bakker']],
            [SqlExpr::isNull('tblKlant.Plaats'), ['De Vries']],
            [SqlExpr::isNull('tblKlant.Plaats', true), ['Jansen', "O'Brien", 'Bakker']],
            [SqlExpr::eq('tblKlant.Naam', "O'Brien"), ["O'Brien"]],
            [SqlExpr::eq('tblKlant.Actief', true), ['Jansen', 'De Vries', 'Bakker']],
        ];
        foreach ($cases as $i => [$cond, $verwacht]) {
            $this->assertSame($verwacht, $this->rijen($s->copy()->where($cond), 'Naam'), 'voorwaarde ' . $i);
        }
    }

    public function testAllEnAnyOverslaanNullEnZettenOrTussenHaakjes(): void
    {
        $this->assertNull(SqlExpr::all(null, null));
        $a = SqlExpr::eq('t.a', 1);
        $b = SqlExpr::eq('t.b', 2);
        $c = SqlExpr::eq('t.c', 3);
        $this->assertSame($a, SqlExpr::all(null, $a), 'één deel blijft zoals het is');
        $s = SqlSelect::from('t')->where(SqlExpr::all(SqlExpr::any($a, $b), $c));
        $this->assertStringContainsString('WHERE ([t].[a] = 1 OR [t].[b] = 2) AND [t].[c] = 3', SqlProcessor::render($s, 'access'), 'OR binnen AND krijgt haakjes');
        $s = SqlSelect::from('t')->where(SqlExpr::any(SqlExpr::all($a, $b), $c));
        $this->assertStringContainsString('WHERE [t].[a] = 1 AND [t].[b] = 2 OR [t].[c] = 3', SqlProcessor::render($s, 'access'), 'AND in OR heeft geen haakjes nodig');
    }

    public function testGroepeerOrderEnAggregaten(): void
    {
        $s = SqlSelect::from('tblOrder')->column('tblOrder.fkKlant')->column(SqlExpr::func('COUNT', [SqlExpr::column(null, '*')]), 'n')
            ->column(SqlExpr::func('SUM', [SqlExpr::col('tblOrder.Totaal')]), 'som')
            ->groupByColumn('tblOrder.fkKlant')->having(SqlExpr::compare(SqlExpr::func('COUNT', [SqlExpr::column(null, '*')]), '>', 0))->orderByColumn('tblOrder.fkKlant');
        $this->assertSame(['1', '2', '3'], array_map('strval', $this->rijen($s, 'fkKlant')));
        $this->assertSame(['2', '1', '1'], array_map('strval', $this->rijen($s, 'n')));
        $this->assertTrue($s->columns[1]->expr->containsAggregate());
        $this->assertFalse($s->columns[0]->expr->containsAggregate());
    }

    public function testIIfEnCaseAlObject(): void
    {
        $iif = SqlExpr::func('IIf', [SqlExpr::eq('tblKlant.Actief', 1), SqlExpr::value('ja'), SqlExpr::value('nee')]);
        $s = SqlSelect::from('tblKlant')->column($iif, 'a')->orderByColumn('tblKlant.ID');
        $this->assertStringContainsString("IIf([tblKlant].[Actief] = 1, 'ja', 'nee')", SqlProcessor::render($s, 'access'));
        $this->assertStringContainsString('CASE WHEN [tblKlant].[Actief] = 1 THEN', $this->sqlite($s));
        $this->assertSame(['ja', 'nee', 'ja', 'ja'], $this->rijen($s, 'a'));
        $case = new SqlExpr(SqlExpr::CASE);
        $case->whens = [[SqlExpr::eq('tblKlant.ID', 1), SqlExpr::value('een')], [SqlExpr::eq('tblKlant.ID', 2), SqlExpr::value('twee')]];
        $case->else = SqlExpr::value('veel');
        $s = SqlSelect::from('tblKlant')->column($case, 'k')->orderByColumn('tblKlant.ID');
        $this->assertSame(['een', 'twee', 'veel', 'veel'], $this->rijen($s, 'k'));
        $this->assertStringContainsString("IIf([tblKlant].[ID] = 1, 'een', IIf([tblKlant].[ID] = 2, 'twee', 'veel'))", SqlProcessor::render($s, 'access'));
    }

    public function testSubqueryEnAfgeleideTabelAlsObject(): void
    {
        $sub = SqlSelect::from('tblOrder')->column('tblOrder.fkKlant')->where(SqlExpr::compare('tblOrder.Totaal', '>', 60));
        $in = new SqlExpr(SqlExpr::IN);
        $in->left = SqlExpr::col('tblKlant.ID');
        $in->select = $sub;
        $s = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->where($in)->orderByColumn('tblKlant.ID');
        $this->assertSame(['Jansen', "O'Brien"], $this->rijen($s, 'Naam'));

        $derived = new SqlSelect();
        $derived->column('tblKlant.Naam', 'x')->column('tblKlant.Actief', 'actief');
        $derived->from = new SqlTable('tblKlant');
        $outer = new SqlSelect();
        $outer->from = new SqlTable();
        $outer->from->subquery = $derived;
        $outer->from->alias = 'd';
        $outer->column('d.x')->where(SqlExpr::eq('d.actief', 0));
        $this->assertSame(["O'Brien"], $this->rijen($outer, 'x'));
    }

    // ---------- aanpassen van een bestaand object ----------

    private function basis(): SqlSelect
    {
        return SqlSelect::from('tblKlant')->column('tblKlant.Naam')->column('tblKlant.Plaats')->column('tblOrder.Totaal')
            ->joinTable('INNER', 'tblOrder', 'tblKlant.ID', 'tblOrder.fkKlant')
            ->where(SqlExpr::compare('tblOrder.Totaal', '>', 10))->orderByColumn('tblKlant.Naam');
    }

    public function testCopyIsEenDiepeKopie(): void
    {
        $orig = $this->basis();
        $kopie = $orig->copy();
        $kopie->removeColumn('tblKlant.Plaats');
        $kopie->removeJoin('tblOrder');
        $kopie->where(null)->top(1);
        $kopie->columns[0]->alias = 'Wie';
        $this->assertCount(3, $orig->columns, 'het origineel is ongemoeid');
        $this->assertCount(1, $orig->joins);
        $this->assertNotNull($orig->where);
        $this->assertNull($orig->top);
        $this->assertNull($orig->columns[0]->alias);
        $this->assertSame(SqlProcessor::render($this->basis(), 'access'), SqlProcessor::render($orig, 'access'));
    }

    public function testKolomVerwijderenOpAliasNaamEnVolledigeNaam(): void
    {
        $s = $this->basis();
        $this->assertSame(1, $s->removeColumn('tblKlant.Plaats'));
        $this->assertSame(1, $s->removeColumn('Totaal'), 'zonder tabel op kolomnaam');
        $this->assertSame(0, $s->removeColumn('bestaatniet'));
        $this->assertCount(1, $s->columns);
        $s->column('tblKlant.Plaats', 'Stad');
        $this->assertSame(1, $s->removeColumn('stad'), 'op alias, hoofdletterongevoelig');
        $this->assertSame(['Naam'], array_map(fn(SqlColumn $c) => $c->expr->name, $s->columns));
        $s->column('tblKlant.Plaats', 'Naam');
        $this->assertSame(2, $s->removeColumn('Naam'), 'een alias en een kolomnaam met dezelfde naam gaan allebei weg');
        $s->clearColumns();
        $this->begint('SELECT *', SqlProcessor::render($s, 'access'));
    }

    public function testJoinVerwijderenEnToevoegen(): void
    {
        $s = $this->basis();
        $this->assertSame(1, $s->removeJoin('TBLORDER'), 'hoofdletterongevoelig');
        $this->assertSame(0, $s->removeJoin('tblOrder'));
        $s->removeColumn('tblOrder.Totaal');
        $s->where(null);
        $this->assertSame(['tblKlant'], $s->tableNames());
        $this->assertCount(4, $this->rijen($s, 'Naam'));
        $s->joinTable('LEFT', 'tblOrder', 'tblKlant.ID', 'tblOrder.fkKlant')->column('tblOrder.Totaal');
        $this->assertCount(5, $this->rijen($s, 'Naam'), 'Bakker zonder order blijft bij LEFT');
        $this->assertSame(SqlJoin::LEFT, $s->joins[0]->type);
    }

    public function testVoorwaardenToevoegenVervangenEnWissen(): void
    {
        $s = $this->basis();
        $s->andWhere(SqlExpr::eq('tblKlant.Plaats', 'Utrecht'));
        $this->assertSame(['Jansen', 'Jansen'], $this->rijen($s, 'Naam'));
        $s->orWhere(SqlExpr::eq('tblKlant.Plaats', 'Zwolle'));
        $this->assertSame(['Jansen', 'Jansen', "O'Brien"], $this->rijen($s, 'Naam'));
        $s->andWhere(SqlExpr::compare('tblOrder.Totaal', '<', 60));
        $this->assertStringContainsString('(', explode('WHERE', $this->sqlite($s))[1], 'een OR die al in de WHERE staat krijgt haakjes voor het volgende AND');
        $this->assertSame(['Jansen'], $this->rijen($s, 'Naam'), '(totaal > 10 AND Utrecht OR Zwolle) AND totaal < 60');
        $s->where(SqlExpr::eq('tblKlant.Plaats', 'Zwolle'));
        $this->assertSame(["O'Brien"], $this->rijen($s, 'Naam'));
        $s->where(null);
        $this->assertStringNotContainsString('WHERE', $this->sqlite($s));
        $leeg = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->andWhere(SqlExpr::eq('tblKlant.ID', 1));
        $this->assertSame(['Jansen'], $this->rijen($leeg, 'Naam'), 'andWhere op een lege WHERE zet gewoon de voorwaarde');
        $leeg2 = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->orWhere(SqlExpr::eq('tblKlant.ID', 2));
        $this->assertSame(["O'Brien"], $this->rijen($leeg2, 'Naam'));
    }

    public function testTabelnaamEnAliasWijzigenInHetObject(): void
    {
        $s = SqlSelect::from('tblKlant', 'k')->column('k.Naam')->column('o.Totaal')->joinTable('INNER', 'tblOrder', 'k.ID', 'o.fkKlant', 'o')->orderByColumn('o.Totaal');
        $this->assertSame(['tblKlant', 'tblOrder'], $s->tableNames());
        $this->assertStringContainsString('FROM [tblKlant] AS [k]', $this->sqlite($s));
        $this->assertSame(['20', '50', '75', '100'], array_map(fn($v) => (string) (int) $v, array_slice($this->rijen($s, 'Totaal'), 0, 4)));
        $s->from->alias = 'klant';
        foreach ($s->columns as $c) {
            if ($c->expr->table === 'k') {
                $c->expr->table = 'klant';
            }
        }
        $s->joins[0]->on = SqlExpr::binary('=', SqlExpr::col('klant.ID'), SqlExpr::col('o.fkKlant'));
        $this->assertStringContainsString('[klant].[Naam]', $this->sqlite($s));
        $this->assertCount(4, $this->rijen($s, 'Naam'), 'vier orders');
    }

    public function testTabelverwijzingenInUitdrukkingenVindenEnWijzigenMetWalk(): void
    {
        $s = $this->basis();
        $this->assertSame(['tblorder'], $s->where->tableRefs());
        $s->where->walk(function (SqlExpr $e) {
            if ($e->type === SqlExpr::COLUMN && $e->table === 'tblOrder') {
                $e->table = 'tblOrder';
                $e->name = 'Totaal';
            }
        });
        $count = 0;
        $s->joins[0]->on->walk(function (SqlExpr $e) use (&$count) {
            $count += $e->type === SqlExpr::COLUMN ? 1 : 0;
        });
        $this->assertSame(2, $count);
    }

    public function testEenKolomMetEenUitdrukkingVervangenDoorEenFunctie(): void
    {
        $s = $this->basis();
        $s->columns[0]->expr = SqlExpr::func('UPPER', [SqlExpr::col('tblKlant.Naam')]);
        $s->columns[0]->alias = 'NAAM';
        $this->assertSame('DE VRIES', $this->rijen($s, 'NAAM')[0], 'gesorteerd op naam: De Vries eerst');
        $this->assertStringContainsString('UCase([tblKlant].[Naam]) AS [NAAM]', SqlProcessor::render($s, 'access'), 'UPPER heet in Access UCase');
        $this->assertStringContainsString('UPPER([tblKlant].[Naam]) AS [NAAM]', SqlProcessor::render($s, 'sqlite'));
    }

    // ---------- object -> SQL -> object ----------

    public function testGebouwdObjectKomtNaSqlEnParserHetzelfdeTerug(): void
    {
        $s = $this->basis()->distinct()->top(5)->andWhere(SqlExpr::any(SqlExpr::eq('tblKlant.Plaats', 'Utrecht'), SqlExpr::isNull('tblKlant.Plaats')));
        foreach (['access', 'sqlserver', 'sqlite', 'postgres'] as $d) {
            $sql = SqlProcessor::render($s, $d);
            $terug = SqlProcessor::parse($sql, $d);
            $this->assertSame($sql, SqlProcessor::render($terug, $d), $d . ': object -> SQL -> object -> SQL is gelijk');
            $this->assertSame(array_map('strtolower', $s->tableNames()), array_map('strtolower', $terug->tableNames()), $d . ' (PostgreSQL schrijft namen in kleine letters)');
            $this->assertCount(3, $terug->columns, $d);
        }
    }

    public function testGebouwdObjectNaarHetOntwerp(): void
    {
        $s = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->column('tblOrder.Totaal', 'Bedrag')
            ->joinTable('LEFT', 'tblOrder', 'tblKlant.ID', 'tblOrder.fkKlant')
            ->where(SqlExpr::all(SqlExpr::like('tblKlant.Naam', '%a%'), SqlExpr::between('tblOrder.Totaal', 10, 90)))
            ->orderByColumn('tblOrder.Totaal', 'DESC')->top(10);
        $d = SqlProcessor::toDesigner($s);
        $this->assertSame(['tblKlant', 'tblOrder'], $d['tables']);
        $this->assertSame('LEFT', $d['joins'][0]['type']);
        $this->assertSame(['contains', 'between'], array_column($d['conditions'], 'operator'));
        $this->assertSame(['10', '90'], [$d['conditions'][1]['value'], $d['conditions'][1]['value2']]);
        $this->assertSame('Bedrag', $d['fields'][1]['alias']);
        $this->assertSame([['table' => 'tblOrder', 'field' => 'Totaal', 'direction' => 'desc']], $d['sorting']);
        $this->assertSame(10, $d['topN']);
    }

    public function testToDesignerWijzigtHetObjectNiet(): void
    {
        $s = SqlSelect::from('tblKlant', 'k')->column('k.Naam')->where(SqlExpr::eq('k.Plaats', 'Utrecht'));
        $voor = serialize($s);
        SqlProcessor::toDesigner($s);
        $this->assertSame($voor, serialize($s), 'aliassen worden in een kopie opgelost');
    }

    public function testRendererWijzigtHetObjectNiet(): void
    {
        $s = $this->basis()->top(5);
        $voor = serialize($s);
        foreach (['access', 'sqlserver', 'sqlite', 'postgres'] as $d) {
            SqlProcessor::render($s, $d);
        }
        $this->assertSame($voor, serialize($s), 'schrijven per dialect laat het object ongemoeid (TOP blijft TOP)');
        $this->assertSame(5, $s->top);
        $this->assertNull($s->limit);
    }

    public function testHetzelfdeObjectPerDialectGeeftDeVerwachteSyntax(): void
    {
        $s = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->joinTable('INNER', 'tblOrder', 'tblKlant.ID', 'tblOrder.fkKlant')
            ->where(SqlExpr::compare('tblOrder.Datum', '>=', new \DateTime('2026-02-01')))->top(3);
        $verwacht = [
            'access' => ['SELECT TOP 3 [tblKlant].[Naam]', 'FROM ([tblKlant]', '>= #02/01/2026#'],
            'sqlserver' => ['SELECT TOP 3 [tblKlant].[Naam]', "FROM [tblKlant]\nINNER JOIN", ">= CAST('2026-02-01' AS DATETIME)"],
            'sqlite' => ['SELECT [tblKlant].[Naam]', 'FROM [tblKlant]', "LIMIT 3"],
            'postgres' => ['SELECT "tblklant"."naam"', 'FROM "tblklant"', "LIMIT 3"],
        ];
        foreach ($verwacht as $d => $delen) {
            $sql = SqlProcessor::render($s, $d);
            foreach ($delen as $deel) {
                $this->assertStringContainsString($deel, $sql, $d);
            }
        }
        $this->assertCount(3, $this->rijen($s, 'Naam'));
    }

    public function testFullJoinUitHetObjectInAccessGeeftEenWaarschuwing(): void
    {
        $s = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->joinTable('FULL', 'tblOrder', 'tblKlant.ID', 'tblOrder.fkKlant');
        [$sql, $w] = SqlProcessor::renderWithWarnings($s, 'access');
        $this->assertStringContainsString('LEFT JOIN', $sql);
        $this->assertCount(1, $w);
        $this->assertSame(SqlJoin::FULL, $s->joins[0]->type, 'het object houdt FULL: alleen de Access-uitvoer wordt LEFT');
        [$sql, $w] = SqlProcessor::renderWithWarnings($s, 'postgres');
        $this->assertStringContainsString('FULL JOIN', $sql);
        $this->assertSame([], $w);
    }

    public function testRawUitdrukkingHerquotetBlokhakenOpAnsiDialecten(): void
    {
        $s = SqlSelect::from('tblKlant')->column('tblKlant.Naam')->where(SqlExpr::raw("[tblKlant].[Plaats] = 'a [b]' AND [tblKlant].[Actief] = 1"));
        $this->assertStringContainsString('WHERE [tblKlant].[Plaats] = \'a [b]\' AND [tblKlant].[Actief] = 1', SqlProcessor::render($s, 'access'));
        $this->assertStringContainsString('WHERE "tblklant"."plaats" = \'a [b]\' AND "tblklant"."actief" = 1', SqlProcessor::render($s, 'postgres'), 'PostgreSQL: [namen] worden "namen" in kleine letters; tekst tussen apostrofs blijft staan');
    }
}
