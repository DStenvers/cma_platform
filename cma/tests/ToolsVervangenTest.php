<?php
/**
 * ToolsVervangenTest.php — "replaces" in data/cma_tools.json: een hulpmiddel van de site neemt hulpmiddelen van het platform over,
 * en die staan dan niet ook nog in het menu (buildToolsTreeData() en cmaToolsZonder() in tools_catalog.inc). Bijvoorbeeld een eigen
 * testpagina van de site die ook de platformtests draait: dan hoort "PHP unit tests" er niet dubbel naast.
 *
 *   php tests/TestRunner.php ToolsVervangenTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/tools_catalog.inc';

class ToolsVervangenTest extends TestCase
{
    /** @return list<string> alle hrefs in de boom, ook in submappen */
    private function hrefs(array $items): array
    {
        $uit = [];
        foreach ($items as $it) {
            $uit = array_merge($uit, ($it['type'] ?? '') === 'folder' ? $this->hrefs($it['children'] ?? []) : [(string) ($it['href'] ?? '')]);
        }
        return $uit;
    }

    /** Bouwt de catalogus met een tijdelijke data/cma_tools.json van de site; een bestaand bestand blijft onaangeroerd. */
    private function catalogusMet(array $siteCfg, bool $isDeveloper = true): ?array
    {
        $bestand = dirname(__DIR__, 2) . '/data/cma_tools.json';
        if (is_file($bestand)) {
            return null;
        }
        @mkdir(dirname($bestand), 0777, true);
        file_put_contents($bestand, json_encode($siteCfg));
        try {
            return buildToolsTreeData($isDeveloper);
        } finally {
            @unlink($bestand);
        }
    }

    public function testVervangenPlatformtoolStaatNietMeerInHetMenu(): void
    {
        $boom = $this->catalogusMet(['groups' => [['label' => 'Testen', 'items' => [
            ['label' => 'Volledige test', 'href' => '/beheer/volledige_test.php', 'target' => 'R', 'replaces' => ['tools/tools_phpunit.php']],
        ]]]]);
        if ($boom === null) {
            $this->markTestSkipped('data/cma_tools.json bestaat al naast het pakket');
            return;
        }
        $hrefs = $this->hrefs($boom);
        $this->assertFalse(in_array('tools/tools_phpunit.php', $hrefs, true), 'de vervangen tool is weg');
        $this->assertContains('tools/tools_testrunner.php', $hrefs, 'een andere tool in dezelfde map blijft');
        $this->assertContains('/beheer/volledige_test.php', $hrefs, 'het item van de site staat erin');
    }

    public function testZonderReplacesStaanDePlatformtoolsErGewoon(): void
    {
        $boom = $this->catalogusMet(['groups' => [['label' => 'Testen', 'items' => [
            ['label' => 'Volledige test', 'href' => '/beheer/volledige_test.php'],
        ]]]]);
        if ($boom === null) {
            $this->markTestSkipped('data/cma_tools.json bestaat al naast het pakket');
            return;
        }
        $this->assertContains('tools/tools_phpunit.php', $this->hrefs($boom));
    }

    public function testEenItemDatDeGebruikerNietZietVervangtNiets(): void
    {
        // Een D-item (alleen voor ontwikkelaars) zie je als beheerder niet; dan mag het platformhulpmiddel ook niet verdwijnen.
        $boom = $this->catalogusMet(['groups' => [['label' => 'Beheer', 'items' => [
            ['label' => 'Eigen cache', 'href' => '/beheer/cache.php', 'badge' => 'D', 'replaces' => ['tools/tools_cache.php']],
        ]]]], false);
        if ($boom === null) {
            $this->markTestSkipped('data/cma_tools.json bestaat al naast het pakket');
            return;
        }
        $this->assertContains('tools/tools_cache.php', $this->hrefs($boom));
    }

    public function testLosseTekstEnLegeWaardenInReplaces(): void
    {
        $boom = $this->catalogusMet(['groups' => [['label' => 'Testen', 'items' => [
            ['label' => 'Volledige test', 'href' => '/beheer/volledige_test.php', 'replaces' => 'tools/tools_phpunit.php'],
            ['label' => 'Leeg', 'href' => '/beheer/leeg.php', 'replaces' => ['', null, 0]],
        ]]]]);
        if ($boom === null) {
            $this->markTestSkipped('data/cma_tools.json bestaat al naast het pakket');
            return;
        }
        $hrefs = $this->hrefs($boom);
        $this->assertFalse(in_array('tools/tools_phpunit.php', $hrefs, true), 'een losse tekst telt als één href');
        $this->assertContains('tools/tools_serverinfo.php', $hrefs, 'lege waarden halen niets weg');
    }

    public function testLeegGerakteMapVervalt(): void
    {
        $boom = [['type' => 'folder', 'label' => 'Testen', 'children' => [['type' => 'item', 'label' => 'A', 'href' => 'a.php']]],
                 ['type' => 'item', 'label' => 'B', 'href' => 'b.php']];
        $this->assertEquals([['type' => 'item', 'label' => 'B', 'href' => 'b.php']], cmaToolsZonder($boom, ['a.php' => true]));
    }
}
