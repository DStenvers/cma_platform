<?php
/**
 * ErrorHandlerHtmlRenderTest — de HTML-foutpagina (ErrorHandler::renderHtmlError) is opgedeeld in kleine methodes (kop, stijlen, diagnose, broncode,
 * debugpaneel met een methode per tabblad, vorige exception en afsluiting). Deze test legt vast dat de onderdelen blijven bestaan en wat ze
 * uitvoeren, en dat renderHtmlError zelf kort blijft. De uitvoer van het geheel is bij de refactor byte-voor-byte vergeleken met de oude uitvoer (php-cgi,
 * zodat ook het debugpaneel meedraaide); hier de CLI-vorm en elk tabblad apart.
 *
 * Run with: php cma/tests/TestRunner.php ErrorHandlerHtmlRenderTest
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\ErrorHandler;

class ErrorHandlerHtmlRenderTest extends TestCase
{
    private function aanroep(string $methode, array $args = []): string
    {
        $m = new \ReflectionMethod(ErrorHandler::class, $methode);
        $m->setAccessible(true);
        $warn = [];
        set_error_handler(static function ($no, $str, $file, $line) use (&$warn) {
            $warn[] = "$str ($line)";
            return true;
        });
        ob_start();
        try {
            $m->invokeArgs(null, $args);
        } finally {
            $uit = (string) ob_get_clean();
            restore_error_handler();
        }
        $this->assertSame([], $warn, "$methode: geen PHP-waarschuwingen");
        return $uit;
    }

    public function testDeCliVormToontKopBroncodeEnAfsluitingZonderDebugpaneel(): void
    {
        $e = new \ErrorException('Waarschuwing <b>x</b> & "y"', 7, E_WARNING, dirname(__DIR__, 2) . '/src/helpers/Str.php', 20);
        $html = $this->aanroep('renderHtmlError', [$e, true]);
        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('<title>Error: Waarschuwing &lt;b&gt;x&lt;/b&gt; &amp; &quot;y&quot;</title>', $html, 'titel is geescapet');
        $this->assertStringContainsString('class="container warning"', $html, 'E_WARNING geeft de klasse warning');
        $this->assertStringContainsString('CMA platform v', $html);
        $this->assertStringContainsString('Source Code', $html);
        $this->assertStringContainsString('id="source-code"', $html);
        $this->assertStringContainsString('function cmaCopyToClipboard', $html, 'de afsluiting met de kopieerhulp');
        $this->assertTrue(str_ends_with(rtrim($html), '</html>'), 'de pagina sluit af');
        $this->assertStringNotContainsString('id="stack-tab"', $html, 'het debugpaneel is er alleen buiten de CLI');
    }

    public function testEenVorigeExceptionKomtOokInDePagina(): void
    {
        $html = $this->aanroep('renderHtmlError', [new \RuntimeException('Buitenste', 3, new \LogicException('Binnenste fout')), false]);
        $this->assertStringContainsString('Binnenste fout', $html);
        $this->assertStringContainsString('class="container error"', $html);
    }

    public function testDeStijlenZijnEenVasteTekstInEenEigenMethode(): void
    {
        $css = $this->aanroep('renderErrorPageStyles');
        $this->assertTrue(strlen($css) > 5000, 'de stijlen');
        $this->assertStringContainsString('.container', $css);
        $this->assertStringNotContainsString('<style', $css, 'de <style>-tags staan in de kop, niet in de stijlen');
        $this->assertSame($css, $this->aanroep('renderErrorPageStyles'), 'altijd dezelfde tekst');
    }

    /** @return array<string,string> methode => het id van het tabblad dat hij opent of vult */
    private function tabbladen(): array
    {
        return [
            'renderDebugStackTab' => 'stack',
            'renderDebugRequestTab' => 'request',
            'renderDebugServerTab' => 'server',
            'renderDebugCookiesTab' => 'cookies',
            'renderDebugSessionTab' => 'session',
            'renderDebugOdbcTab' => 'odbc',
            'renderDebugPhpInfoTab' => 'phpinfo',
        ];
    }

    public function testElkDebugtabbladGeeftZijnEigenHtmlZonderWaarschuwingen(): void
    {
        // De tabbladen openen elkaar mid-HTML (het ene echo sluit het vorige tabblad en opent het volgende): samen moeten ze alle ids bevatten
        $alles = $this->aanroep('renderDebugTabButtons');
        foreach ($this->tabbladen() as $methode => $id) {
            $args = $methode === 'renderDebugStackTab' ? [new \RuntimeException('x')] : [];
            $html = $this->aanroep($methode, $args);
            $this->assertTrue(strlen($html) > 50, "$methode geeft HTML");
            $alles .= $html;
        }
        $ini = $this->aanroep('renderDebugPhpIniTab', [true]);
        $this->assertStringContainsString('phpini-tab', $ini);
        $this->assertStringContainsString('memory_limit', $ini, 'de belangrijke directives');
        $alles .= $ini;
        foreach (array_values($this->tabbladen()) as $id) {
            $this->assertStringContainsString('id="' . $id . '-tab"', $alles, "tabblad $id");
        }
        $this->assertStringContainsString('showTab(\'stack\')', $alles, 'de tabknoppen');
    }

    public function testElkeOnderdeelMethodeBestaat(): void
    {
        foreach (['renderErrorPageHead', 'renderErrorPageStyles', 'renderErrorDiagnostics', 'renderErrorSourceCard', 'renderErrorDebugPanel', 'renderErrorPreviousAndFooter',
            'renderDebugTabButtons', 'renderDebugStackTab', 'renderDebugRequestTab', 'renderDebugServerTab', 'renderDebugCookiesTab', 'renderDebugSessionTab',
            'renderDebugOdbcTab', 'renderDebugPhpIniTab', 'renderDebugPhpInfoTab', 'renderDebugEnvFileTab', 'renderDebugDbTestTab', 'renderDebugFilesystemTab',
            'renderDebugLogsTab'] as $m) {
            $this->assertTrue(method_exists(ErrorHandler::class, $m), $m);
        }
    }

    public function testRenderHtmlErrorBlijftKort(): void
    {
        $r = new \ReflectionMethod(ErrorHandler::class, 'renderHtmlError');
        $lengte = $r->getEndLine() - $r->getStartLine() + 1;
        $this->assertTrue($lengte <= 100, "renderHtmlError is $lengte regels; hij was 1827 en hoort alleen nog de onderdelen aan te roepen");
        $rd = new \ReflectionMethod(ErrorHandler::class, 'renderErrorDebugPanel');
        $this->assertTrue($rd->getEndLine() - $rd->getStartLine() + 1 <= 60, 'het debugpaneel roept alleen de tabbladen aan');
    }
}
