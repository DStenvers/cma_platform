<?php
/**
 * cma_vooraf_script() (bootstrap.inc): het script dat form.php vóór de scriptbundel zet, zodat het record- en deelformulierverzoek van een
 * zijpaneel of popup ~40 ms eerder beginnen. De URL's moeten precies die van form-controller.js zijn (loadRecord, _subformsVooraf), anders
 * neemt cmaNeemVooraf() ze niet over en gaat er een verzoek extra.
 *
 *   php cma/tests/TestRunner.php VoorafScriptTest
 */
require_once __DIR__ . '/TestRunner.php';

class VoorafScriptTest extends TestCase
{
    private function script(string $form, string $id, int $tabs): string
    {
        if (!function_exists('cma_vooraf_script')) {
            $bron = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
            $this->assertTrue((bool) preg_match('/function cma_vooraf_script\(.*?\n}\n/s', str_replace("\r\n", "\n", $bron), $m), 'functie gevonden');
            eval($m[0]);
        }
        return cma_vooraf_script($form, $id, $tabs);
    }

    public function testDezelfdeUrlsAlsDeController(): void
    {
        $s = $this->script('opleidingen_deelnemers', '7', 14);
        $this->assertStringContainsString('var f="opleidingen_deelnemers",r="7",n=14;', $s);
        $this->assertStringContainsString("q='form='+encodeURIComponent(f)", $s, 'zoals getFormParam()');
        $this->assertStringContainsString("var id=isNaN(r)?r:parseInt(r,10)", $s, 'zoals directRecordId in de controller');
        $this->assertStringContainsString("haal('/cma/form_api.php?action=record&'+q+'&id='+id);", $s);
        $this->assertStringContainsString("for(var k=1;k<n;k++)i.push(k);haal('/cma/form_api.php?action=subforms&'+q+'&ParentID='+id+'&indices='+i.join(','));", $s, 'deelformulieren 1..n-1, zoals _subformsVooraf');
    }

    public function testAlleenInEenZijpaneelOfPopup(): void
    {
        $s = $this->script('f', '1', 2);
        $this->assertStringContainsString("var paneel=w.opener||(w.self!==w.top&&!(w.frameElement&&w.frameElement.id==='frmContent'));", $s, 'niet in het inhoudsframe van de shell');
        $this->assertStringContainsString('if(!paneel||!w.fetch)return;', $s);
    }

    public function testVreemdeTekensKunnenHetScriptNietBreken(): void
    {
        $s = $this->script('a</script><b>"\'', '{1}</script>', 0);
        $this->assertSame(1, substr_count(strtolower($s), '</script>'), 'alleen de eigen sluittag');
        $this->assertStringContainsString('\u003C\/script\u003E', $s, 'JSON_HEX_TAG');
    }
}
