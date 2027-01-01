<?php
/**
 * FormulierUitBestandscacheTest — een gewijzigd formulier komt niet oud uit .cache/cma/forms, ook niet als het JSON-bestand een
 * wijzigingstijd heeft van vóór het moment waarop de cache geschreven is (FTP en een back-up bewaren de eigen tijd van het bestand).
 *
 *   php cma/tests/TestRunner.php FormulierUitBestandscacheTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/form_constants.php';

if (!function_exists('cma_asset_version')) {
    function cma_asset_version(): string
    {
        return 'test';
    }
}

use Cma\JsonFormLoader;

class FormulierUitBestandscacheTest extends TestCase
{
    private const FORM = 'zz_bestandscache_test';

    /** @var string[] mappen die deze test maakte, de diepste eerst */
    private array $gemaakt = [];

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public function setUp(): void
    {
        foreach (['/assets', '/assets/forms'] as $map) {
            if (!is_dir($this->root() . $map)) {
                mkdir($this->root() . $map);
                array_unshift($this->gemaakt, $this->root() . $map);
            }
        }
        $this->ruimOp();
    }

    public function tearDown(): void
    {
        $this->ruimOp();
        foreach ($this->gemaakt as $map) {
            @rmdir($map);
        }
        $this->gemaakt = [];
    }

    private function ruimOp(): void
    {
        @unlink($this->root() . '/assets/forms/' . self::FORM . '.json');
        foreach (glob($this->root() . '/.cache/cma/forms/*' . self::FORM . '*') ?: [] as $bestand) {
            unlink($bestand);
        }
        $this->nieuwVerzoek();
    }

    /** Een nieuw verzoek zonder APCu: alleen de bestandscache is er nog. */
    private function nieuwVerzoek(): void
    {
        $ref = new \ReflectionClass(JsonFormLoader::class);
        foreach (['cache', 'mtimeCache', 'dirListCache'] as $naam) {
            $prop = $ref->getProperty($naam);
            $prop->setAccessible(true);
            $prop->setValue(null, []);
        }
        \App\Library\Cache::geheugenWeg('jfl_' . self::FORM . '_raw');
        \App\Library\Cache::geheugenWeg('jfl_' . self::FORM . '_legacy');
        clearstatcache();
    }

    private function schrijf(string $titel, int $mtime): void
    {
        $pad = $this->root() . '/assets/forms/' . self::FORM . '.json';
        file_put_contents($pad, json_encode(['name' => self::FORM, 'title' => $titel, 'table' => 'tblZz', 'fields' => [['name' => 'naam', 'type' => 'textbox', 'label' => $titel]]]));
        touch($pad, $mtime);
        $this->nieuwVerzoek();
    }

    public function testDefinitieMetOudereTijdDanDeCache(): void
    {
        $this->schrijf('Oud', time() - 7200);
        $this->assertSame('Oud', JsonFormLoader::loadRaw(self::FORM)['title'] ?? null);
        $this->assertSame('Oud', JsonFormLoader::load(self::FORM)['Caption'][0] ?? null);

        $this->schrijf('Nieuw', time() - 3600);
        $this->assertSame('Nieuw', JsonFormLoader::loadRaw(self::FORM)['title'] ?? null, 'loadRaw');
        $this->assertSame('Nieuw', JsonFormLoader::load(self::FORM)['Caption'][0] ?? null, 'load');
    }

    public function testTeruggezetteOudereDefinitie(): void
    {
        $this->schrijf('Nieuw', time() - 3600);
        JsonFormLoader::loadRaw(self::FORM);
        $this->schrijf('Oud', time() - 7200);
        $this->assertSame('Oud', JsonFormLoader::loadRaw(self::FORM)['title'] ?? null);
    }

    public function testOngewijzigdeDefinitieKomtUitDeCache(): void
    {
        $tijd = time() - 3600;
        $this->schrijf('Oud', $tijd);
        JsonFormLoader::loadRaw(self::FORM);
        $this->schrijf('Nieuw', $tijd);   // andere inhoud, zelfde tijd: dan antwoordt de cache
        $this->assertSame('Oud', JsonFormLoader::loadRaw(self::FORM)['title'] ?? null);
    }

    public function testSjabloonmerkVolgtDeDefinitie(): void
    {
        $merk = function (): string {
            $sleutel = new ReflectionMethod(\Cma\FormTemplate::class, 'jsonCacheKey');
            $maak = new ReflectionMethod(\Cma\FormTemplate::class, 'sleutelmerk');
            $sleutel->setAccessible(true);
            $maak->setAccessible(true);
            return $maak->invoke(null, $sleutel->invoke(null, self::FORM, 1, 0));
        };
        $this->schrijf('Oud', time() - 7200);
        $oud = $merk();
        $this->assertSame($oud, $merk(), 'ongewijzigd: hetzelfde merk');
        $this->schrijf('Nieuw', time() - 3600);
        $this->assertNotEquals($oud, $merk(), 'een andere definitie: het bewaarde sjabloon telt niet meer');
    }
}
