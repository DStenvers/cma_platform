<?php
/**
 * Lightweight PHPUnit-compatible Test Runner
 *
 * Runs test classes that follow PHPUnit conventions (setUp, test* methods, assertions)
 * without requiring PHPUnit's DOM/XML dependencies.
 *
 * Usage: php tests/TestRunner.php [TestClass] [--filter=methodName]
 */

class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;
    private int $errors = 0;
    private int $skipped = 0;
    private array $failures = [];
    private array $skips = [];
    private float $startTime;

    /**
     * A test file is "script style" when it does not declare a <Name>Test class:
     * it runs its assertions at include time and exits. Those cannot share this
     * process — they declare stub classes/functions that collide with the real
     * ones another test already loaded (PageLevelsTest stubs Cma\SecurityHelper),
     * and their exit() would abort the whole suite. They run isolated instead.
     */
    public static function isScriptStyle(string $file): bool
    {
        $src = (string) file_get_contents($file);
        return !preg_match('/^\s*(final\s+)?class\s+\w+Test\s/m', $src);
    }

    public function run(array $testFiles, ?string $filter = null): int
    {
        $this->startTime = microtime(true);

        $scriptFiles = array_filter($testFiles, [self::class, 'isScriptStyle']);
        $testFiles   = array_diff($testFiles, $scriptFiles);

        $classesBefore = get_declared_classes();

        foreach ($testFiles as $file) {
            require_once $file;
        }

        // Find only newly declared test classes
        $classesAfter = get_declared_classes();
        $newClasses = array_diff($classesAfter, $classesBefore);
        $testClasses = array_filter($newClasses, fn($c) => str_ends_with($c, 'Test') && $c !== 'TestRunner');

        foreach ($testClasses as $className) {
            $this->runTestClass($className, $filter);
        }

        foreach ($scriptFiles as $file) {
            $this->runScriptTest($file);
        }

        $this->printResults();
        return $this->failed + $this->errors > 0 ? 1 : 0;
    }

    /**
     * Run a script-style test in its own PHP process; its exit code is the verdict.
     * Counts as one test — the file prints its own per-assertion detail.
     */
    private function runScriptTest(string $file): void
    {
        $name = basename($file, '.php');
        echo "\n{$name} (isolated)\n";

        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1';
        exec($cmd, $lines, $exitCode);
        $output = trim(implode("\n", $lines));

        if ($exitCode === 0) {
            $this->passed++;
            echo "  \033[32m✓\033[0m " . str_replace("\n", "\n    ", $output) . "\n";
        } else {
            $this->failed++;
            $this->failures[] = "{$name}: exit {$exitCode}\n     " . str_replace("\n", "\n     ", $output);
            echo "  \033[31m✗\033[0m exit {$exitCode}\n    " . str_replace("\n", "\n    ", $output) . "\n";
        }
    }

    private function runTestClass(string $className, ?string $filter): void
    {
        $ref = new ReflectionClass($className);
        $methods = $ref->getMethods(ReflectionMethod::IS_PUBLIC);
        $testMethods = array_filter($methods, fn($m) => str_starts_with($m->getName(), 'test'));

        if (empty($testMethods)) return;

        echo "\n{$className}\n";

        foreach ($testMethods as $method) {
            $name = $method->getName();
            if ($filter && !str_contains($name, $filter)) continue;

            $instance = new $className();

            try {
                // setUp hoort bij de test: overslaan of een fout daarin geldt voor deze test, niet voor de hele run
                if ($ref->hasMethod('setUp')) {
                    $instance->setUp();
                }
                $instance->$name();
                $this->passed++;
                echo "  \033[32m✓\033[0m {$name}\n";
            } catch (TestSkipped $e) {
                $this->skipped++;
                $this->skips[] = "{$className}::{$name}: {$e->getMessage()}";
                echo "  \033[33m↷\033[0m {$name} — overgeslagen: {$e->getMessage()}\n";
            } catch (AssertionError $e) {
                $this->failed++;
                $this->failures[] = "{$className}::{$name}: {$e->getMessage()}";
                echo "  \033[31m✗\033[0m {$name}\n    {$e->getMessage()}\n";
            } catch (Throwable $e) {
                $this->errors++;
                $this->failures[] = "{$className}::{$name}: [ERROR] {$e->getMessage()}";
                echo "  \033[31m✗\033[0m {$name}\n    [ERROR] {$e->getMessage()}\n";
            }

            // Call tearDown if exists
            if ($ref->hasMethod('tearDown')) {
                $instance->tearDown();
            }
        }
    }

    private function printResults(): void
    {
        $elapsed = round(microtime(true) - $this->startTime, 3);
        $total = $this->passed + $this->failed + $this->errors + $this->skipped;

        echo "\n" . str_repeat('-', 60) . "\n";
        echo "Tests: {$total}, Passed: \033[32m{$this->passed}\033[0m";
        if ($this->failed > 0) echo ", Failed: \033[31m{$this->failed}\033[0m";
        if ($this->errors > 0) echo ", Errors: \033[31m{$this->errors}\033[0m";
        if ($this->skipped > 0) echo ", Skipped: \033[33m{$this->skipped}\033[0m";
        echo " ({$elapsed}s)\n";

        if (!empty($this->skips)) {
            echo "\nOvergeslagen (niet gedraaid — geen pass):\n";
            foreach ($this->skips as $i => $msg) {
                echo "  " . ($i + 1) . ") {$msg}\n";
            }
        }

        if (!empty($this->failures)) {
            echo "\nFailures:\n";
            foreach ($this->failures as $i => $msg) {
                echo "  " . ($i + 1) . ") {$msg}\n";
            }
        }
    }
}

