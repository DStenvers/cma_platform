<?php

declare(strict_types=1);

/**
 * FormIdResolverTest — de enige plek waar een numeriek formulier-id een JSON-formuliernaam wordt: bekend, onbekend, niet-numeriek, spaties, negatief,
 * nul, leeg, een groot getal en een array; de opzoeking gebeurt één keer per id; forApi() voor de API-ingangen.
 *
 * Run with: php cma/tests/TestRunner.php FormIdResolverTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Context;
use Cma\FormIdResolver;

class FormIdResolverTest extends TestCase
{
    private int $opgezocht = 0;

    private function resolver(): FormIdResolver
    {
        $this->opgezocht = 0;
        return new FormIdResolver(Context::forTest(), function (int $id): ?string {
            $this->opgezocht++;
            return [64 => 'users', 75 => 'opleidingen_deelnemers', 76 => ''][$id] ?? null;
        });
    }

    public function testEenBekendIdGeeftDeFormuliernaam(): void
    {
        $r = $this->resolver();
        $this->assertSame('users', $r->nameFor(64));
        $this->assertSame('users', $r->nameFor('64'));
        $this->assertSame('opleidingen_deelnemers', $r->nameFor('  75 '), 'spaties eromheen worden genegeerd');
        $this->assertSame('users', $r->nameFor('0064'), 'voorloopnullen');
    }

    public function testEenOnbekendIdOfEenLegeNaamGeeftNull(): void
    {
        $r = $this->resolver();
        $this->assertNull($r->nameFor(999));
        $this->assertNull($r->nameFor('999'));
        $this->assertNull($r->nameFor(76), 'een formulier zonder naam is geen antwoord');
    }

    public function testWatGeenIdIsGeeftNullEnWordtNietOpgezocht(): void
    {
        $r = $this->resolver();
        foreach (['12abc', 'abc', '1.5', '1e3', '-3', '+3', '0', '00', '', ' ', "6\n4x", '64 75', '0x40', null, true, false, [64], 3.0, -64, 0, '99999999999', '2147483648', str_repeat('9', 40)] as $raw) {
            $this->assertNull($r->nameFor($raw), 'geen id: ' . var_export($raw, true));
        }
        $this->assertSame(0, $this->opgezocht, 'wat geen id is wordt niet eens opgezocht');
    }

    public function testDeGrenzenVanEenId(): void
    {
        $this->assertSame(1, FormIdResolver::parseId(1));
        $this->assertSame(1, FormIdResolver::parseId('1'));
        $this->assertSame(2147483647, FormIdResolver::parseId('2147483647'), 'het grootste toegestane id');
        $this->assertNull(FormIdResolver::parseId('2147483648'));
        $this->assertNull(FormIdResolver::parseId(PHP_INT_MAX));
        $this->assertNull(FormIdResolver::parseId(0));
    }

    public function testElkIdWordtEenKeerOpgezocht(): void
    {
        $r = $this->resolver();
        $r->nameFor(64);
        $r->nameFor('64');
        $r->nameFor(999);
        $r->nameFor(999);
        $this->assertSame(2, $this->opgezocht, 'ook een onbekend id wordt onthouden');
    }

    public function testForApiEenNaamWintEnWordtNietAangeraakt(): void
    {
        $r = $this->resolver();
        $this->assertSame(['name' => 'Eigen Naam', 'status' => 0, 'error' => ''], $r->forApi(64, 'Eigen Naam'));
        $this->assertSame(0, $this->opgezocht);
    }

    public function testForApiVertaaltEenIdNaarEenNaam(): void
    {
        $this->assertSame(['name' => 'users', 'status' => 0, 'error' => ''], $this->resolver()->forApi('64', ''));
        $this->assertSame(['name' => 'users', 'status' => 0, 'error' => ''], $this->resolver()->forApi(64, ''));
    }

    public function testForApiGeeftEenDuidelijkeFoutBijEenOnbekendOfOngeldigId(): void
    {
        $r = $this->resolver();
        $onbekend = $r->forApi('999', '');
        $this->assertSame([404, ''], [$onbekend['status'], $onbekend['name']]);
        $this->assertStringContainsString('Onbekend formulier-id 999', $onbekend['error']);
        foreach (['', null, 0, '0'] as $leeg) {
            $a = $r->forApi($leeg, '');
            $this->assertSame(400, $a['status'], 'geen id en geen naam: ' . var_export($leeg, true));
            $this->assertStringContainsString('verplicht', $a['error']);
        }
        foreach (['abc', '-5', '1.5', '99999999999'] as $ongeldig) {
            $a = $r->forApi($ongeldig, '');
            $this->assertSame(400, $a['status'], 'ongeldig: ' . $ongeldig);
            $this->assertStringContainsString('Ongeldig formulier-id', $a['error']);
        }
    }

    public function testForSiteGeeftPerContextDezelfdeResolver(): void
    {
        $ctx = Context::forTest();
        $this->assertSame(FormIdResolver::forSite($ctx), FormIdResolver::forSite($ctx));
        $this->assertTrue(FormIdResolver::forSite($ctx) !== FormIdResolver::forSite(Context::forTest()));
    }
}
