<?php
/**
 * Totalenrij van lib-table (<lib-table sum>): de bron, de gebouwde .min-bestanden, de PHP-klasse LibTable en de storybook. Het rekenen zelf
 * wordt in een browser getest door de site die het platform gebruikt.
 *
 * Run with: php tests/TestRunner.php LibTableSumTest
 */

require_once __DIR__ . '/TestRunner.php';

class LibTableSumTest extends TestCase
{
    private function lees(string $pad): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $pad);
    }

    public function testJsHeeftTotalenrijDieMetHetFilterMeerekent(): void
    {
        $js = $this->lees('library/webcomponents/lib-table.js');
        $this->assertStringContainsString('_updateSumRow()', $js);
        $this->assertMatchesRegularExpression("/return \\['sum', 'data-sum'[,\\]]/", $js, 'sum en data-sum worden gevolgd');
        $this->assertTrue(strpos($js, "this._updateSumRow();\n        const totalCells") !== false || strpos($js, "this._updateSumRow();\r\n        const totalCells") !== false);
    }

    public function testGebouwdeBestandenZijnBij(): void
    {
        $this->assertStringContainsString('lt-sum-row', $this->lees('library/webcomponents/lib-table.min.js'));
        $this->assertStringContainsString('lt-sum-row', $this->lees('library/webcomponents/lib-table.min.css'));
    }

    public function testPhpKlasseEnStorybook(): void
    {
        $php = $this->lees('library/classes/class_table.inc');
        $this->assertStringContainsString("(\$this->TableSum ? ' sum' : '')", $php);
        $this->assertStringContainsString('_sumAttrib($x)', $php);
        $this->assertStringContainsString('id="lib-table-sum"', $this->lees('cma/tools/storybook.php'));
    }
}
