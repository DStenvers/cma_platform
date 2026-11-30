<?php
/**
 * SqlProcessorEenKopieTest — op een site staat de CMA twee keer: de kopie in de site (<site>/cma/, geladen door cma/autoload.php) en die in
 * vendor/stenversonline/platform/cma/. SQL::processSQL() (platform) mag de SQL-processor niet uit de vendor-kopie laden terwijl de CMA van de
 * site-kopie draait: dezelfde klasse (Cma\Sql\SqlParseException, ...) komt dan uit twee bestanden en PHP stopt met "Cannot redeclare class".
 * Gevolg op de dev-site na de autoloader (1.59.94): report-query.php?action=getSql gaf 500 en de ontwerper toonde geen SQL.
 *
 * De test bouwt die situatie na: een kopie van cma/ in een tijdelijke map speelt de site-kopie, de repo zelf de vendor-kopie.
 *
 * Run with: php cma/tests/TestRunner.php SqlProcessorEenKopieTest
 */

require_once __DIR__ . '/TestRunner.php';

class SqlProcessorEenKopieTest extends TestCase
{
    private string $map = '';

    public function tearDown(): void
    {
        if ($this->map !== '' && is_dir($this->map)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->map, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->map);
        }
    }

    private function kopieer(string $van, string $naar): void
    {
        @mkdir($naar, 0777, true);
        foreach (scandir($van) ?: [] as $naam) {
            if ($naam === '.' || $naam === '..') {
                continue;
            }
            is_dir($van . '/' . $naam) ? $this->kopieer($van . '/' . $naam, $naar . '/' . $naam) : copy($van . '/' . $naam, $naar . '/' . $naam);
        }
    }

    public function testEenSiteKopieVanDeCmaBotstNietMetDeVendorKopie(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/vendor/autoload.php')) {
            $this->markTestSkipped('vendor/autoload.php ontbreekt');
        }
        $this->map = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_kopie_' . bin2hex(random_bytes(4));
        mkdir($this->map);
        copy(dirname(__DIR__) . '/autoload.php', $this->map . '/autoload.php');
        $this->kopieer(dirname(__DIR__) . '/classes', $this->map . '/classes');

        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . '; require ' . var_export($this->map . '/autoload.php', true) . ';'
            // eerst de platform-kant (SQL::processSQL laadt de processor), dan de CMA van de site-kopie
            . '$sql = App\Library\SQL::processSQL("ACCESS_VIA_ODBC", "SELECT a FROM t WHERE b = true");'
            . '$s = Cma\SqlParser::parse("SELECT a FROM t");'
            . '$r = new ReflectionClass(Cma\SqlProcessor::class);'
            . 'echo "OK|" . (strpos(str_replace("\\\\", "/", $r->getFileName()), ' . var_export(str_replace('\\', '/', $this->map), true) . ') === 0 ? "site" : "vendor") . "|" . $sql;';
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $uit = stream_get_contents($pipes[1]);
        $fout = stream_get_contents($pipes[2]);
        proc_close($proc);

        $this->assertStringNotContainsString('Cannot declare', $uit . $fout, 'dezelfde klasse uit twee bestanden: ' . trim($fout . $uit));
        $this->assertTrue(strpos(trim($uit), 'OK|') === 0, 'het proces draaide door: ' . trim($uit . ' ' . $fout));
        $this->assertTrue(strpos(trim($uit), 'OK|site|') === 0, 'de processor komt uit de site-kopie (de autoloader), niet uit de vendor-kopie: ' . trim($uit));
    }
}
