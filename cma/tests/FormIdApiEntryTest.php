<?php

declare(strict_types=1);

/**
 * FormIdApiEntryTest — de API-ingangen en de oude paginalinks met een numeriek formulier-id:
 *  - FormIdResolver::nameOrExit() (het stukje dat form_api.php, api/form_list.php, form_record.php en form_subform.php gebruiken): een naam blijft een
 *    naam, een bekend id wordt de naam, een onbekend id is 404 en een ongeldig id 400, beide JSON met code en reden, en het script eindigt (getest in
 *    een eigen proces, want het eindigt met exit);
 *  - LegacyFormLink::response(): 302 naar de canonieke URL, 404 voor een onbekend id;
 *  - de ingangen gebruiken het resolver-punt en niet meer zelf een numeriek pad.
 *
 * Run with: php cma/tests/TestRunner.php FormIdApiEntryTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\LegacyFormLink;

class FormIdApiEntryTest extends TestCase
{
    /** @return array{out:string,status:int,exit:int} */
    private function nameOrExit(mixed $rawId, string $name, bool $required = false): array
    {
        $root = dirname(__DIR__, 2);
        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . '; require ' . var_export(dirname(__DIR__) . '/autoload.php', true) . ';'
            . '$a = json_decode($argv[1], true); $ctx = Cma\\Context::forTest();'
            . '$ctx->useService(Cma\\FormIdResolver::class, new Cma\\FormIdResolver($ctx, static fn(int $id): ?string => [64 => "users", 75 => "opleidingen"][$id] ?? null));'
            . 'Cma\\Context::useCurrent($ctx);'
            . 'register_shutdown_function(static function () { fwrite(STDERR, "status=" . http_response_code()); });'
            . 'echo "NAAM=" . $ctx->service(Cma\\FormIdResolver::class)->nameOrExit($a[0], $a[1], $a[2]);';
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $code, json_encode([$rawId, $name, $required])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($proc);
        preg_match('/status=(\d+)/', $err, $m);
        return ['out' => $out, 'status' => (int) ($m[1] ?? 0), 'exit' => $exit];
    }

    public function testEenNaamBlijftEenNaamZonderOpzoeking(): void
    {
        $r = $this->nameOrExit('64', 'Eigen', false);
        $this->assertSame('NAAM=Eigen', $r['out']);
    }

    public function testEenBekendIdWordtDeNaam(): void
    {
        $this->assertSame('NAAM=users', $this->nameOrExit('64', '')['out']);
        $this->assertSame('NAAM=opleidingen', $this->nameOrExit(75, '')['out']);
    }

    public function testEenOnbekendIdIsEen404MetJsonEnReden(): void
    {
        $r = $this->nameOrExit('999', '');
        $this->assertSame(404, $r['status']);
        $d = json_decode($r['out'], true);
        $this->assertSame([false, 'unknown_form_id'], [$d['success'] ?? null, $d['code'] ?? null]);
        $this->assertStringContainsString('Onbekend formulier-id 999', (string) ($d['error'] ?? ''));
        $this->assertStringNotContainsString('NAAM=', $r['out'], 'het script eindigde: de aanroeper gaat niet door met een leeg formulier');
    }

    public function testEenOngeldigIdIsEen400(): void
    {
        foreach (['abc', '-5', '1.5', '99999999999', '12abc'] as $ongeldig) {
            $r = $this->nameOrExit($ongeldig, '');
            $this->assertSame(400, $r['status'], $ongeldig);
            $this->assertSame('invalid_form_id', json_decode($r['out'], true)['code'] ?? null, $ongeldig);
        }
    }

    public function testZonderNaamEnZonderIdIsHetDeZaakVanDeAanroeperTenzijVerplicht(): void
    {
        $this->assertSame('NAAM=', $this->nameOrExit('', '', false)['out'], 'de aanroeper geeft zijn eigen melding');
        $r = $this->nameOrExit('', '', true);
        $this->assertSame(400, $r['status']);
        $this->assertStringContainsString('verplicht', json_decode($r['out'], true)['error'] ?? '');
    }

    public function testDeAntwoordenVanEenOudeLink(): void
    {
        $this->assertNull(LegacyFormLink::response(['status' => LegacyFormLink::NONE, 'url' => '', 'id' => 0]));
        $this->assertSame(['code' => 302, 'location' => '/cma/form/users/7', 'message' => ''], LegacyFormLink::response(['status' => LegacyFormLink::REDIRECT, 'url' => '/cma/form/users/7', 'id' => 64]));
        $nf = LegacyFormLink::response(['status' => LegacyFormLink::UNKNOWN, 'url' => '', 'id' => 999]);
        $this->assertSame([404, ''], [$nf['code'], $nf['location']]);
        $this->assertStringContainsString('id 999', $nf['message']);
    }

    public function testDeIngangenGebruikenHetResolverPunt(): void
    {
        $cma = dirname(__DIR__);
        foreach (['api/form_list.php', 'api/form_subform.php', 'api/form_record.php', 'form_api.php'] as $f) {
            $src = (string) file_get_contents($cma . '/' . $f);
            $this->assertStringContainsString('FormIdResolver::forSite()->nameOrExit(', $src, "$f vertaalt een numeriek id via het resolver-punt");
            $this->assertStringNotContainsString("Request::queryInt('formId')", $src, "$f leest geen numeriek formId meer zelf");
            $this->assertStringNotContainsString('(int) $formId, $options', $src, "$f heeft het numerieke pad niet meer");
        }
        foreach (['main.php', 'default.php'] as $f) {
            $this->assertStringContainsString('LegacyFormLink::redirectIfLegacy()', (string) file_get_contents($cma . '/' . $f), "$f stuurt een oude link door");
        }
        $this->assertStringContainsString('FormIdResolver::forSite()', (string) file_get_contents($cma . '/classes/FormRoute.php'), 'FormRoute gebruikt het resolver-punt');
    }
}
