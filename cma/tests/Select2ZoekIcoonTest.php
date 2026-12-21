<?php

declare(strict_types=1);

/**
 * Select2ZoekIcoonTest — het zoekveld in de keuzelijsten (select2) toont het scherpe vergrootglas uit de Linearicons-set (\e922) en niet meer
 * het onscherpe plaatje uit select2.png; het draaiende wieltje tijdens het zoeken blijft. Ook de verkleinde library.min.css heeft de regels.
 *
 * Run with: php cma/tests/TestRunner.php Select2ZoekIcoonTest
 */

require_once __DIR__ . '/TestRunner.php';

class Select2ZoekIcoonTest extends TestCase
{
    public function testVergrootglasUitLinearicons(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/library/library.css');
        $this->assertTrue(preg_match('/\.select2-search::after\s*\{[^}]*content:\s*"\\\\e922";[^}]*font-family:\s*\'Linearicons\'/s', $css) === 1, 'het vergrootglas als ::after met Linearicons');
        $this->assertTrue(str_contains($css, '.select2-search input:not(.select2-active) { background-image: none !important; }'), 'het plaatje verdwijnt, het wieltje (select2-active) blijft');
        $min = (string) file_get_contents(dirname(__DIR__, 2) . '/library/library.min.css');
        $this->assertTrue(str_contains($min, '.select2-search:after') || str_contains($min, '.select2-search::after'), 'ook in library.min.css');
    }
}
