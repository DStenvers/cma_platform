<?php
/**
 * App\Library\ErrorDigest: het foutenoverzicht van één dag (de pure helft: soort, groeperen, de mail). Het versturen (merkbestand, Email)
 * is niet gedekt; dat draait cma/foutenoverzicht.php.
 *
 *   php cma/tests/TestRunner.php ErrorDigestTest
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\ErrorDigest;

class ErrorDigestTest extends TestCase
{
    public function testSoortVanEenRegel(): void
    {
        $this->assertSame(ErrorDigest::FOUT, ErrorDigest::soort('PHP Fatal error:  Uncaught Error: x in a.php:3'));
        $this->assertSame(ErrorDigest::FOUT, ErrorDigest::soort('[SQL ERROR] SQLSTATE[42000]: Syntax error'));
        $this->assertSame(ErrorDigest::FOUT, ErrorDigest::soort('[FOUTMELDING] Er is een probleem met een SQL'));
        $this->assertSame(ErrorDigest::FOUT, ErrorDigest::soort('RuntimeException: kapot in x.php:12 (URL: /a)'));
        $this->assertSame(ErrorDigest::FOUT, ErrorDigest::soort('App\\Library\\DatabaseException: weg in x.php:12'));
        $this->assertSame(ErrorDigest::WAARSCHUWING, ErrorDigest::soort('PHP 2: Undefined array key "regId" in x.inc on line 448'));
        $this->assertSame(ErrorDigest::MELDING, ErrorDigest::soort('PHP 8192: Creation of dynamic property is deprecated'));
        $this->assertSame(ErrorDigest::LOGREGEL, ErrorDigest::soort('index_mijn: database niet te gebruiken'));
    }

    public function testGroepeertPerMeldingZonderCijfersEnSlaatVervolgregelsOver(): void
    {
        $s = ErrorDigest::vatPhpSamen([
            '[27-Dec-2026 09:00:01 Europe/Amsterdam] PHP 2: Undefined array key "regId" in x.inc on line 448',
            '[27-Dec-2026 10:15:00 Europe/Amsterdam] PHP 2: Undefined array key "regId" in x.inc on line 448',
            '[27-Dec-2026 11:00:00 Europe/Amsterdam] [rolbeperking] voortgang: LoginType=2224, docentID=4328',
            '[27-Dec-2026 12:00:00 Europe/Amsterdam] [rolbeperking] voortgang: LoginType=8301, docentID=12',
            '[27-Dec-2026 13:00:00 Europe/Amsterdam] [SQL ERROR] SQLSTATE[42000]: Syntaxisfout',
            'Stack trace:',
            '#0 C:\\site\\x.php(111): include()',
            '',
        ]);
        $this->assertSame(5, $s['totaal'], 'de stack trace telt niet mee');
        $this->assertCount(3, $s['groepen']);
        $this->assertSame(ErrorDigest::FOUT, $s['groepen'][0]['soort'], 'fouten bovenaan, ook met minder keer');
        $this->assertSame(1, $s['groepen'][0]['aantal']);
        $this->assertSame(ErrorDigest::WAARSCHUWING, $s['groepen'][1]['soort']);
        $this->assertSame(2, $s['groepen'][1]['aantal']);
        $this->assertSame('09:00:01', $s['groepen'][1]['eerste']);
        $this->assertSame('10:15:00', $s['groepen'][1]['laatste']);
        $this->assertSame(2, $s['groepen'][2]['aantal'], 'verschillende id\'s zijn dezelfde melding');
        $this->assertStringContainsString('docentID=4328', $s['groepen'][2]['melding'], 'het eerste voorbeeld blijft');
    }

    public function testOngeldigeUtf8UitAccessBreektNiets(): void
    {
        $s = ErrorDigest::vatPhpSamen(["[27-Dec-2026 09:00:00 Europe/Amsterdam] [SQL ERROR] De query moet minimaal \xE9\xE9n uitvoer"]);
        $this->assertSame(1, $s['totaal']);
        $this->assertTrue(mb_check_encoding($s['groepen'][0]['melding'], 'UTF-8'));
        $mail = ErrorDigest::maakMail('2026-12-27', 'test', $s, ErrorDigest::vatJsSamen([]));
        $this->assertStringContainsString('De query moet minimaal', $mail['html']);
    }

    public function testJavascriptfoutenPerMelding(): void
    {
        $js = ErrorDigest::vatJsSamen([
            ['error_message' => 'x is not defined', 'page_url' => 'https://s/a', 'datestamp' => '2026-12-27 10:00:00'],
            ['error_message' => 'x is not defined', 'page_url' => 'https://s/b', 'datestamp' => '2026-12-27 08:00:00'],
            ['error_message' => '', 'page_url' => '', 'datestamp' => '2026-12-27 09:00:00'],
        ]);
        $this->assertSame(3, $js['totaal']);
        $this->assertSame(2, $js['groepen'][0]['aantal']);
        $this->assertSame('08:00:00', $js['groepen'][0]['eerste']);
        $this->assertSame('10:00:00', $js['groepen'][0]['laatste']);
        $this->assertSame('https://s/a', $js['groepen'][0]['pagina']);
        $this->assertSame('(geen melding)', $js['groepen'][1]['melding']);
    }

    public function testDeMailNoemtDeDagInWoordenEnTeltFouten(): void
    {
        $php = ErrorDigest::vatPhpSamen([
            '[27-Dec-2026 09:00:00 Europe/Amsterdam] [SQL ERROR] kapot',
            '[27-Dec-2026 09:01:00 Europe/Amsterdam] PHP 2: Undefined variable $x',
        ]);
        $js = ErrorDigest::vatJsSamen([['error_message' => 'y <b>', 'page_url' => 'https://s/c', 'datestamp' => '2026-12-27 10:00:00']]);
        $mail = ErrorDigest::maakMail('2026-12-27', 'test-mijn.rino.nl', $php, $js);
        $this->assertSame('Foutenoverzicht test-mijn.rino.nl van 27 december 2026: 2 fouten, 1 andere melding', $mail['onderwerp']);
        $this->assertStringContainsString('Fouten (1)', $mail['html']);
        $this->assertStringContainsString('Waarschuwingen (1)', $mail['html']);
        $this->assertStringContainsString('JavaScript-fouten in de browser (1)', $mail['html']);
        $this->assertStringContainsString('y &lt;b&gt;', $mail['html'], 'een melding wordt ge-escapet');
        $this->assertFalse(strpos($mail['html'], 'Meldingen (verouderd') !== false, 'een lege soort staat er niet');
    }

    public function testEenDagZonderFouten(): void
    {
        $mail = ErrorDigest::maakMail('2027-01-01', 'test', ErrorDigest::vatPhpSamen([]), ErrorDigest::vatJsSamen([]));
        $this->assertSame('Foutenoverzicht test van 1 januari 2027: 0 fouten', $mail['onderwerp']);
        $this->assertStringContainsString('Geen fouten of meldingen.', $mail['html']);
    }

    public function testMeerDanHetMaximumWordtAlleenGeteld(): void
    {
        $regels = [];
        for ($i = 0; $i < ErrorDigest::MAX_PER_SOORT + 3; $i++) {
            $regels[] = '[27-Dec-2026 09:00:00 Europe/Amsterdam] eigen regel ' . str_repeat('a', $i + 1);
        }
        $mail = ErrorDigest::maakMail('2026-12-27', 'test', ErrorDigest::vatPhpSamen($regels), ErrorDigest::vatJsSamen([]));
        $this->assertStringContainsString('En nog 3 andere meldingen (3 keer).', $mail['html']);
    }
}
