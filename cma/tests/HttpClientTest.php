<?php

declare(strict_types=1);

/**
 * HttpClientTest — App\Library\HttpClient (cURL, de vervanger van MSXML2.ServerXMLHTTP) tegen een echte lokale server (LocalHttpServer).
 * Karakterisatie van het huidige gedrag: GET/POST, koppen, statuscodes en -teksten, redirects, time-outs, grote en binaire antwoorden,
 * downloadFile, en dat een fout (geen verbinding, time-out) als foutcode/-tekst terugkomt en niet als uitzondering.
 *
 * Run with: php cma/tests/TestRunner.php HttpClientTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/LocalHttpServer.php';

use App\Library\HttpClient;

class HttpClientTest extends TestCase
{
    private ?LocalHttpServer $srv = null;
    /** @var string[] */
    private array $tmp = [];

    /** De testserver, gestart bij de eerste aanroep; zonder ext-curl wordt de test overgeslagen (de runner kan dat niet in setUp). */
    private function server(): LocalHttpServer
    {
        $this->requireExtensions('curl');
        return $this->srv ??= LocalHttpServer::start();
    }

    public function tearDown(): void
    {
        if ($this->srv !== null) {
            $this->srv->stop();
        }
        foreach ($this->tmp as $f) {
            if (is_file($f)) {
                @unlink($f);
            } elseif (is_dir($f)) {
                @rmdir($f);
            }
        }
    }

    public function testEenGetGeeftStatusTekstEnBody(): void
    {
        $c = HttpClient::get($this->server()->url('/json'));
        $this->assertSame(200, $c->getStatus());
        $this->assertSame('OK', $c->getStatusText());
        $this->assertTrue($c->isSuccess());
        $this->assertSame(0, $c->getErrorCode());
        $this->assertSame('', $c->getError());
        $this->assertSame(['ok' => true, 'naam' => 'Éé ü ñ €'], json_decode($c->getResponseText(), true), 'Unicode blijft heel');
        $this->assertSame($c->getResponseText(), $c->getResponseBody());
    }

    public function testEenPostStuurtBodyEnKoppenMee(): void
    {
        $c = HttpClient::post($this->server()->url('/echo?x=1'), 'a=1&b=2', ['Content-Type' => 'application/x-www-form-urlencoded', 'X-Eigen' => 'waarde']);
        $echo = json_decode($c->getResponseText(), true);
        $this->assertSame('POST', $echo['method']);
        $this->assertSame('a=1&b=2', $echo['body']);
        $this->assertSame('waarde', $echo['headers']['x-eigen']);
        $this->assertSame(['x' => '1'], $echo['query']);
        $this->assertSame('application/x-www-form-urlencoded', $echo['headers']['content-type']);
    }

    public function testDeUserAgentIsAltijdIngevuld(): void
    {
        // sommige proxies weigeren een aanvraag zonder User-Agent met een 403
        $echo = json_decode(HttpClient::get($this->server()->url('/echo'))->getResponseText(), true);
        $this->assertStringContainsString('mijnRINO', $echo['headers']['user-agent']);
    }

    public function testDeOpenSendReeksVanServerXmlHttp(): void
    {
        $this->requireExtensions('curl');
        $c = new HttpClient();
        $c->setTimeouts(5000, 5000, 5000, 5000);
        $c->open('post', $this->server()->url('/echo'));   // methode wordt hoofdletters
        $c->setRequestHeader('Content-Type', 'text/plain');
        $c->send('hallo');
        $echo = json_decode($c->getResponseText(), true);
        $this->assertSame('POST', $echo['method']);
        $this->assertSame('hallo', $echo['body']);
        $this->assertTrue($c->waitForResponse(3), 'waitForResponse is een no-op die slaagt (synchroon)');

        $put = new HttpClient();
        $put->open('PUT', $this->server()->url('/echo'));
        $put->setRequestHeader('Content-Type', 'text/plain');
        $put->send('inhoud');
        $this->assertSame('PUT', json_decode($put->getResponseText(), true)['method']);
    }

    public function testStatusTekstenEnIsSuccess(): void
    {
        $verwacht = [200 => 'OK', 201 => 'Created', 204 => 'No Content', 400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
            405 => 'Method Not Allowed', 500 => 'Internal Server Error', 502 => 'Bad Gateway', 503 => 'Service Unavailable', 418 => 'Unknown'];
        foreach ($verwacht as $code => $tekst) {
            $c = HttpClient::get($this->server()->url('/status/' . $code));
            $this->assertSame($code, $c->getStatus(), (string) $code);
            $this->assertSame($tekst, $c->getStatusText(), (string) $code);
            $this->assertSame($code >= 200 && $code < 300, $c->isSuccess(), 'isSuccess bij ' . $code);
            $this->assertSame(0, $c->getErrorCode(), 'een 4xx/5xx is geen transportfout');
        }
    }

    public function testEenLegeBody204(): void
    {
        $c = HttpClient::get($this->server()->url('/empty'));
        $this->assertSame(204, $c->getStatus());
        $this->assertSame('', $c->getResponseText());
        $this->assertTrue($c->isSuccess());
    }

    public function testRedirectsWordenGevolgd(): void
    {
        $c = HttpClient::get($this->server()->url('/redirect?to=/json'));
        $this->assertSame(200, $c->getStatus(), 'de uiteindelijke status, niet de 302');
        $this->assertSame(true, json_decode($c->getResponseText(), true)['ok']);
        $this->assertSame(2, count($this->server()->requests()), 'twee verzoeken: de redirect en het doel');
    }

    public function testEenRedirectLusEindigtInEenFoutEnGeenOneindigeLus(): void
    {
        $c = HttpClient::get($this->server()->url('/loop'), [], 3000);
        $this->assertFalse($c->isSuccess());
        $this->assertGreaterThan(0, $c->getErrorCode(), 'cURL meldt te veel redirects (47)');
    }

    public function testEenTimeOutIsEenFoutcodeEnGeenUitzondering(): void
    {
        $c = HttpClient::get($this->server()->url('/slow?ms=2500'), [], 300);
        $this->assertFalse($c->isSuccess());
        $this->assertSame(28, $c->getErrorCode(), 'CURLE_OPERATION_TIMEDOUT');
        $this->assertStringContainsString('timed out', strtolower($c->getError()));
        $this->assertSame(0, $c->getStatus());
    }

    public function testGeenVerbindingIsEenFoutcodeEnGeenUitzondering(): void
    {
        $this->requireExtensions('curl');
        $c = HttpClient::get('http://127.0.0.1:' . LocalHttpServer::freePort() . '/json', [], 1000);
        $this->assertFalse($c->isSuccess());
        // CURLE_COULDNT_CONNECT (7); Windows laat een afgewezen verbinding soms eerst op de connect-time-out (28) lopen
        $this->assertTrue(in_array($c->getErrorCode(), [7, 28], true), 'foutcode ' . $c->getErrorCode());
        $this->assertSame(0, $c->getStatus());
        $this->assertSame('Unknown', $c->getStatusText());
    }

    public function testGroteEnBinaireAntwoordenBlijvenHeel(): void
    {
        $groot = HttpClient::get($this->server()->url('/big?kb=3072'), [], 10000);
        $this->assertSame(3072 * 1024, strlen($groot->getResponseBody()), '3 MB');
        $bin = HttpClient::get($this->server()->url('/bin'));
        $this->assertSame(implode('', array_map('chr', range(0, 255))), $bin->getResponseBody(), 'binair: alle 256 bytewaarden');
    }

    public function testDownloadFileSchrijftHetBestandEnMaaktMappenAan(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_dl_' . bin2hex(random_bytes(3));
        $pad = $dir . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'bin.dat';
        $this->tmp = [$pad, $dir . DIRECTORY_SEPARATOR . 'sub', $dir];
        $this->assertTrue(HttpClient::downloadFile($this->server()->url('/bin'), $pad, 5000));
        $this->assertSame(256, filesize($pad));
    }

    public function testDownloadFileMetEenFoutStatusSchrijftNiets(): void
    {
        $pad = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_dl_' . bin2hex(random_bytes(3)) . '.dat';
        $this->tmp = [$pad];
        $this->assertFalse(HttpClient::downloadFile($this->server()->url('/status/404'), $pad, 5000));
        $this->assertFalse(is_file($pad), 'geen bestand van een 404-pagina');
        // let op: alleen status 200 telt; 204 (leeg) is dus ook "mislukt"
        $this->assertFalse(HttpClient::downloadFile($this->server()->url('/empty'), $pad, 5000));
    }

    public function testResponsekoppenWordenInternVerwerkt(): void
    {
        $c = HttpClient::get($this->server()->url('/headers'));
        $this->assertSame('koppen', $c->getResponseText());
        $this->assertSame(200, $c->getStatus());
    }

    public function testEenOngeldigeUrlIsEenFoutEnGeenUitzondering(): void
    {
        $this->requireExtensions('curl');
        $c = HttpClient::get('niet-een-url://x', [], 1000);
        $this->assertFalse($c->isSuccess());
        $this->assertGreaterThan(0, $c->getErrorCode());
    }

    public function testHerbruikBlijftBinnenEenInstantieEnCloseIsVeilig(): void
    {
        $this->requireExtensions('curl');
        $c = new HttpClient();
        $c->setTimeouts(3000, 3000, 3000, 3000);
        $c->open('GET', $this->server()->url('/status/201'));
        $c->send();
        $this->assertSame(201, $c->getStatus());
        $c->close();
        $c->close();
        $this->assertSame(201, $c->getStatus(), 'de uitkomst blijft na close() beschikbaar');
    }
}
