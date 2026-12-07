<?php

declare(strict_types=1);

/**
 * LlmManagementTekstenTest — de pagina LLM-management (cma/tools/tools_llm.php) spreekt Nederlands: de cURL-meldingen die de pagina toont worden
 * vertaald (met de oorspronkelijke tekst erachter, zodat de certificaatdetectie en het zoeken in een log blijven werken), en de aanbevolen
 * modellen en installatiestappen bevatten geen Engelse zinnen.
 *
 * Run with: php cma/tests/TestRunner.php LlmManagementTekstenTest
 */

require_once __DIR__ . '/TestRunner.php';

class LlmManagementTekstenTest extends TestCase
{
    private function pagina(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/tools/tools_llm.php');
    }

    private function laadVertaler(): void
    {
        if (function_exists('llm_curl_melding')) {
            return;
        }
        $bron = $this->pagina();
        $start = strpos($bron, 'function llm_curl_melding(');
        $eind = strpos($bron, "\n}\n", (int) $start);
        eval(substr($bron, (int) $start, (int) $eind - (int) $start + 3));
    }

    public function testCurlMeldingenInHetNederlands(): void
    {
        $this->laadVertaler();
        $m = llm_curl_melding('Failed to connect to localhost port 11434 after 2 ms: Connection refused', 7);
        $this->assertTrue(str_starts_with($m, 'Geen verbinding mogelijk') && str_contains($m, 'Connection refused'), 'verbinding geweigerd, met de oorspronkelijke tekst: ' . $m);
        $this->assertTrue(str_starts_with(llm_curl_melding('Operation timed out after 2001 ms', 28), 'De server antwoordde niet binnen de tijdslimiet'), 'time-out');
        $this->assertTrue(str_contains(llm_curl_melding('SSL certificate problem: unable to get local issuer certificate', 60), 'unable to get local issuer certificate'), 'certificaatfout houdt de oorspronkelijke tekst');
        $this->assertTrue(str_starts_with(llm_curl_melding('Could not resolve host: x', 0), 'De hostnaam is niet te vinden'), 'hostnaam, zonder foutcode herkend op de tekst');
        $this->assertSame('iets onbekends', llm_curl_melding('iets onbekends', 0), 'onbekende melding ongewijzigd');
    }

    public function testGeenEngelseZinnenInDeInstallatiestappen(): void
    {
        $bron = $this->pagina();
        foreach (['Topup credits', "'Pull een model'", 'Enable + start', 'Auto-start', 'Verifieer', 'Probe-fout', 'het curated model', 'Default storage', 'Run als SYSTEM'] as $engels) {
            $this->assertFalse(str_contains($bron, $engels), 'niet meer in de pagina: ' . $engels);
        }
        $modellen = (string) file_get_contents(dirname(__DIR__) . '/data/llm_suggested_models.php');
        foreach (['languages', 'multilingual', 'battle-tested', 'smaller,', 'legacy fallback'] as $engels) {
            $this->assertFalse(str_contains($modellen, "'" . $engels) || str_contains($modellen, $engels . ' '), 'niet meer in de modellen: ' . $engels);
        }
    }
}
