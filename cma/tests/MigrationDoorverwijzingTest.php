<?php
/**
 * MigrationDoorverwijzingTest.php — een beheerder met openstaande migraties gaat eerst naar Platform updates
 * (MigrationService::doorverwijzingNaarMigraties). Zonder die stap faalde het dashboard op een niet-bijgewerkte database
 * ("Kan activiteit niet laden") en verscheen de melding nergens, want het dashboard heeft geen werkbalk.
 *
 *   php tests/TestRunner.php MigrationDoorverwijzingTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/Services/MigrationService.php';

use Cma\Services\MigrationService;

class MigrationDoorverwijzingTest extends TestCase
{
    private function naar(string $uri, string $methode = 'GET', bool $popup = false): ?string
    {
        return MigrationService::doorverwijzingNaarMigraties($methode, $uri, $popup);
    }

    public function testGewoonSchermGaatNaarPlatformUpdates(): void
    {
        $this->assertSame('/cma/tools/tools_migrations.php', $this->naar('/cma/dashboard'), 'dashboard');
        $this->assertSame('/cma/tools/tools_migrations.php', $this->naar('/cma/form.php?form=x'), 'formulier, met querystring');
        $this->assertSame('/CMA/tools/tools_migrations.php', $this->naar('/CMA/main.php'), 'hoofdletters in de map blijven');
        $this->assertSame('/sub/cma/tools/tools_migrations.php', $this->naar('/sub/cma/dashboard'), 'site in een submap');
    }

    public function testDeMigratiepaginaZelfNiet(): void
    {
        $this->assertNull($this->naar('/cma/tools/tools_migrations.php'), 'geen lus');
        $this->assertNull($this->naar('/cma/tools/tools_migrations.php?action=run'), 'ook niet met querystring');
    }

    public function testInloggenEnUitloggenNiet(): void
    {
        foreach (['/cma/login.php', '/cma/logout.php', '/cma/default.php', '/cma/sso_login.php', '/cma/blank.php'] as $uri) {
            $this->assertNull($this->naar($uri), $uri);
        }
    }

    public function testApiStatischEnSchrijvendNiet(): void
    {
        $this->assertNull($this->naar('/cma/api/user_activity.php'), 'api');
        $this->assertNull($this->naar('/cma/form_api.php'), '_api.php');
        $this->assertNull($this->naar('/cma/minify.php?f=a.css'), 'minify');
        $this->assertNull($this->naar('/cma/assets/css/cma.css'), 'css');
        $this->assertNull($this->naar('/cma/dashboard', 'POST'), 'POST');
        $this->assertNull($this->naar('/cma/form.php?form=x', 'GET', true), 'popup');
    }

    public function testBuitenDeCmaNiet(): void
    {
        $this->assertNull($this->naar('/index.php'), 'front-end');
        $this->assertNull($this->naar(''), 'leeg');
    }
}
