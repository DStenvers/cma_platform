<?php
/**
 * Kolomkoppen van lib-table: een _ in de kolomnaam wordt in de zichtbare kop een spatie; de sleutel van de bewaarde filterstand (menu.caption) blijft de oorspronkelijke tekst.
 *
 * Run with: php cma/tests/TestRunner.php LibTableKopUnderscoreTest
 */

require_once __DIR__ . '/TestRunner.php';

class LibTableKopUnderscoreTest extends TestCase
{
    public function testKopToontSpatieInplaatsVanUnderscore(): void
    {
        foreach (['lib-table.js', 'lib-table.min.js'] as $pad) {
            $js = (string) file_get_contents(dirname(__DIR__, 2) . '/library/webcomponents/' . $pad);
            $this->assertTrue(str_contains($js, "replace(/_/g,\" \")") || str_contains($js, "replace(/_/g, ' ')"), $pad . ': _ wordt spatie in de kop');
            $this->assertTrue(str_contains($js, 'createTreeWalker'), $pad . ': alleen tekstknopen');
        }
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/library/webcomponents/lib-table.js');
        $this->assertStringContainsString("caption: th.textContent.replace(/\\s+/g, ' ').trim()", $js);
    }
}
