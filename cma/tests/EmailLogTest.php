<?php
/**
 * Tests for EmailLogService
 *
 * Run with: php tests/TestRunner.php EmailLogTest
 *
 * Tests the email logging system end-to-end:
 * - Table existence, hook registration, env variable
 * - Log insert, getById, resend, delete, cleanup
 * - Form definition, API endpoint, JS, menu entry
 */

require_once __DIR__ . '/TestRunner.php';
// This test needs a full CMA + DB (it queries tblEmailLog directly). The
// parent _bootstrap.php lives one level up from cma/ in a consumer site,
// but is absent in the bare platform repo. PHP "hoists" top-level class
// declarations at compile time so a plain `return` here would still
// register the class with TestRunner; we wrap the whole declaration in
// an if-block so the class is only declared when the bootstrap is
// reachable.
if (file_exists(dirname(dirname(__DIR__)) . '/_bootstrap.php')) {
    require_once dirname(__DIR__) . '/bootstrap.inc';

class EmailLogTest extends TestCase
{
    private static ?int $testEmailId = null;

    // ========================================================================
    // Infrastructure tests
    // ========================================================================

    public function testTableExists(): void
    {
        $conn = Database::getConnection('data');
        $this->assertNotNull($conn, 'Geen verbinding met data database');
        // Will throw if table doesn't exist
        $conn->query("SELECT TOP 1 ID FROM tblEmailLog");
        $this->assertTrue(true);
    }

    public function testAfterSendHookRegistered(): void
    {
        $this->assertNotNull(Email::$afterSend, 'Hook is niet geregistreerd - controleer App\\Library\\Bootstrap::registerEmailLog()');
        $this->assertTrue(is_callable(Email::$afterSend), 'Hook is geen callable');
    }

    public function testEmailLogEnabledEnv(): void
    {
        $value = $_ENV['EMAIL_LOG_ENABLED'] ?? 'true';
        $this->assertTrue($value !== 'false', 'EMAIL_LOG_ENABLED staat op false');
    }

    // ========================================================================
    // Functional tests
    // ========================================================================

    public function testSendAndLog(): void
    {
        $conn = Database::getConnection('data');
        $before = (int)$conn->query("SELECT COUNT(*) FROM tblEmailLog")->fetchColumn();

        $email = Email::create()
            ->setSubject('[TEST] EmailLogTest - ' . date('Y-m-d H:i:s'))
            ->setBody('Automatische test.<BR>Tijdstip: ' . date('Y-m-d H:i:s'))
            ->setUseTemplate(false)
            ->addRecipient('test@example.com');
        $email->send();

        $after = (int)$conn->query("SELECT COUNT(*) FROM tblEmailLog")->fetchColumn();
        $this->assertGreaterThan($before, $after, 'E-mail werd niet gelogd');

        $stmt = $conn->query("SELECT TOP 1 * FROM tblEmailLog ORDER BY ID DESC");
        $record = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotNull($record, 'Geen record gevonden na verzending');

        self::$testEmailId = (int)$record['ID'];

        $this->assertNotEmpty($record['mail_subject'], 'mail_subject is leeg');
        $this->assertStringContainsString('test@example.com', $record['mail_to'], 'mail_to mist test@example.com');
        $this->assertNotEmpty($record['mail_status'], 'mail_status is leeg');
        $this->assertNotEmpty($record['datestamp'], 'datestamp is leeg');
    }

    public function testGetById(): void
    {
        $this->assertNotNull(self::$testEmailId, 'Geen test e-mail ID (testSendAndLog gefaald?)');
        $record = (new EmailLogService(\Cma\Context::current()))->getById(self::$testEmailId);
        $this->assertNotNull($record, 'Record niet gevonden via getById');
        $this->assertEquals(self::$testEmailId, (int)$record['ID']);
    }

    public function testResend(): void
    {
        $this->assertNotNull(self::$testEmailId, 'Geen test e-mail ID');
        $result = (new EmailLogService(\Cma\Context::current()))->resend(self::$testEmailId);
        // In simulation mode the result depends on environment, but it shouldn't crash
        $this->assertIsArray($result, 'Resend gaf geen array terug');
        $this->assertArrayHasKey('success', $result);
        $this->assertArrayHasKey('error', $result);
    }

    public function testResendInvalidId(): void
    {
        $result = (new EmailLogService(\Cma\Context::current()))->resend(999999);
        $this->assertFalse($result['success'], 'Resend van ongeldig ID zou moeten falen');
        $this->assertNotEmpty($result['error'], 'Foutmelding ontbreekt');
    }

    public function testDelete(): void
    {
        $this->assertNotNull(self::$testEmailId, 'Geen test e-mail ID');
        $success = (new EmailLogService(\Cma\Context::current()))->delete(self::$testEmailId);
        $this->assertTrue($success, 'Delete gaf false terug');
        $record = (new EmailLogService(\Cma\Context::current()))->getById(self::$testEmailId);
        $this->assertNull($record, 'Record bestaat nog na delete');
    }

    public function testCleanup(): void
    {
        // Just verify cleanup runs without errors
        (new EmailLogService(\Cma\Context::current()))->cleanup();
        $this->assertTrue(true);
    }

    // ========================================================================
    // File/config existence tests
    // ========================================================================

    public function testFormDefinitionExists(): void
    {
        $path = dirname(__DIR__) . '/assets/forms/definitions/emaillog.json';
        $this->assertTrue(file_exists($path), 'emaillog.json niet gevonden');
        $json = json_decode(file_get_contents($path), true);
        $this->assertNotNull($json, 'Ongeldig JSON');
        $this->assertEquals('emaillog', $json['name'] ?? '');
        $this->assertEquals('tblEmailLog', $json['table'] ?? '');
    }

    public function testApiEndpointExists(): void
    {
        $path = dirname(__DIR__) . '/api/email-actions.php';
        $this->assertTrue(file_exists($path), 'email-actions.php niet gevonden');
    }

    public function testJsFunction(): void
    {
        $this->assertContains('assets/js/email-log.js', cma_form_js_bundle(), 'email-log.js zit niet in de bundel van de formulieren');
    }

    public function testMenuEntry(): void
    {
        $path = dirname(__DIR__, 2) . '/data/menu.json';
        $this->assertTrue(file_exists($path), 'menu.json niet gevonden');
        $content = file_get_contents($path);
        $this->assertStringContainsString('"emaillog"', $content, '"emaillog" niet in menu.json');
    }

    // ========================================================================
    // Cleanup
    // ========================================================================

    public function testZCleanupTestRecords(): void
    {
        $conn = Database::getConnection('data');
        if ($conn) {
            $conn->exec("DELETE FROM tblEmailLog WHERE mail_subject LIKE '%[TEST] EmailLogTest%'");
        }
        $this->assertTrue(true);
    }
}

} // end if (file_exists parent bootstrap)

