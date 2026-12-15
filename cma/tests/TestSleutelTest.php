<?php
/**
 * TestSleutelTest — de testsleutel van de endpoint-tester: alleen met een eigen waarde (CMA_TEST_TOKEN), alleen op O/L/T.
 *
 * Run with: php cma/tests/TestRunner.php TestSleutelTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/TestSleutel.php';

use Cma\TestSleutel;

class TestSleutelTest extends TestCase
{
    public function testZonderInstellingNergens(): void
    {
        foreach (['T', 't', 'L', 'O', 'A', 'P', ''] as $omgeving) {
            $this->assertSame('', TestSleutel::waarde($omgeving, null), $omgeving);
            $this->assertSame('', TestSleutel::waarde($omgeving, ' '), $omgeving);
        }
        $this->assertFalse(defined(TestSleutel::class . '::STANDAARD'), 'geen vaste sleutel in de broncode');
    }

    public function testEigenWaardeOfUit(): void
    {
        $this->assertSame('eigen', TestSleutel::waarde('T', 'eigen'));
        $this->assertSame('eigen', TestSleutel::waarde('L', 'eigen'));
        $this->assertSame('', TestSleutel::waarde('T', 'uit'));
        $this->assertSame('', TestSleutel::waarde('P', 'eigen'), 'nooit op productie');
    }

    public function testUitKloptNooit(): void
    {
        $this->assertFalse(TestSleutel::klopt('', ''));
        $this->assertFalse(TestSleutel::klopt('cma_endpoint_test_2025', 'eigen'));
        $this->assertTrue(TestSleutel::klopt('eigen', 'eigen'));
    }

    public function testDeBootstrapHeeftGeenVasteSleutelMeer(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        $this->assertFalse(strpos($bron, 'cma_endpoint_test_2025') !== false);
    }
}
