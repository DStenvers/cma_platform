<?php
/**
 * WachtwoordTest — de wachtwoorden van de CMA (Cma\Wachtwoord): nooit als tekst, gehasht met de sleutel uit .env, en elke plek die een
 * wachtwoord zet of controleert loopt via die ene klasse.
 *
 * Run with: php cma/tests/TestRunner.php WachtwoordTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/Wachtwoord.php';

use Cma\Wachtwoord;

class WachtwoordTest extends TestCase
{
    private ?string $vorige = null;

    public function setUp(): void
    {
        $this->vorige = $_ENV[Wachtwoord::SLEUTEL] ?? null;
        $this->zetSleutel(str_repeat('ab', 32));
    }

    public function tearDown(): void
    {
        $this->vorige === null ? $this->zetSleutel(null) : $this->zetSleutel($this->vorige);
    }

    private function zetSleutel(?string $waarde): void
    {
        if ($waarde === null) {
            unset($_ENV[Wachtwoord::SLEUTEL]);
            putenv(Wachtwoord::SLEUTEL);
            return;
        }
        $_ENV[Wachtwoord::SLEUTEL] = $waarde;
        putenv(Wachtwoord::SLEUTEL . '=' . $waarde);
    }

    private function bron(string $pad): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/' . $pad);
    }

    public function testEenNieuwWachtwoordIsGeenTekstEnHoofdlettergevoelig(): void
    {
        $opgeslagen = Wachtwoord::maak('Geheim-123');
        $this->assertStringNotContainsString('Geheim', $opgeslagen);
        $this->assertTrue(str_starts_with($opgeslagen, 'h1$'));
        $this->assertTrue(Wachtwoord::klopt('Geheim-123', $opgeslagen));
        $this->assertFalse(Wachtwoord::klopt('geheim-123', $opgeslagen), 'hoofdlettergevoelig');
        $this->assertFalse(Wachtwoord::klopt('Geheim-12', $opgeslagen));
        $this->assertFalse(Wachtwoord::isPlatteTekst($opgeslagen));
        $this->assertFalse(Wachtwoord::moetVernieuwd($opgeslagen));
    }

    public function testZonderDeJuisteSleutelKloptNiets(): void
    {
        $opgeslagen = Wachtwoord::maak('Geheim-123');
        $this->zetSleutel(str_repeat('cd', 32));
        $this->assertFalse(Wachtwoord::klopt('Geheim-123', $opgeslagen), 'een database zonder de sleutel van de site is niet te kraken');
        $this->assertFalse(Wachtwoord::klopt('Geheim-123', substr($opgeslagen, 3)), 'de hash zonder voorvoegsel is van de HMAC, niet van het wachtwoord');
    }

    public function testZonderSleutelEenFoutInPlaatsVanEenWachtwoordDatNergensKlopt(): void
    {
        $opgeslagen = Wachtwoord::maak('Geheim-123');
        $this->zetSleutel(null);
        foreach ([fn() => Wachtwoord::maak('x'), fn() => Wachtwoord::klopt('Geheim-123', $opgeslagen), fn() => Wachtwoord::uitPlatteTekst('x')] as $stap) {
            $fout = null;
            try {
                $stap();
            } catch (\RuntimeException $e) {
                $fout = $e->getMessage();
            }
            $this->assertNotNull($fout);
            $this->assertStringContainsString(Wachtwoord::SLEUTEL, (string) $fout);
        }
        $this->assertFalse(Wachtwoord::moetVernieuwd('oud'), 'zonder sleutel niet vernieuwen bij het inloggen');
        $this->assertTrue(Wachtwoord::klopt('Oud', 'oud'), 'inloggen met een wachtwoord in tekst kan nog tot de migratie heeft gedraaid');
    }

    public function testEenOmgezetOudWachtwoordBlijftHoofdletterongevoeligTotDeVolgendeLogin(): void
    {
        $this->assertTrue(Wachtwoord::isPlatteTekst('Welkom01'));
        $opgeslagen = Wachtwoord::uitPlatteTekst('Welkom01');
        $this->assertTrue(str_starts_with($opgeslagen, 'k1$'));
        $this->assertStringNotContainsString('elkom', $opgeslagen);
        $this->assertTrue(Wachtwoord::klopt('welkom01', $opgeslagen));
        $this->assertTrue(Wachtwoord::klopt('WELKOM01', $opgeslagen));
        $this->assertFalse(Wachtwoord::klopt('welkom02', $opgeslagen));
        $this->assertFalse(Wachtwoord::isPlatteTekst($opgeslagen), 'een tweede run van de migratie zet hem niet nog eens om');
        $this->assertTrue(Wachtwoord::moetVernieuwd($opgeslagen));
    }

    public function testTekstEnEenHashZonderSleutelWordenNaEenGoedeLoginVernieuwd(): void
    {
        $this->assertTrue(Wachtwoord::klopt('admin', 'Admin'), 'tekst: hoofdletterongevoelig zoals het was');
        $this->assertTrue(Wachtwoord::moetVernieuwd('Admin'));
        $kaal = password_hash('Tijdelijk1', PASSWORD_DEFAULT);
        $this->assertFalse(Wachtwoord::isPlatteTekst($kaal));
        $this->assertTrue(Wachtwoord::klopt('Tijdelijk1', $kaal), 'het oude "wachtwoord resetten" bewaarde een hash zonder sleutel');
        $this->assertFalse(Wachtwoord::klopt($kaal, $kaal), 'de hash zelf is geen wachtwoord');
        $this->assertTrue(Wachtwoord::moetVernieuwd($kaal));
    }

    public function testEenLeegWachtwoordKloptNooit(): void
    {
        foreach ([null, '', '0'] as $opgeslagen) {
            $this->assertFalse(Wachtwoord::klopt('', $opgeslagen), var_export($opgeslagen, true));
        }
        $this->assertFalse(Wachtwoord::klopt('x', null));
        $this->assertFalse(Wachtwoord::klopt('x', ''));
        $this->assertFalse(Wachtwoord::isPlatteTekst(null));
        $this->assertFalse(Wachtwoord::isPlatteTekst(''));
        $this->assertTrue(Wachtwoord::klopt('0', '0'), '"0" is gewoon een wachtwoord');
    }

    public function testSleutelEnTijdelijkWachtwoordZijnWillekeurig(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', Wachtwoord::nieuweSleutel());
        $this->assertNotEquals(Wachtwoord::nieuweSleutel(), Wachtwoord::nieuweSleutel());
        $tijdelijk = Wachtwoord::tijdelijk();
        $this->assertMatchesRegularExpression('/^[a-km-zA-HJ-NP-Z2-9]{12}$/', $tijdelijk);
        $this->assertNotEquals($tijdelijk, Wachtwoord::tijdelijk());
    }

    public function testElkePlekMetEenWachtwoordGebruiktDeEneKlasse(): void
    {
        $login = $this->bron('login.php');
        $this->assertStringContainsString('Wachtwoord::klopt($strWachtwoord', $login);
        $this->assertStringContainsString('Wachtwoord::moetVernieuwd(', $login);
        $this->assertStringNotContainsString("strtolower(\$rs->fields['userPassword'])", $login);
        $this->assertStringNotContainsString("'Admin', 'Administrator', 'Admin'", $login, 'geen account met een bekend wachtwoord');
        $this->assertStringNotContainsString("== 'admin'", $login, 'de naam admin slaat de IP-controle niet over');
        $this->assertStringNotContainsString("'Wachtwoord : '", $login, 'een wachtwoord wordt nooit gemaild');
        $this->assertStringNotContainsString('mt_rand', $login, 'de sessie-GUID komt uit random_bytes');

        $wijzig = $this->bron('api/change-password.php');
        $this->assertStringContainsString('Wachtwoord::klopt((string) $oldPwd', $wijzig);
        $this->assertStringContainsString('Wachtwoord::maak((string) $newPwd)', $wijzig);
        $this->assertStringNotContainsString('UPPER(userPassword)', $wijzig);

        $acties = $this->bron('api/user_actions.php');
        $this->assertStringContainsString('\\Cma\\Wachtwoord::maak($tempPassword)', $acties);
        $this->assertStringNotContainsString('function generateTempPassword', $acties);
        $this->assertStringNotContainsString('mt_rand', $acties);

        $api = $this->bron('form_api.php');
        $this->assertStringContainsString("\$data['userPassword'] = \\Cma\\Wachtwoord::maak((string) \$data['userPassword']);", $api);
        $this->assertStringNotContainsString('function ensureMinimumUserLevels', $api, 'geen cmaadmin/cmadev met een voorspelbaar wachtwoord');
        $this->assertStringContainsString('Deze gebruiker is de laatste administrator', $api);

        foreach (['sso_callback.php', 'classes/Services/LoginCodeService.php'] as $pad) {
            $this->assertStringContainsString('Str::guid()', $this->bron($pad), $pad);
        }
    }

    public function testDeMigratieIsGeregistreerdEnSchrijftDeSleutelNietOver(): void
    {
        $reg = json_decode($this->bron('config/migrations.json'), true);
        $scripts = [];
        foreach ($reg['migrations'] as $m) {
            foreach ($m['changes'] ?? [] as $c) {
                $scripts[] = $c['script'] ?? '';
            }
        }
        $this->assertContains('migrations/9.31.0_wachtwoorden_hashen.php', $scripts);
        $mig = $this->bron('migrations/9.31.0_wachtwoorden_hashen.php');
        $this->assertStringContainsString('if (Wachtwoord::sleutel() === \'\')', $mig);
        $this->assertStringContainsString('EnvFile::withKey(', $mig);
        $this->assertStringContainsString('Wachtwoord::isPlatteTekst(', $mig);
    }
}