/**
 * Deterministic, bootstrap-free coverage for EmailLogService.
 *
 * The EmailLogTest class above needs a full CMA + real tblEmailLog and only
 * declares when the parent _bootstrap.php exists (consumer site). In the bare
 * platform repo it runs zero tests. This class fills that gap without a DB:
 *  - the pure address (de)serialisation helpers, via reflection;
 *  - getById / delete / cleanup / resend against a StubConnection injected
 *    into Database's connection pool, asserting the SQL shape and the
 *    null-connection / not-found error paths.
 */
require_once __DIR__ . '/StubConnection.php';
require_once dirname(__DIR__) . '/autoload.php';
require_once dirname(__DIR__) . '/classes/Services/EmailLogService.php';

use Cma\Services\EmailLogService;

class EmailLogServiceUnitTest extends TestCase
{
    private StubConnection $conn;
    private EmailLogService $svc;

    public function setUp(): void
    {
        // No global state: the service gets its own connection and retention setting through a test context
        $this->conn = StubConnection::create();
        $this->svc = new EmailLogService(\Cma\Context::forTest([
            'connection' => fn(string $naam): \PDO => $this->conn,
            'setting' => static fn(string $k, mixed $d = null): mixed => $k === 'email_log_retention_days' ? 30 : $d,
        ]));
    }

