<?php
/**
 * Exports starten direct een download: de rapportage opent geen popupvenster meer (onzichtbare link naar de bijlage-URL) en
 * zowel de rapportage als de tabel-export melden meteen "Download gestart".
 *
 * Run with: php cma/tests/TestRunner.php ExportDirecteDownloadTest
 */

require_once __DIR__ . '/TestRunner.php';

class ExportDirecteDownloadTest extends TestCase
{
    public function testRapportageOpentGeenPopupMeer(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/reportdetails.php');
        $this->assertStringContainsString('function rapportDownload(sUrl, sNaam)', $src);
        $this->assertStringNotContainsString('window.open(sUrl, "export"', $src);
        $this->assertStringNotContainsString('window.open (sUrl, "export"', $src);
        foreach (['"&export=excel"', '"&export=excel&type=CSV"', '"&export=word"'] as $param) {
            $this->assertStringContainsString('rapportDownload(window.location + ' . $param, $src);
        }
    }

    public function testTabelExportMeldtDeDownload(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/library/webcomponents/lib-table.js');
        $this->assertStringContainsString("window.libToast.success('Download gestart: '", $js);
    }

    public function testParameterformulierHeeftKnoppenInPlaatsVanKeuzerondjes(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/reportdetails.php');
        $this->assertStringNotContainsString('<input type=radio', $src);
        $this->assertStringContainsString('name="export" value="' . "'" . ' . $waarde', $src);
        $this->assertStringContainsString("'word' => ['Word', 'rapport.doc']", $src);
    }
}