/**
 * Thrown by TestCase::markTestSkipped(). A skipped test is NOT a pass — it is
 * counted and printed separately so an environment gap (a missing PHP
 * extension, say) can never read as green coverage.
 */
class TestSkipped extends Exception {}

/**
 * Base test case with assertion methods (PHPUnit-compatible API)
 */
class TestCase
{
    /** Abort this test as "not run here", with the reason shown in the output. */
    protected function markTestSkipped(string $reason): void
    {
        throw new TestSkipped($reason);
    }

    /**
     * Laad functies uit een bestand dat zelf niet te includen is (het heeft een site of de bootstrap nodig): van "function <naam>(" tot
     * de eerste regel die alleen "}" is. Eerst de regeleinden gelijk: composer haalt het platform op Windows met git binnen
     * (core.autocrlf), dan heeft een bijgewerkt bestand CRLF en vond een zoekactie op "\n}\n" niets of het verkeerde einde.
     */
    protected static function laadFuncties(string $bestand, string ...$namen): void
    {
        $bron = str_replace("\r\n", "\n", (string) file_get_contents($bestand));
        foreach ($namen as $naam) {
            if (function_exists($naam)) {
                continue;
            }
            if (!preg_match('/^function ' . preg_quote($naam, '/') . '\(.*?^}$/ms', $bron, $m)) {
                throw new \RuntimeException("functie $naam niet gevonden in " . basename($bestand));
            }
            eval($m[0]);
        }
    }

