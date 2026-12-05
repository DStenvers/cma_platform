<?php
/**
 * lib-table: bij hover over een sorteerknop of de oogknop in het filtermenu staat er één rand, geen omtreklijn erbij
 * (die gaf een dubbele lijn met een bultje boven de oogknop). Statische controle; het beeld test de site in een browser.
 *
 * Run with: php cma/tests/TestRunner.php LibTableOogHoverTest
 */

require_once __DIR__ . '/TestRunner.php';

class LibTableOogHoverTest extends TestCase
{
    public function testHoverTekentGeenOmtreklijn(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/library/webcomponents/lib-table.css');
        preg_match_all('/dropdown-filter-sort span:hover\s*\{[^}]*\}/', $css, $m);
        $this->assertTrue(count($m[0]) >= 1);
        $this->assertStringNotContainsString('outline', implode("\n", $m[0]));
    }
}
