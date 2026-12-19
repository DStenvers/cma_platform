<?php
/**
 * JsonFormLoaderAlleFormulierenTest — listAllForms() laat de deelformulieren wél zien.
 *
 * Draaien met: php cma/tests/TestRunner.php JsonFormLoaderAlleFormulierenTest
 *
 * listForms() slaat elke naam met een underscore over, want zo heet een deelformulier
 * (rooster_docenten) en in een formulierkeuze hoort het niet thuis. De db-sync-tool gebruikte
 * diezelfde lijst om formuliervelden naast de echte kolommen te leggen, en controleerde
 * daardoor alleen de hoofdformulieren: op mijnRINO 49 van de 134 definities. Een deelformulier
 * schrijft net zo goed naar een tabel.
 *
 * getSubforms() volstond niet als aanvulling: dat vindt alleen kinderen van een HOOFDformulier
 * en mist dus contactpersonen_inventarisatie_login, waar het middenstuk zelf al een
 * deelformulier is. Vandaar listAllForms(), die gewoon alle definities opsomt.
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/JsonFormLoader.php';

use Cma\JsonFormLoader;

class JsonFormLoaderAlleFormulierenTest extends TestCase
{
    public function testAllesBevatMinstensDeHoofdformulieren(): void
    {
        $alles = JsonFormLoader::listAllForms();
        $hoofd = JsonFormLoader::listForms();
        $this->assertTrue(count($alles) >= count($hoofd),
            'listAllForms() geeft er nooit minder dan listForms()');
        foreach ($hoofd as $naam) {
            $this->assertTrue(in_array($naam, $alles, true), "hoofdformulier $naam ontbreekt");
        }
    }

    public function testDeelformulierenZittenErInEnInListFormsNiet(): void
    {
        $alles = JsonFormLoader::listAllForms();
        $hoofd = JsonFormLoader::listForms();
        $deel = array_values(array_diff($alles, $hoofd));
        // In deze installatie zijn er deelformulieren; zonder is de test zinloos.
        $this->assertTrue(count($deel) > 0, 'er zijn deelformulieren gevonden');
        foreach ($deel as $naam) {
            $this->assertTrue(strpos($naam, '_') !== false,
                "wat listForms() weglaat heeft een underscore ($naam)");
            $this->assertFalse(in_array($naam, $hoofd, true),
                "$naam hoort niet in listForms()");
        }
    }

    public function testGeenDubbeleNamen(): void
    {
        $alles = JsonFormLoader::listAllForms();
        $this->assertSame(count($alles), count(array_unique($alles)),
            'elke naam komt één keer voor, ook als hij in twee mappen staat');
    }
    /** formNaamPerBronId() geeft hetzelfde als de scan die de bootstrap en SecurityHelper elk zelf deden: interne formulieren gaan voor. */
    public function testNaamPerBronIdIsDeOudeScan(): void
    {
        $verwacht = [];
        foreach ([dirname(__DIR__) . '/assets/forms/definitions', dirname(__DIR__, 2) . '/assets/forms'] as $map) {
            foreach (is_dir($map) ? glob($map . '/*.json') : [] as $bestand) {
                $def = json_decode((string) file_get_contents($bestand), true);
                if (is_array($def) && isset($def['sourceFormId']) && !isset($verwacht[(int) $def['sourceFormId']])) {
                    $verwacht[(int) $def['sourceFormId']] = basename($bestand, '.json');
                }
            }
        }
        JsonFormLoader::clearCache();
        $this->assertSame($verwacht, JsonFormLoader::formNaamPerBronId());
        $this->assertSame($verwacht, JsonFormLoader::formNaamPerBronId(), 'tweede keer uit het geheugen, gelijk');
    }

    /**
     * getTableToFormMap() geeft per tabel het formulier dat er records aan toevoegt, op NAAM, ook als het formulier geen sourceFormId
     * heeft. De oude kaart sloeg die formulieren over (sleutel was het nummer): op een site met alleen JSON-formulieren (leeromgeving)
     * kreeg geen enkele keuzelijst een +. users, groups en marketingurl hebben geen sourceFormId.
     */
    public function testTabelNaarFormulierOokZonderBronId(): void
    {
        JsonFormLoader::clearCache();
        $kaart = JsonFormLoader::getTableToFormMap();
        $this->assertSame($kaart, JsonFormLoader::getTableToFormMap(), 'de tweede aanroep (uit het geheugen) geeft dezelfde kaart');
        foreach (['TBLUSERS' => 'users', 'TBLGROUPS' => 'groups', 'TBLCMAMARKETINGURL' => 'marketingurl'] as $tabel => $formulier) {
            $this->assertSame($formulier, $kaart[$tabel] ?? null, "$tabel heeft het formulier $formulier, zonder sourceFormId");
        }
        foreach ($kaart as $tabel => $formulier) {
            $this->assertTrue(is_string($formulier) && $formulier !== '', "$tabel: een formuliernaam, geen nummer");
            $def = JsonFormLoader::loadRaw($formulier);
            $this->assertSame($tabel, strtoupper((string) ($def['table'] ?? '')), "$formulier bewerkt $tabel");
            $this->assertTrue((bool) ($def['allowAdd'] ?? true), "$formulier staat toevoegen toe");
        }
        // Waar de oude kaart (alleen formulieren met sourceFormId) een formulier had, blijft dat het formulier achter de +.
        foreach (JsonFormLoader::formNaamPerBronId() as $formulier) {
            $def = JsonFormLoader::loadRaw($formulier);
            if ($def === null || empty($def['table']) || !($def['allowAdd'] ?? true)) {
                continue;
            }
            $gekozen = $kaart[strtoupper((string) $def['table'])] ?? null;
            $this->assertTrue(isset(JsonFormLoader::loadRaw((string) $gekozen)['sourceFormId']),
                "{$def['table']}: een genummerd formulier gaat voor ($gekozen)");
        }
    }

    /** De + opent nooit het formulier zelf, en zonder brontabel of zonder formulier is er geen +. */
    public function testFormulierAchterDePlus(): void
    {
        require_once dirname(__DIR__) . '/classes/CmaRepository.php';
        $this->assertNull(\Cma\CmaRepository::getAddFormForSourceTable('', null, 1), 'lege brontabel');
        $this->assertNull(\Cma\CmaRepository::getAddFormForSourceTable('tblBestaatNiet', null, 1), 'tabel zonder formulier');
        $this->assertNull(\Cma\CmaRepository::getAddFormForSourceTable('tblUsers', 'Users', 1), 'het formulier zelf (hoofdletters tellen niet)');
    }
}
