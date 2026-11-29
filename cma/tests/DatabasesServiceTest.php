<?php

declare(strict_types=1);

/**
 * DatabasesServiceTest — Cma\Services\DatabasesService (data/databases.json): lezen, opzoeken op ID (ook als tekst-ID in de JSON), de
 * connection string, de cache, en het zelfherstel: een ontbrekend, leeg of kapot bestand wordt een minimale standaardconfiguratie met de
 * "data"-database, zodat een nieuwe installatie opstart.
 *
 * Run with: php cma/tests/TestRunner.php DatabasesServiceTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Services\DatabasesService;

class DatabasesServiceTest extends TestCase
{
    private string $dir = '';
    private string $oudPad = '';

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_dbsvc_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $p = new \ReflectionProperty(DatabasesService::class, 'configPath');
        $p->setAccessible(true);
        $this->oudPad = (string) $p->getValue();
        DatabasesService::clearCache();
    }

    public function tearDown(): void
    {
        $p = new \ReflectionProperty(DatabasesService::class, 'configPath');
        $p->setAccessible(true);
        $p->setValue(null, $this->oudPad);
        DatabasesService::clearCache();
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function config(?string $inhoud, string $naam = 'databases.json'): string
    {
        $pad = $this->dir . DIRECTORY_SEPARATOR . $naam;
        if ($inhoud !== null) {
            file_put_contents($pad, $inhoud);
        }
        $p = new \ReflectionProperty(DatabasesService::class, 'configPath');
        $p->setAccessible(true);
        $p->setValue(null, $pad);
        DatabasesService::clearCache();
        return $pad;
    }

    private function voorbeeld(): string
    {
        return json_encode(['databases' => [
            ['id' => 4, 'name' => 'rep', 'type' => 'access', 'connectionString' => 'Provider=Jet;Data Source=[a.mdb]'],
            ['id' => '6', 'name' => 'data', 'type' => 'access', 'connectionString' => 'Provider=Jet;Data Source=[b.mdb]'],
            ['id' => 7, 'name' => 'zonder-cs'],
        ]]);
    }

    public function testGetAllGeeftDeDatabasesUitHetBestand(): void
    {
        $this->config($this->voorbeeld());
        $all = DatabasesService::getAll();
        $this->assertSame(3, count($all));
        $this->assertSame(['rep', 'data', 'zonder-cs'], array_column($all, 'name'));
    }

    public function testGetByIdVindtOokEenTekstIdEnGeeftNullVoorOnbekend(): void
    {
        $this->config($this->voorbeeld());
        $this->assertSame('rep', DatabasesService::getById(4)['name']);
        $this->assertSame('data', DatabasesService::getById(6)['name'], 'id "6" (tekst) wordt als getal vergeleken');
        $this->assertNull(DatabasesService::getById(99));
        $this->assertNull(DatabasesService::getById(0));
    }

    public function testGetConnectionString(): void
    {
        $this->config($this->voorbeeld());
        $this->assertSame('Provider=Jet;Data Source=[b.mdb]', DatabasesService::getConnectionString(6));
        $this->assertNull(DatabasesService::getConnectionString(7), 'een database zonder connection string');
        $this->assertNull(DatabasesService::getConnectionString(99));
    }

    public function testHetBestandWordtEenKeerGelezenTotClearCache(): void
    {
        $pad = $this->config($this->voorbeeld());
        $this->assertSame(3, count(DatabasesService::getAll()));
        file_put_contents($pad, json_encode(['databases' => [['id' => 1, 'name' => 'nieuw']]]));
        $this->assertSame(3, count(DatabasesService::getAll()), 'uit de cache');
        DatabasesService::clearCache();
        $this->assertSame(['nieuw'], array_column(DatabasesService::getAll(), 'name'), 'na clearCache opnieuw gelezen');
    }

    public function testEenOntbrekendBestandWordtEenStandaardMetDeDataDatabase(): void
    {
        $pad = $this->config(null, 'nieuw' . DIRECTORY_SEPARATOR . 'databases.json');
        $this->assertFalse(is_file($pad));
        $all = DatabasesService::getAll();
        $this->assertSame(1, count($all));
        $this->assertSame(['id' => 6, 'name' => 'data', 'type' => 'access', 'connectionString' => '', 'description' => 'Main data database'], $all[0]);
        $this->assertTrue(is_file($pad), 'het bestand (en de map) is aangemaakt');
        $geschreven = json_decode((string) file_get_contents($pad), true);
        $this->assertSame('2.0.0', $geschreven['version']);
        $this->assertSame($all, $geschreven['databases']);
        $this->assertTrue(substr((string) $geschreven['$schema'], -strlen('databases.schema.json')) === 'databases.schema.json');
        $this->assertSame('', DatabasesService::getConnectionString(6));
    }

    public function testEenLeegOfKapotBestandWordtHersteld(): void
    {
        foreach (['{"databases":[]}' => 'lege lijst', 'dit is geen json' => 'kapotte json', '[]' => 'een lege array', '{"databases":null}' => 'null'] as $inhoud => $label) {
            $this->config($inhoud);
            $all = DatabasesService::getAll();
            $this->assertSame(['data'], array_column($all, 'name'), $label);
        }
    }

    public function testEenBestaandeConfigWordtNietOvergeschreven(): void
    {
        $pad = $this->config($this->voorbeeld());
        DatabasesService::getAll();
        $this->assertSame($this->voorbeeld(), (string) file_get_contents($pad));
    }
}
