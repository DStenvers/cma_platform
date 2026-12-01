<?php

declare(strict_types=1);

/**
 * GuidVerseLezingTest — een CMAG die bij de gedeelde (persistente) verbinding niet past maar bij een verse lezing wel, is geen reden om de
 * gebruiker de login te tonen: de persistente Access-verbinding houdt tot ~5 s een oude waarde vast. De gewone route (cookie klopt) kost niets
 * extra, en een echte afwijzing blijft een afwijzing.
 *
 * Run with: php cma/tests/TestRunner.php GuidVerseLezingTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\SecurityHelper;

class GuidVerseLezingTest extends TestCase
{
    private const NIEUW = 'DFF2849F-4F23-4E0B-BB4D-D4C2DACCAB02';
    private const OUD = '11111111-2222-3333-4444-555555555555';

    /** @return array{0:bool,1:int} uitkomst en hoe vaak de verse lezer is aangeroepen */
    private function beslis(string $cookie, ?string $db, ?string $vers): array
    {
        $aantal = 0;
        $klopt = SecurityHelper::guidKloptMetVerseLezing($cookie, $db, static function () use (&$aantal, $vers) {
            $aantal++;
            return $vers;
        });
        return [$klopt, $aantal];
    }

    public function testEenCookieDieKloptKostGeenVerseLezing(): void
    {
        $this->assertSame([true, 0], $this->beslis(self::NIEUW, self::NIEUW, self::OUD));
        $this->assertSame([true, 0], $this->beslis('{' . strtolower(self::NIEUW) . '}', self::NIEUW, null), 'accolades en hoofdletters tellen niet mee');
        $this->assertSame([true, 0], $this->beslis('wat-dan-ook', null, null), 'geen userGUID-kolom: het oude gedrag (niets te vergelijken)');
    }

    public function testEenVerouderdeGedeeldeLezingWordtHersteldDoorEenVerse(): void
    {
        $this->assertSame([true, 1], $this->beslis(self::NIEUW, self::OUD, self::NIEUW), 'de gedeelde verbinding ziet nog de oude GUID, de verse de nieuwe');
        $this->assertSame([true, 1], $this->beslis(self::NIEUW, '', self::NIEUW), 'ook als de gedeelde lezing nog een lege waarde zag');
    }

    public function testEenEchteAfwijzingBlijftEenAfwijzing(): void
    {
        $this->assertSame([false, 1], $this->beslis(self::NIEUW, self::OUD, self::OUD), 'de verse lezing geeft hetzelfde: afgewezen');
        $this->assertSame([false, 1], $this->beslis(self::NIEUW, self::OUD, '22222222-3333-4444-5555-666666666666'), 'de verse GUID is een derde: afgewezen');
        $this->assertSame([false, 1], $this->beslis(self::NIEUW, self::OUD, ''), 'de verse lezing is leeg: afgewezen');
    }

    public function testZonderCookieOfBijEenFoutBlijftHetEenAfwijzing(): void
    {
        $this->assertSame([false, 0], $this->beslis('', self::NIEUW, self::NIEUW), 'geen cookie: geen verse lezing nodig');
        $this->assertSame([false, 0], $this->beslis('{}', self::NIEUW, self::NIEUW), 'een lege cookie in accolades telt als leeg');
        $this->assertSame([false, 1], $this->beslis(self::NIEUW, self::OUD, null), 'een verse lezing die mislukt (null): afgewezen, niet doorgelaten');
    }

    public function testIsLoggedInGebruiktDeVerseLezingAlleenBijEenAfwijzing(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/classes/SecurityHelper.php');
        $this->assertStringContainsString('if (!$guidKlopt && self::guidKloptMetVerseLezing(', $bron, 'alleen als de gewone controle niet klopt');
        $this->assertStringContainsString("Database::newConnection('users')", $bron, 'een nieuwe, niet-persistente verbinding');
    }
}
