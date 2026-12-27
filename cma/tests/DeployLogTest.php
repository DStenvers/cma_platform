<?php
/**
 * DeployLog — de laatste run uit het deploy-log, zonder geheimen (Deployment forceren toont hem als console).
 *
 *   php cma/tests/TestRunner.php DeployLogTest
 */
require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/Services/DeployLog.php';

use Cma\Services\DeployLog;

class DeployLogTest extends TestCase
{
    private string $pad = '';

    private function log(string $inhoud): string
    {
        $this->pad = sys_get_temp_dir() . '/deploylog_test_' . getmypid() . '_' . mt_rand() . '.log';
        file_put_contents($this->pad, $inhoud);
        return $this->pad;
    }

    public function tearDown(): void
    {
        if ($this->pad !== '' && is_file($this->pad)) {
            unlink($this->pad);
        }
    }

    private static function run(string $commit, string $uitkomst, array $midden = []): string
    {
        $streep = str_repeat('-', 60) . "\n";
        return "\n" . $streep . "deploy started: 2026-12-27 12:10:00 main (commit $commit by test)\n" . $streep
            . implode('', array_map(static fn($r) => $r . "\n", $midden))
            . $streep . "deploy ended:   2026-12-27 12:10:18 main (commit $commit, $uitkomst)\n" . $streep;
    }

    public function testGeeftAlleenDeLaatsteRunVanafDeBanner(): void
    {
        $pad = $this->log("oude regel\n" . self::run('aaa', 'OK', ['[x] RUN: git pull']) . self::run('bbb', 'FAILED', ['[x] RUN: git pull', 'fatal: Authentication failed']));
        $r = DeployLog::laatsteRun($pad);
        $this->assertTrue($r['gevonden']);
        $this->assertFalse($r['ingekort']);
        $this->assertSame(str_repeat('-', 60), $r['regels'][0], 'begint op de streepjesregel boven de banner');
        $this->assertStringContainsString('commit bbb', $r['regels'][1]);
        $tekst = implode("\n", $r['regels']);
        $this->assertStringContainsString('fatal: Authentication failed', $tekst);
        $this->assertStringContainsString('commit bbb, FAILED', $tekst);
        $this->assertFalse(strpos($tekst, 'commit aaa') !== false, 'de vorige run hoort er niet bij');
    }

    public function testLaatGeheimenWeg(): void
    {
        $pad = $this->log(self::run('ccc', 'FAILED', [
            'remote: https://deploy:ghp_abcdefghijklmnopqrstuvwxyz012345@github.com/org/repo.git',
            'token github_pat_11ABCDEF_xyz en gho_abcdefghijklmnopqrstuvwx',
        ]));
        $tekst = implode("\n", DeployLog::laatsteRun($pad)['regels']);
        $this->assertFalse(strpos($tekst, 'ghp_abcdef') !== false, 'klassiek token in een adres');
        $this->assertFalse(strpos($tekst, 'github_pat_11') !== false, 'fine-grained token');
        $this->assertFalse(strpos($tekst, 'gho_abcdef') !== false, 'OAuth-token');
        $this->assertStringContainsString('https://deploy:***@github.com', $tekst);
    }

    public function testZonderBestandOfZonderRunNietsGevonden(): void
    {
        $this->assertFalse(DeployLog::laatsteRun(sys_get_temp_dir() . '/bestaat_niet_' . mt_rand() . '.log')['gevonden']);
        $r = DeployLog::laatsteRun($this->log("[2026-12-27] config: env-file=x, DEPLOY_SECRET=present\n"));
        $this->assertFalse($r['gevonden']);
        $this->assertSame([], $r['regels']);
        $this->assertFalse(DeployLog::laatsteRun($this->log(''))['gevonden'], 'een leeg bestand');
    }

    public function testEenLopendeRunZonderEindeKomtOokMee(): void
    {
        $streep = str_repeat('-', 60) . "\n";
        $pad = $this->log(self::run('ddd', 'OK') . "\n" . $streep . "deploy started: 2026-12-27 13:00:00 main (commit eee by test)\n" . $streep . "[x] RUN: composer install\n");
        $r = DeployLog::laatsteRun($pad);
        $this->assertStringContainsString('commit eee', $r['regels'][1]);
        $this->assertSame('[x] RUN: composer install', end($r['regels']));
    }

    public function testEenTeLangeRunWordtVanVorenIngekort(): void
    {
        $midden = [];
        for ($i = 0; $i < DeployLog::MAX_REGELS + 50; $i++) {
            $midden[] = 'regel ' . $i;
        }
        $r = DeployLog::laatsteRun($this->log(self::run('fff', 'OK', $midden)));
        $this->assertTrue($r['ingekort']);
        $this->assertCount(DeployLog::MAX_REGELS, $r['regels']);
        $this->assertStringContainsString('commit fff, OK', implode("\n", $r['regels']), 'het einde blijft');
    }
}
