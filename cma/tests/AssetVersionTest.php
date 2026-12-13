<?php
/**
 * AssetVersionTest — de asset-versie (?v=…) volgt de bundelbestanden en is niet meer hardcoded; en het opt-in lichte JS-profiel.
 *
 * Run with: php -d apc.enable_cli=1 cma/tests/TestRunner.php AssetVersionTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/AssetVersion.php';

use Cma\AssetVersion;

class AssetVersionTest extends TestCase
{
    private string $dir;

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'assetver_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        AssetVersion::forget();
    }

    public function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        AssetVersion::forget();
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            apcu_delete('cma_asset_ver:' . md5('test-site|'));
            apcu_delete('cma_asset_ver:' . md5('test-site|20261129'));
        }
    }

    private function bestand(string $naam, string $inhoud, ?int $mtime = null): string
    {
        $p = $this->dir . '/' . $naam;
        file_put_contents($p, $inhoud);
        touch($p, $mtime ?? 1700000000);
        return $p;
    }

    public function testDeVersieIsStabielBijOnveranderdeBestanden(): void
    {
        $a = $this->bestand('a.js', 'één');
        $b = $this->bestand('b.js', 'twee');
        $this->assertSame(AssetVersion::compute([$a, $b]), AssetVersion::compute([$a, $b]));
        $this->assertSame(10, strlen(AssetVersion::compute([$a, $b])));
    }

    public function testEenGewijzigdBestandGeeftEenAndereVersie(): void
    {
        $a = $this->bestand('a.js', 'één', 1700000000);
        $voor = AssetVersion::compute([$a]);
        $this->bestand('a.js', 'één', 1700000500);
        $this->assertTrue($voor !== AssetVersion::compute([$a]), 'andere mtime');
        $this->bestand('a.js', 'een langere inhoud', 1700000500);
        $this->assertTrue(AssetVersion::compute([$a]) !== $voor, 'andere grootte');
    }

    public function testEenOntbrekendOfNieuwBestandVerandertDeVersie(): void
    {
        $a = $this->bestand('a.js', 'x');
        $b = $this->dir . '/b.js';
        $zonder = AssetVersion::compute([$a, $b]);
        $this->bestand('b.js', 'x');
        $this->assertTrue($zonder !== AssetVersion::compute([$a, $b]), 'een nieuw bestand geeft een nieuwe versie');
    }

    public function testHetCacheLegenGetalVerandertDeVersie(): void
    {
        $a = $this->bestand('a.js', 'x');
        $this->assertTrue(AssetVersion::compute([$a], '') !== AssetVersion::compute([$a], '20261129'));
    }

    public function testDeVolgordeTelt(): void
    {
        $a = $this->bestand('a.js', 'x');
        $b = $this->bestand('b.js', 'y');
        $this->assertTrue(AssetVersion::compute([$a, $b]) !== AssetVersion::compute([$b, $a]), 'de bundelvolgorde is onderdeel van de bundel');
    }

    public function testCurrentOnthoudtDeUitkomstInHetRequestEnInApcu(): void
    {
        $a = $this->bestand('a.js', 'x');
        $v1 = AssetVersion::current([$a], 'test-site');
        $this->bestand('a.js', 'veranderd', 1700009999);
        $this->assertSame($v1, AssetVersion::current([$a], 'test-site'), 'binnen het request en de TTL ongewijzigd');
        AssetVersion::forget();
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            $this->assertSame($v1, AssetVersion::current([$a], 'test-site'), 'ook een nieuw request ziet APCu (TTL ' . AssetVersion::TTL . ' s)');
            apcu_delete('cma_asset_ver:' . md5('test-site|'));
            AssetVersion::forget();
        }
        $this->assertTrue(AssetVersion::current([$a], 'test-site') !== $v1, 'na het verlopen van de cache: de nieuwe bestanden');
    }

    public function testDeBootstrapHeeftGeenVasteVersieMeer(): void
    {
        $b = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        $this->assertStringNotContainsString("'20261126b'", $b);
        $this->assertStringContainsString('\\Cma\\AssetVersion::current(', $b);
        $this->assertStringContainsString('cma_css_bundle()', substr($b, (int) strpos($b, 'function cma_asset_version'), 1200), 'ook de CSS telt mee');
    }

    // ---- lichte JS-bundel -------------------------------------------------------------------------------------------------------------

    /** De bundelfuncties uit bootstrap.inc (dat zelf niet te laden is zonder site) apart beschikbaar maken. */
    private function laad(): void
    {
        if (function_exists('cma_js_bundle_light')) {
            return;
        }
        $b = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        foreach (['cma_js_bundle', 'cma_js_light_omitted', 'cma_js_bundle_light'] as $fn) {
            if (!function_exists($fn)) {
                $a = strpos($b, "function $fn(");
                $e = strpos($b, "\n}\n", $a) + 3;
                eval(substr($b, $a, $e - $a));
            }
        }
    }

    public function testDeLichteBundelLaatPreciesDeZesBestandenWegInDezelfdeVolgorde(): void
    {
        $this->laad();
        $volledig = cma_js_bundle();
        $licht = cma_js_bundle_light();
        $weg = cma_js_light_omitted();
        $this->assertSame(6, count($weg));
        $this->assertSame(count($volledig) - 6, count($licht));
        $this->assertSame([], array_values(array_intersect($licht, $weg)));
        $this->assertSame(array_values(array_diff($volledig, $weg)), $licht, 'volgorde ongewijzigd');
        foreach ($weg as $w) {
            $this->assertTrue(in_array($w, $volledig, true), "$w zit in de volledige bundel");
        }
    }

    public function testDeVolledigeBundelBlijftDeStandaard(): void
    {
        $this->laad();
        foreach (['../library/select2/select2.js', 'assets/js/inline-edit.js', 'assets/js/blockedit.js', 'assets/js/cma-tours.js', 'assets/js/main.js'] as $f) {
            $this->assertTrue(in_array($f, cma_js_bundle(), true), $f);
        }
        $b = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        $this->assertStringContainsString("(defined('CMA_JS_PROFILE') && CMA_JS_PROFILE === 'light') ? 'light' : 'full'", $b, 'alleen opt-in');
    }

    public function testElkeWeggelatenBestandBestaat(): void
    {
        $this->laad();
        foreach (cma_js_light_omitted() as $f) {
            $this->assertTrue(is_file(dirname(__DIR__) . '/' . $f), $f);
        }
    }

    public function testDeLichtePaginasLatenGeenWeggelatenOnderdeelGebruiken(): void
    {
        $tools = ['tools_serverinfo', 'tools_backup', 'tools_maintenance', 'logreader', 'tools_deploy_setup', 'tools_db_sync', 'tools_endpoint_tester',
            'llm_analyse', 'tools_blockedips', 'tools_db_consistency'];
        foreach ($tools as $t) {
            $src = (string) file_get_contents(dirname(__DIR__) . "/tools/$t.php");
            $this->assertStringContainsString("define('CMA_JS_PROFILE', 'light');", $src, "$t is licht");
            $this->assertTrue(preg_match('/select2|blockedit|cma-tours|inline-edit|inline-editable|htmledit|cma-blockeditor|form-controller|CMA\.editor/i', $src) === 0,
                "$t gebruikt een weggelaten onderdeel niet (anders hoort hij niet licht te zijn)");
        }
    }

    public function testHetVangnetGeeftEenVeiligeLeegvormEnLaadtDeExtras(): void
    {
        $b = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        $a = strpos($b, 'function cma_js_light_safety_net');
        $net = substr($b, $a, 1800);
        $this->assertStringContainsString('cmaResetInlineEditState', $net, 'main.js roept dit aan');
        $this->assertStringContainsString('CMA.loadExtras', $net);
        $this->assertStringContainsString('table.inline-editable', $net);
        $this->assertStringContainsString('select.select2', $net);
    }

    /**
     * AssetVersie: de versie voor wat JS zelf laadt (lib_AssetUrl in library.js). Kort, stabiel binnen een request, en als inline
     * script window.libAssetVersie; de bundel van minify.php en cma_asset_version() nemen hem mee.
     */
    public function testAssetVersieVoorWatJsZelfLaadt(): void
    {
        \App\Library\AssetVersie::forget();
        $v = \App\Library\AssetVersie::platform();
        $this->assertTrue($v !== '', 'er is een versie (commit van het platform, of de wijzigingstijd van library.js)');
        $this->assertTrue(strlen($v) <= 10 || ctype_digit($v), 'kort: 10 tekens van de commit, of een wijzigingstijd');
        $this->assertEquals($v, \App\Library\AssetVersie::platform(), 'gelijk binnen een request');
        $this->assertEquals('<script>window.libAssetVersie=' . json_encode($v) . ';</script>', \App\Library\AssetVersie::script());

        $root = dirname(__DIR__, 2);
        $minify = (string) file_get_contents($root . '/cma/minify.php');
        $this->assertStringContainsString("'window.libAssetVersie=window.libAssetVersie||' . json_encode(\$assetVersie)", $minify);
        $this->assertStringContainsString("'|' . \$assetVersie);", $minify, 'de versie telt mee in de cachesleutel van de bundel');
        $this->assertStringContainsString("\\App\\Library\\AssetVersie::platform()", (string) file_get_contents($root . '/cma/bootstrap.inc'), 'cma_asset_version() neemt hem mee');
    }
}
