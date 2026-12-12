<?php
/**
 * CmaHtmlHeaderNaVroegeUitvoerTest.php — cma_html_header() na een vroeg weggeschreven bezig-melding.
 *
 * tools_clearcache schrijft eerst een "even geduld"-melding weg en sluit daarvoor elke output-buffer; daarna roept
 * de pagina cma_html_header() aan. Die zette onvoorwaardelijk header('Content-Type: …'), en met de headers al
 * verstuurd gaf dat "Cannot modify header information - headers already sent": in debugmodus een foutvenster over
 * de hele tool. De header mag alleen gezet worden zolang dat nog kan.
 *
 *   php tests/TestRunner.php CmaHtmlHeaderNaVroegeUitvoerTest
 */

require_once __DIR__ . '/TestRunner.php';

class CmaHtmlHeaderNaVroegeUitvoerTest extends TestCase
{
    private function functieBron(): string
    {
        $bron = (string) file_get_contents(__DIR__ . '/../bootstrap.inc');
        $begin = strpos($bron, 'function cma_html_header(');
        $this->assertTrue($begin !== false, 'cma_html_header() niet gevonden in bootstrap.inc');
        $eind = strpos($bron, "\nfunction ", $begin + 20);
        return substr($bron, $begin, ($eind === false ? strlen($bron) : $eind) - $begin);
    }

    public function testDeContentTypeAlleenZolangDeHeadersNietVerstuurdZijn(): void
    {
        $bron = $this->functieBron();
        $this->assertTrue(
            (bool) preg_match('/if \(!headers_sent\(\)\) \{\s*header\(\'Content-Type: text\/html;charset=\'/', $bron),
            'header(Content-Type) in cma_html_header() staat niet onder if (!headers_sent())'
        );
        // Geen tweede, onbeschermde aanroep
        $this->assertEquals(1, substr_count($bron, "header('Content-Type: text/html"), 'precies één Content-Type-header');
    }

    public function testDeCacheToolSchrijftNogSteedsVroegWeg(): void
    {
        // Zolang de cache-tool vroeg uitvoer geeft, is de bescherming hierboven nodig
        $tool = (string) file_get_contents(__DIR__ . '/../tools/tools_clearcache.php');
        $flush = strpos($tool, '@ob_end_flush()');
        $kop = strpos($tool, 'cma_html_header(');
        $this->assertTrue($flush !== false && $kop !== false && $flush < $kop, 'de cache-tool flusht vóór cma_html_header()');
    }
}
