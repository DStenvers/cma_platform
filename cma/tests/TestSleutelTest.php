<?php
/**
 * TestSleutelTest — de testsleutel van de endpoint-tester: per omgeving instelbaar, standaard alleen aan op test.
 *
 * Run with: php cma/tests/TestRunner.php TestSleutelTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/TestSleutel.php';

use Cma\TestSleutel;

class TestSleutelTest extends TestCase
{
    public function testZonderInstellingAlleenOpTest(): void
    {
        $this->assertSame(TestSleutel::STANDAARD, TestSleutel::waarde('T', null));
        $this->assertSame(TestSleutel::STANDAARD, TestSleutel::waarde('t', ' '));
        foreach (['L', 'O', 'A', 'P', ''] as $omgeving) {
            $this->assertSame('', TestSleutel::waarde($omgeving, null), $omgeving);
        }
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
        $this->assertFalse(TestSleutel::klopt(TestSleutel::STANDAARD, 'eigen'));
        $this->assertTrue(TestSleutel::klopt('eigen', 'eigen'));
    }

    public function testDeBootstrapHeeftGeenVasteSleutelMeer(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        $this->assertFalse(strpos($bron, TestSleutel::STANDAARD) !== false);
    }
}
