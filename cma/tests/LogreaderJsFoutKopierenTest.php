<?php
/**
 * Logbestanden lezen > JavaScript Errors: het detailvenster kopieert alles in één keer.
 *
 * Gevraagd: "bij de javascript error details graag alles in 1 keer kopieren, niet de losse velden". Het venster en de gekopieerde
 * tekst komen uit één lijst velden; de knop staat onderin. In de browser nagekeken (Playwright): geen knop per veld, het klembord
 * krijgt Datum/tijd, Foutmelding, Pagina, Bestand (zonder :0), Stack trace en Browser, en een toast.
 *
 * Run with: php cma/tests/TestRunner.php LogreaderJsFoutKopierenTest
 */

require_once __DIR__ . '/TestRunner.php';

class LogreaderJsFoutKopierenTest extends TestCase
{
    private function blok(): string
    {
        $src = (string) file_get_contents(__DIR__ . '/../tools/logreader.php');
        $start = strpos($src, '<lib-dialog id="jsErrorDetailDialog"');
        $eind = $start === false ? false : strpos($src, '</script>', $start);
        $this->assertTrue($start !== false && $eind !== false, 'het detailvenster van de JavaScript-fouten staat in logreader.php');
        return substr($src, (int) $start, (int) $eind - (int) $start);
    }

    public function testEenKnopVoorAlles(): void
    {
        $blok = $this->blok();
        $this->assertTrue(str_contains($blok, 'id="jsErrorKopieer"'), 'één kopieerknop onderin');
        $this->assertTrue(str_contains($blok, 'slot="footer"'));
        $this->assertFalse(str_contains($blok, 'log-detail-copy'), 'geen kopieerknop per veld');
        $this->assertFalse(str_contains($blok, 'logDetailWaarde('), 'geen veld met een eigen knop');
        $this->assertTrue(str_contains($blok, 'cmaCopyToClipboard(jsErrorTekst)'));
        $this->assertTrue(str_contains($blok, 'libToast.success('), 'zichtbare terugkoppeling');
        $this->assertTrue(str_contains($blok, 'libToast.error('), 'ook als het mislukt');
    }

    public function testVensterEnTekstUitDezelfdeLijst(): void
    {
        $blok = $this->blok();
        foreach (['Datum/tijd', 'Foutmelding', 'Pagina', 'Bestand', 'Stack trace', 'Browser'] as $veld) {
            $this->assertEquals(1, substr_count($blok, "['" . $veld . "'"), $veld . ' staat één keer in de lijst');
        }
        $this->assertTrue(str_contains($blok, "String(entry.line) !== '0'"), 'geen :0 achter het bestand zonder regelnummer');
    }
}
