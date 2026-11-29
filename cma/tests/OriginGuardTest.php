<?php
/**
 * OriginGuardTest — de Origin/Referer-controle op schrijvende requests (Cma\OriginGuard::evaluate). Een request van een andere site is een
 * schending; een request zonder Origin én Referer (curl, Cypress, server-naar-server) niet, want een browser laat die bij een POST nooit
 * allebei weg. Modus: off | report (toestaan en loggen) | on (weigeren).
 *
 * Run with: php cma/tests/TestRunner.php OriginGuardTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/OriginGuard.php';

use Cma\OriginGuard;

class OriginGuardTest extends TestCase
{
    private function srv(array $extra = []): array
    {
        return $extra + ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'cma.example.nl', 'HTTPS' => 'on'];
    }

    public function testEenGetWordtNooitGecontroleerd(): void
    {
        $r = OriginGuard::evaluate($this->srv(['REQUEST_METHOD' => 'GET', 'HTTP_ORIGIN' => 'https://kwaad.example']), 'on');
        $this->assertTrue($r['allowed']);
        $this->assertFalse($r['violation']);
        foreach (['HEAD', 'OPTIONS'] as $m) {
            $this->assertFalse(OriginGuard::evaluate($this->srv(['REQUEST_METHOD' => $m, 'HTTP_ORIGIN' => 'https://kwaad.example']), 'on')['violation'], $m);
        }
    }

    public function testDezelfdeOriginMag(): void
    {
        $this->assertFalse(OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'https://cma.example.nl']), 'on')['violation']);
        $this->assertFalse(OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'HTTPS://CMA.Example.nl']), 'on')['violation'], 'hoofdletters');
        $this->assertFalse(OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'https://cma.example.nl:443']), 'on')['violation'], 'standaardpoort');
    }

    public function testEenAndereOriginIsEenSchendingEnWordtInModusOnGeweigerd(): void
    {
        $r = OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'https://kwaad.example']), 'on');
        $this->assertTrue($r['violation']);
        $this->assertFalse($r['allowed']);
        $this->assertStringContainsString('kwaad.example', $r['reason']);
    }

    public function testInModusReportWordtEenSchendingToegestaanMaarGemeld(): void
    {
        $r = OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'https://kwaad.example']), 'report');
        $this->assertTrue($r['violation'], 'wordt gemeld (gelogd)');
        $this->assertTrue($r['allowed'], 'maar niets breekt');
    }

    public function testInModusOffIsErGeenControle(): void
    {
        $r = OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'https://kwaad.example']), 'off');
        $this->assertTrue($r['allowed']);
        $this->assertFalse($r['violation']);
    }

    public function testEenAndereHostMetDezelfdeNaamMaarAnderePoortIsEenSchending(): void
    {
        $this->assertTrue(OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'https://cma.example.nl:8443']), 'on')['violation']);
        $http = ['HTTP_HOST' => 'dev.local:8090', 'HTTPS' => 'off', 'REQUEST_METHOD' => 'POST'];
        $this->assertFalse(OriginGuard::evaluate($http + ['HTTP_ORIGIN' => 'http://dev.local:8090'], 'on')['violation']);
        $this->assertTrue(OriginGuard::evaluate($http + ['HTTP_ORIGIN' => 'http://dev.local:9999'], 'on')['violation']);
    }

    public function testOriginNullIsEenSchending(): void
    {
        $this->assertTrue(OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'null']), 'on')['violation'], 'sandboxed iframe of data:-pagina');
    }

    public function testZonderOriginDecideertDeReferer(): void
    {
        $this->assertFalse(OriginGuard::evaluate($this->srv(['HTTP_REFERER' => 'https://cma.example.nl/cma/form.php?id=1']), 'on')['violation']);
        $this->assertTrue(OriginGuard::evaluate($this->srv(['HTTP_REFERER' => 'https://kwaad.example/csrf.html']), 'on')['violation']);
    }

    public function testZonderOriginEnRefererIsGeenBrowserCsrf(): void
    {
        // curl, Cypress cy.request, de endpoint-tester en server-naar-server sturen geen van beide
        $r = OriginGuard::evaluate($this->srv(), 'on');
        $this->assertTrue($r['allowed']);
        $this->assertFalse($r['violation']);
    }

    public function testSecFetchSiteCrossSiteIsEenSchendingAlsErGeenOriginIs(): void
    {
        $this->assertTrue(OriginGuard::evaluate($this->srv(['HTTP_SEC_FETCH_SITE' => 'cross-site']), 'on')['violation']);
        $this->assertFalse(OriginGuard::evaluate($this->srv(['HTTP_SEC_FETCH_SITE' => 'same-origin']), 'on')['violation']);
        $this->assertFalse(OriginGuard::evaluate($this->srv(['HTTP_SEC_FETCH_SITE' => 'none']), 'on')['violation'], 'de gebruiker typte de URL zelf');
    }

    public function testExtraVertrouwdeHerkomstenMogen(): void
    {
        $this->assertFalse(OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'https://proxy.example.nl']), 'on', 'https://proxy.example.nl, test.example.nl')['violation']);
        $this->assertFalse(OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'https://test.example.nl']), 'on', 'https://proxy.example.nl, test.example.nl')['violation'], 'host zonder schema');
        $this->assertTrue(OriginGuard::evaluate($this->srv(['HTTP_ORIGIN' => 'https://kwaad.example']), 'on', 'proxy.example.nl')['violation']);
    }

    public function testDeSsoCallbackEnMinifyZijnUitgezonderd(): void
    {
        $x = $this->srv(['HTTP_ORIGIN' => 'https://idp.example.com']);
        $this->assertFalse(OriginGuard::evaluate($x, 'on', '', '/cma/sso_callback.php')['violation'], 'de IdP stuurt de gebruiker terug (form_post)');
        $this->assertFalse(OriginGuard::evaluate($x, 'on', '', '/cma/minify.php')['violation']);
        $this->assertTrue(OriginGuard::evaluate($x, 'on', '', '/cma/api/form_record.php')['violation']);
    }

    public function testAlleSchrijvendeMethodenWordenGecontroleerd(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $m) {
            $this->assertTrue(OriginGuard::evaluate($this->srv(['REQUEST_METHOD' => $m, 'HTTP_ORIGIN' => 'https://kwaad.example']), 'on')['violation'], $m);
        }
    }

    public function testDeStandaardIsAlleenLoggen(): void
    {
        $this->assertSame('report', \App\Library\Settings::get('csrf_origin_check'), 'niets breekt na een update');
        $this->assertSame('', \App\Library\Settings::get('csrf_trusted_origins'));
    }

    public function testDeBootstrapRoeptDeGuardAanVoorDeLoginControle(): void
    {
        $b = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        $a = strpos($b, '\\Cma\\OriginGuard::guard();');
        $l = strpos($b, 'if (!$_skipLoginCheck) {');
        $this->assertTrue($a !== false && $l !== false && $a < $l, 'guard() staat vóór de login-controle');
    }
}
