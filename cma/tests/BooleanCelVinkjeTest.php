<?php
/**
 * Alleen-lezen ja/nee-cellen in een lijst: vinkje voor ja, kruisje voor nee; de waarde voor filter en sortering blijft Ja/Nee.
 *
 * Run with: php cma/tests/TestRunner.php BooleanCelVinkjeTest
 */

require_once __DIR__ . '/TestRunner.php';

class BooleanCelVinkjeTest extends TestCase
{
    public function testAlleenLezenCelToontVinkjeEnKruisje(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/classes/Services/JsonFormService.php');
        $this->assertStringContainsString("lib-bool--ja", $src);
        $this->assertStringContainsString("'✓' : '✗'", $src);
        $this->assertStringContainsString("data-filter=\"' . (\$boolVal ? 'Ja' : 'Nee')", $src);
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/library/webcomponents/lib-table.css');
        $this->assertStringContainsString('.lib-bool--nee', $css);
    }

    public function testSchakelaarInLijstToontVinkjeEnKruisje(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/library/webcomponents/lib-table.css');
        $this->assertStringContainsString('lib-table lib-switch:not([slider]) .lib-switch--checked::before', $css);
        // Met het attribuut slider blijft het de schuifknop: elke regel van het vinkje slaat hem over
        $this->assertStringContainsString('lib-table lib-switch:not([slider]) .lib-switch__thumb,', $css);
        $this->assertSame(0, preg_match('/(lib-table|\.listtable) lib-switch \.lib-switch/', $css), 'een regel zonder :not([slider])');
        $this->assertStringContainsString('content: "\\2713"', $css);
        $this->assertStringContainsString('content: "\\2717"', $css);
    }

    public function testTekstCellenJaNeeWordenVinkjeEnKruisje(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/library/webcomponents/lib-table.js');
        $this->assertStringContainsString('_renderBooleanCells(tds)', $js);
        $this->assertStringContainsString("td.dataset.filter = value;", $js);
        $this->assertStringContainsString("mark.textContent = ja ? '\\u2713' : '\\u2717';", $js);
        // de export leest Ja/Nee, niet het teken
        $this->assertStringContainsString("if (cell.querySelector('.lib-bool'))", $js);
    }
}
