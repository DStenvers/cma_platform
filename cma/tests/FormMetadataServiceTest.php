<?php

declare(strict_types=1);

/**
 * FormMetadataServiceTest — Cma\Services\FormMetadataService leest uit de formulierdefinities (JSON) de gegevens die rechten en lijsten nodig
 * hebben: id (sourceFormId), naam (bestandsnaam), titel, zichtbaar, securityByUser, adminOnly en de titels van de extra knoppen per slot.
 * De tests gebruiken tijdelijke mappen (useDirectories); één test leest de echte interne definities als rooktest.
 *
 * Run with: php cma/tests/TestRunner.php FormMetadataServiceTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Services\FormMetadataService;

class FormMetadataServiceTest extends TestCase
{
    /** @var string[] */
    private array $dirs = [];

    public function tearDown(): void
    {
        FormMetadataService::useDirectories(null);
        foreach ($this->dirs as $d) {
            foreach (glob($d . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($d);
        }
    }

    /** @param array<string,mixed|string> $bestanden naam => array (wordt JSON) of string (ruwe inhoud) */
    private function map(array $bestanden): string
    {
        $d = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_fm_' . bin2hex(random_bytes(4));
        mkdir($d, 0777, true);
        $this->dirs[] = $d;
        foreach ($bestanden as $naam => $inhoud) {
            file_put_contents($d . DIRECTORY_SEPARATOR . $naam, is_string($inhoud) ? $inhoud : json_encode($inhoud));
        }
        return $d;
    }

    public function testDeMetadataVanEenFormulier(): void
    {
        $d = $this->map(['personen.json' => [
            'sourceFormId' => 12, 'title' => 'Personen', 'visible' => true, 'securityByUser' => true, 'adminOnly' => false,
            'extraButtons' => [['title' => 'Mail', 'slot' => 1], ['title' => 'Print', 'slot' => 3]],
        ]]);
        FormMetadataService::useDirectories([$d]);
        $f = FormMetadataService::getById(12);
        $this->assertSame([
            'id' => 12, 'name' => 'personen', 'title' => 'Personen', 'visible' => true, 'securityByUser' => true, 'adminOnly' => false,
            'extraIconTitle' => 'Mail', 'extraIcon2Title' => null, 'extraIcon3Title' => 'Print', 'extraIcon4Title' => null, 'extraIcon5Title' => null,
        ], $f);
        $this->assertSame($f, FormMetadataService::getAll()[12]);
    }

    public function testDeStandaardwaardenAlsVeldenOntbreken(): void
    {
        $d = $this->map(['kaal.json' => ['sourceFormId' => 5]]);
        FormMetadataService::useDirectories([$d]);
        $f = FormMetadataService::getById(5);
        $this->assertSame('kaal', $f['name']);
        $this->assertSame('', $f['title']);
        $this->assertTrue($f['visible'], 'zichtbaar tenzij anders');
        $this->assertFalse($f['securityByUser']);
        $this->assertFalse($f['adminOnly']);
        $this->assertNull($f['extraIconTitle']);
    }

    public function testExtraKnoppenZonderSlotKrijgenHunPositie(): void
    {
        $d = $this->map(['k.json' => ['sourceFormId' => 1, 'extraButtons' => [['title' => 'Een'], ['title' => 'Twee'], 'rommel', ['title' => 'Vier', 'slot' => 9]]]]);
        FormMetadataService::useDirectories([$d]);
        $f = FormMetadataService::getById(1);
        $this->assertSame('Een', $f['extraIconTitle']);
        $this->assertSame('Twee', $f['extraIcon2Title']);
        $this->assertNull($f['extraIcon3Title'], 'een niet-knop-item telt wel als positie');
        $this->assertSame(null, $f['extraIcon5Title'], 'slot 9 bestaat niet');
    }

    public function testGetAllFiltertOpZichtbaarheid(): void
    {
        $d = $this->map([
            'a.json' => ['sourceFormId' => 1, 'visible' => true],
            'b.json' => ['sourceFormId' => 2, 'visible' => false],
            'c.json' => ['sourceFormId' => 3],
        ]);
        FormMetadataService::useDirectories([$d]);
        $this->assertSame([1, 3], array_keys(FormMetadataService::getAll()), 'standaard alleen zichtbare');
        $this->assertSame([1, 2, 3], array_keys(FormMetadataService::getAll(false)));
        $this->assertNull(FormMetadataService::getById(99));
    }

    public function testBestandenZonderBruikbareDefinitieWordenOvergeslagen(): void
    {
        $d = $this->map([
            'goed.json' => ['sourceFormId' => 7],
            'kapot.json' => '{niet geldig',
            'nul.json' => 'null',
            'zonderid.json' => ['title' => 'geen id'],
            'idnul.json' => ['sourceFormId' => 0],
            'tekstid.json' => ['sourceFormId' => '8'],
            'notitie.txt' => 'geen json-bestand',
        ]);
        FormMetadataService::useDirectories([$d]);
        $this->assertSame([7, 8], array_keys(FormMetadataService::getAll(false)), 'een tekst-ID "8" telt mee, de rest valt weg');
    }

    public function testDeEersteMapGaatVoorBijTweeKeerHetzelfdeId(): void
    {
        $intern = $this->map(['x.json' => ['sourceFormId' => 3, 'title' => 'Intern']]);
        $extern = $this->map(['y.json' => ['sourceFormId' => 3, 'title' => 'Extern'], 'z.json' => ['sourceFormId' => 4, 'title' => 'Alleen extern']]);
        FormMetadataService::useDirectories([$intern, $extern]);
        $this->assertSame('Intern', FormMetadataService::getById(3)['title']);
        $this->assertSame('Alleen extern', FormMetadataService::getById(4)['title']);
        $this->assertSame('x', FormMetadataService::getById(3)['name']);
    }

    public function testEenOntbrekendeMapIsGeenFout(): void
    {
        FormMetadataService::useDirectories([sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bestaat_niet_' . bin2hex(random_bytes(3))]);
        $this->assertSame([], FormMetadataService::getAll(false));
    }

    public function testDeCacheWordtGebruiktTotClearCacheOfUseDirectories(): void
    {
        $d = $this->map(['a.json' => ['sourceFormId' => 1]]);
        FormMetadataService::useDirectories([$d]);
        $this->assertSame([1], array_keys(FormMetadataService::getAll()));
        file_put_contents($d . DIRECTORY_SEPARATOR . 'b.json', json_encode(['sourceFormId' => 2]));
        $this->assertSame([1], array_keys(FormMetadataService::getAll()), 'uit de cache');
        FormMetadataService::clearCache();
        $this->assertSame([1, 2], array_keys(FormMetadataService::getAll()));
    }

    public function testDeEchteInterneDefinitiesLadenMetEenGeldigeVorm(): void
    {
        FormMetadataService::useDirectories(null);
        $all = FormMetadataService::getAll(false);
        foreach ($all as $id => $f) {
            $this->assertSame($id, $f['id']);
            $this->assertTrue(is_string($f['name']) && $f['name'] !== '', 'naam bij ' . $id);
            $this->assertTrue(is_bool($f['visible']) || is_int($f['visible']), 'visible bij ' . $id);
        }
        $this->assertTrue(count(FormMetadataService::getAll(true)) <= count($all));
    }
}
