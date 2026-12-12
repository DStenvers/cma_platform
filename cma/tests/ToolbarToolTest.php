<?php
/**
 * ToolbarToolTest — de werkbalk van een toolpagina (ToolbarHelper::tool()) heeft titel, beschrijving, de acties van de
 * pagina en rechts eventueel een keuze en de helpknop, maar geen Print en geen datum: een tool is een werkscherm, geen
 * rapport. Elke tool in cma/tools gebruikt tool(), niet report() (die blijft voor rapporten, met Print en datum).
 *
 *   php cma/tests/TestRunner.php ToolbarToolTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/ToolbarHelper.php';

use Cma\ToolbarHelper;

class ToolbarToolTest extends TestCase
{
    private function bron(): string
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/classes/ToolbarHelper.php');
        $start = strpos($bron, 'public static function tool(');
        $this->assertTrue($start !== false, 'ToolbarHelper::tool() ontbreekt');
        $eind = strpos($bron, 'public static function report(', $start);
        return substr($bron, $start, $eind - $start);
    }

    public function testToolZonderPrintEnZonderDatum(): void
    {
        $body = $this->bron();
        $this->assertStringNotContainsString('printButton', $body, 'geen Print op een toolpagina');
        $this->assertStringNotContainsString('longDateTime', $body, 'geen datum op een toolpagina');
        $this->assertStringNotContainsString('date(', $body, 'geen tijdstempel op een toolpagina');
    }

    public function testToolToontTitelBeschrijvingActiesRechtsEnHelp(): void
    {
        $body = $this->bron();
        foreach (['self::title($title)', 'self::status($subtitle)', 'echo $actionsHtml', 'self::startRight()',
                  'echo $rightHtml', 'self::helpButton($helpDialogId)', 'self::end(true)'] as $stuk) {
            $this->assertStringContainsString($stuk, $body, $stuk);
        }
        // De acties staan vóór startRight(), de keuze rechts erna
        $this->assertTrue(strpos($body, 'echo $actionsHtml') < strpos($body, 'self::startRight()'));
        $this->assertTrue(strpos($body, 'self::startRight()') < strpos($body, 'echo $rightHtml'));
    }

    public function testElkeToolGebruiktToolNietReport(): void
    {
        $fout = [];
        foreach (glob(dirname(__DIR__) . '/tools/*.php') as $bestand) {
            $naam = basename($bestand);
            // documentation.php en storybook.php tonen report() als voorbeeld voor rapporten
            if (in_array($naam, ['documentation.php', 'storybook.php'], true)) {
                continue;
            }
            if (strpos((string) file_get_contents($bestand), 'ToolbarHelper::report(') !== false) {
                $fout[] = $naam;
            }
        }
        $this->assertSame([], $fout, 'toolpagina met report() (Print en datum): gebruik ToolbarHelper::tool()');
    }

    public function testRapportHoudtPrintEnDatum(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/reportdetails.php');
        $this->assertStringContainsString('ToolbarHelper::report(', $bron, 'een rapport blijft report() gebruiken');
    }
}
