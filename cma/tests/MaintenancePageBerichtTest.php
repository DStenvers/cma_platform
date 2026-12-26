<?php
/**
 * Het onderhoudsscherm: regeleinden in het bericht komen op het scherm (nieuwe regel of letterlijke <br>), de rest wordt geëscaped,
 * en er is geen "Vernieuwen"-knop meer maar een korte regel (de pagina ververst zichzelf elke 60 seconden). De wachter bij onderhoud
 * (error-handler.js) herkent de pagina aan <meta name="onderhoud">, en blank.php?onderhoudsvlag=1 geeft 503 zolang de vlag er staat.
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

    /** De pagina zoals de poort hem toont (geen voorbeeld in de beheertool). */
    private function renderEcht(): string
    {
        $cmaMaintPreview = false;
        $message = '';
        ob_start();
        include dirname(__DIR__) . '/maintenance_page.inc';
        return (string) ob_get_clean();
    }

    public function testDeWachterHerkentDePaginaMaarNietHetVoorbeeld(): void
    {
        // De wachter bij onderhoud (library/assets/js/error-handler.js) herkent de pagina in een verborgen iframe aan deze meta. Het voorbeeld
        // in de beheertool heeft hem niet: anders gaf een verborgen voorbeeld de melding "De website wordt bijgewerkt".
        $this->assertStringContainsString('<meta name="onderhoud" content="update">', $this->renderEcht());
        $this->assertStringNotContainsString('name="onderhoud"', $this->render('Bericht'));
    }

    public function testBlankGeeft503ZolangDeVlagErStaat(): void
    {
        // De wachter vraagt /cma/blank.php?onderhoudsvlag=1 op. De poort laat /cma/ door bij een vlag die een beheerder zelf aanzette;
        // blank.php kijkt dan zelf naar de vlag, vóór de bootstrap. Hier echt uitgevoerd, in een eigen map met cma/blank.php en de vlag.
        $map = sys_get_temp_dir() . '/blank_vlag_' . getmypid();
        @mkdir($map . '/cma', 0777, true);
        copy(dirname(__DIR__) . '/blank.php', $map . '/cma/blank.php');
        // Een eigen startbestand in plaats van php -r: op Windows maakt escapeshellarg() van elk " een spatie, en dan was de code stuk.
        file_put_contents($map . '/draai.php', '<?php parse_str($argv[1], $_GET);'
            . ' register_shutdown_function(function () { echo "|status=" . var_export(http_response_code(), true); });'
            . ' include ' . var_export($map . '/cma/blank.php', true) . ';');
        $draai = static function (string $query) use ($map): string {
            return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d log_errors=0 ' . escapeshellarg($map . '/draai.php')
                . ' ' . escapeshellarg($query) . ' 2>&1');
        };
        try {
            file_put_contents($map . '/maintenance.flag', '{"manual":true}');
            $this->assertSame('|status=503', trim($draai('onderhoudsvlag=1&t=1')), 'vlag: 503, en verder niets');
            $this->assertStringNotContainsString('|status=503', $draai('onderhoud=1'), 'zonder onderhoudsvlag gewoon de lege pagina (hier: de bootstrap)');
            unlink($map . '/maintenance.flag');
            $this->assertStringNotContainsString('|status=503', $draai('onderhoudsvlag=1'), 'geen vlag: geen 503');
        } finally {
            @unlink($map . '/maintenance.flag');
            @unlink($map . '/cma/blank.php');
            @unlink($map . '/draai.php');
            @rmdir($map . '/cma');
            @rmdir($map);
        }
    }
}
