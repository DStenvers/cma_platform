<?php
/**
 * Elk PHP-bestand van het platform (cma/, library/, src/) moet te parsen zijn. php -l per bestand is traag; token_get_all()
 * met TOKEN_PARSE geeft dezelfde ParseError binnen dit proces. Vangt o.a. een JS-string met enkele quotes binnen een
 * PHP-string met enkele quotes (tools_dbsummary.php gaf daardoor een 500 terwijl de rest van de suite groen was).
 *
 * Run with: php tests/TestRunner.php PhpSyntaxTest
 */
require_once __DIR__ . '/TestRunner.php';

class PhpSyntaxTest extends TestCase
{
    public function testElkPhpBestandIsTeParsen(): void
    {
        $root = dirname(__DIR__, 2);
        $fouten = [];
        $aantal = 0;
        foreach (['cma', 'library', 'src'] as $map) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $map, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $pad = str_replace('\\', '/', $f->getPathname());
                // Relatief aan de wortel: in een site staat het hele pakket zelf onder vendor/
                $rel = substr($pad, strlen(str_replace('\\', '/', $root)) + 1);
                if (!preg_match('/\.(php|inc)$/', $rel) || preg_match('#(^|/)(node_modules|vendor|cypress|\.cache)/#', $rel)) {
                    continue;
                }
                $aantal++;
                try {
                    token_get_all((string) file_get_contents($pad), TOKEN_PARSE);
                } catch (\ParseError $e) {
                    $fouten[] = $rel . ':' . $e->getLine() . ' ' . $e->getMessage();
                }
            }
        }
        $this->assertTrue($aantal > 100, 'te weinig bestanden gevonden: ' . $aantal);
        $this->assertSame([], $fouten, "Niet te parsen:\n" . implode("\n", $fouten));
    }
}
