<?php

declare(strict_types=1);

/**
 * AccessOffsetTest — Access kent geen OFFSET, en dat gaat nooit stil fout:
 *  - als RecordSet (Database::openRS) vraagt de query offset+limit rijen met TOP en laat de RecordSet de eerste $offset rijen weg: record
 *    offset+1 is het eerste record, MoveFirst springt daarheen, de telling klopt;
 *  - overal anders (SQL::processSQL, query(), fetchAll, ...) is OFFSET voor Access een harde stop: een \Error (UnsupportedSqlError) die geen
 *    catch (\Exception) opvangt, dus geen soft resultaat waarna de code met verkeerde gegevens doorgaat;
 *  - een UNION of TOP n PERCENT met OFFSET kan niet correct en stopt ook hard.
 *
 * Run with: php cma/tests/TestRunner.php AccessOffsetTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';

use App\Library\RecordSet;
use App\Library\SQL;
use App\Library\UnsupportedSqlError;

class AccessOffsetTest extends TestCase
{
    private function pdo(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, naam TEXT)');
        for ($i = 1; $i <= 30; $i++) {
            $pdo->exec("INSERT INTO t VALUES ($i, 'rij$i')");
        }
        return $pdo;
    }

    /** @return int[] de id's die een RecordSet teruggeeft */
    private function ids(RecordSet $rs): array
    {
        $ids = [];
        while (!$rs->EOF) {
            $ids[] = (int) $rs->fields['id'];
            $rs->MoveNext();
        }
        return $ids;
    }

    public function testRecordSetLaatDeEersteRijenWegForwardOnly(): void
    {
        $stmt = $this->pdo()->query('SELECT id FROM t ORDER BY id LIMIT 15');
        $this->assertSame(range(11, 15), $this->ids(new RecordSet($stmt, false, false, 10)));
    }

    public function testRecordSetLaatDeEersteRijenWegScrollableEnMoveFirstSpringtDaarheen(): void
    {
        $stmt = $this->pdo()->query('SELECT id FROM t ORDER BY id LIMIT 15');
        $rs = new RecordSet($stmt, true, false, 10);
        $this->assertSame(11, (int) $rs->fields['id'], 'het eerste record is record 11');
        $rs->MoveLast();
        $this->assertSame(15, (int) $rs->fields['id']);
        $rs->MoveFirst();
        $this->assertSame(11, (int) $rs->fields['id'], 'MoveFirst gaat naar record 11, niet naar record 1');
        $this->assertSame(range(11, 15), $this->ids($rs));
    }

    public function testRecordSetArrayModeEnEenOffsetGroterDanHetAantalRijen(): void
    {
        $rs = new RecordSet(new \ArrayIterator([['id' => 1], ['id' => 2], ['id' => 3]]), true, true, 1);
        $this->assertSame([2, 3], $this->ids($rs));
        $leeg = new RecordSet(new \ArrayIterator([['id' => 1]]), true, true, 5);
        $this->assertTrue($leeg->EOF, 'een offset voorbij het einde: geen records, geen fout');
        $zonder = new RecordSet($this->pdo()->query('SELECT id FROM t ORDER BY id LIMIT 3'), true);
        $this->assertSame([1, 2, 3], $this->ids($zonder), 'zonder offset ongewijzigd');
    }

    public function testDeQueryVraagOffsetPlusLimitRijen(): void
    {
        [$sql, $offset] = SQL::splitAccessOffset('SELECT a FROM t ORDER BY a LIMIT 5 OFFSET 10');
        $this->assertSame(10, $offset);
        $this->assertSame('SELECT TOP 15 [a] FROM [t] ORDER BY [a] ASC', $sql);
        [$sql, $offset] = SQL::splitAccessOffset('SELECT TOP 5 a FROM t ORDER BY a OFFSET 10');
        $this->assertSame([10, 'SELECT TOP 15 [a] FROM [t] ORDER BY [a] ASC'], [$offset, $sql], 'TOP bij een OFFSET is een LIMIT');
        [$sql, $offset] = SQL::splitAccessOffset('SELECT a FROM t ORDER BY a OFFSET 10');
        $this->assertSame([10, 'SELECT [a] FROM [t] ORDER BY [a] ASC'], [$offset, $sql], 'zonder limiet: alles lezen, de RecordSet slaat er 10 over');
        [$sql, $offset] = SQL::splitAccessOffset('SELECT a FROM t LIMIT 5');
        $this->assertSame(['SELECT a FROM t LIMIT 5', 0], [$sql, $offset], 'zonder OFFSET blijft de tekst zoals hij kwam');
    }

    public function testMetOffsetKomtErEchtDeJuisteSliceUit(): void
    {
        // de bijbehorende tekst voor SQLite: dezelfde rijen als de TOP-query met 10 weggelaten
        [$sql, $offset] = SQL::splitAccessOffset('SELECT id FROM t ORDER BY id LIMIT 5 OFFSET 10');
        $sqlite = str_replace('TOP 15 ', '', str_replace(['[', ']'], '', $sql)) . ' LIMIT 15';
        $rs = new RecordSet($this->pdo()->query($sqlite), true, false, $offset);
        $this->assertSame(range(11, 15), $this->ids($rs), 'precies wat LIMIT 5 OFFSET 10 had moeten geven');
    }

    public function testBuitenEenRecordSetIsOffsetVoorAccessEenHardeStop(): void
    {
        foreach (['SELECT a FROM t ORDER BY a LIMIT 5 OFFSET 10', 'SELECT a FROM t OFFSET 3'] as $sql) {
            try {
                SQL::processSQL('ACCESS_VIA_ODBC', $sql);
                $this->assertTrue(false, 'processSQL moet hard stoppen: ' . $sql);
            } catch (UnsupportedSqlError $e) {
                $this->assertStringContainsString('niet ondersteund', $e->getMessage());
                $this->assertTrue($e instanceof \Error && !($e instanceof \Exception), 'een \Error: geen catch (\Exception) vangt hem op');
            }
        }
    }

    public function testEenUnionOfTopPercentMetOffsetStopHard(): void
    {
        foreach (['SELECT a FROM t UNION SELECT a FROM u OFFSET 5', 'SELECT TOP 10 PERCENT a FROM t ORDER BY a OFFSET 5'] as $sql) {
            try {
                SQL::splitAccessOffset($sql);
                $this->assertTrue(false, 'hoort hard te stoppen: ' . $sql);
            } catch (UnsupportedSqlError $e) {
                $this->assertTrue(true);
            }
        }
    }

    public function testAndereDialectenBlijvenOffsetKennen(): void
    {
        $m = \Cma\SqlProcessor::parse('SELECT a FROM t ORDER BY a LIMIT 5 OFFSET 10');
        $this->assertSame('SELECT [a] FROM [t] ORDER BY [a] ASC OFFSET 10 ROWS FETCH NEXT 5 ROWS ONLY', str_replace("\n", ' ', \Cma\SqlProcessor::render($m, 'sqlserver')));
        $this->assertSame('SELECT "a" FROM "t" ORDER BY "a" ASC LIMIT 5 OFFSET 10', str_replace("\n", ' ', \Cma\SqlProcessor::render($m, 'postgres')));
    }
}
