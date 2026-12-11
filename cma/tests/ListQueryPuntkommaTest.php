<?php

declare(strict_types=1);

/**
 * ListQueryPuntkommaTest — een listQuery die op ";" eindigt (zo bewaart Access een query) werkt in de lijst.
 *
 * Bug (test-mijn.rino.nl/cma/form/kbt_templates, 11 december 2026): de ORDER BY uit de listQuery ging met puntkomma en al mee naar
 * de lijst, die er ", [ID] ASC" achter zette: "Characters found after end of SQL statement". JsonFormService (lijst) en
 * CmaRepository (omschrijving van een record) halen de afsluitende ";" nu weg.
 *
 * Run with: php cma/tests/TestRunner.php ListQueryPuntkommaTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
require_once __DIR__ . '/TestHarness.php';
require_once dirname(__DIR__) . '/autoload.php';
require_once dirname(__DIR__) . '/classes/form_constants.php';

use Cma\Services\JsonFormService;

class ListQueryPuntkommaTest extends TestCase
{
    public function setUp(): void
    {
        TestHarness::loginAsAdmin();
        TestHarness::silenceLogger();
        TestHarness::setFormDefs([]);
    }

    public function tearDown(): void
    {
        TestHarness::reset();
    }

    private function listQueryNaInlezen(string $listQuery): string
    {
        $m = new ReflectionMethod(JsonFormService::class, 'readListDefinition');
        $m->setAccessible(true);
        $uit = $m->invoke(JsonFormService::forSite(), 'bestaat_niet_' . getmypid(), ['_json' => ['table' => 'tblX', 'idField' => 'ID', 'listQuery' => $listQuery]]);
        return $uit[5];
    }

    public function testPuntkommaAanHetEindVerdwijnt(): void
    {
        $this->assertSame("SELECT ID FROM tblX ORDER BY tblX.Naam", $this->listQueryNaInlezen("SELECT ID FROM tblX ORDER BY tblX.Naam;"));
        $this->assertSame("SELECT ID FROM tblX ORDER BY tblX.Naam", $this->listQueryNaInlezen("SELECT ID FROM tblX ORDER BY tblX.Naam;\r\n"));
    }

    public function testQueryZonderPuntkommaBlijftGelijk(): void
    {
        $this->assertSame("SELECT ID FROM tblX WHERE Naam = 'a;b'", $this->listQueryNaInlezen("SELECT ID FROM tblX WHERE Naam = 'a;b'"));
    }

    public function testCmaRepositoryHaaltDePuntkommaOokWeg(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/classes/CmaRepository.php');
        $this->assertTrue(str_contains($bron, "\$baseQuery = rtrim((string) (\$formDef['listQuery'] ?? ''), \" \\t\\r\\n;\");"), 'CmaRepository: listQuery zonder afsluitende puntkomma');
    }
}
