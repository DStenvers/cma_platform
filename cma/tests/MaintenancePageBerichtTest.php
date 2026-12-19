<?php
/**
 * Het onderhoudsscherm: regeleinden in het bericht komen op het scherm (nieuwe regel of letterlijke <br>), de rest wordt geëscaped,
 * en er is geen "Vernieuwen"-knop meer maar een korte regel (de pagina ververst zichzelf elke 60 seconden).
 */
require_once __DIR__ . '/TestRunner.php';

class MaintenancePageBerichtTest extends TestCase
{
    private function render(string $bericht, bool $retry = true): string
    {
        $cmaMaintPreview = true;
        $cmaMaintPreviewRetry = $retry;
        $message = $bericht;
        ob_start();
        include dirname(__DIR__) . '/maintenance_page.inc';
        return (string) ob_get_clean();
    }

    public function testTelefoonKleinereLetters(): void
    {
        // Op een telefoon vulde de melding het hele scherm: kleinere letters onder 30rem, en de telefoon vergroot de tekst niet zelf.
        $html = $this->render('Even geduld');
        $this->assertStringContainsString('text-size-adjust: 100%', $html);
        $this->assertSame(1, preg_match('~@media \(max-width: 30rem\) \{(.*?)\n  \}~s', $html, $m));
        $this->assertStringContainsString('h1 { font-size: 1.1rem; }', $m[1]);
        $this->assertStringContainsString('.wacht { font-size: .8rem; }', $m[1]);
        $this->assertStringContainsString('font-size: .82rem', $m[1]);
    }

    public function testNieuweRegelWordtEenRegelafbreking(): void
    {
        $html = $this->render("Wij zijn druk bezig om\nmijn•RINO nog beter te maken.");
        $this->assertStringContainsString("Wij zijn druk bezig om<br>\nmijn•RINO nog beter te maken.", $html);
    }

    public function testLetterlijkeBrBlijftEenRegelafbreking(): void
    {
        $html = $this->render('Wij zijn druk bezig om<br>mijn•RINO nog beter te maken.');
        $this->assertStringContainsString('<h1>Wij zijn druk bezig om<br>' . "\n" . 'mijn•RINO nog beter te maken.</h1>', $html);
        $this->assertStringNotContainsString('&lt;br', $html);
    }

    public function testOverigeHtmlWordtGeescaped(): void
    {
        $html = $this->render('Hallo <script>alert(1)</script> <b>vet</b>');
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testGeenVernieuwKnopMaarEenKorteRegel(): void
    {
        $html = $this->render('Bericht');
        $this->assertStringNotContainsString('Vernieuwen', $html);
        $this->assertStringNotContainsString('location.reload', $html);
        $this->assertStringContainsString('Deze pagina ververst vanzelf als de site weer online is.', $html);
    }

    public function testGeenProbeerRegelEnGeenBullet(): void
    {
        foreach ([true, false] as $retry) {
            $html = $this->render('Bericht', $retry);
            $this->assertStringNotContainsString('Probeer het over een paar minuten opnieuw', $html, 'retry ' . var_export($retry, true));
            $this->assertStringNotContainsString('<i></i>', $html, 'geen pulserende bullet voor de regel');
            $this->assertStringContainsString('<div class="wacht"><span>Deze pagina ververst vanzelf als de site weer online is.</span></div>', $html);
        }
    }

    public function testRetryBepaaltDeTekstBovenHetContactadres(): void
    {
        // De regel staat alleen op de pagina als er een contactadres is ingesteld (in een kale testomgeving niet): de keuze zelf staat daarom in
        // de bron, en de pagina geeft de variabele door aan die regel.
        $bron = (string) file_get_contents(dirname(__DIR__) . '/maintenance_page.inc');
        $this->assertStringContainsString("\$cmaMaintRetry ? 'Zie je deze melding langer dan 10 minuten?' : 'Vragen?'", $bron);
        $this->assertStringContainsString('if ($cmaMaintPreview && isset($cmaMaintPreviewRetry)) {', $bron, 'het voorbeeld in de CMA kan retry meegeven');
        $this->assertStringNotContainsString('Probeer het over een paar minuten opnieuw', $this->render('Bericht', true));
    }

    public function testPaginaVerverstZichzelfBuitenHetVoorbeeld(): void
    {
        $cmaMaintPreview = false;
        $this->assertTrue(strpos((string) file_get_contents(dirname(__DIR__) . '/maintenance_page.inc'), 'http-equiv="refresh" content="60"') !== false);
    }
}
