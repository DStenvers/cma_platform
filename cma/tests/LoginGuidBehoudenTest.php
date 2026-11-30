<?php
/**
 * LoginGuidBehoudenTest — een login met wachtwoord laat de userGUID van de gebruiker staan.
 *
 * login.php las de GUID uit de rij die het zelf had opgehaald, maar vroeg de kolom userGUID niet op. Daardoor leek elke gebruiker een lege GUID te hebben en
 * schreef elke login een nieuwe GUID weg: alle andere sessies van die gebruiker (een andere browser, een testrun) werden uitgelogd door SecurityHelper::isLoggedIn().
 *
 * Run with: php cma/tests/TestRunner.php LoginGuidBehoudenTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/SecurityHelper.php';

use Cma\SecurityHelper;

class LoginGuidBehoudenTest extends TestCase
{
    public function testHetLoginQueryVraagtUserGuidOpAlsDeKolomBestaat(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/login.php');
        $this->assertStringContainsString("SecurityHelper::tblUsersKolommen(\$dbconn, ['userGUID'])", $bron, 'userGUID wordt apart opgevraagd, alleen als de kolom bestaat');
        $this->assertTrue(
            strpos($bron, "['userGUID'])") < strpos($bron, "\$SQL = 'select ' . implode(', ', \$kolommen)"),
            'de kolom wordt toegevoegd voordat de query wordt samengesteld'
        );
    }

    public function testDeKolomKomtAlleenInDeQueryAlsHijBestaat(): void
    {
        $this->assertEquals(['userGUID'], SecurityHelper::kiesBestaandeKolommen(['ID', 'userLogin', 'userGUID'], ['userGUID']));
        $this->assertEquals([], SecurityHelper::kiesBestaandeKolommen(['ID', 'userLogin'], ['userGUID']), 'een gekopieerde users-database zonder kolom kan nog inloggen');
    }
}
