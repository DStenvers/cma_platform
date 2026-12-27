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
        $fouten = [];
        $bestanden = $this->platformBestanden(['cma', 'library', 'src'], 'php|inc', ['node_modules', 'vendor', 'cypress', '.cache']);
        $aantal = count($bestanden);
        foreach ($bestanden as $rel => $pad) {
            try {
                token_get_all((string) file_get_contents($pad), TOKEN_PARSE);
            } catch (\ParseError $e) {
                $fouten[] = $rel . ':' . $e->getLine() . ' ' . $e->getMessage();
            }
        }
        $this->assertTrue($aantal > 100, 'te weinig bestanden gevonden: ' . $aantal);
        $this->assertSame([], $fouten, "Niet te parsen:\n" . implode("\n", $fouten));
    }
}
