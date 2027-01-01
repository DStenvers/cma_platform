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

    public function testSleutelEnBestandVolgenDeInstellingen(): void
    {
        // Het sjabloon bevat CMA.settings en de editorinstellingen. Een gewijzigde instelling (editor_tables in app.php of .env) kwam
        // pas in de formulieren na Cache legen: sleutel en bestand hoorden alleen bij de definitie en bootstrap.inc.
        $sleutel = new ReflectionMethod(\Cma\FormTemplate::class, 'jsonCacheKey');
        $sleutel->setAccessible(true);
        $was = $_ENV['EDITOR_TABLES'] ?? null;
        try {
            $_ENV['EDITOR_TABLES'] = 'false';
            $uit = $sleutel->invoke(null, 'users', 1, 0);
            $afdrukUit = \App\Library\Settings::fingerprint();
            $_ENV['EDITOR_TABLES'] = 'true';
            $aan = $sleutel->invoke(null, 'users', 1, 0);
            $this->assertNotEquals($uit, $aan, 'een andere instelling geeft een andere APCu-sleutel');
            $this->assertNotEquals($afdrukUit, \App\Library\Settings::fingerprint(), 'en een andere vingerafdruk');
            $_ENV['EDITOR_TABLES'] = 'false';
            $this->assertEquals($uit, $sleutel->invoke(null, 'users', 1, 0), 'dezelfde instellingen: dezelfde sleutel');
        } finally {
            if ($was === null) { unset($_ENV['EDITOR_TABLES']); } else { $_ENV['EDITOR_TABLES'] = $was; }
        }
        // Het bestand draagt de sleutel aan het eind en telt alleen als die klopt (gedrag: FormulierUitBestandscacheTest)
        $bron = $this->bron();
        $this->assertStringContainsString("str_ends_with(rtrim(\$template), self::sleutelmerk(\$cacheKey))", $bron);
        $this->assertStringContainsString("generateFromJson(\$formName, \$accessLevel) . PHP_EOL . self::sleutelmerk(\$cacheKey)", $bron);
    }

    public function testSjabloonbestandOuderDanBootstrapTeltNiet(): void
    {
        $this->assertStringContainsString("filemtime(\$filePath) >= (int) @filemtime(__DIR__ . '/../bootstrap.inc')", $this->bron());
    }

    public function testEtagVanFormPhpVolgtDeSleutelVanHetSjabloon(): void
    {
        // De ETag hing alleen aan de wijzigingstijd van de definitie. Na een platformupdate of een andere instelling gaf form.php
        // dan 304, en hield de browser het oude sjabloon, of een foutpagina die hij als formulier bewaard had (leeromgeving,
        // 22 december 2026: "Settings::fingerprint() bestaat niet" uit een release van de dag ervoor, ook na een herstart).
        $sleutel = new ReflectionMethod(\Cma\FormTemplate::class, 'jsonCacheKey');
        $sleutel->setAccessible(true);
        $etag = \Cma\FormTemplate::etag('users', 1, 0);
        $this->assertEquals('"' . md5($sleutel->invoke(null, 'users', 1, 0)) . '"', $etag, 'de ETag is de sleutel van het sjabloon');
        $this->assertNotEquals($etag, \Cma\FormTemplate::etag('users', 2, 0), 'ander toegangsniveau: andere ETag');
        $this->assertNotEquals($etag, \Cma\FormTemplate::etag('users', 1, 1), 'andere knoppen: andere ETag');
        $was = $_ENV['EDITOR_TABLES'] ?? null;
        try {
            $_ENV['EDITOR_TABLES'] = 'false';
            $uit = \Cma\FormTemplate::etag('users', 1, 0);
            $_ENV['EDITOR_TABLES'] = 'true';
            $this->assertNotEquals($uit, \Cma\FormTemplate::etag('users', 1, 0), 'een andere instelling geeft een andere ETag');
        } finally {
            if ($was === null) { unset($_ENV['EDITOR_TABLES']); } else { $_ENV['EDITOR_TABLES'] = $was; }
        }
        $form = (string) file_get_contents(dirname(__DIR__) . '/form.php');
        $this->assertStringContainsString('$etag = FormTemplate::etag($formName, $accessLevel, $extraButtonMask);', $form);
        $this->assertStringNotContainsString('md5(filemtime($formDefPath)', $form, 'geen tweede, eigen ETag in form.php');
        // Ook een formulier van de site (assets/forms) krijgt de ETag, en de browser vraagt elke keer of het scherm nog klopt
        $this->assertStringNotContainsString('/assets/forms/definitions/', $form, 'niet alleen de formulieren van het platform');
        $this->assertStringNotContainsString('max-age', $form, 'geen max-age op het formulierscherm');
        $this->assertStringNotContainsString('cacheExpires', $form, 'geen vaste bewaartijd op het formulierscherm');
    }
}
