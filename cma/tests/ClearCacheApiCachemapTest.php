<?php
/**
 * ClearCacheApiCachemapTest.php — Cache leegmaken met ?api=1 (Cypress) leegt de cachemap van de site.
 *
 * De cachemap staat in de .env (CACHE_DIRECTORY), en die is pas met de bootstrap van de site gelezen. De API-modus draaide daarvoor, zocht
 * in <site>/cache en meldde toch success. Hier draait de tool zelf, in een proefsite met een eigen _bootstrap.php.
 *
 *   php tests/TestRunner.php ClearCacheApiCachemapTest
 */

require_once __DIR__ . '/TestRunner.php';

class ClearCacheApiCachemapTest extends TestCase
{
    private string $site = '';

    public function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/clearcache-api-' . bin2hex(random_bytes(6));
        mkdir($this->site . '/cma/tools', 0755, true);
        mkdir($this->site . '/echte_cache/ab', 0755, true);
        mkdir($this->site . '/echte_cache/stb_sync', 0755, true);
        copy(__DIR__ . '/../tools/tools_clearcache.php', $this->site . '/cma/tools/tools_clearcache.php');
        // De bootstrap van de proefsite: de klassen van het platform en, net als de .env, pas hier de cachemap.
        file_put_contents($this->site . '/_bootstrap.php', '<?php require_once ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . ' \App\Library\Application::set("cache_directory", ' . var_export($this->site . '/echte_cache', true) . ');');
    }

    public function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->site);
    }

    public function testApiModusLeegtDeIngesteldeCachemap(): void
    {
        $item = $this->site . '/echte_cache/ab/' . 'ab' . str_repeat('0', 30) . '.cache';
        $lijst = $this->site . '/echte_cache/opl_menu_1.cache';
        $slot = $this->site . '/echte_cache/stb_sync/nacht.lock';
        foreach ([$item, $lijst, $slot] as $f) {
            file_put_contents($f, 'x');
        }
        // Een bestand, geen -r: escapeshellarg() maakt van de dubbele quotes onder Windows spaties.
        $start = $this->site . '/start.php';
        file_put_contents($start, '<?php $_GET["api"] = "1"; require ' . var_export($this->site . '/cma/tools/tools_clearcache.php', true) . ';');
        $uit = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($start) . ' 2>&1');
        $json = json_decode($uit, true);
        $this->assertTrue(is_array($json) && ($json['success'] ?? false) === true, 'geen nette JSON: ' . substr($uit, 0, 300));
        $this->assertFalse(is_file($item), 'het cache-item staat er nog');
        $this->assertFalse(is_file($lijst), 'het bestand van saveFile staat er nog');
        $this->assertTrue(is_file($slot), 'een map van de site hoort te blijven');
        $this->assertEquals(2, $json['cleared'] ?? null);
    }
}
