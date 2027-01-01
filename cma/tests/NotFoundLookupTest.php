<?php
/**
 * NotFoundLookupTest — een onbekend adres dat de CMA wel kent (Marketing URL of
 * de waarde van een directory-veld) leidt naar de juiste pagina.
 *
 *   php cma/tests/TestRunner.php NotFoundLookupTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Services\NotFoundLookup;

class NotFoundLookupTest extends TestCase
{
    public function testDoelVanEenMarketingUrl(): void
    {
        $this->assertSame('/?pageID=39', NotFoundLookup::target(" /?pageID=39   "));
        $this->assertSame('https://www.voorbeeld.nl/route', NotFoundLookup::target('https://www.voorbeeld.nl/route'));
        $this->assertSame('https://www.voorbeeld.nl/x', NotFoundLookup::target('www.voorbeeld.nl/x'));
        $this->assertSame('/pagina/39', NotFoundLookup::target('pagina/39'));
        $this->assertSame('/xSet-Cookie:%20a', NotFoundLookup::target("/x\r\nSet-Cookie: a"));
        $this->assertSame('', NotFoundLookup::target('   '));
    }

    public function testEigenDomeinWordtEenPadOpDezeSite(): void
    {
        foreach (['http://www.site.nl/pagina/39', 'https://site.nl/pagina/39', 'HTTPS://WWW.Site.nl/pagina/39', 'www.site.nl/pagina/39', 'https://www.site.nl//pagina/39'] as $adres) {
            $this->assertSame('/pagina/39', NotFoundLookup::target($adres, 'site.nl'), $adres);
        }
        $this->assertSame('/', NotFoundLookup::target('https://www.site.nl', 'www.site.nl'));
        $this->assertSame('/?ID=4', NotFoundLookup::target('https://www.site.nl?ID=4', 'site.nl'));
        foreach (['https://www.youtube.com/watch?v=1', 'http://big.site.nl/x', 'https://www.site.nl.ander.nl/x', 'https://mijnsite.nl/x'] as $adres) {
            $this->assertSame($adres, NotFoundLookup::target($adres, 'site.nl'), $adres);
        }
        $this->assertSame('https://www.site.nl/x', NotFoundLookup::target('https://www.site.nl/x', ''));
    }

    public function testAdresOfPagina(): void
    {
        $this->assertTrue(NotFoundLookup::isUrl('/opleiding/12'));
        $this->assertTrue(NotFoundLookup::isUrl('https://voorbeeld.nl/a?b=1'));
        $this->assertFalse(NotFoundLookup::isUrl('<h1>Titel</h1>'));
        $this->assertFalse(NotFoundLookup::isUrl('/a b <b>'));
    }

    public function testGeenLusNaarHetzelfdeAdres(): void
    {
        $this->assertTrue(NotFoundLookup::isSamePath('https://site.nl/Route/', 'route', 'site.nl'));
        $this->assertTrue(NotFoundLookup::isSamePath('/route', 'route', 'site.nl'));
        $this->assertFalse(NotFoundLookup::isSamePath('https://ander.nl/route', 'route', 'site.nl'));
        $this->assertFalse(NotFoundLookup::isSamePath('/route?a=1', 'route', 'site.nl'));
        $this->assertFalse(NotFoundLookup::isSamePath('/contact', 'route', 'site.nl'));
    }

    public function testOngeldigPadZoektNiets(): void
    {
        foreach (['', '/', '/?a=1', "/a%0d%0ab", '/' . str_repeat('a', 300)] as $pad) {
            $this->assertNull(NotFoundLookup::find($pad), $pad);
        }
    }

    public function testSjabloonLaadtDeZoekerNaHackguardEnVoorHetLog(): void
    {
        $s = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/404.php.template');
        $this->assertTrue(strpos($s, 'hackguard.inc') < strpos($s, "require __DIR__ . '/cma/notfound_lookup.inc'"));
        $this->assertTrue(strpos($s, "require __DIR__ . '/cma/notfound_lookup.inc'") < strpos($s, 'file_put_contents'));
    }
}
