<?php

declare(strict_types=1);

/**
 * LocalHttpServer — testhulp: start `php -S 127.0.0.1:<vrije poort>` met een router-script (fixtures/http_router.php) in een eigen proces, zodat
 * HttpClient, GoogleOAuth en Llm tegen een ECHTE server getest worden, zonder internet. Elk verzoek schrijft de router weg in een logbestand
 * (methode, uri, headers, body) zodat een test kan zien wat de client werkelijk verstuurde (bijvoorbeeld welke Authorization-header).
 *
 * Gebruik: $s = LocalHttpServer::start(); ... $s->url('/echo') ... $s->requests() ... $s->stop() (in tearDown).
 */
final class LocalHttpServer
{
    /** @var resource|null */
    private $proc = null;
    private int $port = 0;
    private string $log = '';

    public static function start(?string $router = null): self
    {
        $s = new self();
        $s->port = self::freePort();
        $s->log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_httpsrv_' . bin2hex(random_bytes(4)) . '.log';
        file_put_contents($s->log, '');
        $router = $router ?? __DIR__ . '/fixtures/http_router.php';
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $s->port, $router];
        $env = array_merge(getenv() ?: [], ['CMA_TEST_REQUEST_LOG' => $s->log, 'PHP_CLI_SERVER_WORKERS' => '4', 'CMA_TEST_AUTOLOAD' => (string) cma_test_autoload()]);
        $s->proc = proc_open($cmd, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes, __DIR__, $env);
        if (!is_resource($s->proc)) {
            throw new \RuntimeException('php -S kon niet worden gestart');
        }
        // wachten tot hij luistert (hooguit 5 s)
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $c = @fsockopen('127.0.0.1', $s->port, $errno, $errstr, 0.2);
            if ($c) {
                fclose($c);
                return $s;
            }
            usleep(50_000);
        }
        $s->stop();
        throw new \RuntimeException('de testserver luistert niet op poort ' . $s->port);
    }

    /** Een poort waar niets op luistert (voor 'geen verbinding'-tests). */
    public static function freePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new \RuntimeException('geen vrije poort: ' . $errstr);
        }
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    public function url(string $path = ''): string
    {
        return 'http://127.0.0.1:' . $this->port . $path;
    }

    public function port(): int
    {
        return $this->port;
    }

    /** @return array<int,array{method:string,uri:string,headers:array<string,string>,body:string}> */
    public function requests(): array
    {
        $out = [];
        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $r = json_decode($line, true);
            if (is_array($r)) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /** Het laatste verzoek dat de server kreeg (of null). */
    public function lastRequest(): ?array
    {
        $r = $this->requests();
        return $r === [] ? null : $r[count($r) - 1];
    }

    public function stop(): void
    {
        if (is_resource($this->proc)) {
            $status = proc_get_status($this->proc);
            if ($status['running'] && PHP_OS_FAMILY !== 'Windows') {
                // php -S met workers: de hele groep stoppen
                @exec('pkill -TERM -P ' . (int) $status['pid'] . ' 2>/dev/null');
            }
            proc_terminate($this->proc);
            proc_close($this->proc);
            $this->proc = null;
        }
        if ($this->log !== '' && is_file($this->log)) {
            @unlink($this->log);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
