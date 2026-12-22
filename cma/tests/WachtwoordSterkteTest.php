<?php
/**
 * WachtwoordSterkteTest — de server-kant van lib-password-strength: App\Library\WachtwoordSterkte geeft dezelfde sterkte als de
 * component in de browser (de voorbeelden in fixtures/wachtwoordsterkte.json, die ook lib-password-strength.test.js narekent),
 * en elke plek in de CMA waar een nieuw wachtwoord bewaard wordt, controleert het minimum (instelling password_min_strength).
 *
 *   php cma/tests/TestRunner.php WachtwoordSterkteTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__, 2) . '/src/helpers/WachtwoordSterkte.php';

use App\Library\WachtwoordSterkte;

class WachtwoordSterkteTest extends TestCase
{
    private function voorbeelden(): array
    {
        $json = json_decode((string) file_get_contents(__DIR__ . '/fixtures/wachtwoordsterkte.json'), true);
        return $json['voorbeelden'] ?? [];
    }

    public function testSterkteVanDeVoorbeeldenGelijkAanDeComponent(): void
    {
        $voorbeelden = $this->voorbeelden();
        $this->assertTrue(count($voorbeelden) > 15, 'de voorbeelden ontbreken');
        foreach ($voorbeelden as [$wachtwoord, $verwacht]) {
            $this->assertEquals($verwacht, WachtwoordSterkte::niveau($wachtwoord), 'sterkte van "' . $wachtwoord . '"');
        }
    }

    public function testEenTekenHaaltMatigNiet(): void
    {
        $this->assertFalse(WachtwoordSterkte::haalt('a', 'medium'));
        $this->assertFalse(WachtwoordSterkte::haalt('', 'medium'));
        $this->assertTrue(WachtwoordSterkte::haalt('kat8hond', 'medium'));
        $this->assertFalse(WachtwoordSterkte::haalt('kat8hond', 'strong'));
        $this->assertTrue(WachtwoordSterkte::haalt('a', 'weak'), 'zwak = geen eis');
    }

    public function testOnbekendMinimumTeltAlsMatig(): void
    {
        $this->assertEquals('medium', WachtwoordSterkte::minimum('onzin'));
        $this->assertEquals('medium', WachtwoordSterkte::minimum(''));
        $this->assertEquals('strong', WachtwoordSterkte::minimum('strong'));
    }

    public function testMeldingNoemtHetMinimum(): void
    {
        $this->assertStringContainsString('minimaal matig', WachtwoordSterkte::melding('medium'));
        $this->assertStringContainsString('minimaal sterk', WachtwoordSterkte::melding('strong'));
    }

    public function testEenTijdelijkWachtwoordVanDeCmaHaaltMatig(): void
    {
        require_once dirname(__DIR__) . '/classes/Wachtwoord.php';
        for ($i = 0; $i < 50; $i++) {
            $tijdelijk = \Cma\Wachtwoord::tijdelijk();
            // 12 tekens uit kleine letters, hoofdletters en cijfers (Wachtwoord::tijdelijk, Wachtwoord resetten): de gebruiker kan ermee inloggen.
            $this->assertTrue(WachtwoordSterkte::haalt($tijdelijk, 'medium'), 'tijdelijk wachtwoord haalt matig niet');
        }
    }

    public function testInstellingBestaatMetStandaardMatig(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__, 2) . '/src/helpers/Settings.php');
        $this->assertStringContainsString("'password_min_strength' => ['env' => 'PASSWORD_MIN_STRENGTH', 'type' => 'select', 'default' => 'medium'", $bron);
    }

    public function testElkePlekDieEenNieuwWachtwoordBewaartControleertHetMinimum(): void
    {
        $cma = dirname(__DIR__);
        $this->assertStringContainsString('WachtwoordSterkte::haalt($newPwd)', (string) file_get_contents($cma . '/api/change-password.php'));
        $this->assertStringContainsString("WachtwoordSterkte::haalt((string) \$data['userPassword'])", (string) file_get_contents($cma . '/form_api.php'));
        // De schermen tonen de component met het minimum van de instelling.
        $this->assertStringContainsString('<lib-password-strength for="newPwd" min="<?= htmlspecialchars(\App\Library\WachtwoordSterkte::minimum()) ?>">', (string) file_get_contents($cma . '/password.php'));
        $this->assertStringContainsString('data-wachtwoord-min="<?= htmlspecialchars(\App\Library\WachtwoordSterkte::minimum()) ?>"', (string) file_get_contents($cma . '/main.php'));
        $mainJs = (string) file_get_contents($cma . '/assets/js/main.js');
        $this->assertStringContainsString('if (sterkte && sterkte.melding) {', $mainJs);
        $this->assertStringContainsString('if (sterkte && sterkte.melding) {', (string) file_get_contents($cma . '/password.php'));
        $this->assertStringContainsString('<lib-password-strength for="newPassword"></lib-password-strength>', $mainJs);
        $this->assertStringContainsString("sterkte.setAttribute('min', menu.dataset.wachtwoordMin)", $mainJs);
        // De component zit in de bundel van de CMA.
        $this->assertStringContainsString("'../library/webcomponents/lib-password-strength.js',", (string) file_get_contents($cma . '/bootstrap.inc'));
    }

    public function testHetGebruikersformulierToontDeSterkteAlleenBijHetWachtwoordVanDeGebruiker(): void
    {
        $html = \Cma\FormRenderer::renderPasswordBox('userPassword', ['maxLength' => 32, 'caption' => 'Wachtwoord']);
        $this->assertStringContainsString('<lib-password-strength min="medium"></lib-password-strength>', $html);
        $this->assertStringContainsString('autocomplete="new-password"', $html, 'niet het wachtwoord van de beheerder invullen');
        // Na het veld (zonder for neemt de component het veld vlak ervoor).
        $this->assertTrue(strpos($html, '<input type="password" name="userPassword"') < strpos($html, '<lib-password-strength'));
        // Een ander wachtwoordveld (de sleutel van een koppeling) en een alleen-lezen veld niet.
        $this->assertStringNotContainsString('lib-password-strength', \Cma\FormRenderer::renderPasswordBox('smtpPassword', ['maxLength' => 32]));
        $this->assertStringNotContainsString('lib-password-strength', \Cma\FormRenderer::renderPasswordBox('userPassword', ['maxLength' => 32, 'readonly' => true]));
    }

    public function testBekendeWoordenTellenNietMeeOokMetCijfersErachter(): void
    {
        foreach (['Wachtwoord2026!', '123Welkom!!', 'Qwerty1234'] as $w) {
            $this->assertEquals('weak', WachtwoordSterkte::niveau($w), $w);
        }
        // Een bekend woord in een langere zin is wel goed.
        $this->assertEquals('very-strong', WachtwoordSterkte::niveau('mijn wachtwoord is lang'));
    }
}
