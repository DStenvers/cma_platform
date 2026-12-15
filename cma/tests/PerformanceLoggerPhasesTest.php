<?php
/**
 * PerformanceLoggerPhasesTest — fase-timing per request (type "phase" in de performancelog): opstart, bootstrap, login, migraties, handler, plus
 * de rechten en de database (verbinden, queries). Zo is te zien waar de vaste kost per request zit.
 *
 * Run with: php cma/tests/TestRunner.php PerformanceLoggerPhasesTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/Services/SystemSettings.php';
require_once dirname(__DIR__) . '/classes/Services/PerformanceLogger.php';

use App\Library\Database;
use Cma\Services\PerformanceLogger;

class PerformanceLoggerPhasesTest extends TestCase
{
    private string $dir;
    private array $oud = [];

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'perfphase_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        foreach (['PERF_LOG_ENABLED', 'PERF_PHASE_LOG'] as $k) {
            $this->oud[$k] = getenv($k) === false ? null : (string) getenv($k);
        }
        putenv('PERF_LOG_ENABLED=1');
        putenv('PERF_PHASE_LOG=1');
        $this->zet('logDir', $this->dir);
        $this->reset();
    }

    public function tearDown(): void
    {
        foreach ($this->oud as $k => $v) {
            $v === null ? putenv($k) : putenv("$k=$v");
        }
        $this->zet('logDir', null);
        $this->reset();
        PerformanceLogger::clearEnabledCache();
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function zet(string $prop, $waarde): void
    {
        $p = new \ReflectionProperty(PerformanceLogger::class, $prop);
        $p->setAccessible(true);
        $p->setValue(null, $waarde);
    }

    private function reset(): void
    {
        $this->zet('phases', []);
        $this->zet('phaseLast', null);
        $this->zet('phaseStart', null);
        $this->zet('phasesOn', false);
        $this->zet('phasesFlushed', false);
        $this->zet('buckets', []);
        $this->zet('phaseLabel', null);
        $this->zet('phaseExtra', []);
        PerformanceLogger::clearEnabledCache();
        \App\Library\Settings::reset();
    }

    /** @return array<int,array> de regels van type phase uit het logbestand */
    private function regels(): array
    {
        $uit = [];
        foreach (glob($this->dir . '/perf_*.log') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) {
                $e = json_decode($l, true);
                if (is_array($e) && ($e['type'] ?? '') === 'phase') {
                    $uit[] = $e;
                }
            }
        }
        return $uit;
    }

    public function testEenRequestLogtEenPhaseRegelMetAlleFasen(): void
    {
        PerformanceLogger::beginPhases(microtime(true));
        usleep(3000);
        PerformanceLogger::phase('bootstrap');
        usleep(2000);
        PerformanceLogger::phase('login');
        usleep(1000);
        PerformanceLogger::flushPhases();
        $r = $this->regels();
        $this->assertCount(1, $r);
        $fasen = $r[0]['ctx']['phases'];
        $this->assertSame(['startup', 'bootstrap', 'login', 'handler'], array_keys($fasen));
        $this->assertTrue($fasen['bootstrap'] >= 2.5, 'bootstrap duurde ~3 ms: ' . $fasen['bootstrap']);
        $this->assertTrue($fasen['login'] >= 1.5, 'login ~2 ms');
        $this->assertTrue($r[0]['ms'] >= $fasen['bootstrap'] + $fasen['login'], 'het totaal omvat de fasen');
        $this->assertSame('phase', $r[0]['type']);
        $this->assertSame(200, $r[0]['ctx']['status']);
    }

    public function testFlushDoetNietTweeKeerEnDeRechtenTellen(): void
    {
        PerformanceLogger::beginPhases(microtime(true));
        PerformanceLogger::addTime('rights', 2.0);
        PerformanceLogger::addTime('rights', 3.0);
        PerformanceLogger::flushPhases();
        PerformanceLogger::flushPhases();
        $r = $this->regels();
        $this->assertCount(1, $r, 'één regel per request');
        $this->assertEquals(['n' => 2, 'ms' => 5], $r[0]['ctx']['rights']);
    }

    public function testDeDatabasetellersZitInDeRegel(): void
    {
        PerformanceLogger::beginPhases(microtime(true));
        PerformanceLogger::flushPhases();
        $db = $this->regels()[0]['ctx']['db'];
        $this->assertSame(['connects', 'connect_ms', 'queries', 'query_ms'], array_keys($db));
    }

    public function testDeSiteGeeftNaamEnExtraVelden(): void
    {
        PerformanceLogger::beginPhases(microtime(true));
        PerformanceLogger::phaseLabel('index.php?pageaction=opleidingen');
        PerformanceLogger::phaseContext(['rol' => 'docent', 'status' => 999]);
        PerformanceLogger::phaseContext(['rol' => 'deelnemer', 'site' => ['bootstrap' => 12.5]]);
        PerformanceLogger::flushPhases();
        $r = $this->regels()[0];
        $this->assertSame('index.php?pageaction=opleidingen', $r['name'], 'de naam van de site in plaats van het script');
        $this->assertSame('deelnemer', $r['ctx']['rol'], 'de laatste aanroep wint');
        $this->assertEquals(['bootstrap' => 12.5], $r['ctx']['site']);
        $this->assertSame(200, $r['ctx']['status'], 'status zet de logger zelf');
        $this->assertTrue(is_float($r['ctx']['mem_mb']) || is_int($r['ctx']['mem_mb']), 'het piekgeheugen staat erin');
    }

    public function testDatabaseTeltQueriesEnTijd(): void
    {
        $voor = Database::requestStats();
        $pdo = new \PDO('sqlite::memory:');
        Database::fetchAll('SELECT 1 AS a', [], $pdo);
        Database::fetchOne('SELECT 2 AS b', [], $pdo);
        $na = Database::requestStats();
        $this->assertSame($voor['queries'] + 2, $na['queries']);
        $this->assertTrue($na['query_ms'] >= $voor['query_ms']);
    }

    public function testUitgeschakeldLogtNiets(): void
    {
        putenv('PERF_PHASE_LOG=0');
        $this->reset();
        PerformanceLogger::beginPhases(microtime(true));
        PerformanceLogger::phase('bootstrap');
        PerformanceLogger::addTime('rights', 1.0);
        PerformanceLogger::flushPhases();
        $this->assertSame([], $this->regels());
        $this->assertFalse(PerformanceLogger::phasesEnabled());
    }

    public function testZonderPerfLogGeenFaseregel(): void
    {
        putenv('PERF_LOG_ENABLED=0');
        $this->reset();
        PerformanceLogger::beginPhases(microtime(true));
        PerformanceLogger::flushPhases();
        $this->assertSame([], $this->regels());
    }

    public function testDeSamenvattingGeeftMedianenPerFase(): void
    {
        $dag = date('Y-m-d');
        $regels = [];
        foreach ([100, 200, 300] as $i => $ms) {
            $regels[] = json_encode(['ts' => '10:00:0' . $i, 'req' => 'r' . $i, 'type' => 'phase', 'name' => 'form_api.php?action=init', 'ms' => $ms,
                'ctx' => ['phases' => ['startup' => 5, 'bootstrap' => 20 + $i, 'handler' => $ms - 30], 'db' => ['connects' => 1, 'connect_ms' => 60 + $i, 'queries' => 3, 'query_ms' => 4]]]);
        }
        file_put_contents($this->dir . "/perf_$dag.log", implode("\n", $regels) . "\n");
        $s = PerformanceLogger::phaseSummary($dag);
        $x = $s['form_api.php?action=init'];
        $this->assertSame(3, $x['n']);
        $this->assertSame(200.0, $x['total_med']);
        $this->assertSame(21.0, $x['phases']['bootstrap']);
        $this->assertSame(61.0, $x['connect_ms']);
        $this->assertSame(3.0, $x['queries']);
    }

    public function testDeBootstrapMarkeertAlleFasen(): void
    {
        $b = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        foreach (["beginPhases((float) \$GLOBALS['_cma_script_start'])", "phase('bootstrap')", "phase('login')", "phase('migrations')"] as $m) {
            $this->assertStringContainsString($m, $b, $m);
        }
        $this->assertStringContainsString("addTime('rights'", (string) file_get_contents(dirname(__DIR__) . '/classes/SecurityHelper.php'));
    }
}
