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

    public function testFastcgiProcessReuse(): void
    {
        $this->assertSame([], PhpAdvice::warnings('8.4.2', true, true, 4096, null, 100, 5), 'gezond hergebruik (20 req/proces)');
        $this->assertSame([], PhpAdvice::warnings('8.4.2', true, true, 4096, null, 10, 5), 'te weinig requests voor oordeel');
        $this->assertSame([], PhpAdvice::warnings('8.4.2', true, true, 4096, null, 50, 0), 'geen procesaantal = geen melding');

        $w = PhpAdvice::warnings('8.4.2', true, true, 4096, null, 88, 24);
        $this->assertCount(1, $w);
        $this->assertStringContainsString('FastCGI', $w[0]);
        $this->assertStringContainsString('idleTimeout', $w[0]);
        $this->assertStringContainsString('88', $w[0]);
        $this->assertStringContainsString('24', $w[0]);
        $this->assertFalse((bool) preg_match('/<(b|i|strong|em)\b/', $w[0]), 'geen nadruk-tags');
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

    public function testIisOnAWorkstationNamesItsLimit(): void
    {
        $w = PhpAdvice::warnings('8.4.2', true, true, 4096, ['max' => 32, 'php' => 'php-cgi.exe', 'werkstation' => true]);
        $this->assertCount(1, $w);
        $this->assertStringContainsString('3 (Home)', $w[0]);
    }
}
