<?php

declare(strict_types=1);

/**
 * GoogleOAuthTest — App\Library\GoogleOAuth: de instellingen (met de oude GOOGLE_CLIENT_ID-namen als terugval), de redirect-URI en autorisatie-URL,
 * het decoderen van het id_token, en de uitwisseling van een code voor tokens tegen een echte lokale server (LocalHttpServer, /oauth/token):
 * wat er wordt verstuurd, succes, 4xx, ongeldige JSON, onbereikbaar, en dat het client secret nooit in een logregel belandt.
 *
 * Run with: php cma/tests/TestRunner.php GoogleOAuthTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/LocalHttpServer.php';

use App\Library\GoogleOAuth;
use App\Library\Settings;

class GoogleOAuthTest extends TestCase
{
    private const ENV = ['GOOGLE_OAUTH_CLIENT_ID', 'GOOGLE_OAUTH_CLIENT_SECRET', 'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'APP_ENVIRONMENT'];
    /** @var array<string,array{0:mixed,1:mixed}> */
    private array $bewaard = [];
    /** @var array<string,mixed> */
    private array $server = [];
    private ?LocalHttpServer $srv = null;
    private string $errorLog = '';
    private string $oudeErrorLog = '';

    public function setUp(): void
    {
        foreach (self::ENV as $k) {
            $this->bewaard[$k] = [$_ENV[$k] ?? null, getenv($k)];
            unset($_ENV[$k]);
            putenv($k);
        }
        $this->server = $_SERVER;
        Settings::reset();
        GoogleOAuth::useTokenUrl(null);
        $this->errorLog = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_goauth_' . bin2hex(random_bytes(3)) . '.log';
        $this->oudeErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->errorLog);
    }

    public function tearDown(): void
    {
        foreach ($this->bewaard as $k => [$env, $proc]) {
            if ($env === null) {
                unset($_ENV[$k]);
            } else {
                $_ENV[$k] = $env;
            }
            $proc === false ? putenv($k) : putenv($k . '=' . $proc);
        }
        $_SERVER = $this->server;
        Settings::reset();
        GoogleOAuth::useTokenUrl(null);
        ini_set('error_log', $this->oudeErrorLog);
        if ($this->srv !== null) {
            $this->srv->stop();
        }
        if (is_file($this->errorLog)) {
            @unlink($this->errorLog);
        }
    }

    /** @param array<string,string> $w */
    private function env(array $w): void
    {
        foreach ($w as $k => $v) {
            $_ENV[$k] = $v;
        }
        Settings::reset();
    }

    private function server(): LocalHttpServer
    {
        $this->requireExtensions('curl');
        $this->srv ??= LocalHttpServer::start();
        GoogleOAuth::useTokenUrl($this->srv->url('/oauth/token'));
        return $this->srv;
    }

    private function log(): string
    {
        return is_file($this->errorLog) ? (string) file_get_contents($this->errorLog) : '';
    }

    // ---------------------------------------------------------------- instellingen en URL's

    public function testIsConfiguredVraagtOmIdEnSecret(): void
    {
        $this->assertFalse(GoogleOAuth::isConfigured());
        $this->env(['GOOGLE_OAUTH_CLIENT_ID' => 'id']);
        $this->assertFalse(GoogleOAuth::isConfigured(), 'alleen een id is niet genoeg');
        $this->env(['GOOGLE_OAUTH_CLIENT_SECRET' => 'geheim']);
        $this->assertTrue(GoogleOAuth::isConfigured());
        $this->assertSame('id', GoogleOAuth::clientId());
        $this->assertSame('geheim', GoogleOAuth::clientSecret());
    }

    public function testDeOudeNamenZijnEenTerugval(): void
    {
        $this->env(['GOOGLE_CLIENT_ID' => '  oud-id  ', 'GOOGLE_CLIENT_SECRET' => ' oud-geheim ']);
        $this->assertSame('oud-id', GoogleOAuth::clientId(), 'getrimd');
        $this->assertSame('oud-geheim', GoogleOAuth::clientSecret());
        $this->env(['GOOGLE_OAUTH_CLIENT_ID' => 'nieuw-id']);
        $this->assertSame('nieuw-id', GoogleOAuth::clientId(), 'de voorkeursnaam wint');
    }

    public function testRedirectUriVolgtHetRequest(): void
    {
        unset($_SERVER['HTTPS']);
        $_SERVER['HTTP_HOST'] = 'mijn.rino.nl';
        $this->assertSame('http://mijn.rino.nl/auth/google/callback', GoogleOAuth::redirectUri());
        $_SERVER['HTTPS'] = 'on';
        $this->assertSame('https://mijn.rino.nl/auth/google/callback', GoogleOAuth::redirectUri());
        $_SERVER['HTTPS'] = 'off';   // IIS zet dit op gewone HTTP
        $this->assertSame('http://mijn.rino.nl/auth/google/callback', GoogleOAuth::redirectUri(), 'HTTPS=off is geen HTTPS');
        $_SERVER['HTTP_HOST'] = 'localhost:8090';
        $this->assertSame('http://localhost:8090/auth/google/callback', GoogleOAuth::redirectUri(), 'met poort');
        unset($_SERVER['HTTP_HOST']);
        $this->assertSame('http://localhost/auth/google/callback', GoogleOAuth::redirectUri(), 'zonder host: localhost');
    }

    public function testAuthorizeUrlBevatAlleParameters(): void
    {
        $this->env(['GOOGLE_OAUTH_CLIENT_ID' => 'client-123']);
        $_SERVER['HTTP_HOST'] = 'mijn.rino.nl';
        unset($_SERVER['HTTPS']);
        $url = GoogleOAuth::authorizeUrl('staat & "bijzonder"=1');
        $this->assertTrue(strpos($url, 'https://accounts.google.com/o/oauth2/v2/auth?') === 0);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('client-123', $q['client_id']);
        $this->assertSame('http://mijn.rino.nl/auth/google/callback', $q['redirect_uri']);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('openid email profile', $q['scope']);
        $this->assertSame('staat & "bijzonder"=1', $q['state'], 'de state komt heel en goed ge-encodeerd door');
        $this->assertSame('select_account', $q['prompt']);
        $this->assertSame('online', $q['access_type']);
        $this->assertStringNotContainsString('client_secret', $url, 'het secret staat nooit in een URL');
    }

    // ---------------------------------------------------------------- id_token

    private function jwt(string $payloadJson, bool $base64url = true): string
    {
        $b = base64_encode($payloadJson);
        if ($base64url) {
            $b = rtrim(strtr($b, '+/', '-_'), '=');
        }
        return 'eyJhbGciOiJSUzI1NiJ9.' . $b . '.handtekening';
    }

    public function testDecodeIdTokenLeestDeClaims(): void
    {
        $claims = ['sub' => '1234', 'email' => 'jan@example.org', 'name' => 'Jan Éé', 'email_verified' => true];
        $this->assertSame($claims, GoogleOAuth::decodeIdToken($this->jwt(json_encode($claims, JSON_UNESCAPED_UNICODE))));
        // base64url met - en _ en zonder padding
        $bijzonder = ['x' => '>>>???~~~'];
        $this->assertSame($bijzonder, GoogleOAuth::decodeIdToken($this->jwt(json_encode($bijzonder))));
        $this->assertSame($claims, GoogleOAuth::decodeIdToken($this->jwt(json_encode($claims, JSON_UNESCAPED_UNICODE), false)), 'ook gewone base64 met padding');
    }

    public function testDecodeIdTokenWeigertOnzin(): void
    {
        $this->assertNull(GoogleOAuth::decodeIdToken(''));
        $this->assertNull(GoogleOAuth::decodeIdToken('a.b'), 'twee delen');
        $this->assertNull(GoogleOAuth::decodeIdToken('a.b.c.d'), 'vier delen');
        $this->assertNull(GoogleOAuth::decodeIdToken('a.!!!geen-base64!!!.c'));
        $this->assertNull(GoogleOAuth::decodeIdToken($this->jwt('dit is geen json')));
        $this->assertNull(GoogleOAuth::decodeIdToken($this->jwt('"alleen een string"')), 'JSON maar geen object');
        $this->assertNull(GoogleOAuth::decodeIdToken($this->jwt('42')));
    }

    public function testDeHandtekeningWordtNietGecontroleerd(): void
    {
        // bewust zo (zie de klassekop): alleen voor een token uit een directe server-naar-server-uitwisseling. Dit legt dat vast: een
        // token met een willekeurige handtekening wordt gewoon gelezen, dus dit mag NOOIT op een door de browser aangeleverd token.
        $t = $this->jwt('{"email":"aanvaller@example.org"}');
        $t = substr($t, 0, (int) strrpos($t, '.')) . '.GEFORCEERD';
        $this->assertSame('aanvaller@example.org', GoogleOAuth::decodeIdToken($t)['email']);
    }

    // ---------------------------------------------------------------- code-uitwisseling tegen een echte server

    public function testExchangeCodeGeeftDeTokensTerugEnStuurtHetVerzoekGoed(): void
    {
        $this->env(['GOOGLE_OAUTH_CLIENT_ID' => 'client-123', 'GOOGLE_OAUTH_CLIENT_SECRET' => 'SECRET-abc']);
        $_SERVER['HTTP_HOST'] = 'mijn.rino.nl';
        unset($_SERVER['HTTPS']);
        $srv = $this->server();
        $r = GoogleOAuth::exchangeCode('goed');
        $this->assertSame('at-123', $r['access_token']);
        $this->assertSame(3600, $r['expires_in']);
        $last = $srv->lastRequest();
        $this->assertSame('POST', $last['method']);
        $this->assertSame('application/x-www-form-urlencoded', $last['headers']['content-type']);
        parse_str($last['body'], $form);
        $this->assertSame(['code', 'client_id', 'client_secret', 'redirect_uri', 'grant_type'], array_keys($form));
        $this->assertSame('goed', $form['code']);
        $this->assertSame('client-123', $form['client_id']);
        $this->assertSame('SECRET-abc', $form['client_secret'], 'het secret gaat in de body mee, niet in de URL');
        $this->assertSame('http://mijn.rino.nl/auth/google/callback', $form['redirect_uri']);
        $this->assertSame('authorization_code', $form['grant_type']);
        $this->assertSame('/oauth/token', $last['uri'], 'geen secret in de URL');
    }

    public function testEenCodeMetBijzondereTekensWordtGoedGeencodeerd(): void
    {
        $this->env(['GOOGLE_OAUTH_CLIENT_ID' => 'i', 'GOOGLE_OAUTH_CLIENT_SECRET' => 's']);
        $srv = $this->server();
        GoogleOAuth::exchangeCode('4/0A+b&c=d e/ü');
        parse_str($srv->lastRequest()['body'], $form);
        $this->assertSame('4/0A+b&c=d e/ü', $form['code']);
    }

    public function testEenFoutAntwoordIsNullEnWordtGelogdZonderHetSecret(): void
    {
        $this->env(['GOOGLE_OAUTH_CLIENT_ID' => 'client-123', 'GOOGLE_OAUTH_CLIENT_SECRET' => 'SECRET-abc']);
        $this->server();
        $this->assertNull(GoogleOAuth::exchangeCode('fout'), 'een 400 van Google');
        $log = $this->log();
        $this->assertStringContainsString('[GoogleOAuth::exchangeCode] http=400', $log);
        $this->assertStringContainsString('invalid_grant', $log, 'de reden van Google staat in de log');
        $this->assertStringNotContainsString('SECRET-abc', $log, 'het secret staat nooit in een logregel');
    }

    public function testOngeldigeJsonEnOnbereikbaarGevenNull(): void
    {
        $this->env(['GOOGLE_OAUTH_CLIENT_ID' => 'i', 'GOOGLE_OAUTH_CLIENT_SECRET' => 'SECRET-abc']);
        $this->server();
        $this->assertNull(GoogleOAuth::exchangeCode('kapot'), 'een 200 zonder geldige JSON');
        $this->requireExtensions('curl');
        GoogleOAuth::useTokenUrl('http://127.0.0.1:' . LocalHttpServer::freePort() . '/token');
        $this->assertNull(GoogleOAuth::exchangeCode('goed'), 'niet bereikbaar');
        $this->assertStringContainsString('http=0', $this->log());
        $this->assertStringNotContainsString('SECRET-abc', $this->log());
    }

    public function testEenServerfoutIsNull(): void
    {
        $this->env(['GOOGLE_OAUTH_CLIENT_ID' => 'i', 'GOOGLE_OAUTH_CLIENT_SECRET' => 's']);
        $this->requireExtensions('curl');
        $srv = LocalHttpServer::start();
        $this->srv = $srv;
        GoogleOAuth::useTokenUrl($srv->url('/status/503'));
        $this->assertNull(GoogleOAuth::exchangeCode('x'));
        $this->assertStringContainsString('http=503', $this->log());
    }
}
