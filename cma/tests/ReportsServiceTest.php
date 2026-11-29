<?php

declare(strict_types=1);

/**
 * ReportsServiceTest — de rapportendefinities uit data/cma_reports.json, via een ReportsService met een eigen bestand (geen globale toestand).
 *
 * Run with: php cma/tests/TestRunner.php ReportsServiceTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Services\ReportsService;

class ReportsServiceTest extends TestCase
{
    private string $bestand;

    public function setUp(): void
    {
        $this->bestand = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_reports_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($this->bestand, json_encode(['reports' => [
            ['id' => 1, 'name' => 'Zebra', 'module' => 'Z-module', 'visible' => true, 'databaseId' => 6],
            ['id' => 2, 'name' => 'Appel', 'module' => 'A-module'],
            ['id' => 3, 'name' => 'Verborgen', 'module' => 'A-module', 'visible' => false],
            ['id' => 4, 'name' => 'Kind', 'module' => 'A-module', 'parentReportId' => 2, 'databaseId' => 4],
            ['id' => 5, 'name' => 'Zonder module'],
        ]]));
    }

    public function tearDown(): void
    {
        @unlink($this->bestand);
    }

    private function dienst(): ReportsService
    {
        return new ReportsService($this->bestand);
    }

    public function testGetAllToontAlleenZichtbareTenzijGevraagd(): void
    {
        $this->assertSame([1, 2, 4, 5], array_values(array_map(static fn($r) => $r['id'], $this->dienst()->getAll())), 'een rapport zonder visible is zichtbaar');
        $this->assertCount(5, $this->dienst()->getAll(false));
    }

    public function testGetByIdEnGetDatabaseId(): void
    {
        $d = $this->dienst();
        $this->assertSame('Appel', $d->getById(2)['name']);
        $this->assertNull($d->getById(99));
        $this->assertSame(6, $d->getDatabaseId(1));
        $this->assertSame(4, $d->getDatabaseId(4));
        $this->assertSame(6, $d->getDatabaseId(2), 'zonder databaseId: standaard 6');
        $this->assertNull($d->getDatabaseId(99));
    }

    public function testGroepenPerModuleAlfabetischMetOverigAlsStandaard(): void
    {
        $g = $this->dienst()->getGroupedByModule();
        $this->assertSame(['A-module', 'Overig', 'Z-module'], array_keys($g));
        $this->assertSame([2, 4], array_map(static fn($r) => $r['id'], $g['A-module']), 'het verborgen rapport 3 valt weg');
    }

    public function testSubrapporten(): void
    {
        $sub = $this->dienst()->getSubReports(2);
        $this->assertSame([4], array_values(array_map(static fn($r) => $r['id'], $sub)));
        $this->assertSame([], $this->dienst()->getSubReports(1));
    }

    public function testUpdateByIdSchrijftEnMaaktDeCacheLeeg(): void
    {
        $d = $this->dienst();
        $this->assertSame('Appel', $d->getById(2)['name']);
        $this->assertTrue($d->updateById(2, ['name' => 'Peer', 'extra' => 'x']));
        $this->assertSame('Peer', $d->getById(2)['name'], 'meteen zichtbaar in dezelfde instantie');
        $this->assertSame('Peer', $this->dienst()->getById(2)['name'], 'en in een nieuwe instantie: het staat in het bestand');
        $this->assertFalse($d->updateById(99, ['name' => 'x']), 'onbekend id');
        $this->assertStringContainsString("\n", (string) $d->getRawJson(), 'leesbare, ingesprongen JSON');
    }

    public function testEenOntbrekendOfKapotBestandIsLeegEnGeenFout(): void
    {
        $leeg = new ReportsService($this->bestand . '.bestaat_niet');
        $this->assertSame([], $leeg->getAll());
        $this->assertFalse($leeg->getRawJson());
        $this->assertFalse($leeg->updateById(1, ['name' => 'x']));
        file_put_contents($this->bestand, '{kapot');
        $this->assertSame([], $this->dienst()->getAll());
        file_put_contents($this->bestand, '{"geen_reports": []}');
        $this->assertSame([], $this->dienst()->getAll());
    }

    public function testTweeInstantiesDelenGeenToestand(): void
    {
        $a = $this->dienst();
        $a->getAll();                                    // vult de cache van a
        file_put_contents($this->bestand, json_encode(['reports' => [['id' => 9, 'name' => 'Nieuw']]]));
        $this->assertSame([9], array_values(array_map(static fn($r) => $r['id'], $this->dienst()->getAll())), 'een nieuwe instantie leest opnieuw');
        $this->assertSame(5, count($a->getAll(false)), 'a houdt zijn eigen cache tot clearCache()');
        $a->clearCache();
        $this->assertSame(1, count($a->getAll(false)));
    }

    public function testForSiteGeeftPerRequestDezelfdeInstantie(): void
    {
        $this->assertSame(ReportsService::forSite(), ReportsService::forSite());
    }
}
