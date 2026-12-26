<?php
/**
 * ApcuAlleenViaCacheTest — APCu alleen via App\Library\Cache (snel(), geheugenLees(), geheugenBewaar(), get()/set()). Een rechtstreekse
 * apcu_fetch() of apcu_store() heeft zonder APCu geen terugval: de cache valt dan stil weg (op een server zonder APCu, of met
 * apc.enabled=0). Cache::snel() kiest de snelste opslag die er is, tot een bestand toe.
 *
 * Uitzonderingen (met reden):
 *   - src/helpers/Cache.php: de cache zelf.
 *   - src/helpers/Bootstrap.php, de regels met 'application_started': geen cache maar de start van de toepassing per proces
 *     (Application_OnStart, zoals de ASP), met .app_started als bestand ernaast.
 *   - cma/tools/opcache_reset.php: een beheertool die APCu-sleutels op naam leegt.
 *   - cma/tools/documentation.php: noemt de functies in de uitleg.
 *
 * Run with: php cma/tests/TestRunner.php ApcuAlleenViaCacheTest
 */

require_once __DIR__ . '/TestRunner.php';

class ApcuAlleenViaCacheTest extends TestCase
{
    private const PATROON = '/\bapcu_(fetch|store|add|inc|dec|delete|exists|cas|entry)\s*\(/';

    /** @return string[] */
    private function bronbestanden(): array
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        foreach (['src', 'cma', 'library', 'templates'] as $map) {
            if (!is_dir($root . '/' . $map)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $map, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($it as $f) {
                $pad = str_replace('\\', '/', $f->getPathname());
                if (preg_match('#/(tests|cypress|node_modules|vendor)/#', $pad) || !preg_match('/\.(php|inc|template)$/', $pad)) {
                    continue;
                }
                $files[substr($pad, strlen(str_replace('\\', '/', $root)) + 1)] = $pad;
            }
        }
        return $files;
    }

    public function testGeenApcuBuitenDeCache(): void
    {
        $fout = [];
        $bestanden = $this->bronbestanden();
        $this->assertTrue(isset($bestanden['src/helpers/Bootstrap.php'], $bestanden['cma/bootstrap.inc']), 'de test leest de bronnen');
        foreach ($bestanden as $rel => $pad) {
            if (in_array($rel, ['src/helpers/Cache.php', 'cma/tools/opcache_reset.php', 'cma/tools/documentation.php'], true)) {
                continue;
            }
            foreach (file($pad) ?: [] as $nr => $regel) {
                if (!preg_match(self::PATROON, $regel)) {
                    continue;
                }
                if ($rel === 'src/helpers/Bootstrap.php' && str_contains($regel, 'application_started')) {
                    continue;
                }
                $fout[] = $rel . ':' . ($nr + 1) . ': ' . trim($regel);
            }
        }
        $this->assertEquals([], $fout, 'APCu rechtstreeks aangeroepen; gebruik Cache::snel() of Cache::geheugenLees()/geheugenBewaar(): ' . implode(' | ', $fout));
    }

    public function testDeTestVindtEenRechtstreekseAanroep(): void
    {
        $this->assertTrue((bool) preg_match(self::PATROON, '$x = apcu_fetch($k);'));
        $this->assertFalse((bool) preg_match(self::PATROON, "function_exists('apcu_fetch')"), 'een controle of de functie bestaat is geen aanroep');
    }
}
