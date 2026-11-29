<?php

declare(strict_types=1);

/**
 * AccessOffsetEverywhereTest — SQL::splitAccessOffset() geldt in elke route van Database, niet alleen in openRS():
 * fetchAll, fetchOne, query, getFieldValue en getIds vragen voor Access TOP offset+limit en laten de eerste rijen weg, zodat de aanroeper
 * precies de rijen krijgt die LIMIT .. OFFSET .. vraagt. Een UNION met OFFSET blijft een harde stop.
 *
 * Run with: php cma/tests/TestRunner.php AccessOffsetEverywhereTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';

use App\Library\Database;
use App\Library\UnsupportedSqlError;

class AccessOffsetEverywhereTest extends TestCase
{
    private const SQL = 'SELECT ID FROM t ORDER BY ID LIMIT 5 OFFSET 10';

    private function odbc(int $rijen = 15): StubConnection
    {
        $conn = StubConnection::create();
        $conn->setDriverName('odbc');
        $data = [];
        for ($i = 1; $i <= $rijen; $i++) {
            $data[] = ['ID' => (string) $i];
        }
        $conn->enqueueResult($data);   // wat Access voor TOP 15 teruggeeft
        return $conn;
    }

    private function sql(StubConnection $conn): string
    {
        $call = $conn->getLastCall();
        return $call === null ? '' : (string) $call['sql'];
    }

    public function testGetIdsGeeftDeRijenElfTotVijftien(): void
    {
        $conn = $this->odbc();
        $ids = Database::getIds($conn, self::SQL);
        $this->assertSame('SELECT TOP 15 [ID] FROM [t] ORDER BY [ID] ASC', $this->sql($conn), 'TOP offset+limit, geen OFFSET');
        $this->assertSame('11,12,13,14,15', str_replace(' ', '', $ids));
    }

    public function testGetFieldValueGeeftHetEersteRecordNaDeOffset(): void
    {
        $conn = $this->odbc();
        $this->assertSame('11', (string) Database::getFieldValue($conn, self::SQL, 'ID'));
        $this->assertStringNotContainsString('OFFSET', $this->sql($conn));
    }

    public function testFetchAllEnFetchOneEnQueryLatenDeEersteRijenWeg(): void
    {
        $conn = $this->odbc();
        $rijen = Database::fetchAll(self::SQL, [], $conn);
        $this->assertSame(['11', '12', '13', '14', '15'], array_map(static fn($r) => (string) ($r['ID'] ?? $r['id'] ?? ''), $rijen));

        $conn = $this->odbc();
        $een = Database::fetchOne(self::SQL, [], $conn);
        $this->assertSame('11', (string) ($een['ID'] ?? $een['id'] ?? ''));

        $conn = $this->odbc();
        $stmt = Database::query(self::SQL, [], $conn);
        $eerste = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('11', (string) ($eerste['ID'] ?? $eerste['id'] ?? ''));
    }

    public function testZonderOffsetEnVoorAndereDatabasesVerandertErNiets(): void
    {
        $conn = $this->odbc();
        $this->assertSame('1', (string) Database::getFieldValue($conn, 'SELECT ID FROM t', 'ID'));
        $this->assertSame([self::SQL, 0], Database::splitOffset($this->sqliteVoorgeven(), self::SQL), 'geen Access: de SQL blijft, OFFSET is daar gewoon SQL');
    }

    private function sqliteVoorgeven(): StubConnection
    {
        $c = StubConnection::create();
        $c->setDriverName('sqlite');
        return $c;
    }

    public function testSkipRowsLaatPreciesNRijenWeg(): void
    {
        $conn = $this->odbc(4);
        $stmt = $conn->query('SELECT ID FROM t');
        Database::skipRows($stmt, 3);
        $this->assertSame('4', (string) ($stmt->fetch(\PDO::FETCH_ASSOC)['ID'] ?? ''));
        $conn = $this->odbc(2);
        $stmt = $conn->query('SELECT ID FROM t');
        Database::skipRows($stmt, 9);   // meer dan er zijn: geen fout, gewoon leeg
        $this->assertTrue($stmt->fetch(\PDO::FETCH_ASSOC) === false);
    }

    public function testEenUnionMetOffsetIsEenHardeStopInElkeRoute(): void
    {
        $sql = 'SELECT a FROM t UNION SELECT a FROM u OFFSET 5';
        foreach ([
            fn() => Database::getIds($this->odbc(), $sql),
            fn() => Database::getFieldValue($this->odbc(), $sql, 'a'),
            fn() => Database::fetchAll($sql, [], $this->odbc()),
        ] as $i => $aanroep) {
            try {
                $aanroep();
                $this->assertTrue(false, "route $i moet hard stoppen");
            } catch (UnsupportedSqlError $e) {
                $this->assertTrue($e instanceof \Error);
            }
        }
    }
}
