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
        foreach (['PERF_LOG_ENABLED', 'PERF_PHASE_LOG', 'PERF_LOG_MIN_MS'] as $k) {
            $this->oud[$k] = getenv($k) === false ? null : (string) getenv($k);
        }
        putenv('PERF_LOG_ENABLED=1');
        putenv('PERF_PHASE_LOG=1');
        putenv('PERF_LOG_MIN_MS=0');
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
        $this->zet('extern', []);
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

    public function testDeQueryVormHeeftGeenWaarden(): void
    {
        $this->assertSame("SELECT a FROM t WHERE ID=? AND naam='?' AND d>#?# AND x IN (?)",
            Database::queryVorm("SELECT a FROM t\n  WHERE ID=123 AND naam='O''Brien' AND d>#2026-12-15# AND x IN (1, 2,3)"));
        $this->assertSame('SELECT tbl2.fkOpl2 FROM tbl2', Database::queryVorm('SELECT tbl2.fkOpl2 FROM tbl2'), 'cijfers in een naam blijven');
        $this->assertSame('', Database::queryVorm(''));
        $this->assertTrue(strlen(Database::queryVorm(str_repeat('x', 900))) <= 404, 'ingekort');
    }

    public function testDeFaseregelBevatDeTraagsteEnHerhaaldeQueries(): void
    {
        PerformanceLogger::beginPhases(microtime(true));
        $pdo = new \PDO('sqlite::memory:');
        for ($i = 1; $i <= 6; $i++) {
            Database::fetchAll('SELECT ' . $i . ' AS a', [], $pdo);
        }
        Database::fetchOne("SELECT 'geheim' AS b", [], $pdo);
        PerformanceLogger::flushPhases();
        Database::queryDetailAan(false);
        $sql = $this->regels()[0]['ctx']['sql'];
        $this->assertSame('SELECT ? AS a', $sql['herhaald'][0]['sql']);
        $this->assertSame(6, $sql['herhaald'][0]['n']);
        $this->assertFalse(strpos(json_encode($sql), 'geheim'), 'geen waarden in de log');
        $this->assertTrue(count($sql['traagst']) === 2 && isset($sql['traagst'][0]['totaal']));
    }

    public function testDeCacheTeltMeeInDeQueries(): void
    {
        PerformanceLogger::beginPhases(microtime(true));
        $voor = Database::requestStats()['queries'];
        $m = new \ReflectionMethod(\App\Library\Cache::class, 'executeQuery');
        $m->setAccessible(true);
        $m->invoke(null, new \PDO('sqlite::memory:'), 'SELECT 7 AS a');
        $this->assertSame($voor + 1, Database::requestStats()['queries'], 'een query van Cache::retrieve telt mee');
        $this->assertSame(1, preg_match('/^SELECT \? AS \[?a\]?$/', (string) (Database::requestQueryDetail()['traagst'][0]['sql'] ?? '')), 'de SQL zonder waarde (na processSQL)');
        Database::queryDetailAan(false);
    }

    public function testZonderMetingGeenQueryDetail(): void
    {
        Database::queryDetailAan(false);
        Database::fetchAll('SELECT 1 AS a', [], new \PDO('sqlite::memory:'));
        $this->assertSame([], Database::requestQueryDetail());
    }

    public function testTraagsteRequestsPerRolEnDuursteQueries(): void
    {
        $dag = date('Y-m-d');
        $q = ['herhaald' => [['sql' => 'SELECT ? FROM t', 'n' => 10, 'ms' => 40]], 'traagst' => [['sql' => 'SELECT ? FROM t', 'ms' => 9, 'n' => 10, 'totaal' => 40], ['sql' => 'SELECT x FROM u', 'ms' => 30, 'n' => 1, 'totaal' => 30]]];
        $regels = [];
        foreach ([[100, 'docent'], [500, 'deelnemer'], [300, 'deelnemer']] as $i => [$ms, $rol]) {
            $regels[] = json_encode(['ts' => '10:00:0' . $i, 'req' => 'r' . $i, 'type' => 'phase', 'name' => 'index.php?pageaction=x', 'ms' => $ms,
                'url' => '/index.php?id=geheim', 'ctx' => ['phases' => ['handler' => $ms], 'rol' => $rol, 'mem_mb' => 4, 'sql' => $q]]);
        }
        file_put_contents($this->dir . "/perf_$dag.log", implode("\n", $regels) . "\n");
        $r = PerformanceLogger::phaseSummary($dag, true);
        $this->assertSame(2, $r['index.php?pageaction=x [deelnemer]']['n']);
        $this->assertSame(1, $r['index.php?pageaction=x [docent]']['n']);
        $this->assertSame(4.0, $r['index.php?pageaction=x [docent]']['mem_mb']);
        $t = PerformanceLogger::phaseSlowest($dag, 2);
        $this->assertSame([500, 300], array_column($t, 'ms'));
        $this->assertFalse(strpos(json_encode($t), 'geheim'), 'geen url in de traagste requests');
        $qs = PerformanceLogger::phaseQueries($dag);
        $this->assertSame('SELECT ? FROM t', $qs[0]['sql'], 'de duurste query eerst');
        $this->assertSame(3, $qs[0]['requests'], 'eenmaal per request geteld, ook al staat hij in herhaald en traagst');
        $this->assertSame(120.0, $qs[0]['ms']);
        $this->assertSame(['index.php?pageaction=x'], $qs[0]['pages']);
    }

    public function testCachePerRequestEnPerDag(): void
    {
        $c = new \ReflectionClass(\App\Library\Cache::class);
        $zet = static function (string $prop, $waarde) use ($c): void {
            $p = $c->getProperty($prop);
            $p->setAccessible(true);
            $p->setValue(null, $waarde);
        };
        $oud = [];
        foreach (['backend', 'enabled', 'hits', 'misses', 'geheugenHits', 'geheugenMisses'] as $prop) {
            $p = $c->getProperty($prop);
            $p->setAccessible(true);
            $oud[$prop] = $p->getValue();
        }
        try {
            $zet('backend', null);
            $zet('geheugenHits', 0);
            $zet('geheugenMisses', 0);
            PerformanceLogger::beginPhases(microtime(true));
            PerformanceLogger::flushPhases();
            $this->assertFalse(isset($this->regels()[0]['ctx']['cache']), 'cache niet gebruikt: geen cache in de regel');

            $zet('backend', 'apcu');
            $zet('enabled', true);
            $zet('hits', 3);
            $zet('misses', 2);
            $this->assertEquals(['backend' => 'apcu', 'hits' => 3, 'misses' => 2], \App\Library\Cache::requestStats());
            $this->zet('phasesFlushed', false);
            PerformanceLogger::beginPhases(microtime(true));
            PerformanceLogger::flushPhases();
            $regel = $this->regels()[1]['ctx']['cache'];
            $this->assertEquals(['backend' => 'apcu', 'hits' => 3, 'misses' => 2, 'pid' => (int) getmypid()], $regel, 'opslag, treffers, missers en proces');

            $zet('geheugenHits', 4);
            $zet('geheugenMisses', 1);
            $this->assertEquals(['backend' => 'apcu', 'hits' => 3, 'misses' => 2, 'geheugen' => ['hits' => 4, 'misses' => 1]],
                \App\Library\Cache::requestStats(), 'het geheugen (Cache::snel) apart');
            $zet('backend', null);
            $this->assertSame('geheugen', \App\Library\Cache::requestStats()['backend'], 'alleen het geheugen gebruikt: toch een regel');

            $zet('backend', 'apcu');
            $zet('enabled', false);
            $this->assertSame('uit', \App\Library\Cache::requestStats()['backend'], 'uitgezet: uit');
        } finally {
            foreach ($oud as $prop => $waarde) {
                $zet($prop, $waarde);
            }
        }

        $dag = date('Y-m-d');
        $regels = [];
        foreach ([[11, 'apcu', 0, 4], [12, 'apcu', 1, 3], [11, 'apcu', 2, 0], [20, 'file', 5, 1]] as $i => [$pid, $b, $h, $m]) {
            $regels[] = json_encode(['ts' => '10:00:0' . $i, 'type' => 'phase', 'name' => $b === 'file' ? 'b.php' : 'a.php', 'ms' => 10,
                'ctx' => ['phases' => ['handler' => 10], 'cache' => ['backend' => $b, 'hits' => $h, 'misses' => $m, 'pid' => $pid]]]);
        }
        $regels[] = json_encode(['ts' => '10:00:09', 'type' => 'phase', 'name' => 'a.php', 'ms' => 10, 'ctx' => ['phases' => ['handler' => 10]]]);
        // het geheugen naast de bestandsopslag, en een request dat alleen het geheugen gebruikte
        $regels[] = json_encode(['ts' => '10:00:10', 'type' => 'phase', 'name' => 'c.php', 'ms' => 10, 'ctx' => ['phases' => ['handler' => 10],
            'cache' => ['backend' => 'file', 'hits' => 1, 'misses' => 0, 'geheugen' => ['hits' => 6, 'misses' => 1], 'pid' => 20]]]);
        $regels[] = json_encode(['ts' => '10:00:11', 'type' => 'phase', 'name' => 'c.php', 'ms' => 10, 'ctx' => ['phases' => ['handler' => 10],
            'cache' => ['backend' => 'geheugen', 'hits' => 0, 'misses' => 0, 'geheugen' => ['hits' => 2, 'misses' => 0], 'pid' => 21]]]);
        // de opdrachtregel (cron.php) telt niet mee, een webverzoek met methode wel
        foreach ([31, 32, 33] as $pid) {
            $regels[] = json_encode(['ts' => '10:00:12', 'type' => 'phase', 'name' => 'cron.php', 'ms' => 10, 'url' => '', 'method' => '',
                'ctx' => ['phases' => ['handler' => 10], 'cache' => ['backend' => 'file', 'hits' => 1, 'misses' => 1, 'geheugen' => ['hits' => 1, 'misses' => 0], 'pid' => $pid]]]);
        }
        $regels[] = json_encode(['ts' => '10:00:13', 'type' => 'phase', 'name' => 'd.php', 'ms' => 10, 'url' => '/d', 'method' => 'GET',
            'ctx' => ['phases' => ['handler' => 10], 'cache' => ['backend' => 'redis', 'hits' => 1, 'misses' => 0, 'pid' => 40]]]);
        file_put_contents($this->dir . "/perf_$dag.log", implode("\n", $regels) . "\n");
        $this->assertEquals(['apcu' => ['requests' => 3, 'hits' => 3, 'misses' => 7, 'processen' => 2], 'file' => ['requests' => 2, 'hits' => 6, 'misses' => 1, 'processen' => 1],
            'geheugen' => ['requests' => 2, 'hits' => 8, 'misses' => 1, 'processen' => 2], 'redis' => ['requests' => 1, 'hits' => 1, 'misses' => 0, 'processen' => 1]],
            PerformanceLogger::phaseCache($dag), 'per opslag: requests, treffers, missers en processen; het geheugen een eigen regel; een regel zonder cache en de opdrachtregel tellen niet');
        $s = PerformanceLogger::phaseSummary($dag);
        $this->assertSame([3, 7], [$s['a.php']['cache_hits'], $s['a.php']['cache_misses']], 'per pagina opgeteld');
        $this->assertSame('apcu', PerformanceLogger::phaseSlowest($dag, 1)[0]['cache']['backend'], 'de traagste requests tonen de cache');
    }

    public function testEenNieuweDagRuimtOudeLogsOp(): void
    {
        $oud = $this->dir . '/perf_2020-01-01.log';
        $recent = $this->dir . '/perf_' . date('Y-m-d', strtotime('-2 days')) . '.log';
        file_put_contents($oud, "{}\n");
        file_put_contents($recent, "{}\n");
        touch($oud, strtotime('-30 days'));
        touch($recent, strtotime('-2 days'));
        PerformanceLogger::beginPhases(microtime(true));
        PerformanceLogger::flushPhases();
        clearstatcache();
        $this->assertFalse(is_file($oud), 'ouder dan de bewaartermijn (standaard 7 dagen): weg');
        $this->assertTrue(is_file($recent), 'binnen de bewaartermijn: blijft');
        $this->assertCount(1, $this->regels(), 'de nieuwe regel staat er');
    }

    public function testExterneAanroepenPerHost(): void
    {
        PerformanceLogger::extern('crm.example.nl', 100.0);   // vóór beginPhases: telt niet
        PerformanceLogger::beginPhases(microtime(true));
        PerformanceLogger::extern('CRM.example.nl', 120.5);
        PerformanceLogger::extern('crm.example.nl', 30.0);
        PerformanceLogger::extern('', 5.0);
        PerformanceLogger::addTime('rights', 1.0);
        PerformanceLogger::flushPhases();
        $c = $this->regels()[0]['ctx'];
        $this->assertEquals(['crm.example.nl' => ['n' => 2, 'ms' => 150.5], '?' => ['n' => 1, 'ms' => 5]], $c['extern']);
        $this->assertEquals(['n' => 1, 'ms' => 1], $c['rights'], 'de bak rights blijft');
        $s = PerformanceLogger::phaseSummary(date('Y-m-d'));
        $this->assertSame(155.5, array_values($s)[0]['extern_ms']);
        $this->assertEquals(['crm.example.nl' => ['requests' => 1, 'n' => 2, 'med' => 150.5, 'p90' => 150.5], '?' => ['requests' => 1, 'n' => 1, 'med' => 5.0, 'p90' => 5.0]],
            array_values($s)[0]['extern'], 'per host: requests, aanroepen, mediaan en p90 per request; de duurste eerst');
    }

    public function testDeSamenvattingGeeftExternPerHost(): void
    {
        $dag = date('Y-m-d');
        $regels = [];
        // Vier requests: de database van de CRM in elk, het verbinden alleen in de eerste twee (daarna bleef de verbinding staan), de API in één.
        foreach ([[300, 5], [250, 4], [2, 3], [1, 6]] as $i => [$verbinden, $query]) {
            $extern = ['crm-db' => ['n' => 2, 'ms' => $query], 'crm-db-verbinden' => ['n' => 1, 'ms' => $verbinden]] + ($i === 0 ? ['api.example.nl' => ['n' => 1, 'ms' => 900]] : []);
            $regels[] = json_encode(['ts' => '10:00:0' . $i, 'req' => 'r' . $i, 'type' => 'phase', 'name' => 'mijn_tab', 'ms' => 400, 'ctx' => ['phases' => ['handler' => 400], 'extern' => $extern]]);
        }
        $regels[] = json_encode(['ts' => '10:00:09', 'req' => 'r9', 'type' => 'phase', 'name' => 'zonder', 'ms' => 10, 'ctx' => ['phases' => ['handler' => 10]]]);
        file_put_contents($this->dir . "/perf_$dag.log", implode("\n", $regels) . "\n");
        $s = PerformanceLogger::phaseSummary($dag);
        $e = $s['mijn_tab']['extern'];
        $this->assertSame(['api.example.nl', 'crm-db-verbinden', 'crm-db'], array_keys($e), 'de meeste tijd samen eerst');
        $this->assertSame(['requests' => 4, 'n' => 4, 'med' => 2.0, 'p90' => 300.0], $e['crm-db-verbinden'], 'mediaan laag, p90 hoog: meestal hergebruikt');
        $this->assertSame(['requests' => 4, 'n' => 8, 'med' => 4.0, 'p90' => 6.0], $e['crm-db']);
        $this->assertSame(1, $e['api.example.nl']['requests']);
        $this->assertSame([], $s['zonder']['extern'], 'zonder externe aanroepen: een lege lijst');
    }

    public function testCurlMeetTijdEnHost(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('geen curl');
            return;
        }
        PerformanceLogger::beginPhases(microtime(true));
        $ch = curl_init('http://127.0.0.1:9/');   // poort 9: geweigerd, geen netwerk nodig
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 500]);
        curl_exec($ch);
        PerformanceLogger::curl($ch);
        PerformanceLogger::flushPhases();
        $this->assertSame(1, $this->regels()[0]['ctx']['extern']['127.0.0.1']['n'] ?? null);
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

    public function testGetFieldValueEnGetIdsTellenMee(): void
    {
        // Elke leesfunctie telt mee, ook de twee die zelf prepare() en execute() doen: anders mist de faseregel juist de query die per
        // rij één waarde ophaalt (een naam bij elke regel van een lijst), en lijkt een trage pagina in PHP te zitten.
        $pdo = new \PDO('sqlite::memory:');
        $voor = Database::requestStats()['queries'];
        $this->assertEquals(3, Database::getFieldValue($pdo, 'SELECT 3 AS a', 'a'));
        $this->assertSame($voor + 1, Database::requestStats()['queries'], 'getFieldValue telt mee');
        $this->assertSame('4', Database::getIds($pdo, 'SELECT 4 AS id'));
        $this->assertSame($voor + 2, Database::requestStats()['queries'], 'getIds telt mee');
        $gooit = false;
        try {
            Database::getFieldValue($pdo, 'SELECT * FROM bestaat_niet');
        } catch (\App\Library\DatabaseException $e) {
            $gooit = true;
        }
        $this->assertTrue($gooit, 'een mislukte query gooit');
        $this->assertSame($voor + 3, Database::requestStats()['queries'], 'een mislukte query telt ook mee');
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

    /** @return list<string> de namen van alle regels in de log */
    private function namen(): array
    {
        $uit = [];
        foreach (glob($this->dir . '/perf_*.log') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) {
                $uit[] = json_decode($l, true)['name'];
            }
            unlink($f);
        }
        return $uit;
    }

    public function testDeDrempelLogtAlleenWatLangerDuurt(): void
    {
        $alles = function (): array {
            PerformanceLogger::logApi('api_snel', 200.0);
            PerformanceLogger::logApi('api_traag', 200.1);
            PerformanceLogger::logFromJs([['type' => 'fetch', 'name' => 'js_snel', 'duration' => 12], ['type' => 'fetch', 'name' => 'js_traag', 'duration' => 501]]);
            PerformanceLogger::logMemory('geheugen');
            PerformanceLogger::logApi('api_heel_traag', 1500.0);
            return $this->namen();
        };
        putenv('PERF_LOG_MIN_MS');
        $this->reset();
        $this->assertSame(['api_traag', 'js_traag', 'api_heel_traag'], $alles(), 'standaard: alleen langer dan 0,2 seconde');
        foreach (['0' => ['api_snel', 'api_traag', 'js_snel', 'js_traag', 'geheugen', 'api_heel_traag'], '500' => ['js_traag', 'api_heel_traag'], '1000' => ['api_heel_traag']] as $ms => $verwacht) {
            putenv('PERF_LOG_MIN_MS=' . $ms);
            $this->reset();
            $this->assertSame($verwacht, $alles(), "drempel $ms ms");
        }
        putenv('PERF_LOG_MIN_MS=niets');
        $this->reset();
        $this->assertSame(['api_traag', 'js_traag', 'api_heel_traag'], $alles(), 'een onbekende waarde: de standaard');
    }

    public function testHetDashboardMeldtDeLogAlleenBijAlles(): void
    {
        foreach ([['1', '0', true], ['1', '200', false], ['1', '1000', false], ['1', null, false], ['0', '0', false]] as [$aan, $ms, $verwacht]) {
            putenv('PERF_LOG_ENABLED=' . $aan);
            putenv($ms === null ? 'PERF_LOG_MIN_MS' : 'PERF_LOG_MIN_MS=' . $ms);
            $this->reset();
            $this->assertSame($verwacht, \Cma\Services\SystemSettings::perfLogsEverything(), "aan=$aan, drempel=" . ($ms ?? 'standaard'));
        }
    }

    public function testDeDrempelGeldtOokVoorDeFaseregel(): void
    {
        putenv('PERF_LOG_MIN_MS=200');
        foreach ([[0.0, 0], [0.3, 1]] as [$geleden, $aantal]) {
            $this->reset();
            $oud = $_SERVER['REQUEST_TIME_FLOAT'];
            $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - $geleden;
            PerformanceLogger::beginPhases(microtime(true));
            PerformanceLogger::flushPhases();
            $_SERVER['REQUEST_TIME_FLOAT'] = $oud;
            $this->assertCount($aantal, $this->namen(), "een request van $geleden s");
        }
    }

    public function testBrowserregelsVolgenDeSchakelaarEnStaanErEenKeer(): void
    {
        $s = (string) file_get_contents(dirname(__DIR__) . '/api/log.php');
        $this->assertStringNotContainsString('writePerfLog', $s, 'een schrijfroute: PerformanceLogger');
        putenv('PERF_LOG_ENABLED=0');
        $this->reset();
        PerformanceLogger::logFromJs([['type' => 'fetch', 'name' => 'js', 'duration' => 900]]);
        $this->assertSame([], $this->namen(), 'performancelog uit: ook geen browserregels');
    }

    public function testDeFaseregelStaatLosVanDePerformancelog(): void
    {
        putenv('PERF_LOG_ENABLED=0');
        $this->reset();
        PerformanceLogger::beginPhases(microtime(true));
        PerformanceLogger::flushPhases();
        PerformanceLogger::log('api', 'iets', 5.0);
        $r = $this->regels();
        $this->assertCount(1, $r, 'de faseregel komt er, ook met de performancelog uit');
        $alle = [];
        foreach (glob($this->dir . '/perf_*.log') ?: [] as $f) {
            $alle = array_merge($alle, file($f, FILE_IGNORE_NEW_LINES));
        }
        $this->assertCount(1, $alle, 'een andere regel (api) niet');
    }

    public function testEenDrukkeDagTeltHelemaalMeeEnPastInHetGeheugen(): void
    {
        // Een drukke dag: meer dan 100.000 aanvragen, met een flinke context per regel (zoals site_bootstrap_ms en de query's). De
        // samenvatting las elke dag eerst helemaal in en kapte af op 100.000 regels; lokaal liep hij al bij 27.000 regels (37 MB)
        // vast op het geheugen van 128 MB.
        $dag = date('Y-m-d');
        $ballast = str_repeat('x', 400);
        $f = fopen($this->dir . "/perf_$dag.log", 'w');
        for ($i = 0; $i < 100050; $i++) {
            fwrite($f, json_encode(['ts' => '10:00:00', 'req' => 'r' . $i, 'type' => 'phase', 'name' => $i % 2 ? 'index.php' : 'main.php', 'ms' => $i % 1000,
                'ctx' => ['phases' => ['handler' => 1], 'db' => ['queries' => 2], 'ballast' => $ballast]]) . "\n");
            if ($i % 10 === 0) {
                fwrite($f, json_encode(['ts' => '10:00:00', 'req' => 'q' . $i, 'type' => 'query', 'name' => 'q', 'ms' => 1, 'ctx' => ['sql' => $ballast]]) . "\n");
            }
        }
        fclose($f);
        $this->assertTrue(filesize($this->dir . "/perf_$dag.log") > 40 * 1024 * 1024, 'het proefbestand is groter dan 40 MB');
        $voor = memory_get_usage();
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $s = PerformanceLogger::phaseSummary($dag);
        PerformanceLogger::phaseSlowest($dag, 25);
        PerformanceLogger::phaseQueries($dag);
        PerformanceLogger::phaseCache($dag);
        $extra = (memory_get_peak_usage() - $voor) / 1024 / 1024;
        $this->assertSame(100050, $s['index.php']['n'] + $s['main.php']['n'], 'alle aanvragen van de dag tellen mee, ook boven 100.000');
        if (function_exists('memory_reset_peak_usage')) {
            $this->assertTrue($extra < 40, sprintf('de samenvatting gebruikte %.1f MB extra geheugen voor een bestand van 40 MB', $extra));
        }
        $this->assertSame([999, 999], array_column(array_slice(PerformanceLogger::phaseSlowest($dag, 2), 0, 2), 'ms'), 'de traagste eerst');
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
