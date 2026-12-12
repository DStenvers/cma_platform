<?php

declare(strict_types=1);

/**
 * ContextTest — Cma\Context: de productiebedrading delegeert naar de bestaande facade, een testcontext raakt geen globale toestand.
 *
 * Run with: php cma/tests/TestRunner.php ContextTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/TestState.php';

use App\Library\Database;
use Cma\Context;

class ContextTest extends TestCase
{
    private array $state = [];

    public function setUp(): void
    {
        $this->state = TestState::snapshot();
    }

    public function tearDown(): void
    {
        Context::useCurrent(null);
        TestState::restore($this->state);
    }

    public function testEenTestcontextGeeftWatErInGaat(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $c = Context::forTest([
            'connection' => static fn(string $n): \PDO => $pdo,
            'setting' => static fn(string $k, mixed $d = null): mixed => $k === 'foo' ? 'bar' : $d,
            'userId' => static fn(): string => '42',
            'isAdmin' => static fn(): bool => true,
            'now' => static fn(): int => 1234,
            'userData' => static fn(): ?array => ['userFullName' => 'Jan'],
            'application' => static fn(string $k, mixed $d = null): mixed => $k === 'omgeving' ? 'T' : $d,
        ]);
        $this->assertSame($pdo, $c->connection('data'));
        $this->assertSame('bar', $c->setting('foo'));
        $this->assertSame('standaard', $c->setting('anders', 'standaard'));
        $this->assertSame('42', $c->userId());
        $this->assertTrue($c->isAdmin());
        $this->assertSame(1234, $c->now());
        $this->assertSame(['userFullName' => 'Jan'], $c->userData());
        $this->assertSame('T', $c->application('omgeving'));
        $this->assertNull(Context::forTest()->userData());
        $this->assertSame('x', Context::forTest()->application('omgeving', 'x'));
    }

    public function testEenLegeTestcontextIsVeiligLeegEnGooitBijEenVerbinding(): void
    {
        $c = Context::forTest();
        $this->assertSame('', $c->userId());
        $this->assertFalse($c->isAdmin());
        $this->assertSame('x', $c->setting('iets', 'x'));
        $this->assertSame(1_700_000_000, $c->now(), 'een vaste klok');
        foreach ([fn() => $c->connection('data'), fn() => $c->formConnection(3)] as $aanroep) {
            try {
                $aanroep();
                $this->assertTrue(false, 'zonder verbinding moet het een fout geven');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('geen', $e->getMessage());
            }
        }
    }

    public function testWithVervangtEenOnderdeelEnLaatDeRestStaan(): void
    {
        $a = Context::forTest(['userId' => static fn(): string => 'a']);
        $b = $a->with(['now' => static fn(): int => 5]);
        $this->assertSame('a', $b->userId());
        $this->assertSame(5, $b->now());
        $this->assertSame(1_700_000_000, $a->now(), 'het origineel blijft ongewijzigd');
    }

    public function testDeProductiebedradingGebruiktDeFacade(): void
    {
        $this->requireExtensions('pdo_sqlite');
        $pad = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_context_' . getmypid() . '.sqlite';
        @unlink($pad);
        Database::initConnections(['data' => 'sqlite:' . $pad]);
        $c = Context::fromGlobals();
        $this->assertSame(Database::getConnection('data'), $c->connection('data'), 'dezelfde pool als de statische facade');
        putenv('DB_PERSISTENT_WRITE_PAUSE=30');
        \App\Library\Settings::reset();
        $this->assertSame(30, $c->setting('db_persistent_write_pause'));
        putenv('DB_PERSISTENT_WRITE_PAUSE');
        \App\Library\Settings::reset();
        $this->assertTrue(abs($c->now() - time()) <= 2);
        @unlink($pad);
    }

    public function testCurrentIsEenKeerGebouwdEnVervangbaar(): void
    {
        $this->assertSame(Context::current(), Context::current());
        $test = Context::forTest();
        Context::useCurrent($test);
        $this->assertSame($test, Context::current());
        Context::useCurrent(null);
        $this->assertTrue(Context::current() !== $test);
    }
}
