<?php

declare(strict_types=1);

/**
 * ServiceContextTest — de formulierservices (BaseFormService en zijn erfgenamen) zijn objecten op een Context:
 *  - ListService::forSite() geeft per context één instantie, en een andere context een andere;
 *  - services van dezelfde context delen hun request-geheugen (formulierdefinities, toegangsniveaus) via Context::memo();
 *  - een testcontext heeft eigen, lege toestand; BaseFormService::clearAllFormDefCache() leegt die van de huidige context.
 *
 * Run with: php cma/tests/TestRunner.php ServiceContextTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/TestHarness.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Context;
use Cma\Services\BaseFormService;
use Cma\Services\JsonFormService;
use Cma\Services\ListService;
use Cma\Services\OptionsService;
use Cma\Services\RecordService;
use Cma\Services\SubformService;
use Cma\Services\TableService;
use Cma\Services\TreeService;

class ServiceContextTest extends TestCase
{
    public function tearDown(): void
    {
        TestHarness::reset();
    }

    public function testElkeServiceIsEenObjectMetEenInstantiePerContext(): void
    {
        $a = Context::forTest();
        $b = Context::forTest();
        foreach ([ListService::class, OptionsService::class, RecordService::class, JsonFormService::class, TreeService::class, SubformService::class, TableService::class] as $klasse) {
            $x = $klasse::forSite($a);
            $this->assertTrue($x instanceof $klasse && $x instanceof BaseFormService, "$klasse is een BaseFormService-object");
            $this->assertSame($x, $klasse::forSite($a), "$klasse: dezelfde instantie binnen een context");
            $this->assertTrue($x !== $klasse::forSite($b), "$klasse: een andere context geeft een andere instantie");
        }
    }

    public function testForSiteGebruiktDeHuidigeContext(): void
    {
        $test = Context::forTest();
        Context::useCurrent($test);
        $this->assertSame(ListService::forSite($test), ListService::forSite());
        Context::useCurrent(null);
        $this->assertTrue(ListService::forSite() !== ListService::forSite($test));
    }

    public function testServicesVanEenContextDelenHunFormulierdefinities(): void
    {
        $ctx = Context::forTest();
        $ctx->memo('formDefCache')[42] = ['gedeeld' => true];
        $lees = new \ReflectionMethod(BaseFormService::class, 'getFormDef');
        $lees->setAccessible(true);
        $this->assertSame(['gedeeld' => true], $lees->invoke(ListService::forSite($ctx), 42), 'ListService ziet wat in de gedeelde cache staat');
        $this->assertSame(['gedeeld' => true], $lees->invoke(TableService::forSite($ctx), 42), 'TableService ook');
        $andere = Context::forTest();
        $this->assertFalse(isset($andere->memo('formDefCache')[42]), 'een andere context deelt niets');
    }

    public function testClearAllFormDefCacheLeegtDeCacheVanDeHuidigeContext(): void
    {
        $ctx = Context::forTest();
        Context::useCurrent($ctx);
        $ctx->memo('formDefCache')[7] = ['x'];
        BaseFormService::clearAllFormDefCache();
        $this->assertSame(0, count($ctx->memo('formDefCache')));
    }

    public function testTestHarnessResetGeeftEenVerseContext(): void
    {
        TestHarness::setFormDefs([5 => ['y']]);
        $voor = Context::current();
        $this->assertSame(1, count($voor->memo('formDefCache')));
        TestHarness::reset();
        $this->assertTrue(Context::current() !== $voor);
        $this->assertSame(0, count(Context::current()->memo('formDefCache')));
    }

    public function testDeContextGeeftPerKlasseDezelfdeServiceTerug(): void
    {
        $ctx = Context::forTest();
        $this->assertSame($ctx->service(OptionsService::class), $ctx->service(OptionsService::class));
        $this->assertTrue($ctx->service(OptionsService::class) !== $ctx->service(TreeService::class));
        $this->assertSame($ctx->memo('x'), $ctx->memo('x'));
        $this->assertTrue($ctx->memo('x') !== $ctx->memo('y'));
    }
}