    /**
     * De bronbestanden van het platform onder $mappen (ten opzichte van de wortel van het platform), als pad binnen de wortel => volledig
     * pad, met '/' als scheiding, gesorteerd. De mappen in $overslaan tellen alleen binnen de wortel: in een site staat het hele platform
     * zelf onder vendor/ (vendor/stenversonline/platform), en een filter op het volledige pad sloeg daar elk bestand over, zodat de test
     * niets las en toch slaagde. Vindt hij niets, dan faalt de test: een controle die niets las, zegt niets.
     *
     * @param string[] $mappen    bv. ['src', 'cma']
     * @param string   $soorten   de extensies, bv. 'php|inc'
     * @param string[] $overslaan mapnamen die nergens in het pad binnen de wortel mogen staan
     * @return array<string, string>
     */
    protected function platformBestanden(array $mappen, string $soorten, array $overslaan = ['tests', 'vendor', 'node_modules']): array
    {
        $wortel = str_replace('\\', '/', dirname(__DIR__, 2));
        $weg = '#(^|/)(' . implode('|', array_map(static fn(string $m): string => preg_quote($m, '#'), $overslaan)) . ')/#';
        $uit = [];
        foreach ($mappen as $map) {
            if (!is_dir($wortel . '/' . $map)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($wortel . '/' . $map, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($it as $f) {
                $pad = str_replace('\\', '/', $f->getPathname());
                $rel = substr($pad, strlen($wortel) + 1);
                if (!preg_match('/\.(' . $soorten . ')$/', $rel) || ($overslaan !== [] && preg_match($weg, $rel))) {
                    continue;
                }
                $uit[$rel] = $pad;
            }
        }
        ksort($uit);
        $this->assertNotEmpty($uit, 'geen bronbestanden gevonden in ' . implode(', ', $mappen) . ' van ' . $wortel);
        return $uit;
    }

    /** Skip unless every named PHP extension is loaded. */
    protected function requireExtensions(string ...$extensions): void
    {
        $missing = array_values(array_filter($extensions, fn($e) => !extension_loaded($e)));
        if ($missing !== []) {
            $this->markTestSkipped('vereist PHP-extensie(s): ' . implode(', ', $missing));
        }
    }

    protected function assertEquals($expected, $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            $msg = $message ?: "Expected " . var_export($expected, true) . ", got " . var_export($actual, true);
            throw new AssertionError($msg);
        }
    }

    protected function assertSame($expected, $actual, string $message = ''): void
    {
        $this->assertEquals($expected, $actual, $message);
    }

    protected function assertTrue($value, string $message = ''): void
    {
        if ($value !== true) {
            throw new AssertionError($message ?: "Expected true, got " . var_export($value, true));
        }
    }

    protected function assertFalse($value, string $message = ''): void
    {
        if ($value !== false) {
            throw new AssertionError($message ?: "Expected false, got " . var_export($value, true));
        }
    }

    protected function assertNull($value, string $message = ''): void
    {
        if ($value !== null) {
            throw new AssertionError($message ?: "Expected null, got " . var_export($value, true));
        }
    }

    protected function assertNotNull($value, string $message = ''): void
    {
        if ($value === null) {
            throw new AssertionError($message ?: "Expected non-null value");
        }
    }

    protected function assertEmpty($value, string $message = ''): void
    {
        if (!empty($value)) {
            throw new AssertionError($message ?: "Expected empty, got " . var_export($value, true));
        }
    }

    protected function assertNotEmpty($value, string $message = ''): void
    {
        if (empty($value)) {
            throw new AssertionError($message ?: "Expected non-empty value");
        }
    }

    protected function assertCount(int $expected, $array, string $message = ''): void
    {
        $actual = is_countable($array) ? count($array) : 0;
        if ($expected !== $actual) {
            throw new AssertionError($message ?: "Expected count {$expected}, got {$actual}");
        }
    }

    protected function assertContains($needle, array $haystack, string $message = ''): void
    {
        if (!in_array($needle, $haystack, true)) {
            throw new AssertionError($message ?: var_export($needle, true) . " not found in array");
        }
    }

    protected function assertStringContainsString(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new AssertionError($message ?: "'{$needle}' not found in '{$haystack}'");
        }
    }

    protected function assertStringNotContainsString(string $needle, string $haystack, string $message = ''): void
    {
        if (str_contains($haystack, $needle)) {
            throw new AssertionError($message ?: "'{$needle}' should NOT appear in '{$haystack}'");
        }
    }

    protected function assertNotEquals($expected, $actual, string $message = ''): void
    {
        if ($expected === $actual) {
            throw new AssertionError($message ?: "Expected value NOT to equal " . var_export($expected, true));
        }
    }

    protected function assertGreaterThan($expected, $actual, string $message = ''): void
    {
        if ($actual <= $expected) {
            throw new AssertionError($message ?: "Expected > {$expected}, got {$actual}");
        }
    }

