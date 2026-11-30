<?php

declare(strict_types=1);

/**
 * LegacyFormLinkTest — het oude linkvorm met een numeriek formulier-id wordt de canonieke formulier-URL (/cma/form/<naam>[/<record>]), met de rest van de
 * querystring behouden; en het is nooit een open redirect.
 *
 * Run with: php cma/tests/TestRunner.php LegacyFormLinkTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Context;
use Cma\FormIdResolver;
use Cma\LegacyFormLink;

class LegacyFormLinkTest extends TestCase
{
    private function resolve(array $query, array $namen = [64 => 'users', 75 => 'opleidingen_deelnemers', 90 => 'a b/c']): array
    {
        $r = new FormIdResolver(Context::forTest(), static fn(int $id): ?string => $namen[$id] ?? null);
        return LegacyFormLink::resolve($query, $r);
    }

    public function testDeKnopWijzigInCmaVanDeAspSite(): void
    {
        $r = $this->resolve(['FormID' => '64', 'ID' => '7']);
        $this->assertSame([LegacyFormLink::REDIRECT, '/cma/form/users/7', 64], [$r['status'], $r['url'], $r['id']]);
    }

    public function testEenLijstLinkZonderRecord(): void
    {
        $this->assertSame('/cma/form/users', $this->resolve(['FormID' => '64'])['url']);
        $this->assertSame('/cma/form/users', $this->resolve(['formid' => '64', 'ID' => ''])['url']);
    }

    public function testDeRestVanDeQuerystringBlijftBehouden(): void
    {
        $r = $this->resolve(['FormID' => '75', 'ID' => '12', 'parentID' => '2', 'parentField' => 'fkKBTTemplate', 'close-url' => '/cma/form/users', 'filter' => ['a' => 'b c']]);
        $this->assertSame('/cma/form/opleidingen_deelnemers/12?parentID=2&parentField=fkKBTTemplate&close-url=%2Fcma%2Fform%2Fusers&filter%5Ba%5D=b+c', $r['url']);
    }

    public function testDeSchrijfwijzeVanFormIdEnIdMaaktNietUit(): void
    {
        foreach ([['formID' => '64', 'id' => '7'], ['FORMID' => '64', 'Id' => '7'], ['FormID' => '64', 'ID' => '7']] as $q) {
            $this->assertSame('/cma/form/users/7', $this->resolve($q)['url'], json_encode($q));
        }
    }

    public function testEenNieuwRecordEnPageFormPhpAlsDoorgegeven(): void
    {
        $this->assertSame('/cma/form/users/new', $this->resolve(['page' => 'form.php', 'FormID' => '64', 'ID' => 'new'])['url'], 'page=form.php is de shell, geen eigen parameter');
        $this->assertSame('/cma/form/users/new?New=Y', $this->resolve(['FormID' => '64', 'ID' => 'new', 'New' => 'Y'])['url']);
    }

    public function testEenGuidAlsRecordblijftHeel(): void
    {
        $this->assertSame('/cma/form/users/%7BA1B2-C3%7D', $this->resolve(['FormID' => '64', 'ID' => '{A1B2-C3}'])['url']);
    }

    public function testEenOnbekendIdIsGeenRedirectMaarEenAparteStatus(): void
    {
        $r = $this->resolve(['FormID' => '999', 'ID' => '7']);
        $this->assertSame([LegacyFormLink::UNKNOWN, '', 999], [$r['status'], $r['url'], $r['id']]);
    }

    public function testWatGeenOudeLinkIsWordtNietAangeraakt(): void
    {
        $none = LegacyFormLink::NONE;
        $this->assertSame($none, $this->resolve([])['status'], 'geen FormID');
        $this->assertSame($none, $this->resolve(['form' => 'users', 'formID' => '7'])['status'], 'met een formuliernaam is formID het record');
        $this->assertSame($none, $this->resolve(['popup' => 'sub', 'formID' => '7'])['status'], 'in een popup is formID de ouder');
        $this->assertSame($none, $this->resolve(['page' => 'tools.php', 'FormID' => '64'])['status'], 'een andere pagina');
        $this->assertSame($none, $this->resolve(['page' => 'form.php?form=users', 'FormID' => '64'])['status'], 'het formulier zit al in page');
        foreach (['abc', 'new', '-1', '0', '', '1.5', '99999999999'] as $geen) {
            $this->assertSame($none, $this->resolve(['FormID' => $geen])['status'], "FormID=$geen is geen id");
        }
    }

    public function testNooitEenOpenRedirect(): void
    {
        $aanvallen = [
            ['FormID' => '64', 'ID' => '//evil.example/x'],
            ['FormID' => '64', 'ID' => '../../../evil'],
            ['FormID' => '64', 'ID' => "7\r\nLocation: http://evil.example"],
            ['FormID' => '64', 'next' => 'http://evil.example', 'return' => '//evil.example', 'redirect' => 'https://evil.example'],
            ['FormID' => '64', 'page' => '//evil.example'],
            ['FormID' => "64\r\nX: y"],
        ];
        foreach ($aanvallen as $q) {
            $r = $this->resolve($q);
            if ($r['status'] === LegacyFormLink::REDIRECT) {
                $this->assertTrue(strncmp($r['url'], '/cma/form/users', 15) === 0, 'blijft onder /cma/form/<naam>: ' . $r['url']);
                $this->assertStringNotContainsString("\r", $r['url']);
                $this->assertStringNotContainsString("\n", $r['url']);
                $pad = explode('?', $r['url'], 2)[0];
                $this->assertSame(0, preg_match('#[:/\\\\.]{2}#', substr($pad, 1)), 'geen // of .. of schema in het pad: ' . $pad);
                $this->assertTrue(count(explode('/', trim($pad, '/'))) <= 4, 'hoogstens /cma/form/<naam>/<record>: ' . $pad);
            } else {
                $this->assertSame('', $r['url']);
            }
        }
    }

    public function testEenNaamMetEenSchuineStreepBlijftEenPadsegment(): void
    {
        $this->assertSame('/cma/form/a%20b%2Fc/1', $this->resolve(['FormID' => '90', 'ID' => '1'])['url']);
    }

    public function testEenAnderBasispad(): void
    {
        $r = new FormIdResolver(Context::forTest(), static fn(int $id): ?string => 'users');
        $this->assertSame('/beheer/cma/form/users/3', LegacyFormLink::resolve(['FormID' => '1', 'ID' => '3'], $r, '/beheer/cma/')['url']);
    }
}
