<?php
/**
 * SecretMaskTest — een fout toont of logt nooit een hele sleutel, wachtwoord of token: alleen de eerste tekens, "Afv[...]".
 * De sleutels hier zijn verzonnen.
 *
 * Run with: php cma/tests/TestRunner.php SecretMaskTest
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\ErrorHandler;
use App\Library\SecretMask;

class SecretMaskTest extends TestCase
{
    private const SLEUTEL = 'Afv8Qz<7&"x/1LmNp2';

    /** @var array<int,array<string,mixed>> */
    private array $bewaard = [];

    public function setUp(): void
    {
        $this->bewaard = [$_SERVER, $_POST, $_COOKIE, $_GET];
        $_SERVER['PROEF_API_KEY'] = self::SLEUTEL;
        $_SERVER['PROEF_KLEUR'] = 'paars-met-geel';
    }

    public function tearDown(): void
    {
        [$_SERVER, $_POST, $_COOKIE, $_GET] = $this->bewaard;
    }

    private function aanroep(string $methode, array $args = []): string
    {
        $m = new \ReflectionMethod(ErrorHandler::class, $methode);
        $m->setAccessible(true);
        ob_start();
        try {
            $terug = $m->invokeArgs(null, $args);
        } finally {
            $uit = (string) ob_get_clean();
        }
        return $uit . (is_string($terug) ? $terug : '');
    }

    private function geenLek(string $uit, string $waar): void
    {
        foreach ([self::SLEUTEL, htmlspecialchars(self::SLEUTEL), 'LmNp2', '8Qz'] as $deel) {
            $this->assertStringNotContainsString($deel, $uit, "$waar toont de sleutel");
        }
        $this->assertStringContainsString('Afv[...]', $uit, "$waar toont de eerste tekens");
    }

    public function testDeEersteTekensBlijvenStaan(): void
    {
        $this->assertSame('Afv[...]', SecretMask::value('Afv123456789'));
        $this->assertSame('g[...]', SecretMask::value('geheim1'));
        $this->assertSame('[...]', SecretMask::value('abc'), 'een heel korte waarde helemaal niet');
        $this->assertSame('', SecretMask::value(''), 'leeg blijft leeg: dan is te zien dat de sleutel ontbreekt');
        $this->assertSame('0', SecretMask::named('AANTAL', 0));
        $this->assertSame('', SecretMask::named('API_KEY', null));
        $this->assertSame('Afv[...]', SecretMask::value('Afv[...]'), 'twee keer maskeren verandert niets');
        $this->assertSame('éàü[...]', SecretMask::value('éàüö-lang-genoeg'), 'geen halve letter');
    }

    public function testWelkeNamenGeheimZijn(): void
    {
        foreach (['MOLLIE_API_KEY', 'KEY', 'CSRF_SECRET', 'SMTP_PASS', 'DB_PW', 'PHP_AUTH_PW', 'access_token', 'HTTP_AUTHORIZATION', 'HTTP_COOKIE',
            'PHPSESSID', 'wachtwoord', 'CMA_WACHTWOORD_SLEUTEL', 'CARTA_WEBSERVICE_USERNAME'] as $naam) {
            $this->assertTrue(SecretMask::isSecretName($naam), $naam);
        }
        foreach (['APP_ENVIRONMENT', 'HTTPS_KEYSIZE', 'PWD', 'HTTPS_SECRETKEYSIZE', 'HTTP_CONNECTION', 'SCRIPT_NAME', 'REQUEST_URI', 'opwaarts'] as $naam) {
            $this->assertFalse(SecretMask::isSecretName($naam), $naam);
        }
    }

    public function testDeTabbladenVanDeFoutpagina(): void
    {
        $_POST = ['wachtwoord' => self::SLEUTEL, 'diep' => ['token' => self::SLEUTEL], 'zoek' => 'gewone tekst'];
        $_COOKIE = ['PHPSESSID' => self::SLEUTEL, 'CHK' => '{01234567-89ab-cdef-0123-456789abcdef}'];

        $server = $this->aanroep('renderDebugServerTab');
        $this->geenLek($server, 'tabblad Server');
        $this->assertStringContainsString('paars-met-geel', $server, 'een gewone waarde blijft leesbaar');
        $request = $this->aanroep('renderDebugRequestTab');
        $this->geenLek($request, 'tabblad Request');
        $this->assertStringContainsString('gewone tekst', $request);
        $cookies = $this->aanroep('renderDebugCookiesTab');
        $this->geenLek($cookies, 'tabblad Cookies');
        $this->assertStringNotContainsString('456789abcdef', $cookies, 'een guid in een cookie is een inlogsleutel');
    }

    public function testDeHelePaginaEnHetLogTonenDeSleutelNietInDeMelding(): void
    {
        $fout = new \RuntimeException('Aanroep mislukt met sleutel ' . self::SLEUTEL . ' en Pwd=hunter2hunter2;', 0, new \LogicException('Eerder: ' . self::SLEUTEL));
        $this->geenLek($this->aanroep('renderHtmlError', [$fout, false]), 'de foutpagina');
        $log = SecretMask::text($this->aanroep('formatExceptionForLog', [$fout]));
        $this->geenLek($log, 'het log');
        $this->assertStringContainsString('Pwd=hun[...];', $log);
        $this->assertSame('#0 login(\'Afv[...]\')', SecretMask::text('#0 login(\'' . substr(self::SLEUTEL, 0, 15) . '...\')'), 'afgekapt argument in een trace');
    }

    public function testPadenInDeFoutmeldingBlijvenLeesbaar(): void
    {
        $_SERVER['PWD'] = __DIR__;
        $_SERVER['SSL_KEY_FILE'] = __DIR__;
        $this->assertSame('fout in ' . __FILE__, SecretMask::text('fout in ' . __FILE__));
    }

    public function testPhpInfo(): void
    {
        $rij = static fn(string $n, string $v): string => '<tr><td class="e">' . $n . ' </td><td class="v">' . htmlspecialchars($v) . ' </td></tr>';
        $uit = SecretMask::phpinfo($rij('PROEF_API_KEY', self::SLEUTEL) . $rij("\$_SERVER['ANDERE_TOKEN']", 'Afv-ander-token-xyz') . $rij('session.name', 'PHPSESSID')
            . $rij('$_SERVER[\'PROEF_KLEUR\']', 'paars-met-geel'));
        $this->geenLek($uit, 'PHP Info');
        $this->assertStringNotContainsString('ander-token', $uit);
        $this->assertStringContainsString('paars-met-geel', $uit);
        $this->assertStringContainsString('PHPSESSID', $uit, 'een ini-instelling is geen geheim');
    }

    public function testBroncodeEnBekendeSleutelvormen(): void
    {
        $this->assertSame("\$password = 'hun[...]';", SecretMask::code("\$password = 'hunter2hunter2';"));
        $this->assertSame('$key = $row["id"];', SecretMask::code('$key = $row["id"];'), 'gewone code blijft staan');
        $this->assertSame('"password=" . $pw', SecretMask::code('"password=" . $pw'));
        $this->assertSame('x tes[...] y', SecretMask::text('x test_abcdefghij0123456789abcd y'));
    }
}
