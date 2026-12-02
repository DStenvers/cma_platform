<?php
/**
 * De 404-pagina (cma/notfound_page.inc) in een venster met een opener: "terug naar start" blijft staan en er komt een
 * knop "Sluit venster" NAAST. Eerder verving die knop de terug-link, waarna een werkvenster (window.open) niet meer naar
 * het dashboard kon (testplan REC-02 van mijnRINO).
 *
 * Run with: php cma/tests/TestRunner.php NotFoundPageOpenerTest
 */

require_once __DIR__ . '/TestRunner.php';

class NotFoundPageOpenerTest extends TestCase
{
    private function bron(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/notfound_page.inc');
    }

    public function testTerugLinkWordtNietVervangen(): void
    {
        $this->assertStringNotContainsString("nfKnop.textContent = 'Sluit venster'", $this->bron(), 'de terug-link mag niet worden overschreven');
        $this->assertStringNotContainsString("nfKnop.setAttribute('href', 'javascript:void(0)')", $this->bron(), 'het adres van de terug-link mag niet worden overschreven');
    }

    public function testSluitKnopKomtNaastDeTerugLink(): void
    {
        $bron = $this->bron();
        $this->assertStringContainsString("document.createElement('a')", $bron, 'er wordt een aparte knop gemaakt');
        $this->assertStringContainsString("'Sluit venster'", $bron);
        $this->assertStringContainsString('nfKnop.parentNode.appendChild(nfSluit)', $bron, 'de sluitknop komt naast de terug-link');
        $this->assertStringContainsString('window.opener && !window.opener.closed', $bron, 'alleen met een open opener');
    }
}
