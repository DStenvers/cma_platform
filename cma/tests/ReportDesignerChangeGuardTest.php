<?php
/**
 * ReportDesignerChangeGuardTest — de rapportontwerper luistert op de 'change' van zijn configuratiecomponenten (velden, parameters, sorteren,
 * groeperen). lib-combo (de veldkeuze erin) stuurt een BUBBLING change met detail {value, selectedOptions}: een luisteraar die blind
 * e.detail.sorting leest, maakt state.sorting ongedefinieerd zodra de gebruiker een veld kiest. Elke luisteraar moet daarom eerst controleren of
 * de gebeurtenis van de component zelf komt (zijn eigen detail-sleutel heeft).
 *
 * Run with: php cma/tests/TestRunner.php ReportDesignerChangeGuardTest
 */

require_once __DIR__ . '/TestRunner.php';

class ReportDesignerChangeGuardTest extends TestCase
{
    /** @return array<string,array{0:string,1:string}> component => [luisteraar-aanhef, detailsleutel] */
    private function luisteraars(): array
    {
        return [
            'fieldConfigComponent' => ["elements.fieldConfigComponent.addEventListener('change'", 'fields'],
            'paramConfigComponent' => ["elements.paramConfigComponent.addEventListener('change'", 'parameters'],
            'sortConfigComponent' => ["elements.sortConfigComponent.addEventListener('change'", 'sorting'],
            'groupConfigComponent' => ["elements.groupConfigComponent.addEventListener('change'", 'grouping'],
        ];
    }

    public function testElkeConfigLuisteraarNegeertEenBubblingChangeZonderEigenDetail(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/report-designer.php');
        foreach ($this->luisteraars() as $naam => [$aanhef, $sleutel]) {
            $i = strpos($src, $aanhef);
            $this->assertTrue($i !== false, "$naam: luisteraar gevonden");
            $blok = substr($src, (int) $i, 700);
            $this->assertTrue(
                (bool) preg_match('/if \(!e\.detail \|\| !e\.detail\.' . $sleutel . '\) return;/', $blok),
                "$naam: negeert een change zonder detail.$sleutel (een lib-combo in de component stuurt er een met detail {value, selectedOptions})"
            );
        }
    }
    /**
     * 1.59.192: een SQL-rapport opent in de ontwerper op de stap Uitvoer (5), niet op een lege stap Tabellen, en blijft bij laden een
     * SQL-rapport (in advanced mode exporteerde de wizard een leeg ontwerp in plaats van de query).
     */
    public function testSqlRapportOpentOpUitvoerEnBlijftSqlBijLaden(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/report-designer.php');
        $this->assertStringContainsString("const UITVOER_STAP = 4;", $src);
        $this->assertStringContainsString("state.mode = report.mode === 'sql' ? 'sql' : 'advanced';", $src, 'laden houdt de SQL-modus');
        $this->assertTrue((bool) preg_match("/if \\(state\\.mode === 'sql' && e\\.detail\\.toIndex < UITVOER_STAP\\) \\{\\s*e\\.preventDefault\\(\\);/", $src),
            'de stappen voor Uitvoer zijn in SQL-modus geblokkeerd');
        $this->assertTrue((bool) preg_match("/if \\(state\\.mode === 'sql'\\) \\{\\s*naarUitvoerStap\\(\\);/", $src), 'updateWizardForMode zet de wizard op Uitvoer');
        $this->assertTrue((bool) preg_match("/tabName === 'designer' && state\\.mode === 'sql'\\) \\{\\s*naarUitvoerStap\\(\\);/", $src), 'ook bij het wisselen naar Ontwerper');
        $this->assertTrue((bool) preg_match("/wizard\\.selectTab\\(UITVOER_STAP, false\\)/", $src), 'zonder beforechange (stap 0 zonder tabel blokkeert anders)');
        // elke plek die de modus op 'sql' zet, werkt de wizard bij
        $this->assertTrue(preg_match_all("/state\\.mode = 'sql';\\s*(?:\\r?\\n)\\s*updateWizardForMode\\(\\);/", $src) === substr_count($src, "state.mode = 'sql';"),
            'na elke state.mode = sql volgt updateWizardForMode()');
    }

}
