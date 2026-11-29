<?php
/**
 * CmaAutoloaderTest — cma/autoload.php laadt elke Cma\-klasse zichzelf (geen require_once-lijst in bootstrap.inc meer):
 *  - elke klasse, interface, trait en enum in cma/classes/ is te laden met alleen de autoloader (in een eigen proces, zonder bootstrap);
 *  - CMA_CLASSMAP bevat precies de klassen die niet in een bestand met hun eigen naam staan (een nieuwe klasse in een bestaand bestand valt op);
 *  - twee keer laden registreert de loader niet dubbel; een klasse buiten Cma\ wordt genegeerd;
 *  - bootstrap.inc laadt zelf geen klassebestanden meer.
 *
 * Run with: php cma/tests/TestRunner.php CmaAutoloaderTest
 */

require_once __DIR__ . '/TestRunner.php';

class CmaAutoloaderTest extends TestCase
{
    /** @return array<string,string> volledige klassenaam => bestand (relatief aan cma/classes) */
    private function declared(): array
    {
        $root = dirname(__DIR__) . '/classes';
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (substr($f->getFilename(), -4) !== '.php') {
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($root))), '/');
            $t = token_get_all((string) file_get_contents($f->getPathname()));
            $ns = '';
            for ($i = 0, $n = count($t); $i < $n; $i++) {
                if (is_array($t[$i]) && $t[$i][0] === T_NAMESPACE) {
                    $ns = '';
                    for ($j = $i + 1; $j < $n && $t[$j] !== ';' && $t[$j] !== '{'; $j++) {
                        if (is_array($t[$j]) && in_array($t[$j][0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                            $ns .= $t[$j][1];
                        }
                    }
                }
                if (is_array($t[$i]) && in_array($t[$i][0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                    $prev = $i - 1;
                    while ($prev >= 0 && is_array($t[$prev]) && $t[$prev][0] === T_WHITESPACE) {
                        $prev--;
                    }
                    if ($t[$i][0] === T_CLASS && is_array($t[$prev]) && $t[$prev][0] === T_DOUBLE_COLON) {
                        continue;   // Foo::class
                    }
                    for ($j = $i + 1; $j < $n && !(is_array($t[$j]) && $t[$j][0] === T_STRING); $j++) {
                    }
                    if ($j < $n) {
                        $out[($ns !== '' ? $ns . '\\' : '') . $t[$j][1]] = $rel;
                    }
                }
            }
        }
        return $out;
    }

    public function testElkeKlasseLaadtZichzelfZonderBootstrap(): void
    {
        $klassen = array_keys($this->declared());
        $this->assertTrue(count($klassen) >= 60, 'de scan ziet de klassen (' . count($klassen) . ')');
        $root = dirname(__DIR__, 2);
        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . '; require ' . var_export(dirname(__DIR__) . '/autoload.php', true) . ';'
            . '$mis = []; foreach (json_decode(file_get_contents("php://stdin"), true) as $c) {'
            . 'if (!class_exists($c) && !interface_exists($c) && !trait_exists($c) && !enum_exists($c)) { $mis[] = $c; } }'
            . 'echo json_encode($mis);';
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], json_encode($klassen));
        fclose($pipes[0]);
        $uit = stream_get_contents($pipes[1]);
        $fout = stream_get_contents($pipes[2]);
        proc_close($proc);
        $this->assertSame('[]', trim($uit), 'niet te laden met alleen de autoloader: ' . trim($uit) . ' ' . trim($fout));
    }

    public function testDeKlassenlijstKloptMetDeBestanden(): void
    {
        $verwacht = [];
        foreach ($this->declared() as $fqcn => $rel) {
            $kort = strpos($fqcn, 'Cma\\') === 0 ? substr($fqcn, 4) : $fqcn;
            if (str_replace('/', '\\', substr($rel, 0, -4)) !== $kort) {
                $verwacht[$kort] = $rel;
            }
        }
        require_once dirname(__DIR__) . '/autoload.php';
        $map = CMA_CLASSMAP;
        ksort($verwacht);
        ksort($map);
        $this->assertSame($verwacht, $map, 'CMA_CLASSMAP in cma/autoload.php moet precies de klassen bevatten die niet in een bestand met hun eigen naam staan');
    }

    public function testDeLoaderIsIdempotentEnNegeertAndereNamespaces(): void
    {
        require_once dirname(__DIR__) . '/autoload.php';
        $voor = count(spl_autoload_functions());
        include dirname(__DIR__) . '/autoload.php';
        $this->assertSame($voor, count(spl_autoload_functions()), 'een tweede include registreert niets');
        $this->assertFalse(class_exists('Cma\\BestaatNiet'), 'onbekende Cma-klasse: geen fout, gewoon false');
        $this->assertFalse(class_exists('Vreemd\\Naam'), 'andere namespace: genegeerd');
    }

    public function testBootstrapLaadtGeenKlassebestandenMeer(): void
    {
        $b = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        $this->assertSame(0, preg_match_all("#^require_once __DIR__ \\. '/classes/(?!form_constants)#m", $b), 'geen require_once-lijst van klassen');
        $this->assertStringContainsString("require_once __DIR__ . '/autoload.php';", $b);
    }
}
