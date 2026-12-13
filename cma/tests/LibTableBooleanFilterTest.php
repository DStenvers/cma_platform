<?php
/**
 * lib-table: een ja/nee-kolom filtert met Alles / Ja / Nee in een lib-radio-group. Statische controle op de bron; het gedrag
 * wordt in een browser getest door de site die het platform gebruikt.
 *
 * Run with: php cma/tests/TestRunner.php LibTableBooleanFilterTest
 */

require_once __DIR__ . '/TestRunner.php';

class LibTableBooleanFilterTest extends TestCase
{
    private function lees(string $pad): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/' . $pad));
    }

    public function testJaNeeKolomKrijgtEenRadiogroep(): void
    {
        $js = $this->lees('library/webcomponents/lib-table.js');
        $this->assertStringContainsString("radio.setAttribute('options', ':Alles|Ja:✓|Nee:✗');", $js);
        // De radiogroep komt uit het gedeelde kolommenu (LibTable.kolomMenu, soort 'janee'); gedrag: cma/tests/js/kolommenu.test.js.
        $this->assertStringContainsString("isBooleanColumn ? 'janee'", $js);
        $this->assertStringContainsString("} else if (o.soort === 'janee') {", $js);
        $this->assertStringContainsString("'lib-timepicker', 'lib-radio-group'", $js);
    }

    public function testFilterTeltMeeEnWordtBewaardEnGewist(): void
    {
        $js = $this->lees('library/webcomponents/lib-table.js');
        $this->assertStringContainsString("state[field] = { t: 'b', v: bv };", $js);
        $this->assertStringContainsString("this._setBooleanFilterValue(menu, '');", $js);
        $this->assertStringContainsString("if (menu.isBooleanColumn) return this._booleanFilterValue(menu) !== '';", $js);
    }
}
