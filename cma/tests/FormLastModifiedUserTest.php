<?php
/**
 * Tests for the "Laatst gewijzigd" user text of a record (Cma\FormDataProvider::lastModifiedUserText).
 *
 * Run with: php tests/TestRunner.php FormLastModifiedUserTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/Services/ListServiceHelper.php';
require_once dirname(__DIR__) . '/classes/FormDataProvider.php';

use Cma\FormDataProvider;

class FormLastModifiedUserTest extends TestCase
{
    private function tekst(mixed $user, string $name): string
    {
        $m = (new \ReflectionClass(FormDataProvider::class))->getMethod('lastModifiedUserText');
        $m->setAccessible(true);
        return (string)$m->invoke(null, $user, $name);
    }

    public function testNaamGevonden(): void
    {
        $this->assertEquals('Jan Jansen', $this->tekst(12, 'Jan Jansen'));
    }

    public function testNummerZonderNaamIsWaarschijnlijkVerwijderd(): void
    {
        $this->assertEquals('gebruiker 86 (waarschijnlijk verwijderd)', $this->tekst(86, ''));
        $this->assertEquals('gebruiker 86 (waarschijnlijk verwijderd)', $this->tekst('86', ''));
    }

    public function testGeenNummerIsOnbekend(): void
    {
        $this->assertEquals('onbekend', $this->tekst(null, ''));
        $this->assertEquals('onbekend', $this->tekst('', ''));
        $this->assertEquals('onbekend', $this->tekst(0, ''));
    }
}
