<?php
/**
 * FormTemplateAssetVersionTest — het gecachte formuliersjabloon bevat de
 * bundle-URL's (v=cma_asset_version()). Een sjabloon dat een deploy overleeft
 * (APCu niet geleegd, of een bestand van vóór de release) laat de browser dus
 * de JS van de vorige release laden. De APCu-sleutel draagt daarom de
 * assetversie, en een sjabloonbestand ouder dan bootstrap.inc telt niet.
 *
 *   php cma/tests/TestRunner.php FormTemplateAssetVersionTest
 */

require_once __DIR__ . '/TestRunner.php';

// Buiten de CMA (zonder bootstrap.inc) een vaste assetversie: testApcuSleutelVolgtDeFormulierdefinitie gaat over de definitie.
if (!function_exists('cma_asset_version')) {
    function cma_asset_version(): string
    {
        return 'test';
    }
}

class FormTemplateAssetVersionTest extends TestCase
{
    private function bron(): string
    {
        return file_get_contents(dirname(__DIR__) . '/classes/FormTemplate.php');
    }

    public function testApcuSleutelBevatDeAssetversie(): void
    {
        $bron = $this->bron();
        $start = strpos($bron, 'private static function jsonCacheKey(');
        $this->assertTrue($start !== false, 'jsonCacheKey niet gevonden');
        $this->assertStringContainsString('cma_asset_version()', substr($bron, $start, 900));
        // Alle plekken die de sleutel bouwen gebruiken de helper
        $this->assertEquals(1, substr_count($bron, "self::CACHE_PREFIX . 'json_'"));
    }

    public function testApcuSleutelVolgtDeFormulierdefinitie(): void
    {
        // Een gewijzigd formulier (een extra knop erbij) kwam tot een dag oud uit APCu: de sleutel droeg de wijzigingstijd van de
        // definitie niet, het sjabloonbestand controleert die wel.
        $sleutel = new ReflectionMethod(\Cma\FormTemplate::class, 'jsonCacheKey');
        $sleutel->setAccessible(true);
        $definitie = \Cma\JsonFormLoader::getFilePath('users');
        $this->assertTrue(is_file($definitie), 'definitie van users niet gevonden: ' . $definitie);
        $was = filemtime($definitie);
        $voor = $sleutel->invoke(null, 'users', 1, 0);
        try {
            touch($definitie, $was + 7);
            clearstatcache(true, $definitie);
            $na = $sleutel->invoke(null, 'users', 1, 0);
        } finally {
            touch($definitie, $was);
            clearstatcache(true, $definitie);
        }
        $this->assertNotEquals($voor, $na, 'na een wijziging van de definitie hoort een andere APCu-sleutel');
        $this->assertEquals($voor, $sleutel->invoke(null, 'users', 1, 0), 'ongewijzigd blijft de sleutel gelijk');
    }

    public function testSjabloonbestandOuderDanBootstrapTeltNiet(): void
    {
        $this->assertStringContainsString("filemtime(\$filePath) >= (int) @filemtime(__DIR__ . '/../bootstrap.inc')", $this->bron());
    }
}
