<?php
/**
 * ConfigFormNieuwMetEigenIdTest — een nieuw record van een JSON-configformulier met een id dat de gebruiker zelf kiest (contentblocks: "C47").
 *
 * De fout (zichtbaar in de Cypress-spec contentblocks: "API create succeeded: expected false to be true"):
 *   - form_api.php slaat 'id'/'ID' over bij het verzamelen van de velden, dus het getypte id kwam nooit in $data;
 *   - FormDataProvider zette daarna $data['id'] = $recordId (null bij een nieuw record) en gaf "ID is verplicht voor dit formulier";
 *   - en Request::post('ID') is hoofdletterongevoelig, dus een getypt 'id' werd als record-ID gelezen: "Record niet gevonden".
 * Hier de beslissing in FormDataProvider::configRecordData() en de nieuw-vlag van ConfigFormService::saveRecord(), tegen een tijdelijke
 * config-map. Bijwerken van een bestaand block en aanmaken zonder eigen id (numerieke id's) blijven werken.
 *
 * Run with: php cma/tests/TestRunner.php ConfigFormNieuwMetEigenIdTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\ConfigLoader;
use Cma\FormDataProvider;
use Cma\Services\ConfigFormService;

class ConfigFormNieuwMetEigenIdTest extends TestCase
{
    private string $wortel = '';

    public function setUp(): void
    {
        // contentblocks.json heeft configFile "../assets/contentblocks/contentblocks": naast de config-map, in assets/
        $this->wortel = sys_get_temp_dir() . '/cfgnieuw-' . bin2hex(random_bytes(6));
        mkdir($this->wortel . '/cfg', 0755, true);
        mkdir($this->wortel . '/assets/contentblocks', 0755, true);
        ConfigLoader::setConfigPath($this->wortel . '/cfg');
        file_put_contents($this->wortel . '/assets/contentblocks/contentblocks.json', json_encode(['templates' => [
            ['id' => 'B1', 'title' => 'Bestaand', 'description' => 'oud'],
        ]]));
    }

    public function tearDown(): void
    {
        ConfigLoader::invalidate();
        foreach ([$this->wortel . '/assets/contentblocks/contentblocks.json'] as $f) {
            @unlink($f);
        }
        @rmdir($this->wortel . '/assets/contentblocks');
        @rmdir($this->wortel . '/assets');
        @rmdir($this->wortel . '/cfg');
        @rmdir($this->wortel);
    }

    private function blokken(): array
    {
        ConfigLoader::invalidate();
        $d = json_decode((string) file_get_contents($this->wortel . '/assets/contentblocks/contentblocks.json'), true);
        return array_column($d['templates'], null, 'id');
    }

    // ---- FormDataProvider::configRecordData

    public function testEenNieuwRecordBehoudtHetGetypteId(): void
    {
        [$data, $isNew] = FormDataProvider::configRecordData(['id' => 'C47', 'title' => 'T'], null);
        $this->assertTrue($isNew);
        $this->assertSame('C47', $data['id'], 'het getypte id wordt niet overschreven met het (lege) record-ID');
        [$data, $isNew] = FormDataProvider::configRecordData(['id' => 'C47'], '');
        $this->assertTrue($isNew);
        $this->assertSame('C47', $data['id']);
    }

    public function testEenBestaandRecordKrijgtZijnRecordIdAlsId(): void
    {
        [$data, $isNew] = FormDataProvider::configRecordData(['id' => 'ander', 'title' => 'T'], 'B1');
        $this->assertFalse($isNew);
        $this->assertSame('B1', $data['id'], 'bij een bestaand record is het record-ID leidend');
    }

    // ---- ConfigFormService::saveRecord

    public function testEenNieuwBlockMetEigenIdWordtAangemaakt(): void
    {
        $r = ConfigFormService::saveRecord('contentblocks', ['id' => 'C47', 'title' => 'Nieuw', 'description' => 'x'], true);
        $this->assertTrue($r['success'] ?? false, 'aanmaken lukt: ' . json_encode($r));
        $blokken = $this->blokken();
        $this->assertSame('Nieuw', $blokken['C47']['title'] ?? null);
        $this->assertSame('Bestaand', $blokken['B1']['title'], 'het bestaande block blijft ongemoeid');
    }

    public function testEenBlockMetEenBestaandIdWordtBijDeAanmaakGeweigerd(): void
    {
        $r = ConfigFormService::saveRecord('contentblocks', ['id' => 'B1', 'title' => 'Dubbel'], true);
        $this->assertFalse($r['success'] ?? true, 'een id dat al bestaat is geen nieuw record');
        $this->assertSame('Bestaand', $this->blokken()['B1']['title']);
    }

    public function testBijwerkenVanEenBestaandBlockBlijftWerken(): void
    {
        [$data, $isNew] = FormDataProvider::configRecordData(['title' => 'Gewijzigd'], 'B1');
        $r = ConfigFormService::saveRecord('contentblocks', $data, $isNew);
        $this->assertTrue($r['success'] ?? false, json_encode($r));
        $blokken = $this->blokken();
        $this->assertSame('Gewijzigd', $blokken['B1']['title']);
        $this->assertSame('oud', $blokken['B1']['description'], 'niet-meegestuurde velden blijven (samenvoegen)');
    }

    public function testBijwerkenVanEenOnbekendIdIsNogSteedsEenFout(): void
    {
        $r = ConfigFormService::saveRecord('contentblocks', ['id' => 'ONBEKEND', 'title' => 'x']);
        $this->assertFalse($r['success'] ?? true, 'zonder nieuw-vlag is een onbekend id een bijwerking van een record dat er niet is');
    }

    public function testDeAanroepVanDeApiLeestHetRecordIdExactEnHetGetypteIdUitDePost(): void
    {
        $api = (string) file_get_contents(dirname(__DIR__) . '/form_api.php');
        $this->assertStringContainsString("\$recordId = \$_POST['ID'] ?? '';", $api, 'het record-ID is exact ID (Request::post is hoofdletterongevoelig)');
        $this->assertStringContainsString("\$data['id'] = \$_POST['id'];", $api, 'het getypte id van een config-formulier komt in $data');
    }
}