    protected function assertLessThan($expected, $actual, string $message = ''): void
    {
        if ($actual >= $expected) {
            throw new AssertionError($message ?: "Expected < {$expected}, got {$actual}");
        }
    }

    protected function assertIsArray($value, string $message = ''): void
    {
        if (!is_array($value)) {
            throw new AssertionError($message ?: "Expected array, got " . gettype($value));
        }
    }

    protected function assertIsString($value, string $message = ''): void
    {
        if (!is_string($value)) {
            throw new AssertionError($message ?: "Expected string, got " . gettype($value));
        }
    }

    protected function assertArrayHasKey($key, array $array, string $message = ''): void
    {
        if (!array_key_exists($key, $array)) {
            throw new AssertionError($message ?: "Array does not have key '{$key}'");
        }
    }

    protected function assertMatchesRegularExpression(string $pattern, string $string, string $message = ''): void
    {
        if (!preg_match($pattern, $string)) {
            throw new AssertionError($message ?: "'{$string}' does not match pattern '{$pattern}'");
        }
    }
}

if (!class_exists('AssertionError')) {
    class AssertionError extends \Error {}
}

/**
 * De Composer-autoloader voor de tests, of null. Drie indelingen: een site die composer in cma/ draaide (cma/vendor/autoload.php), de
 * platformrepo (vendor/autoload.php naast cma/), en het pakket in een site (vendor/stenversonline/platform/cma/tests): dan de autoloader
 * van de site, vendor/autoload.php. Een test die een eigen PHP-proces start, geeft deze door (LocalHttpServer als CMA_TEST_AUTOLOAD).
 */
function cma_test_autoload(): ?string
{
    $cma = dirname(__DIR__);
    foreach ([$cma . '/vendor/autoload.php', dirname($cma) . '/vendor/autoload.php', dirname($cma, 3) . '/autoload.php'] as $kandidaat) {
        if (is_file($kandidaat)) {
            return $kandidaat;
        }
    }
    return null;
}

/** Laadt de autoloader van cma_test_autoload(), als die er is. */
function cma_test_laad_autoload(): void
{
    $autoload = cma_test_autoload();
    if ($autoload !== null) {
        require_once $autoload;
    }
}

/**
 * Draaien de tests in het pakket van een site (vendor/stenversonline/platform)? Daar zet een checkout de wijzigingstijden in willekeurige
 * volgorde, dus zegt een .min die ouder lijkt dan zijn bron niets: beide komen uit dezelfde commit.
 */
function cma_test_in_pakket(): bool
{
    return cma_test_autoload() === dirname(__DIR__, 4) . '/autoload.php';
}

// --- CLI entry point ---
if (php_sapi_name() === 'cli' && realpath($argv[0]) === realpath(__FILE__)) {
    // De autoloader in elk van de drie indelingen (cma_test_autoload()); in het pakket van een site staan src/ en templates/ naast cma/.
    $baseDir = dirname(__DIR__);
    $autoload = cma_test_autoload();
    if ($autoload === null) {
        fwrite(STDERR, "ERROR: No vendor/autoload.php found. Run `composer install` in cma/ or in the repo root.\n");
        exit(2);
    }
    require_once $autoload;
    // The Cma\ classes, as bootstrap.inc and index.php load them; without it a test only passes when an earlier one loaded its classes.
    require_once $baseDir . '/autoload.php';

    $filter = null;
    $specificTest = null;

    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--filter=')) {
            $filter = substr($arg, 9);
        } else {
            $specificTest = $arg;
        }
    }

    // Collect test files
    $testDir = __DIR__;
    if ($specificTest) {
        $file = $testDir . '/' . $specificTest;
        if (!str_ends_with($file, '.php')) $file .= '.php';
        if (!file_exists($file)) {
            echo "Test file not found: {$file}\n";
            exit(1);
        }
        $files = [$file];
    } else {
        $files = glob($testDir . '/*Test.php');
        // No exclusions: script-style files (SqlParserTest, QueryBuilderTest,
        // PageLevelsTest) are detected in run() and executed in their own process.
    }

    $runner = new TestRunner();
    exit($runner->run($files, $filter));
}
