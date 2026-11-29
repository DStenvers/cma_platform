<?php
/**
 * ComposerJsonTest — composer.json belooft wat de code nodig heeft: PHP 8.1 (FormField is een enum), de extensies die altijd gebruikt
 * worden, extensies als suggestie (niet als eis) en de scripts test/lint.
 *
 * Run with: php cma/tests/TestRunner.php ComposerJsonTest
 */

require_once __DIR__ . '/TestRunner.php';

class ComposerJsonTest extends TestCase
{
    private function json(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testPhpEisIsMinstensAchtPuntEen(): void
    {
        $this->assertSame('>=8.1', $this->json()['require']['php'], 'FormField is een enum: PHP 8.1');
    }

    public function testDeVerplichteExtensiesStaanErin(): void
    {
        foreach (['ext-mbstring', 'ext-json', 'ext-ctype', 'ext-pdo'] as $ext) {
            $this->assertTrue(isset($this->json()['require'][$ext]), $ext);
        }
    }

    public function testOptioneleExtensiesZijnEenSuggestieEnGeenEis(): void
    {
        $j = $this->json();
        foreach (['ext-pdo_odbc', 'ext-apcu', 'ext-curl', 'ext-gd'] as $ext) {
            $this->assertTrue(isset($j['suggest'][$ext]), "$ext als suggestie");
            $this->assertFalse(isset($j['require'][$ext]), "$ext niet verplicht: SQLite-sites en CLI draaien zonder");
        }
    }

    public function testDeScriptsTestEnLintBestaan(): void
    {
        $s = $this->json()['scripts'];
        $this->assertSame(['@php cma/tests/TestRunner.php'], $s['test']);
        $this->assertSame(['@php scripts/lint.php'], $s['lint']);
        $this->assertTrue(is_file(dirname(__DIR__, 2) . '/scripts/lint.php'));
    }

    public function testDeVersieIsEenGeldigeSemver(): void
    {
        $this->assertTrue(preg_match('/^\d+\.\d+\.\d+$/', $this->json()['version']) === 1);
    }
}
