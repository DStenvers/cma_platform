<?php
/**
 * Tests for App\Library\Database error-path logging.
 *
 * Run with: php tests/TestRunner.php DatabaseErrorPathTest
 *
 * Pre-1.19.8 the Database static methods (query/executeQuery/openRS/
 * executeSingleRecord/execute) all called self::logError() in their
 * PDOException catches, but logError() was gated to dev/test
 * environments only — production silently swallowed every DB error.
 * There is no env-guard: error_log is always invoked.
 *
 * This test verifies the contract of a failed call by:
 *  - Sending a StubConnection that throws PDOException on execute
 *  - Capturing the test process's error_log to a tmp file
 *  - Asserting the failure is logged AND thrown as DatabaseException
 *
 * A failed query never comes back as null/[]/0: that read as "no records"
 * to the user and hid broken SQL for weeks. It throws, so it reaches the
 * error handler (page or JSON error, mail, admin toast). Code that expects
 * a failure catches DatabaseException itself.
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';

use App\Library\Database;
use App\Library\DatabaseException;

class DatabaseErrorPathTest extends TestCase
{
    private string $tmpLog;
    private string $originalErrorLog;

    public function setUp(): void
    {
        // Redirect error_log() output to a tmp file so we can assert on it.
        $this->tmpLog = sys_get_temp_dir() . '/db-error-path-' . bin2hex(random_bytes(4)) . '.log';
        touch($this->tmpLog);
        $this->originalErrorLog = (string)ini_get('error_log');
        ini_set('error_log', $this->tmpLog);
    }

    public function tearDown(): void
    {
        ini_set('error_log', $this->originalErrorLog);
        if (file_exists($this->tmpLog)) {
            @unlink($this->tmpLog);
        }
    }

    private function logContents(): string
    {
        clearstatcache(true, $this->tmpLog);
        return file_exists($this->tmpLog) ? (string)file_get_contents($this->tmpLog) : '';
    }

    // ------------------------------------------------------------------
    // Database::query — happy path returns statement
    // ------------------------------------------------------------------

    public function testQueryHappyPathReturnsStatement(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueResult([['ID' => 1, 'naam' => 'Alice']]);

        $stmt = Database::query('SELECT * FROM tblUsers', [], $conn);

        $this->assertNotNull($stmt, 'Happy-path query must return a statement, not null');
        $rows = $stmt->fetchAll();
        $this->assertEquals(1, count($rows));
        $this->assertEquals('Alice', $rows[0]['naam']);
    }

    // ------------------------------------------------------------------
    // Database::query — exception path throws AND logs
    // ------------------------------------------------------------------
    private function failing(string $sql, array $params, $conn): ?DatabaseException
    {
        try {
            Database::query($sql, $params, $conn);
        } catch (DatabaseException $e) {
            return $e;
        }
        return null;
    }

    public function testQueryWithFailedExecuteThrows(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueException(new \PDOException('SQLSTATE[42000]: Syntax error near tblUsers'));
        $e = $this->failing('SELECT * FROM tblUsers WHERE x', [], $conn);
        $this->assertNotNull($e, 'a failed query must throw DatabaseException, not return null');
        $this->assertEquals('SELECT * FROM tblUsers WHERE x', $e->getSql());
        $this->assertStringContainsString('Syntax error near tblUsers', $e->getMessage());
        $this->assertTrue($e->getPrevious() instanceof \PDOException, 'the driver exception travels along as previous');
    }

    public function testFailureIsListedForTheRequest(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueException(new \PDOException('Listed failure'));
        $before = count(Database::getErrors());
        $this->failing('SELECT 2', [], $conn);
        $errors = Database::getErrors();
        $this->assertEquals($before + 1, count($errors));
        $last = end($errors);
        $this->assertStringContainsString('Listed failure', $last['message']);
        $this->assertEquals('SELECT 2', $last['sql']);
    }

    public function testQueryFailureWritesSqlToErrorLog(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueException(new \PDOException('Syntax error'));

        $this->failing('UPDATE tblUsers SET x = ?', ['v'], $conn);

        $log = $this->logContents();
        $this->assertStringContainsString('[SQL ERROR]', $log);
        $this->assertStringContainsString('Syntax error', $log, 'PDOException message must appear');
        $this->assertStringContainsString('UPDATE tblUsers SET x = ?', $log, 'Failing SQL must be logged');
    }

    public function testQueryFailureLogsParameters(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueException(new \PDOException('Constraint violation'));

        $this->failing('INSERT INTO tblUsers (naam, email) VALUES (?, ?)', ['Alice', 'a@x'], $conn);

        $log = $this->logContents();
        $this->assertStringContainsString('Alice', $log, 'Bound parameters must appear in the log');
        $this->assertStringContainsString('a@x', $log);
    }

    public function testQueryFailureLogsRegardlessOfEnvironment(): void
    {
        // Logging must not depend on omgeving (it once only logged on L/O/T)
        // or Application::get('test') was truthy. Production was silent.
        // Now: log unconditionally. Explicitly set "production-like" state
        // and verify the log still receives the entry.
        \App\Library\Application::set('omgeving', 'P');
        \App\Library\Application::set('test', false);

        $conn = StubConnection::create();
        $conn->enqueueException(new \PDOException('Connection lost'));

        $this->failing('SELECT 1', [], $conn);

        $log = $this->logContents();
        $this->assertStringContainsString('Connection lost', $log,
            'contract: PDOException must be logged even in production (omgeving=P)');
    }

    // ------------------------------------------------------------------
    // getFieldValue, getIds, executeWithRetry and Cache::retrieve — same contract: they ran their
    // own query and once turned a failure into null / '' / 0 / an empty list, which read as "no
    // record". The page answered 200 and only the error log showed it (on a busy day hundreds of
    // lines from a handful of pages).
    // ------------------------------------------------------------------

    /** @param callable():mixed $aanroep */
    private function gooit(callable $aanroep): ?DatabaseException
    {
        try {
            $aanroep();
        } catch (DatabaseException $e) {
            return $e;
        }
        return null;
    }

    public function testGetFieldValueThrowsOnAFailedQuery(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueException(new \PDOException('Too few parameters'));
        $e = $this->gooit(fn() => Database::getFieldValue($conn, 'SELECT fkGeen FROM tblX WHERE ID=1', 'fkGeen'));
        $this->assertNotNull($e, 'getFieldValue must throw DatabaseException, not return null');
        $this->assertEquals('SELECT fkGeen FROM tblX WHERE ID=1', $e->getSql());
        $this->assertStringContainsString('[SQL ERROR]', $this->logContents());
    }

    public function testGetFieldValueWithoutARecordIsStillNull(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueResult([]);
        $this->assertNull(Database::getFieldValue($conn, 'SELECT naam FROM tblX WHERE ID=0', 'naam'), 'no record is not an error');
    }

    public function testGetIdsThrowsOnAFailedQuery(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueException(new \PDOException('Syntax error'));
        $this->assertNotNull($this->gooit(fn() => Database::getIds($conn, 'SELECT ID FROM tblX WHERE')), "getIds must throw, not return ''");
    }

    public function testCacheRetrieveThrowsOnAFailedQuery(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueException(new \PDOException('Syntax error'));
        $e = $this->gooit(fn() => \App\Library\Cache::retrieve('dbfout_' . bin2hex(random_bytes(4)), $conn, 'SELECT x FROM'));
        $this->assertNotNull($e, 'Cache::retrieve must throw, not return an empty list (the rights read as "no rights")');
    }

    // ------------------------------------------------------------------
    // Database::execute — same error contract
    // ------------------------------------------------------------------

    public function testExecuteWithoutConnectionThrows(): void
    {
        // Database::execute uses the pool connection. Without one configured
        // the call must fail loudly — never come back as "0 rows affected".
        \App\Library\Application::set('conn_data', '');
        \App\Library\Application::set('conn_data_path', '');
        $threw = false;
        try {
            Database::execute('INSERT INTO t (x) VALUES (1)');
        } catch (\Throwable $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Database::execute without a connection must throw, not return 0');
    }

    // ------------------------------------------------------------------
    // Database::getLastError — populated after a failure
    // ------------------------------------------------------------------

    public function testLastErrorReflectsLastFailure(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueException(new \PDOException('Specific failure message'));

        $this->failing('SELECT 1', [], $conn);

        $this->assertEquals('Specific failure message', Database::getLastError());
    }

    // ------------------------------------------------------------------
    // Database::cleanErrorMessage — pure string sanitiser (no connection)
    //
    // Strips SQLSTATE codes, PDO/ODBC/driver prefixes, [Microsoft][…]
    // noise, connection-string details and numeric error codes so the
    // user sees a human-readable message. Capitalises the first letter.
    // ------------------------------------------------------------------

    public function testCleanErrorStripsSqlStateAndErrorCode(): void
    {
        $this->assertEquals(
            'No such table',
            Database::cleanErrorMessage(
                'SQLSTATE[42S02]: Base table or view not found: -1305 no such table'
            )
        );
    }

    public function testCleanErrorStripsMicrosoftOdbcPrefix(): void
    {
        $this->assertEquals(
            'Too few parameters',
            Database::cleanErrorMessage('[Microsoft][ODBC Microsoft Access Driver] too few parameters')
        );
    }

    public function testCleanErrorStripsPdoPrefix(): void
    {
        $this->assertEquals(
            'Syntax error',
            Database::cleanErrorMessage('PDO::prepare(): syntax error')
        );
    }

    public function testCleanErrorCapitalisesFirstLetter(): void
    {
        $this->assertEquals('Disk full', Database::cleanErrorMessage('disk full'));
    }

    public function testCleanErrorEmptyStaysEmpty(): void
    {
        // Must not blow up on an empty message (mb_substr on '' is safe).
        $this->assertEquals('', Database::cleanErrorMessage(''));
    }

    public function testCleanErrorPreservesUnicodeBody(): void
    {
        // Capitalisation is mb-aware; the body text is left intact.
        $this->assertEquals('Ünïcode blijft staan', Database::cleanErrorMessage('ünïcode blijft staan'));
    }

    public function testForgetErrorsSinceDropsOnlyTheNewerOnes(): void
    {
        $conn = StubConnection::create();
        $conn->enqueueException(new \PDOException('first'));
        $this->failing('SELECT 1', [], $conn);
        $mark = count(Database::getErrors());
        $conn->enqueueException(new \PDOException('retried away'));
        $this->failing('SELECT 2', [], $conn);
        $this->assertEquals($mark + 1, count(Database::getErrors()));
        Database::forgetErrorsSince($mark);
        $this->assertEquals($mark, count(Database::getErrors()), 'the recovered failure is gone');
        $errors = Database::getErrors();
        $last = end($errors);
        $this->assertStringContainsString('First', $last['message'] ?? '', 'the older one stays (cleanErrorMessage capitalises)');
    }
}
