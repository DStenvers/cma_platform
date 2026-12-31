<?php
/**
 * DeployLosProcesTest.php — de deploy overleeft het einde van de webserver die hem startte.
 *
 * Een echte webhook op een tijdelijke site met de ingebouwde webserver van PHP: de webserver stopt terwijl de deploy nog loopt (zoals IIS
 * bij een herstart van de app-pool), en de deploy hoort gewoon zijn einde te halen. Alleen op Windows; elders draait de deploy in het verzoek.
 *
 *   php tests/TestRunner.php DeployLosProcesTest
 */

declare(strict_types=1);

require_once __DIR__ . '/TestRunner.php';

class DeployLosProcesTest extends TestCase
{
    private string $map = '';
    /** @var resource|null */
    private $server = null;
    private int $poort = 0;
    private const GEHEIM = 'testgeheim';

    private function start(string $pipeline): void
    {
        $this->map = str_replace('\\', '/', sys_get_temp_dir()) . '/deploy_los_' . bin2hex(random_bytes(4));
        mkdir($this->map . '/.logs/deploy', 0755, true);
        foreach (['deploy', 'deploy_status'] as $naam) {
            copy(__DIR__ . '/../../templates/' . $naam . '.php.template', $this->map . '/' . $naam . '.php');
        }
        file_put_contents($this->map . '/.env', implode("\n", ['DEPLOY_SECRET=' . self::GEHEIM, 'DEPLOY_PIPELINE=' . $pipeline, 'DEPLOY_COMPOSER_UPDATE=-',
            'DEPLOY_NO_RESET=1', 'DEPLOY_NO_PRE_PULL_TOUCH=1', 'DEPLOY_RECYCLE_TOUCH=-', 'DEPLOY_MIGRATE=0']) . "\n");
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $this->poort = (int) substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        $leeg = ['file', $this->map . '/server.txt', 'a'];
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $this->poort, '-t', $this->map], [['pipe', 'r'], $leeg, $leeg], $pijpen, null, ['COMPOSER_HOME' => 'C:\\proefmap'] + getenv()) ?: null;
        for ($i = 0; $i < 50 && !($c = @fsockopen('127.0.0.1', $this->poort, $n, $t, 0.2)); $i++) {
            usleep(100000);
        }
    }

    private function stopServer(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = null;
    }

    private function opruimen(): void
    {
        $this->stopServer();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->map, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->map);
    }

    private function post(array $gegevens): string
    {
        $body = (string) json_encode($gegevens);
        return (string) @file_get_contents('http://127.0.0.1:' . $this->poort . '/deploy.php', false, stream_context_create(['http' => [
            'method' => 'POST', 'content' => $body, 'timeout' => 40, 'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\nX-Hub-Signature-256: sha256=" . hash_hmac('sha256', $body, self::GEHEIM),
        ]]));
    }

    private function wachtOp(string $tekst, int $seconden): string
    {
        $log = '';
        for ($i = 0; $i < $seconden * 5; $i++) {
            $log = (string) @file_get_contents($this->map . '/.logs/deploy/deploy.log');
            if (strpos($log, $tekst) !== false) {
                break;
            }
            usleep(200000);
        }
        return $log;
    }

    public function testDeDeployLooptDoorAlsDeWebserverStopt(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertTrue(true);
            return;
        }
        $this->start('ping -n 7 127.0.0.1;echo thuis=%COMPOSER_HOME%');
        try {
            $this->assertTrue(strpos($this->post(['ref' => 'refs/heads/main', 'after' => 'abcdef1234567890', 'pusher' => ['name' => 'test']]), 'Deploy started: abcdef123456') !== false, 'de webhook antwoordt niet');
            $log = $this->wachtOp('RUN: ping', 20);
            $this->assertTrue(strpos($log, 'runs as a separate process') !== false, 'de deploy draait niet als los proces: ' . $log);
            $this->assertTrue(strpos($log, 'deploy ended') === false, 'de deploy was al klaar voordat de webserver stopte');
            $this->stopServer();
            $log = $this->wachtOp('deploy ended', 30);
            $this->assertTrue((bool) preg_match('/deploy ended:.*\(commit abcdef123456, OK\)/', $log), 'de deploy haalde zijn einde niet: ' . $log);
            $this->assertTrue(strpos($log, 'thuis=C:\\proefmap') !== false, 'de omgeving van de webserver komt niet mee: ' . $log);
            $this->assertTrue(strpos($log, 'OPCACHE: not refreshed') !== false, 'zonder webserver hoort het log te zeggen dat OPcache niet ververst is');
            $this->assertEquals([], glob($this->map . '/.logs/deploy/deploy_aanvraag_*') ?: [], 'er blijft een aanvraagbestand staan');
            clearstatcache();
            usleep(500000);
            $this->assertFalse(is_file($this->map . '/maintenance.flag'), 'het onderhoudsscherm blijft aan');
        } finally {
            $this->opruimen();
        }
    }

    public function testOpcacheVerzoekIsOndertekendEnVerlooptEnDeOpdrachtregelVraagtEenAanvraag(): void
    {
        $this->start('echo klaar');
        try {
            $this->assertEquals('OPCACHE: not refreshed (helper not found)', $this->post(['actie' => 'opcache', 'tijd' => time()]));
            $this->assertEquals('OPCACHE: request expired', $this->post(['actie' => 'opcache', 'tijd' => time() - 900]));
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->map . '/deploy.php') . ' 2>&1', $uit, $code);
            $this->assertEquals(2, $code, 'zonder aanvraagbestand hoort de opdrachtregel niets te doen');
            $this->assertTrue(strpos((string) @file_get_contents($this->map . '/.logs/deploy/deploy.log'), 'deploy started') === false);
        } finally {
            $this->opruimen();
        }
    }

    public function testEenDeployZonderEindeIsNaEenHalfUurMislukt(): void
    {
        $this->start('echo klaar');
        try {
            $status = function (int $geleden): array {
                file_put_contents($this->map . '/.logs/deploy/deploy.log', "\n" . str_repeat('-', 60) . "\ndeploy started: " . date('Y-m-d H:i:s', time() - $geleden)
                    . " main (commit abcdef123456 by test)\n" . str_repeat('-', 60) . "\n");
                return (array) json_decode((string) file_get_contents('http://127.0.0.1:' . $this->poort . '/deploy_status.php?format=json'), true);
            };
            $this->assertEquals('RUNNING', $status(120)['status'] ?? '');
            $oud = $status(2400);
            $this->assertEquals('FAILED', $oud['status'] ?? '');
            $this->assertFalse($oud['ok'] ?? true);
        } finally {
            $this->opruimen();
        }
    }
}
