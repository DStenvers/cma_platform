<?php
/**
 * lib_FormSplitsAchternaam() geeft het tussenvoegsel en de achternaam terug aan de aanroeper.
 *
 * Run with: php tests/TestRunner.php FormSplitsAchternaamTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__, 2) . '/library/lib_formtext.inc';

class FormSplitsAchternaamTest extends TestCase
{
    private function splits(?string $naam): array
    {
        $tussenvoegsel = $achternaam = 'niet gevuld';
        lib_FormSplitsAchternaam($naam, $tussenvoegsel, $achternaam);
        return [$tussenvoegsel, $achternaam];
    }

    public function testVoorEnAchterDeNaam(): void
    {
        $this->assertEquals(['van der', 'Berg'], $this->splits('van der Berg'));
        $this->assertEquals(['van der', 'Berg'], $this->splits('Berg, van der'));
        $this->assertEquals(['de', 'Vries'], $this->splits('De vries'));
        $this->assertEquals(["in 't", 'Veld'], $this->splits("in 't Veld"));
    }

    public function testZonderTussenvoegsel(): void
    {
        $this->assertEquals(['', 'Jansen'], $this->splits('jansen'));
        $this->assertEquals(['', 'Vandenberg'], $this->splits('Vandenberg'));
        $this->assertEquals(['', 'Österreich'], $this->splits('österreich'));
        $this->assertEquals(['', ''], $this->splits(''));
        $this->assertEquals(['', ''], $this->splits(null));
    }
}
