<?php
/**
 * Report designer, dialoog "Rapport laden": zoekveld in de titelbalk (slot "header" van lib-dialog) dat de lijst filtert tijdens het typen.
 *
 * Run with: php cma/tests/TestRunner.php ReportLadenZoekenTest
 */

require_once __DIR__ . '/TestRunner.php';

class ReportLadenZoekenTest extends TestCase
{
    public function testDialoogHeeftEenHeaderSlotInDeTitelbalk(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/library/webcomponents/lib-dialog.js');
        $this->assertTrue(str_contains($js, '<slot name="header"></slot>'));
        $this->assertTrue(str_contains($js, "a, button, input, select, textarea')) return;"), 'slepen begint niet in een invoerveld');
    }

    public function testRapportLadenHeeftZoekveldDatDeLijstFiltert(): void
    {
        $php = (string) file_get_contents(dirname(__DIR__) . '/report-designer.php');
        $this->assertTrue(str_contains($php, 'slot="header" type="search" id="reportSearch"'));
        $this->assertTrue(str_contains($php, 'zoekveld.oninput = filterReportList;'));
        $this->assertTrue(str_contains($php, 'function filterReportList()'));
    }
}
