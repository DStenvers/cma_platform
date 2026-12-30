<?php
/**
 * PhpAdvice — the dashboard's PHP-environment advice for admins and developers.
 *
 *   php cma/tests/TestRunner.php PhpAdviceTest
 */
require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/Services/PhpAdvice.php';

use Cma\Services\PhpAdvice;

class PhpAdviceTest extends TestCase
{
    private function all(string $version): array
    {
        return PhpAdvice::warnings($version, true, true, 4096);
    }

    public function testAHealthyEnvironmentGetsNoAdvice(): void
    {
        $this->assertSame([], $this->all('8.4.2'));
        $this->assertSame([], $this->all('8.3.14'));
    }

    public function testOlderThan8314AdvisesAnUpgradeAndNamesTheOdbcDefect(): void
    {
        $w = $this->all('8.3.11');
        $this->assertCount(1, $w);
        $this->assertStringContainsString('PHP 8.3.11', $w[0]);
        $this->assertStringContainsString('8.3.14', $w[0]);
        $this->assertStringContainsString('PDO_ODBC', $w[0]);
        $this->assertCount(1, $this->all('8.2.30'), '8.2 is older too');
    }

    public function testNoJitAdvice(): void
    {
        // JIT aanzetten gaf zwarte schermen; het dashboard mag er niet meer toe aansporen.
        foreach (PhpAdvice::warnings('8.3.11', false, false, 16) as $w) {
            $this->assertFalse(stripos($w, 'jit') !== false, 'het dashboard noemt de JIT: ' . $w);
        }
        $this->assertFalse(method_exists(PhpAdvice::class, 'jitOn'), 'jitOn() hoort weg te zijn');

        $noOpcache = PhpAdvice::warnings('8.4.2', false, true, 4096);
        $this->assertCount(1, $noOpcache, 'zonder OPcache alleen de OPcache-melding');
        $this->assertStringContainsString('OPcache', $noOpcache[0]);
    }

    public function testApcuAndRealpathCache(): void
    {
        $w = PhpAdvice::warnings('8.4.2', true, false, 16);
        $this->assertCount(2, $w);
        $this->assertStringContainsString('APCu', $w[0]);
        $this->assertStringContainsString('realpath_cache_size', $w[1]);
        $this->assertSame([], PhpAdvice::warnings('8.4.2', true, true, 0), 'an unknown realpath size is not a warning');
    }

    public function testTheDashboardShowsNoProcessReuse(): void
    {
        // Weinig verzoeken per proces kost nauwelijks tijd en vraagt niets van de beheerder: alleen in de check-tabel van de documentatie.
        $dashboard = (string) file_get_contents(__DIR__ . '/../dashboard.php');
        $this->assertStringContainsString('PhpAdvice::warnings(', $dashboard);
        $this->assertFalse(str_contains($dashboard, 'fastcgiSample'), 'het dashboard meet het proceshergebruik niet');
        $this->assertStringContainsString('PhpAdvice::fastcgiSample()', (string) file_get_contents(__DIR__ . '/../tools/documentation.php'));
    }

    public function testNoEmphasisTags(): void
    {
        foreach (PhpAdvice::warnings('8.3.11', false, false, 16) as $w) {
            $this->assertFalse((bool) preg_match('/<(b|i|strong|em)\b/', $w), 'geen nadruk-tags: ' . $w);
        }
    }

    public function testFastCgiMaxInstancesFromTheIisConfiguration(): void
    {
        $xml = '<fastCgi><application fullPath="C:\\PHP\\php-cgi.exe" />'
            . '<application fullPath="C:\\Program Files\\php\\php-cgi.exe" maxInstances="32" activityTimeout="60"></application></fastCgi>';
        $this->assertSame(32, PhpAdvice::fastCgiUitConfig($xml, 'C:\\Program Files\\php\\php-cgi.exe'));
        $this->assertSame(PhpAdvice::FASTCGI_IIS_STANDAARD, PhpAdvice::fastCgiUitConfig($xml, 'c:\\php\\php-cgi.exe'), 'zonder attribuut: de standaard van IIS, hoofdletters tellen niet');
        $this->assertNull(PhpAdvice::fastCgiUitConfig($xml, 'D:\\ander\\php-cgi.exe'), 'een andere PHP: onbekend');
        $this->assertNull(PhpAdvice::fastCgiUitConfig('', 'C:\\PHP\\php-cgi.exe'));
    }

    public function testTooFewFastCgiProcessesIsAdvisedWithTheCommand(): void
    {
        $php = 'C:\\Program Files\\php\\php-cgi.exe';
        $w = PhpAdvice::warnings('8.4.2', true, true, 4096, ['max' => 4, 'php' => $php, 'werkstation' => false]);
        $this->assertCount(1, $w);
        $this->assertStringContainsString('maxInstances', $w[0]);
        $this->assertStringContainsString('standaard van IIS', $w[0]);
        $this->assertStringContainsString('-Value ' . PhpAdvice::FASTCGI_AANBEVOLEN, $w[0]);
        $this->assertStringContainsString(htmlspecialchars("[@fullPath='" . $php . "']"), $w[0], 'het commando noemt deze PHP');
        $this->assertSame([], PhpAdvice::warnings('8.4.2', true, true, 4096, ['max' => 32, 'php' => $php, 'werkstation' => false]));
        $this->assertSame([], PhpAdvice::warnings('8.4.2', true, true, 4096, ['max' => 0, 'php' => $php, 'werkstation' => false]), '0 = IIS bepaalt zelf');
        $this->assertSame([], PhpAdvice::warnings('8.4.2', true, true, 4096, ['max' => null, 'php' => $php, 'werkstation' => false]), 'niet te lezen: geen advies');
        $this->assertSame([], PhpAdvice::warnings('8.4.2', true, true, 4096, null), 'geen IIS: geen advies');
    }

    public function testIisOnAWorkstationIsNotAWarning(): void
    {
        // Er is niets aan te doen; Server informatie noemt de grens.
        $this->assertSame([], PhpAdvice::warnings('8.4.2', true, true, 4096, ['max' => 32, 'php' => 'php-cgi.exe', 'werkstation' => true]));
        $this->assertStringContainsString('3 (Home)', (string) file_get_contents(__DIR__ . '/../tools/tools_serverinfo.php'));
    }
}
