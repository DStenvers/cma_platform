<?php
/**
 * Bootstrap::sessieStartOpties(): wanneer start de sessie alleen-lezen (read_and_close)?
 *
 * Run with: php tests/TestRunner.php SessieStartOptiesTest
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\Bootstrap;

class SessieStartOptiesTest extends TestCase
{
    public function testStandaardUit(): void
    {
        // Op de opdrachtregel is het altijd [], dus hier alleen: uit = open sessie.
        $this->assertEquals([], Bootstrap::sessieStartOpties(false, [], '/index.php'));
    }

    public function testOpdrachtregelNooitAlleenLezen(): void
    {
        // Taken en tests op de opdrachtregel hebben geen andere verzoeken die wachten.
        $this->assertEquals([], Bootstrap::sessieStartOpties(true, [], '/index.php'));
    }

    public function testWebverzoekAlleenLezenBehalveOpenPaden(): void
    {
        $open = ['/profiel/', 'mod'];
        $alleen = ['read_and_close' => true];
        $this->assertEquals($alleen, Bootstrap::sessieStartOpties(true, $open, '/index.php?pageaction=x', 'cgi-fcgi'));
        $this->assertEquals($alleen, Bootstrap::sessieStartOpties(true, $open, '/cma/form/deelnemers', 'cgi-fcgi'), 'de CMA gebruikt Session::set()');
        $this->assertEquals([], Bootstrap::sessieStartOpties(true, $open, '/profiel/profile-edit.php', 'cgi-fcgi'));
        $this->assertEquals([], Bootstrap::sessieStartOpties(true, $open, '/PROFIEL/index.php', 'cgi-fcgi'), 'hoofdletters tellen niet');
        $this->assertEquals([], Bootstrap::sessieStartOpties(true, $open, '/mod/scorm/', 'cgi-fcgi'), 'voorvoegsel zonder slashes');
        $this->assertEquals([], Bootstrap::sessieStartOpties(true, $open, '/profiel', 'cgi-fcgi'), 'de map zelf zonder slash');
        $this->assertEquals($alleen, Bootstrap::sessieStartOpties(true, $open, '/profielfoto.php', 'cgi-fcgi'), 'alleen de map, niet elk pad dat zo begint');
        $this->assertEquals($alleen, Bootstrap::sessieStartOpties(true, $open, '', 'cgi-fcgi'), 'lege REQUEST_URI');
        $this->assertEquals([], Bootstrap::sessieStartOpties(false, $open, '/index.php', 'cgi-fcgi'), 'uit is uit');
    }

    public function testBronGebruiktDeRegel(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../src/helpers/Bootstrap.php');
        $this->assertStringContainsString("'session_alleen_lezen' => false", $src, 'standaard hoort alleen lezen uit te staan');
        $this->assertStringContainsString('session_start(self::sessieStartOpties(', $src, 'initSession() gebruikt de regel niet');
        $tpl = (string) file_get_contents(__DIR__ . '/../../templates/_bootstrap.php.template');
        $this->assertStringContainsString("'session_alleen_lezen' => false", $tpl, 'het sjabloon noemt de instelling niet');
    }

    public function testPlatformSchrijftAlleenViaSession(): void
    {
        // Met session_alleen_lezen gaat een rechtstreekse toewijzing aan $_SESSION stil verloren; Session::set() en de andere
        // schrijvende methoden openen de sessie zelf. Het platform schrijft daarom alleen via Session.
        $wortel = realpath(__DIR__ . '/../..');
        $regel = '/\$_SESSION\s*(\[[^\]]*\]\s*)*(=(?!=)|\[\]\s*=|\+=|\.=)|unset\s*\(\s*\$_SESSION|&\s*\$_SESSION|array_(push|splice|shift|pop)\s*\(\s*\$_SESSION/';
        $fouten = [];
        $gezien = 0;
        foreach (['src', 'cma', 'library'] as $map) {
            $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator("$wortel/$map", FilesystemIterator::SKIP_DOTS),
                fn ($f) => !in_array($f->getFilename(), ['vendor', 'node_modules', 'tests', '.deprecated'], true)
            ));
            foreach ($it as $f) {
                if (!preg_match('/\.(php|inc)$/', $f->getFilename())) { continue; }
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($wortel) + 1));
                if ($rel === 'src/helpers/Session.php') { continue; }
                $gezien++;
                foreach (file($f->getPathname()) as $nr => $r) {
                    if (preg_match('#^\s*(//|\*|/\*|\#)#', $r)) { continue; }
                    if (preg_match($regel, $r)) { $fouten[] = "$rel:" . ($nr + 1) . ': ' . trim($r); }
                }
            }
        }
        $this->assertTrue($gezien > 300, "te weinig bestanden gevonden ($gezien)");
        $this->assertEquals([], $fouten, "rechtstreeks in \$_SESSION geschreven, gebruik Session::set()/remove():\n" . implode("\n", $fouten));
        $this->assertEquals(1, preg_match($regel, "\$_SESSION['a']['b'] = 1;"), 'de zoekregel vindt een geneste toewijzing');
        $this->assertEquals(0, preg_match($regel, "if (\$_SESSION['a'] == 1) {}"), 'de zoekregel laat een vergelijking staan');
    }
}