    private function callPrivate(string $method, array $args): mixed
    {
        $m = new \ReflectionMethod(EmailLogService::class, $method);
        $m->setAccessible(true);
        return $m->invoke(null, ...$args);
    }

    // ---- Pure address helpers -----------------------------------------

    public function testFormatAddressesRendersNameAndEmail(): void
    {
        $out = $this->callPrivate('formatAddresses', [[
            ['alice@example.test', 'Alice'],
            ['bob@example.test', 'Bob'],
        ]]);
        $this->assertEquals('Alice <alice@example.test>, Bob <bob@example.test>', $out);
    }

    public function testFormatAddressesOmitsAngleBracketsWhenNoName(): void
    {
        $out = $this->callPrivate('formatAddresses', [[
            ['alice@example.test', ''],
        ]]);
        $this->assertEquals('alice@example.test', $out);
    }

    public function testFormatAddressesAcceptsPlainStringEntries(): void
    {
        // Non-array entries pass through verbatim.
        $out = $this->callPrivate('formatAddresses', [['plain@example.test']]);
        $this->assertEquals('plain@example.test', $out);
    }

    public function testFormatAddressesEmptyGivesEmptyString(): void
    {
        $this->assertEquals('', $this->callPrivate('formatAddresses', [[]]));
    }

    /** Voor de bestaande logregels (migratie 9.33.0). */
    public function testAdresNietHerhaaldAlsNaam(): void
    {
        foreach ([
            'a@example.test <a@example.test>' => 'a@example.test',
            'a@example.test <a@example.test>, Bob <b@example.test>, c@example.test <C@example.test>' => 'a@example.test, Bob <b@example.test>, C@example.test',
            'a@example.test <b@example.test>' => 'a@example.test <b@example.test>',
            'Jansen, a@example.test' => 'Jansen, a@example.test',
            '' => '',
        ] as $in => $uit) {
            $this->assertEquals($uit, EmailLogService::withoutRepeatedAddress($in));
        }
    }

    public function testParseAddressesExtractsFromAngleBrackets(): void
    {
        $out = $this->callPrivate('parseAddresses', ['Alice <alice@example.test>, bob@example.test']);
        $this->assertEquals(['alice@example.test', 'bob@example.test'], $out);
    }

    public function testParseAddressesSkipsEmptyParts(): void
    {
        // Trailing comma / blank segment must not yield an empty address.
        $out = $this->callPrivate('parseAddresses', ['a@example.test, , b@example.test,']);
        $this->assertEquals(['a@example.test', 'b@example.test'], $out);
    }

    public function testFormatThenParseRoundTrips(): void
    {
        $formatted = $this->callPrivate('formatAddresses', [[
            ['alice@example.test', 'Alice'],
            ['bob@example.test', 'Bob'],
        ]]);
        $parsed = $this->callPrivate('parseAddresses', [$formatted]);
        $this->assertEquals(['alice@example.test', 'bob@example.test'], $parsed);
    }

    // ---- getById / delete / cleanup against the stub ------------------

    public function testGetByIdReturnsRowWhenFound(): void
    {
        $this->conn->enqueueResult([['ID' => 5, 'mail_subject' => 'Hi']]);
        $row = $this->svc->getById(5);
        $this->assertNotNull($row);
        $this->assertEquals('Hi', $row['mail_subject']);

        $call = $this->conn->getLastCall();
        $this->assertStringContainsString('FROM [tblEmailLog]', $call['sql']);
        $this->assertStringContainsString('mail_error', $call['sql'], 'memo columns (mail_body/mail_error) must be selected last');
        $this->assertEquals([5], $call['params'], 'ID must be bound as a parameter');
    }

    /** Access levert Windows-1252, en een teken daarbuiten als &#NNN;: het venster, opnieuw verzenden en doorsturen krijgen de echte tekens. */
    public function testGetByIdZetTekensVanAccessOm(): void
    {
        $this->conn->setDriverName('odbc');
        \App\Library\Database::setUnicodeCodes(true);
        try {
            $this->conn->enqueueResult([['ID' => 5, 'mail_subject' => 'mijn&#9679;RINO', 'mail_body' => "<p>E\xE9n caf\xE9 \x96 \x80 5 &#39;x&#39;</p>", 'mail_error' => null]]);
            $row = $this->svc->getById(5);
        } finally {
            \App\Library\Database::setUnicodeCodes(null);
        }
        $this->assertEquals('mijn●RINO', $row['mail_subject']);
        $this->assertEquals('<p>Eén café – € 5 &#39;x&#39;</p>', $row['mail_body']);
    }

