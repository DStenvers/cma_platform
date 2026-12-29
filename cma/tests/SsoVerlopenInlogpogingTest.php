<?php
/**
 * De inlogpagina van de IdP stond te lang open: de cookies met state en PKCE-verifier zijn weg (browser gesloten) of van een nieuwere poging
 * (ander tabblad). sso_callback.php begint dan opnieuw in plaats van een foutmelding te tonen, maar niet eindeloos.
 *
 * Run with: php tests/TestRunner.php SsoVerlopenInlogpogingTest
 */
require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/Services/SsoService.php';

use Cma\Services\SsoService;

class SsoVerlopenInlogpogingTest extends TestCase
{
    private function opnieuw(array $cookies, string $state = 'NIEUW'): bool
    {
        $bewaard = $_COOKIE;
        $_COOKIE = $cookies;
        try {
            return @SsoService::restartExpiredLogin($state);
        } finally {
            $_COOKIE = $bewaard;
        }
    }

    public function testExpiredOrOvertakenAttemptStartsAgain(): void
    {
        $this->assertTrue($this->opnieuw([]), 'cookies weg');
        $this->assertTrue($this->opnieuw(['cma_sso_state' => 'NIEUW']), 'alleen de verifier weg');
        $this->assertTrue($this->opnieuw(['cma_sso_state' => 'OUD', 'cma_sso_code_verifier' => 'v']), 'andere poging');
        $this->assertTrue($this->opnieuw(['cma_sso_state' => 'NIEUW', 'cma_sso_code_verifier' => 'v'], ''), 'geen state teruggekregen');
    }

    public function testValidAttemptGoesOn(): void
    {
        $this->assertFalse($this->opnieuw(['cma_sso_state' => 'NIEUW', 'cma_sso_code_verifier' => 'v']));
    }

    public function testNoEndlessLoop(): void
    {
        $this->assertFalse($this->opnieuw(['cma_sso_opnieuw' => '1']));
    }
}
