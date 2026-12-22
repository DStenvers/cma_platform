<?php
/**
 * Tests voor inloggen in het CMA met een e-mailcode als de SSO down is:
 * Cma\Services\LoginCodeService, SsoService::isDown() en cma/login.php.
 *
 * Run with: php tests/TestRunner.php LoginCodeServiceTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/Services/LoginCodeService.php';

use Cma\Services\LoginCodeService;

class LoginCodeServiceTest extends TestCase
{
    private function src(string $file): string
    {
        return (string) file_get_contents(__DIR__ . '/../' . $file);
    }

    private function rij(string $code, int $verstuurdOver = 60, array $extra = []): array
    {
        $nu = 1000000;
        return $extra + [
            'ID' => 7, 'userGUID' => '{ABC-123}',
            'login_code_hash' => LoginCodeService::hash($code, '{ABC-123}'),
            'login_code_verstuurd' => $nu - $verstuurdOver,
            'login_code_gebruikt' => 0, 'login_code_fout' => 0,
        ];
    }

    public function testCodeIsZesCijfers(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue(preg_match('/^\d{6}$/', LoginCodeService::maakCode()) === 1);
        }
    }

    public function testJuisteCodeIsOk(): void
    {
        $this->assertSame('ok', LoginCodeService::beoordeel($this->rij('123456'), '123456', 1000000));
        $this->assertSame('ok', LoginCodeService::beoordeel($this->rij('123456'), '123 456', 1000000), 'spaties in de code mogen');
    }

    public function testOnjuisteLegeEnOntbrekendeCode(): void
    {
        $this->assertSame('onjuist', LoginCodeService::beoordeel($this->rij('123456'), '654321', 1000000));
        $this->assertSame('onjuist', LoginCodeService::beoordeel($this->rij('123456'), '', 1000000));
        $this->assertSame('geen_code', LoginCodeService::beoordeel(['login_code_hash' => ''], '123456', 1000000));
    }

    public function testVerlopenOpgebruiktEnGeblokkeerd(): void
    {
        $this->assertSame('verlopen', LoginCodeService::beoordeel($this->rij('123456', LoginCodeService::GELDIG_MIN * 60 + 1), '123456', 1000000));
        $this->assertSame('opgebruikt', LoginCodeService::beoordeel($this->rij('123456', 60, ['login_code_gebruikt' => LoginCodeService::MAX_GEBRUIK]), '123456', 1000000));
        $this->assertSame('geblokkeerd', LoginCodeService::beoordeel($this->rij('123456', 60, ['login_code_fout' => LoginCodeService::MAX_FOUT]), '123456', 1000000), 'ook de juiste code werkt niet meer na te veel foute pogingen');
    }

    public function testZoutIsGuidOfAndersHetId(): void
    {
        $zonder = ['ID' => 9, 'userGUID' => '', 'login_code_hash' => LoginCodeService::hash('111111', 'u9'),
                   'login_code_verstuurd' => 1000000 - 5, 'login_code_gebruikt' => 0, 'login_code_fout' => 0];
        $this->assertSame('ok', LoginCodeService::beoordeel($zonder, '111111', 1000000));
        $this->assertTrue(LoginCodeService::hash('111111', '{AA}') !== LoginCodeService::hash('111111', '{BB}'), 'zelfde code, andere gebruiker, andere hash');
    }

    public function testLoginCodeRegelsAanvraagGeeftNietsPrijs(): void
    {
        $svc = $this->src('classes/Services/LoginCodeService.php');
        $this->assertTrue(str_contains($svc, 'time() - $vorig < self::HERZEND_SEC'), 'herhaling binnen een minuut wordt genegeerd');
        $this->assertTrue(str_contains($svc, 'login_code_gebruikt<?'), 'voorwaardelijk ophogen tegen gelijktijdig gebruik');
        $this->assertTrue(str_contains($svc, "'users'"), 'tblUsers staat in de users-database, niet in data');
    }

    /** Een site met eigen accounts: dezelfde regels op een eigen tabel in een eigen database. */
    public function testGeefEnVerbruikCodeOpEenEigenTabel(): void
    {
        $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE tblLeden (ID INTEGER, login_code_hash TEXT, login_code_verstuurd TEXT, login_code_gebruikt INTEGER, login_code_fout INTEGER)');
        $pdo->exec('INSERT INTO tblLeden VALUES (1, NULL, NULL, 0, 0)');
        $pdo->exec('INSERT INTO tblLeden VALUES (2, NULL, NULL, 0, 0)');
        $rij = static fn(int $id): array => $pdo->query("SELECT * FROM tblLeden WHERE ID = $id")->fetch(\PDO::FETCH_ASSOC);
        $reden = '';

        $code = LoginCodeService::geefCode($rij(1), $pdo, 'tblLeden');
        $this->assertTrue(preg_match('/^\d{6}$/', (string) $code) === 1, 'een nieuwe code');
        $this->assertNull(LoginCodeService::geefCode($rij(1), $pdo, 'tblLeden'), 'een tweede aanvraag binnen een minuut geeft geen code');
        $this->assertNull($rij(2)['login_code_hash'], 'een andere rij blijft zoals hij was');

        $this->assertFalse(LoginCodeService::verbruikCode($rij(1), $code === '123456' ? '654321' : '123456', $reden, $pdo, 'tblLeden'));
        $this->assertSame(['onjuist', 1], [$reden, (int) $rij(1)['login_code_fout']]);
        $oud = $rij(1);
        for ($i = 1; $i <= LoginCodeService::MAX_GEBRUIK; $i++) {
            $this->assertTrue(LoginCodeService::verbruikCode($rij(1), (string) $code, $reden, $pdo, 'tblLeden'), "gebruik $i");
        }
        $this->assertFalse(LoginCodeService::verbruikCode($oud, (string) $code, $reden, $pdo, 'tblLeden'), 'ook een verzoek met een eerder gelezen rij krijgt geen extra beurt');
        $this->assertSame('opgebruikt', $reden);
    }

    public function testEenTabelnaamMetVreemdeTekensWordtGeweigerd(): void
    {
        $fout = null;
        try {
            LoginCodeService::geefCode(['ID' => 1], null, 'tblLeden; DROP TABLE x');
        } catch (\InvalidArgumentException $e) {
            $fout = $e;
        }
        $this->assertNotNull($fout, 'geweigerd voordat er een query draait');
    }

    public function testSsoDownLeestAlleenDeVlag(): void
    {
        $svc = $this->src('classes/Services/SsoService.php');
        $this->assertTrue(str_contains($svc, 'public static function isDown(): bool'));
        $this->assertTrue(str_contains($svc, "'sso_status.json'"), 'zelfde vlagbestand als de site-taak');
        $this->assertTrue(str_contains($svc, "!empty(\$vlag['down'])"));
        $this->assertTrue(str_contains($svc, "strtoupper((string) Application::get('omgeving', '')) !== 'P'"), '?sso_down=1 nooit op productie');
    }

    public function testLoginPaginaToontCodeformulierInPlaatsVanSsoKnop(): void
    {
        $src = $this->src('login.php');
        $this->assertTrue(str_contains($src, '$bSsoDown = SsoService::isDown();'));
        $this->assertTrue(str_contains($src, 'Single Sign-On is niet actief.'));
        $this->assertTrue(str_contains($src, "if (\$bSsoDown) {\n                echo '<div class=\"sso-down\""), 'bij down geen SSO-knop');
        $this->assertTrue(str_contains($src, '} elseif (SsoService::isEnabled()) {'), 'SSO-knop alleen als de SSO niet down is');
        $this->assertTrue(str_contains($src, "LoginCodeService::aanvragen(\$strCodeEmail, \$bSsoDown);"));
        $this->assertTrue(str_contains($src, 'LoginCodeService::login($rijCode);'));
        $this->assertTrue(str_contains($src, 'Als dit e-mailadres bij een gebruiker hoort'), 'geeft niet prijs of het adres bestaat');
        $this->assertTrue(str_contains($src, "event.stopPropagation()"), 'Enter in de codevelden verstuurt niet het wachtwoordformulier');
    }

    public function testWachtwoordVergetenStuurtEenInlogcodeEnNooitHetWachtwoord(): void
    {
        $src = $this->src('login.php');
        $this->assertTrue(str_contains($src, "if ((\$bSsoDown || !\$bSsoForced) && \$intUserID == '') {"), 'de code ook zonder SSO, niet bij verplichte SSO die werkt');
        $this->assertTrue(str_contains($src, '<input type=hidden name=actie value=logincode_aanvragen>'), '"vergeten" vraagt een inlogcode aan');
        $this->assertFalse(str_contains($src, 'login_vergeten\' && Request::post('), 'de oude afhandeling die het wachtwoord mailde is weg');
        $this->assertFalse(str_contains($src, 'Email adres niet gevonden'), 'geeft niet prijs of het adres bestaat');
        $svc = $this->src('classes/Services/LoginCodeService.php');
        $this->assertTrue(str_contains($svc, 'public static function aanvragen(string $email, bool $ssoDown = true): bool'));
        $this->assertTrue(str_contains($svc, "(\$ssoDown ? '' : '; daarna kun je je wachtwoord wijzigen')"));
    }

    public function testInloggenKanOokMetHetEmailadres(): void
    {
        // De eigenaar van een site stelde zijn wachtwoord in na een inlogcode en kon daarna niet inloggen: naam zocht alleen op userLogin.
        $src = $this->src('login.php');
        $this->assertTrue(str_contains($src, "if (\$rs !== null && \$rs->EOF && strpos(\$postLogin, '@') !== false) {"), 'pas na de gebruikersnaam, en alleen met een @');
        $this->assertTrue(str_contains($src, '$rijEmail = LoginCodeService::zoekGebruiker($postLogin);'), 'dezelfde opzoeking als de inlogcode');
        $this->assertTrue(str_contains($src, "' from tblUsers WHERE ID=' . (int) \$rijEmail['ID']"), 'dezelfde kolommen als de login op naam');
        $this->assertTrue(str_contains($src, 'placeholder="E-mailadres" data-label="E-mailadres"'), 'het veld heet E-mailadres');
        $this->assertTrue(str_contains($src, 'htmlspecialchars((string) Cookie::get(SecurityHelper::COOKIE_LAST_LOGIN'), 'de onthouden naam ge-escaped');
    }

    public function testVensterWachtwoordWijzigenVraagtNaEenInlogcodeGeenOudWachtwoord(): void
    {
        $main = $this->src('main.php');
        $this->assertTrue(str_contains($main, "\$wachtwoordZonderOud ? ' data-zonder-oud=\"1\"' : ''"), 'main.php geeft de stand door aan het venster');
        $this->assertTrue(str_contains($main, 'LoginCodeService::magWachtwoordZonderOud($codeRij, time())'), 'dezelfde regel als password.php en de API');
        $js = (string) file_get_contents(dirname(__DIR__) . '/assets/js/main.js');
        $this->assertTrue(str_contains($js, "document.getElementById('oldPasswordGroep').hidden = zonderOud;"));
        $this->assertTrue(str_contains($js, "if ((!zonderOud && !oldPwd) || !newPwd) {"));
    }

    public function testEerstHetEmailadresDaarnaAlleenDeCodeInZesVakjes(): void
    {
        $src = $this->src('login.php');
        // Het e-mailadres: type=email, verplicht, gecontroleerd door form_valid() (novalidate: geen ballonnetje van de browser) én door de server.
        $this->assertTrue(str_contains($src, '<input type=email class=email id=codeemail_id name=codeemail form=codeAanvraagFrm data-required=Y'), 'type=email');
        $this->assertFalse(str_contains($src, 'type=text class=email'), 'geen tekstveld voor het e-mailadres');
        $this->assertTrue(str_contains($src, '<form id="codeAanvraagFrm" action="login.php" method="post" novalidate onsubmit="return form_valid(this)">'));
        $this->assertTrue(str_contains($src, '<form id="codeInlogFrm" action="login.php" method="post" novalidate onsubmit="return form_valid(this)">'));
        $this->assertFalse((bool) preg_match('/id="login_vergeten_frm"[^>]*this\.submit\(\)/', $src), 'Enter slaat de validatie niet over');
        $this->assertTrue(str_contains($src, "if (!filter_var(\$strCodeEmail, FILTER_VALIDATE_EMAIL)) {"), 'de server controleert het adres ook');
        $voor = strpos($src, "if (!filter_var(\$strCodeEmail, FILTER_VALIDATE_EMAIL)) {");
        $this->assertTrue($voor !== false && $voor < strpos($src, 'LoginCodeService::aanvragen($strCodeEmail, $bSsoDown);'), 'een ongeldig adres vraagt geen code aan');
        // Na het versturen (en na een foute code) alleen de code: zes vakjes en de knop, het e-mailadres verborgen bij het inlogformulier.
        $this->assertTrue(substr_count($src, '$bCodeStap = true;') === 2, 'na een aanvraag en na een mislukte code');
        $this->assertTrue(str_contains($src, '<lib-code id=logincode_id name=logincode form=codeInlogFrm length=6 data-required=Y data-length=6'), 'lib-code');
        $this->assertFalse(str_contains($src, '6-cijferige code'), 'het oude codeveld is weg');
        $this->assertTrue(str_contains($src, '<input type=hidden name=codeemail value="\' . htmlspecialchars($strCodeEmail) . \'">'), 'het adres van de aanvraag gaat mee');
        // Nieuwe code aanvragen: terug naar het e-mailadres, ingevuld (zonder JS de kale ?vergeten=1).
        $this->assertTrue(str_contains($src, '<a href="login.php?vergeten=1" onclick="document.getElementById(\\\'codeOpnieuwFrm\\\').submit();return false;">Nieuwe code aanvragen</a>'));
        $this->assertTrue(str_contains($src, '<form id="codeOpnieuwFrm" action="login.php" method="post"><input type=hidden name=actie value=logincode_opnieuw><input type=hidden name=codeemail value="\' . htmlspecialchars($strCodeEmail) . \'"></form>'), 'het adres gaat mee');
        $this->assertTrue(str_contains($src, "\$strCodeActie === 'logincode_opnieuw'"));
        $this->assertTrue(str_contains($src, '$bCodeOpnieuw ||'), 'het e-mailadres staat dan open');
        $this->assertTrue(str_contains($src, "Request::query('vergeten', '') !== ''"), '?vergeten=1 opent het e-mailadres');
    }

    public function testEenGekopieerdeUsersDatabaseKrijgtDeKolommenAlsnog(): void
    {
        // Zonder de kolommen faalt "Inloggegevens vergeten" (zo gezien op test: 9.28.0 stond als gedaan, de kolommen ontbraken).
        $reg = json_decode((string) file_get_contents(dirname(__DIR__) . '/config/migrations.json'), true);
        $versies = [];
        foreach ($reg['migrations'] as $m) {
            foreach ($m['changes'] ?? [] as $c) {
                if (($c['script'] ?? '') === 'migrations/9.28.0_users_login_code.php') {
                    $versies[] = $m['version'];
                }
            }
        }
        $this->assertTrue(in_array('9.31.1', $versies, true), 'opnieuw geregistreerd na 9.31.0');
    }

    public function testNaEenInlogcodeEenWachtwoordZonderHetOude(): void
    {
        $nu = strtotime('2026-12-15 12:00:00');
        $rij = ['login_code_hash' => 'x', 'login_code_gebruikt' => 1, 'login_code_verstuurd' => '2026-12-15 11:50:00'];
        $this->assertTrue(LoginCodeService::magWachtwoordZonderOud($rij, $nu));
        $this->assertFalse(LoginCodeService::magWachtwoordZonderOud(['login_code_gebruikt' => 0] + $rij, $nu), 'code aangevraagd maar niet gebruikt');
        $this->assertFalse(LoginCodeService::magWachtwoordZonderOud(['login_code_hash' => null] + $rij, $nu), 'na het instellen vervallen');
        $this->assertFalse(LoginCodeService::magWachtwoordZonderOud(['login_code_verstuurd' => '2026-12-15 11:40:00'] + $rij, $nu), 'langer dan GELDIG_MIN geleden');
        $this->assertFalse(LoginCodeService::magWachtwoordZonderOud([], $nu));

        $api = $this->src('api/change-password.php');
        $this->assertTrue(str_contains($api, "\$zonderOud = \$oldPwd === '' && \$codeRij !== null && LoginCodeService::magWachtwoordZonderOud(\$codeRij, time());"));
        $this->assertTrue(str_contains($api, 'LoginCodeService::vergeetCode((int) $userId);'), 'de code werkt daarna niet meer');
        $this->assertTrue(str_contains($this->src('login.php'), "header('Location: ' . (\$bSsoDown ? 'main.php' : 'password.php'));"), 'na "vergeten" meteen naar wachtwoord instellen');
        $this->assertTrue(str_contains($this->src('password.php'), '<?php if (!$zonderOud): ?>'), 'geen veld voor het oude wachtwoord');
    }

    public function testZoekGebruikerGeeftEenGewoneArray(): void
    {
        // RecordSet::fields is een CaseArray: als ?array teruggeven gaf een TypeError voor elk bekend e-mailadres.
        $svc = $this->src('classes/Services/LoginCodeService.php');
        $this->assertTrue(str_contains($svc, '$rij instanceof \\ArrayObject ? $rij->getArrayCopy() : (array) $rij'));
        $this->assertFalse(str_contains($svc, 'return $rs->fields;'));
    }

    public function testEersteBeheerderAlleenVanafDeOpdrachtregelEnZonderBekendWachtwoord(): void
    {
        $src = $this->src('eerste_beheerder.php');
        $this->assertTrue(str_contains($src, "if (PHP_SAPI !== 'cli') {\n    http_response_code(404);"), 'via de webserver een 404');
        $this->assertTrue(str_contains($src, "'userPassword' => Wachtwoord::maak(bin2hex(random_bytes(24)))"), 'een wachtwoord dat niemand kent');
        $this->assertTrue(str_contains($src, 'SecurityHelper::LEVEL_DEVELOPER'));
        $this->assertTrue(str_contains($src, 'Er is al een gebruiker met deze inlognaam of dit e-mailadres.'));
        $this->assertTrue(str_contains($src, 'is te lang: hooguit'), 'Access kapt anders stil af');
    }

    public function testMigratieVoegtDeVierKolommenToe(): void
    {
        $mig = $this->src('migrations/9.28.0_users_login_code.php');
        foreach (['login_code_hash', 'login_code_verstuurd', 'login_code_gebruikt', 'login_code_fout'] as $kolom) {
            $this->assertTrue(str_contains($mig, "'$kolom'"), $kolom);
        }
        $this->assertTrue(str_contains($mig, "'tblUsers'"));
    }

    public function testDeMigratieIsGeregistreerdEnAndersWordtZeNooitUitgevoerd(): void
    {
        $reg = json_decode((string) file_get_contents(dirname(__DIR__) . '/config/migrations.json'), true);
        $scripts = [];
        foreach ($reg['migrations'] as $m) {
            foreach ($m['changes'] ?? [] as $c) {
                $scripts[] = $c['script'] ?? '';
            }
        }
        $this->assertTrue(in_array('migrations/9.28.0_users_login_code.php', $scripts, true), 'de migratie staat in cma/config/migrations.json: een script dat niet in het register staat wordt nooit uitgevoerd');
        // elk migratiescript in de map staat in het register (op de historische uitzonderingen na, die geen versie meer nodig hebben)
        foreach (glob(dirname(__DIR__) . '/migrations/9.2[0-9].*.php') ?: [] as $bestand) {
            $this->assertTrue(in_array('migrations/' . basename($bestand), $scripts, true), basename($bestand) . ' staat in het register');
        }
    }
}
