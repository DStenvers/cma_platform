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
}