    public function testGetByIdReturnsNullWhenNotFound(): void
    {
        $this->conn->enqueueResult([]); // no rows
        $this->assertNull($this->svc->getById(123));
    }

    public function testDeleteIssuesParameterisedDeleteAndReturnsTrue(): void
    {
        $ok = $this->svc->delete(7);
        $this->assertTrue($ok);
        $call = $this->conn->getLastCall();
        $this->assertStringContainsString('DELETE FROM tblEmailLog WHERE ID = ?', $call['sql']);
        $this->assertEquals([7], $call['params']);
    }

    public function testDeleteReturnsFalseOnDbError(): void
    {
        // A thrown driver error is caught and reported as a boolean false,
        // never bubbles up as a fatal.
        $this->conn->enqueueException(new \PDOException('locked'));
        $this->assertFalse($this->svc->delete(7));
    }

    public function testCleanupRunsExecWithoutThrowing(): void
    {
        $this->svc->cleanup($this->conn);
        $call = $this->conn->getLastCall();
        $this->assertEquals('exec', $call['type']);
        $this->assertStringContainsString("DELETE FROM tblEmailLog", $call['sql']);
        $this->assertStringContainsString('-30', $call['sql'], 'cleanup deletes rows older than 30 days');
    }

    // ---- the mail window: message / resend / forward ------------------

    /** A mail as the database returns it */
    private static function row(array $fields = []): array
    {
        return $fields + ['ID' => 5, 'datestamp' => '2026-12-30 09:05:00', 'mail_from' => 'info@example.test', 'mail_from_name' => 'Site', 'mail_subject' => 'Hallo',
            'mail_status' => 'sent', 'mail_environment' => 'P', 'mail_user' => null, 'mail_to' => 'Jansen, P <p@example.test>, b@example.test <b@example.test>',
            'mail_cc' => null, 'mail_bcc' => '', 'mail_body' => '<p>Dag</p>', 'mail_attachments' => null, 'mail_error' => null];
    }

    /** Run $send in the local environment (Email simulates, nothing leaves the machine); returns [result, what Email reported to the hook] */
    private function simulated(callable $send): array
    {
        $local = \App\Library\Application::get('local', false);
        $hook = \App\Library\Email::$afterSend;
        $sent = null;
        \App\Library\Application::set('local', true);
        \App\Library\Email::$afterSend = static function (array $data) use (&$sent): void { $sent = $data; };
        $this->svc = new EmailLogService(\Cma\Context::forTest([
            'connection' => fn(string $naam): \PDO => $this->conn,
            'application' => static fn(string $k, mixed $d = null): mixed => $k === 'local' ? true : $d,
        ]));
        try {
            return [$send(), $sent];
        } finally {
            \App\Library\Application::set('local', $local);
            \App\Library\Email::$afterSend = $hook;
        }
    }

    public function testParseAddressesKeepsNameWithCommaTogether(): void
    {
        $this->assertEquals(['p@example.test', 'b@example.test'],
            $this->callPrivate('parseAddresses', ['Jansen, P <p@example.test>, b@example.test <b@example.test>']));
        $this->assertEquals([], $this->callPrivate('parseAddresses', ['']));
    }

    public function testMessageHandlesEmptyFieldsAndMissingAttachment(): void
    {
        $this->conn->enqueueResult([self::row(['mail_attachments' => json_encode(['C:\\weg\\factuur.pdf', __FILE__])])]);
        $m = $this->svc->message(5);
        $this->assertEquals('Jansen, P <p@example.test>, b@example.test', $m['to'], 'een adres zonder naam staat er één keer');
        $this->assertEquals('', $m['cc']);
        $this->assertEquals('', $m['error']);
        $this->assertEquals(['name' => 'factuur.pdf', 'size' => null, 'available' => false], $m['attachments'][0]);
        $this->assertEquals('EmailLogTest.php', $m['attachments'][1]['name']);
        $this->assertTrue($m['attachments'][1]['available']);
    }

