<?php
/**
 * Snelle toegang op het dashboard: de tegels komen uit de toolscatalogus (cmaSnelleToegang() in tools_catalog.inc), elke tool-tegel
 * opent een tool die tools.php kent, een tegel voor ontwikkelaars staat alleen bij een ontwikkelaar, en het dashboard schrijft
 * geen eigen lijst meer.
 */
require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/tools_catalog.inc';

class SnelleToegangTest extends TestCase
{
    /** De sleutels van $toolNameMap in tools.php (gelezen uit de bron: tools.php stuurt door en kan niet zomaar geladen worden). */
    private function toolSleutels(): array
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/tools.php');
        $begin = strpos($bron, '$toolNameMap = [');
        $blok = substr($bron, $begin, strpos($bron, '];', $begin) - $begin);
        preg_match_all("/'([a-z0-9_\\/-]+)'\\s*=>/", $blok, $m);
        return $m[1];
    }

    public function testElkeToolTegelOpentEenBekendeTool(): void
    {
        $sleutels = $this->toolSleutels();
        $this->assertTrue(count($sleutels) > 10, 'de sleutels van $toolNameMap zijn gevonden');
        foreach (cmaSnelleToegang(true) as $tegel) {
            if (preg_match('#^tools\.php\?tool=(.+)$#', $tegel['href'], $m)) {
                $this->assertTrue(in_array($m[1], $sleutels, true), $tegel['label'] . ': tools.php kent tool=' . $m[1]);
            } else {
                $this->assertTrue(str_starts_with($tegel['href'], 'form.php?form=') || preg_match('#^/[^/]#', $tegel['href']) === 1,
                    $tegel['label'] . ' opent een tool, een formulier of een pagina van de site');
            }
        }
    }

    public function testTegelsVoorOntwikkelaarsAlleenBijEenOntwikkelaar(): void
    {
        $beheerder = array_column(cmaSnelleToegang(false), 'label');
        $ontwikkelaar = array_column(cmaSnelleToegang(true), 'label');
        $this->assertTrue(in_array('Gebruikers', $beheerder, true) && in_array('Cache leegmaken', $beheerder, true), 'de vaste tegels voor de beheerder');
        $this->assertFalse(in_array('SQL uitvoeren', $beheerder, true), 'geen SQL voor een beheerder');
        $this->assertTrue(in_array('SQL uitvoeren', $ontwikkelaar, true), 'SQL voor een ontwikkelaar');
        $this->assertTrue(count($ontwikkelaar) > count($beheerder), 'een ontwikkelaar heeft meer tegels');
        $this->assertTrue(in_array('Geplande taken', $beheerder, true), 'Geplande taken voor de beheerder');
        $this->assertFalse(in_array('Deployment', $beheerder, true), 'Deployment forceren niet voor een beheerder');
        $this->assertTrue(in_array('Deployment', $ontwikkelaar, true), 'wel voor een ontwikkelaar');
        foreach (cmaSnelleToegang(false) as $tegel) {
            $this->assertFalse($tegel['developer'], $tegel['label'] . ' is geen tegel voor ontwikkelaars');
        }
    }

    public function testDashboardSchrijftGeenEigenLijst(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/dashboard.php');
        $this->assertStringContainsString('cmaSnelleToegang($isDeveloper)', $bron);
        // Alleen de tegel "Tools" (het menu Alle tools, geen item van de catalogus) staat nog vast in de snelle toegang.
        $this->assertEquals(1, substr_count($bron, '" class="quick-card">'), 'één vaste tegel in de snelle toegang');
    }
}
