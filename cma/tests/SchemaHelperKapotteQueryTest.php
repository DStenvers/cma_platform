<?php
/**
 * Een kapotte opgeslagen query of ontbrekende tabel in een overzicht van de hele database (rapportontwerper, Database sync) is geen fout van
 * het CMA: getColumns() geeft hem aan $bijFout in plaats van hem te melden, en leest de rest gewoon.
 *
 * Run with: php tests/TestRunner.php SchemaHelperKapotteQueryTest
 */
require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/SchemaHelper.php';

use Cma\SchemaHelper;

class SchemaHelperKapotteQueryTest extends TestCase
{
    public function testKapotteQueryGaatNaarDeAanroeper(): void
    {
        $pdo = new class ('sqlite::memory:') extends \PDO {
            public function query(string $q, ?int $m = null, mixed ...$a): \PDOStatement|false
            {
                if (str_contains($q, 'Query4')) {
                    throw new \PDOException('Query must have at least one destination field.');
                }
                return parent::query($q);
            }
        };
        $pdo->exec('CREATE TABLE goed (ID INTEGER, Naam TEXT)');
        $fouten = [];
        $bijFout = function (\Throwable $e) use (&$fouten): void { $fouten[] = $e->getMessage(); };
        $this->assertSame([], SchemaHelper::getColumns($pdo, 'Query4', false, $bijFout));
        $this->assertSame(['Query must have at least one destination field.'], $fouten);
        $this->assertSame(['ID', 'Naam'], array_column(SchemaHelper::getColumns($pdo, 'goed', false, $bijFout), 'name'));
        $this->assertSame(1, count($fouten));
    }
}
