<?php

declare(strict_types=1);

/**
 * ProcessRunnerTest — Cma\Services\ProcessRunner met echte kindprocessen (korte PHP-scripts, ook op Windows te draaien):
 *  - runSync: uitvoer, foutuitvoer, exitcode, de callback per stuk, grote uitvoer, Unicode, een onbekend commando, en een time-out die het proces
 *    doodt en een uitzondering geeft;
 *  - runAsync/getStatus/waitFor/cleanup (alleen Linux/macOS: de omhulling `( cmd; echo $? > bestand ) > uitvoer 2>&1 & echo $!` is sh-syntaxis);
 *  - de job-id komt uit een URL en wordt een bestandsnaam: padtekens zijn geweigerd, zodat een bestand buiten de tempmap niet gelezen of
 *    verwijderd kan worden.
 *
 * Run with: php cma/tests/TestRunner.php ProcessRunnerTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Services\ProcessRunner;

class ProcessRunnerTest extends TestCase
{
    private string $dir = '';
    private string $jobs = '';

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_proc_' . bin2hex(random_bytes(4));
        $this->jobs = $this->dir . DIRECTORY_SEPARATOR . 'jobs';
        mkdir($this->dir, 0777, true);
    }

    public function tearDown(): void
    {
        $this->verwijder($this->dir);
    }

    private function verwijder(string $pad): void
    {
        if (is_dir($pad)) {
            foreach (scandir($pad) ?: [] as $f) {
                if ($f !== '.' && $f !== '..') {
                    $this->verwijder($pad . DIRECTORY_SEPARATOR . $f);
                }
            }
            @rmdir($pad);
        } elseif (is_file($pad)) {
            @unlink($pad);
        }
    }

    /** Een PHP-script in de tempmap en het commando om het te draaien (werkt overal, zonder quote-problemen). */
    private function php(string $code, string $args = ''): string
    {
        static $n = 0;
        $file = $this->dir . DIRECTORY_SEPARATOR . 's' . (++$n) . '.php';
        file_put_contents($file, "<?php\n" . $code . "\n");
        $q = PHP_OS_FAMILY === 'Windows' ? '"' : "'";
        return $q . PHP_BINARY . $q . ' ' . $q . $file . $q . ($args !== '' ? ' ' . $args : '');
    }

    private function runner(int $timeout = 20): ProcessRunner
    {
        return new ProcessRunner($this->jobs, $timeout, 20000);
    }

    private function alleenUnix(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_kill')) {
            $this->markTestSkipped('runAsync gebruikt sh-syntaxis en posix_kill: alleen Linux/macOS');
        }
    }

    // ---------------------------------------------------------------- runSync

    public function testDeConstructorMaaktDeTempmapAan(): void
    {
        $this->assertFalse(is_dir($this->jobs));
        $this->runner();
        $this->assertTrue(is_dir($this->jobs));
    }

    public function testRunSyncGeeftUitvoerFoutuitvoerEnExitcode(): void
    {
        $r = $this->runner()->runSync($this->php('fwrite(STDOUT, "hallo"); fwrite(STDERR, "mis"); exit(0);'));
        $this->assertSame('hallo', $r['output']);
        $this->assertSame('mis', $r['errors']);
        $this->assertSame(0, $r['exitCode']);
        $this->assertTrue($r['success']);
        $this->assertTrue($r['duration'] >= 0 && $r['duration'] < 10);
    }

    public function testEenExitcodeVerschillendVanNulIsGeenSucces(): void
    {
        $r = $this->runner()->runSync($this->php('echo "klaar"; exit(3);'));
        $this->assertSame(3, $r['exitCode']);
        $this->assertFalse($r['success']);
        $this->assertSame('klaar', $r['output'], 'de uitvoer blijft beschikbaar');
    }

    public function testDeCallbackKrijgtDeStukkenMetHunStroom(): void
    {
        $gezien = [];
        $this->runner()->runSync($this->php('fwrite(STDOUT, "uit1"); fflush(STDOUT); usleep(150000); fwrite(STDERR, "fout1"); fflush(STDERR); usleep(150000); fwrite(STDOUT, "uit2");'), function (string $chunk, string $stroom) use (&$gezien): void {
            $gezien[$stroom][] = $chunk;
        });
        $this->assertSame('uit1uit2', implode('', $gezien['stdout'] ?? []));
        $this->assertSame('fout1', implode('', $gezien['stderr'] ?? []));
        $this->assertGreaterThan(1, count($gezien['stdout']) + count($gezien['stderr']), 'de uitvoer komt in stukken, niet pas aan het einde');
    }

    public function testGroteUitvoerBlijftCompleetEnUnicodeHeel(): void
    {
        $r = $this->runner()->runSync($this->php('echo str_repeat("0123456789abcdef", 16384); echo "Éé ü ñ €";'));   // 256 KB
        $this->assertSame(16 * 16384 + strlen('Éé ü ñ €'), strlen($r['output']));
        $this->assertTrue(substr($r['output'], -strlen('Éé ü ñ €')) === 'Éé ü ñ €', 'bytes blijven heel');
        $this->assertSame('', $r['errors']);
    }

    public function testEenLegeUitvoerIsEenLegeString(): void
    {
        $r = $this->runner()->runSync($this->php('exit(0);'));
        $this->assertSame(['', '', 0, true], [$r['output'], $r['errors'], $r['exitCode'], $r['success']]);
    }

    public function testEenCommandoMetSpatiesEnAanhalingstekensInDeArgumenten(): void
    {
        $r = $this->runner()->runSync($this->php('echo json_encode(array_slice($argv, 1));', '"een met spaties" tweede'));
        $this->assertSame(['een met spaties', 'tweede'], json_decode($r['output'], true));
    }

    public function testEenOnbekendCommandoIsEenMislukteExitcodeEnGeenUitzondering(): void
    {
        $r = $this->runner()->runSync('commando_dat_niet_bestaat_' . bin2hex(random_bytes(3)));
        $this->assertFalse($r['success']);
        $this->assertTrue($r['exitCode'] !== 0, 'exitcode ' . $r['exitCode']);
        $this->assertTrue($r['errors'] !== '' || $r['output'] !== '', 'de shell meldt het commando niet gevonden');
    }

    public function testEenTimeOutDoodtHetProcesEnGeeftEenUitzondering(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            // bekende beperking: op Windows start proc_open een cmd.exe en `taskkill /F /T` om de boom te doden duurde hier ~13 s en
            // meldde "niet gevonden"; het doden van de boom is op Linux bewezen (deze test), op Windows niet betrouwbaar gemeten
            $this->markTestSkipped('de proces-boom doden bij een time-out is op Windows niet betrouwbaar (taskkill /T)');
        }
        $vlag = $this->dir . DIRECTORY_SEPARATOR . 'klaar.txt';
        $start = microtime(true);
        try {
            $this->runner(1)->runSync($this->php('sleep(6); file_put_contents(' . var_export($vlag, true) . ', "nog gedraaid");'));
            $this->assertTrue(false, 'een time-out moet een uitzondering geven');
        } catch (\Exception $e) {
            $this->assertStringContainsString('timed out after 1 seconds', $e->getMessage());
        }
        $this->assertLessThan(5.0, microtime(true) - $start, 'de aanroeper wacht niet tot het proces klaar is');
        sleep(7);
        $this->assertFalse(is_file($vlag), 'het proces is echt gedood en maakte zijn werk niet af');
    }

    public function testNaEenTimeOutGeldtDeTijdslimietVanDeAanroeperWeer(): void
    {
        $voor = ini_get('max_execution_time');
        set_time_limit(777);
        try {
            $this->runner(1)->runSync([PHP_BINARY, '-r', 'sleep(5);']);
            $this->fail('geen timeout');
        } catch (\Exception $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
            $this->assertSame('777', (string) ini_get('max_execution_time'));
        } finally {
            set_time_limit((int) $voor);
        }
    }

    public function testEenOpdrachtAlsLijstStoptBijEenTimeOutOokOpWindows(): void
    {
        // Zonder shell is het proces zelf het kind van proc_open: proc_terminate() stopt het (zo draait cma/cron.php zijn taken)
        $vlag = $this->dir . DIRECTORY_SEPARATOR . 'klaar_lijst.txt';
        $script = $this->dir . DIRECTORY_SEPARATOR . 'slaap.php';
        file_put_contents($script, '<?php sleep(6); file_put_contents(' . var_export($vlag, true) . ', "nog gedraaid");');
        $start = microtime(true);
        try {
            $this->runner(1)->runSync([PHP_BINARY, $script]);
            $this->assertTrue(false, 'een time-out moet een uitzondering geven');
        } catch (\Exception $e) {
            $this->assertStringContainsString('timed out after 1 seconds', $e->getMessage());
        }
        $this->assertLessThan(5.0, microtime(true) - $start, 'de aanroeper wacht niet tot het proces klaar is');
        sleep(7);
        $this->assertFalse(is_file($vlag), 'het proces is echt gestopt en maakte zijn werk niet af');
    }

    // ---------------------------------------------------------------- runAsync / getStatus / waitFor / cleanup

    public function testEenAchtergrondtaakLoopt(): void
    {
        $this->alleenUnix();
        $r = $this->runner();
        $id = $r->runAsync($this->php('usleep(600000); echo "achtergrond klaar"; exit(0);'));
        $this->assertTrue(strpos($id, 'job_') === 0);
        $s = $r->getStatus($id);
        $this->assertSame('running', $s['status']);
        $this->assertTrue((int) $s['pid'] > 0);
        $klaar = $r->waitFor($id);
        $this->assertSame('completed', $klaar['status']);
        $this->assertSame(0, $klaar['exitCode']);
        $this->assertTrue($klaar['success']);
        $this->assertStringContainsString('achtergrond klaar', $klaar['output']);
        $status = json_decode((string) file_get_contents($this->jobs . '/' . $id . '.status'), true);
        $this->assertSame('running', $status['status'], 'het statusbestand blijft op de beginwaarde: alleen getStatus() weet het einde');
    }

    public function testEenAchtergrondtaakMetEenFoutExitcode(): void
    {
        $this->alleenUnix();
        $r = $this->runner();
        $klaar = $r->waitFor($r->runAsync($this->php('fwrite(STDERR, "stderr gaat mee"); exit(4);')));
        $this->assertSame(4, $klaar['exitCode']);
        $this->assertFalse($klaar['success']);
        $this->assertStringContainsString('stderr gaat mee', $klaar['output'], 'stderr is samengevoegd met stdout');
    }

    public function testEenEigenJobIdEnProgressCallback(): void
    {
        $this->alleenUnix();
        $r = $this->runner();
        $id = $r->runAsync($this->php('usleep(800000);'), 'mijn-job_1.0');
        $this->assertSame('mijn-job_1.0', $id);
        $statussen = [];
        $r->waitFor($id, function (array $s) use (&$statussen): void {
            $statussen[] = $s['status'];
        });
        $this->assertSame('running', $statussen[0]);
        $this->assertSame('completed', $statussen[count($statussen) - 1]);
    }

    public function testWaitForMetEenTimeOutDoodtDeTaak(): void
    {
        $this->alleenUnix();
        $r = $this->runner(1);
        $id = $r->runAsync($this->php('sleep(30);'));
        $pid = (int) $r->getStatus($id)['pid'];
        try {
            $r->waitFor($id);
            $this->assertTrue(false, 'time-out');
        } catch (\Exception $e) {
            $this->assertStringContainsString('timed out after 1 seconds', $e->getMessage());
        }
        usleep(300000);
        $this->assertFalse(posix_kill($pid, 0), 'de achtergrondtaak is gedood');
    }

    public function testCleanupVerwijdertAlleBestandenVanEenTaak(): void
    {
        $this->alleenUnix();
        $r = $this->runner();
        $id = $r->runAsync($this->php('echo "x";'));
        $r->waitFor($id);
        $this->assertSame(4, count(glob($this->jobs . '/' . $id . '.*')));
        $r->cleanup($id);
        $this->assertSame([], glob($this->jobs . '/' . $id . '.*') ?: []);
        $this->assertSame('not_found', $r->getStatus($id)['status']);
        $r->cleanup($id);   // nogmaals: geen fout
    }

    public function testEenOnbekendeTaakIsNotFound(): void
    {
        $this->assertSame(['status' => 'not_found', 'jobId' => 'bestaat-niet'], $this->runner()->getStatus('bestaat-niet'));
    }

    // ---------------------------------------------------------------- de job-id komt uit een URL

    public function testEenJobIdMetPadtekensLeestOfVerwijdertNietsBuitenDeTempmap(): void
    {
        $r = $this->runner();
        $slachtoffer = $this->dir . DIRECTORY_SEPARATOR . 'slachtoffer';
        foreach (['output', 'pid', 'status', 'exit'] as $ext) {
            file_put_contents($slachtoffer . '.' . $ext, 'geheim ' . $ext);
        }
        foreach (['../slachtoffer', '..' . DIRECTORY_SEPARATOR . 'slachtoffer', 'a/../../slachtoffer', '..\\slachtoffer', '/etc/passwd', 'x%00y', '..', '', 'met spatie'] as $kwaad) {
            $this->assertSame('not_found', $r->getStatus($kwaad)['status'], 'getStatus: ' . $kwaad);
            $r->cleanup($kwaad);
        }
        foreach (['output', 'pid', 'status', 'exit'] as $ext) {
            $this->assertTrue(is_file($slachtoffer . '.' . $ext), 'cleanup liet ' . $ext . ' staan');
        }
        // en getStatus lekt de inhoud niet
        $this->assertTrue(!isset($r->getStatus('../slachtoffer')['output']));
    }

    public function testEenKwaadaardigeJobIdBijRunAsyncIsEenUitzondering(): void
    {
        $r = $this->runner();
        try {
            $r->runAsync('echo x', '../buiten');
            $this->assertTrue(false, 'moet geweigerd worden');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid job id', $e->getMessage());
        }
        $this->assertFalse(is_file($this->dir . '/buiten.status'), 'er is niets buiten de tempmap geschreven');
    }

    public function testGewoneJobIdsDieUniqidMaaktZijnGeldig(): void
    {
        $this->alleenUnix();
        $r = $this->runner();
        $id = $r->runAsync($this->php('exit(0);'));
        $this->assertTrue(preg_match('/^job_[0-9a-f]+\.[0-9]+$/', $id) === 1, $id);
        $r->waitFor($id);
        $r->cleanup($id);
    }
}
