<?php

declare(strict_types=1);

/**
 * OPcache verversen zonder herstart (App\Library\Opcache): alleen de scripts die op schijf veranderd zijn, OPcache blijft aan; de
 * controle-interval per omgeving; en nergens meer opcache_reset(), dat een herstart plant waarin OPcache uit staat.
 *
 * Run with: php cma/tests/TestRunner.php OpcacheTest
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\Opcache;

class OpcacheTest extends TestCase
{
    private string $map = '';
    private string $oudeFreq = '';

    public function setUp(): void
    {
        $this->map = sys_get_temp_dir() . '/opcache-test-' . bin2hex(random_bytes(6));
        mkdir($this->map, 0755, true);
        $this->oudeFreq = (string) ini_get('opcache.revalidate_freq');
    }

    public function tearDown(): void
    {
        foreach (glob($this->map . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->map);
        if ($this->oudeFreq !== '') {
            @ini_set('opcache.revalidate_freq', $this->oudeFreq);
        }
    }

    private function bestand(string $naam, string $inhoud = '<?php return 1;'): string
    {
        $pad = $this->map . '/' . $naam;
        file_put_contents($pad, $inhoud);
        return $pad;
    }

    public function testAlleenWatOpSchijfVeranderdIsTelt(): void
    {
        $gelijk = $this->bestand('gelijk.php');
        $anders = $this->bestand('anders.php');
        $zonderTijd = $this->bestand('zonder_tijd.php');
        $weg = $this->bestand('weg.php');
        $scripts = [
            $gelijk => ['full_path' => $gelijk, 'timestamp' => filemtime($gelijk)],
            $anders => ['full_path' => $anders, 'timestamp' => filemtime($anders) - 10],
            $zonderTijd => ['full_path' => $zonderTijd],
            $weg => ['full_path' => $weg, 'timestamp' => filemtime($weg) - 10],
        ];
        unlink($weg);
        $uit = Opcache::verouderd($scripts);
        sort($uit);
        $verwacht = [$anders, $zonderTijd];
        sort($verwacht);
        $this->assertEquals($verwacht, $uit, 'gewijzigd en zonder tijd wel; gelijk en weg niet');
        $this->assertEquals([], Opcache::verouderd([]));
    }

    public function testVerversenMaaktEenGewijzigdScriptOngeldigEnOpcacheBlijftAan(): void
    {
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        if (!is_array($status) || empty($status['opcache_enabled']) || !function_exists('opcache_is_script_cached')) {
            $this->assertTrue(true, 'OPcache staat in deze PHP niet aan (op de opdrachtregel: opcache.enable_cli=1)');
            return;
        }
        $gewijzigd = $this->bestand('gewijzigd.php', '<?php return "oud";');
        $gelijk = $this->bestand('gelijk.php', '<?php return "blijft";');
        // Ver in het verleden: OPcache cachet geen bestand dat nieuwer is dan de start van dit proces min opcache.file_update_protection
        // (2 s), en in een volledige ronde draait deze test pas na een minuut of meer.
        $verleden = time() - 86400;
        touch($gewijzigd, $verleden);
        touch($gelijk, $verleden);
        clearstatcache();
        $this->assertTrue(opcache_compile_file($gewijzigd) && opcache_compile_file($gelijk), 'beide gecompileerd');
        $voor = opcache_get_status(false);
        $this->assertTrue(opcache_is_script_cached($gewijzigd), 'in de cache na compileren (vol: ' . var_export($voor['cache_full'] ?? null, true)
            . ', herstart gepland: ' . var_export($voor['restart_pending'] ?? null, true) . ', aan: ' . var_export($voor['opcache_enabled'] ?? null, true) . ')');

        file_put_contents($gewijzigd, '<?php return "nieuw";');
        touch($gewijzigd, $verleden + 30);
        $uitkomst = Opcache::ververs();

        $this->assertTrue($uitkomst['aan'], 'aan: ' . $uitkomst['reden']);
        $this->assertSame(0, $uitkomst['mislukt']);
        $this->assertTrue($uitkomst['ververst'] >= 1, 'het gewijzigde script is ververst');
        $this->assertFalse(opcache_is_script_cached($gewijzigd), 'gewijzigd: niet meer in de cache, het volgende verzoek compileert het opnieuw');
        $this->assertTrue(opcache_is_script_cached($gelijk), 'ongewijzigd: blijft in de cache');
        $na = opcache_get_status(false);
        $this->assertTrue(!empty($na['opcache_enabled']) && empty($na['restart_pending']), 'geen herstart: OPcache blijft aan');
        $this->assertSame('nieuw', include $gewijzigd);
    }

    public function testControleIntervalPerOmgeving(): void
    {
        if (!function_exists('opcache_get_status') || ini_get('opcache.revalidate_freq') === false) {
            $this->assertTrue(true, 'OPcache is in deze PHP niet geladen');
            return;
        }
        foreach (['O', 'L', 'T'] as $omgeving) {
            ini_set('opcache.revalidate_freq', '2');
            Opcache::stelControleIn($omgeving);
            $this->assertSame('2', ini_get('opcache.revalidate_freq'), $omgeving . ': de waarde van php.ini (een ontwikkelmachine staat vaak op T)');
        }
        foreach (['A', 'P'] as $omgeving) {
            ini_set('opcache.revalidate_freq', '2');
            Opcache::stelControleIn($omgeving);
            $this->assertSame((string) Opcache::CONTROLE_SERVER, ini_get('opcache.revalidate_freq'), $omgeving . ': zelden controleren');
        }
    }

    public function testNergensOpcacheReset(): void
    {
        $wortel = dirname(__DIR__, 2);
        $treffers = [];
        foreach (['src', 'cma', 'library', 'templates'] as $map) {
            if (!is_dir($wortel . '/' . $map)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($wortel . '/' . $map, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $pad = str_replace('\\', '/', $f->getPathname());
                if (!preg_match('/\.(php|inc|template)$/', $pad) || preg_match('#/(node_modules|vendor|tests)/#', $pad)) {
                    continue;
                }
                foreach (file($pad) ?: [] as $nr => $regel) {
                    $code = ltrim($regel);
                    if (str_starts_with($code, '//') || str_starts_with($code, '*') || str_starts_with($code, '/*')) {
                        continue;
                    }
                    if (preg_match('/\bopcache_reset\s*\(\s*\)\s*;/', $code)) {
                        $treffers[] = substr($pad, strlen(str_replace('\\', '/', $wortel)) + 1) . ':' . ($nr + 1);
                    }
                }
            }
        }
        $this->assertEquals([], $treffers, 'opcache_reset() plant een herstart en zet OPcache tot dan uit; gebruik Opcache::ververs()');
    }
}