    public function testSenderIsTheCompanyWhateverTheCaseOrQuotes(): void
    {
        foreach (['Voorbeeld BV', 'voorbeeld  bv', "'Voorbeeld BV'", 'Voorbeeld&nbsp;BV'] as $name) {
            $this->assertTrue(EmailLogService::isCompany($name, 'Voorbeeld BV'), $name);
        }
        $this->assertTrue(EmailLogService::isCompany('mijn • Site', 'mijn <b>&bull;</b> Site'), 'opmaak in de naam telt niet');
        $this->assertFalse(EmailLogService::isCompany('Voorbeeld BV Sync', 'Voorbeeld BV'));
        $this->assertFalse(EmailLogService::isCompany('', ''), 'niet ingesteld is geen treffer');
    }

    public function testMessageIsNullWhenNotFound(): void
    {
        $this->conn->enqueueResult([]);
        $this->assertNull($this->svc->message(5));
    }

    public function testResendSaysThatItWasSimulatedAndNamesMissingAttachment(): void
    {
        $this->conn->enqueueResult([self::row(['mail_attachments' => json_encode(['/weg/factuur.pdf'])])]);
        [$result, $sent] = $this->simulated(fn() => $this->svc->resend(5));
        $this->assertTrue($result['success'], $result['error']);
        $this->assertEquals('simulated', $result['mode']);
        $this->assertEquals(['Bijlage niet meer aanwezig: factuur.pdf'], $result['warnings']);
        $this->assertEquals(['p@example.test', 'b@example.test'], array_column($sent['to'], 0));
        $this->assertEquals('info@example.test', $sent['from']);
    }

    public function testResendOfMailWithoutContentIsNotReportedAsSent(): void
    {
        $this->conn->enqueueResult([self::row(['mail_body' => '<br>'])]);
        [$result, $sent] = $this->simulated(fn() => $this->svc->resend(5));
        $this->assertFalse($result['success']);
        $this->assertNull($sent);
    }

    public function testForwardSendsNoteAndOriginalInsideTheBody(): void
    {
        $this->conn->enqueueResult([self::row(['mail_body' => '<html><body class="x"><p>Dag</p></body></html>'])]);
        [$result, $sent] = $this->simulated(fn() => $this->svc->forward(5, 'Piet <piet@example.test>; jan@example.test', "Zie <hier>\nonder"));
        $this->assertTrue($result['success'], $result['error']);
        $this->assertEquals(['piet@example.test', 'jan@example.test'], array_column($sent['to'], 0));
        $this->assertEquals([], $sent['cc'], 'de oorspronkelijke ontvangers krijgen hem niet');
        $this->assertEquals('FW: Hallo', $sent['subject']);
        $this->assertTrue(str_starts_with($sent['body'], '<html><body class="x"><div>Zie &lt;hier&gt;'), $sent['body']);
        $this->assertStringContainsString('30-12-2026 09:05', $sent['body']);
        $this->assertStringContainsString('<p>Dag</p></body>', $sent['body']);
    }

    public function testForwardRefusesInvalidOrMissingAddress(): void
    {
        foreach (['', ' ; ', 'geenadres', 'goed@example.test, fout@', 'a@example.test b@example.test'] as $to) {
            $this->conn->enqueueResult([self::row()]);
            [$result, $sent] = $this->simulated(fn() => $this->svc->forward(5, $to));
            $this->assertFalse($result['success'], 'geaccepteerd: ' . $to);
            $this->assertNotEmpty($result['error']);
            $this->assertNull($sent, 'verzonden: ' . $to);
        }
    }

    public function testResendOfMissingIdFailsCleanly(): void
    {
        // getById → empty result → resend must return a friendly failure and
        // never attempt to construct/send an email.
        $this->conn->enqueueResult([]);
        $result = $this->svc->resend(999999);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('niet gevonden', $result['error']);
    }
}

